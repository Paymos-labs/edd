<?php

declare(strict_types=1);

use PaymosEasyDigitalDownloads\ConnectStateStore;

function paymos_edd_connect_state()
{
    return array('device_code' => 'device-A', 'user_code' => 'ABCD-EFGH', 'verification_url' => 'https://app.paymos.io/connect/cms/verify',
        'interval' => 5, 'expires_in' => 600, 'started_at' => time());
}
function check_ajax_referer($action, $key = false, $stop = true) {
    $GLOBALS['paymos_edd_ajax_nonce_checks'][] = array($action, $key, $stop);
    $valid = $GLOBALS['paymos_edd_ajax_nonce_valid'] ?? true;
    if (!$valid && $stop) { throw new PaymosEddAjaxExit('Invalid AJAX nonce.', 403); }
    return $valid;
}
function home_url($path = '') { return 'https://shop.example.test/' . ltrim($path, '/'); }
function wp_safe_remote_request($url, array $args) {
    $GLOBALS['paymos_edd_http_requests'][] = array($url, $args);
    return call_user_func($GLOBALS['paymos_edd_remote_handler'], $url, $args);
}
function is_wp_error($value) { return false; }
function wp_remote_retrieve_response_code($value) { return $value['response']['code']; }
function wp_remote_retrieve_body($value) { return $value['body']; }
function wp_remote_retrieve_headers($value) { return $value['headers']; }

function test_edd_r31_connect_stale_poll_cannot_clear_or_install_credentials()
{
    foreach (array('connected', 'denied', 'transport') as $result) {
        paymos_edd_reset_test_state();
        $original = paymos_edd_credentials();
        PaymosEasyDigitalDownloads\CredentialStore::save($original);
        $original = PaymosEasyDigitalDownloads\CredentialStore::load();
        $flowA = ConnectStateStore::save(paymos_edd_connect_state());
        $_POST['flow_id'] = $flowA;
        $flowB = '';
        $GLOBALS['paymos_edd_remote_handler'] = static function ($url, $args) use ($result, &$flowB) {
            $stateB = paymos_edd_connect_state();
            $stateB['device_code'] = 'device-B';
            $flowB = ConnectStateStore::save($stateB);
            if ($result === 'transport') { throw new RuntimeException('connection lost'); }
            if ($result === 'denied') {
                return array('response' => array('code' => 400), 'body' => '{"error":"access_denied"}', 'headers' => array());
            }
            $credentials = paymos_edd_credentials();
            // A valid project ID: the replaced flow, not credential validation, must refuse it.
            $credentials['sandbox']['project_id'] = 'prj_stale';
            return array('response' => array('code' => 200), 'headers' => array(),
                'body' => json_encode(array('paymos_config' => array('plugin' => 'easy-digital-downloads',
                    'source_url' => rtrim(home_url('/'), '/'), 'environments' => $credentials))));
        };
        PaymosEasyDigitalDownloads\ConnectController::poll();
        assertSameValue($flowB, ConnectStateStore::load()['flow_id'], 'A stale poll must preserve flow B.');
        assertSameValue('device-B', ConnectStateStore::load()['device_code'], 'B keeps its device code.');
        assertSameValue($original, PaymosEasyDigitalDownloads\CredentialStore::load(), 'Stale success must not install A credentials.');
        if ($result === 'transport') {
            assertSameValue(array('success' => true, 'data' => array('status' => 'retry', 'message' => 'Temporary error while checking Paymos connection. Retrying…'), 'status' => null),
                $GLOBALS['paymos_edd_refund_json'], 'A lost connection must ask the page to poll again without leaking raw exception details.');
        } else {
            assertSameValue(false, $GLOBALS['paymos_edd_refund_json']['success'], 'Stale poll must report failure.');
        }
    }
}

