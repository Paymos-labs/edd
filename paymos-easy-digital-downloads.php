<?php
/**
 * Plugin Name: Paymos for Easy Digital Downloads
 * Plugin URI: https://paymos.io/docs/cms-easy-digital-downloads
 * Description: Accept stablecoin payments in Easy Digital Downloads through Paymos.
 * Version: 1.9.11
 * Author: Paymos
 * Author URI: https://paymos.io
 * License: GPL-2.0-or-later
 * Text Domain: paymos-easy-digital-downloads
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: easy-digital-downloads
 */

defined('ABSPATH') || exit;

define('PAYMOS_EDD_PLUGIN_FILE', __FILE__);
define('PAYMOS_EDD_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('PAYMOS_EDD_PLUGIN_VERSION', '1.9.11');

require_once PAYMOS_EDD_PLUGIN_DIR . 'includes/Autoloader.php';

PaymosEasyDigitalDownloads\Autoloader::register();

// PAYMOS_BUNDLED_TRANSLATIONS_BEGIN
add_action('init', static function () {
    load_plugin_textdomain(
        'paymos-easy-digital-downloads',
        false,
        dirname(plugin_basename(PAYMOS_EDD_PLUGIN_FILE)) . '/languages'
    );
}, 1);
// PAYMOS_BUNDLED_TRANSLATIONS_END

add_filter('edd_payment_gateways', array(PaymosEasyDigitalDownloads\Gateway::class, 'register_gateway'));
add_filter('edd_accepted_payment_icons', array(PaymosEasyDigitalDownloads\Gateway::class, 'accepted_payment_icons'));
add_filter('edd_accepted_payment_paymos_image', array(PaymosEasyDigitalDownloads\Gateway::class, 'accepted_payment_icon_image'));
add_filter('edd_settings_sections_gateways', array(PaymosEasyDigitalDownloads\Gateway::class, 'register_settings_section'));
add_filter('edd_settings_gateways', array(PaymosEasyDigitalDownloads\Gateway::class, 'register_settings'));

add_action('edd_paymos_cc_form', '__return_false');
add_action('edd_gateway_paymos', array(PaymosEasyDigitalDownloads\Gateway::class, 'process_payment'));

PaymosEasyDigitalDownloads\RefundGuard::register();
PaymosEasyDigitalDownloads\RefundAdapter::register();
add_action('init', array(PaymosEasyDigitalDownloads\RefundIntentStore::class, 'maybeUpgrade'), 5);
register_activation_hook(PAYMOS_EDD_PLUGIN_FILE, array(PaymosEasyDigitalDownloads\RefundIntentStore::class, 'activate'));
register_deactivation_hook(PAYMOS_EDD_PLUGIN_FILE, array(PaymosEasyDigitalDownloads\RefundIntentStore::class, 'deactivate'));

add_action('rest_api_init', static function () {
    PaymosEasyDigitalDownloads\WebhookController::register_routes();
});

PaymosEasyDigitalDownloads\StorefrontHooks::register();
PaymosEasyDigitalDownloads\ConnectController::register();

add_action('init', array(PaymosEasyDigitalDownloads\EventStore::class, 'scheduleCleanup'));
add_action('paymos_edd_cleanup_events', array(PaymosEasyDigitalDownloads\EventStore::class, 'purgeExpired'));
register_activation_hook(PAYMOS_EDD_PLUGIN_FILE, array(PaymosEasyDigitalDownloads\EventStore::class, 'activate'));
register_deactivation_hook(PAYMOS_EDD_PLUGIN_FILE, array(PaymosEasyDigitalDownloads\EventStore::class, 'deactivate'));
