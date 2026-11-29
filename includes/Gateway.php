<?php

declare(strict_types=1);

namespace PaymosEasyDigitalDownloads;

use Paymos\Exception\ApiException;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\InvoicePresentation;
use Paymos\Plugin\InvoiceReplacement;
use Paymos\Plugin\InvoiceRenewal;
use Paymos\Plugin\WordPressOrderLock;

defined('ABSPATH') || exit;

final class Gateway
{
    public const ID = 'paymos';
    public const CREATION_PRODUCTS_META = '_paymos_creation_products';

    /** @var callable|null */
    private static $clientFactory;

    public static function refund_input(int $orderId, array $input): array
    {
        if (!function_exists('edd_get_order') || !function_exists('edd_get_order_refunds')
            || !class_exists('EDD\\Orders\\Refunds\\Validator')) {
            throw new \RuntimeException('refund_native_form_invalid');
        }
        $nonceValid = class_exists('EDD\\Orders\\Refunds\\FormParser')
            && method_exists('EDD\\Orders\\Refunds\\FormParser', 'verify_nonce')
            ? (bool) \EDD\Orders\Refunds\FormParser::verify_nonce($input)
            : (bool) wp_verify_nonce(
                isset($input['edd_process_refund']) && is_scalar($input['edd_process_refund'])
                    ? sanitize_text_field((string) $input['edd_process_refund'])
                    : '',
                'edd_process_refund'
            );
        if (!$nonceValid || !isset($input['refund_order_item']) || !is_array($input['refund_order_item'])) {
            throw new \RuntimeException('refund_native_form_invalid');
        }
        $order = edd_get_order($orderId);
        if (!$order || $order->gateway !== self::ID || $order->type !== 'sale') {
            throw new \RuntimeException('refund_payment_mapping_invalid');
        }
        $orderUntaxed = self::orderHasNoTax($order);
        if (class_exists('EDD\\Orders\\Refunds\\FormParser')) {
            $rawItems = \EDD\Orders\Refunds\FormParser::parse_order_items($input);
            $rawAdjustments = \EDD\Orders\Refunds\FormParser::parse_adjustments($input);
        } else {
            $rawItems = self::parseRefundItems($input);
            $rawAdjustments = self::parseRefundAdjustments($input);
        }
        $items = array();
        $normalizedItems = array();
        foreach ($rawItems as $item) {
            if (!is_array($item) || !isset($item['order_item_id'])) {
                throw new \RuntimeException('refund_native_form_invalid');
            }
            $itemId = (int) $item['order_item_id'];
            if (isset($normalizedItems[(string) $itemId])) {
                throw new \RuntimeException('refund_native_form_invalid');
            }
            $quantity = isset($item['quantity']) && is_scalar($item['quantity']) ? trim((string) $item['quantity']) : '';
            $subtotal = self::sanitizeRefundAmount($item['subtotal'] ?? '');
            if (array_key_exists('tax', $item) && $item['tax'] !== null && !is_scalar($item['tax'])) {
                throw new \RuntimeException('refund_native_form_invalid');
            }
            $hasTax = array_key_exists('tax', $item) && $item['tax'] !== null && trim((string) $item['tax']) !== '';
            $tax = $hasTax ? self::sanitizeRefundAmount($item['tax']) : ($orderUntaxed ? '0' : '');
            $items[] = array(
                'order_item_id' => $itemId,
                'quantity' => $quantity,
                'subtotal' => $subtotal,
                'tax' => $tax,
            );
            $normalizedItems[(string) $itemId] = array(
                'quantity' => $quantity,
                'subtotal' => $subtotal,
                'tax' => $tax,
            );
        }
        $adjustments = array();
        $normalizedAdjustments = array();
        foreach ($rawAdjustments as $adjustment) {
            if (!is_array($adjustment) || !isset($adjustment['adjustment_id'])) {
                throw new \RuntimeException('refund_native_form_invalid');
            }
            $adjustmentId = (int) $adjustment['adjustment_id'];
            if (isset($normalizedAdjustments[(string) $adjustmentId])) {
                throw new \RuntimeException('refund_native_form_invalid');
            }
            $subtotal = self::sanitizeRefundAmount($adjustment['subtotal'] ?? '');
            if (array_key_exists('tax', $adjustment) && $adjustment['tax'] !== null && !is_scalar($adjustment['tax'])) {
                throw new \RuntimeException('refund_native_form_invalid');
            }
            $hasTax = array_key_exists('tax', $adjustment) && $adjustment['tax'] !== null && trim((string) $adjustment['tax']) !== '';
            $tax = $hasTax ? self::sanitizeRefundAmount($adjustment['tax']) : ($orderUntaxed ? '0' : '');
            $adjustments[] = array(
                'adjustment_id' => $adjustmentId,
                'subtotal' => $subtotal,
                'tax' => $tax,
            );
            $normalizedAdjustments[(string) $adjustmentId] = array(
                'subtotal' => $subtotal,
                'tax' => $tax,
            );
        }
        if (PaymentRepository::isComplete($orderId) && count(edd_get_order_refunds($orderId)) === 0) {
            $validator = new \EDD\Orders\Refunds\Validator($order, $items, $adjustments);
            $validator->validate_and_calculate_totals();
            if (!AmountGuard::amountsEqual((string) $validator->total, (string) $order->total)) {
                throw new \RuntimeException('refund_partial_draft_rejected');
            }
        }
        $normalized = $input;
        $normalized['refund_order_item'] = $normalizedItems;
        $normalized['refund_order_adjustment'] = $normalizedAdjustments;
        return $normalized;
    }