function test_edd_connect_transport_error_keeps_the_flow()
{
    paymos_edd_reset_test_state();
    $GLOBALS['paymos_edd_http_requests'] = array();
    $flow = ConnectStateStore::save(paymos_edd_connect_state());
    $_POST = array('flow_id' => $flow);
    $GLOBALS['paymos_edd_remote_handler'] = static function () { throw new RuntimeException('connection lost'); };
    PaymosEasyDigitalDownloads\ConnectController::poll();
    assertSameValue(1, count($GLOBALS['paymos_edd_http_requests']), 'The poll must reach Paymos once.');
    assertSameValue(array('success' => true, 'data' => array('status' => 'retry', 'message' => 'Temporary error while checking Paymos connection. Retrying…'), 'status' => null),
        $GLOBALS['paymos_edd_refund_json'], 'A transport error must ask the page to poll again with a safe retry message.');
    assertSameValue($flow, ConnectStateStore::load()['flow_id'], 'A transport error must keep the connection request.');
    assertSameValue('device-A', ConnectStateStore::load()['device_code'], 'The same device code is polled again.');
}

/**
 * CMSP-53: a poll the server answered for good (an error with its reason, or a
 * success without a usable configuration) is not a transport failure. The page
 * stops polling and shows the reason instead of retrying until the request
 * expires and the reason is lost.
 */
function test_edd_connect_definitive_server_answer_ends_polling_with_its_reason()
{
    foreach (array(
        'webhook_limit' => array(400, '{"error":"invalid_request","error_description":"Maximum 10 webhook endpoints per environment reached."}', 'Maximum 10 webhook endpoints per environment reached.'),
        'no_config' => array(200, '{"access_token":"x"}', 'Paymos returned no CMS configuration.'),
    ) as $case => list($code, $body, $reason)) {
        paymos_edd_reset_test_state();
        $_POST = array('flow_id' => ConnectStateStore::save(paymos_edd_connect_state()));
        $GLOBALS['paymos_edd_remote_handler'] = static function () use ($code, $body) {
            return array('response' => array('code' => $code), 'body' => $body, 'headers' => array());
        };
        PaymosEasyDigitalDownloads\ConnectController::poll();
        assertSameValue(false, $GLOBALS['paymos_edd_refund_json']['success'], $case . ': polling ends.');
        assertContainsValue($reason, $GLOBALS['paymos_edd_refund_json']['data']['message'], $case . ': the merchant reads the reason.');
        assertSameValue(array(), ConnectStateStore::load(), $case . ': the connection request is cleared.');
    }

    // A server that is down for a moment says nothing about the device code.
    paymos_edd_reset_test_state();
    $flow = ConnectStateStore::save(paymos_edd_connect_state());
    $_POST = array('flow_id' => $flow);
    $GLOBALS['paymos_edd_remote_handler'] = static function () {
        return array('response' => array('code' => 503), 'body' => '<html>Service Unavailable</html>', 'headers' => array());
    };
    PaymosEasyDigitalDownloads\ConnectController::poll();
    assertSameValue('retry', $GLOBALS['paymos_edd_refund_json']['data']['status'], '503: the page polls again.');
    assertSameValue($flow, ConnectStateStore::load()['flow_id'], '503: the connection request is kept.');
}

function test_edd_connect_refusal_or_foreign_store_clears_the_flow()
{
    foreach (array(
        'denied' => array(400, '{"error":"access_denied"}', 409),
        'foreign' => array(200, json_encode(array('paymos_config' => array('plugin' => 'easy-digital-downloads',
            'source_url' => 'https://other.example.test', 'environments' => paymos_edd_credentials()))), 400),
    ) as $case => list($code, $body, $status)) {
        paymos_edd_reset_test_state();
        $_POST = array('flow_id' => ConnectStateStore::save(paymos_edd_connect_state()));
        $GLOBALS['paymos_edd_remote_handler'] = static function () use ($code, $body) {
            return array('response' => array('code' => $code), 'body' => $body, 'headers' => array());
        };
        PaymosEasyDigitalDownloads\ConnectController::poll();
        assertSameValue(false, $GLOBALS['paymos_edd_refund_json']['success'], $case . ': the poll must fail.');
        assertSameValue($status, $GLOBALS['paymos_edd_refund_json']['status'], $case . ': unexpected HTTP status.');
        assertSameValue(array(), ConnectStateStore::load(), $case . ': the connection request must be cleared.');
    }
}

