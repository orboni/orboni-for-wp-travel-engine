<?php

/**
 * Plugin Name:       Orboni for WP Travel Engine
 * Plugin URI:        https://orboni.com/docs/wp-travel-engine
 * Description:       Take payments for WP Travel Engine trip bookings in crypto — USDT, USDC, BTC, ETH and more — paid straight to your own wallets. A payment gateway for WP Travel Engine's checkout; Orboni never holds your money.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  wp-travel-engine
 * Author:            Orboni
 * Author URI:        https://orboni.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orboni-for-wp-travel-engine
 */
defined('ABSPATH') || exit;

define('ORBONI_WTE_VERSION', '1.0.0');
define('ORBONI_WTE_FILE', __FILE__);
define('ORBONI_WTE_DIR', plugin_dir_path(__FILE__));

/** The WP Travel Engine this is written against (plugins/wp-travel-engine/README.md, "Why"). */
define('ORBONI_WTE_MIN_HOST', '6.7.1');

/** The plugin's classes, loaded when first named. */
spl_autoload_register(static function ($class) {
    if (strpos($class, 'Orboni_WTE_') !== 0) {
        return;
    }
    $file = ORBONI_WTE_DIR.'includes/class-'.str_replace('_', '-', strtolower($class)).'.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

// WP Travel Engine sets itself up when its own file is loaded.
add_action('plugins_loaded', 'orboni_wte_init', 20);

// WP Travel Engine builds its list of gateways when it first needs it: the filter is in place before anything can.
add_filter('wptravelengine_registering_payment_gateways', 'orboni_wte_gateways', 10, 1);

/** WP Travel Engine is active and recent enough: every seam the plugin uses is there. */
function orboni_wte_supported()
{
    return defined('WP_TRAVEL_ENGINE_VERSION') && version_compare(WP_TRAVEL_ENGINE_VERSION, ORBONI_WTE_MIN_HOST, '>=')
            && class_exists('WPTravelEngine\PaymentGateways\BaseGateway') && class_exists('WPTravelEngine\Core\Models\Post\Booking')
            && class_exists('WPTravelEngine\Core\Models\Post\Payment') && class_exists('WPTravelEngine\Core\Booking\BookingProcess')
            && method_exists('WPTravelEngine\Core\Models\Post\Booking', 'sync_payment_success_metas')
            && method_exists('WPTravelEngine\Core\Booking\BookingProcess', 'completion_redirect_url');
}

/** Hooks in once WP Travel Engine, recent enough, is there. */
function orboni_wte_init()
{
    if (! orboni_wte_supported()) {
        add_action('admin_notices', 'orboni_wte_missing_notice');

        return;
    }

    Orboni_WTE_Plugin::register();
}

/**
 * The gateway among WP Travel Engine's own (Book Now Pay Later, PayPal,
 * bank transfer, check), as its own add-on gateways add theirs.
 *
 * @param  mixed  $gateways
 * @return mixed
 */
function orboni_wte_gateways($gateways)
{
    if (is_array($gateways) && orboni_wte_supported()) {
        $gateways[Orboni_WTE_Settings::GATEWAY] = new Orboni_WTE_Gateway;
    }

    return $gateways;
}

/** Whether the Plugins screen is open, to whoever can activate plugins: the only place this plugin's notices show. */
function orboni_wte_on_plugins_screen()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;

    return $screen && $screen->id === 'plugins' && current_user_can('activate_plugins');
}

/** Shown on the Plugins screen only, while WP Travel Engine is missing or older than it needs. */
function orboni_wte_missing_notice()
{
    if (! orboni_wte_on_plugins_screen()) {
        return;
    }

    echo '<div class="notice notice-warning"><p>'.esc_html(sprintf(
        /* translators: %s: the least WP Travel Engine version, e.g. 6.7.1 */
        __('Orboni for WP Travel Engine needs WP Travel Engine %s or later, active.', 'orboni-for-wp-travel-engine'),
        ORBONI_WTE_MIN_HOST
    )).'</p></div>';
}

add_filter('plugin_action_links_'.plugin_basename(__FILE__), static function ($links) {
    array_unshift($links, '<a href="'.esc_url(Orboni_WTE_Settings::settings_url()).'">'.esc_html__('Settings', 'orboni-for-wp-travel-engine').'</a>');

    return $links;
});