    /**
     * Normalize a formatted EDD refund amount (e.g. "1,000.00" or "19,99") into a plain decimal string.
     *
     * @param mixed $value
     */
    public static function sanitizeRefundAmount($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $raw = trim((string) $value);
        if ($raw === '') {
            return '';
        }
        if (function_exists('edd_sanitize_amount')) {
            return trim((string) edd_sanitize_amount($raw));
        }
        $thousands = (string) self::option('thousands_separator', ',');
        $decimal = (string) self::option('decimal_separator', '.');
        if ($thousands === $decimal) {
            $thousands = $decimal === ',' ? '.' : ',';
        }
        if ($thousands !== '' && preg_match('/^-?[0-9]{1,3}(?:' . preg_quote($thousands, '/') . '[0-9]{3})+(?:' . preg_quote($decimal, '/') . '[0-9]+)?$/D', $raw) === 1) {
            $normalized = str_replace($thousands, '', $raw);
            return $decimal === '.' ? $normalized : str_replace($decimal, '.', $normalized);
        }
        if ($decimal !== '.' && $decimal !== '' && preg_match('/^-?[0-9]+' . preg_quote($decimal, '/') . '[0-9]+$/D', $raw) === 1) {
            return str_replace($decimal, '.', $raw);
        }
        if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $raw) === 1) {
            return $raw;
        }
        if (preg_match('/^-?[0-9]+,[0-9]{1,2}$/D', $raw) === 1) {
            return str_replace(',', '.', $raw);
        }
        return $raw;
    }

    private static function orderHasNoTax($order): bool
    {
        if (isset($order->tax) && is_scalar($order->tax) && trim((string) $order->tax) !== ''
            && !AmountGuard::amountsEqual((string) $order->tax, '0')) {
            return false;
        }
        if (method_exists($order, 'get_items')) {
            foreach ($order->get_items() as $item) {
                if (is_object($item) && method_exists($item, 'get_refundable_amounts')) {
                    $amounts = $item->get_refundable_amounts();
                    if (isset($amounts['tax']) && !AmountGuard::amountsEqual((string) $amounts['tax'], '0')) {
                        return false;
                    }
                } elseif (is_object($item) && isset($item->tax) && !AmountGuard::amountsEqual((string) $item->tax, '0')) {
                    return false;
                }
            }
        }
        $adjustments = array();
        if (method_exists($order, 'get_fees')) {
            $adjustments = array_merge($adjustments, $order->get_fees());
        }
        if (method_exists($order, 'get_adjustments')) {
            $adjustments = array_merge($adjustments, $order->get_adjustments());
        }
        foreach ($adjustments as $adjustment) {
            if (!is_object($adjustment) || !in_array($adjustment->type ?? '', array('fee', 'credit'), true)) {
                continue;
            }
            if (method_exists($adjustment, 'get_refundable_amounts')) {
                $amounts = $adjustment->get_refundable_amounts();
                if (isset($amounts['tax']) && !AmountGuard::amountsEqual((string) $amounts['tax'], '0')) {
                    return false;
                }
            } elseif (isset($adjustment->tax) && !AmountGuard::amountsEqual((string) $adjustment->tax, '0')) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<int, array<string, mixed>>
     */
    private static function parseRefundItems(array $input): array
    {
        $items = array();
        if (!isset($input['refund_order_item']) || !is_array($input['refund_order_item'])) {
            return $items;
        }
        foreach ($input['refund_order_item'] as $id => $item) {
            if (!is_array($item)) {
                continue;
            }
            $quantity = isset($item['quantity']) && is_scalar($item['quantity']) ? trim((string) $item['quantity']) : '';
            if ($quantity === '' || $quantity === '0') {
                continue;
            }
            $row = array(
                'order_item_id' => (int) $id,
                'quantity' => $quantity,
                'subtotal' => $item['subtotal'] ?? '',
            );
            if (array_key_exists('tax', $item)) {
                $row['tax'] = $item['tax'];
            }
            $items[] = $row;
        }
        return $items;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<int, array<string, mixed>>
     */
    private static function parseRefundAdjustments(array $input): array
    {
        $adjustments = array();
        if (!isset($input['refund_order_adjustment']) || !is_array($input['refund_order_adjustment'])) {
            return $adjustments;
        }
        foreach ($input['refund_order_adjustment'] as $id => $adjustment) {
            if (!is_array($adjustment)) {
                continue;
            }
            $subtotal = isset($adjustment['subtotal']) && is_scalar($adjustment['subtotal']) ? trim((string) $adjustment['subtotal']) : '';
            $tax = isset($adjustment['tax']) && is_scalar($adjustment['tax']) ? trim((string) $adjustment['tax']) : '';
            if ($subtotal === '' && $tax === '') {
                continue;
            }
            $row = array(
                'adjustment_id' => (int) $id,
                'subtotal' => $adjustment['subtotal'] ?? '',
            );
            if (array_key_exists('tax', $adjustment)) {
                $row['tax'] = $adjustment['tax'];
            }
            $adjustments[] = $row;
        }
        return $adjustments;
    }

    /**
     * @param array<string, mixed> $gateways
     * @return array<string, mixed>
     */
    public static function register_gateway($gateways)
    {
        if (!is_array($gateways)) {
            $gateways = array();
        }

        $canTranslate = function_exists('did_action') && did_action('init') > 0;
        $adminLabel = $canTranslate ? __('Paymos', 'paymos-easy-digital-downloads') : 'Paymos';
        $configuredTitle = self::option('paymos_title', '');
        $checkoutLabel = is_scalar($configuredTitle) && trim((string) $configuredTitle) !== ''
            ? (string) $configuredTitle
            : ($canTranslate ? __('Pay with stablecoins', 'paymos-easy-digital-downloads') : 'Pay with stablecoins');

        $gateways[self::ID] = array(
            'admin_label' => $adminLabel,
            'checkout_label' => $checkoutLabel,
            'icons' => array(self::ID),
            'supports' => array(),
        );

        return $gateways;
    }

    /**
     * @param array<string, string> $icons
     * @return array<string, string>
     */
    public static function accepted_payment_icons($icons)
    {
        if (!is_array($icons)) {
            $icons = array();
        }

        $icons[self::ID] = 'Paymos';
        return $icons;
    }

    /**
     * @param string $image
     * @return string
     */
    public static function accepted_payment_icon_image($image = '')
    {
        return plugins_url('assets/img/paymos.svg', PAYMOS_EDD_PLUGIN_FILE);
    }

    /**
     * @param array<string, string> $sections
     * @return array<string, string>
     */
    public static function register_settings_section($sections)
    {
        if (!is_array($sections)) {
            $sections = array();
        }

        $sections[self::ID] = __('Paymos', 'paymos-easy-digital-downloads');
        return $sections;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function register_settings($settings)
    {
        if (!is_array($settings)) {
            $settings = array();
        }

        $settings[self::ID] = array(
            'paymos_header' => array(
                'id' => 'paymos_header',
                'name' => '<strong>' . __('Paymos settings', 'paymos-easy-digital-downloads') . '</strong>',
                'desc' => __('Connect this store to the project currently selected in Paymos. Existing merchant Payment keys are reused; store webhook secrets are created for this exact URL.', 'paymos-easy-digital-downloads'),
                'type' => 'header',
            ),
            'paymos_connect' => array(
                'id' => 'paymos_connect',
                'name' => __('Connect Paymos', 'paymos-easy-digital-downloads'),
                'desc' => '<button type="button" class="button button-primary" id="paymos-edd-connect-button">'
                    . esc_html__('Connect Paymos', 'paymos-easy-digital-downloads')
                    . '</button><p id="paymos-edd-connect-status" aria-live="polite">'
                    . esc_html__('Opens Paymos in a new tab for approval.', 'paymos-easy-digital-downloads')
                    . '</p>',
                'type' => 'descriptive_text',
            ),
            'paymos_title' => array(
                'id' => 'paymos_title',
                'name' => __('Checkout label', 'paymos-easy-digital-downloads'),
                'desc' => __('Shown to customers on EDD checkout.', 'paymos-easy-digital-downloads'),
                'type' => 'text',
                'std' => __('Pay with stablecoins', 'paymos-easy-digital-downloads'),
            ),
            'paymos_mode' => array(
                'id' => 'paymos_mode',
                'name' => __('Mode', 'paymos-easy-digital-downloads'),
                'desc' => __('Switch to Live after you finish sandbox testing.', 'paymos-easy-digital-downloads'),
                'type' => 'select',
                'options' => array(
                    'sandbox' => __('Sandbox', 'paymos-easy-digital-downloads'),
                    'live' => __('Live', 'paymos-easy-digital-downloads'),
                ),
                'std' => 'sandbox',
            ),
            'paymos_webhook_url' => array(
                'id' => 'paymos_webhook_url',
                'name' => __('Webhook URL', 'paymos-easy-digital-downloads'),
                'desc' => '<code>' . esc_html(Config::webhook_url()) . '</code><br>' . esc_html__('Registered automatically when you connect this store.', 'paymos-easy-digital-downloads'),
                'type' => 'descriptive_text',
            ),
            'paymos_config_status' => array(
                'id' => 'paymos_config_status',
                'name' => __('Connection status', 'paymos-easy-digital-downloads'),
                'desc' => wp_kses_post(self::config_status_html()),
                'type' => 'descriptive_text',
            ),
            'paymos_debug_logging' => array(
                'id' => 'paymos_debug_logging',
                'name' => __('Debug logging', 'paymos-easy-digital-downloads'),
                'desc' => __('Off by default. Enable to write Paymos messages to Downloads > Tools > Debug Log.', 'paymos-easy-digital-downloads'),
                'type' => 'checkbox',
            ),
        );

        return $settings;
    }

    /**
     * @param array<string, mixed> $purchaseData
     */
    public static function process_payment($purchaseData)
    {
        if (function_exists('edd_get_errors') && edd_get_errors()) {
            self::sendBackToCheckout($purchaseData);
            return;
        }

        try {
            $amount = self::formatAmount(isset($purchaseData['price']) ? $purchaseData['price'] : '0');
            if ($amount === '0' || $amount[0] === '-') {
                throw new \RuntimeException('Paymos purchase amount must be positive.');
            }
        } catch (\RuntimeException $e) {
            edd_set_error('paymos_payment_record_failed', __('Paymos payment error: payment could not be recorded.', 'paymos-easy-digital-downloads'));
            self::sendBackToCheckout($purchaseData);
            return;
        }
        $currency = function_exists('edd_get_currency') ? (string) edd_get_currency() : 'USD';
        $paymentData = array(
            'price' => $amount,
            'date' => isset($purchaseData['date']) ? $purchaseData['date'] : gmdate('Y-m-d H:i:s'),
            'user_email' => isset($purchaseData['user_email']) ? $purchaseData['user_email'] : '',
            'purchase_key' => isset($purchaseData['purchase_key']) ? $purchaseData['purchase_key'] : '',
            'currency' => $currency,
            'downloads' => isset($purchaseData['downloads']) ? $purchaseData['downloads'] : array(),
            'cart_details' => isset($purchaseData['cart_details']) ? $purchaseData['cart_details'] : array(),
            'user_info' => isset($purchaseData['user_info']) ? $purchaseData['user_info'] : array(),
            'gateway' => self::ID,
            'status' => 'pending',
        );

        $paymentId = 0;
        $lock = null;
        try {
            // EDD 3.x reads this exact session key before rebuilding a resumed
            // order. Acquire before edd_insert_payment can change its contents.
            $resumeId = self::resumePaymentId();
            if ($resumeId > 0) {
                $lock = new WordPressOrderLock('paymos-edd', $resumeId);
                if (!$lock->acquire()) {
                    throw new \RuntimeException('Paymos payment is already being processed.');
                }
                $lock->assertOwned();
                PaymentRepository::refresh($resumeId);
                if (PaymentRepository::isProtected($resumeId)) {
                    throw new \RuntimeException('EDD payment is already terminal.');
                }
            }
            $paymentId = edd_insert_payment($paymentData);
            if (!$paymentId) {
                edd_set_error('paymos_payment_record_failed', __('Paymos payment error: payment could not be recorded.', 'paymos-easy-digital-downloads'));
                self::sendBackToCheckout($purchaseData, $lock);
                return;
            }
            if ($lock === null || (int) $paymentId !== $resumeId) {
                if ($lock !== null) {
                    $lock->release();
                }
                $lock = new WordPressOrderLock('paymos-edd', (int) $paymentId);
                if (!$lock->acquire()) {
                    throw new \RuntimeException('Paymos payment is already being processed.');
                }
                PaymentRepository::refresh($paymentId);
            }
            $lock->assertOwned();
            PaymentRepository::assertPaymosPayment($paymentId);
            if (PaymentRepository::isProtected($paymentId)) {
                throw new \RuntimeException('EDD payment is already terminal.');
            }
            $environment = Config::mode();
            $existingEnvironment = PaymentRepository::getMeta($paymentId, '_paymos_environment');
            if (($existingEnvironment === '' || $existingEnvironment === $environment) && function_exists('edd_update_order')) {
                edd_update_order((int) $paymentId, array('mode' => $environment === 'live' ? 'live' : 'test'));
                PaymentRepository::refresh($paymentId);
            }
            self::processRecordedPayment($paymentId, $purchaseData, $amount, $currency, $lock);
        } catch (\Throwable $e) {
            Logger::error('Paymos invoice create failed: ' . $e->getMessage(), array('payment_id' => (string) $paymentId));
            edd_set_error('paymos_invoice_failed', __('Paymos payment error: unable to create invoice.', 'paymos-easy-digital-downloads'));
            self::sendBackToCheckout($purchaseData, $lock);
        } finally {
            if ($lock !== null) {
                $lock->release();
            }
        }
    }

    private static function resumePaymentId()
    {
        if (!function_exists('EDD')) {
            return 0;
        }
        $edd = EDD();
        if (!is_object($edd) || !isset($edd->session) || !is_object($edd->session) || !method_exists($edd->session, 'get')) {
            return 0;
        }
        $id = $edd->session->get('edd_resume_payment');
        return is_scalar($id) && ctype_digit((string) $id) ? (int) $id : 0;
    }

    private static function processRecordedPayment($paymentId, array $purchaseData, $amount, $currency, WordPressOrderLock $lock)
    {
        try {
            $environment = Config::mode();
            $config = self::activeEnvironmentConfig($environment);
            $amount = self::formatAmount(edd_get_payment_amount((int) $paymentId));
            $currency = strtoupper((string) PaymentRepository::currency($paymentId));
            if ($amount === '0' || $amount[0] === '-' || $currency === '') {
                throw new \RuntimeException('Paymos purchase amount or currency is invalid.');
            }
            $products = self::extractProducts($purchaseData);
            $externalOrderId = self::prepareIntent($paymentId, $environment, $config, $amount, $currency, self::clientId($purchaseData), $products, $lock);
            $payload = array(
                'project_id' => (string) $config['project_id'],
                'amount' => $amount,
                'currency' => $currency,
                'external_order_id' => $externalOrderId,
            );

            $clientId = PaymentRepository::getMeta($paymentId, '_paymos_client_id');
            if ($clientId !== '') {
                $payload['client_id'] = $clientId;
            }
            $storedProducts = self::decodeCreationProducts(PaymentRepository::getMeta($paymentId, self::CREATION_PRODUCTS_META));
            if ($storedProducts !== null) {
                $payload['products'] = $storedProducts;
            }

            $client = self::client($config, $environment);
            $invoice = $client->invoices()->create($payload);
            $lock->assertOwned();
            self::assertCreatedInvoice($invoice, PaymentRepository::getMeta($paymentId, '_paymos_invoice_id'));
            // Bind a recovered response before renewal archives this generation.
            PaymentRepository::updateMeta($paymentId, '_paymos_invoice_id', $invoice['invoice_id']);
            if (InvoiceRenewal::isRequired($invoice)) {
                // An idempotent create can return the same closed invoice on a
                // resumed purchase. Only API evidence and safe close permit a
                // new intent; cached deadlines never decide this transition.
                $closed = (new InvoiceReplacement($client))->close($invoice['invoice_id'], $invoice['status']);
                $lock->assertOwned();
                if (!$closed->isClosed()) {
                    throw new \RuntimeException('Paymos previous invoice needs manual review.');
                }
                $externalOrderId = self::storeNewIntent($paymentId, $environment, $config, $amount, $currency, $clientId, $products, $lock);
                $payload['external_order_id'] = $externalOrderId;
                $renewedProducts = self::decodeCreationProducts(PaymentRepository::getMeta($paymentId, self::CREATION_PRODUCTS_META));
                if ($renewedProducts !== null) {
                    $payload['products'] = $renewedProducts;
                } else {
                    unset($payload['products']);
                }
                $invoice = $client->invoices()->create($payload);
                $lock->assertOwned();
                self::assertCreatedInvoice($invoice, '');
                if (InvoiceRenewal::isRequired($invoice)) {
                    throw new \RuntimeException('Paymos replacement invoice is not payable.');
                }
            }
        } catch (ApiException $e) {
            Logger::error('Paymos invoice create failed: ' . $e->getMessage(), array('payment_id' => (string) $paymentId));
            $lock->assertOwned();
            PaymentRepository::updateStatus((int) $paymentId, 'failed');
            edd_set_error('paymos_invoice_failed', __('Paymos payment error: unable to create invoice.', 'paymos-easy-digital-downloads'));
            self::sendBackToCheckout($purchaseData, $lock);
            return;
        } catch (\RuntimeException $e) {
            Logger::error('Paymos invoice create failed: ' . $e->getMessage(), array('payment_id' => (string) $paymentId));
            $lock->assertOwned();
            PaymentRepository::updateStatus((int) $paymentId, 'failed');
            edd_set_error('paymos_config_failed', __('Paymos payment error: configuration is invalid.', 'paymos-easy-digital-downloads'));
            self::sendBackToCheckout($purchaseData, $lock);
            return;
        } catch (\InvalidArgumentException $e) {
            // ClientConfig throws InvalidArgumentException (a LogicException, not a
            // RuntimeException) on empty/invalid credentials — route it to the same
            // clean configuration-error path instead of a fatal mid-checkout.
            Logger::error('Paymos invoice create failed: ' . $e->getMessage(), array('payment_id' => (string) $paymentId));
            $lock->assertOwned();
            PaymentRepository::updateStatus((int) $paymentId, 'failed');
            edd_set_error('paymos_config_failed', __('Paymos payment error: configuration is invalid.', 'paymos-easy-digital-downloads'));
            self::sendBackToCheckout($purchaseData, $lock);
            return;
        }

        $invoiceId = isset($invoice['invoice_id']) && is_string($invoice['invoice_id']) ? $invoice['invoice_id'] : '';
        $paymentUrl = isset($invoice['payment_url']) && is_string($invoice['payment_url']) ? $invoice['payment_url'] : '';
        if ($invoiceId === '' || !self::isPaymentUrlAllowed($paymentUrl)) {
            $lock->assertOwned();
            PaymentRepository::updateStatus((int) $paymentId, 'failed');
            edd_set_error('paymos_invoice_response_invalid', __('Paymos payment error: invalid invoice response.', 'paymos-easy-digital-downloads'));
            self::sendBackToCheckout($purchaseData, $lock);
            return;
        }

        $existingInvoiceId = PaymentRepository::getMeta($paymentId, '_paymos_invoice_id');
        if ($existingInvoiceId !== '' && $existingInvoiceId !== $invoiceId) {
            throw new \RuntimeException('Paymos idempotent create returned a different invoice.');
        }
        $lock->assertOwned();
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_invoice_id', $invoiceId);
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_creation_intent', 'bound');
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_external_order_id', $externalOrderId);
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_payment_url', $paymentUrl);
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_environment', $environment);
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_project_id', (string) $config['project_id']);
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_invoice_amount', $amount);
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_invoice_currency', strtoupper($currency));
        // The status of THIS invoice. The mapper ignores every event after a
        // final status (PaymentMapper::apply), so a payment EDD resumes must not
        // carry the final status of an invoice it had before.
        PaymentRepository::updateMeta((int) $paymentId, '_paymos_observed_status', isset($invoice['status']) && is_scalar($invoice['status']) ? (string) $invoice['status'] : '');
        PaymentRepository::insertNote((int) $paymentId, sprintf(/* translators: %s: Paymos invoice identifier. */ __('Paymos invoice created: %s', 'paymos-easy-digital-downloads'), $invoiceId));

        if (function_exists('edd_empty_cart')) {
            edd_empty_cart();
        }

        Logger::info('Paymos invoice created.', array(
            'payment_id' => (string) $paymentId,
            'invoice_id' => $invoiceId,
            'environment' => $environment,
        ));

        // exit does not execute PHP finally blocks; release before redirect.
        $lock->release();
        self::redirect($paymentUrl);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function client(array $config, $environment)
    {
        if (self::$clientFactory !== null) {
            return call_user_func(self::$clientFactory, $environment, $config);
        }

        return ClientFactory::create($config);
    }

    /**
     * @return array<string, mixed>
     */
    private static function activeEnvironmentConfig($environment)
    {
        $config = Config::environment_config($environment);
        foreach (array('api_key', 'api_secret', 'project_id', 'base_url') as $required) {
            if (!isset($config[$required]) || !is_scalar($config[$required]) || trim((string) $config[$required]) === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic exception is caught and logged, never rendered as HTML.
                throw new \RuntimeException('Paymos connected credentials are missing ' . $required . ' for ' . (string) $environment . '.');
            }
        }

        return $config;
    }

    private static function option($key, $default = '')
    {
        return function_exists('edd_get_option') ? edd_get_option($key, $default) : $default;
    }

    /**
     * @param array<int, array<string, mixed>>|null $products
     */
    private static function prepareIntent($paymentId, $environment, array $config, $amount, $currency, $clientId, ?array $products, WordPressOrderLock $lock)
    {
        $existing = PaymentRepository::getMeta($paymentId, '_paymos_external_order_id');
        $same = $existing !== ''
            && PaymentRepository::getMeta($paymentId, '_paymos_environment') === $environment
            && PaymentRepository::getMeta($paymentId, '_paymos_project_id') === (string) $config['project_id']
            && AmountGuard::amountsEqual(PaymentRepository::getMeta($paymentId, '_paymos_invoice_amount'), $amount)
            && PaymentRepository::getMeta($paymentId, '_paymos_invoice_currency') === $currency;
        if ($same) {
            return $existing;
        }
        if ($existing !== '') {
            $oldEnvironment = PaymentRepository::getMeta($paymentId, '_paymos_environment');
            $oldConfig = self::activeEnvironmentConfig($oldEnvironment);
            $oldClient = self::client($oldConfig, $oldEnvironment);
            $oldInvoiceId = PaymentRepository::getMeta($paymentId, '_paymos_invoice_id');
            if ($oldInvoiceId === '' && PaymentRepository::getMeta($paymentId, '_paymos_creation_intent') === 'pending') {
                $oldPayload = array(
                    'project_id' => PaymentRepository::getMeta($paymentId, '_paymos_project_id'),
                    'amount' => PaymentRepository::getMeta($paymentId, '_paymos_invoice_amount'),
                    'currency' => PaymentRepository::getMeta($paymentId, '_paymos_invoice_currency'),
                    'external_order_id' => $existing,
                );
                $oldClientId = PaymentRepository::getMeta($paymentId, '_paymos_client_id');
                if ($oldClientId !== '') {
                    $oldPayload['client_id'] = $oldClientId;
                }
                $oldProducts = self::decodeCreationProducts(PaymentRepository::getMeta($paymentId, self::CREATION_PRODUCTS_META));
                if ($oldProducts !== null) {
                    $oldPayload['products'] = $oldProducts;
                }
                $old = $oldClient->invoices()->create($oldPayload);
                $oldInvoiceId = isset($old['invoice_id']) && is_string($old['invoice_id']) ? $old['invoice_id'] : '';
            }
            $closed = (new InvoiceReplacement($oldClient))->close($oldInvoiceId);
            $lock->assertOwned();
            if (!$closed->isClosed()) {
                throw new \RuntimeException('Paymos previous invoice needs manual review.');
            }
            PaymentRepository::updateMeta($paymentId, '_paymos_invoice_id', $oldInvoiceId);
        }
        return self::storeNewIntent($paymentId, $environment, $config, $amount, $currency, $clientId, $products, $lock);
    }

    /**
     * @param array<int, array<string, mixed>>|null $products
     */
    private static function storeNewIntent($paymentId, $environment, array $config, $amount, $currency, $clientId, ?array $products, WordPressOrderLock $lock)
    {
        $lock->assertOwned();
        PaymentRepository::archiveInvoiceBinding($paymentId);
        $external = 'edd_' . (int) $paymentId . '_' . bin2hex(random_bytes(16));
        $lock->assertOwned();
        // Durable intent precedes POST, including when the response is lost.
        if (function_exists('edd_update_order')) {
            edd_update_order((int) $paymentId, array('mode' => $environment === 'live' ? 'live' : 'test'));
            PaymentRepository::refresh($paymentId);
        }
        PaymentRepository::updateMeta($paymentId, '_paymos_external_order_id', $external);
        PaymentRepository::updateMeta($paymentId, '_paymos_environment', $environment);
        PaymentRepository::updateMeta($paymentId, '_paymos_project_id', (string) $config['project_id']);
        PaymentRepository::updateMeta($paymentId, '_paymos_invoice_amount', $amount);
        PaymentRepository::updateMeta($paymentId, '_paymos_invoice_currency', $currency);
        PaymentRepository::updateMeta($paymentId, '_paymos_invoice_id', '');
        PaymentRepository::updateMeta($paymentId, '_paymos_client_id', (string) $clientId);
        PaymentRepository::updateMeta($paymentId, self::CREATION_PRODUCTS_META, self::encodeCreationProducts($products));
        PaymentRepository::updateMeta($paymentId, '_paymos_applied_status', '');
        PaymentRepository::updateMeta($paymentId, '_paymos_last_status', '');
        PaymentRepository::updateMeta($paymentId, '_paymos_creation_intent', 'pending');
        return $external;
    }

    /**
     * Encode normalized products as pure ASCII base64(JSON) safe for WordPress post meta.
     *
     * @param array<int, array<string, mixed>>|null $products
     */
    private static function encodeCreationProducts(?array $products): string
    {
        if ($products === null || $products === array()) {
            return '';
        }

        return base64_encode(json_encode($products, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Strict decoder shared by Gateway and WebhookController for `_paymos_creation_products`.
     *
     * @param mixed $encoded
     * @return array<int, array<string, mixed>>|null
     */
    public static function decodeCreationProducts($encoded): ?array
    {
        if (!is_string($encoded) || $encoded === '') {
            return null;
        }
        if (preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/', $encoded) !== 1 || (strlen($encoded) % 4) !== 0) {
            return null;
        }
        $json = base64_decode($encoded, true);
        if (!is_string($json) || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return null;
        }

        $count = count($decoded);
        if ($count < 1 || $count > InvoicePresentation::MAX_ITEMS || array_values($decoded) !== $decoded) {
            return null;
        }

        $allowedKeys = array('title', 'quantity', 'unit_amount', 'description');
        foreach ($decoded as $index => $item) {
            if (!is_array($item)) {
                return null;
            }
            // Remove only the retired key from this decoded copy, never from persisted base64 JSON.
            unset($item['image_url']);
            if (array_diff(array_keys($item), $allowedKeys)) {
                return null;
            }
            if (!isset($item['title']) || !is_string($item['title']) || preg_match('//u', $item['title']) !== 1
                || trim($item['title']) === '' || strpos($item['title'], "\0") !== false) {
                return null;
            }
            if (!isset($item['quantity']) || !is_int($item['quantity']) || $item['quantity'] < 1 || $item['quantity'] > 2147483647) {
                return null;
            }
            if (!isset($item['unit_amount']) || !is_string($item['unit_amount']) || strlen($item['unit_amount']) > 39
                || preg_match('/\A(?:0|[1-9][0-9]{0,19})(?:\.[0-9]{1,18})?\z/', $item['unit_amount']) !== 1) {
                return null;
            }
            if (array_key_exists('description', $item) && (!is_string($item['description']) || preg_match('//u', $item['description']) !== 1
                || trim($item['description']) === '' || strpos($item['description'], "\0") !== false)) {
                return null;
            }
            $decoded[$index] = $item;
        }

        return $decoded;
    }

    /**
     * Extract normalized product line items from EDD purchase data or return null.
     *
     * @param array<string, mixed> $purchaseData
     * @return array<int, array<string, mixed>>|null
     */
    private static function extractProducts(array $purchaseData): ?array
    {
        if (!isset($purchaseData['cart_details']) || !is_iterable($purchaseData['cart_details'])) {
            return null;
        }

        $candidates = array();
        foreach ($purchaseData['cart_details'] as $item) {
            if (!is_array($item)) {
                return null;
            }
            if (isset($item['type']) && is_string($item['type'])
                && in_array(strtolower(trim($item['type'])), array('shipping', 'discount', 'tax', 'fee', 'note'), true)) {
                continue;
            }

            $title = isset($item['name']) && is_string($item['name']) ? $item['name'] : null;
            if ($title !== null && function_exists('strip_shortcodes')) {
                $title = strip_shortcodes($title);
            }

            $quantity = array_key_exists('quantity', $item) ? $item['quantity'] : null;
            $unitAmount = self::formatCartItemUnitAmount($item);

            $downloadId = self::cartItemDownloadId($item);
            $description = self::cartItemDescription($item, $downloadId);

            $candidates[] = array(
                'title' => $title,
                'description' => $description,
                'quantity' => $quantity,
                'unit_amount' => $unitAmount,
            );
        }

        return InvoicePresentation::normalizeProducts($candidates);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function formatCartItemUnitAmount(array $item): ?string
    {
        if (!array_key_exists('item_price', $item)) {
            return null;
        }
        $raw = $item['item_price'];
        if (is_string($raw)) {
            return trim($raw);
        }
        if (is_int($raw)) {
            return (string) $raw;
        }
        if (is_float($raw)) {
            if (!is_finite($raw)) {
                return null;
            }
            if ($raw < 0.0) {
                return '-1';
            }
            if ($raw == 0.0) {
                return '0';
            }
            $formatted = self::shortestDecimal($raw);
            if ($formatted === '' || $formatted === '0') {
                return null;
            }
            return $formatted;
        }
        return null;
    }

    /**
     * The shortest plain decimal (up to 18 places) that reads back as the same
     * float. json_encode() gave the same digits only with the default
     * serialize_precision=-1; a host on the legacy 17 printed 19.99 as
     * 19.989999999999998. number_format() ignores both that setting and the
     * locale.
     */
    private static function shortestDecimal(float $raw): string
    {
        $exponent = (int) floor(log10($raw));
        $candidate = '';
        for ($digits = 15; $digits <= 17; $digits++) {
            $candidate = number_format($raw, min(18, max(0, $digits - 1 - $exponent)), '.', '');
            if ((float) $candidate === $raw) {
                break;
            }
        }

        return strpos($candidate, '.') === false ? $candidate : rtrim(rtrim($candidate, '0'), '.');
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function cartItemDownloadId(array $item): int
    {
        if (isset($item['id']) && is_numeric($item['id'])) {
            return (int) $item['id'];
        }
        if (isset($item['item_number']['id']) && is_numeric($item['item_number']['id'])) {
            return (int) $item['item_number']['id'];
        }
        return 0;
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function cartItemDescription(array $item, int $downloadId): ?string
    {
        $description = null;
        if (isset($item['description']) && is_string($item['description'])) {
            $description = $item['description'];
        } elseif ($downloadId > 0 && function_exists('get_post')) {
            $post = get_post($downloadId);
            if (is_object($post)) {
                if (isset($post->post_excerpt) && is_string($post->post_excerpt) && trim($post->post_excerpt) !== '') {
                    $description = $post->post_excerpt;
                } elseif (isset($post->post_content) && is_string($post->post_content) && trim($post->post_content) !== '') {
                    $description = $post->post_content;
                }
            }
        }

        if ($description !== null && function_exists('strip_shortcodes')) {
            $description = strip_shortcodes($description);
        }

        return $description;
    }

    private static function assertCreatedInvoice(array $invoice, $expectedId)
    {
        $id = isset($invoice['invoice_id']) && is_string($invoice['invoice_id']) ? $invoice['invoice_id'] : '';
        $status = isset($invoice['status']) && is_string($invoice['status']) ? $invoice['status'] : '';
        if ($id === '' || ($expectedId !== '' && $expectedId !== $id)
            || !in_array($status, array('awaiting_client', 'awaiting_payment', 'confirming', 'underpaid_waiting', 'paid', 'paid_over', 'expired', 'cancelled', 'underpaid'), true)) {
            throw new \RuntimeException('Paymos invoice response cannot be safely matched to the purchase.');
        }
    }

    private static function isPaymentUrlAllowed($url)
    {
        $parts = wp_parse_url((string) $url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        return strtolower($parts['host']) === 'checkout.paymos.io';
    }

    /**
     * @param array<string, mixed> $purchaseData
     */
    private static function clientId(array $purchaseData)
    {
        if (isset($purchaseData['user_info']['id']) && trim((string) $purchaseData['user_info']['id']) !== '' && (string) $purchaseData['user_info']['id'] !== '0') {
            return (string) $purchaseData['user_info']['id'];
        }

        if (isset($purchaseData['user_id']) && trim((string) $purchaseData['user_id']) !== '' && (string) $purchaseData['user_id'] !== '0') {
            return (string) $purchaseData['user_id'];
        }

        return '';
    }

    private static function sendBackToCheckout(array $purchaseData, ?WordPressOrderLock $lock = null)
    {
        // EDD can exit here: finally is not executed by PHP exit.
        if ($lock !== null) {
            $lock->release();
        }
        $gateway = isset($purchaseData['post_data']['edd-gateway']) ? (string) $purchaseData['post_data']['edd-gateway'] : self::ID;
        if (function_exists('edd_send_back_to_checkout')) {
            edd_send_back_to_checkout('?payment-mode=' . rawurlencode($gateway));
        }
    }

    private static function redirect($url)
    {
        // The HTTPS checkout host was checked against the configured API origin.
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Hosted checkout intentionally uses a separately validated external host.
        wp_redirect($url);
        if (!defined('PAYMOS_EDD_TESTING')) {
            exit;
        }
    }

    private static function config_status_html()
    {
        $mode = Config::mode();
        $rows = array(
            __('Active mode', 'paymos-easy-digital-downloads') => $mode,
            __('Sandbox', 'paymos-easy-digital-downloads') => Config::has_environment('sandbox') ? __('Configured', 'paymos-easy-digital-downloads') : __('Missing', 'paymos-easy-digital-downloads'),
            __('Live', 'paymos-easy-digital-downloads') => Config::has_environment('live') ? __('Configured', 'paymos-easy-digital-downloads') : __('Missing', 'paymos-easy-digital-downloads'),
            __('Active API key', 'paymos-easy-digital-downloads') => Config::masked_api_key($mode),
            __('Project ID', 'paymos-easy-digital-downloads') => self::projectId($mode),
        );

        $html = '<table class="widefat striped">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><th style="width: 180px;">' . esc_html($label) . '</th><td><code>' . esc_html((string) ($value === '' ? __('Missing', 'paymos-easy-digital-downloads') : $value)) . '</code></td></tr>';
        }

        return $html . '</table>';
    }

    private static function projectId($environment)
    {
        $config = Config::environment_config($environment);
        return isset($config['project_id']) && is_scalar($config['project_id']) ? (string) $config['project_id'] : '';
    }

    public static function formatAmount($amount)
    {
        $normalized = AmountGuard::normalizeDecimal($amount);
        if ($normalized === null) {
            throw new \RuntimeException('Paymos purchase amount is invalid.');
        }
        return $normalized;
    }

    public static function set_client_factory_for_tests($factory)
    {
        self::$clientFactory = $factory;
    }
}
