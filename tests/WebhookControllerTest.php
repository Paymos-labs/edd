<?php

declare(strict_types=1);

use PaymosEasyDigitalDownloads\WebhookController;

function test_edd_webhook_database_failure_is_500_and_same_delivery_recovers()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();
    WebhookController::set_client_factory_for_tests(static function () { return paymos_edd_reverse_verify_client(); });
    $body = json_encode(paymos_edd_invoice_event('evt_db_retry', 'invoice.paid', 'paid'));
    $request = new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body)));
    $GLOBALS['wpdb']->fail = true;
    assertSameValue(500, WebhookController::handle($request)->get_status(), 'Infrastructure errors must not be reported as invalid payloads.');
    assertSameValue('pending', edd_get_payment_status(100), 'Unavailable storage cannot grant downloads.');
    $GLOBALS['wpdb']->fail = false;
    assertSameValue(200, WebhookController::handle($request)->get_status(), 'The same signed event recovers after storage returns.');
    assertSameValue(200, WebhookController::handle($request)->get_status(), 'Committed retries are successful duplicates.');
    assertSameValue(1, $GLOBALS['paymos_edd_completion_count'], 'Recovery completes exactly once.');
}

function test_edd_webhook_event_read_failure_is_500_not_a_busy_delivery()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();
    $store = new PaymosEasyDigitalDownloads\EventStore();
    $store->remember('evt_read_failure', 3600);
    $GLOBALS['wpdb']->failReads = true;
    $body = json_encode(paymos_edd_invoice_event('evt_read_failure', 'invoice.paid', 'paid'));
    $request = new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body)));
    assertSameValue(500, WebhookController::handle($request)->get_status(), 'A failed SQL SELECT is infrastructure failure, not a 409 owner conflict.');
    assertSameValue('pending', edd_get_payment_status(100), 'A read failure cannot complete payment.');
}

function test_edd_webhook_completes_paid_payment_after_signature_and_reverse_lookup()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client();
    });

    $body = json_encode(paymos_edd_invoice_event('evt_paid_1', 'invoice.paid', 'paid'));
    $request = new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body)));

    $response = WebhookController::handle($request);

    assertSameValue(200, $response->get_status(), 'Paid webhook should return 200.');
    assertSameValue('publish', $GLOBALS['paymos_edd_payments'][100]['status'], 'EDD payment should be completed (status key "publish").');
    assertSameValue('inv_123', $GLOBALS['paymos_edd_payments'][100]['transaction_id'], 'EDD transaction id should be invoice id when no transfer hash exists.');
}

function test_edd_webhook_does_not_roll_back_completed_payment_on_late_cancel()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client();
    });

    // First: a paid webhook completes the payment (stored as 'publish').
    $paidBody = json_encode(paymos_edd_invoice_event('evt_paid_rb', 'invoice.paid', 'paid'));
    WebhookController::handle(new WP_REST_Request($paidBody, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $paidBody))));
    assertSameValue('publish', $GLOBALS['paymos_edd_payments'][100]['status'], 'Precondition: payment completed.');

    // Then: a stale cancelled webhook arrives (and the API now reports cancelled,
    // so reverse-verify passes and the event reaches the mapper). The roll-back
    // guard MUST keep the payment complete — it regresses if status() reads a
    // localized label instead of the status key.
    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'cancelled',
            'is_test' => true,
            'order' => array('external_id' => 'edd_100_abc123', 'amount' => '100', 'currency' => 'USD'),
        ));
    });
    $cancelBody = json_encode(paymos_edd_invoice_event('evt_cancel_rb', 'invoice.cancelled', 'cancelled'));
    $response = WebhookController::handle(new WP_REST_Request($cancelBody, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $cancelBody))));

    assertSameValue(200, $response->get_status(), 'Late cancel webhook should still return 200.');
    assertSameValue('publish', $GLOBALS['paymos_edd_payments'][100]['status'], 'Roll-back guard must keep a completed payment complete after a late cancel.');
}

function test_edd_webhook_persists_tx_hash_and_explorer_url()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client();
    });

    $body = json_encode(paymos_edd_invoice_event('evt_paid_tx', 'invoice.paid', 'paid', array(
        'data' => array(
            'payment' => array(
                'transfers' => array(
                    array('tx_hash' => '0xconfirming', 'status' => 'confirming'),
                    array('tx_hash' => '0xconfirmed', 'status' => 'confirmed', 'explorer_url' => 'https://etherscan.io/tx/0xconfirmed'),
                ),
            ),
        ),
    )));
    $response = WebhookController::handle(new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body))));

    assertSameValue(200, $response->get_status(), 'Paid webhook with transfers should return 200.');
    assertSameValue('0xconfirmed', PaymosEasyDigitalDownloads\PaymentRepository::getMeta(100, '_paymos_tx_hash'), 'Confirmed tx hash must be persisted as meta.');
    assertSameValue('https://etherscan.io/tx/0xconfirmed', PaymosEasyDigitalDownloads\PaymentRepository::getMeta(100, '_paymos_explorer_url'), 'Confirmed transfer explorer url must be persisted as meta.');
    assertSameValue('0xconfirmed', $GLOBALS['paymos_edd_payments'][100]['transaction_id'], 'Transaction id must be the confirmed tx hash.');
}

