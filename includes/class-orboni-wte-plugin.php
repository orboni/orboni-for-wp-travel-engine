<?php

use WPTravelEngine\Core\Booking\BookingProcess;

defined('ABSPATH') || exit;

/**
 * The gateway in WP Travel Engine: its parts registered, and the addresses a
 * customer is sent to (back from Orboni's payment page once paid, by its
 * back link, and "Pay with crypto" for a booking still waiting). Each is WP
 * Travel Engine's thank-you page with the plugin's own arguments; the
 * customer is then sent on to the booking's thank-you page as WP Travel
 * Engine shows it (its `payment_key`), whose box says what happened to the
 * crypto payment ({@see status_box()}).
 */
class Orboni_WTE_Plugin
{
    /** The query argument of the return, back and pay addresses. */
    public const ACTION_ARG = 'orboni_wte';

    /** The payment the address is for, and its key (WP Travel Engine's own payment key, a hash with the site's salt). */
    public const PAYMENT_ARG = 'orboni_wte_payment';

    public const KEY_ARG = 'orboni_wte_key';

    /** Orboni puts the page's id in its place in the return and back addresses. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    public const SESSION_ARG = 'orboni_session';

    /** Seconds the box keeps a one-time line (the back link, a pay link refused): the thank-you page is loaded right after. */
    private const SAY_SECONDS = 300;

    /** @var int the crypto payment whose thank-you page is being drawn now */
    private static $showing = 0;

    public static function register()
    {
        Orboni_WTE_Admin::register();
        Orboni_WTE_Payments::register();
        Orboni_WTE_Webhook::register();

        // Before WP Travel Engine reads its checkout (`init` at 12), after it read its cart (at 11).
        add_action('init', [Orboni_WTE_Checkout::class, 'guard'], 11);
        add_action('wptravelengine_after_booking_created', [Orboni_WTE_Checkout::class, 'reopen'], 1, 1);
        add_action('init', [self::class, 'thank_you_key'], 11);
        add_action('template_redirect', [self::class, 'on_return'], 1);

        add_filter('wptravelengine_filter_checkout_payment_methods', [self::class, 'methods'], 20, 1);
        add_action('wptravelengine_checkout_payment_methods', [self::class, 'checkout_notice'], 5);
        add_action('wp_travel_engine_before_billing_form', [self::class, 'checkout_notice'], 5);
        add_action('wptravelengine_'.Orboni_WTE_Settings::GATEWAY.'_payment_cc', [self::class, 'method_line']);

        add_action('wptravelengine_thankyou_before_content', [self::class, 'thank_you_opening'], 1);
        add_action('wptravelengine_thankyou_before_content', [self::class, 'thank_you_box'], 11);
        add_action('wptravelengine_thankyou_after_content', [self::class, 'thank_you_closing'], 99);
        add_action('wte_after_thankyou_booking_details_'.Orboni_WTE_Settings::GATEWAY, [self::class, 'legacy_box'], 10, 1);
        add_filter('gettext_wp-travel-engine', [self::class, 'heading'], 10, 2);
    }

    /**
     * Crypto left out of the checkout's ways to pay while it cannot take the
     * cart (no key of the Debug Mode's mode, a currency Orboni does not take,
     * under $1 in dollars) and another way remains. When it is the only one
     * it stays, and the checkout is refused when it is sent, saying why: with
     * no way to pay at all, WP Travel Engine would save the booking as "Book
     * Now Pay Later".
     *
     * @param  mixed  $methods
     * @return mixed
     */
    public static function methods($methods)
    {
        if (! is_array($methods) || ! isset($methods[Orboni_WTE_Settings::GATEWAY]) || count($methods) < 2) {
            return $methods;
        }
        global $wte_cart;
        $short = false;
        if (is_object($wte_cart) && method_exists($wte_cart, 'get_total_payable_amount') && Orboni_WTE_Settings::currency() === 'USD') {
            $amount = Orboni_WTE_Settings::minor((float) $wte_cart->get_total_payable_amount(), 'USD');
            $short = $amount > 0 && $amount < Orboni_WTE_Settings::MIN_CENTS;
        }
        if (Orboni_WTE_Settings::is_ready() && ! $short) {
            return $methods;
        }
        unset($methods[Orboni_WTE_Settings::GATEWAY]);

        return $methods;
    }