function test_edd_connect_expired_request_ends_polling()
{
    paymos_edd_reset_test_state();
    $GLOBALS['paymos_edd_http_requests'] = array();
    $state = paymos_edd_connect_state();
    $state['started_at'] = time() - 601;
    $_POST = array('flow_id' => ConnectStateStore::save($state));
    $GLOBALS['paymos_edd_remote_handler'] = static function () { throw new RuntimeException('connection lost'); };
    PaymosEasyDigitalDownloads\ConnectController::poll();
    assertSameValue(array(), $GLOBALS['paymos_edd_http_requests'], 'An expired request must not poll Paymos.');
    assertSameValue(false, $GLOBALS['paymos_edd_refund_json']['success'], 'An expired request must end polling.');
    assertSameValue(400, $GLOBALS['paymos_edd_refund_json']['status'], 'An expired request must answer 400.');
    assertSameValue(array(), ConnectStateStore::load(), 'An expired request must be deleted.');
}

function test_edd_r31_connect_rejects_missing_or_stale_flow_before_http()
{
    paymos_edd_reset_test_state();
    $GLOBALS['paymos_edd_http_requests'] = array();
    $flow = ConnectStateStore::save(paymos_edd_connect_state());
    foreach (array('', 'another-flow') as $requested) {
        $_POST['flow_id'] = $requested;
        PaymosEasyDigitalDownloads\ConnectController::poll();
        assertSameValue(array(), $GLOBALS['paymos_edd_http_requests'], 'Wrong flow must not poll another tab device.');
        assertSameValue($flow, ConnectStateStore::load()['flow_id'], 'Wrong flow cannot clear current state.');
    }
}

function test_edd_r31_connect_current_generation_installs_credentials_once()
{
    paymos_edd_reset_test_state();
    $flow = ConnectStateStore::save(paymos_edd_connect_state());
    assertSameValue(true, ConnectStateStore::complete($flow, paymos_edd_credentials()), 'Current generation completes.');
    assertSameValue(array(), ConnectStateStore::load(), 'Successful generation is cleared.');
    assertSameValue(false, ConnectStateStore::complete($flow, paymos_edd_credentials()), 'Consumed generation cannot complete again.');
}

function test_edd_r31_connect_mutations_share_the_generation_mutex()
{
    paymos_edd_reset_test_state();
    $flow = ConnectStateStore::save(paymos_edd_connect_state());
    $lock = new Paymos\Plugin\WordPressOrderLock('edd-connect', ConnectStateStore::OPTION_KEY);
    assertSameValue(true, $lock->acquire(), 'Test owns the connection mutex.');
    try {
        foreach (array(
            static function () { ConnectStateStore::save(paymos_edd_connect_state()); },
            static function () use ($flow) { ConnectStateStore::clear($flow); },
            static function () use ($flow) { ConnectStateStore::complete($flow, paymos_edd_credentials()); },
        ) as $mutate) {
            $blocked = false;
            try { $mutate(); } catch (RuntimeException $expected) { $blocked = true; }
            assertSameValue(true, $blocked, 'All state/credential mutations must take the same mutex.');
        }
    } finally { $lock->release(); }
    assertSameValue($flow, ConnectStateStore::load()['flow_id'], 'Blocked mutation leaves original flow.');
}

function test_edd_connect_poll_rejects_noncanonical_flow_without_side_effects()
{
    foreach (array('missing', 'array', 'spaces', 'html', 'uppercase', 'foreign', 'slash') as $case) {
        paymos_edd_reset_test_state();
        PaymosEasyDigitalDownloads\CredentialStore::save(paymos_edd_credentials());
        $original = PaymosEasyDigitalDownloads\CredentialStore::load();
        $flow = ConnectStateStore::save(paymos_edd_connect_state());
        $inputs = array(
            'array' => array($flow),
            'spaces' => ' ' . $flow . ' ',
            'html' => '<b>' . $flow . '</b>',
            'uppercase' => 'A' . substr($flow, 1),
            'foreign' => ($flow[0] === 'a' ? 'b' : 'a') . substr($flow, 1),
            'slash' => chr(92) . $flow,
        );
        $_POST = $case === 'missing' ? array() : array('flow_id' => $inputs[$case]);
        PaymosEasyDigitalDownloads\ConnectController::poll();
        assertSameValue(array(), $GLOBALS['paymos_edd_http_requests'], $case . ': invalid flow must not reach the provider.');
        assertSameValue($flow, ConnectStateStore::load()['flow_id'], $case . ': invalid flow cannot clear the active request.');
        assertSameValue($original, PaymosEasyDigitalDownloads\CredentialStore::load(), $case . ': credentials must remain unchanged.');
    }
}