function test_edd_webhook_rejects_bad_signature()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();

    $body = json_encode(paymos_edd_invoice_event('evt_bad_sig', 'invoice.paid', 'paid'));
    $request = new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('wrong_secret', $body)));

    $response = WebhookController::handle($request);

    assertSameValue(401, $response->get_status(), 'Bad signature should return 401.');
    assertSameValue('pending', $GLOBALS['paymos_edd_payments'][100]['status'], 'Bad signature must not update payment.');
}

function test_edd_webhook_duplicate_event_is_idempotent()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client();
    });

    $body = json_encode(paymos_edd_invoice_event('evt_dup', 'invoice.paid', 'paid'));
    $signature = paymos_edd_signed_header('whsec_sandbox', $body);

    $first = WebhookController::handle(new WP_REST_Request($body, array('x-webhook-signature' => $signature)));
    $second = WebhookController::handle(new WP_REST_Request($body, array('x-webhook-signature' => $signature)));

    assertSameValue(200, $first->get_status(), 'First webhook should succeed.');
    assertSameValue(200, $second->get_status(), 'Duplicate webhook should still return 200.');
    assertSameValue(true, isset($second->data['duplicate']), 'Second webhook should be marked duplicate.');
}

function test_edd_webhook_keeps_payment_pending_on_amount_mismatch()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();
    $GLOBALS['paymos_edd_payments'][100]['price'] = '120.00';

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client();
    });

    $body = json_encode(paymos_edd_invoice_event('evt_amount_mismatch', 'invoice.paid', 'paid'));
    $request = new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body)));

    $response = WebhookController::handle($request);

    assertSameValue(400, $response->get_status(), 'Mismatched paid invoice must stay retryable.');
    assertSameValue('pending', $GLOBALS['paymos_edd_payments'][100]['status'], 'Amount mismatch should not complete payment.');
    assertSameValue('yes', $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_amount_mismatch'], 'Amount mismatch should be recorded.');
}

function test_edd_webhook_cancelled_invoice_marks_payment_abandoned()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'cancelled',
            'is_test' => true,
            'order' => array(
                'external_id' => 'edd_100_abc123',
                'amount' => '100',
                'currency' => 'USD',
            ),
        ));
    });

    $body = json_encode(paymos_edd_invoice_event('evt_cancelled', 'invoice.cancelled', 'cancelled'));
    $request = new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body)));

    $response = WebhookController::handle($request);

    assertSameValue(200, $response->get_status(), 'Cancelled webhook should return 200.');
    assertSameValue('abandoned', $GLOBALS['paymos_edd_payments'][100]['status'], 'Cancelled invoice must map to the valid EDD status "abandoned", never "cancelled".');
}

function test_edd_webhook_expired_invoice_marks_payment_abandoned()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'expired',
            'is_test' => true,
            'order' => array(
                'external_id' => 'edd_100_abc123',
                'amount' => '100',
                'currency' => 'USD',
            ),
        ));
    });

    $body = json_encode(paymos_edd_invoice_event('evt_expired', 'invoice.expired', 'expired'));
    $request = new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body)));

    $response = WebhookController::handle($request);

    assertSameValue(200, $response->get_status(), 'Expired webhook should return 200.');
    assertSameValue('abandoned', $GLOBALS['paymos_edd_payments'][100]['status'], 'Expired invoice should map to "abandoned".');
}

function paymos_edd_seed_payment()
{
    paymos_edd_write_generated_config("array(
        'environments' => array(
            'sandbox' => array(
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
                'base_url' => 'https://api.paymos.test',
            ),
        ),
    )");

    $GLOBALS['paymos_edd_payments'][100] = array(
        'id' => 100,
        'price' => '100.00',
        'currency' => 'USD',
        'status' => 'pending',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][100] = array(
        '_paymos_invoice_id' => 'inv_123',
        '_paymos_external_order_id' => 'edd_100_abc123',
        '_paymos_environment' => 'sandbox',
        '_paymos_project_id' => 'prj_123',
        '_paymos_invoice_amount' => '100.00',
        '_paymos_invoice_currency' => 'USD',
    );
}