    /** Why crypto just refused the checkout: above its ways to pay, or above the older checkout template's form. */
    public static function checkout_notice()
    {
        static $said = false;
        $code = Orboni_WTE_Checkout::checkout_refusal();
        if ($code === '' || $said) {
            return;
        }
        $said = true;
        echo '<div class="wpte-checkout__notice orboni-wte-refused" role="alert" style="margin:0 0 16px;padding:12px 16px;border-left:4px solid #d63638;background:#fcf0f1;">'
            .esc_html(Orboni_WTE_Checkout::refusal($code, Orboni_WTE_Settings::currency())).'</div>';
    }

    /** What happens next with crypto: a new booking is saved and holds its seats; a payment of the rest of a booking (WP Travel Engine's due-payment link) is recorded on it. */
    public static function method_text()
    {
        global $wte_cart;
        if (is_object($wte_cart) && method_exists($wte_cart, 'get_booking_ref') && $wte_cart->get_booking_ref()) {
            return __('When you confirm, you pay what is due in crypto on Orboni\'s payment page: USDT, USDC, BTC, ETH and more, sent from your own wallet. The payment is recorded on your booking as soon as it arrives.', 'orboni-for-wp-travel-engine');
        }

        return __('When you confirm, your booking is saved and holds its seats while you pay in crypto on Orboni\'s payment page: USDT, USDC, BTC, ETH and more, sent from your own wallet. Your booking is confirmed as soon as the payment arrives.', 'orboni-for-wp-travel-engine');
    }

    /** What happens next, under crypto among the checkout's ways to pay. */
    public static function method_line()
    {
        echo '<div class="wpte-checkout__payment-method-info orboni-wte-method">'.esc_html(self::method_text()).'</div>';
    }

