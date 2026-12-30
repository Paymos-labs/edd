<?php

declare(strict_types=1);

namespace PaymosEasyDigitalDownloads;

use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Http\RequestDeadline;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Plugin\WordPressOrderLock;
use Paymos\Webhook\MultiEnvironmentWebhookVerifier;
use Paymos\Webhook\WebhookEvent;

defined('ABSPATH') || exit;

final class WebhookController
{
    /** @var callable|null */
    private static $clientFactory;

    public static function register_routes()
    {
        register_rest_route('paymos-edd/v1', '/webhook', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'handle'),
            'permission_callback' => '__return_true',
        ));
    }

    public static function handle(\WP_REST_Request $request, ?RefundAdapter $refunds = null)
    {
        if (!function_exists('edd_get_order')) {
            Logger::error('Paymos webhook received while Easy Digital Downloads is unavailable.');
            return new \WP_REST_Response(array('error' => 'edd_unavailable'), 503);
        }

        $secrets = Config::webhook_secrets();
        if (count($secrets) === 0) {
            Logger::error('Paymos webhook received but webhook secrets are not configured.');
            return new \WP_REST_Response(array('error' => 'not_configured'), 500);
        }

        $eventStore = new EventStore();

        try {
            $verified = (new MultiEnvironmentWebhookVerifier($secrets, $eventStore))
                ->process($request->get_header('x-webhook-signature'), (string) $request->get_body());
            $environment = $verified->environment();
            $event = $verified->event();

            if (strpos($event->type(), 'withdrawal.') === 0 && ($event->toArray()['data']['type'] ?? '') === 'refund') {
                ($refunds ?: new RefundAdapter())->callback($event->toArray()['data'], $environment);
                $eventStore->commit();
                return new \WP_REST_Response(array('ok' => true), 200);
            }

            if (!$event->isInvoiceEvent()) {
                $eventStore->commit();
                return new \WP_REST_Response(array('ok' => true, 'ignored' => true), 200);
            }

            self::assertPayloadEnvironment($event, $environment);
            $outcome = self::applyEvent($event, $environment);
            $eventStore->commit();
            if ($outcome === 'environment_mismatch') {
                return new \WP_REST_Response(array('ok' => true, 'environment_mismatch' => true), 200);
            }
        } catch (DuplicateEventException $e) {
            Logger::info('Paymos duplicate webhook ignored.');
            return new \WP_REST_Response(array('ok' => true, 'duplicate' => true), 200);
        } catch (EventInProgressException $e) {
            // Another delivery of this event holds the lock and has not finished.
            // Not a duplicate: a 2xx would mark it delivered even if that delivery
            // then fails. 409 makes the server retry; the lock is not ours to drop.
            Logger::info('Paymos webhook is still being processed by another delivery.');
            try {
                $eventStore->release();
            } catch (\Throwable $releaseError) {
                Logger::error('Paymos event reservation could not be released: ' . $releaseError->getMessage());
            }
            return new \WP_REST_Response(array('error' => 'in_progress'), 409);
        } catch (SignatureMismatchException $e) {
            Logger::error('Paymos webhook signature mismatch.');
            return new \WP_REST_Response(array('error' => 'bad_signature'), 401);
        } catch (TimestampSkewException $e) {
            Logger::error('Paymos webhook timestamp skew.');
            return new \WP_REST_Response(array('error' => 'bad_timestamp'), 401);
        } catch (EventStorageException $e) {
            try { $eventStore->release(); } catch (\Throwable $releaseError) { /* Preserve the storage failure. */ }
            Logger::error('Paymos event storage failed: ' . $e->getMessage());
            return new \WP_REST_Response(array('error' => 'storage_failed'), 500);
        } catch (\Throwable $e) {
            try {
                $eventStore->release();
            } catch (\Throwable $releaseError) {
                Logger::error('Paymos event reservation could not be released.');
            }
            Logger::error('Paymos webhook processing failed: ' . $e->getMessage());
            return new \WP_REST_Response(array('error' => 'processing_failed'), 400);
        }

        return new \WP_REST_Response(array('ok' => true), 200);
    }

    private static function applyEvent(WebhookEvent $event, $environment)
    {
        $paymentId = PaymentRepository::paymentIdFromExternalOrderId($event->externalOrderId());
        if ($paymentId <= 0) {
            throw new \RuntimeException('EDD payment id could not be parsed from Paymos external order id.');
        }

        $lock = new WordPressOrderLock('paymos-edd', $paymentId);
        if (!$lock->acquire()) {
            throw new EventInProgressException('Paymos payment is already being processed.');
        }
        $deadline = RequestDeadline::fromNow(ClientFactory::WEBHOOK_BUDGET_SECONDS);
        try {
            $lock->assertOwned();
            PaymentRepository::refresh($paymentId);
            PaymentRepository::assertPaymosPayment($paymentId);
            // Current pending intents recover by exact POST below; a missing invoice ID
            // does not make their late-payment event a historical generation.
            if ($event->type() === 'invoice.paid_late'
                && PaymentRepository::getMeta($paymentId, '_paymos_external_order_id') !== $event->externalOrderId()) {
                $binding = PaymentRepository::historicalInvoiceBinding($paymentId, $event->invoiceId());
                if (($binding['environment'] ?? '') !== $environment
                    || ($binding['external_order_id'] ?? '') !== $event->externalOrderId()
                    || !(new InvoiceReverseVerifier(self::client($environment, $deadline)))->verify($event, $binding)->isVerified()) {
                    throw new \RuntimeException('Paymos historical invoice verification failed.');
                }
                $activeMode = Config::mode();
                $paymentEnv = PaymentRepository::getMeta($paymentId, '_paymos_environment');
                if (!EnvironmentGuard::isSettlementAllowed((string) ($binding['environment'] ?? ''), $activeMode)
                    || !EnvironmentGuard::isSettlementAllowed($environment, $activeMode)
                    || ($paymentEnv !== '' && !EnvironmentGuard::isSettlementAllowed($paymentEnv, $activeMode))) {
                    Logger::info('Paymos EDD historical paid_late webhook blocked due to environment mismatch.', array(
                        'payment_id' => (string) $paymentId,
                        'binding_environment' => (string) ($binding['environment'] ?? ''),
                        'payment_environment' => $paymentEnv,
                        'webhook_environment' => (string) $environment,
                        'active_mode' => $activeMode,
                    ));
                    return 'environment_mismatch';
                }
                $lock->assertOwned();
                (new PaymentMapper())->apply($paymentId, $event->toArray(), $lock);
                return 'ok';
            }
            self::assertPaymentMatchesEvent($paymentId, $event, $environment, $lock, $deadline);
            self::reverseVerifyTerminalEvent($event, $paymentId, $environment, $deadline);

            $activeMode = Config::mode();
            $paymentEnv = PaymentRepository::getMeta($paymentId, '_paymos_environment');
            $isMismatch = !EnvironmentGuard::isSettlementAllowed($paymentEnv, $activeMode)
                || !EnvironmentGuard::isSettlementAllowed($environment, $activeMode);

            $lock->assertOwned();
            (new PaymentMapper())->apply($paymentId, $event->toArray(), $lock);

            if ($isMismatch) {
                Logger::info('Paymos EDD webhook blocked due to environment mismatch.', array(
                    'payment_id' => (string) $paymentId,
                    'payment_environment' => $paymentEnv,
                    'webhook_environment' => (string) $environment,
                    'active_mode' => $activeMode,
                    'event_type' => $event->type(),
                ));
                return 'environment_mismatch';
            }

            return 'ok';
        } finally {
            $lock->release();
        }
    }

    private static function assertPaymentMatchesEvent($paymentId, WebhookEvent $event, $environment, WordPressOrderLock $lock, $deadline = null)
    {
        $paymentEnvironment = PaymentRepository::getMeta($paymentId, '_paymos_environment');
        if ($paymentEnvironment === '' || $paymentEnvironment !== (string) $environment) {
            throw new \RuntimeException('Paymos webhook environment does not match EDD payment environment.');
        }

        $paymentProjectId = PaymentRepository::getMeta($paymentId, '_paymos_project_id');
        if ($paymentProjectId === '' || $paymentProjectId !== $event->projectId()) {
            throw new \RuntimeException('Paymos webhook project does not match EDD payment project.');
        }
        $externalId = PaymentRepository::getMeta($paymentId, '_paymos_external_order_id');
        if ($externalId === '' || $externalId !== $event->externalOrderId()) {
            throw new \RuntimeException('Paymos webhook external id does not match EDD payment.');
        }
        $invoiceId = PaymentRepository::getMeta($paymentId, '_paymos_invoice_id');
        if ($invoiceId === '' && PaymentRepository::getMeta($paymentId, '_paymos_creation_intent') === 'pending'
            && EnvironmentGuard::isSettlementAllowed($paymentEnvironment, Config::mode())) {
            // Recover a lost response using our durable idempotency intent. The
            // callback's invoice ID is never adopted as independent evidence.
            $payload = array(
                'project_id' => $paymentProjectId,
                'external_order_id' => $externalId,
                'amount' => PaymentRepository::getMeta($paymentId, '_paymos_invoice_amount'),
                'currency' => PaymentRepository::getMeta($paymentId, '_paymos_invoice_currency'),
            );
            $clientId = PaymentRepository::getMeta($paymentId, '_paymos_client_id');
            if ($clientId !== '') {
                $payload['client_id'] = $clientId;
            }
            $products = Gateway::decodeCreationProducts(PaymentRepository::getMeta($paymentId, Gateway::CREATION_PRODUCTS_META));
            if ($products !== null) {
                $payload['products'] = $products;
            }
            $invoice = self::client($environment, $deadline)->invoices()->create($payload);
            $invoiceId = isset($invoice['invoice_id']) && is_string($invoice['invoice_id']) ? $invoice['invoice_id'] : '';
            $lock->assertOwned();
            if ($invoiceId !== '' && $invoiceId === $event->invoiceId()) {
                PaymentRepository::updateMeta($paymentId, '_paymos_invoice_id', $invoiceId);
                PaymentRepository::updateMeta($paymentId, '_paymos_creation_intent', 'bound');
            }
        }
        if ($invoiceId === '' || $invoiceId !== $event->invoiceId()) {
            throw new \RuntimeException('Paymos webhook invoice does not match EDD payment.');
        }
    }

    private static function assertPayloadEnvironment(WebhookEvent $event, $environment)
    {
        $payload = $event->toArray();
        $rawIsTest = isset($payload['data']) && is_array($payload['data']) && array_key_exists('is_test', $payload['data'])
            ? $payload['data']['is_test']
            : null;

        if (!EnvironmentGuard::matchesIsTest($rawIsTest, $environment)) {
            throw new \RuntimeException('Paymos webhook payload is_test does not strictly match environment.');
        }
    }

    private static function reverseVerifyTerminalEvent(WebhookEvent $event, $paymentId, $environment, $deadline = null)
    {
        if (!self::requiresReverseVerify($event)) {
            return;
        }

        $result = (new InvoiceReverseVerifier(self::client($environment, $deadline)))->verify($event, array(
            'invoice_id' => PaymentRepository::getMeta($paymentId, '_paymos_invoice_id'),
            'project_id' => PaymentRepository::getMeta($paymentId, '_paymos_project_id'),
            'external_order_id' => PaymentRepository::getMeta($paymentId, '_paymos_external_order_id'),
            'amount' => PaymentRepository::getMeta($paymentId, '_paymos_invoice_amount'),
            'currency' => PaymentRepository::getMeta($paymentId, '_paymos_invoice_currency'),
            'environment' => (string) $environment,
        ));

        if (!$result->isVerified()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic reason is caught and logged, never rendered as HTML.
            throw new \RuntimeException('Paymos reverse invoice verification failed: ' . $result->reason());
        }
    }

    private static function requiresReverseVerify(WebhookEvent $event)
    {
        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        return in_array($action, array(
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
            StatusMapper::ACTION_NOTE_PAID_LATE,
        ), true);
    }

    private static function client($environment, $deadline = null)
    {
        if (self::$clientFactory !== null) {
            return call_user_func(self::$clientFactory, $environment, $deadline);
        }

        $config = Config::environment_config($environment);
        foreach (array('api_key', 'api_secret', 'base_url') as $required) {
            if (!isset($config[$required]) || !is_scalar($config[$required]) || trim((string) $config[$required]) === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic exception is caught and logged, never rendered as HTML.
                throw new EventStorageException('Paymos connected credentials are missing ' . $required . ' for ' . (string) $environment . '.');
            }
        }

        return ClientFactory::createForWebhook($config, $deadline);
    }

    public static function set_client_factory_for_tests($factory)
    {
        self::$clientFactory = $factory;
    }
}
