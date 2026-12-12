<?php

use WPTravelEngine\Core\Booking\BookingProcess;
use WPTravelEngine\Core\Models\Post\Booking;
use WPTravelEngine\Core\Models\Post\Payment;

defined('ABSPATH') || exit;

/**
 * A payment's page at Orboni. WP Travel Engine's checkout saves the booking
 * and its payment, then asks the chosen gateway to take the money
 * ({@see Orboni_WTE_Gateway::process_payment()}); crypto opens the page with
 * {@see process()} and sends the customer there, as WP Travel Engine's own
 * PayPal sends them to PayPal. What crypto cannot take is refused before
 * WP Travel Engine saves anything ({@see guard()}), and what Orboni refuses
 * afterwards releases the booking just saved. The booking's "Pay with
 * crypto" link comes to {@see payment_page()}; the payment then follows
 * what is paid ({@see Orboni_WTE_Payments}).
 */
class Orboni_WTE_Checkout
{
    /**
     * Time a payment page must still have to be reused when the customer
     * opens it again: less, and they get a new one. A page Orboni still calls
     * open may be past its time (held open while a network cannot be read).
     */
    public const REUSE_MIN_SECONDS = 300;

    /**
     * The routes that make pages, limited by visitor
     * (`orboni_wp_travel_engine_limits`): `visitor`, the tries to make a
     * payment page (a crypto checkout sent, a new page from the pay link) a
     * visitor may make in `window` seconds, made or refused; `open`, the
     * crypto bookings of a visitor that may hold their seats at once while
     * their page is open.
     */
    public const LIMITS = ['visitor' => 20, 'window' => 600, 'open' => 3];

    /** The checkout's query argument that says why crypto refused, read once by the checkout's payment box. */
    public const REFUSED_ARG = 'orboni_wte_refused';

    /** The codes {@see refusal()} says on the checkout. */
    private const CHECKOUT_CODES = ['unavailable', 'currency', 'minimum_usd', 'minimum', 'amount', 'busy', 'open', 'closed', 'taken', 'past', 'cancelled', 'waiting',
        'paid', 'moving', 'held', 'part_paid', 'reversed_part', 'settle', 'refused_taken', 'refused_past', 'refused_cancelled', 'passed'];

    /** @var array{0: int, 1: int} the booking (and its payment) the checkout sent now takes up again after crypto released it: Pending again once WP Travel Engine has saved it */
    private static $reopen = [0, 0];

    /**
     * WP Travel Engine's checkout sent with crypto, or sent again for a
     * booking whose crypto money is moving: refused here, before WP Travel
     * Engine saves the booking (its form is posted to the page it is on, and
     * read on `init` at 12). A booking whose payment is on its way, held,
     * paid or refused is never rewritten by its checkout sent again: the
     * customer is sent to its confirmation instead. Crypto that cannot take
     * the payment (switched off, no key, a currency Orboni does not take,
     * under $1, too many tries or bookings holding seats from one visitor)
     * sends them back to the checkout, saying why, with nothing saved.
     *
     * Whatever way to pay is chosen: a booking cancelled since its checkout
     * saved it is taken up again only when crypto released it (its page ran
     * out, Orboni refused it) and its seats are still free, and it then waits
     * as Pending again with its seats counted ({@see reopen()}); otherwise
     * the customer is sent to its thank-you page, and the checkout sent again
     * makes a new booking. A payment of the rest of a booking whose crypto
     * payment still waits is refused too: the customer is sent to pay that.
     */
    public static function guard()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WP Travel Engine checks its own nonce right after; nothing is saved here.
        if (! isset($_POST[BookingProcess::NONCE_KEY]) || ! is_string($_POST[BookingProcess::NONCE_KEY])) {
            return;
        }
        $nonce = sanitize_text_field(wp_unslash($_POST[BookingProcess::NONCE_KEY]));
        $method = isset($_POST['wpte_checkout_paymnet_method']) && is_string($_POST['wpte_checkout_paymnet_method']) ? sanitize_text_field(wp_unslash($_POST['wpte_checkout_paymnet_method'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if (! wp_verify_nonce($nonce, BookingProcess::NONCE_ACTION)) {
            return;
        }
        global $wte_cart;
        if (! is_object($wte_cart) || ! method_exists($wte_cart, 'get_cart_key')) {
            return;
        }

        // The booking and payment this checkout saved before (the customer came back to it): WP Travel Engine takes them up again.
        $refs = function_exists('WTE') && isset(WTE()->session) ? WTE()->session->get('__cart_'.$wte_cart->get_cart_key()) : null;
        $payment_id = is_array($refs) ? (int) ($refs['payment_id'] ?? 0) : 0;
        if ($payment_id > 0 && Orboni_WTE_Payments::ours($payment_id)) {
            $why = self::settled($payment_id);
            if ($why !== '') {
                self::send_to($payment_id, $why);
            }
            if ($method === Orboni_WTE_Settings::GATEWAY && Orboni_WTE_Payments::passed($payment_id)) {
                // Its booking was left to another payment that is still pending: no crypto page beside it.
                self::send_to($payment_id, 'passed');
            }
            $booking_id = Orboni_WTE_Payments::booking_id($payment_id);
            if ($booking_id > 0 && in_array(Orboni_WTE_Payments::booking_status($booking_id), [Orboni_WTE_Payments::CANCELED, 'refunded'], true)) {
                // WP Travel Engine would save it again as it is, cancelled, counting no seats, and the gateway chosen would then
                // give it its status: a booking holding no seats. Taken up again only as one waiting, with its seats counted.
                $why = Orboni_WTE_Payments::released($payment_id) ? Orboni_WTE_Payments::unavailable($booking_id) : 'cancelled';
                if ($why !== '') {
                    WTE()->session->set('__cart_'.$wte_cart->get_cart_key(), []);
                    self::send_to($payment_id, $why);
                }
                self::$reopen = [$booking_id, $payment_id];
            }
        }

        // A payment of the rest (WP Travel Engine's due-payment link) while a crypto payment of the booking can still be paid,
        // or has money on its way or held: two payments of one booking open at once. One whose page ended unpaid does not stop it.
        $rest_of = method_exists($wte_cart, 'get_booking_ref') ? (int) $wte_cart->get_booking_ref() : 0;
        foreach ($rest_of > 0 ? Orboni_WTE_Payments::payment_ids($rest_of) : [] as $id) {
            if ($id !== $payment_id && Orboni_WTE_Payments::ours($id) && self::still_paying($id)) {
                Orboni_WTE_Log::info(sprintf('A payment of the rest of booking %d refused: its crypto payment %d can still be paid.', $rest_of, $id));
                self::send_to($id, 'waiting');
            }
        }
        if ($method !== Orboni_WTE_Settings::GATEWAY) {
            return;
        }

        $code = self::refusal_for_cart($wte_cart, $payment_id);
        if ($code !== '') {
            Orboni_WTE_Log::info(sprintf('Checkout refused before anything was saved: %s.', $code));
            self::back_to_checkout($code);
        }
    }

    /**
     * A crypto payment of the booking that can still be paid (its page open),
     * or has money on its way or held for review, or a step under way.
     */
    private static function still_paying($payment_id)
    {
        return Orboni_WTE_Payments::unfinished($payment_id)
            || (Orboni_WTE_Payments::waiting($payment_id) && (Orboni_WTE_Payments::page_open($payment_id) || Orboni_WTE_Payments::moving($payment_id) || Orboni_WTE_Payments::held($payment_id)));
    }

    /**
     * A checkout refused for one of crypto's payments: to that payment's
     * thank-you page, saying why, only when this browser made the payment
     * ({@see Orboni_WTE_Plugin::mine()}): its address carries the payment's
     * key. Anyone else is sent back to the checkout, saying why, without it.
     */
    private static function send_to($payment_id, $code)
    {
        if (Orboni_WTE_Plugin::mine($payment_id)) {
            Orboni_WTE_Plugin::say($payment_id, $code);
            self::redirect_local(Orboni_WTE_Plugin::confirmation_url($payment_id));
        }
        self::back_to_checkout(in_array($code, self::CHECKOUT_CODES, true) ? $code : 'unavailable');
    }

    /**
     * The booking crypto released, taken up again by its checkout sent again,
     * once WP Travel Engine has saved it (cancelled still, counting no seats)
     * and before the gateway chosen gives it its status: Pending again, its
     * seats counted, as this plugin holds one for its payment. Its seats are
     * looked at again here; taken meanwhile, nothing goes on.
     *
     * @param  mixed  $booking_id
     */
    public static function reopen($booking_id)
    {
        [$expected, $payment_id] = self::$reopen;
        self::$reopen = [0, 0];
        if ($expected <= 0 || (int) $booking_id !== $expected) {
            return;
        }
        // Under the booking's lock, as a payment arriving on it is recorded under it: never a booking it just gave set back.
        $lock = Orboni_WTE_Payments::lock_name($payment_id);
        if (! Orboni_WTE_Lock::take($lock)) {
            self::back_to_checkout('busy');
        }
        try {
            self::take_up($expected, $payment_id);
        } finally {
            Orboni_WTE_Lock::release($lock);
        }
    }

    /** {@see reopen()}, under the booking's lock. */
    private static function take_up($expected, $payment_id)
    {
        if (! Orboni_WTE_Payments::released($payment_id)) {
            return;
        }
        $why = Orboni_WTE_Payments::unavailable($expected);
        if ($why !== '') {
            global $wte_cart;
            if (is_object($wte_cart) && method_exists($wte_cart, 'get_cart_key')) {
                WTE()->session->set('__cart_'.$wte_cart->get_cart_key(), []);
            }
            Orboni_WTE_Lock::release(Orboni_WTE_Payments::lock_name($payment_id));
            self::send_to($payment_id, $why);
        }
        Orboni_WTE_Payments::hold_booking($payment_id, static function () use ($expected) {
            $booking = wptravelengine_get_booking($expected);
            if (! $booking) {
                return;
            }
            $booking->update_status(Orboni_WTE_Payments::PENDING);
            $booking = wptravelengine_get_booking($expected);
            if ($booking) {
                $booking->maybe_update_inventory();
            }
        });
        if (Orboni_WTE_Payments::holds($payment_id)) {
            Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_CLOSED, '');
            Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_FAILED, '');
            Orboni_WTE_Payments::note($payment_id, __('The checkout was sent again for this booking, released before when its payment page ended unpaid: its seats still free, it waits as Pending again, holding them.', 'orboni-for-wp-travel-engine'));
            // Should no page be made for it now, a read-back soon lets it go again.
            Orboni_WTE_Payments::check_soon($payment_id);
        }
    }