    /**
     * The thank-you page asked for by its key (WP Travel Engine's
     * `payment_key`) of one of crypto's payments: the key's short-lived link
     * to the payment put back when it is gone, as WP Travel Engine's own
     * return puts it (older releases keep it ten minutes, and find the
     * payment by nothing else).
     */
    public static function thank_you_key()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WP Travel Engine's own payment key, checked against the payment.
        $key = isset($_GET['payment_key']) && is_string($_GET['payment_key']) ? sanitize_text_field(wp_unslash($_GET['payment_key'])) : '';
        if ($key === '' || get_transient('payment_key_'.$key)) {
            return;
        }
        $payment_id = Orboni_WTE_Payments::by_key($key);
        if ($payment_id > 0) {
            set_transient('payment_key_'.$key, $payment_id, DAY_IN_SECONDS);
        }
    }

    /**
     * Where Orboni's payment page sends the customer (`return` once paid,
     * `cancel` by its back link), with the page's id; the payment's `pay`
     * link. Each argument added by add_query_arg(), which encodes nothing:
     * the placeholder's braces, which Orboni looks for, stay as they are.
     */
    public static function return_url($payment_id, $action, $session = '')
    {
        $url = (string) preg_replace('/#.*$/s', '', (string) wp_travel_engine_get_booking_confirm_url());
        if ($url === '' || wp_validate_redirect($url, '') === '') {
            $url = home_url('/');
        }
        $args = [
            self::ACTION_ARG => $action,
            self::PAYMENT_ARG => (string) (int) $payment_id,
            self::KEY_ARG => Orboni_WTE_Payments::key($payment_id),
        ];
        if ($session !== '') {
            $args[self::SESSION_ARG] = $session;
        }

        return add_query_arg($args, remove_query_arg([self::ACTION_ARG, self::PAYMENT_ARG, self::KEY_ARG, self::SESSION_ARG, 'payment_key'], $url));
    }

    /** The payment's "Pay with crypto" link. */
    public static function pay_url($payment_id)
    {
        return self::return_url($payment_id, 'pay');
    }

    /** The booking's thank-you page as WP Travel Engine shows it after a checkout (its payment key, its short-lived link to the payment set). */
    public static function confirmation_url($payment_id)
    {
        $payment = Orboni_WTE_Payments::payment($payment_id);
        if (! $payment) {
            return home_url('/');
        }
        $url = (string) BookingProcess::completion_redirect_url($payment);

        return wp_validate_redirect($url, '') !== '' ? $url : home_url('/');
    }

    /**
     * The customer back from the payment page, or paying a booking again. The
     * page they come from (the payment's current one when the address does
     * not name one of its own) is read and applied first, so the booking is
     * right even before the webhook comes, or without one; then they are
     * sent on to the booking's thank-you page, whose box says what happened:
     * paid, on its way, held, short; still open → the same payment page; ran
     * out → "Pay with crypto". By the page's back link that page, and no
     * other, is closed while it is this site's, open, with nothing paid on
     * it; its booking is then let go, as when a page runs out. Never a page
     * money is on its way to, nor one that ran out.
     */
    public static function on_return()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page or the booking's thank-you page; the payment's key checks it.
        if (! isset($_GET[self::ACTION_ARG], $_GET[self::PAYMENT_ARG], $_GET[self::KEY_ARG]) || ! is_string($_GET[self::ACTION_ARG]) || ! is_string($_GET[self::PAYMENT_ARG]) || ! is_string($_GET[self::KEY_ARG])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_GET[self::ACTION_ARG]));
        $payment_id = absint(wp_unslash($_GET[self::PAYMENT_ARG]));
        $key = sanitize_text_field(wp_unslash($_GET[self::KEY_ARG]));
        $from = isset($_GET[self::SESSION_ARG]) && is_string($_GET[self::SESSION_ARG]) ? sanitize_text_field(wp_unslash($_GET[self::SESSION_ARG])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! in_array($action, ['return', 'cancel', 'pay'], true)) {
            return;
        }

        nocache_headers();
        if (! defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page caches' own constant: this page is the customer's alone.
            define('DONOTCACHEPAGE', true);
        }
        if ($payment_id <= 0 || $key === '' || ! hash_equals(Orboni_WTE_Payments::key($payment_id), $key) || ! Orboni_WTE_Payments::ours($payment_id)) {
            wp_safe_redirect(home_url('/'));
            exit;
        }

        if ($action === 'pay') {
            // The payment's own link, with its key: this browser may see its thank-you page.
            self::make_mine($payment_id);
            self::pay($payment_id);

            return;
        }

        // The page the customer left, when it is one of the payment's own; otherwise its current one.
        $id = in_array($from, Orboni_WTE_Payments::sessions($payment_id), true) ? $from : Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_SESSION);
        $secret = $id !== '' ? Orboni_WTE_Settings::key_for_session($id) : '';
        $session = null;
        $result = '';
        if ($secret !== '') {
            $api = new Orboni_WTE_Api($secret);
            [$result, $session] = Orboni_WTE_Payments::sync($payment_id, $id);
            if ($action === 'cancel' && $result === 'applied' && Orboni_WTE_Payments::picking($payment_id, $session)) {
                // An address was shown: the customer may have sent to it from an exchange. Left open, its booking holding its
                // seats; said once, under the booking's lock (its notes are one list).
                $lock = Orboni_WTE_Payments::lock_name($payment_id);
                if (Orboni_WTE_Lock::take($lock)) {
                    try {
                        if (Orboni_WTE_Payments::spare($payment_id, $id)) {
                            Orboni_WTE_Payments::note($payment_id, sprintf(
                                /* translators: %s: Orboni checkout session id */
                                __('The customer went back from the Orboni payment page %s after choosing a coin on it, so it was left open, the booking holding its seats: they may have sent the payment from an exchange. A payment that arrives on it still pays this booking.', 'orboni-for-wp-travel-engine'),
                                $id
                            ));
                        }
                    } finally {
                        Orboni_WTE_Lock::release($lock);
                    }
                }
                self::say($payment_id, 'left_open', self::back_to($payment_id, $session));
            } elseif ($action === 'cancel' && $result === 'applied' && Orboni_WTE_Payments::is_untouched($payment_id, $session)) {
                // Left with nothing paid on it and nobody paying it: closed, so nothing arrives on it later.
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_WTE_Log::error(sprintf('Payment %d: the customer went back, but session %s could not be closed: %s', $payment_id, $id, $closed->get_error_message()));
                } else {
                    Orboni_WTE_Payments::closed_now($id);
                    // Paid in the meantime, it is answered as it is: the payment follows that. Its note written under the lock.
                    [$result, $read] = Orboni_WTE_Payments::sync($payment_id, $id, '', '', ! empty($closed['closed_at']) && ($closed['payment_status'] ?? '') === 'unpaid'
                        ? __('The customer left the Orboni payment page by its back link; the page was closed.', 'orboni-for-wp-travel-engine') : '');
                    $session = is_array($read) ? $read : $closed;
                    if (! empty($closed['closed_at']) && ($session['payment_status'] ?? '') === 'unpaid') {
                        // Released only when it was the page the booking waited on; another page that may still be paid keeps it
                        // held, as just applied; a payment that does not hold its booking (the rest of a booking, a booking
                        // another payment holds or one set by hand) leaves it as it is. Not applied (another request has the
                        // payment, Orboni not read): nothing said of the booking, which the next read releases or keeps.
                        if ($result !== 'applied') {
                            self::say($payment_id, 'checking');
                        } elseif (Orboni_WTE_Payments::released($payment_id)) {
                            self::say($payment_id, 'left');
                        } else {
                            self::say($payment_id, Orboni_WTE_Payments::holds($payment_id) ? 'left_kept' : 'left_due');
                        }
                    }
                }
            }
            if ($result === 'busy') {
                // The webhook is applying it: read only to tell the customer.
                $read = $api->get_session($id);
                $result = is_wp_error($read) && Orboni_WTE_Checkout::not_found($read) ? 'gone' : $result;
                $session = is_wp_error($read) ? null : $read;
                if ($action === 'cancel' && Orboni_WTE_Payments::picking($payment_id, $session)) {
                    self::say($payment_id, 'left_open', self::back_to($payment_id, $session));
                }
            }
            if ($action === 'cancel' && is_array($session) && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
                && ! Orboni_WTE_Payments::picking($payment_id, $session) && ! Orboni_WTE_Payments::is_untouched($payment_id, $session)) {
                // Gone back from a page still open past its time: neither cancelled nor kept for a coin.
                self::say($payment_id, 'unfinished');
            }
        }

        $state = self::state($payment_id);
        // On its way only for a page that pays the payment as it is now (paid in full and not recorded yet: the webhook has
        // the payment, a step of it failed); one paid in full that does not, "does not cover".
        if (in_array($state, ['open', 'expired'], true) && is_array($session) && Orboni_WTE_Checkout::money_moving($session)) {
            self::say($payment_id, Orboni_WTE_Checkout::arrived($payment_id, $session));
        } elseif ($state === 'open' && $action === 'return' && Orboni_WTE_Checkout::reusable($session) && (string) $session['id'] === $id) {
            // Still open: the page they came from, never another.
            Orboni_WTE_Checkout::redirect_to((string) $session['url']);
        } elseif (in_array($state, ['open', 'expired'], true) && ! is_array($session) && $result !== 'gone' && $id !== '') {
            // Orboni could not be read: nothing is said to be paid or not.
            self::say($payment_id, 'checking');
        }

        wp_safe_redirect(self::confirmation_url($payment_id), 303);
        exit;
    }

    /** "Pay with crypto" on a booking still waiting: its payment page, the one open or a new one; or the thank-you page saying why not. */
    private static function pay($payment_id)
    {
        $lock = Orboni_WTE_Payments::lock_name($payment_id);
        if (! Orboni_WTE_Lock::take($lock)) {
            // Another request records the payment now: its current page read only, to say what it shows.
            $current = Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_SESSION);
            $key = $current !== '' ? Orboni_WTE_Settings::key_for_session($current) : '';
            $session = $key !== '' ? (new Orboni_WTE_Api($key))->get_session($current) : null;
            self::say($payment_id, is_array($session) && Orboni_WTE_Payments::belongs($payment_id, $session) && Orboni_WTE_Checkout::money_moving($session)
                ? Orboni_WTE_Checkout::arrived($payment_id, $session) : 'checking');
        } else {
            try {
                // A new page counts toward the visitor's limit; the open one reused does not.
                $page = Orboni_WTE_Checkout::payment_page($payment_id, true);
            } finally {
                Orboni_WTE_Lock::release($lock);
            }
            if (is_string($page)) {
                Orboni_WTE_Checkout::redirect_to($page);
            }
            self::say($payment_id, $page->get_error_code());
        }
        wp_safe_redirect(self::confirmation_url($payment_id), 303);
        exit;
    }

    /** The cookie that tells this browser made a payment: one a payment, for 30 days. */
    private static function mine_cookie($payment_id)
    {
        return 'orboni_wte_'.(int) $payment_id;
    }

    /** What that cookie holds: a hash of the payment and its key, which only this site can make. */
    private static function mine_token($payment_id)
    {
        return hash_hmac('sha256', 'orboni_wte_mine|'.(int) $payment_id.'|'.Orboni_WTE_Payments::key($payment_id), wp_salt('auth'));
    }

    /**
     * This browser made the payment (its checkout saved it, or it opened the
     * payment's own pay link): a checkout refused for it may send it to the
     * payment's thank-you page, whose address carries the payment's key.
     */
    public static function make_mine($payment_id)
    {
        $name = self::mine_cookie($payment_id);
        $token = self::mine_token($payment_id);
        $_COOKIE[$name] = $token;
        if (! headers_sent()) {
            setcookie($name, $token, [
                'expires' => time() + 30 * DAY_IN_SECONDS,
                'path' => COOKIEPATH ?: '/',
                'domain' => (string) COOKIE_DOMAIN,
                'secure' => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    /** Whether this browser made the payment ({@see make_mine()}). */
    public static function mine($payment_id)
    {
        $name = self::mine_cookie($payment_id);
        $given = isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? sanitize_text_field(wp_unslash($_COOKIE[$name])) : '';

        return $given !== '' && hash_equals(self::mine_token($payment_id), $given);
    }

    /** A line for the box the next time it shows (the booking's thank-you page, loaded next), once; `$link`, where its "Pay with crypto" goes instead. */
    public static function say($payment_id, $what, $link = '')
    {
        set_transient('orboni_wte_say_'.(int) $payment_id, (string) $what.($link !== '' ? '|'.$link : ''), self::SAY_SECONDS);
    }

    /**
     * The way back to a page left open for the coin chosen on it: the
     * payment's "Pay with crypto" link, which opens it again, when it is the
     * payment's current page; the page itself when it is an older one.
     *
     * @param  array<string, mixed>  $session
     */
    private static function back_to($payment_id, array $session)
    {
        if ((string) $session['id'] !== Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_SESSION) && is_string($session['url'] ?? null)) {
            return (string) $session['url'];
        }

        return '';
    }

    /**
     * Where the payment is, for the customer: `paid`, `moving`, `held`,
     * `reversed_part` (part of the money that paid it left the chain),
     * `part_paid`, `settle`, `refused_taken`, `refused_past`,
     * `refused_cancelled`, `open` (waiting, its page can be paid), `expired`
     * (its page ran out and its booking was let go), `elsewhere` (paid
     * another way) or `closed`.
     */
    public static function state($payment_id)
    {
        if (Orboni_WTE_Payments::paid_by_us($payment_id)) {
            return 'paid';
        }
        if (Orboni_WTE_Payments::refused($payment_id)) {
            return Orboni_WTE_Checkout::refusal_code($payment_id);
        }
        if (Orboni_WTE_Payments::unfinished($payment_id) || Orboni_WTE_Payments::moving($payment_id)) {
            return 'moving';
        }
        if (Orboni_WTE_Payments::held($payment_id)) {
            return 'held';
        }
        if (Orboni_WTE_Payments::reversed_part($payment_id)) {
            // Part of the money that paid it left the chain: never "part of your payment arrived before the page closed".
            return 'reversed_part';
        }
        if (Orboni_WTE_Payments::part_paid_closed($payment_id)) {
            return 'part_paid';
        }
        if (Orboni_WTE_Payments::paid_short($payment_id)) {
            return 'settle';
        }
        if (Orboni_WTE_Payments::waiting($payment_id)) {
            return Orboni_WTE_Payments::released($payment_id) ? 'expired' : 'open';
        }
        $status = Orboni_WTE_Payments::booking_status(Orboni_WTE_Payments::booking_id($payment_id));
        if (Orboni_WTE_Payments::booking($payment_id) && Orboni_WTE_Payments::crypto($payment_id) && ! in_array($status, [Orboni_WTE_Payments::CANCELED, 'refunded'], true) && Orboni_WTE_Payments::due_minor($payment_id) <= 0) {
            return 'elsewhere';
        }

        return 'closed';
    }

    /**
     * What happened to the crypto payment, on the booking's thank-you page,
     * and "Pay with crypto" while it can be paid. Never a redirect by
     * itself: only the checkout sends the customer to Orboni's page.
     */
    public static function status_box($payment_id)
    {
        $state = self::state($payment_id);
        $said = (string) get_transient('orboni_wte_say_'.(int) $payment_id);
        if ($said !== '') {
            delete_transient('orboni_wte_say_'.(int) $payment_id);
        }
        [$said, $link] = array_pad(explode('|', $said, 2), 2, '');
        $status = Orboni_WTE_Payments::booking_status(Orboni_WTE_Payments::booking_id($payment_id));
        $paid = __('Your payment is complete, and your booking is confirmed. Thank you.', 'orboni-for-wp-travel-engine');
        if ($status === Orboni_WTE_Payments::CANCELED) {
            // Paid, then cancelled by the site.
            $paid = __('This booking was cancelled after your payment. Please contact us about it.', 'orboni-for-wp-travel-engine');
        } elseif ($status === 'refunded') {
            $paid = __('This booking was refunded after your payment. Please contact us if you have a question about it.', 'orboni-for-wp-travel-engine');
        }
        $texts = [
            'paid' => $paid,
            'elsewhere' => __('This booking was paid another way. Thank you.', 'orboni-for-wp-travel-engine'),
            'left' => __('The crypto payment was cancelled, and your booking released. Pay with crypto to book the same seats again while they are still free.', 'orboni-for-wp-travel-engine'),
            'left_kept' => __('The payment page you left was closed. Your booking holds its seats while you pay: pay with crypto here.', 'orboni-for-wp-travel-engine'),
            'left_due' => __('The payment page you left was closed, and nothing was paid on it. This payment is still due, and your booking is unchanged: pay with crypto here.', 'orboni-for-wp-travel-engine'),
            'reversed_part' => Orboni_WTE_Payments::released($payment_id)
                ? __('Part of your payment was reversed on the network, so your booking was cancelled. Please contact us about what arrived before paying again: it is not lost.', 'orboni-for-wp-travel-engine')
                : (Orboni_WTE_Payments::due_minor($payment_id) > 0
                    ? __('Part of your payment was reversed on the network, so it no longer pays your booking. Please contact us about what arrived before paying again: it is not lost.', 'orboni-for-wp-travel-engine')
                    // Paid another way since: nothing is due, what arrived is still to settle.
                    : __('Part of your payment was reversed on the network, and your booking was paid another way since. Please contact us about what arrived: it is not lost.', 'orboni-for-wp-travel-engine')),
            'closed' => __('This booking is no longer waiting for a crypto payment.', 'orboni-for-wp-travel-engine'),
        ];
        if (Orboni_WTE_Payments::holds($payment_id)) {
            // The booking waits as Pending for this payment, holding its seats.
            $texts += [
                'moving' => __('Your payment is on its way. Your booking keeps its seats, and is confirmed automatically as soon as the network confirms the transfer; you can close this page.', 'orboni-for-wp-travel-engine'),
                'held' => __('Your payment arrived, and waits for us to check it before your booking is confirmed. There is no need to pay again; please contact us if you have a question about it.', 'orboni-for-wp-travel-engine'),
                'open' => __('Your booking holds its seats while you pay. Pay in crypto on Orboni\'s payment page to confirm it.', 'orboni-for-wp-travel-engine'),
                'left_open' => __('The payment page was left open, since a coin was chosen on it, and your booking keeps its seats: a payment sent to it still confirms your booking. To go back to it, pay with crypto here.', 'orboni-for-wp-travel-engine'),
                'unfinished' => __('You left the payment page before paying. Your booking holds its seats while you pay: pay with crypto here.', 'orboni-for-wp-travel-engine'),
                'checking' => __('Your payment could not be checked just now. If you paid, your booking is confirmed automatically once the payment is confirmed; you can close this page.', 'orboni-for-wp-travel-engine'),
            ];
        } else {
            // A payment that does not hold its booking (the rest of a booking, a booking another payment holds or one set
            // by hand, one a reversal left as it was), or one whose booking was released: the booking is unchanged by it,
            // and the payment pays what is due.
            $texts += [
                'moving' => __('Your payment is on its way, and is recorded on your booking automatically as soon as the network confirms the transfer; you can close this page.', 'orboni-for-wp-travel-engine'),
                'held' => __('Your payment arrived, and waits for us to check it before it is recorded on your booking. There is no need to pay again; please contact us if you have a question about it.', 'orboni-for-wp-travel-engine'),
                'open' => Orboni_WTE_Payments::reversed($payment_id)
                    ? __('Your payment was reversed on the network, so it is due again. Pay it in crypto on Orboni\'s payment page; your booking is unchanged meanwhile.', 'orboni-for-wp-travel-engine')
                    : __('This payment is still due. Pay it in crypto on Orboni\'s payment page; your booking is unchanged meanwhile.', 'orboni-for-wp-travel-engine'),
                'left_open' => __('The payment page was left open, since a coin was chosen on it: a payment sent to it still pays what is due. To go back to it, pay with crypto here.', 'orboni-for-wp-travel-engine'),
                'unfinished' => __('You left the payment page before paying. This payment is still due: pay with crypto here.', 'orboni-for-wp-travel-engine'),
                'checking' => __('Your payment could not be checked just now. If you paid, it is recorded on your booking automatically once it is confirmed; you can close this page.', 'orboni-for-wp-travel-engine'),
            ];
        }
        // Released by this plugin: its page ran out, or the money that paid it left the chain.
        $texts['expired'] = Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_CLOSED) === 'reversed'
            ? __('Your payment was reversed on the network, so your booking was cancelled and its seats are free again. Pay with crypto to book the same seats again while they are still free.', 'orboni-for-wp-travel-engine')
            : __('The payment page closed before a payment arrived, so your booking was released and its seats are free again. Pay with crypto to book the same seats again while they are still free.', 'orboni-for-wp-travel-engine');
        $what = $state;
        // A line for this view only: what the customer just did, while the payment's own record says nothing more.
        if ($said !== '' && (in_array($state, ['open', 'expired'], true) || ($state === 'closed' && $said === 'cancelled'))) {
            $what = $said;
        }
        if ($state === 'open' && in_array($what, ['open', 'left_due', 'unfinished'], true) && Orboni_WTE_Payments::passed($payment_id)) {
            // Its booking was left to another payment that is still pending: never an invitation to pay the same money twice.
            $what = 'passed';
        }
        $text = $texts[$what] ?? Orboni_WTE_Checkout::refusal($what, Orboni_WTE_Payments::currency($payment_id));
        // Never after "no longer available" or "book again": "Pay with crypto" would only say it again.
        $payable = in_array($state, ['open', 'expired'], true) && ! in_array($what, ['moving', 'held', 'checking', 'taken', 'past', 'cancelled', 'settle', 'part_paid', 'passed'], true);
        $good = in_array($what, ['paid', 'moving', 'held', 'open', 'elsewhere', 'checking', 'waiting', 'left_open'], true);

        $html = '<div class="orboni-wte-status orboni-wte-status-'.esc_attr($what).($good ? ' is-good' : ' is-bad').'" role="status" style="margin:0 0 24px;padding:16px 20px;border-radius:8px;border:1px solid '.($good ? '#b7dfc3;background:#f1faf3' : '#f0c3c3;background:#fdf3f3').';">';
        $html .= '<p style="margin:0;">'.esc_html($text).'</p>';
        if ($payable) {
            $html .= '<p style="margin:12px 0 0;"><a class="wpte-checkout__form-submit-button orboni-wte-pay-link" href="'.esc_url($what === 'left_open' && $link !== '' ? $link : self::pay_url($payment_id)).'">'.esc_html__('Pay with crypto', 'orboni-for-wp-travel-engine').'</a></p>';
        }

        return $html.'</div>';
    }

    /** The crypto payment a thank-you page is for, while it is still crypto's, or 0. */
    private static function shown_payment()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WP Travel Engine's own payment key, checked against the payment.
        $key = isset($_GET['payment_key']) && is_string($_GET['payment_key']) ? sanitize_text_field(wp_unslash($_GET['payment_key'])) : '';
        $payment_id = $key !== '' ? Orboni_WTE_Payments::by_key($key) : 0;

        return $payment_id > 0 && Orboni_WTE_Payments::crypto($payment_id) ? $payment_id : 0;
    }

    /** The thank-you page of one of crypto's payments begins: its heading follows the payment ({@see heading()}). */
    public static function thank_you_opening()
    {
        self::$showing = self::shown_payment();
    }

    public static function thank_you_closing()
    {
        self::$showing = 0;
    }

    /** The box, under WP Travel Engine's banner on the thank-you page. */
    public static function thank_you_box()
    {
        $payment_id = self::$showing ?: self::shown_payment();
        if ($payment_id > 0) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html(), esc_attr() and esc_url() throughout.
            echo self::status_box($payment_id);
        }
    }

    /**
     * The box on WP Travel Engine's older thank-you page (its `legacy`
     * shortcode), after the booking's details.
     *
     * @param  mixed  $payment_id
     */
    public static function legacy_box($payment_id)
    {
        $payment_id = (int) $payment_id;
        if ($payment_id > 0 && Orboni_WTE_Payments::ours($payment_id) && Orboni_WTE_Payments::crypto($payment_id)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html(), esc_attr() and esc_url() throughout.
            echo self::status_box($payment_id);
        }
    }

    /**
     * The thank-you page's heading ("Booking Confirmed") while a crypto
     * payment is not paid yet: a booking it holds is not confirmed until the
     * money arrives; one it does not hold is said no more of than that the
     * payment is not complete. A booking the site cancelled or refunded after
     * it was paid is not called confirmed either.
     *
     * @param  mixed  $translation
     * @param  mixed  $text
     * @return mixed
     */
    public static function heading($translation, $text = '')
    {
        if (self::$showing <= 0 || $text !== 'Booking Confirmed') {
            return $translation;
        }
        $state = self::state(self::$showing);
        $status = Orboni_WTE_Payments::booking_status(Orboni_WTE_Payments::booking_id(self::$showing));
        if ($state === 'paid' && in_array($status, [Orboni_WTE_Payments::CANCELED, 'refunded'], true)) {
            // Paid, then cancelled or refunded by the site.
            return $status === 'refunded' ? __('Booking refunded', 'orboni-for-wp-travel-engine') : __('Booking cancelled', 'orboni-for-wp-travel-engine');
        }
        if ($state === 'paid' || $state === 'elsewhere') {
            return $translation;
        }
        $titles = [
            'open' => __('Waiting for your payment', 'orboni-for-wp-travel-engine'),
            'expired' => Orboni_WTE_Payments::meta(self::$showing, Orboni_WTE_Payments::META_CLOSED) === 'reversed'
                ? __('Booking cancelled', 'orboni-for-wp-travel-engine') : __('Booking released', 'orboni-for-wp-travel-engine'),
            'moving' => __('Payment on its way', 'orboni-for-wp-travel-engine'),
            'held' => __('Payment received', 'orboni-for-wp-travel-engine'),
        ];
        if ($state === 'reversed_part' && Orboni_WTE_Payments::released(self::$showing)) {
            $titles['reversed_part'] = __('Booking cancelled', 'orboni-for-wp-travel-engine');
        }
        if ($state === 'open' && Orboni_WTE_Payments::passed(self::$showing)) {
            // Its booking was left to another payment that is still pending: this one is not to be paid now.
            $titles['open'] = __('Payment not complete', 'orboni-for-wp-travel-engine');
        }
        if (isset($titles[$state])) {
            return $titles[$state];
        }

        // A booking that is not Pending (a payment of the rest, one set by hand) may be confirmed already: only the payment
        // is not complete. A booking this payment holds is Pending.
        return in_array($status, [Orboni_WTE_Payments::PENDING, Orboni_WTE_Payments::CANCELED, 'refunded'], true)
            ? __('Booking not confirmed', 'orboni-for-wp-travel-engine') : __('Payment not complete', 'orboni-for-wp-travel-engine');
    }
}