function test_edd_connect_ajax_requires_nonce_and_capability_before_side_effects()
{
    foreach (array('start', 'poll') as $handler) {
        foreach (array('nonce', 'capability') as $refusal) {
            paymos_edd_reset_test_state();
            PaymosEasyDigitalDownloads\CredentialStore::save(paymos_edd_credentials());
            $original = PaymosEasyDigitalDownloads\CredentialStore::load();
            $flow = ConnectStateStore::save(paymos_edd_connect_state());
            $_POST = array('flow_id' => $flow);
            $GLOBALS['paymos_edd_terminate_json_errors'] = true;
            if ($refusal === 'nonce') {
                $GLOBALS['paymos_edd_ajax_nonce_valid'] = false;
            } else {
                $GLOBALS['paymos_edd_refund_permission'] = false;
            }
            $status = null;
            try {
                PaymosEasyDigitalDownloads\ConnectController::$handler();
            } catch (PaymosEddAjaxExit $expected) {
                $status = $expected->getCode();
            }
            assertSameValue(403, $status, $handler . ': authorization refusal must end the request.');
            assertSameValue(array(array('paymos_edd_connect', 'nonce', true)),
                $GLOBALS['paymos_edd_ajax_nonce_checks'], $handler . ': exactly one correct nonce check is required.');
            assertSameValue(array(), $GLOBALS['paymos_edd_http_requests'], $handler . ': refusal must not reach the provider.');
            assertSameValue($flow, ConnectStateStore::load()['flow_id'], $handler . ': refusal cannot replace or clear a flow.');
            assertSameValue($original, PaymosEasyDigitalDownloads\CredentialStore::load(), $handler . ': refusal cannot replace credentials.');
        }
    }
    paymos_edd_reset_test_state();
}

function test_edd_connect_poll_accepts_exact_active_flow()
{
    paymos_edd_reset_test_state();
    $flow = ConnectStateStore::save(paymos_edd_connect_state());
    $_POST = array('flow_id' => $flow);
    $credentials = paymos_edd_credentials();
    $GLOBALS['paymos_edd_remote_handler'] = static function ($url, $args) use ($credentials) {
        assertSameValue('https://app.paymos.io/connect/token', $url, 'Connect uses the existing token endpoint.');
        return array('response' => array('code' => 200), 'headers' => array(),
            'body' => json_encode(array('paymos_config' => array('plugin' => 'easy-digital-downloads',
                'source_url' => rtrim(home_url('/'), '/'), 'environments' => $credentials))));
    };
    PaymosEasyDigitalDownloads\ConnectController::poll();
    assertSameValue(1, count($GLOBALS['paymos_edd_http_requests']), 'Exact active flow polls once.');
    assertSameValue(true, $GLOBALS['paymos_edd_refund_json']['success'], 'Exact active flow connects.');
    assertSameValue($credentials['sandbox']['project_id'], PaymosEasyDigitalDownloads\CredentialStore::load()['sandbox']['project_id'],
        'Verified credentials are installed for the current flow.');
    assertSameValue(array(), ConnectStateStore::load(), 'Completed flow is consumed.');
}