function test_edd_webhook_answers_409_while_the_event_is_still_being_processed()
{
    // BUG-103: another delivery of this event holds the lock and has not
    // finished. A 200 "duplicate" would mark it delivered — lost if that
    // delivery then fails. Answer 409 and leave the lock alone.
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();
    $owner = new PaymosEasyDigitalDownloads\EventStore();
    assertTrueValue($owner->remember('evt_inflight', 3600), 'First worker reserves the event.');

    $body = json_encode(paymos_edd_invoice_event('evt_inflight', 'invoice.paid', 'paid'));
    $response = WebhookController::handle(new WP_REST_Request($body, array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body))));

    assertSameValue(409, $response->get_status(), 'an event still in flight must be answered non-2xx so the server retries.');
    assertSameValue('processing', $GLOBALS['wpdb']->rows[md5('evt_inflight')]['status'], 'Retry must not release another owner reservation.');
    $owner->release();
    assertSameValue('pending', $GLOBALS['paymos_edd_payments'][100]['status'], 'nothing may be applied while the event is in flight.');
}

function test_edd_webhook_pending_intent_recovery_replays_exact_decoded_creation_products()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();
    $products = array(
        array(
            'title' => 'Edition "Alpha" \\ <1>',
            'quantity' => 2,
            'unit_amount' => '15.00',
            'description' => "Line 1\nLine 2 — Ω 🚀",
            'image_url' => 'https://shop.example/alpha.webp',
        ),
        array(
            'title' => 'Notebook',
            'quantity' => 1,
            'unit_amount' => '12.50',
        ),
    );
    $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_invoice_id'] = '';
    $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_creation_intent'] = 'pending';
    $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_client_id'] = '77';
    $GLOBALS['paymos_edd_payment_meta'][100][PaymosEasyDigitalDownloads\Gateway::CREATION_PRODUCTS_META] = base64_encode(
        json_encode($products, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    );

    $savedMeta = $GLOBALS['paymos_edd_payment_meta'][100][PaymosEasyDigitalDownloads\Gateway::CREATION_PRODUCTS_META];
    $expectedProducts = $products;
    unset($expectedProducts[0]['image_url']);

    $event = paymos_edd_invoice_event('evt_pending_products', 'invoice.paid', 'paid');
    $invoice = paymos_edd_api_invoice($event);
    $transport = new Paymos\Http\MockTransport(array(
        new Paymos\Http\HttpResponse(200, json_encode($invoice), array('content-type' => 'application/json')),
        new Paymos\Http\HttpResponse(200, json_encode($invoice), array('content-type' => 'application/json')),
    ));
    $client = new Paymos\Client(new Paymos\ClientConfig('pk_test', 'sk_test', 'https://api.paymos.test', 30), $transport);
    WebhookController::set_client_factory_for_tests(static function () use ($client) {
        return $client;
    });

    $response = paymos_edd_deliver($event);
    assertSameValue(200, $response->get_status(), 'Pending intent with encoded products recovers and completes.');
    $requests = $transport->requests();
    assertSameValue(array('POST', 'GET'), array_column($requests, 'method'), 'Webhook recovery runs independent POST then reverse GET.');
    $recoveredPayload = json_decode((string) $requests[0]['body'], true);
    assertSameValue('77', $recoveredPayload['client_id'], 'Recovered POST retains client_id.');
    assertSameValue($expectedProducts, $recoveredPayload['products'], 'Recovered POST removes only the historical image key and preserves special characters and Unicode.');
    assertSameValue($savedMeta, $GLOBALS['paymos_edd_payment_meta'][100][PaymosEasyDigitalDownloads\Gateway::CREATION_PRODUCTS_META], 'Webhook recovery must not rewrite historical base64 products meta.');
    assertSameValue('prj_123', $recoveredPayload['project_id'], 'Webhook recovery retains the stored project.');
    assertSameValue('edd_100_abc123', $recoveredPayload['external_order_id'], 'Webhook recovery retains the stored external identity.');
    assertSameValue('100.00', $recoveredPayload['amount'], 'Webhook recovery retains the exact stored amount.');
    assertSameValue('USD', $recoveredPayload['currency'], 'Webhook recovery retains the stored currency.');
    assertSameValue('publish', edd_get_payment_status(100), 'Recovered order completes.');
}

