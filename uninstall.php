<?php
/** Remove only Paymos EDD configuration; retain native purchase history. */
defined('WP_UNINSTALL_PLUGIN') || exit;

$paymos_edd_cleanup = static function () {
    global $wpdb;
    foreach (array('paymos_edd_credentials_v1', 'paymos_edd_connect_state_v1', 'paymos_edd_connect_receipt_v1', 'paymos_edd_event_schema_version') as $option) {
        delete_option($option);
    }
    $settings = get_option('edd_settings', array());
    if (is_array($settings)) {
        foreach (array('paymos_title', 'paymos_mode', 'paymos_debug_logging') as $key) {
            unset($settings[$key]);
        }
        if (isset($settings['gateways']) && is_array($settings['gateways'])) {
            unset($settings['gateways']['paymos']);
        }
        update_option('edd_settings', $settings);
    }
    wp_clear_scheduled_hook('paymos_edd_cleanup_events');
    wp_clear_scheduled_hook('paymos_edd_refunds_reconcile');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall removes only this integration's discovery cursor options.
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('paymos_edd_refund_discovery_') . '%'));
    // No order metadata or other integration's event table is touched.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall removes only this integration's prepared table identifier; native orders are retained.
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'paymos_edd_webhook_events'));

    $refundTablesClean = true;
    foreach (array('paymos_edd_refund_intents', 'paymos_edd_refund_observations') as $refundTableSuffix) {
        $refundTable = $wpdb->prefix . $refundTableSuffix;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall inspects only this integration's refund tables to preserve non-empty financial history.
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($refundTable)));
        if ($exists === $refundTable) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Count rows in integration-owned table before deciding whether it is safe to drop.
            $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $refundTable));
            if ($count !== null && (int) $count === 0) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Drop only empty integration-owned refund table during uninstall.
                $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $refundTable));
            } else {
                $refundTablesClean = false;
            }
        }
    }
    if ($refundTablesClean) {
        delete_option('paymos_edd_refund_schema');
        delete_option('paymos_edd_refund_installation');
    }
};

if (is_multisite()) {
    $paymos_edd_offset = 0;
    do {
        $paymos_edd_blogs = get_sites(array('fields' => 'ids', 'number' => 100, 'offset' => $paymos_edd_offset, 'network_id' => null));
        foreach ($paymos_edd_blogs as $paymos_edd_blog_id) {
            switch_to_blog((int) $paymos_edd_blog_id);
            try {
                $paymos_edd_cleanup();
            } finally {
                restore_current_blog();
            }
        }
        $paymos_edd_offset += count($paymos_edd_blogs);
    } while (count($paymos_edd_blogs) === 100);
} else {
    $paymos_edd_cleanup();
}
unset($paymos_edd_cleanup, $paymos_edd_offset, $paymos_edd_blogs, $paymos_edd_blog_id);