function test_edd_settings_url_uses_download_post_type_or_edd_get_admin_url()
{
    paymos_edd_reset_test_state();
    $links = PaymosEasyDigitalDownloads\StorefrontHooks::plugin_action_links(array());
    assertContainsValue('edit.php?post_type=download&page=edd-settings&tab=gateways&section=paymos', $links[0], 'Plugin action link must point to the Downloads CPT settings URL, never admin.php.');
    assertSameValue(false, strpos($links[0], 'admin.php?page=edd-settings'), 'Plugin action link must never point to broken admin.php?page=edd-settings.');

    $GLOBALS['paymos_edd_remote_handler'] = static function ($url, $args) {
        return array('response' => array('code' => 200), 'headers' => array(), 'body' => json_encode(array(
            'device_code' => 'device-A',
            'user_code' => 'ABCD-EFGH',
            'verification_uri_complete' => 'https://app.paymos.io/connect/cms/verify?user_code=ABCD-EFGH',
            'expires_in' => 600,
            'interval' => 5,
        )));
    };
    PaymosEasyDigitalDownloads\ConnectController::start();
    assertSameValue(true, $GLOBALS['paymos_edd_refund_json']['success'], 'Connect start succeeds with valid settings return_url.');
    $verificationUrl = (string) ($GLOBALS['paymos_edd_refund_json']['data']['verification_url'] ?? '');
    parse_str((string) parse_url($verificationUrl, PHP_URL_QUERY), $query);
    assertSameValue(
        'https://shop.example.com/wp-admin/edit.php?post_type=download&page=edd-settings&tab=gateways&section=paymos',
        $query['return_url'] ?? '',
        'ConnectController::start must append the valid Downloads settings URL as return_url.'
    );

    // Verify edd_get_admin_url() takes precedence when EDD defines it.
    $script = sprintf(
        'define("ABSPATH", %s); define("PAYMOS_EDD_PLUGIN_DIR", %s); define("PAYMOS_EDD_PLUGIN_FILE", %s);'
        . ' function edd_get_admin_url($args = array()) { return "https://shop.example.com/custom-edd?" . http_build_query($args); }'
        . ' function admin_url($p = "") { return "https://shop.example.com/wp-admin/" . $p; }'
        . ' function esc_url($u) { return $u; } function esc_html__($t, $d = "") { return $t; }'
        . ' require %s . "includes/StorefrontHooks.php"; require %s . "includes/ConnectController.php";'
        . ' $links = PaymosEasyDigitalDownloads\StorefrontHooks::plugin_action_links(array());'
        . ' $rm = new ReflectionMethod(PaymosEasyDigitalDownloads\ConnectController::class, "settingsUrl"); if (PHP_VERSION_ID < 80100) { $rm->setAccessible(true); }'
        . ' echo json_encode(array($links[0], $rm->invoke(null)));',
        var_export(__DIR__, true),
        var_export(PAYMOS_EDD_PLUGIN_DIR, true),
        var_export(PAYMOS_EDD_PLUGIN_FILE, true),
        var_export(PAYMOS_EDD_PLUGIN_DIR, true),
        var_export(PAYMOS_EDD_PLUGIN_DIR, true)
    );
    $output = paymos_edd_run_php_subprocess($script);
    $decoded = json_decode($output, true);
    $expected = 'https://shop.example.com/custom-edd?page=edd-settings&tab=gateways&section=paymos';
    assertContainsValue($expected, $decoded[0] ?? '', 'StorefrontHooks must prefer edd_get_admin_url() when available.');
    assertSameValue($expected, $decoded[1] ?? '', 'ConnectController::settingsUrl() must prefer edd_get_admin_url() when available.');
}