    /**
     * Why crypto cannot take the checkout's cart now (a code of
     * {@see refusal()}), or ''. Its tries are counted only once a page is
     * asked for; here they are only looked at.
     *
     * @param  object  $cart  WP Travel Engine's cart
     */
    private static function refusal_for_cart($cart, $payment_id)
    {
        $mode = $payment_id > 0 && Orboni_WTE_Payments::ours($payment_id) ? Orboni_WTE_Payments::mode($payment_id) : Orboni_WTE_Settings::mode();
        if (! Orboni_WTE_Settings::enabled() || Orboni_WTE_Settings::secret_key($mode) === '') {
            return 'unavailable';
        }
        $currency = Orboni_WTE_Settings::currency();
        if (! Orboni_WTE_Settings::supports_currency($currency)) {
            return 'currency';
        }
        $amount = method_exists($cart, 'get_total_payable_amount') ? Orboni_WTE_Settings::minor((float) $cart->get_total_payable_amount(), $currency) : 0;
        if ($amount <= 0) {
            return 'closed';
        }
        if ($currency === 'USD' && $amount < Orboni_WTE_Settings::MIN_CENTS) {
            return 'minimum_usd';
        }
        if (! self::allowed(false)) {
            return 'busy';
        }
        // A new booking holds seats; a payment of the rest of one does not.
        $holds = ! (method_exists($cart, 'get_booking_ref') && $cart->get_booking_ref());
        if ($holds && self::open_holds($payment_id) >= self::limits()['open']) {
            return 'open';
        }

        return '';
    }

    /**
     * Why a payment's record must not be rewritten by its checkout sent again
     * (a code of {@see refusal()}): its money is on its way, held, closed
     * part paid, short, paid, or paid with its booking not given; ''
     * otherwise.
     */
    public static function settled($payment_id)
    {
        if (Orboni_WTE_Payments::paid_by_us($payment_id)) {
            return 'paid';
        }
        if (Orboni_WTE_Payments::refused($payment_id)) {
            return self::refusal_code($payment_id);
        }
        if (Orboni_WTE_Payments::unfinished($payment_id) || Orboni_WTE_Payments::moving($payment_id)) {
            return 'moving';
        }
        if (Orboni_WTE_Payments::held($payment_id)) {
            return 'held';
        }
        if (Orboni_WTE_Payments::reversed_part($payment_id)) {
            return 'reversed_part';
        }
        if (Orboni_WTE_Payments::part_paid_closed($payment_id)) {
            return 'part_paid';
        }
        if (in_array('complete:paid', Orboni_WTE_Payments::states($payment_id), true)) {
            return 'settle';
        }

        return '';
    }

    /** To the checkout, saying why crypto refused (once, by its code). */
    private static function back_to_checkout($code)
    {
        $url = function_exists('wptravelengine_get_checkout_url') ? (string) wptravelengine_get_checkout_url() : '';
        if ($url === '') {
            $url = (string) wp_get_referer();
        }
        $url = (string) preg_replace('/#.*$/s', '', $url);
        if ($url === '' || wp_validate_redirect($url, '') === '') {
            $url = home_url('/');
        }
        self::redirect_local(add_query_arg(self::REFUSED_ARG, $code, remove_query_arg(self::REFUSED_ARG, $url)));
    }

