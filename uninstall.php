<?php

// Deleted from the Plugins screen: the gateway's settings go (its keys and
// signing secrets with them), and WP Travel Engine's switch for it and its
// place among the gateways; its scheduled read-backs and closes, the closes
// kept for them (a paid payment's other pages), and the locks an interrupted
// request left. Bookings and payments keep their statuses, notes and Orboni's
// session ids: they are the site's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('orboni_wte_settings');

$orboni_wte_host = get_option('wp_travel_engine_settings');
if (is_array($orboni_wte_host) && array_key_exists('orboni', $orboni_wte_host)) {
    unset($orboni_wte_host['orboni']);
    update_option('wp_travel_engine_settings', $orboni_wte_host);
}

$orboni_wte_order = get_option('wptravelengine_payment_gateways');
if (is_array($orboni_wte_order)) {
    $orboni_wte_kept = array_values(array_filter($orboni_wte_order, static function ($gateway) {
        return ! is_array($gateway) || ($gateway['id'] ?? '') !== 'orboni';
    }));
    if (count($orboni_wte_kept) !== count($orboni_wte_order)) {
        update_option('wptravelengine_payment_gateways', $orboni_wte_kept);
    }
}

wp_unschedule_hook('orboni_wte_check_payment');
wp_unschedule_hook('orboni_wte_close_pages');

// The closes kept on payments (post meta, the plugin's alone), and the locks a request left (kept outside the options' cache).
delete_post_meta_by_key('_orboni_close');
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_wte_lock_').'%'));