function test_edd_webhook_pending_intent_ignores_legacy_missing_or_corrupt_products_meta()
{
    foreach (array('missing' => '', 'corrupt_raw_json' => '[{"title":"X","quantity":1,"unit_amount":"100.00"}]') as $case => $metaValue) {
        paymos_edd_reset_test_state();
        paymos_edd_seed_payment();
        $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_invoice_id'] = '';
        $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_creation_intent'] = 'pending';
        if ($metaValue !== '') {
            $GLOBALS['paymos_edd_payment_meta'][100][PaymosEasyDigitalDownloads\Gateway::CREATION_PRODUCTS_META] = $metaValue;
        }

        $event = paymos_edd_invoice_event('evt_pending_' . $case, 'invoice.paid', 'paid');
        $invoice = paymos_edd_api_invoice($event);
        $transport = new Paymos\Http\MockTransport(array(
            new Paymos\Http\HttpResponse(200, json_encode($invoice), array('content-type' => 'application/json')),
            new Paymos\Http\HttpResponse(200, json_encode($invoice), array('content-type' => 'application/json')),
        ));
        $client = new Paymos\Client(new Paymos\ClientConfig('pk_test', 'sk_test', 'https://api.paymos.test', 30), $transport);
        WebhookController::set_client_factory_for_tests(static function () use ($client) {
            return $client;
        });

        assertSameValue(200, paymos_edd_deliver($event)->get_status(), $case . ': webhook recovery completes safely.');
        $recoveredPayload = json_decode((string) $transport->requests()[0]['body'], true);
        assertSameValue(false, array_key_exists('products', $recoveredPayload), $case . ': must fall back to amount-only without sending unvalidated/missing products.');
    }
}

function test_edd_webhook_default_client_uses_client_factory_with_webhook_budget_and_timeout()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();
    $GLOBALS['paymos_edd_http_requests'] = array();
    $event = paymos_edd_invoice_event('evt_wp_webhook_factory', 'invoice.paid', 'paid');
    $invoice = paymos_edd_api_invoice($event);
    $GLOBALS['paymos_edd_remote_handler'] = static function ($url, $args) use ($invoice) {
        return array(
            'response' => array('code' => 200),
            'headers' => array('content-type' => 'application/json'),
            'body' => json_encode($invoice),
        );
    };

    $response = paymos_edd_deliver($event);
    assertSameValue(200, $response->get_status(), 'Webhook reverse verification succeeds through ClientFactory::createForWebhook.');
    assertSameValue(1, count($GLOBALS['paymos_edd_http_requests']), 'Reverse verify routes through WordPressTransport.');
    assertTrueValue(
        (float) $GLOBALS['paymos_edd_http_requests'][0][1]['timeout'] <= (float) PaymosEasyDigitalDownloads\ClientFactory::WEBHOOK_ATTEMPT_TIMEOUT_SECONDS,
        'Webhook reverse verification uses callback-bounded <= 4s attempt timeout.'
    );
    assertSameValue('publish', edd_get_payment_status(100), 'Verified order completes.');
}

function test_edd_webhook_in_progress_still_returns_409_when_event_release_throws()
{
    paymos_edd_reset_test_state();
    paymos_edd_seed_payment();
    // Hold the order mutex so WebhookController throws EventInProgressException AFTER acquiring its own event reservation.
    $orderLock = new Paymos\Plugin\WordPressOrderLock('paymos-edd', 100);
    assertTrueValue($orderLock->acquire(), 'Test holds order mutex.');
    // Sabotage DB after event remember so $eventStore->release() fails inside catch (EventInProgressException).
    $originalDb = $GLOBALS['wpdb'];
    $proxy = new class($originalDb) {
        private $inner;
        public $prefix = 'wp_';
        public $options = 'wp_options';
        public $last_error = '';
        public function __construct($inner) { $this->inner = $inner; }
        public function prepare($query, ...$args) { return $this->inner->prepare($query, ...$args); }
        public function get_charset_collate() { return ''; }
        public function get_row($q, $m = null) { return $this->inner->get_row($q, $m); }
        public function get_var($q) { return $this->inner->get_var($q); }
        public function query($q)
        {
            list($sql) = unserialize($q);
            if (strpos($sql, 'DELETE FROM') === 0 && strpos($sql, 'owner_token') !== false) {
                return false; // Force EventStorageException inside release().
            }
            return $this->inner->query($q);
        }
    };
    $GLOBALS['wpdb'] = $proxy;
    try {
        $event = paymos_edd_invoice_event('evt_release_fail_409', 'invoice.paid', 'paid');
        $response = paymos_edd_deliver($event);
        assertSameValue(409, $response->get_status(), 'Release failure inside EventInProgressException must still return 409 instead of 500/fatal.');
    } finally {
        $GLOBALS['wpdb'] = $originalDb;
        $orderLock->release();
    }
}