    /** To one of this site's pages, now. */
    public static function redirect_local($url)
    {
        wp_safe_redirect($url, 303);
        exit;
    }

    /** The refusal the checkout's address carries, when it is one of crypto's, or ''. */
    public static function checkout_refusal()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a code, compared with crypto's own list and only shown.
        $code = isset($_GET[self::REFUSED_ARG]) && is_string($_GET[self::REFUSED_ARG]) ? sanitize_key(wp_unslash($_GET[self::REFUSED_ARG])) : '';

        return in_array($code, self::CHECKOUT_CODES, true) ? $code : '';
    }

    /**
     * WP Travel Engine has saved the booking and its payment, and asks crypto
     * to take it: the payment's page, made (or the one open reused for the
     * same amount and details), the customer sent there. A booking crypto
     * released before (its page ran out, and the customer sent the same
     * checkout again) comes back while its seats are still free. What Orboni
     * refuses releases the booking just saved, and sends the customer back
     * to the checkout, saying why.
     *
     * @param  Booking  $booking
     * @param  Payment  $payment
     */
    public static function process($booking, $payment)
    {
        $payment_id = (int) $payment->get_id();
        $booking_id = (int) $booking->get_id();
        // This browser's checkout saved the payment: its thank-you page may be shown to it.
        Orboni_WTE_Plugin::make_mine($payment_id);
        $lock = Orboni_WTE_Payments::lock_name($payment_id);
        if (! Orboni_WTE_Lock::take($lock)) {
            // A booking taken up again in this request is let go by a read-back soon ({@see reopen()}).
            self::back_to_checkout('busy');
        }
        try {
            $result = self::checkout_page($payment_id, $booking_id);
        } finally {
            Orboni_WTE_Lock::release($lock);
        }
        if (is_string($result)) {
            self::redirect_to($result);
        }
        $code = $result->get_error_code();
        if (in_array($code, ['paid', 'moving', 'held', 'part_paid', 'reversed_part', 'settle', 'refused_taken', 'refused_past', 'refused_cancelled'], true)) {
            self::send_to($payment_id, $code);
        }
        self::back_to_checkout(in_array($code, self::CHECKOUT_CODES, true) ? $code : 'unavailable');
    }

    /**
     * The checkout's page for the payment WP Travel Engine just saved.
     *
     * @return string|WP_Error the page's address; or why not, as a code of {@see refusal()}
     */
    private static function checkout_page($payment_id, $booking_id)
    {
        $fresh = ! Orboni_WTE_Payments::ours($payment_id);
        if (! $fresh) {
            $why = self::settled($payment_id);
            if ($why !== '') {
                return self::refused($why);
            }
        }
        $payment = Orboni_WTE_Payments::payment($payment_id);
        if (! $payment) {
            return self::refused('unavailable');
        }
        $currency = strtoupper((string) $payment->get_payable_currency());
        $currency = $currency !== '' ? $currency : Orboni_WTE_Settings::currency();
        $charge = (float) $payment->get_payable_amount();
        $due_payment = get_post_meta($payment_id, 'is_due_payment', true) === 'yes';
        $others = Orboni_WTE_Payments::others($payment_id);

        // What the payment is, written before anything is asked of Orboni: a new checkout of the same payment, with nothing paid on it, is taken as it is now.
        if ($fresh) {
            Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_MODE, Orboni_WTE_Settings::mode());
            Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_KEY, Orboni_WTE_Payments::key($payment_id));
            $holds = ! $due_payment && $others <= 0 && Orboni_WTE_Payments::booking_status($booking_id) === Orboni_WTE_Payments::PENDING;
            Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_BOOKING, $holds ? 'held' : '');
        }
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_CURRENCY, $currency);
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_LOCALE, self::request_locale());
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_CHARGE, (string) $charge);
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_OTHERS, (string) $others);
        $balance = max(0.0, Orboni_WTE_Payments::total($booking_id) - $others);
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_KIND, $charge + 0.00001 >= $balance ? 'whole' : 'part');
        // Tax and fees WP Travel Engine charges beyond the booking's total, which its total leaves out: kept, so what is due follows the total with them.
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_EXTRA, (string) round(max(0.0, $charge - $balance), 4));
        // WP Travel Engine's own count of a balance's charges, trusted for this payment only when it gives what this checkout charged.
        $host = Orboni_WTE_Payments::host_charge($booking_id, $balance);
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_HOST, $host !== null && abs($host - $charge) < 0.005 ? '1' : '');

        $mode = Orboni_WTE_Payments::mode($payment_id);
        $key = Orboni_WTE_Settings::secret_key($mode);
        $amount = Orboni_WTE_Settings::minor($charge, $currency);
        $why = '';
        if (! Orboni_WTE_Settings::enabled() || $key === '') {
            $why = 'unavailable';
        } elseif (! Orboni_WTE_Settings::supports_currency($currency)) {
            $why = 'currency';
        } elseif ($amount <= 0) {
            $why = 'closed';
        } elseif ($currency === 'USD' && $amount < Orboni_WTE_Settings::MIN_CENTS) {
            $why = 'minimum_usd';
        }
        // Released when its page ran out, and sent again: only while its seats are still free, and within the visitor's holds;
        // so is one left to another payment that is no longer pending.
        $released = Orboni_WTE_Payments::released($payment_id);
        $take_back = ! $fresh && ! $due_payment && self::takes_back($payment_id);
        if ($why === '' && $released) {
            $why = Orboni_WTE_Payments::unavailable($booking_id);
        }
        if ($why === '' && ($released || $take_back) && self::open_holds($payment_id) >= self::limits()['open']) {
            $why = 'open';
        }
        if ($why !== '') {
            return self::fail($payment_id, $why);
        }

        $page = self::session_url($payment_id, new Orboni_WTE_Api($key), $amount, $currency, $mode, true);
        if (is_wp_error($page)) {
            return self::fail($payment_id, $page->get_error_code());
        }
        if (! $due_payment && (Orboni_WTE_Payments::holds($payment_id) || $released || $take_back)) {
            // As WP Travel Engine's own gateways mark a booking whose payment is still to come: Pending, holding its seats.
            self::hold($payment_id, $charge, $released);
            if ($released && ! Orboni_WTE_Payments::holds($payment_id)) {
                Orboni_WTE_Payments::close_pages($payment_id, true, __('The booking could not be given back', 'orboni-for-wp-travel-engine'));

                return self::refused('taken');
            }
        }

        return $page;
    }

    /**
     * Crypto could not take the payment just saved: when the booking holds
     * its seats for it, it is released (so a checkout Orboni refuses holds
     * nothing), and the payment noted.
     *
     * @return WP_Error
     */
    private static function fail($payment_id, $code)
    {
        $reason = self::admin_reason($code, Orboni_WTE_Payments::currency($payment_id));
        if ($reason === '') {
            // Money on its way, held, part paid or paid on a page of it: the payment follows that; nothing to note or release.
            return self::refused($code);
        }
        Orboni_WTE_Payments::note($payment_id, sprintf(
            /* translators: %s: why, e.g. "Orboni does not take payments in NGN" */
            __('No Orboni payment page was made: %s. The customer was told on the checkout.', 'orboni-for-wp-travel-engine'),
            $reason
        ));
        if (Orboni_WTE_Payments::holds($payment_id)) {
            if (Orboni_WTE_Payments::page_open($payment_id)) {
                // Sent again, and no new page made: the page made before can still be paid, so the booking keeps its seats for it.
                Orboni_WTE_Payments::note($payment_id, __('The booking keeps its seats: its earlier Orboni payment page is still open, and can be paid until it runs out.', 'orboni-for-wp-travel-engine'));
            } else {
                Orboni_WTE_Payments::release_now($payment_id);
            }
        }

        return self::refused($code);
    }

    /**
     * Why no page was made, for the booking's notes (the admin's words, not
     * the customer's); '' when money is on its way, held, part paid or paid
     * on a page of the payment, which needs no note.
     */
    private static function admin_reason($code, $currency)
    {
        switch ($code) {
            case 'unavailable':
                return __('crypto is switched off, no secret key of the payment\'s mode is saved, or Orboni refused the key or could not be reached', 'orboni-for-wp-travel-engine');

            case 'currency':
                /* translators: %s: the currency code, e.g. NGN */
                return sprintf(__('Orboni does not take payments in %s', 'orboni-for-wp-travel-engine'), $currency);

            case 'closed':
                return __('nothing is due on the payment', 'orboni-for-wp-travel-engine');

            case 'minimum_usd':
            case 'minimum':
            case 'amount':
                return __('the amount is outside what Orboni takes (at least $1, and each network\'s own minimum)', 'orboni-for-wp-travel-engine');

            case 'taken':
                return __('the booking\'s seats were taken after it was released', 'orboni-for-wp-travel-engine');

            case 'past':
                return __('the booking\'s trip has started', 'orboni-for-wp-travel-engine');

            case 'open':
                return __('the visitor already has as many crypto bookings holding seats as one visitor may', 'orboni-for-wp-travel-engine');

            case 'busy':
                return __('the visitor made too many tries to open a payment page', 'orboni-for-wp-travel-engine');
        }

        return '';
    }

    /**
     * The payment's booking was left to another of its payments that was
     * pending then ({@see Orboni_WTE_Payments::release()}, `passed`), that
     * one is no longer pending, and the booking is still Pending: this
     * payment holds it again once its page is made, so the booking is
     * released when that page runs out unpaid.
     */
    private static function takes_back($payment_id)
    {
        return Orboni_WTE_Payments::mark($payment_id) === 'passed' && ! Orboni_WTE_Payments::passed($payment_id)
            && Orboni_WTE_Payments::booking_status(Orboni_WTE_Payments::booking_id($payment_id)) === Orboni_WTE_Payments::PENDING;
    }

    /**
     * The booking waiting as Pending for this payment, holding its seats: as
     * WP Travel Engine's own gateways mark one (`sync_payment_pending_metas()`),
     * and its seats counted again when it was released before.
     */
    private static function hold($payment_id, $amount, $released)
    {
        $booking_id = Orboni_WTE_Payments::booking_id($payment_id);
        $change = static function () use ($booking_id, $payment_id, $amount) {
            $booking = wptravelengine_get_booking($booking_id);
            if (! $booking) {
                return;
            }
            $booking->sync_payment_pending_metas((int) $payment_id, (float) $amount);
            $booking = wptravelengine_get_booking($booking_id);
            if ($booking) {
                $booking->maybe_update_inventory();
            }
        };
        Orboni_WTE_Payments::hold_booking($payment_id, $change);
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_FAILED, '');
        if ($released && Orboni_WTE_Payments::holds($payment_id)) {
            Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_CLOSED, '');
            Orboni_WTE_Payments::note($payment_id, __('The customer chose to pay with crypto again after the payment page ran out: the booking, its seats still free, waits as Pending again.', 'orboni-for-wp-travel-engine'));
        }
    }

    /**
     * The payment's page, from the booking's "Pay with crypto" link: the open
     * one for its amount and customer, or a new one. A booking this plugin
     * cancelled when its page ran out comes back first, as Pending, while its
     * seats are still free.
     *
     * @return string|WP_Error the page's address; or why not, as a code of {@see refusal()}: `paid` when it is paid already
     */
    public static function payment_page($payment_id, $limited = false)
    {
        $payment_id = (int) $payment_id;
        if (! Orboni_WTE_Payments::ours($payment_id) || ! Orboni_WTE_Payments::crypto($payment_id)) {
            return self::refused('closed');
        }
        $why = self::settled($payment_id);
        if ($why !== '') {
            return self::refused($why);
        }
        if (! Orboni_WTE_Payments::waiting($payment_id)) {
            return self::refused(Orboni_WTE_Payments::due_minor($payment_id) <= 0 && Orboni_WTE_Payments::booking($payment_id) ? 'elsewhere' : 'closed');
        }
        if (Orboni_WTE_Payments::passed($payment_id)) {
            // Its booking was left to another payment that is still pending: never a second payment of the same money.
            return self::refused('passed');
        }
        $take_back = self::takes_back($payment_id);

        $currency = Orboni_WTE_Payments::currency($payment_id);
        if (! Orboni_WTE_Settings::supports_currency($currency)) {
            return self::refused('currency', $currency);
        }
        // The payment's own mode: a live payment never gets a test page when Debug Mode is switched on later, nor a test one a live page.
        $mode = Orboni_WTE_Payments::mode($payment_id);
        $key = Orboni_WTE_Settings::secret_key($mode);
        if ($key === '' || ! Orboni_WTE_Settings::enabled()) {
            return self::refused('unavailable');
        }
        $amount = Orboni_WTE_Payments::due_minor($payment_id);
        if ($amount <= 0) {
            return self::refused('closed');
        }
        if ($currency === 'USD' && $amount < Orboni_WTE_Settings::MIN_CENTS) {
            return self::refused('minimum_usd');
        }
        // Its booking was let go when its page ran out: only while its seats are still free.
        $released = Orboni_WTE_Payments::released($payment_id);
        if ($released) {
            $why = Orboni_WTE_Payments::unavailable(Orboni_WTE_Payments::booking_id($payment_id));
            if ($why !== '') {
                return self::refused($why);
            }
        }
        if (($released || $take_back) && self::open_holds($payment_id) >= self::limits()['open']) {
            return self::refused('open');
        }

        // Opened again while money for it is on its way, or paid meanwhile on the page open before: the payment follows
        // that, never a second page. A page that cannot be read now may be one of those: none is made then.
        $existing = Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_SESSION);
        $session = null;
        if ($existing !== '' && ! Orboni_WTE_Payments::keyless_gone($payment_id, $existing)) {
            $existing_key = Orboni_WTE_Settings::key_for_session($existing);
            $session = $existing_key !== '' ? (new Orboni_WTE_Api($existing_key))->get_session($existing) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
        }
        if (is_wp_error($session) && ! self::not_found($session)) {
            Orboni_WTE_Log::error(sprintf('Payment %d: could not read session %s, so no new one is made: %s', $payment_id, $existing, $session->get_error_message()));

            return self::refused('unavailable');
        }
        if (is_array($session) && self::part_paid_closed($session)) {
            return self::refused('part_paid');
        }
        if (is_array($session) && self::money_moving($session)) {
            Orboni_WTE_Payments::sync($payment_id, $existing);
            $why = self::settled($payment_id);
            if ($why !== '' && $why !== 'settle') {
                return self::refused($why);
            }
            // Short once the payment's own record says so, or the page paid in full does not pay it as it is now (read
            // while another request records it); paid in full and covering it, not recorded yet (the webhook has the
            // payment, or a step of it failed), is money on its way.
            if (Orboni_WTE_Payments::paid_short($payment_id)) {
                return self::refused('settle');
            }

            return self::refused(self::arrived($payment_id, $session));
        }

        $page = self::session_url($payment_id, new Orboni_WTE_Api($key), $amount, $currency, $mode, $limited, $session);
        if (is_string($page)) {
            $payment = Orboni_WTE_Payments::payment($payment_id);
            if ($released) {
                self::hold($payment_id, Orboni_WTE_Settings::decimal($amount, $currency), true);
                if (! Orboni_WTE_Payments::holds($payment_id)) {
                    Orboni_WTE_Payments::close_pages($payment_id, true, __('The booking could not be given back', 'orboni-for-wp-travel-engine'));

                    return self::refused('taken');
                }
            } else {
                if ($payment && $payment->get_payment_status() === 'failed') {
                    // A payment of the rest whose page ran out: waiting for its money again.
                    Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_FAILED, '');
                    $payment->sync_metas(['_prev_payment_status' => 'failed', 'payment_status' => 'pending']);
                }
                if ($take_back) {
                    // Pending already, its seats counted: only marked as held by this payment.
                    Orboni_WTE_Payments::hold_booking($payment_id, static function () {});
                }
            }
        }

        return $page;
    }

    /** Orboni's payment page, a host of its own, allowed for one redirect. */
    public static function allow_host($url)
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
            $hosts[] = $host;

            return $hosts;
        });
    }

    /** To Orboni's payment page (its host allowed for this one redirect). */
    public static function redirect_to($url)
    {
        self::allow_host($url);
        wp_safe_redirect($url, 303);
        exit;
    }

    /** The code of {@see refusal()} for a payment paid whose booking could not be given. */
    public static function refusal_code($payment_id)
    {
        $why = Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_REFUSED);

        return in_array($why, ['taken', 'past', 'cancelled'], true) ? 'refused_'.$why : 'refused_taken';
    }

    /**
     * Money arrived, or is on its way, on this session: a payment the record
     * follows. Part of the amount is one only while its page is open (as
     * {@see Orboni_WTE_Payments::moving()} counts it): on a page that closed,
     * or one Orboni left part paid after money left the chain, it is not.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_moving(array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');

        return in_array($payment, ['paid', 'processing', 'held'], true)
            || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open');
    }

    /**
     * The page closed with part of the amount paid.
     *
     * @param  array<string, mixed>  $session
     */
    public static function part_paid_closed(array $session)
    {
        return ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'partially_paid';
    }

    /** Orboni has no such session (another key's, a site moved): nothing can be paid on it. */
    public static function not_found(WP_Error $error)
    {
        $data = $error->get_error_data();

        return $error->get_error_code() === 'orboni_bad_session_id' || (is_array($data) && (int) ($data['status'] ?? 0) === 404);
    }

    /**
     * A session the customer can still pay on: open, with its page, and more
     * than REUSE_MIN_SECONDS before it runs out.
     *
     * @param  mixed  $session
     */
    public static function reusable($session)
    {
        return is_array($session)
            && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null)
            && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS;
    }

    /**
     * The payment page for the payment: the open session for its amount and
     * customer, or a new one. A new one made because the amount or the
     * customer's details changed closes the page open before it with nothing
     * paid on it, so only the right one waits.
     *
     * @param  array<string, mixed>|WP_Error|null  $current  the payment's current session, when already read
     * @param  bool  $limited  a new page counts toward the visitor's limit
     * @return string|WP_Error the page's address, or what to tell the customer
     */
    private static function session_url($payment_id, Orboni_WTE_Api $api, $amount, $currency, $mode, $limited, $current = false)
    {
        $body = self::session_body($payment_id, $amount, $currency);
        $priced = self::priced($amount, $currency, $body);

        if ($current === false) {
            $existing = Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_SESSION);
            $existing_key = $existing !== '' ? Orboni_WTE_Settings::key_for_session($existing) : '';
            $current = $existing_key !== '' ? (new Orboni_WTE_Api($existing_key))->get_session($existing) : null;
            if (is_wp_error($current) && ! self::not_found($current)) {
                Orboni_WTE_Log::error(sprintf('Payment %d: could not read session %s, so no new one is made: %s', $payment_id, $existing, $current->get_error_message()));

                return self::refused('unavailable');
            }
            if (is_array($current) && self::money_moving($current)) {
                // Paid, or on its way, since it was last read: the payment follows that, never a second page.
                Orboni_WTE_Payments::sync($payment_id, $existing);
                $why = self::settled($payment_id);
                if ($why !== '' && $why !== 'moving') {
                    // Recorded just now: paid, refused, held, part paid, short.
                    return self::refused($why);
                }

                return self::refused(self::arrived($payment_id, $current));
            }
        }

        // Opened again for the same amount and customer: the session still open is reused,
        // unless it has run out or is about to (REUSE_MIN_SECONDS).
        if (self::reusable($current) && Orboni_WTE_Payments::belongs($payment_id, $current) && Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_AMOUNT) === $priced
            && strpos((string) $current['id'], $mode === 'test' ? 'cs_test_' : 'cs_live_') === 0) {
            Orboni_WTE_Log::info(sprintf('Payment %d: session %s reused.', $payment_id, $current['id']));

            return (string) $current['url'];
        }
        // A coin chosen on the open page for the same amount and details: the customer may be paying it. Not replaced,
        // whatever time it has left: a second page beside it would take a payment of its own.
        if (Orboni_WTE_Payments::picking($payment_id, $current) && is_string($current['url'] ?? null) && Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_AMOUNT) === $priced
            && strpos((string) $current['id'], $mode === 'test' ? 'cs_test_' : 'cs_live_') === 0) {
            Orboni_WTE_Log::info(sprintf('Payment %d: session %s, with a coin chosen on it, opened again.', $payment_id, $current['id']));

            return (string) $current['url'];
        }

        // The page open now asks another amount, or of other details, is of the other mode, or runs out
        // in under REUSE_MIN_SECONDS: replaced, and closed once the new one is made, while nothing is paid on it.
        $changed = is_array($current);

        // Each try to make a page counts, made or refused by Orboni; a page reused does not.
        if ($limited && ! self::allowed()) {
            return self::refused('busy');
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = (int) Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_ATTEMPT) + 1;
        $session = $api->create_session($body, self::idempotency_key($payment_id, $amount, $currency, $attempt));
        // A lost try was sent with other details: Orboni refuses the key for them, and a new one is taken.
        if (is_wp_error($session) && self::error_type($session) === 'idempotency_error' && (int) (($session->get_error_data())['status'] ?? 0) === 400) {
            $attempt++;
            $session = $api->create_session($body, self::idempotency_key($payment_id, $amount, $currency, $attempt));
        }
        $refusal = self::session_refusal($session, 'Payment '.$payment_id);
        if ($refusal !== null) {
            if (is_wp_error($session)) {
                Orboni_WTE_Payments::note($payment_id, sprintf(
                    /* translators: %s: Orboni's error, e.g. "authentication_error: Invalid API key." */
                    __('Orboni did not open a payment page: %s', 'orboni-for-wp-travel-engine'),
                    self::error_type($session).': '.$session->get_error_message()
                ));
            }

            return $refusal;
        }

        $known = Orboni_WTE_Payments::sessions($payment_id);
        $known[] = $session['id'];
        $expires = (int) ($session['expires_at'] ?? 0) ?: time() + HOUR_IN_SECONDS;

        // Saved before the customer sees the page: money on a page the payment does not
        // know would be nobody's. The same page comes back on the next try.
        Orboni_WTE_Payments::set_list($payment_id, Orboni_WTE_Payments::META_SESSIONS, array_values(array_unique($known)));
        if (! in_array($session['id'], Orboni_WTE_Payments::sessions($payment_id), true)) {
            Orboni_WTE_Log::error(sprintf('Payment %d: session %s was not saved with the payment.', $payment_id, $session['id']));

            return self::refused('unavailable');
        }
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_SESSION, $session['id']);
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_AMOUNT, $priced);
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_ATTEMPT, (string) $attempt);
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_EXPIRES, (string) $expires);
        Orboni_WTE_Payments::note($payment_id, sprintf(
            /* translators: 1: Orboni checkout session id, 2: the amount, with its currency */
            __('Customer sent to the Orboni payment page (session %1$s, %2$s).', 'orboni-for-wp-travel-engine'),
            $session['id'],
            Orboni_WTE_Settings::format_minor($amount, $currency)
        ));
        Orboni_WTE_Payments::schedule($payment_id, $expires);
        if ($changed) {
            self::close_replaced($payment_id, $current);
        }
        Orboni_WTE_Payments::set_meta($payment_id, Orboni_WTE_Payments::META_VISITOR, self::visitor());

        Orboni_WTE_Log::info(sprintf('Payment %d: session %s for %s.', $payment_id, $session['id'], Orboni_WTE_Settings::format_minor($amount, $currency)));

        return (string) $session['url'];
    }

    /**
     * What to tell the customer when Orboni made no page, logged; null when
     * it made one.
     *
     * @param  array<string, mixed>|WP_Error  $session
     * @return WP_Error|null
     */
    private static function session_refusal($session, $what)
    {
        if (is_wp_error($session)) {
            $type = self::error_type($session);
            Orboni_WTE_Log::error(sprintf('%s: Orboni refused a session (%s): %s', $what, $type, $session->get_error_message()));
            // Under the minimum of every network it could be paid on.
            if ($type === 'amount_too_small') {
                return self::refused('minimum');
            }
            // Outside Orboni's own limits, at either end.
            $param = is_array($session->get_error_data()) ? (string) (($session->get_error_data())['param'] ?? '') : '';
            if ($type === 'invalid_request_error' && $param === 'amount') {
                return self::refused('amount');
            }

            return self::refused('unavailable');
        }
        if (! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null)) {
            Orboni_WTE_Log::error(sprintf('%s: Orboni answered without a session id or url.', $what));

            return self::refused('unavailable');
        }

        return null;
    }

    /**
     * The page a new one replaced because the payment's amount or its
     * customer's details changed, closed while nobody may be paying it
     * ({@see Orboni_WTE_Payments::is_untouched()}: this site's, open,
     * nothing paid, within its time, no coin chosen): the customer pays the
     * new amount, from the corrected details, on the new one only. One with a
     * coin chosen on it is left to run out; a payment on it is said.
     *
     * @param  mixed  $previous  the page current before, as read
     */
    private static function close_replaced($payment_id, $previous)
    {
        if (! Orboni_WTE_Payments::is_untouched($payment_id, $previous)) {
            return;
        }
        $previous_key = Orboni_WTE_Settings::key_for_session((string) $previous['id']);
        $closed = $previous_key !== '' ? (new Orboni_WTE_Api($previous_key, true))->expire_session((string) $previous['id']) : new WP_Error('orboni_no_key', 'No key.');
        if (is_wp_error($closed)) {
            Orboni_WTE_Log::error(sprintf('Payment %d: session %s, replaced, could not be closed: %s', $payment_id, $previous['id'], $closed->get_error_message()));

            return;
        }
        if (! empty($closed['closed_at'])) {
            Orboni_WTE_Payments::closed_now((string) $previous['id']);
            Orboni_WTE_Payments::note($payment_id, sprintf(
                /* translators: %s: Orboni checkout session id */
                __('The payment page %s, with nothing paid on it, was closed: a new page was made in its place (the amount due or the customer\'s details changed, or it was about to run out).', 'orboni-for-wp-travel-engine'),
                (string) $previous['id']
            ));
        }
    }

    /**
     * What to tell the customer of money on the payment's page that has not
     * paid it (yet), as read just now: for a page paid in full, `moving` when
     * it pays the payment as it is now (still being recorded, by another
     * request that holds the booking or after a step that failed), `settle`
     * when it does not; `held` for money held for the site's review;
     * `moving` for anything else on its way.
     *
     * @param  array<string, mixed>  $session
     */
    public static function arrived($payment_id, array $session)
    {
        if (($session['status'] ?? '') === 'complete' && ($session['payment_status'] ?? '') === 'paid') {
            return Orboni_WTE_Payments::covered($payment_id, $session) ? 'moving' : 'settle';
        }

        return ($session['payment_status'] ?? '') === 'held' ? 'held' : 'moving';
    }

    /** "<amount><currency> <a hash of the session's body>": a page is reused only for the same. @param  array<string, mixed>  $body */
    private static function priced($amount, $currency, array $body)
    {
        return $amount.strtolower($currency).' '.substr(hash('sha256', (string) wp_json_encode($body)), 0, 12);
    }

    /** The language of this request: the signed-in traveller's own, or the site's. */
    private static function request_locale()
    {
        return (string) (is_user_logged_in() ? get_user_locale() : determine_locale());
    }

    /**
     * The session for a payment: what it books, for whom, and where the
     * customer comes back to. Made from the payment and its booking as they
     * are now: details the customer corrected on the checkout reach it.
     *
     * @return array<string, mixed>
     */
    public static function session_body($payment_id, $amount, $currency)
    {
        $booking_id = Orboni_WTE_Payments::booking_id($payment_id);
        $billing = get_post_meta($booking_id, 'billing_info', true);
        $email = is_array($billing) ? trim((string) ($billing['email'] ?? ''), " \t\n\r\0\x0B") : '';
        // The traveller's language at the checkout, kept on the payment: a later page (the pay link, opened by anyone) speaks it too.
        $locale = Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_LOCALE);
        $locale = $locale !== '' ? $locale : self::request_locale();
        $items = self::items($booking_id);
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);

        $body = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => self::fit($items !== '' ? $items : __('Trip booking', 'orboni-for-wp-travel-engine'), 250),
            'details' => self::fit(sprintf(
                /* translators: 1: what was booked, e.g. "Glacier Walk, January 20, 2027", 2: the booking's number, 3: site name */
                __('%1$s, booking #%2$s at %3$s', 'orboni-for-wp-travel-engine'),
                $items !== '' ? $items : __('Trip booking', 'orboni-for-wp-travel-engine'),
                (string) $booking_id,
                $site
            ), 500),
            'client_reference_id' => (string) (int) $payment_id,
            'customer_email' => is_email($email) ? $email : null,
            'locale' => str_replace('_', '-', (string) $locale),
            // Orboni puts the page's own id in place of the placeholder: the customer comes back to the page they left.
            'success_url' => Orboni_WTE_Plugin::return_url($payment_id, 'return', Orboni_WTE_Plugin::SESSION_PLACEHOLDER),
            'cancel_url' => Orboni_WTE_Plugin::return_url($payment_id, 'cancel', Orboni_WTE_Plugin::SESSION_PLACEHOLDER),
            'metadata' => array_filter([
                'wte_payment' => (string) (int) $payment_id,
                'wte_booking' => (string) $booking_id,
                'wte_site' => Orboni_WTE_Settings::site_key(),
            ], 'strlen'),
        ];

        return array_filter($body, static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /** What the booking is for: "Glacier Walk, January 20, 2027" for one trip, the names of several. */
    private static function items($booking_id)
    {
        $items = get_post_meta((int) $booking_id, 'order_trips', true);
        $names = [];
        $when = '';
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = trim(wp_strip_all_tags(html_entity_decode((string) ($item['title'] ?? get_the_title((int) ($item['ID'] ?? 0))), ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B");
            if ($name !== '') {
                $names[] = $name;
            }
            $start = Orboni_WTE_Payments::start((string) ($item['datetime'] ?? ''));
            if ($start !== false) {
                $format = (string) get_option('date_format').(! empty($item['has_time']) ? ', '.(string) get_option('time_format') : '');
                $when = wp_date($format, $start);
            }
        }
        if ($names === []) {
            return '';
        }

        return count($names) === 1 && $when !== '' ? $names[0].', '.$when : implode(', ', $names);
    }

    /**
     * At most `$max` characters, cut at a word with an ellipsis. Only the
     * multibyte functions WordPress provides without mbstring
     * (`mb_strlen()`, `mb_substr()`); the space looked for is one byte.
     */
    private static function fit($text, $max)
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r\0\x0B");
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = strrpos($cut, ' ');
        if ($space !== false && mb_strlen(substr($cut, 0, $space)) > $max / 2) {
            $cut = substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:').'…';
    }

    /**
     * The site, the payment, the amount and the try. A hash of the payment's
     * own key is in it too: a site restored from a backup numbers its posts
     * again, and Orboni keeps a key a day.
     */
    private static function idempotency_key($payment_id, $amount, $currency, $attempt)
    {
        $instance = substr(hash('sha256', Orboni_WTE_Payments::key($payment_id).'|'.(string) get_post_field('post_date_gmt', (int) $payment_id)), 0, 8);

        return sprintf('wte-%s-%d-%s-%d%s-%d', Orboni_WTE_Settings::site_key(), (int) $payment_id, $instance, $amount, strtolower($currency), $attempt);
    }

    private static function error_type(WP_Error $error)
    {
        $data = $error->get_error_data();

        return is_array($data) ? (string) ($data['type'] ?? '') : '';
    }

    private static function refused($code, $currency = '')
    {
        return new WP_Error($code, self::refusal($code, $currency));
    }

    /**
     * The limits, filterable (`orboni_wp_travel_engine_limits`): `visitor`,
     * the tries to make a page a visitor may send in `window` seconds;
     * `open`, their crypto bookings holding seats at once.
     *
     * @return array{visitor: int, window: int, open: int}
     */
    public static function limits()
    {
        $limits = apply_filters('orboni_wp_travel_engine_limits', self::LIMITS);
        $limits = is_array($limits) ? $limits : [];
        $out = [];
        foreach (self::LIMITS as $name => $default) {
            $out[$name] = max(1, (int) ($limits[$name] ?? $default));
        }

        return $out;
    }

    /**
     * This visitor, as a one-way hash of their address: their address as
     * the server sees it, or as `orboni_wp_travel_engine_visitor_address`
     * gives it (a site behind a proxy reads its forwarded header there).
     */
    public static function visitor()
    {
        $address = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $address = (string) apply_filters('orboni_wp_travel_engine_visitor_address', $address);
        // An IPv6 visitor is their /64: one connection is given a whole one.
        $packed = $address !== '' && strpos($address, ':') !== false ? @inet_pton($address) : false;
        if (is_string($packed) && strlen($packed) === 16) {
            $address = bin2hex(substr($packed, 0, 8)).'::/64';
        }

        return $address === '' ? '' : substr(hash_hmac('sha256', $address, wp_salt('nonce')), 0, 32);
    }

    /**
     * The visitor's crypto bookings holding their seats now: bookings Pending
     * for a payment of theirs that holds them, whose newest page is still
     * open. `$except`: the payment being paid now (its own booking is no
     * second one).
     */
    public static function open_holds($except = 0)
    {
        global $wpdb;

        $visitor = self::visitor();
        if ($visitor === '') {
            return 0;
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the payments' and bookings' meta as they are now.
        $count = $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT v.post_id) FROM %i v JOIN %i e ON e.post_id = v.post_id AND e.meta_key = %s JOIN %i h ON h.post_id = v.post_id AND h.meta_key = %s AND h.meta_value = %s'
            .' JOIN %i b ON b.post_id = v.post_id AND b.meta_key = %s JOIN %i s ON s.post_id = b.meta_value AND s.meta_key = %s AND s.meta_value = %s'
            .' WHERE v.meta_key = %s AND v.meta_value = %s AND v.post_id <> %d AND CAST(e.meta_value AS UNSIGNED) > %d',
            $wpdb->postmeta,
            $wpdb->postmeta,
            Orboni_WTE_Payments::META_EXPIRES,
            $wpdb->postmeta,
            Orboni_WTE_Payments::META_BOOKING,
            'held',
            $wpdb->postmeta,
            'booking_id',
            $wpdb->postmeta,
            'wp_travel_engine_booking_status',
            Orboni_WTE_Payments::PENDING,
            Orboni_WTE_Payments::META_VISITOR,
            $visitor,
            (int) $except,
            time()
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return (int) $count;
    }

    /**
     * One more try to make a page for this visitor, counted: whether it is
     * within the limit. `$count` false only looks (the checkout, before WP
     * Travel Engine saves anything).
     */
    public static function allowed($count = true)
    {
        $visitor = self::visitor();
        if ($visitor === '') {
            return true;
        }
        $limits = self::limits();
        if (wp_using_ext_object_cache()) {
            // A persistent object cache counts atomically: one counter for the visitor and the window.
            $key = $visitor.'_'.(int) floor(time() / $limits['window']);
            if (! $count) {
                $total = wp_cache_get($key, 'orboni_wte_limit');

                return $total === false || (int) $total < $limits['visitor'];
            }
            wp_cache_add($key, 0, 'orboni_wte_limit', $limits['window']);
            $total = wp_cache_incr($key, 1, 'orboni_wte_limit');

            return $total === false || (int) $total <= $limits['visitor'];
        }
        // Without one, a transient: two requests of the same instant may be counted as one.
        $name = 'orboni_wte_limit_'.$visitor;
        $seen = get_transient($name);
        $total = is_array($seen) ? (int) ($seen[0] ?? 0) : 0;
        $start = is_array($seen) ? (int) ($seen[1] ?? 0) : 0;
        if ($start <= time() - $limits['window']) {
            $total = 0;
            $start = time();
        }
        if (! $count) {
            return $total < $limits['visitor'];
        }
        $total++;
        set_transient($name, [$total, $start], max(1, $start + $limits['window'] - time()));

        return $total <= $limits['visitor'];
    }

    /**
     * What the customer is told when crypto cannot take the payment: on the
     * checkout, and on the booking's confirmation after its "Pay with
     * crypto" link.
     *
     * @param  string  $currency  the payment's currency, for `currency`
     */
    public static function refusal($code, $currency = '')
    {
        switch ($code) {
            case 'paid':
                // A deposit's payment complete leaves the rest of its booking due.
                return __('Your payment is complete. Thank you.', 'orboni-for-wp-travel-engine');

            case 'moving':
                // Said on the checkout, where the payment may hold its booking or not (the rest of a booking): the
                // booking's thank-you page says which ({@see Orboni_WTE_Plugin::status_box()}).
                return __('Your payment is on its way, and is recorded on your booking automatically as soon as the network confirms the transfer; you can close this page.', 'orboni-for-wp-travel-engine');

            case 'held':
                return __('Your payment arrived, and waits for us to check it before it is recorded on your booking. There is no need to pay again; please contact us if you have a question about it.', 'orboni-for-wp-travel-engine');

            case 'part_paid':
                return __('Part of your payment arrived before the payment page closed. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-wp-travel-engine');

            case 'passed':
                return __('Another payment of this booking is pending now. Please contact us before paying this one with crypto.', 'orboni-for-wp-travel-engine');

            case 'reversed_part':
                return __('Part of your payment was reversed on the network, so it no longer pays this booking. Please contact us about what arrived before paying again: it is not lost.', 'orboni-for-wp-travel-engine');

            case 'settle':
                return __('Your payment arrived, but it does not cover what is due on this booking now. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-wp-travel-engine');

            case 'refused_taken':
                return __('Your payment went through, but the seats you chose are no longer available. Do not pay again: contact us for a refund or another date.', 'orboni-for-wp-travel-engine');

            case 'refused_past':
                return __('Your payment went through after your trip had started. Do not pay again: contact us for a refund or another date.', 'orboni-for-wp-travel-engine');

            case 'refused_cancelled':
                return __('Your payment went through, but this booking was cancelled in the meantime. Do not pay again: contact us about it.', 'orboni-for-wp-travel-engine');

            case 'taken':
                return __('The seats you chose are no longer available, so this booking cannot be paid now. Please book again.', 'orboni-for-wp-travel-engine');

            case 'cancelled':
                return __('This booking was cancelled, so it cannot be paid now. Please book again.', 'orboni-for-wp-travel-engine');

            case 'waiting':
                return __('This booking is waiting for its crypto payment, and cannot be paid another way while it does. Please contact us to pay it another way.', 'orboni-for-wp-travel-engine');

            case 'past':
                return __('Your trip has already started, so this booking cannot be paid now. Please book again.', 'orboni-for-wp-travel-engine');

            case 'checking':
                return __('Your payment could not be checked just now. Please try again in a few minutes.', 'orboni-for-wp-travel-engine');

            case 'closed':
                return __('This booking is no longer waiting for a crypto payment.', 'orboni-for-wp-travel-engine');

            case 'elsewhere':
                return __('This booking was paid another way. Thank you.', 'orboni-for-wp-travel-engine');

            case 'currency':
                return $currency !== '' ? sprintf(
                    /* translators: %s: the currency code, e.g. NGN */
                    __('Crypto payments are not taken in %s.', 'orboni-for-wp-travel-engine'),
                    strtoupper((string) $currency)
                ) : __('Crypto payments are not taken in this currency.', 'orboni-for-wp-travel-engine');

            case 'minimum_usd':
                return __('This amount is below the minimum for a crypto payment ($1).', 'orboni-for-wp-travel-engine');

            case 'minimum':
                return __('This amount is below the minimum for a crypto payment.', 'orboni-for-wp-travel-engine');

            case 'amount':
                return __('This amount is too small or too large for a crypto payment.', 'orboni-for-wp-travel-engine');

            case 'busy':
                return __('Too many crypto payments from your connection just now. Please wait a few minutes and try again.', 'orboni-for-wp-travel-engine');

            case 'open':
                return __('You already have crypto bookings waiting for payment. Please pay one of them, or wait until its payment page runs out, before paying for another booking with crypto.', 'orboni-for-wp-travel-engine');
        }

        return __('Crypto payments are not available right now. Please try again in a minute, or choose another payment method.', 'orboni-for-wp-travel-engine');
    }
}
