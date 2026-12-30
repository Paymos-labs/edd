<?php

declare(strict_types=1);

use PaymosEasyDigitalDownloads\Config;
use PaymosEasyDigitalDownloads\Gateway;

function test_edd_config_reads_generated_environments()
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
                'api_key' => 'pk_live_123',
                'api_secret' => 'sk_live_123',
                'project_id' => 'prj_live_123',
                'webhook_secret' => 'whsec_live',
                'base_url' => 'https://api.paymos.test',
            ),
        ),
    )");

    assertSameValue('sandbox', Config::mode(), 'Default EDD Paymos mode should be sandbox.');
    assertSameValue('pk_test_123', Config::environment_config('sandbox')['api_key'], 'Sandbox key should load.');
    assertSameValue('pk_live_123', Config::environment_config('live')['api_key'], 'Live key should load.');
    assertSameValue(array('sandbox' => 'whsec_sandbox', 'live' => 'whsec_live'), Config::webhook_secrets(), 'Webhook secrets should load per environment.');
}

function test_edd_gateway_registers_gateway_and_settings()
{
    paymos_edd_reset_test_state();

    $gateways = Gateway::register_gateway(array());
    assertTrueValue(isset($gateways['paymos']), 'Paymos gateway should be registered.');
    assertSameValue('Paymos', $gateways['paymos']['admin_label'], 'Admin label should be Paymos.');

    $settings = Gateway::register_settings(array());
    assertTrueValue(isset($settings['paymos']['paymos_mode']), 'Paymos mode setting should exist.');
    assertTrueValue(isset($settings['paymos']['paymos_webhook_url']), 'Paymos webhook URL setting should exist.');
}

function test_edd_composer_requires_php_sdk_1_11_0()
{
    $composerPath = dirname(__DIR__) . '/composer.json';
    $composer = json_decode((string) file_get_contents($composerPath), true);
    assertTrueValue(is_array($composer), 'composer.json should decode to an array.');
    assertTrueValue(
        isset($composer['require']['paymos/php-sdk']) && $composer['require']['paymos/php-sdk'] === '^1.14.2',
        'EDD composer.json should require paymos/php-sdk ^1.14.2 for product presentation, existing retries, the refund re-read store and EnvironmentGuard.'
    );
    assertSameValue('*', $composer['require']['ext-openssl'] ?? null, 'EDD composer.json must declare ext-openssl.');
}

function test_edd_gateway_registers_paymos_icon_key_and_svg_filter()
{
    paymos_edd_reset_test_state();

    $gateways = Gateway::register_gateway(array());
    assertSameValue(array('paymos'), $gateways['paymos']['icons'], 'Gateway icons should use the paymos icon key rather than a raw .svg URL.');

    $icons = Gateway::accepted_payment_icons(array());
    assertSameValue('Paymos', $icons['paymos'] ?? null, 'Accepted payment icons should register the paymos key so EDD 3.7.3 edd_string_is_image_url does not reject .svg.');
    assertSameValue(false, isset($icons[plugins_url('assets/img/paymos.svg', PAYMOS_EDD_PLUGIN_FILE)]), 'Raw .svg URL must not be used as an accepted icon key.');

    $image = apply_filters('edd_accepted_payment_paymos_image', '');
    assertSameValue(plugins_url('assets/img/paymos.svg', PAYMOS_EDD_PLUGIN_FILE), $image, 'edd_accepted_payment_paymos_image filter must return the bundled paymos.svg URL.');
}

function test_edd_gateway_defers_translations_before_init_and_loads_textdomain_at_priority_1()
{
    paymos_edd_reset_test_state();
    $GLOBALS['paymos_edd_did_action']['init'] = 0;
    $GLOBALS['paymos_edd_i18n_calls'] = array();

    $early = Gateway::register_gateway(array());
    assertSameValue('Paymos', $early['paymos']['admin_label'], 'Early admin label falls back cleanly without calling __().');
    assertSameValue('Pay with stablecoins', $early['paymos']['checkout_label'], 'Early checkout label falls back cleanly without calling __().');
    assertSameValue(array(), $GLOBALS['paymos_edd_i18n_calls'], 'No __() calls may fire before init on WP 6.7+.');

    $GLOBALS['paymos_edd_did_action']['init'] = 1;
    $GLOBALS['paymos_edd_options']['edd_settings']['paymos_title'] = 'Custom Crypto Title';
    $GLOBALS['paymos_edd_i18n_calls'] = array();
    $configured = Gateway::register_gateway(array());
    assertSameValue('Custom Crypto Title', $configured['paymos']['checkout_label'], 'Configured title must be used directly.');
    assertSameValue(array(array('Paymos', 'paymos-easy-digital-downloads')), $GLOBALS['paymos_edd_i18n_calls'], 'Default checkout_label must not call __() when paymos_title is already set.');

    assertTrueValue(!empty($GLOBALS['paymos_edd_hooks']['init'][1]), 'Plugin entry must hook load_plugin_textdomain on init at priority 1.');
}

function test_edd_language_headers_have_no_placeholders()
{
    foreach (array(
        dirname(__DIR__) . '/languages/paymos-easy-digital-downloads.pot',
        dirname(__DIR__) . '/languages/paymos-easy-digital-downloads-zh_CN.po',
    ) as $path) {
        $content = (string) file_get_contents($path);
        foreach (array('FULL NAME', 'EMAIL@ADDRESS', 'LL@li.org', 'YEAR-MO-DA', 'wordpress.org/support/plugin/html') as $placeholder) {
            assertSameValue(false, strpos($content, $placeholder), basename($path) . ' must not contain placeholder: ' . $placeholder);
        }
        assertContainsValue('support@paymos.io', $content, basename($path) . ' must use Paymos support contact.');
    }
}