function test_edd_guards_handle_missing_edd_functions_gracefully()
{
    $script = sprintf(
        'define("ABSPATH", %s); define("PAYMOS_EDD_PLUGIN_DIR", %s); define("PAYMOS_EDD_PLUGIN_FILE", %s);'
        . ' require %s . "includes/Autoloader.php";'
        . ' spl_autoload_register(static function ($class) {'
        . '   $sdkPrefix = "Paymos\\\\";'
        . '   if (strncmp($class, $sdkPrefix, strlen($sdkPrefix)) === 0) {'
        . '     $rel = str_replace("\\\\", "/", substr($class, strlen($sdkPrefix)));'
        . '     $f = %s . "/php-sdk/src/" . $rel . ".php"; if (is_file($f)) { require $f; }'
        . '   }'
        . ' });'
        . ' PaymosEasyDigitalDownloads\Autoloader::register();'
        . ' class WP_REST_Request { public function get_body() { return "{}"; } public function get_header($n) { return ""; } }'
        . ' class WP_REST_Response { public $data; public $status; public function __construct($d, $s = 200) { $this->data = $d; $this->status = $s; } public function get_status() { return $this->status; } }'
        . ' function get_option($k, $d = false) { return $d; } function wp_unslash($v) { return $v; } function sanitize_text_field($v) { return trim((string) $v); }'
        . ' $resp = PaymosEasyDigitalDownloads\WebhookController::handle(new WP_REST_Request());'
        . ' $guard = PaymosEasyDigitalDownloads\RefundGuard::should_process_refund(true, 100);'
        . ' PaymosEasyDigitalDownloads\RefundAdapter::run();'
        . ' $_POST = array("order_id" => "100", "paymos_refund_token" => "tok_1234567890123456");'
        . ' PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax();'
        . ' $refundInputError = "";'
        . ' try { PaymosEasyDigitalDownloads\Gateway::refund_input(100, array()); } catch (RuntimeException $e) { $refundInputError = $e->getMessage(); }'
        . ' $store = new class extends PaymosEasyDigitalDownloads\RefundIntentStore { public function assertOwned() {} };'
        . ' $rp = new ReflectionProperty(PaymosEasyDigitalDownloads\RefundIntentStore::class, "paymentKey"); if (PHP_VERSION_ID < 80100) { $rp->setAccessible(true); } $rp->setValue($store, "100");'
        . ' $loaded = $store->loadOrder();'
        . ' echo json_encode(array("status" => $resp->get_status(), "error" => $resp->data["error"] ?? null, "guard" => $guard, "refund_input" => $refundInputError, "load_order" => $loaded));',
        var_export(__DIR__, true),
        var_export(PAYMOS_EDD_PLUGIN_DIR, true),
        var_export(PAYMOS_EDD_PLUGIN_FILE, true),
        var_export(PAYMOS_EDD_PLUGIN_DIR, true),
        var_export(dirname(dirname(__DIR__)), true)
    );
    $output = paymos_edd_run_php_subprocess($script);
    $decoded = json_decode($output, true);
    assertSameValue(503, $decoded['status'] ?? null, 'WebhookController must return HTTP 503 when EDD is unavailable.');
    assertSameValue('edd_unavailable', $decoded['error'] ?? null, 'WebhookController must report edd_unavailable.');
    assertSameValue(true, $decoded['guard'] ?? null, 'RefundGuard must pass through without fatal when EDD is inactive.');
    assertSameValue('refund_native_form_invalid', $decoded['refund_input'] ?? null, 'Gateway::refund_input must throw RuntimeException rather than fatal when EDD is inactive.');
    assertSameValue(false, $decoded['load_order'] ?? null, 'RefundIntentStore::loadOrder must return false when edd_get_order is unavailable.');
}

