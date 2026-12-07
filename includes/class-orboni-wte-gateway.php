<?php

use WPTravelEngine\Core\Booking\BookingProcess;
use WPTravelEngine\Core\Models\Post\Booking;
use WPTravelEngine\Core\Models\Post\Payment;
use WPTravelEngine\PaymentGateways\BaseGateway;

defined('ABSPATH') || exit;

/**
 * Crypto among WP Travel Engine's payment gateways (`orboni`, "Crypto
 * (Orboni)", shown on the checkout as "Crypto"). A gateway that sends the
 * customer to its own payment page, as WP Travel Engine's PayPal Standard
 * does: its checkout saves the booking and its payment first, then asks the
 * gateway, which sends the customer to Orboni's page ({@see
 * Orboni_WTE_Checkout::process()}); the money is recorded once Orboni says it
 * arrived ({@see Orboni_WTE_Payments}).
 *
 * Written for WP Travel Engine's current cart (4.0): a checkout with crypto
 * chosen is that cart, whatever the site's other gateways use. A payment of
 * the rest of an older booking comes with its own cart's version, and is
 * taken the same way.
 */
class Orboni_WTE_Gateway extends BaseGateway
{
    /** The cart WP Travel Engine gives a checkout with this gateway chosen. */
    public static string $cart_version = '4.0';

    public function get_gateway_id(): string
    {
        return Orboni_WTE_Settings::GATEWAY;
    }

    /** "Crypto (Orboni)" in the admin; "Crypto" on the checkout and the thank-you page, which show this name too. */
    public function get_label(): string
    {
        $admin = is_admin() && ! wp_doing_ajax();
        if (! did_action('after_setup_theme')) {
            return $admin ? 'Crypto (Orboni)' : 'Crypto';
        }

        return $admin ? __('Crypto (Orboni)', 'orboni-for-wp-travel-engine') : __('Crypto', 'orboni-for-wp-travel-engine');
    }

    public function get_public_label(): string
    {
        return did_action('after_setup_theme') ? __('Crypto', 'orboni-for-wp-travel-engine') : 'Crypto';
    }

    /** What happens next, under Crypto on WP Travel Engine's older checkout template (its newer one draws {@see Orboni_WTE_Plugin::method_line()}). */
    public function get_description(): string
    {
        return did_action('after_setup_theme') ? Orboni_WTE_Plugin::method_text() : '';
    }

    /**
     * Beside the name in the admin's list of gateways; none on the site, where
     * WP Travel Engine's older checkout template would show the picture in
     * place of the name (its newer one shows {@see get_display_icon()}).
     */
    public function get_icon(): string
    {
        return is_admin() && ! wp_doing_ajax() ? plugins_url('assets/crypto.svg', ORBONI_WTE_FILE) : '';
    }

    public function get_display_icon(): string
    {
        return plugins_url('assets/crypto.svg', ORBONI_WTE_FILE);
    }

    /** Nothing under its name on the checkout: its line is drawn by {@see Orboni_WTE_Plugin::method_line()}. */
    public function get_info(): string
    {
        return '';
    }

    /** WP Travel Engine's own sandbox switch (Payments → General → Debug Mode) chooses the test key. */
    public function is_test_mode(): bool
    {
        return Orboni_WTE_Settings::mode() === 'test';
    }

    /**
     * Offered in any currency of WP Travel Engine's: a currency Orboni does
     * not take leaves crypto out when another way to pay remains, and is
     * refused, saying why, when crypto is the only one ({@see
     * Orboni_WTE_Plugin::methods()}). Hidden here, it would leave a checkout
     * with no way to pay, which WP Travel Engine saves as "Book Now Pay Later".
     */
    public function is_supports_currency(string $currency): bool
    {
        return true;
    }

    /**
     * WP Travel Engine's checkout saved the booking and its payment: the
     * customer is sent to Orboni's payment page, or back to the checkout
     * saying why not.
     */
    public function process_payment(Booking $booking, Payment $payment, BookingProcess $booking_instance): void
    {
        Orboni_WTE_Checkout::process($booking, $payment);
    }

    /** The same on WP Travel Engine's current cart. */
    public function process_payment_v2(Booking $booking, Payment $payment, BookingProcess $booking_instance)
    {
        Orboni_WTE_Checkout::process($booking, $payment);
    }
}