function test_edd_connect_enqueue_assets_is_scoped_to_paymos_gateway_settings_tab()
{
    $originalGet = $_GET;
    try {
        // Wrong screen hook
        paymos_edd_reset_test_state();
        $_GET = array('tab' => 'gateways', 'section' => 'paymos');
        PaymosEasyDigitalDownloads\ConnectController::enqueue_assets('edit.php');
        assertSameValue(array(), $GLOBALS['paymos_edd_enqueued_scripts'], 'Script must not enqueue on unrelated admin screens.');

        // Wrong tab
        paymos_edd_reset_test_state();
        $_GET = array('tab' => 'general', 'section' => 'paymos');
        PaymosEasyDigitalDownloads\ConnectController::enqueue_assets('download_page_edd-settings');
        assertSameValue(array(), $GLOBALS['paymos_edd_enqueued_scripts'], 'Script must not enqueue on non-gateways tabs.');

        // Wrong section
        paymos_edd_reset_test_state();
        $_GET = array('tab' => 'gateways', 'section' => 'stripe');
        PaymosEasyDigitalDownloads\ConnectController::enqueue_assets('download_page_edd-settings');
        assertSameValue(array(), $GLOBALS['paymos_edd_enqueued_scripts'], 'Script must not enqueue on another gateway section.');

        // Array query parameter (must not emit PHP warning or enqueue)
        paymos_edd_reset_test_state();
        $_GET = array('tab' => array('gateways'), 'section' => 'paymos');
        PaymosEasyDigitalDownloads\ConnectController::enqueue_assets('download_page_edd-settings');
        assertSameValue(array(), $GLOBALS['paymos_edd_enqueued_scripts'], 'Non-scalar query parameters must not enqueue.');

        // Missing capability
        paymos_edd_reset_test_state();
        $GLOBALS['paymos_edd_refund_permission'] = false;
        $_GET = array('tab' => 'gateways', 'section' => 'paymos');
        PaymosEasyDigitalDownloads\ConnectController::enqueue_assets('download_page_edd-settings');
        assertSameValue(array(), $GLOBALS['paymos_edd_enqueued_scripts'], 'Unauthorized users must not receive connect script or nonce.');

        // Exact Paymos settings screen + authorized user
        paymos_edd_reset_test_state();
        $_GET = array('tab' => 'gateways', 'section' => 'paymos');
        PaymosEasyDigitalDownloads\ConnectController::enqueue_assets('download_page_edd-settings');
        assertTrueValue(isset($GLOBALS['paymos_edd_enqueued_scripts']['paymos-edd-connect']), 'Exact Paymos settings page must enqueue connect.js.');
        assertTrueValue(isset($GLOBALS['paymos_edd_localized_scripts']['paymos-edd-connect']), 'Exact Paymos settings page must localize PaymosEddConnect.');
    } finally {
        $_GET = $originalGet;
    }
}

function test_edd_connect_lost_connected_response_recovers_via_secret_free_receipt_bug1180()
{
    paymos_edd_reset_test_state();
    $flowA = ConnectStateStore::save(paymos_edd_connect_state());
    $_POST = array('flow_id' => $flowA);
    $credentials = paymos_edd_credentials();
    $GLOBALS['paymos_edd_remote_handler'] = static function () use ($credentials) {
        return array('response' => array('code' => 200), 'headers' => array(),
            'body' => json_encode(array('paymos_config' => array(
                'plugin' => 'easy-digital-downloads',
                'source_url' => rtrim(home_url('/'), '/'),
                'environments' => $credentials,
            ))));
    };
    PaymosEasyDigitalDownloads\ConnectController::poll();
    assertSameValue('connected', $GLOBALS['paymos_edd_refund_json']['data']['status'], 'First poll completes flow A.');

    $receipt = get_option(ConnectStateStore::RECEIPT_OPTION_KEY, array());
    assertSameValue($flowA, $receipt['flow_id'], 'Receipt must record exact completed flow_id.');
    assertTrueValue(!isset($receipt['credentials']), 'Receipt must never store credentials.');

    // Retried poll for same flow_id recovers connected without re-polling Paymos.
    $GLOBALS['paymos_edd_http_requests'] = array();
    $_POST = array('flow_id' => $flowA);
    PaymosEasyDigitalDownloads\ConnectController::poll();
    assertSameValue(array(), $GLOBALS['paymos_edd_http_requests'], 'Receipt recovery must not hit Paymos again.');
    assertSameValue('connected', $GLOBALS['paymos_edd_refund_json']['data']['status'], 'Retried poll must receive connected.');

    // Unrelated flow_id must still fail.
    $_POST = array('flow_id' => str_repeat('c', 32));
    PaymosEasyDigitalDownloads\ConnectController::poll();
    assertSameValue(false, $GLOBALS['paymos_edd_refund_json']['success'], 'Foreign flow_id must fail even when credentials exist.');

    // New flow clears previous receipt.
    $flowB = ConnectStateStore::save(paymos_edd_connect_state());
    assertTrueValue(!ConnectStateStore::isCompleted($flowA), 'New flow start must clear old receipt.');
    assertSameValue($flowB, ConnectStateStore::load()['flow_id'], 'New flow must be active.');
}