function test_edd_webhook_blocks_sandbox_paid_when_mode_is_live()
{
    paymos_edd_reset_test_state();
    paymos_edd_write_generated_config("array(
        'environments' => array(
            'sandbox' => array(
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
                'base_url' => 'https://api.paymos.test',
            ),
            'live' => array(
                'api_key' => 'pk_live_456',
                'api_secret' => 'sk_live_456',
                'project_id' => 'prj_live_456',
                'webhook_secret' => 'whsec_live',
                'base_url' => 'https://api.paymos.test',
            ),
        ),
    )");
    $GLOBALS['paymos_edd_options']['edd_settings']['paymos_mode'] = 'live';

    $GLOBALS['paymos_edd_payments'][100] = array(
        'id' => 100,
        'price' => '100.00',
        'currency' => 'USD',
        'status' => 'pending',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][100] = array(
        '_paymos_invoice_id' => 'inv_123',
        '_paymos_external_order_id' => 'edd_100_abc123',
        '_paymos_environment' => 'sandbox',
        '_paymos_project_id' => 'prj_123',
        '_paymos_invoice_amount' => '100.00',
        '_paymos_invoice_currency' => 'USD',
    );

    $GLOBALS['paymos_edd_payments'][101] = array(
        'id' => 101,
        'price' => '50.00',
        'currency' => 'USD',
        'status' => 'pending',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][101] = array(
        '_paymos_invoice_id' => 'inv_101',
        '_paymos_external_order_id' => 'edd_101_def456',
        '_paymos_environment' => 'sandbox',
        '_paymos_project_id' => 'prj_123',
        '_paymos_invoice_amount' => '50.00',
        '_paymos_invoice_currency' => 'USD',
    );

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client();
    });

    $body1 = json_encode(paymos_edd_invoice_event('evt_edd_sbx_in_live_1', 'invoice.paid', 'paid'));
    $res1 = WebhookController::handle(new WP_REST_Request($body1, array(
        'x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body1),
    )));

    assertSameValue(200, $res1->get_status(), 'Sandbox-in-live mismatch must return non-5xx HTTP 200.');
    assertSameValue(true, $res1->data['environment_mismatch'] ?? false, 'Response must report environment_mismatch=true.');
    assertSameValue('pending', edd_get_payment_status(100), 'Sandbox webhook in live mode must NEVER complete EDD payment.');
    assertSameValue(0, $GLOBALS['paymos_edd_completion_count'], 'Sandbox webhook in live mode must NEVER call complete.');
    assertSameValue('yes', $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_env_mismatch'] ?? '', 'Payment meta must record _paymos_env_mismatch=yes.');
    $notes = $GLOBALS['paymos_edd_payment_notes'][100] ?? array();
    assertSameValue(1, count($notes), 'Exactly one mismatch note must be recorded.');
    assertContainsValue('sandbox', $notes[0], 'Mismatch note must mention sandbox.');
    assertContainsValue('live', $notes[0], 'Mismatch note must mention live.');

    // Distinct second paid_over event must remain idempotent (no duplicate note, still pending).
    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid_over',
            'is_test' => true,
            'order' => array('external_id' => 'edd_100_abc123', 'amount' => '100', 'currency' => 'USD'),
        ));
    });
    $body2 = json_encode(paymos_edd_invoice_event('evt_edd_sbx_in_live_2', 'invoice.paid_over', 'paid_over'));
    $res2 = WebhookController::handle(new WP_REST_Request($body2, array(
        'x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body2),
    )));
    assertSameValue(200, $res2->get_status(), 'Repeated cross-env paid_over must return 200.');
    assertSameValue('pending', edd_get_payment_status(100), 'Payment must remain pending.');
    assertSameValue(0, $GLOBALS['paymos_edd_completion_count'], 'Completion count must stay 0.');
    assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][100] ?? array()), 'Mismatch note must not duplicate.');

    // Non-paid sandbox event (expired) in live mode must NOT change payment status.
    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client(array(
            'invoice_id' => 'inv_101',
            'project_id' => 'prj_123',
            'status' => 'expired',
            'is_test' => true,
            'order' => array('external_id' => 'edd_101_def456', 'amount' => '50.00', 'currency' => 'USD'),
        ));
    });
    $body3 = json_encode(paymos_edd_invoice_event('evt_edd_sbx_in_live_exp', 'invoice.expired', 'expired', array(
        'data' => array(
            'invoice_id' => 'inv_101',
            'order' => array('external_id' => 'edd_101_def456', 'amount' => '50.00', 'currency' => 'USD'),
        ),
    )));
    $res3 = WebhookController::handle(new WP_REST_Request($body3, array(
        'x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body3),
    )));
    assertSameValue(200, $res3->get_status(), 'Cross-env non-paid event must return 200.');
    assertSameValue('pending', edd_get_payment_status(101), 'Cross-env expired event must not mark payment abandoned.');
    assertSameValue(array(), $GLOBALS['paymos_edd_payment_notes'][101] ?? array(), 'Cross-env non-paid event must not add notes.');
}

function test_edd_webhook_holds_live_paid_when_mode_is_sandbox()
{
    paymos_edd_reset_test_state();
    paymos_edd_write_generated_config("array(
        'environments' => array(
            'sandbox' => array(
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
                'base_url' => 'https://api.paymos.test',
            ),
            'live' => array(
                'api_key' => 'pk_live_456',
                'api_secret' => 'sk_live_456',
                'project_id' => 'prj_live_456',
                'webhook_secret' => 'whsec_live',
                'base_url' => 'https://api.paymos.test',
            ),
        ),
    )");
    $GLOBALS['paymos_edd_options']['edd_settings']['paymos_mode'] = 'sandbox';

    $GLOBALS['paymos_edd_payments'][102] = array(
        'id' => 102,
        'price' => '100.00',
        'currency' => 'USD',
        'status' => 'pending',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][102] = array(
        '_paymos_invoice_id' => 'inv_live_102',
        '_paymos_external_order_id' => 'edd_102_live999',
        '_paymos_environment' => 'live',
        '_paymos_project_id' => 'prj_live_456',
        '_paymos_invoice_amount' => '100.00',
        '_paymos_invoice_currency' => 'USD',
    );

    WebhookController::set_client_factory_for_tests(static function () {
        return paymos_edd_reverse_verify_client(array(
            'invoice_id' => 'inv_live_102',
            'project_id' => 'prj_live_456',
            'status' => 'paid',
            'is_test' => false,
            'order' => array('external_id' => 'edd_102_live999', 'amount' => '100.00', 'currency' => 'USD'),
        ));
    });

    $body = json_encode(paymos_edd_invoice_event('evt_edd_live_in_sbx', 'invoice.paid', 'paid', array(
        'data' => array(
            'invoice_id' => 'inv_live_102',
            'project_id' => 'prj_live_456',
            'is_test' => false,
            'order' => array('external_id' => 'edd_102_live999', 'amount' => '100.00', 'currency' => 'USD'),
        ),
    )));
    $res = WebhookController::handle(new WP_REST_Request($body, array(
        'x-webhook-signature' => paymos_edd_signed_header('whsec_live', $body),
    )));

    assertSameValue(200, $res->get_status(), 'Live-in-sandbox mismatch must return HTTP 200.');
    assertSameValue(true, $res->data['environment_mismatch'] ?? false, 'Response must report environment_mismatch=true.');
    assertSameValue('pending', edd_get_payment_status(102), 'Live payment must stay pending while mode is sandbox.');
    assertSameValue(0, $GLOBALS['paymos_edd_completion_count'], 'Live-in-sandbox must never complete payment.');
    assertSameValue('yes', $GLOBALS['paymos_edd_payment_meta'][102]['_paymos_env_mismatch'] ?? '', 'Meta must flag _paymos_env_mismatch=yes.');
    $notes = $GLOBALS['paymos_edd_payment_notes'][102] ?? array();
    assertSameValue(1, count($notes), 'Live-in-sandbox must add one review note.');
    assertContainsValue('live', $notes[0], 'Note must mention live.');
    assertContainsValue('sandbox', $notes[0], 'Note must mention sandbox.');
}

function test_edd_webhook_rejects_missing_null_or_non_boolean_is_test()
{
    $cases = array(
        'omitted' => '__omit__',
        'null' => null,
        'string_true' => 'true',
        'int_one' => 1,
        'wrong_bool' => false,
    );

    foreach ($cases as $label => $isTestValue) {
        paymos_edd_reset_test_state();
        paymos_edd_seed_payment();

        $transport = new Paymos\Http\MockTransport(array());
        $client = new Paymos\Client(new Paymos\ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test', 30), $transport);
        WebhookController::set_client_factory_for_tests(static function () use ($client) { return $client; });

        $event = paymos_edd_invoice_event('evt_edd_bad_istest_' . $label, 'invoice.paid', 'paid');
        if ($isTestValue === '__omit__') {
            unset($event['data']['is_test']);
        } else {
            $event['data']['is_test'] = $isTestValue;
        }
        $body = json_encode($event);

        $res = WebhookController::handle(new WP_REST_Request($body, array(
            'x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body),
        )));

        assertSameValue(400, $res->get_status(), 'Webhook with invalid is_test (' . $label . ') must return 400.');
        assertSameValue('pending', edd_get_payment_status(100), 'Invalid is_test (' . $label . ') must never complete payment.');
        assertSameValue(0, $GLOBALS['paymos_edd_completion_count'], 'Invalid is_test (' . $label . ') must trigger zero completions.');
        assertSameValue(0, count($transport->requests()), 'Invalid is_test (' . $label . ') must make zero API calls.');
    }
}

function test_edd_b910_webhook_blocks_sandbox_paid_late_when_mode_is_live()
{
    paymos_edd_reset_test_state();
    paymos_edd_write_generated_config("array(
        'environments' => array(
            'sandbox' => array(
                'api_key' => 'pk_test_123',
                'api_secret' => 'sk_test_123',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox',
                'base_url' => 'https://api.paymos.test',
            ),
            'live' => array(
                'api_key' => 'pk_live_456',
                'api_secret' => 'sk_live_456',
                'project_id' => 'prj_live_456',
                'webhook_secret' => 'whsec_live',
                'base_url' => 'https://api.paymos.test',
            ),
        ),
    )");
    $GLOBALS['paymos_edd_options']['edd_settings']['paymos_mode'] = 'live';

    $GLOBALS['paymos_edd_payments'][110] = array(
        'id' => 110,
        'price' => '100.00',
        'currency' => 'USD',
        'status' => 'abandoned',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][110] = array(
        '_paymos_invoice_id' => 'inv_sbx_late_110',
        '_paymos_external_order_id' => 'edd_110_abc123',
        '_paymos_environment' => 'sandbox',
        '_paymos_project_id' => 'prj_123',
        '_paymos_invoice_amount' => '100.00',
        '_paymos_invoice_currency' => 'USD',
        '_paymos_last_status' => 'expired',
    );

    $ts = time();
    $invoiceData = array(
        'invoice_id' => 'inv_sbx_late_110',
        'project_id' => 'prj_123',
        'status' => 'expired',
        'is_test' => true,
        'paid_late_at' => $ts,
        'order' => array('external_id' => 'edd_110_abc123', 'amount' => '100.00', 'currency' => 'USD'),
    );
    WebhookController::set_client_factory_for_tests(static function () use ($invoiceData) {
        return paymos_edd_reverse_verify_client($invoiceData);
    });

    $body = json_encode(array(
        'event_id' => 'evt_edd_b910_sbx_late',
        'event_type' => 'invoice.paid_late',
        'version' => 1,
        'occurred_at' => $ts,
        'data' => $invoiceData,
    ));
    $res = WebhookController::handle(new WP_REST_Request($body, array(
        'x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body),
    )));

    assertSameValue(200, $res->get_status(), 'B9-10: Active sandbox paid_late in live mode must return 200.');
    assertSameValue(true, $res->data['environment_mismatch'] ?? false, 'B9-10: Response must report environment_mismatch=true.');
    assertSameValue(array(), $GLOBALS['paymos_edd_payment_notes'][110] ?? array(), 'B9-10: Cross-env paid_late must NOT add payment notes.');
    assertSameValue('', $GLOBALS['paymos_edd_payment_meta'][110]['_paymos_paid_late_note:inv_sbx_late_110'] ?? '', 'B9-10: Cross-env paid_late must NOT persist marker.');
}

function test_edd_webhook_foreign_refund_returns_200_commits_dedup_and_makes_zero_api_calls()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $foreignWire = edd_refund_wire('wdl_foreign_http_888', 'full', 'foreign_dash_888', 'completed');
    $foreignWire['invoice_id'] = 'inv_foreign_http_888';

    $body = json_encode(array(
        'event_id' => 'evt_edd_foreign_refund_888',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => time(),
        'data' => $foreignWire,
    ));
    $request = new WP_REST_Request($body, array(
        'x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body),
    ));

    $first = WebhookController::handle($request, $adapter);
    assertSameValue(200, $first->get_status(), 'R8-A4-03: foreign refund webhook must return HTTP 200.');
    assertSameValue(array(), $transport->requests, 'R8-A4-03: foreign refund webhook must make 0 API calls.');
    assertSameValue(array(), $store->externals, 'R8-A4-03: foreign refund webhook must not save external observations.');
    assertSameValue(array(), $GLOBALS['paymos_edd_payment_notes'], 'R8-A4-03: foreign refund webhook must not write notes.');

    // Replay proves event deduplication was committed on HTTP 200
    $second = WebhookController::handle($request, $adapter);
    assertSameValue(200, $second->get_status(), 'R8-A4-03: replayed foreign refund returns HTTP 200.');
    assertSameValue(true, $second->data['duplicate'] ?? false, 'R8-A4-03: foreign refund event_id must be committed in EventStore.');
    assertSameValue(array(), $transport->requests, 'R8-A4-03: duplicate foreign refund must make 0 API calls.');

    // Ambiguous duplicate local mapping (count > 1) still fails with HTTP 400 and does NOT commit dedup
    $GLOBALS['paymos_edd_payments'][200] = $GLOBALS['paymos_edd_payments'][100];
    $GLOBALS['paymos_edd_payments'][200]['id'] = 200;
    $GLOBALS['paymos_edd_payment_meta'][200] = $GLOBALS['paymos_edd_payment_meta'][100];
    $dupLocalBody = json_encode(array(
        'event_id' => 'evt_edd_dup_local_refund_889',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => time(),
        'data' => edd_refund_wire('wdl_dup_local_889', 'overpayment', 'dash_dup_889', 'completed'),
    ));
    $dupReq = new WP_REST_Request($dupLocalBody, array(
        'x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $dupLocalBody),
    ));
    $dupRes = WebhookController::handle($dupReq, $adapter);
    assertSameValue(400, $dupRes->get_status(), 'R8-A4-03: ambiguous duplicate local mapping must still fail with HTTP 400.');
    assertSameValue(array(), $transport->requests, 'R8-A4-03: ambiguous duplicate mapping must make 0 API calls.');
}
