<?php

use WPTravelEngine\Core\Booking\Inventory;

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its WP Travel Engine payment
 * and booking. The one place they change: the webhook, the customer's
 * return, the page's back link and the scheduled check all come here with
 * the session as Orboni shows it now, so the record follows whatever arrives
 * first, twice or out of order.
 *
 * The record is WP Travel Engine's own payment (post type `wte-payments`),
 * made by its checkout with the booking before the money: the booking waits
 * as Pending and holds its seats (WP Travel Engine counts every booking that
 * is not Canceled or Refunded against a departure's seats).
 *
 * - complete + paid → WP Travel Engine's own record of a paid gateway
 *   payment (`Booking::sync_payment_success_metas()`: the payment Completed,
 *   the booking Booked, its paid and due totals, its Booking Confirmation and
 *   Payment Confirmation emails), once;
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the site's review (held) → a note; the booking keeps its seats;
 * - expired with nothing paid and no money on any page → the booking
 *   Canceled, so its seats are free, and the payment Failed;
 * - paid late, up to a day after the page ended: the money is recorded, and
 *   the booking comes back while its seats are still free and its trip ahead;
 *   otherwise it stays Canceled, with the money on its payment, and the
 *   site's admin is emailed;
 * - money that paid it left the chain → the payment Failed, the totals
 *   counted again, and the booking Canceled while its trip has not started;
 *   one that started is left, and the admin emailed. Paid in full again →
 *   given back. Nothing else takes a paid booking back;
 * - cancelled, refunded, trashed or deleted in the admin, paid another way,
 *   or switched to another gateway → its pages that can still be paid, late
 *   payments included, are closed at Orboni; never one money is on its way
 *   to, which a note names instead.
 *
 * A record is marked in steps, and WP Travel Engine's work for a paid
 * payment can stop half way (another plugin ending the request in an
 * email). {@see META_STEP} keeps how far it got and which page paid it, and
 * {@see META_ACTIONS} whether that work began, so a later call does what is
 * left without doing anything twice.
 *
 * The notes are the payment's own, shown in the "Crypto payment (Orboni)" box
 * on the booking's screen; the customer hears only WP Travel Engine's own
 * emails. Money that needs the admins' hand also gets one email to the
 * site's admin address ({@see alert()}).
 */
class Orboni_WTE_Payments
{
    /** "live" or "test": WP Travel Engine's Debug Mode when the payment's first page was made. */
    public const META_MODE = '_orboni_mode';

    /** The currency the payment's pages ask in. */
    public const META_CURRENCY = '_orboni_currency';

    /** What the payment asked when its first page was made (a decimal), and of what: "whole" (all that was due) or "part" (a deposit, a request). */
    public const META_CHARGE = '_orboni_charge';

    public const META_KIND = '_orboni_kind';

    /** What the booking's other payments had paid then (a decimal): money paid another way since comes off what crypto asks. */
    public const META_OTHERS = '_orboni_others';

    /** WP Travel Engine's payment key, kept to find the payment by it. */
    public const META_KEY = '_orboni_key';

    /** The session the payment is paid on now. */
    public const META_SESSION = '_orboni_session_id';

    /** Every session made for the payment, as JSON: a customer may still pay an older one. */
    public const META_SESSIONS = '_orboni_session_ids';

    /** What the current session asks and of whom: "<amount><currency> <a hash of the session's body>". */
    public const META_AMOUNT = '_orboni_amount';

    public const META_ATTEMPT = '_orboni_attempt';

    public const META_EXPIRES = '_orboni_expires_at';

    /** What was last applied, by page, as JSON: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    /** How far its payment got, and the page that paid it: "paying cs_…", "paid cs_…", "refused cs_…", "reversing cs_…" or "reversed cs_…". */
    public const META_STEP = '_orboni_step';

    /** The webhook events already taken, as JSON, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** "began" once WP Travel Engine's work for the payment started, "ended" once all of it returned. */
    public const META_ACTIONS = '_orboni_actions';

    /** Sessions already said, in a note, to carry another site's marker (JSON). */
    public const META_FOREIGN = '_orboni_foreign';

    /** Sessions already said, in a note, to be passed over: their mode's key is gone and they can no longer be paid (JSON). */
    public const META_KEYLESS = '_orboni_keyless';

    /** What the payment page took: coin, amount, network (JSON). */
    public const META_PAID = '_orboni_payment';

    /** The reasons the site's admin was emailed about (JSON). */
    public const META_ALERTED = '_orboni_alerted';

    /** The payment's notes, oldest first (JSON: [time, text] each). */
    public const META_NOTES = '_orboni_notes';

    /**
     * What this plugin did to the booking: "held", "granted", "released",
     * "reversed", "kept"; '' when it is not the booking's to hold (a payment
     * of the rest). A change is marked before it is made ("to:<new>|<old>").
     */
    public const META_BOOKING = '_orboni_booking';

    /** "failed" while the payment has the Failed status this plugin gave it (its page ran out, its money left the chain): an admin's own status is told from it. */
    public const META_FAILED = '_orboni_failed';

    /** "expired", "refused" or "reversed" while this plugin, not an admin, cancelled the booking. */
    public const META_CLOSED = '_orboni_closed';

    /** The visitor who made the payment's newest page (a hash of their address): their bookings holding seats are counted. */
    public const META_VISITOR = '_orboni_visitor';

    /** Why a payment that arrived gave no booking: "taken", "past", "cancelled". */
    public const META_REFUSED = '_orboni_refused';

    /** The page paid in full again after its money left the chain, while that is being recorded: WP Travel Engine's emails are not sent twice. */
    public const META_AGAIN = '_orboni_again';

    /**
     * What the payment asked beyond the booking's balance when its page was
     * made (a decimal): the tax and fees WP Travel Engine charges on top of
     * the booking's total, which its total leaves out.
     */
    public const META_EXTRA = '_orboni_extra';

    /** "1" when WP Travel Engine's own count of a balance's charges ({@see host_charge()}) gave what the payment's checkout charged: then it says what is due. */
    public const META_HOST = '_orboni_host';

    /** When the payment reached its step: one reversal is told from the next. */
    public const META_STEP_AT = '_orboni_step_at';

    /** The traveller's language at the checkout: every page of the payment speaks it. */
    public const META_LOCALE = '_orboni_locale';

    /** "1" while someone else's change to the booking is still to be looked at: the request that made it could not take the booking's lock. */
    public const META_LOOK = '_orboni_look';

    /**
     * The page closed because less became due on the payment than it asked
     * (part of it paid another way, the price lowered): the booking keeps its
     * seats until that page would have run out.
     */
    public const META_RESIZED = '_orboni_resized';

    /**
     * A paid payment's other pages, still to be closed: kept ("<time> <token>
     * [pages that failed]") while a webhook's request, or one that could not
     * have the booking's lock, leaves the close to {@see CLOSE_HOOK} or the
     * payment's next read-back.
     */
    public const META_CLOSE = '_orboni_close';

    /** The pages the back link left open for the coin chosen on them, said once each (JSON). */
    public const META_SPARED = '_orboni_spared';

    /** The WP-Cron event that closes what a webhook's request kept: its answer never waits on Orboni. */
    public const CLOSE_HOOK = 'orboni_wte_close_pages';

    /** Seconds after a webhook's request kept its close before the event runs: that request holds the booking's lock until it ends. */
    private const CLOSE_DELAY = 60;

    public const EVENTS_KEPT = 30;

    public const NOTES_KEPT = 100;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    private const PAID = 'paid';

    private const REFUSED_STEP = 'refused';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    /** The scheduled read-back (WP-Cron). */
    public const CHECK_HOOK = 'orboni_wte_check_payment';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The payment's newest pages read by a check: a customer may have paid an older one. */
    private const PAGES_READ = 10;

    /** WP Travel Engine's booking statuses this plugin sets. */
    public const PENDING = 'pending';

    public const BOOKED = 'booked';

    public const CANCELED = 'canceled';

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /** @var array<string, true> pages closed in this request: a status change that follows does not read them again */
    private static $closed = [];

    /** @var bool while this plugin changes a payment or a booking itself: its own change closes no page */
    private static $changing = false;

    /** @var array<int, array{why: string, record: array<string, mixed>}> payments whose pages are closed once the request ends */
    private static $later = [];

    /** @var array<int, true> bookings another hand recorded a payment for, or changed, in this request */
    private static $touched = [];

    /** @var array<int, true> payments whose current page is closed because less is due than it asks, in this request */
    private static $resizing = [];

    /** @var bool whether {@see close_later()} is hooked to the request's end */
    private static $hooked = false;

    /** @var bool this request is Orboni's webhook: a paid payment's other pages are closed apart from it */
    private static $answering = false;

    /** @var array<int, true> paid payments whose other pages are closed once this request's answer is sent */
    private static $paid_closes = [];

    /** @var bool whether {@see close_at_end()} is hooked */
    private static $closing = false;

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        // A booking's status, a payment's status or gateway changed by anyone: WP Travel Engine's checkout, its admin
        // screens, its trash. Every one of its versions writes them as post meta.
        add_action('added_post_meta', [self::class, 'meta_changed'], 10, 4);
        add_action('updated_post_meta', [self::class, 'meta_changed'], 10, 4);
        // A booking or a payment deleted for good, before its meta goes.
        add_action('before_delete_post', [self::class, 'deleting'], 10, 1);
        add_action('wp_trash_post', [self::class, 'trashing'], 5, 1);
        add_action(self::CLOSE_HOOK, [self::class, 'close_queued']);
    }

    /** The payment as it is in the database now, or null. @return \WPTravelEngine\Core\Models\Post\Payment|null */
    public static function payment($payment_id)
    {
        $payment_id = (int) $payment_id;
        if ($payment_id <= 0) {
            return null;
        }
        clean_post_cache($payment_id);
        $payment = wptravelengine_get_payment($payment_id);

        return $payment && $payment->post && $payment->post->post_status !== 'trash' ? $payment : null;
    }

    /** The id of the booking a payment is for, or 0. */
    public static function booking_id($payment_id)
    {
        return (int) get_post_meta((int) $payment_id, 'booking_id', true);
    }

    /** The payment's booking as it is now, or null. @return \WPTravelEngine\Core\Models\Post\Booking|null */
    public static function booking($payment_id)
    {
        $booking_id = self::booking_id($payment_id);
        if ($booking_id <= 0) {
            return null;
        }
        clean_post_cache($booking_id);
        $booking = wptravelengine_get_booking($booking_id);

        return $booking && $booking->post && $booking->post->post_status !== 'trash' ? $booking : null;
    }

    /** A payment this gateway made a page for, as it is now, or null. @return \WPTravelEngine\Core\Models\Post\Payment|null */
    public static function ours($payment_id)
    {
        $payment = self::payment($payment_id);

        return $payment && self::meta($payment_id, self::META_MODE) !== '' ? $payment : null;
    }

    /** Still crypto's: its gateway is this one (a resubmission of the checkout may have switched it). */
    public static function crypto($payment_id)
    {
        return (string) get_post_meta((int) $payment_id, 'payment_gateway', true) === Orboni_WTE_Settings::GATEWAY;
    }

    /** @return string the meta's value, or '' */
    public static function meta($payment_id, $key)
    {
        if ((int) $payment_id <= 0) {
            return '';
        }
        wp_cache_delete((int) $payment_id, 'post_meta');
        $value = get_post_meta((int) $payment_id, $key, true);

        return is_scalar($value) ? (string) $value : '';
    }

    /** '' removes it. */
    public static function set_meta($payment_id, $key, $value)
    {
        if ((string) $value === '') {
            delete_post_meta((int) $payment_id, $key);

            return;
        }
        update_post_meta((int) $payment_id, $key, wp_slash((string) $value));
    }

    /** @return array<mixed> a meta kept as JSON */
    public static function json_meta($payment_id, $key)
    {
        $value = json_decode(self::meta($payment_id, $key), true);

        return is_array($value) ? $value : [];
    }

    /** @param  array<mixed>  $value */
    public static function set_list($payment_id, $key, array $value)
    {
        self::set_meta($payment_id, $key, $value === [] ? '' : (string) wp_json_encode($value));
    }

    /** @return list<string> */
    public static function sessions($payment_id)
    {
        return array_values(array_filter(self::json_meta($payment_id, self::META_SESSIONS), 'is_string'));
    }

    /** The mode the payment was made in (WP Travel Engine's Debug Mode then): its pages are made and read with that mode's key. */
    public static function mode($payment_id)
    {
        $saved = self::meta($payment_id, self::META_MODE);

        return $saved === 'test' || $saved === 'live' ? $saved : Orboni_WTE_Settings::mode();
    }

    /** The currency the payment's pages ask in: the one it was made in. */
    public static function currency($payment_id)
    {
        $saved = strtoupper(self::meta($payment_id, self::META_CURRENCY));

        return $saved !== '' ? $saved : Orboni_WTE_Settings::currency();
    }

    /** The payment's key (WP Travel Engine's own, a hash of the payment with the site's salt): the thank-you page and the return addresses carry it. */
    public static function key($payment_id)
    {
        return function_exists('wptravelengine_generate_key') ? (string) wptravelengine_generate_key((string) (int) $payment_id) : '';
    }

    /** The payment a key names, when it is one of this gateway's, or 0. */
    public static function by_key($key)
    {
        global $wpdb;

        if (! is_string($key) || preg_match('/^[a-f0-9]{4}-[a-f0-9]{5}-[a-f0-9]{5}-[a-f0-9]{4}$/', $key) !== 1) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the payment a key names, as it is now.
        $id = (int) $wpdb->get_var($wpdb->prepare('SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY post_id DESC LIMIT 1', $wpdb->postmeta, self::META_KEY, $key));

        return $id > 0 && hash_equals(self::key($id), $key) && self::ours($id) ? $id : 0;
    }

    /** The booking's payment ids, oldest first. @return list<int> */
    public static function payment_ids($booking_id)
    {
        $ids = get_post_meta((int) $booking_id, 'payments', true);

        return array_values(array_filter(array_map('intval', is_array($ids) ? $ids : [])));
    }

    /** A payment status WP Travel Engine counts as money taken. */
    public static function succeeded($status)
    {
        $success = function_exists('wptravelengine_success_payment_status') ? wptravelengine_success_payment_status() : ['completed' => ''];

        return is_array($success) && isset($success[(string) $status]);
    }

    /** What the booking's other payments paid, counted as WP Travel Engine counts a payment taken (a decimal). */
    public static function others($payment_id)
    {
        $booking_id = self::booking_id($payment_id);
        $paid = 0.0;
        foreach (self::payment_ids($booking_id) as $id) {
            if ($id === (int) $payment_id || get_post_status($id) === 'trash' || ! self::succeeded(get_post_meta($id, 'payment_status', true))) {
                continue;
            }
            $amount = get_post_meta($id, 'payment_amount', true);
            $paid += is_array($amount) ? (float) ($amount['value'] ?? 0) : 0.0;
        }

        return round($paid, 4);
    }

    /** The booking's total, as its checkout charged it (a decimal). */
    public static function total($booking_id)
    {
        $cart = get_post_meta((int) $booking_id, 'cart_info', true);

        return is_array($cart) ? (float) ($cart['totals']['total'] ?? ($cart['total'] ?? 0)) : 0.0;
    }

    /**
     * What the payment's crypto page is to be paid for now, as a decimal.
     * A payment of all that was due ("whole": the booking's full price, or
     * its whole balance) asks the booking's balance now, with the tax and
     * fees it asked beyond that balance then ({@see META_EXTRA}: WP Travel
     * Engine's total leaves them out): less what other ways paid since, more
     * or less when an admin changed its price; a part (a deposit, an amount
     * an admin requested) asks what it asked less what other ways paid
     * since, at most the balance with those charges.
     */
    public static function due($payment_id)
    {
        $booking_id = self::booking_id($payment_id);
        if ($booking_id <= 0) {
            return 0.0;
        }
        $others = self::others($payment_id);
        $total = self::total($booking_id);
        $balance = max(0.0, $total - $others);
        $charge = (float) self::meta($payment_id, self::META_CHARGE);
        $since = max(0.0, $others - (float) self::meta($payment_id, self::META_OTHERS));
        // A booking whose total cannot be read (no cart kept): what the payment asked, less what other ways paid since.
        if ($total <= 0) {
            return round(max(0.0, $charge - $since), 4);
        }
        $left = self::balance_due($payment_id, $balance);
        if (self::meta($payment_id, self::META_KIND) === 'part') {
            return round(max(0.0, min($charge - $since, $left)), 4);
        }

        return round(max(0.0, $left), 4);
    }

    /**
     * The booking's balance with its tax and fees: as WP Travel Engine would
     * charge it now ({@see host_charge()}) when its count gave what the
     * payment's checkout charged; otherwise the balance and the charges the
     * payment asked beyond it then ({@see META_EXTRA}).
     */
    private static function balance_due($payment_id, $balance)
    {
        $host = self::meta($payment_id, self::META_HOST) === '1' ? self::host_charge(self::booking_id($payment_id), $balance) : null;

        return $host !== null ? $host : $balance + max(0.0, (float) self::meta($payment_id, self::META_EXTRA));
    }

    /**
     * What WP Travel Engine's own payment of a balance of the booking would
     * charge now, tax and fees included, as its checkout for the rest counts
     * them: the fees the booking was charged, from its cart (WP Travel
     * Engine 6.9 and later: all of them; before, its tax alone), each a
     * percentage of what WP Travel Engine applies it to (the tax on the
     * balance and the fees taxed with it). Null when it cannot say: a fee of
     * a fixed amount.
     *
     * @param  float  $balance  what is left of the booking's total, without tax and fees
     */
    public static function host_charge($booking_id, $balance)
    {
        $cart = get_post_meta((int) $booking_id, 'cart_info', true);
        $fees = is_array($cart) && isset($cart['fees']) && is_array($cart['fees']) ? $cart['fees'] : [];
        $all = defined('WP_TRAVEL_ENGINE_VERSION') && version_compare((string) WP_TRAVEL_ENGINE_VERSION, '6.9.0', '>=');
        $tax = 0.0;
        $taxed = 0.0;
        $untaxed = 0.0;
        foreach ($fees as $fee) {
            $name = is_array($fee) ? (string) ($fee['name'] ?? '') : '';
            $class = is_array($fee) ? (string) ($fee['_class_name'] ?? '') : '';
            // WP Travel Engine passes over a fee whose class is gone, one charged up front only, and before 6.9 all but the tax.
            if ($class === '' || ! class_exists($class) || ($name !== 'tax' && ! $all) || self::toggled($fee['apply_upfront'] ?? false)) {
                continue;
            }
            if ((string) ($fee['adjustment_type'] ?? 'percentage') !== 'percentage') {
                return null;
            }
            $rate = (float) ($fee['percentage'] ?? 0) / 100;
            if ($name === 'tax') {
                $tax = $rate;
            } elseif (self::toggled($fee['apply_tax'] ?? true)) {
                $taxed += $balance * $rate;
            } else {
                $untaxed += $balance * $rate;
            }
        }
        $payable = $balance + $taxed;

        return round(max(0.0, $payable + $payable * $tax + $untaxed), 4);
    }

    /** A switch as WP Travel Engine saves one: true, "yes", "1"… */
    private static function toggled($value)
    {
        return in_array(is_string($value) ? strtolower($value) : $value, [true, 1, '1', 'yes', 'on', 'true'], true);
    }

    /** What is left to pay on the booking, with its tax and fees ({@see balance_due()}), in the currency's smallest unit. */
    public static function balance_minor($payment_id)
    {
        $total = self::total(self::booking_id($payment_id));

        return $total > 0 ? Orboni_WTE_Settings::minor(max(0.0, self::balance_due($payment_id, max(0.0, $total - self::others($payment_id)))), self::currency($payment_id)) : 0;
    }

    /** What is due, in the payment currency's smallest unit. */
    public static function due_minor($payment_id)
    {
        return Orboni_WTE_Settings::minor(self::due($payment_id), self::currency($payment_id));
    }

    /** The booking's status now. */
    public static function booking_status($booking_id)
    {
        wp_cache_delete((int) $booking_id, 'post_meta');

        return (string) get_post_meta((int) $booking_id, 'wp_travel_engine_booking_status', true);
    }

    /**
     * What this plugin did to the booking, as its status now says. A change is
     * marked before it is made ("to:<new>|<old>"), since WP Travel Engine's
     * emails run inside it and another plugin may end the request there: the
     * booking's status then tells whether it was made.
     */
    public static function mark($payment_id)
    {
        $mark = self::meta($payment_id, self::META_BOOKING);
        if (strpos($mark, 'to:') !== 0) {
            return $mark;
        }
        [$new, $old] = array_pad(explode('|', substr($mark, 3), 2), 2, '');

        return self::booking_status(self::booking_id($payment_id)) === self::mark_status($new) ? $new : $old;
    }

    /** The status a booking has while it carries the mark. */
    private static function mark_status($mark)
    {
        $statuses = ['held' => self::PENDING, 'granted' => self::BOOKED, 'released' => self::CANCELED, 'reversed' => self::CANCELED];

        return $statuses[$mark] ?? '';
    }

    /** The plugin holds the booking: it gave it the status it has now. */
    public static function holds($payment_id, $mark = 'held')
    {
        return self::mark($payment_id) === $mark && self::booking_status(self::booking_id($payment_id)) === self::mark_status($mark);
    }

    /**
     * The booking moved by `$change` (which sets its status) and marked `$mark`: the mark saved first as
     * a change under way, the change made (WP Travel Engine's emails may run then), the mark saved as done.
     */
    private static function move($payment_id, $mark, callable $change)
    {
        $was = self::mark($payment_id);
        self::set_meta($payment_id, self::META_BOOKING, 'to:'.$mark.'|'.$was);
        self::$changing = true;
        try {
            $change();
        } finally {
            self::$changing = false;
        }
        self::set_meta($payment_id, self::META_BOOKING, self::booking_status(self::booking_id($payment_id)) === self::mark_status($mark) ? $mark : $was);
    }

    /** The booking moved to Pending for the payment by `$change`, marked as one this plugin holds. */
    public static function hold_booking($payment_id, callable $change)
    {
        self::move($payment_id, 'held', $change);
    }

    /**
     * Waiting for its crypto money: no page paid it, it is still crypto's,
     * WP Travel Engine has not marked it paid, its booking is there and not
     * cancelled by someone else (this plugin's own release aside), and
     * something is due.
     */
    public static function waiting($payment_id)
    {
        $payment = self::payment($payment_id);
        $booking_id = self::booking_id($payment_id);
        if (! $payment || $booking_id <= 0 || ! self::booking($payment_id) || in_array(self::step($payment_id)[0], [self::PAYING, self::PAID, self::REFUSED_STEP], true)) {
            return false;
        }
        if (! self::crypto($payment_id) || self::succeeded(get_post_meta((int) $payment_id, 'payment_status', true)) || self::stopped_by_admin($payment_id)) {
            return false;
        }
        $status = self::booking_status($booking_id);
        if (in_array($status, [self::CANCELED, 'refunded'], true) && ! in_array(self::mark($payment_id), ['released', 'reversed'], true)) {
            return false;
        }

        return self::due_minor($payment_id) > 0;
    }

    /** This plugin cancelled the booking (its page ran out unpaid, or its money left the chain), and nobody opened it since. */
    public static function released($payment_id)
    {
        return self::meta($payment_id, self::META_CLOSED) !== '' && in_array(self::mark($payment_id), ['released', 'reversed'], true)
            && self::booking_status(self::booking_id($payment_id)) === self::CANCELED;
    }

    /**
     * A note on the payment, which the "Crypto payment (Orboni)" box on the
     * booking's screen shows its admins. Without the payment (deleted), the
     * debug log has it.
     */
    public static function note($payment_id, $message)
    {
        $text = sanitize_textarea_field($message);
        if (! get_post((int) $payment_id)) {
            Orboni_WTE_Log::error(sprintf('Payment %d: %s', (int) $payment_id, $text));

            return;
        }
        $notes = self::json_meta($payment_id, self::META_NOTES);
        $notes[] = [time(), $text];
        self::set_list($payment_id, self::META_NOTES, array_slice($notes, -self::NOTES_KEPT));
    }

    /** @return list<array{0: int, 1: string}> */
    public static function notes($payment_id)
    {
        $notes = [];
        foreach (self::json_meta($payment_id, self::META_NOTES) as $note) {
            if (is_array($note) && isset($note[0], $note[1])) {
                $notes[] = [(int) $note[0], (string) $note[1]];
            }
        }

        return $notes;
    }

    /** The booking's number as WP Travel Engine shows it ("#123"), without the sign. */
    public static function code($payment_id)
    {
        return (string) self::booking_id($payment_id);
    }

    /**
     * One email to the site's admin about a payment, once for each reason:
     * money that needs them (held for review, closed part paid, short of
     * what is due now, arrived for a booking not waiting for it, paid twice,
     * seats taken meanwhile, a trip that started before its money left the
     * chain, still not complete after the watch). Plain text, a link to the
     * booking's screen.
     *
     * The reason is marked before the email goes (every one kept), so an
     * email the site's mailer refuses is logged as such and not sent again:
     * the payment's note says it all the same.
     *
     * @return bool whether it was sent now (false when it was sent before, or the mailer refused it)
     */
    public static function alert($payment_id, $reason, $text)
    {
        $alerted = array_values(array_filter(self::json_meta($payment_id, self::META_ALERTED), 'is_string'));
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        if (get_post((int) $payment_id)) {
            self::set_list($payment_id, self::META_ALERTED, $alerted);
        }
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $summary = json_decode(self::meta($payment_id, self::META_PAID), true);
        $paid = is_array($summary) && isset($summary['amount'], $summary['coin'])
            ? sprintf('%s %s (%s)', $summary['amount'], $summary['coin'], (string) ($summary['received'] ?? ''))
            : '';
        $body = $text."\n\n"
            .($paid !== '' ? sprintf(
                /* translators: %s: what was paid, e.g. "25.00 USDT (25.00 USD)" */
                __('Paid: %s', 'orboni-for-wp-travel-engine'),
                $paid
            )."\n" : '')
            .sprintf(
                /* translators: 1: the booking's number, 2: the booking's screen in the admin */
                __('The booking: #%1$s, %2$s', 'orboni-for-wp-travel-engine'),
                self::code($payment_id),
                admin_url('post.php?post='.self::booking_id($payment_id).'&action=edit')
            )."\n";
        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: the booking's number */
                __('[%1$s] A crypto payment needs your attention: booking #%2$s', 'orboni-for-wp-travel-engine'),
                $site,
                self::code($payment_id)
            ), $body);
        } catch (Throwable $e) {
            // Another plugin's mailer: the note says it all the same.
            Orboni_WTE_Log::error(sprintf('Payment %d: the email to the site\'s admin failed (%s): %s', (int) $payment_id, $reason, $e->getMessage()));

            return false;
        }
        if (! $sent) {
            // The site's mailer refused it: logged, and not tried again (the note says it all the same).
            Orboni_WTE_Log::error(sprintf('Payment %d: the email to the site\'s admin could not be sent (%s).', (int) $payment_id, $reason));

            return false;
        }
        Orboni_WTE_Log::error(sprintf('Payment %d: the site\'s admin was emailed (%s).', (int) $payment_id, $reason));

        return true;
    }

    /**
     * True the first time it is asked for this payment and `$what`, marked
     * among the reasons said ({@see META_ALERTED}, every one kept): a note
     * written once, however many closes or reads come by it.
     */
    private static function first_time($payment_id, $what)
    {
        if (self::alerted($payment_id, $what)) {
            return false;
        }
        $said = array_values(array_filter(self::json_meta($payment_id, self::META_ALERTED), 'is_string'));
        $said[] = $what;
        self::set_list($payment_id, self::META_ALERTED, $said);

        return true;
    }

    /** Whether the site's admin was emailed (or the email tried) for this reason already. */
    private static function alerted($payment_id, $reason)
    {
        return in_array($reason, array_values(array_filter(self::json_meta($payment_id, self::META_ALERTED), 'is_string')), true);
    }

    /**
     * The session is this payment's (its id among the payment's pages, the
     * payment as its reference) but names another site: this site's address
     * changed (http to https, a www) after the page was made. It is left
     * alone, and a note says why, once a page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function foreign($payment_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        if ($id === '' || ! in_array($id, self::sessions($payment_id), true) || (string) ($session['client_reference_id'] ?? '') !== (string) (int) $payment_id) {
            return;
        }
        $said = array_values(array_filter(self::json_meta($payment_id, self::META_FOREIGN), 'is_string'));
        if (in_array($id, $said, true)) {
            return;
        }
        $said[] = $id;
        self::set_list($payment_id, self::META_FOREIGN, $said);
        self::note($payment_id, sprintf(
            /* translators: %s: Orboni checkout session id */
            __('Orboni\'s payment page %s was made for this payment, but under another address of this site (the site\'s address changed since, from http to https or to or from www, say). It is left alone here; check it in the Orboni dashboard and record the payment by hand if it was paid.', 'orboni-for-wp-travel-engine'),
            $id
        ));
        Orboni_WTE_Log::error(sprintf('Payment %d: session %s was made under another address of this site; left alone.', (int) $payment_id, $id));
    }

    /**
     * A booking's status or price, a payment's status or a payment's gateway
     * written by someone else: what it means for crypto's pages is worked out once
     * the request ends, when every change of the screen that made it is
     * saved.
     *
     * @param  mixed  $meta_id
     * @param  mixed  $object_id
     * @param  mixed  $meta_key
     * @param  mixed  $value
     */
    public static function meta_changed($meta_id, $object_id, $meta_key, $value)
    {
        if (self::$changing || ! in_array($meta_key, ['wp_travel_engine_booking_status', 'payment_status', 'payment_gateway', 'payments', 'cart_info'], true)) {
            return;
        }
        $type = get_post_type((int) $object_id);
        if ($type === 'wte-payments' && $meta_key === 'payment_status' && is_string($value) && ! self::succeeded($value) && self::paid_by_us((int) $object_id)) {
            self::set_back((int) $object_id, $value);
        }
        if ($type === 'booking') {
            self::touch((int) $object_id);
        } elseif ($type === 'wte-payments') {
            $booking_id = self::booking_id($object_id);
            if ($booking_id > 0) {
                self::touch($booking_id);
            } else {
                // A payment WP Travel Engine is creating: its booking is written next.
                self::$touched[-(int) $object_id] = true;
                self::hook();
            }
        }
    }

    /**
     * A payment crypto paid, set to another status by someone else: a note.
     * The booking's screen saves its payments' statuses from its form, so a
     * screen opened before the payment was recorded and saved after it puts
     * back the status it showed (Pending). WP Travel Engine 6.9's screen
     * saves through its REST app, which posts no field of this plugin's, so
     * a stale save is not told from a meant one: the note asks to check it.
     * Nothing is changed back by itself.
     */
    private static function set_back($payment_id, $status)
    {
        $lock = self::lock_name($payment_id);
        if (! Orboni_WTE_Lock::take($lock)) {
            // Another request writes the payment's notes now: the line goes to the log instead of being lost there.
            Orboni_WTE_Log::error(sprintf('Payment %d: paid with crypto, set to %s by someone else (its booking\'s screen, say).', (int) $payment_id, (string) $status));

            return;
        }
        try {
            $paid_by = self::step($payment_id)[1];
            self::note($payment_id, sprintf(
                /* translators: 1: Orboni checkout session id, 2: the payment's new status, e.g. "pending" */
                __('This payment was paid with crypto (Orboni payment page %1$s), and its status was set to %2$s by someone else: on the booking\'s screen, say (one opened before the payment was recorded and saved after it puts back the status it showed then). If that was not meant, set it back to Completed.', 'orboni-for-wp-travel-engine'),
                $paid_by,
                $status
            ));
        } catch (Throwable $e) {
            // A listener of WordPress's: the change itself goes on.
            Orboni_WTE_Log::error(sprintf('Payment %d: set to %s after it was paid, but that could not be noted: %s', (int) $payment_id, (string) $status, $e->getMessage()));
        } finally {
            Orboni_WTE_Lock::release($lock);
        }
    }

    /** A booking whose crypto payments are looked at once the request ends. */
    private static function touch($booking_id)
    {
        self::$touched[(int) $booking_id] = true;
        self::hook();
    }

    private static function hook()
    {
        if (! self::$hooked) {
            self::$hooked = true;
            add_action('shutdown', [self::class, 'close_later'], 1);
        }
    }

    /**
     * A booking or a payment being trashed: WP Travel Engine cancels a trashed
     * booking itself (its status Canceled, its seats freed), which is looked
     * at once the request ends; a payment trashed is no longer the booking's.
     *
     * @param  mixed  $post_id
     */
    public static function trashing($post_id)
    {
        $type = get_post_type((int) $post_id);
        if ($type === 'wte-payments' && self::ours($post_id)) {
            self::later((int) $post_id, __('The payment was deleted', 'orboni-for-wp-travel-engine'), true);
        } elseif ($type === 'booking') {
            self::touch((int) $post_id);
        }
    }

    /**
     * A booking or a payment about to be deleted for good: what crypto's pages
     * are is kept now, before the meta goes, and they are closed at the end
     * of the request.
     *
     * @param  mixed  $post_id
     */
    public static function deleting($post_id)
    {
        $type = get_post_type((int) $post_id);
        if ($type === 'wte-payments' && self::meta($post_id, self::META_MODE) !== '') {
            self::later((int) $post_id, __('The payment was deleted', 'orboni-for-wp-travel-engine'), true);
        } elseif ($type === 'booking') {
            foreach (self::payment_ids((int) $post_id) as $id) {
                if (self::meta($id, self::META_MODE) !== '') {
                    self::later($id, __('The booking was deleted', 'orboni-for-wp-travel-engine'), true);
                }
            }
        }
    }

    /**
     * A payment's pages closed once the request ends, outside WP Travel
     * Engine's own work (a booking saved, a delete). What its pages are is
     * kept now: a deleted payment's meta is gone by then.
     *
     * @param  bool  $gone  the payment or its booking is being deleted
     */
    private static function later($payment_id, $why, $gone = false, $only = null)
    {
        if ($payment_id <= 0) {
            return;
        }
        self::hook();
        $record = self::$later[$payment_id]['record'] ?? self::record($payment_id);
        $record['gone'] = ! empty($record['gone']) || $gone;
        if (is_array($only)) {
            // These pages alone (the one less is due than it asks; the ones a payment on another page left).
            $record['sessions'] = array_values(array_intersect((array) $record['sessions'], $only));
        }
        self::$later[$payment_id] = ['why' => $why, 'record' => $record];
    }

    /** What closing a payment's pages needs, kept while its meta is there. @return array<string, mixed> */
    private static function record($payment_id)
    {
        return [
            'sessions' => self::sessions($payment_id),
            'states' => self::states($payment_id),
            'expires' => (int) self::meta($payment_id, self::META_EXPIRES),
            'gone' => false,
        ];
    }

    /**
     * The bookings changed by someone else in this request, and the pages of
     * the payments given up on, looked at now it ends.
     */
    public static function close_later()
    {
        $touched = self::$touched;
        self::$touched = [];
        $bookings = [];
        foreach (array_keys($touched) as $booking_id) {
            // A payment created in this request: its booking is known now.
            $booking_id = $booking_id < 0 ? self::booking_id(-$booking_id) : $booking_id;
            if ($booking_id > 0) {
                $bookings[$booking_id] = true;
            }
        }
        foreach (array_keys($bookings) as $booking_id) {
            // Under the booking's lock, as a read-back and the pay link work on it.
            $lock = 'orboni_wte_lock_b'.$booking_id;
            $payments = array_values(array_filter(self::payment_ids($booking_id), [self::class, 'ours']));
            if (! Orboni_WTE_Lock::take($lock)) {
                // Another request has the booking: a read-back soon looks at its payments ({@see check()}).
                foreach ($payments as $payment_id) {
                    self::set_meta($payment_id, self::META_LOOK, '1');
                    self::add_check($payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
                }

                continue;
            }
            try {
                foreach ($payments as $payment_id) {
                    self::give_up($payment_id);
                }
                self::close_now($payments);
            } finally {
                Orboni_WTE_Lock::release($lock);
            }
        }
        // Payments and bookings trashed or deleted: what was kept of their pages.
        self::close_now(null);
    }

    /** The payment looked at after someone else's change ({@see given_up()}): its pages to close once the request ends, or nothing. */
    private static function give_up($payment_id)
    {
        if (isset(self::$later[$payment_id])) {
            return;
        }
        try {
            $why = self::given_up($payment_id);
            if ($why !== '') {
                // Less due than its page asks: that page alone, the one {@see untouched()} read.
                $resized = self::meta($payment_id, self::META_RESIZED);
                self::later($payment_id, $why, false, isset(self::$resizing[$payment_id]) && $resized !== '' ? [$resized] : null);
                unset(self::$resizing[$payment_id]);
            }
        } catch (Throwable $e) {
            Orboni_WTE_Log::error(sprintf('Payment %d, changed by someone else: %s', $payment_id, $e->getMessage()));
        }
    }

    /**
     * The pages of the payments given up in this request closed now: of
     * `$only` (under their booking's lock), or all the others left.
     *
     * @param  list<int>|null  $only
     */
    private static function close_now($only)
    {
        foreach (self::$later as $payment_id => $what) {
            if (is_array($only) && ! in_array((int) $payment_id, $only, true)) {
                continue;
            }
            unset(self::$later[$payment_id]);
            $lock = is_array($only) ? '' : self::lock_name($payment_id);
            if ($lock !== '' && ! Orboni_WTE_Lock::take($lock)) {
                $lock = '';
            }
            try {
                $record = $what['record'];
                $exists = self::payment($payment_id) !== null && empty($record['gone']);
                // A payment still there is read as it is now, its pages those chosen when it was given up.
                self::close_pages($payment_id, $exists, (string) $what['why'], $exists ? array_merge(self::record($payment_id), ['sessions' => (array) $record['sessions']]) : $record);
                if (! $exists) {
                    wp_clear_scheduled_hook(self::CHECK_HOOK, [(int) $payment_id]);
                }
            } finally {
                if ($lock !== '') {
                    Orboni_WTE_Lock::release($lock);
                }
            }
        }
    }

    /**
     * Why the payment is no longer to be paid with crypto, after someone
     * else's change: its booking cancelled, refunded or trashed, its gateway
     * switched, nothing due from crypto any more (paid another way); '' while
     * it still waits, or once a page of it paid it.
     */
    private static function given_up($payment_id)
    {
        if (in_array(self::step($payment_id)[0], [self::PAYING, self::PAID, self::REFUSED_STEP, self::REVERSING], true)) {
            return '';
        }
        $booking = self::booking($payment_id);
        if (! $booking) {
            return __('The booking was deleted', 'orboni-for-wp-travel-engine');
        }
        $status = self::booking_status(self::booking_id($payment_id));
        if (in_array($status, [self::CANCELED, 'refunded'], true) && ! in_array(self::mark($payment_id), ['released', 'reversed'], true)) {
            return $status === 'refunded' ? __('The booking was refunded', 'orboni-for-wp-travel-engine') : __('The booking was cancelled', 'orboni-for-wp-travel-engine');
        }
        if (! self::crypto($payment_id)) {
            return __('The payment was switched to another way to pay', 'orboni-for-wp-travel-engine');
        }
        if (self::stopped_by_admin($payment_id)) {
            return __('The payment was cancelled', 'orboni-for-wp-travel-engine');
        }
        if (self::succeeded(get_post_meta((int) $payment_id, 'payment_status', true)) || self::due_minor($payment_id) <= 0) {
            self::paid_elsewhere($payment_id);
            // Its pages nobody may be paying closed, as when crypto pays it: one with a coin chosen on it is left, and money on
            // it said.
            self::close_paid($payment_id);

            return '';
        }
        // Less due now than the open page asks (part of it paid another way, the price lowered): that page is closed, so it
        // is never paid for more than is due, but only while nobody may be paying it ({@see untouched()}); the booking keeps
        // its seats until it would have run out, and "Pay with crypto" makes a page for what is due. A page left open is
        // recorded when paid, with a note and an email to send the difference back ({@see covers()}).
        $current = self::meta($payment_id, self::META_SESSION);
        $asked = (int) self::meta($payment_id, self::META_AMOUNT);
        if (self::page_open($payment_id) && $asked > self::due_minor($payment_id) && self::untouched($payment_id, $current)) {
            self::$resizing[$payment_id] = true;
            if (self::meta($payment_id, self::META_RESIZED) !== $current) {
                self::set_meta($payment_id, self::META_RESIZED, $current);
                self::note($payment_id, __('Less became due on this payment than its open payment page asked, so that page is closed. The booking keeps its seats until the page would have run out; "Pay with crypto" on its confirmation makes a page for what is due.', 'orboni-for-wp-travel-engine'));
            }

            return sprintf(
                /* translators: 1: what the page asked, 2: what is due now, each with its currency */
                __('Less is due on this payment now (%2$s) than its open payment page asked (%1$s)', 'orboni-for-wp-travel-engine'),
                Orboni_WTE_Settings::format_minor($asked, self::currency($payment_id)),
                Orboni_WTE_Settings::format_minor(self::due_minor($payment_id), self::currency($payment_id))
            );
        }

        return '';
    }

    /**
     * The payment's page, as Orboni shows it now, is one nobody may be paying:
     * this site's, open, unpaid, within its time, and no coin picked on it yet.
     * A page closed while a transfer to it is being sent would hold that
     * transfer for review; Orboni keeps a page open past its time while it
     * cannot read a network.
     */
    private static function untouched($payment_id, $session_id)
    {
        $key = $session_id !== '' ? Orboni_WTE_Settings::key_for_session($session_id) : '';
        $session = $key !== '' ? (new Orboni_WTE_Api($key))->get_session($session_id) : null;
        if (is_wp_error($session)) {
            // Not read: left open, as one that may be paid ({@see covers()} says what it paid over).
            Orboni_WTE_Log::error(sprintf('Payment %d: session %s could not be read to see whether it can be closed: %s', (int) $payment_id, $session_id, $session->get_error_message()));
        }

        return self::is_untouched($payment_id, $session);
    }

    /**
     * A page of this payment that nobody may be paying, as just read: this
     * site's, open, nothing paid, within its time, and no coin chosen on it.
     * A coin chosen means an address was shown, and the customer may have
     * sent to it from an exchange; Orboni's page chooses the coin by itself
     * when it offers only one.
     *
     * @param  mixed  $session
     */
    public static function is_untouched($payment_id, $session)
    {
        return is_array($session) && self::belongs($payment_id, $session) && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time() && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * A page of this payment, open with nothing paid, with a coin chosen on
     * it: the customer may be paying it.
     *
     * @param  mixed  $session
     */
    public static function picking($payment_id, $session)
    {
        return is_array($session) && self::belongs($payment_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its note is written once however often the customer
     * comes back by it.
     */
    public static function spare($payment_id, $session_id)
    {
        $spared = array_values(array_filter(self::json_meta($payment_id, self::META_SPARED), 'is_string'));
        if (in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        self::set_list($payment_id, self::META_SPARED, array_slice($spared, -self::PAGES_READ));

        return true;
    }

    /**
     * Whether the page, paid in full, pays the payment as it is now (what is
     * due from it, in its currency and mode): read only, nothing noted. What
     * the customer is told while another request records it.
     *
     * @param  array<string, mixed>  $session
     */
    public static function covered($payment_id, array $session)
    {
        $due = self::due_minor($payment_id);

        return ! empty($session['livemode']) === (self::mode($payment_id) === 'live')
            && strtoupper((string) ($session['currency'] ?? '')) === self::currency($payment_id)
            && $due > 0 && (int) ($session['amount_total'] ?? 0) >= $due;
    }

    /**
     * The payment marked Cancelled, Failed, Refunded… on the booking's screen:
     * not pending, not paid, and not the Failed this plugin gave it
     * (META_FAILED).
     */
    private static function stopped_by_admin($payment_id)
    {
        $status = (string) get_post_meta((int) $payment_id, 'payment_status', true);
        $pending = function_exists('wptravelengine_pending_payment_status') ? wptravelengine_pending_payment_status() : ['pending' => ''];

        return $status !== '' && ! self::succeeded($status) && ! isset($pending[$status]) && self::meta($payment_id, self::META_FAILED) !== $status;
    }

    /**
     * Nothing due from crypto any more, recorded by someone else: a note, and
     * the booking this plugin holds as Pending given the status a paid
     * booking gets, as WP Travel Engine gives it for its own gateways.
     */
    private static function paid_elsewhere($payment_id)
    {
        if (self::holds($payment_id)) {
            $booking_id = self::booking_id($payment_id);
            self::move($payment_id, 'granted', static function () use ($booking_id) {
                $booking = wptravelengine_get_booking($booking_id);
                if ($booking) {
                    $booking->update_status(self::BOOKED);
                }
            });
        }
        $said = array_values(array_filter(self::json_meta($payment_id, self::META_ALERTED), 'is_string'));
        if (! in_array('elsewhere_note', $said, true)) {
            $said[] = 'elsewhere_note';
            self::set_list($payment_id, self::META_ALERTED, $said);
            self::note($payment_id, __('The booking was paid another way, so nothing is due from crypto: a booking waiting for this payment was given the status a paid booking gets (Booked).', 'orboni-for-wp-travel-engine'));
        }
    }

    /**
     * One of the payment's sessions read back and applied, with its booking to
     * itself: the webhook, the customer's return and a check can land in the
     * same second, and a session read before the lock could be older than
     * what another request has applied. A step that fails is logged, and a
     * later call goes on from it; the event is taken only after them all.
     *
     *
     * @param  string  $note  a note to write first, under the lock (what the caller did: the back link closed a page)
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such payment) or
     *                                                        `gone` (Orboni has no such session); or, to be tried again, `busy`,
     *                                                        `unavailable` (Orboni did not answer, or no key reads it) or
     *                                                        `failed`. Then the session, when it was read.
     */
    public static function sync($payment_id, $session_id, $event = '', $event_id = '', $note = '')
    {
        $payment_id = (int) $payment_id;
        $lock = self::lock_name($payment_id);
        if (! Orboni_WTE_Lock::take($lock)) {
            self::check_again($payment_id);
            if ($note !== '') {
                Orboni_WTE_Log::error(sprintf('Payment %d: %s', $payment_id, $note));
            }

            return ['busy', null];
        }

        $session = null;
        try {
            if (! self::ours($payment_id)) {
                return ['none', null];
            }
            if ($note !== '') {
                self::note($payment_id, $note);
            }

            $taken = self::json_meta($payment_id, self::META_EVENTS);
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $key = Orboni_WTE_Settings::key_for_session($session_id);
            if ($key === '') {
                Orboni_WTE_Log::error(sprintf('Payment %d: no secret key of the mode of session %s is saved, so it cannot be read.', $payment_id, $session_id));

                return ['unavailable', null];
            }
            $read = (new Orboni_WTE_Api($key))->get_session($session_id);
            if (is_wp_error($read) && Orboni_WTE_Checkout::not_found($read)) {
                // Another key's, a site moved: nothing can be paid on it, and nothing reads it again for that.
                Orboni_WTE_Log::info(sprintf('Payment %d: Orboni has no session %s.', $payment_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_WTE_Log::error(sprintf('Payment %d: could not read session %s: %s', $payment_id, $session_id, $read->get_error_message()));
                self::check_again($payment_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($payment_id, $session, $event);
            self::keep_end($payment_id, $session);
            self::keep_watching($payment_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_list($payment_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_WTE_Log::error(sprintf('Payment %d, session %s: %s Tried again later.', $payment_id, $session_id, $e->getMessage()));
            self::check_again($payment_id);

            return ['failed', $session];
        } finally {
            Orboni_WTE_Lock::release($lock);
        }
    }

    /**
     * While the payment's current page reads open past its time (Orboni holds
     * a page open while a network cannot be read), or the end kept has passed
     * while the page reads open, the end kept here is at least its next read,
     * CHECK_AGAIN minutes on, and at least the page's own end, and never
     * moved back: the release of a page that cannot be
     * read a day after it ended, and a late payment's day, count from when it
     * really ends. It is read again CHECK_AGAIN minutes on, as long as it
     * reads so: once it reads run out, its booking is released then, and the
     * read-backs of a page's end (a late payment) are set from the end kept,
     * whatever webhook comes.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_end($payment_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        if (! in_array($status, ['open', 'expired'], true) || (string) ($session['id'] ?? '') !== self::meta($payment_id, self::META_SESSION) || ! self::belongs($payment_id, $session)) {
            return;
        }
        $kept = (int) self::meta($payment_id, self::META_EXPIRES);
        if ($status === 'open') {
            if ($kept < time() || (int) ($session['expires_at'] ?? 0) <= time()) {
                if ($kept < time()) {
                    // A quarter of an hour on, when it is read again, or the page's own end when Orboni gave it a later one:
                    // till then the page counts as open (page_open()), so nothing releases its booking while Orboni holds it.
                    self::set_meta($payment_id, self::META_EXPIRES, (string) max(time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS, (int) ($session['expires_at'] ?? 0)));
                }
                // Open past its time: read again soon, whether or not another read-back was set.
                self::add_check($payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
            }

            return;
        }
        // Run out after it was read open past its time: the read-backs after a page's end, from the end kept
        // (those already set, or past, are left as they are).
        if ($kept > (int) ($session['expires_at'] ?? 0) + MINUTE_IN_SECONDS) {
            foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
                $at = $kept + $minutes * MINUTE_IN_SECONDS;
                if ($at > time()) {
                    wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $payment_id]);
                }
            }
        }
    }

    /** The name of a payment's lock: its booking's, since every payment of a booking changes the booking. */
    public static function lock_name($payment_id)
    {
        $booking_id = self::booking_id($payment_id);

        return $booking_id > 0 ? 'orboni_wte_lock_b'.$booking_id : 'orboni_wte_lock_p'.(int) $payment_id;
    }

    /**
     * Read-backs for a new session: the record is right even when no webhook
     * is set up and the customer never comes back, and a payment that
     * arrives up to a day after the page expired is still found.
     */
    public static function schedule($payment_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $payment_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($payment_id, array $times)
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK, [$payment_id]);
        foreach (array_unique($times) as $time) {
            wp_schedule_single_event($time, self::CHECK_HOOK, [$payment_id]);
        }
    }

    /** A read-back at `$at`, unless one comes sooner. */
    private static function add_check($payment_id, $at)
    {
        $next = wp_next_scheduled(self::CHECK_HOOK, [(int) $payment_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $payment_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the payment's newest page ended, for three days.
     * While money is on its way as last read back ({@see watched()}), for as
     * long as {@see keep_watching()} would read it.
     */
    private static function check_again($payment_id)
    {
        $past = time() - (int) self::meta($payment_id, self::META_EXPIRES);
        if ($past < self::WATCH_DAYS * DAY_IN_SECONDS && self::watched($payment_id)) {
            self::add_check($payment_id, time() + self::back_off($past, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($payment_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /** One of the payment's pages, as last read back, has money on its way, held, or part paid while open, whether or not the payment waits for it. */
    private static function watched($payment_id)
    {
        foreach (self::states($payment_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money on its way, held for review, or part paid on a page still open:
     * read back again, further apart the longer ago its page ended, for 14
     * days, so it is recorded once final (or accepted in the Orboni
     * dashboard) even when no webhook comes; on a payment that no longer
     * waits for it (cancelled, paid another way or by another page), so its
     * note and its email come once it lands or leaves the chain. When the 14
     * days are over and it is still not complete, the site's admin is
     * emailed once a page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_watching($payment_id, array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');
        $on_its_way = in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open');
        if (! $on_its_way || ! self::belongs($payment_id, $session)) {
            return;
        }

        $since = time() - (int) ($session['expires_at'] ?? 0);
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($payment_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));

            return;
        }

        // The last read of the watch: nothing reads it again by itself. Said once a page, the email sent or not.
        $reason = 'watch:'.(string) $session['id'];
        if (self::alerted($payment_id, $reason)) {
            return;
        }
        $waits = self::waiting($payment_id);
        self::alert($payment_id, $reason, sprintf(
            $waits
                /* translators: 1: the booking's number, 2: Orboni session id, 3: what Orboni shows, e.g. "processing" or "held" */
                ? __('A crypto payment (booking #%1$s) has not been completed after 14 days: its Orboni payment page %2$s still shows it %3$s. The booking still holds its seats. Check it in the Orboni dashboard: accept it there, or settle it with the customer.', 'orboni-for-wp-travel-engine')
                /* translators: 1: the booking's number, 2: Orboni session id, 3: what Orboni shows, e.g. "processing" or "held" */
                : __('A crypto payment on Orboni payment page %2$s of booking #%1$s, which no longer waits for it, has not been completed after 14 days: the page still shows it %3$s. Check it in the Orboni dashboard, and send the money back to the customer if it arrives.', 'orboni-for-wp-travel-engine'),
            self::code($payment_id),
            (string) $session['id'],
            $payment
        ));
        self::note($payment_id, sprintf(
            /* translators: %s: Orboni session id */
            __('Its payment on Orboni page %s was still not complete 14 days after the page ended, and is no longer checked by itself; the site\'s admin was emailed. Accept it in the Orboni dashboard, or settle it with the customer.', 'orboni-for-wp-travel-engine'),
            (string) $session['id']
        ));
    }

    /** A scheduled read-back: the payment's newest pages, the oldest of them first. */
    public static function check($payment_id)
    {
        $payment_id = (int) $payment_id;
        try {
            if (! self::ours($payment_id)) {
                wp_clear_scheduled_hook(self::CHECK_HOOK, [$payment_id]);

                return;
            }

            self::read_back($payment_id);
            $lock = self::lock_name($payment_id);
            if (! Orboni_WTE_Lock::take($lock)) {
                self::check_again($payment_id);

                return;
            }
            try {
                if (self::meta($payment_id, self::META_LOOK) !== '') {
                    self::set_meta($payment_id, self::META_LOOK, '');
                    self::give_up($payment_id);
                    self::close_now([$payment_id]);
                }
                self::release_stale($payment_id);
                self::release_resized($payment_id);
                self::release_held($payment_id);
            } finally {
                Orboni_WTE_Lock::release($lock);
            }
            self::close_kept($payment_id);
        } catch (Throwable $e) {
            Orboni_WTE_Log::error(sprintf('Payment %d: %s Tried again later.', $payment_id, $e->getMessage()));
            try {
                self::check_again($payment_id);
            } catch (Throwable $again) {
                // The database itself failing, say: nothing is set, and the cron callback ends quietly.
                Orboni_WTE_Log::error(sprintf('Payment %d: the next read-back could not be set either: %s', $payment_id, $again->getMessage()));
            }
        }
    }

    /**
     * The booking released now, for a payment no page could be made for;
     * when that cannot be done this moment, a read-back soon does it
     * ({@see release_stale()}).
     */
    public static function release_now($payment_id)
    {
        try {
            self::release($payment_id, 'refused');
        } catch (Throwable $e) {
            Orboni_WTE_Log::error(sprintf('Payment %d: %s Tried again later.', (int) $payment_id, $e->getMessage()));
            self::add_check($payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
        }
    }

    /**
     * The payment's current page could not be read back (its mode's key
     * removed or replaced by another project's, Orboni not reached) and ended
     * over LATE_HOURS ago, with no money recorded on any of its pages: its
     * booking is released as if the page had run out unpaid, so it does not
     * hold its seats for good. A payment found on it later is still recorded,
     * and brings it back while its seats are free.
     */
    private static function release_stale($payment_id)
    {
        if (self::late($payment_id) || ! self::waiting($payment_id) || self::released($payment_id)) {
            return;
        }
        $state = (string) (self::states($payment_id)[self::meta($payment_id, self::META_SESSION)] ?? '');
        if (strpos($state, 'expired:') === 0 || strpos($state, 'complete:') === 0) {
            // Read as it is: what it says was applied.
            return;
        }
        self::release($payment_id, 'expired', __('The Orboni payment page could not be read for over a day after it ended (its key removed or replaced, or Orboni not reached), and no payment was recorded on it: the booking was cancelled, so its seats are free again. A payment found on it later is still recorded, and brings the booking back while its seats are free.', 'orboni-for-wp-travel-engine'));
    }

    /**
     * The payment's newest pages read back and applied now, the oldest of
     * them first.
     *
     * @return bool false when one of them could not be (Orboni did not
     *              answer, another request has the payment, a step failed)
     */
    public static function read_back($payment_id)
    {
        $read = true;
        foreach (array_slice(self::sessions($payment_id), -self::PAGES_READ) as $id) {
            if (self::keyless_gone($payment_id, $id)) {
                continue;
            }
            [$result] = self::sync($payment_id, $id);
            $read = $read && in_array($result, ['applied', 'duplicate', 'gone'], true);
        }

        return $read;
    }

    /**
     * A page whose mode's key is no longer saved (the site went live and its
     * test key was removed), and whose late window is over: it can no longer
     * be paid, so it is passed over as a page Orboni has no record of. A
     * note says so, once a page.
     */
    public static function keyless_gone($payment_id, $session_id)
    {
        if (Orboni_WTE_Settings::key_for_session($session_id) !== '' || self::late($payment_id)) {
            return false;
        }
        $said = array_values(array_filter(self::json_meta($payment_id, self::META_KEYLESS), 'is_string'));
        if (! in_array((string) $session_id, $said, true)) {
            $said[] = (string) $session_id;
            self::set_list($payment_id, self::META_KEYLESS, $said);
            self::note($payment_id, sprintf(
                /* translators: 1: Orboni checkout session id, 2: "live" or "test" */
                __('Orboni\'s payment page %1$s is a %2$s page, and no %2$s secret key is saved any more. It ended over a day ago, so it can no longer be paid: it is passed over. Check it in the Orboni dashboard if you think it was paid.', 'orboni-for-wp-travel-engine'),
                (string) $session_id,
                strpos((string) $session_id, 'cs_test_') === 0 ? 'test' : 'live'
            ));
        }

        return true;
    }

    /**
     * How far the payment got, and the page that paid it; two empty strings
     * while none has.
     *
     * @return array{0: string, 1: string}
     */
    public static function step($payment_id)
    {
        $parts = explode(' ', self::meta($payment_id, self::META_STEP), 2);
        if (count($parts) !== 2 || ! in_array($parts[0], [self::PAYING, self::PAID, self::REFUSED_STEP, self::REVERSING, self::REVERSED_STEP], true)) {
            return ['', ''];
        }

        return $parts;
    }

    /** Paid or taken back, with a step not done yet. */
    public static function unfinished($payment_id)
    {
        return in_array(self::step($payment_id)[0], [self::PAYING, self::REVERSING], true);
    }

    /** A page of this payment paid it, and its booking was given, as this gateway recorded. */
    public static function paid_by_us($payment_id)
    {
        return self::step($payment_id)[0] === self::PAID;
    }

    /** A page paid it, but its booking could not be given (its seats were taken, or its trip started, or it was cancelled). */
    public static function refused($payment_id)
    {
        return self::step($payment_id)[0] === self::REFUSED_STEP;
    }

    /** @return array<string, string> by page */
    public static function states($payment_id)
    {
        $states = [];
        foreach (self::json_meta($payment_id, self::META_STATE) as $id => $state) {
            if (is_string($state)) {
                $states[(string) $id] = $state;
            }
        }

        return $states;
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($payment_id, array $session)
    {
        self::set_list($payment_id, self::META_STATE, self::states_with($payment_id, $session));
    }

    /**
     * The payment's pages as last read back, with `$session` as it was just
     * read: what a page shows now, before it is kept, decides.
     *
     * @param  array<string, mixed>|null  $session
     * @return array<string, string>
     */
    private static function states_with($payment_id, $session = null)
    {
        $states = self::states($payment_id);
        if (is_array($session) && (string) ($session['id'] ?? '') !== '') {
            $states[(string) $session['id']] = self::state($session);
        }

        return $states;
    }

    /**
     * Money arrived, or is on its way, on one of the payment's pages: a
     * payment that completes by itself once it is final. Part of the amount
     * on a page that closed does not: the site settles it.
     *
     * @param  array<string, string>|null  $states  the pages' states to judge, when not as kept
     */
    public static function on_its_way($payment_id, $states = null)
    {
        foreach ($states ?? self::states($payment_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held', 'paid'], true) || ($payment === 'partially_paid' && $status !== 'expired')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money on its way to one of the payment's pages, as last read back: on
     * the chain, or part of it on a page still open. Not held for review,
     * nor closed part paid: those wait for the site, not for the chain.
     */
    public static function moving($payment_id)
    {
        foreach (self::states($payment_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if ($payment === 'processing' || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money held for the site's review on one of the payment's pages, as last read back.
     *
     * @param  array<string, string>|null  $states  the pages' states to judge, when not as kept
     */
    public static function held($payment_id, $states = null)
    {
        foreach ($states ?? self::states($payment_id) as $state) {
            if (substr((string) $state, -5) === ':held') {
                return true;
            }
        }

        return false;
    }

    /**
     * One of the payment's pages was paid in full, and the payment still
     * waits: what arrived did not cover what is due now. Not on its way.
     */
    public static function paid_short($payment_id)
    {
        return in_array('complete:paid', self::states($payment_id), true) && ! self::unfinished($payment_id) && self::waiting($payment_id);
    }

    /**
     * One of the payment's pages closed with part of the amount paid: the customer is to settle it with the site.
     *
     * @param  array<string, string>|null  $states  the pages' states to judge, when not as kept
     */
    public static function part_paid_closed($payment_id, $states = null)
    {
        return in_array('expired:partially_paid', $states ?? self::states($payment_id), true);
    }

    /** Money that paid the payment left the chain (Orboni reversed its page), and no page has paid it since. */
    public static function reversed($payment_id)
    {
        return self::step($payment_id)[0] === self::REVERSED_STEP;
    }

    /**
     * The page that paid the payment closed part paid when part of its money
     * left the chain (Orboni's reversal leaves such a page expired, partly
     * paid, held for the site's review): what is left of it waits for the
     * site, as part paid does.
     *
     * @param  array<string, string>|null  $states  the pages' states to judge, when not as kept
     */
    public static function reversed_part($payment_id, $states = null)
    {
        [$step, $by] = self::step($payment_id);

        return $step === self::REVERSED_STEP && (($states ?? self::states($payment_id))[$by] ?? '') === 'expired:partially_paid';
    }

    /**
     * The payment's page ended unpaid while another payment of its booking
     * was pending, so the booking was left to that one ({@see release()}),
     * and that payment is pending still.
     */
    public static function passed($payment_id)
    {
        return self::mark($payment_id) === 'passed' && self::other_pending($payment_id) > 0;
    }

    /** The payment's current page is still open, by its own time: it can be paid. */
    public static function page_open($payment_id)
    {
        $id = self::meta($payment_id, self::META_SESSION);
        $state = (string) (self::states($payment_id)[$id] ?? '');

        return $id !== '' && (int) self::meta($payment_id, self::META_EXPIRES) > time() && strpos($state, 'expired:') !== 0 && strpos($state, 'complete:') !== 0;
    }

    /**
     * The payment's newest page ended less than LATE_HOURS ago, or has not
     * ended: Orboni may still take a payment on it.
     */
    public static function late($payment_id)
    {
        return (int) self::meta($payment_id, self::META_EXPIRES) > time() - self::LATE_HOURS * HOUR_IN_SECONDS;
    }

    /** A page closed in this request (the customer's back link): a status change that follows does not read it again. */
    public static function closed_now($session_id)
    {
        self::$closed[(string) $session_id] = true;
    }

    /**
     * A payment no longer to be paid with crypto: its pages that can still be
     * paid are closed at Orboni — the open ones, and those that ran out less
     * than a day ago, on which Orboni would still complete a late payment.
     * Money that still arrives on a closed page is held for the site's review
     * in the Orboni dashboard, never completed; a page paid meanwhile stays
     * paid, and the webhook or a check says so on the payment.
     *
     * Never a page money is on its way to: closed, a payment sent in time
     * would be held too. So that page is left as it is, and a note names it.
     * Nor one that cannot be read just now: a note asks to look at it, and
     * nothing tries again. Only this site's pages ({@see belongs()}). Each
     * page is asked once, with a short wait: once Orboni is not reached, no
     * other page of that request is asked, and each page left unread gets its
     * note.
     *
     * @param  bool  $notes  whether the payment is to be told (no: the debug log)
     * @param  string  $why  what happened, at the start of the notes: "The booking was cancelled"
     * @param  array<string, mixed>|null  $record  what was kept of a deleted payment's pages
     */
    public static function close_pages($payment_id, $notes, $why, $record = null)
    {
        $payment_id = (int) $payment_id;
        $record = is_array($record) ? $record : self::record($payment_id);
        $sessions = array_values(array_filter((array) ($record['sessions'] ?? []), 'is_string'));
        if ($sessions === []) {
            return;
        }

        $say = static function ($message) use ($payment_id, $notes) {
            if ($notes) {
                self::note($payment_id, $message);
            } else {
                Orboni_WTE_Log::error(sprintf('Payment %d: %s', $payment_id, $message));
            }
        };
        $states = (array) ($record['states'] ?? []);
        $ended = (int) ($record['expires'] ?? 0) <= time() - self::LATE_HOURS * HOUR_IN_SECONDS;
        foreach (array_slice($sessions, -self::PAGES_READ) as $id) {
            $state = (string) ($states[$id] ?? '');
            if (isset(self::$closed[$id]) || strpos($state, 'complete:') === 0 || ($ended && strpos($state, 'expired:') === 0)) {
                continue;
            }
            $key = Orboni_WTE_Settings::key_for_session($id);
            if ($key === '' && $ended) {
                continue;
            }
            $api = new Orboni_WTE_Api($key, true);
            $session = $key !== '' ? $api->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
            if (is_wp_error($session)) {
                // Orboni has no such page: nothing to close.
                if (! Orboni_WTE_Checkout::not_found($session)) {
                    Orboni_WTE_Log::error(sprintf('Payment %d: session %s could not be read to close it: %s', $payment_id, $id, $session->get_error_message()));
                    $say(sprintf(
                        /* translators: 1: what happened, e.g. "The booking was cancelled", 2: Orboni checkout session id */
                        __('%1$s, but its Orboni payment page %2$s could not be checked, so it was not closed. Check it in the Orboni dashboard, and close it there if it can still be paid.', 'orboni-for-wp-travel-engine'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            if (! self::belongs_to(['sessions' => $sessions, 'payment' => (string) $payment_id], $session)) {
                Orboni_WTE_Log::error(sprintf('Payment %d: session %s is not this site\'s; not closed.', $payment_id, $id));
                if ($notes) {
                    self::foreign($payment_id, $session);
                }

                continue;
            }
            if (self::money_on_its_way($session)) {
                $say(sprintf(
                    /* translators: 1: what happened, e.g. "The booking was cancelled", 2: Orboni checkout session id */
                    __('%1$s, but money for it is on its way to, or has arrived on, its Orboni payment page %2$s, which was left as it is, so that payment is not held for review. Check it in the Orboni dashboard.', 'orboni-for-wp-travel-engine'),
                    $why,
                    $id
                ));

                continue;
            }
            if (! self::payable($session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_WTE_Checkout::not_found($closed)) {
                    Orboni_WTE_Log::error(sprintf('Payment %d: session %s could not be closed: %s', $payment_id, $id, $closed->get_error_message()));
                    $say(sprintf(
                        /* translators: 1: what happened, e.g. "The booking was cancelled", 2: Orboni checkout session id */
                        __('%1$s, but its Orboni payment page %2$s could not be closed. Close it in the Orboni dashboard, so it cannot be paid.', 'orboni-for-wp-travel-engine'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            // Orboni leaves a page it cannot close as it is: said only once it is closed.
            if (($closed['status'] ?? '') === 'expired' && ! empty($closed['closed_at'])) {
                self::$closed[$id] = true;
                $say(sprintf(
                    /* translators: 1: what happened, e.g. "The booking was cancelled", 2: Orboni checkout session id */
                    __('%1$s: its Orboni payment page %2$s is closed, so it can no longer be paid. A payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-wp-travel-engine'),
                    $why,
                    $id
                ));
            }
        }
    }

    /**
     * A page Orboni may still complete a payment on: open, or ran out less
     * than LATE_HOURS ago and not closed since; not one held for the site's
     * review, which Orboni does not close.
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return empty($session['needs_review']) && ($status === 'open'
            || ($status === 'expired' && empty($session['closed_at']) && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS));
    }

    /**
     * Money on its way on the page, at any age (processing), part of it on a
     * page still open, or all of it there and not recorded yet: a page that
     * is never closed.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_on_its_way(array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open') || ($status === 'complete' && $payment === 'paid');
    }

    /**
     * This payment's session: made for it by this site. The webhook checks
     * the same before reading anything back, and a session read back is
     * checked again here.
     *
     * @param  array<string, mixed>  $session
     */
    public static function belongs($payment_id, array $session)
    {
        return self::belongs_to(['sessions' => self::sessions($payment_id), 'payment' => (string) (int) $payment_id], $session);
    }

    /**
     * @param  array<string, mixed>  $record  the payment's pages and its id
     * @param  array<string, mixed>  $session
     */
    private static function belongs_to(array $record, array $session)
    {
        $id = (string) ($session['id'] ?? '');

        return $id !== ''
            && in_array($id, (array) ($record['sessions'] ?? []), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) ($record['payment'] ?? '')
            && (string) (((array) ($session['metadata'] ?? []))['wte_site'] ?? '') === Orboni_WTE_Settings::site_key();
    }

    /**
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private static function apply($payment_id, array $session, $event = '')
    {
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($payment_id, $session)) {
            Orboni_WTE_Log::error(sprintf('Payment %d: session %s is not this payment\'s; left alone.', $payment_id, $id));
            self::foreign($payment_id, $session);

            return;
        }

        $payment = (string) ($session['payment_status'] ?? '');
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';

        [$step, $paid_by] = self::step($payment_id);
        if ($paid_by !== '') {
            self::follow($payment_id, $session, $event, $step, $paid_by);

            return;
        }

        if ((self::states($payment_id)[$id] ?? '') === $state) {
            return;
        }

        if (! self::waiting($payment_id)) {
            // Cancelled in the admin, paid another way or switched meanwhile: not changed by itself. Money that arrives anyway is said,
            // and so is money seen there before that is gone.
            if ($paid_here || in_array($payment, ['processing', 'partially_paid', 'held'], true)) {
                self::left_alone($payment_id, $session);
            } else {
                self::vanished($payment_id, $session, __('This booking no longer waits for it: nothing is to be sent back for it.', 'orboni-for-wp-travel-engine'));
            }
        } elseif ($paid_here) {
            if (! self::complete($payment_id, $session)) {
                return;
            }
        } else {
            // Before the state is kept: a request that stops inside it (a booking released) is done again by the next read.
            self::note_unpaid($payment_id, $session);
        }

        self::set_state($payment_id, $session);
    }

    /**
     * Money arrived for a payment that is not waiting for it: one note, and
     * one email to the site's admin.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($payment_id, array $session)
    {
        $status = self::booking_status(self::booking_id($payment_id));
        if ((string) ($session['payment_status'] ?? '') === 'processing') {
            // On its way only: said once a page (not again as the page's own status moves on), and emailed once it
            // lands (or if it leaves the chain).
            if ((string) (explode(':', (string) (self::states($payment_id)[(string) $session['id']] ?? ''), 2)[1] ?? '') === 'processing') {
                return;
            }
            self::note($payment_id, sprintf(
                /* translators: %s: Orboni session id */
                __('A payment is on its way to Orboni session %s for this booking, which no longer waits for it. It is not counted for it: once it is final, a note here says so.', 'orboni-for-wp-travel-engine'),
                (string) $session['id']
            ));

            return;
        }
        if (! self::booking($payment_id) || in_array($status, [self::CANCELED, 'refunded'], true)) {
            $reason = 'not_waiting_cancelled';
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this booking, which was cancelled before it was recorded. It was left cancelled: send the money back from your wallet, or restore the booking and record the payment by hand.', 'orboni-for-wp-travel-engine'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        } elseif (! self::crypto($payment_id)) {
            $reason = 'not_waiting_switched';
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this booking, whose payment was switched to another way to pay before it was recorded. Check whether the customer also paid that way before sending anything back.', 'orboni-for-wp-travel-engine'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        } elseif (self::stopped_by_admin($payment_id)) {
            $reason = 'not_waiting_stopped';
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this booking, whose payment was marked Cancelled or Failed on the booking\'s screen before it was recorded. It was not recorded: send the money back from your wallet, or record the payment by hand.', 'orboni-for-wp-travel-engine'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        } else {
            $reason = 'not_waiting_elsewhere';
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this booking, which nothing is due on from crypto any more (it was paid another way). Check whether the customer also paid another way before sending anything back.', 'orboni-for-wp-travel-engine'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        }
        self::note($payment_id, $text);
        Orboni_WTE_Log::error(sprintf('Payment %d: paid on session %s while not waiting for it.', $payment_id, $session['id']));
        // Once a page and kind: held, part of it, or all of it.
        self::alert($payment_id, $reason.':'.(string) $session['id'].':'.(string) ($session['payment_status'] ?? ''), $text);
    }

    /**
     * Money a page had (on its way, held, part paid, paid) that Orboni now
     * shows unpaid: it left the chain, or never confirmed. Judged by the page
     * as just read; its state as last applied says what money was on it. A
     * note, and one email to the site's admin.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $then  what it means for the booking
     * @return bool whether it was so
     */
    private static function vanished($payment_id, array $session, $then)
    {
        $id = (string) $session['id'];
        $was = (string) (explode(':', (string) (self::states($payment_id)[$id] ?? ''), 2)[1] ?? '');
        if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            return false;
        }
        $text = sprintf(
            /* translators: 1: Orboni session id, 2: the booking's number */
            __('The payment that was on its way to Orboni payment page %1$s (booking #%2$s), or that arrived on it, is no longer there: it left the chain, or was never confirmed. Nothing arrived from it.', 'orboni-for-wp-travel-engine'),
            $id,
            self::code($payment_id)
        ).' '.$then;
        self::note($payment_id, $text);
        Orboni_WTE_Log::error(sprintf('Payment %d: the money on session %s (%s) is gone.', (int) $payment_id, $id, $was));
        self::alert($payment_id, 'vanished:'.$id.':'.$was, $text);

        return true;
    }

    /**
     * The note for a session that has not paid the payment; an email to the
     * site's admin when money arrived that waits for them; the booking
     * released when the current page ran out with nothing on any page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function note_unpaid($payment_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        switch ($payment) {
            case 'processing':
                self::note($payment_id, __('A payment is on the chain and waiting for confirmations. The booking keeps its seats; it is paid by itself once the payment is final.', 'orboni-for-wp-travel-engine'));

                return;

            case 'partially_paid':
                if ($status === 'expired') {
                    $text = sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. The booking keeps its seats until you settle it with the customer (send it back, or ask for the difference and record the payment by hand); Orboni will not complete this payment.', 'orboni-for-wp-travel-engine'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    );
                    self::note($payment_id, $text);
                    self::alert($payment_id, 'part_paid:'.(string) $session['id'], $text);

                    return;
                }
                self::note($payment_id, sprintf(
                    /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                    __('Partly paid so far: %1$s of %2$s. The payment page asks the customer for the rest.', 'orboni-for-wp-travel-engine'),
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                ));

                return;

            case 'held':
                $text = sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). The booking keeps its seats. Accept it there and this booking is paid.', 'orboni-for-wp-travel-engine'),
                    (string) ($session['review_reason'] ?? '—')
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'held:'.(string) $session['id'], $text);

                return;
        }

        // Money that was on its way to this page, or held on it, and is no longer there: it left the chain, or never
        // confirmed (Orboni shows the page unpaid again).
        self::vanished($payment_id, $session, __('The booking is released as for an unpaid page once that page has run out and no other money is on its way.', 'orboni-for-wp-travel-engine'));

        // The current page ran out with nothing paid, as it shows now (this page's own state not kept yet): the booking released,
        // unless money is on any of its pages. A page closed because less became due than it asked holds the booking until it
        // would have run out ({@see release_resized()}).
        $states = self::states_with($payment_id, $session);
        $current = self::meta($payment_id, self::META_SESSION);
        if (($states[$current] ?? '') !== 'expired:unpaid') {
            return;
        }
        if (self::meta($payment_id, self::META_RESIZED) === $current && (int) self::meta($payment_id, self::META_EXPIRES) > time()) {
            self::add_check($payment_id, (int) self::meta($payment_id, self::META_EXPIRES) + MINUTE_IN_SECONDS);

            return;
        }
        self::release($payment_id, 'expired', '', $states);
    }

    /**
     * Another page of the booking's payment than its current one (whose
     * state the caller judged), last read open and unpaid, that may still be
     * paid as read now: its id, or ''. Its booking is not released while
     * there is one. Only while the plugin holds the booking: otherwise there
     * are no seats to keep, and nothing is asked of Orboni.
     *
     * - Money on it (on its way, held, part paid, paid: its webhook not
     *   taken, or none set up) → that read applied now, as a read-back
     *   applies it, so the booking follows it (paid, or holding its seats
     *   while the money moves).
     * - A coin chosen on it → read again once it should have ended, a note
     *   saying so, once a page.
     * - Not read (Orboni not answering, its key refused) → it counts only
     *   while a payment could still arrive in time ({@see late()}), read
     *   again meanwhile, a note once a page: a page that cannot be read never
     *   holds a booking for good, and {@see release_stale()} releases it in
     *   the end.
     *
     * @param  array<string, string>  $states
     */
    private static function coin_page($payment_id, array $states)
    {
        if (! self::holds($payment_id)) {
            return '';
        }
        $current = self::meta($payment_id, self::META_SESSION);
        foreach ($states as $id => $state) {
            if ((string) $id === $current || strpos((string) $state, 'open:unpaid') !== 0 || ! in_array((string) $id, self::sessions($payment_id), true)) {
                continue;
            }
            $key = Orboni_WTE_Settings::key_for_session((string) $id);
            $session = $key !== '' ? (new Orboni_WTE_Api($key, true))->get_session((string) $id) : null;
            if (is_wp_error($session) && Orboni_WTE_Checkout::not_found($session)) {
                continue;
            }
            if (is_wp_error($session)) {
                if (! self::late($payment_id)) {
                    continue;
                }
                Orboni_WTE_Log::error(sprintf('Payment %d: session %s could not be read to see whether it is being paid: %s', (int) $payment_id, (string) $id, $session->get_error_message()));
                self::add_check($payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
                if (self::spare($payment_id, 'unread:'.$id)) {
                    self::note($payment_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The booking keeps its seats for now: its Orboni payment page %s, still open when last read, could not be read, and a payment sent to it may still pay the booking. It is read again; the booking is released once its newest page ended over a day ago and nothing was paid.', 'orboni-for-wp-travel-engine'),
                        (string) $id
                    ));
                }

                return (string) $id;
            }
            if (! is_array($session) || ! self::belongs($payment_id, $session)) {
                continue;
            }
            $payment = (string) ($session['payment_status'] ?? '');
            if ($payment !== 'unpaid') {
                if (in_array($payment, ['processing', 'partially_paid', 'held'], true) || self::state($session) === 'complete:paid') {
                    // Money on it that no webhook brought yet: applied now, so the booking follows it.
                    self::apply($payment_id, $session);
                    self::keep_watching($payment_id, $session);
                } else {
                    self::add_check($payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
                }

                return (string) $id;
            }
            if (self::picking($payment_id, $session)) {
                self::add_check($payment_id, max(time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS, (int) ($session['expires_at'] ?? 0) + 2 * MINUTE_IN_SECONDS));
                if (self::spare($payment_id, 'held:'.$id)) {
                    self::note($payment_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The booking keeps its seats: a coin is chosen on its Orboni payment page %s, still open, and a payment sent to it still pays the booking. It is released if that page, too, ends unpaid.', 'orboni-for-wp-travel-engine'),
                        (string) $id
                    ));
                }

                return (string) $id;
            }
        }

        return '';
    }

    /**
     * The payment's current page was closed because less became due than it
     * asked, and nothing was paid on it, nor on a new page, by the time it
     * would have run out: the booking is released as for a page that ran out.
     */
    private static function release_resized($payment_id)
    {
        $current = self::meta($payment_id, self::META_SESSION);
        if ($current === '' || self::meta($payment_id, self::META_RESIZED) !== $current || (int) self::meta($payment_id, self::META_EXPIRES) > time()
            || (self::states($payment_id)[$current] ?? '') !== 'expired:unpaid' || ! self::waiting($payment_id) || self::released($payment_id)) {
            return;
        }
        self::release($payment_id, 'expired', __('The Orboni payment page, closed when less became due on this payment than it asked, was not replaced by a paid one by the time it would have run out: the booking was cancelled, so its seats are free again. "Pay with crypto" on the booking\'s confirmation brings it back while its seats are still free.', 'orboni-for-wp-travel-engine'));
    }

    /**
     * The booking still held for the payment while its current page has run
     * out unpaid, as already read (a checkout sent again took it up again,
     * and no new page could be made): released as for a page that ran out.
     */
    private static function release_held($payment_id)
    {
        $current = self::meta($payment_id, self::META_SESSION);
        if ($current === '' || (self::states($payment_id)[$current] ?? '') !== 'expired:unpaid' || ! self::holds($payment_id) || ! self::waiting($payment_id)
            || (self::meta($payment_id, self::META_RESIZED) === $current && (int) self::meta($payment_id, self::META_EXPIRES) > time())) {
            return;
        }
        self::release($payment_id, 'expired');
    }

    /** A read-back soon, for a payment whose booking may have been left held. */
    public static function check_soon($payment_id)
    {
        self::add_check((int) $payment_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
    }

    /**
     * Another payment of the booking that is still pending (WP Travel
     * Engine's pending statuses), as its id; 0 when there is none. While one
     * is, the booking is not this payment's alone to cancel.
     */
    private static function other_pending($payment_id)
    {
        $pending = function_exists('wptravelengine_pending_payment_status') ? wptravelengine_pending_payment_status() : ['pending' => ''];
        foreach (self::payment_ids(self::booking_id($payment_id)) as $id) {
            if ($id === (int) $payment_id || get_post_status($id) === 'trash') {
                continue;
            }
            wp_cache_delete($id, 'post_meta');
            if (is_array($pending) && isset($pending[(string) get_post_meta($id, 'payment_status', true)])) {
                return $id;
            }
        }

        return 0;
    }

    /**
     * The payment's current page ran out with nothing paid (or none could be
     * made), and no money is on any of its pages: the payment is marked
     * Failed, and the booking it holds as Pending is cancelled, so its seats
     * are free for others. A late payment on the page brings it back while
     * its seats are still free ({@see grant()}); so does the customer's "Pay
     * with crypto".
     *
     * Money on its way, held or part paid is judged from `$states` when given:
     * the pages as just read, the one being applied included, never only as
     * last kept (money that left the chain shows a page unpaid again).
     *
     * While another payment of the booking is pending (a payment of the rest
     * by another gateway), the booking is not cancelled: it is no longer this
     * payment's to hold.
     *
     * @param  string  $why  "expired" (the page ran out, or could not be read) or "refused" (no page could be made)
     * @param  array<string, string>|null  $states
     */
    public static function release($payment_id, $why, $text = '', $states = null)
    {
        $states = $states ?? self::states($payment_id);
        if (self::on_its_way($payment_id, $states) || self::part_paid_closed($payment_id, $states) || self::held($payment_id, $states) || self::unfinished($payment_id) || self::released($payment_id)) {
            return;
        }
        if (self::coin_page($payment_id, $states) !== '') {
            // Another page of the payment, still open, has money on it or a coin chosen on it (or, for a while, cannot be
            // read): the traveller may be paying it, so the booking keeps its seats until that page ends.
            return;
        }
        $booking_id = self::booking_id($payment_id);
        $held = self::holds($payment_id);
        $other = $held ? self::other_pending($payment_id) : 0;
        if ($other > 0) {
            $held = false;
            // Marked so: the customer is told another payment is pending, never invited to pay this one beside it.
            self::set_meta($payment_id, self::META_BOOKING, 'passed');
            self::note($payment_id, sprintf(
                /* translators: %d: the other payment's number */
                __('The Orboni payment page ended with nothing paid. The booking was left as it is, holding its seats: another of its payments (#%d) is still pending, so it is no longer this payment\'s to cancel.', 'orboni-for-wp-travel-engine'),
                $other
            ));
        }
        self::$changing = true;
        try {
            $payment = self::payment($payment_id);
            if ($payment && self::crypto($payment_id) && ! self::succeeded($payment->get_payment_status()) && $payment->get_payment_status() !== 'failed') {
                // As WP Travel Engine marks a gateway's payment that did not go through; a booking it holds is cancelled next.
                self::set_meta($payment_id, self::META_FAILED, 'failed');
                $payment->sync_metas(['_prev_payment_status' => $payment->get_payment_status(), 'payment_status' => 'failed']);
            }
        } finally {
            self::$changing = false;
        }
        if ($held) {
            self::move($payment_id, 'released', static function () use ($booking_id) {
                $booking = wptravelengine_get_booking($booking_id);
                if ($booking) {
                    // As WP Travel Engine cancels a booking it trashes: its status, then its seats.
                    $booking->update_status(self::CANCELED);
                    $booking = wptravelengine_get_booking($booking_id);
                    if ($booking) {
                        $booking->maybe_update_inventory();
                    }
                }
            });
        }
        if ($held && ! self::released_now($payment_id)) {
            // The state is not kept: the next read releases it.
            throw new RuntimeException('The booking was not cancelled.');
        }
        if ($held) {
            self::set_meta($payment_id, self::META_CLOSED, $why);
            self::note($payment_id, $text !== '' ? $text : ($why === 'refused'
                ? __('No Orboni payment page could be made for this booking: it was cancelled, so its seats are free again, and the customer was told on the checkout. Booking again with crypto brings it back while its seats are still free.', 'orboni-for-wp-travel-engine')
                : __('The Orboni payment page expired with nothing paid: the booking was cancelled, so its seats are free again. A payment that still arrives on the page within a day brings it back while its seats are still free; so does "Pay with crypto" on the booking\'s confirmation.', 'orboni-for-wp-travel-engine')));
        } elseif ($why === 'expired' && $other === 0) {
            self::note($payment_id, __('The Orboni payment page expired with nothing paid. The booking was left as it is: it was not waiting as Pending for this payment.', 'orboni-for-wp-travel-engine'));
        }
    }

    /** The booking carries the "released" mark and is cancelled. */
    private static function released_now($payment_id)
    {
        return self::mark($payment_id) === 'released' && self::booking_status(self::booking_id($payment_id)) === self::CANCELED;
    }

    /**
     * Paid in full: the page that paid it saved first, then the money
     * recorded and the booking given.
     *
     * @param  array<string, mixed>  $session
     * @return bool false when the state is kept already
     *
     * @throws RuntimeException when a step was not done
     */
    private static function complete($payment_id, array $session)
    {
        if (! self::covers($payment_id, $session)) {
            return true;
        }
        self::reach($payment_id, self::PAYING, (string) $session['id']);
        self::note($payment_id, self::paid_note($session));
        self::grant($payment_id, $session);

        return false;
    }

    /**
     * Whether the page asked the payment's whole due amount, in its currency
     * and the payment's own mode. Not when more is due now (the booking's
     * price raised by an admin), nor for a page of the other mode. Said once
     * in a note, and in one email to the site's admin, when it does not.
     *
     * @param  array<string, mixed>  $session
     */
    private static function covers($payment_id, array $session)
    {
        $mode = self::mode($payment_id);
        $new = (self::states($payment_id)[(string) $session['id']] ?? '') !== self::state($session);
        if (! empty($session['livemode']) !== ($mode === 'live')) {
            if ($new) {
                $text = sprintf(
                    /* translators: 1: Orboni session id, 2: the page's mode, "live" or "test", 3: the payment's mode */
                    __('Orboni completed a payment on page %1$s, a %2$s page, but this payment was made in %3$s mode. It was not recorded: check it.', 'orboni-for-wp-travel-engine'),
                    (string) $session['id'],
                    empty($session['livemode']) ? 'test' : 'live',
                    $mode
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'mode:'.(string) $session['id'], $text);
                Orboni_WTE_Log::error(sprintf('Payment %d: session %s is of the other mode than the payment (%s).', $payment_id, (string) $session['id'], $mode));
            }

            return false;
        }
        $currency = self::currency($payment_id);
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $due = self::due_minor($payment_id);
        if ($asked_in === $currency && $asked >= $due && $due > 0) {
            // Paid on a page made before less became due (part paid another way, the price lowered): recorded, and what it
            // paid over the booking's balance (its total less its other payments) is the site's to send back.
            $balance = self::balance_minor($payment_id);
            if ($balance > 0 && $asked > $balance && $new) {
                $text = sprintf(
                    /* translators: 1: the amount the page asked, 2: what was left to pay on the booking, 3: the difference, each with its currency */
                    __('Orboni completed a payment of %1$s, but only %2$s was left to pay on the booking by then (part of it was paid another way, or its price was lowered). It was recorded: send the %3$s paid over what was due back from your wallet, or settle it with the customer.', 'orboni-for-wp-travel-engine'),
                    Orboni_WTE_Settings::format_minor($asked, $asked_in),
                    Orboni_WTE_Settings::format_minor($balance, $currency),
                    Orboni_WTE_Settings::format_minor($asked - $balance, $currency)
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'over:'.(string) $session['id'], $text);
            }

            return true;
        }

        if ($new) {
            $text = sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the amount due, with its currency */
                __('Orboni completed a payment of %1$s, but %2$s is due on this payment now. It was not recorded, and the booking keeps its seats: check it, and settle the difference with the customer or record the payment by hand.', 'orboni-for-wp-travel-engine'),
                Orboni_WTE_Settings::format_minor($asked, $asked_in),
                Orboni_WTE_Settings::format_minor($due, $currency)
            );
            self::note($payment_id, $text);
            self::alert($payment_id, 'short:'.(string) $session['id'], $text);
            Orboni_WTE_Log::error(sprintf('Payment %d: session %s paid %d %s, %d %s is due.', $payment_id, (string) $session['id'], $asked, $asked_in, $due, $currency));
        }

        return false;
    }

    /**
     * What is left of a paid payment: whether the booking can be given is
     * decided first; then the money recorded as WP Travel Engine records a
     * gateway's payment (the booking Booked, its emails once), and its seats
     * held again when it was released; or, when its seats are gone, its trip
     * started or it was cancelled meanwhile, the money recorded on the
     * payment and the booking left Canceled.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($payment_id, array $session)
    {
        $id = (string) $session['id'];
        self::set_meta($payment_id, self::META_PAID, (string) wp_json_encode(self::payment_summary($session)));
        $booking_id = self::booking_id($payment_id);
        if ($booking_id <= 0 || ! self::booking($payment_id)) {
            throw new RuntimeException('The booking is gone.');
        }

        $back = in_array(self::mark($payment_id), ['released', 'reversed'], true) && self::booking_status($booking_id) === self::CANCELED;
        $why = $back ? self::unavailable($booking_id) : '';
        if ($why === '' && ! $back && in_array(self::booking_status($booking_id), [self::CANCELED, 'refunded'], true)) {
            // Cancelled by someone else after the payment's step began.
            $why = 'cancelled';
        }

        if ($why !== '') {
            $stopped = self::record_only($payment_id, $session);
            self::set_meta($payment_id, self::META_REFUSED, $why);
            self::refusal_note($payment_id, $session, $why);
            if ($stopped) {
                self::stopped_note($payment_id);
            }
            self::set_meta($payment_id, self::META_ACTIONS, 'ended');
            self::settle($payment_id, self::REFUSED_STEP, $session);
            self::set_meta($payment_id, self::META_AGAIN, '');
            // Paid all the same: its other pages are not to be paid as well.
            self::close_paid($payment_id);
            self::touch($booking_id);
            Orboni_WTE_Log::error(sprintf('Payment %d: paid by session %s, its booking not given (%s).', $payment_id, $id, $why));

            return;
        }

        $stopped = false;
        $record = function () use ($payment_id, $session, $id, &$stopped) {
            $payment = self::payment($payment_id);
            if (! $payment) {
                throw new RuntimeException('The payment is gone.');
            }
            if (self::succeeded($payment->get_payment_status())) {
                // An earlier request recorded it; when it began WP Travel Engine's work and stopped, nothing runs twice.
                $stopped = self::meta($payment_id, self::META_ACTIONS) === 'began';

                return;
            }
            // An earlier request began WP Travel Engine's work and did not see it through (its emails may have gone
            // out): finished now without them.
            $began = self::meta($payment_id, self::META_ACTIONS) === 'began';
            if (! $began) {
                self::set_meta($payment_id, self::META_ACTIONS, 'began');
                if (self::meta($payment_id, self::META_ACTIONS) !== 'began') {
                    throw new RuntimeException('The mark that the payment is being recorded was not saved.');
                }
            }
            $booking = wptravelengine_get_booking(self::booking_id($payment_id));
            if (! $booking) {
                throw new RuntimeException('The booking is gone.');
            }
            self::match_charge($payment_id, $session);
            // Its emails once: not again for a payment paid again after its money left the chain.
            $emails = ! $began && self::meta($payment_id, self::META_AGAIN) !== $id;
            $booking->sync_payment_success_metas((int) $payment_id, (float) Orboni_WTE_Settings::decimal((int) ($session['amount_total'] ?? 0), self::currency($payment_id)), [
                'payment_metadata' => ['transaction_id' => $id, '_transaction_id' => $id, 'gateway_response' => self::payment_summary($session)],
                'send_booking_emails' => $emails,
                'send_payment_emails' => $emails,
            ]);
            // WP Travel Engine goes on when the database refuses one of its writes: the payment is read again.
            $payment = self::payment($payment_id);
            if (! $payment || ! self::succeeded($payment->get_payment_status())) {
                throw new RuntimeException('WP Travel Engine did not save the payment as Completed.');
            }
            $stopped = $began;
        };
        $booking_status = self::booking_status($booking_id);
        if ($back || $booking_status === self::PENDING && self::mark($payment_id) === 'held') {
            self::move($payment_id, 'granted', $record);
        } else {
            // A payment of the rest, or a booking an admin set by hand: recorded, its status WP Travel Engine's.
            self::$changing = true;
            try {
                $record();
            } finally {
                self::$changing = false;
            }
        }
        if ($back) {
            // Its seats again, as WP Travel Engine counts them for a booking that is not cancelled.
            $booking = wptravelengine_get_booking($booking_id);
            if ($booking) {
                self::$changing = true;
                try {
                    $booking->maybe_update_inventory();
                } finally {
                    self::$changing = false;
                }
            }
            self::set_meta($payment_id, self::META_CLOSED, '');
            if (self::meta($payment_id, self::META_AGAIN) !== $id) {
                self::note($payment_id, __('The booking, cancelled when the payment page ran out or its money left the chain, was given back: its seats were still free.', 'orboni-for-wp-travel-engine'));
            }
        }
        if ($stopped) {
            self::stopped_note($payment_id);
        }
        self::set_meta($payment_id, self::META_ACTIONS, 'ended');
        self::set_meta($payment_id, self::META_REFUSED, '');
        self::settle($payment_id, self::PAID, $session);
        self::set_meta($payment_id, self::META_AGAIN, '');
        // The payment's other pages that can still be paid, and the booking's other crypto payments, once the request ends:
        // paid by this one, their pages are closed, so nothing is paid twice.
        // Its other pages that nobody may be paying closed, so it cannot be paid twice.
        self::close_paid($payment_id);
        self::touch($booking_id);
        Orboni_WTE_Log::info(sprintf('Payment %d: paid by session %s.', $payment_id, $id));
    }

    /** This request is Orboni's webhook: a paid payment's other pages are closed apart from it ({@see close_paid()}). */
    public static function answering()
    {
        self::$answering = true;
    }

    /**
     * A paid payment's other pages that nobody may be paying ({@see untouched()}),
     * closed apart from the request that paid it, under the booking's lock:
     * paid with crypto (all but the page that paid it, its booking given or
     * its seats taken), or another way. Never a page with money on its way,
     * a coin chosen on it, or past its time: a payment that still arrives on
     * one of those is said ("paid as well", or "nothing is due on it from
     * crypto"), with an email.
     *
     * A webhook's request asks Orboni nothing more (Orboni waits five seconds
     * for its answer, and counts the ones it does not get): the close is kept
     * on the payment ({@see META_CLOSE}) and done by a WP-Cron event of its
     * own a minute later ({@see CLOSE_HOOK}), or by the payment's next
     * read-back. Any other request closes them once its answer is sent
     * ({@see close_at_end()}).
     */
    private static function close_paid($payment_id)
    {
        $payment_id = (int) $payment_id;
        if ($payment_id <= 0 || self::closable($payment_id) === []) {
            return;
        }
        if (self::$answering) {
            if (self::keep_close($payment_id)) {
                self::queue_close($payment_id);
            }

            return;
        }
        if (! self::$closing) {
            self::$closing = true;
            // After WordPress has sent what the request printed (at 1).
            add_action('shutdown', [self::class, 'close_at_end'], 1000);
        }
        self::$paid_closes[$payment_id] = true;
    }

    /**
     * The payment's pages that may still be open: its newest, but for the
     * one that paid it, the ones closed in this request, and those last read
     * back paid or run out (final at Orboni).
     *
     * @return list<string>
     */
    private static function closable($payment_id)
    {
        $paid_by = self::step($payment_id)[1];
        $states = self::states($payment_id);
        $pages = [];
        foreach (array_slice(self::sessions($payment_id), -self::PAGES_READ) as $id) {
            $was = explode(':', (string) ($states[$id] ?? ''))[0];
            if ($id !== $paid_by && ! isset(self::$closed[$id]) && $was !== 'complete' && $was !== 'expired') {
                $pages[] = $id;
            }
        }

        return $pages;
    }

    /**
     * The request ends, its answer sent (where PHP's server lets the
     * connection go before the script ends): the paid payments' other pages,
     * each under its booking's lock. When another request holds one, the close
     * is kept on the payment and queued ({@see queue_close()}).
     */
    public static function close_at_end()
    {
        $todo = array_keys(self::$paid_closes);
        self::$paid_closes = [];
        if ($todo === []) {
            return;
        }
        self::let_go();
        foreach ($todo as $payment_id) {
            $lock = self::lock_name($payment_id);
            if (! Orboni_WTE_Lock::take($lock)) {
                if (self::keep_close($payment_id)) {
                    self::queue_close($payment_id);
                    Orboni_WTE_Log::info(sprintf('Payment %d: busy, so its other pages are closed a minute on.', $payment_id));
                }

                continue;
            }
            $failed = [];
            $kept = false;
            try {
                $failed = self::close_what($payment_id);
            } catch (Throwable $e) {
                Orboni_WTE_Log::error(sprintf('Payment %d: its other pages were not closed: %s', $payment_id, $e->getMessage()));
                $failed = ['*'];
            }
            try {
                // A page Orboni could not be asked about, or would not close: kept for the payment's next read-back,
                // under the lock still held.
                $kept = $failed !== [] && self::keep_close($payment_id, $failed);
            } catch (Throwable $e) {
                Orboni_WTE_Log::error(sprintf('Payment %d: its other pages to close could not be kept: %s', (int) $payment_id, $e->getMessage()));
            } finally {
                Orboni_WTE_Lock::release($lock);
            }
            if ($kept) {
                self::check_again($payment_id);
            }
        }
    }

    /**
     * The answer sent and the connection let go before anything is asked of
     * Orboni, where PHP's server can (WooCommerce's way, in its
     * `close_http_connection()`): the session written, the request kept
     * running after the browser leaves, then the server told the answer is
     * complete, or what is printed pushed out.
     */
    private static function let_go()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            flush();
        }
    }

    /**
     * The close kept on the payment, so the queued event or a read-back does
     * it; read back, and a refusal logged. With the pages a try could not
     * read or close, whose notes are then not written again.
     *
     * @param  list<string>  $failed
     * @return bool whether it was kept
     */
    private static function keep_close($payment_id, array $failed = [])
    {
        if ($failed === []) {
            // A newer close keeps the pages an earlier try could not read or close, so their notes are not written again.
            $failed = self::failed_before(self::meta($payment_id, self::META_CLOSE));
        }
        $value = time().' '.wp_generate_password(12, false).($failed !== [] ? ' '.implode(',', $failed) : '');
        try {
            self::set_meta($payment_id, self::META_CLOSE, $value);
            $kept = self::meta($payment_id, self::META_CLOSE) === $value;
        } catch (Throwable $e) {
            $kept = false;
        }
        if (! $kept) {
            Orboni_WTE_Log::error(sprintf('Payment %d: its other pages to close could not be kept, so they are left open until they run out.', $payment_id));
        }

        return $kept;
    }

    /**
     * The event that closes what was kept, a minute on, once the request
     * that kept it has let the booking's lock go. One still to run is
     * enough: WP-Cron takes an event off its list before it runs it, so one
     * running now (which may have read the payment before this close was
     * kept) does not count. Refused, the payment's next read-back does it.
     */
    private static function queue_close($payment_id)
    {
        $payment_id = (int) $payment_id;
        $refused = '';
        try {
            if (wp_next_scheduled(self::CLOSE_HOOK, [$payment_id]) === false) {
                $queued = wp_schedule_single_event(time() + self::CLOSE_DELAY, self::CLOSE_HOOK, [$payment_id], true);
                if ($queued !== true) {
                    $refused = is_wp_error($queued) ? $queued->get_error_message() : 'WP-Cron did not take it';
                }
            }
        } catch (Throwable $e) {
            $refused = $e->getMessage();
        }
        if ($refused !== '') {
            Orboni_WTE_Log::error(sprintf('Payment %d: the close of its other pages could not be queued, so the next read-back does it: %s', $payment_id, $refused));
            self::check_again($payment_id);
        }
    }

    /** WP-Cron's: the close a webhook's request (or a busy one) kept. */
    public static function close_queued($payment_id)
    {
        try {
            self::close_kept((int) $payment_id);
        } catch (Throwable $e) {
            Orboni_WTE_Log::error(sprintf('Payment %d: the close of its other pages failed: %s', (int) $payment_id, $e->getMessage()));
        }
    }

    /**
     * The close kept on the payment, done now under its booking's lock; the mark taken
     * off once done, unless another request kept a new one meanwhile. When
     * another request holds the booking, or a page could not be read or
     * closed (Orboni not reached), the mark stays, with those pages, and the
     * payment's next read-back tries again.
     */
    private static function close_kept($payment_id)
    {
        if (self::meta($payment_id, self::META_CLOSE) === '') {
            return;
        }
        $lock = self::lock_name($payment_id);
        if (! Orboni_WTE_Lock::take($lock)) {
            self::check_again($payment_id);

            return;
        }
        $failed = false;
        try {
            $kept = self::meta($payment_id, self::META_CLOSE);
            if ($kept !== '') {
                $left = self::close_what($payment_id, self::failed_before($kept));
                if ($left === []) {
                    // Only the mark read above: one another request kept meanwhile stays.
                    delete_post_meta((int) $payment_id, self::META_CLOSE, $kept);
                } else {
                    if (self::meta($payment_id, self::META_CLOSE) === $kept) {
                        self::keep_close($payment_id, $left);
                    }
                    $failed = true;
                }
            }
        } catch (Throwable $e) {
            $failed = true;
            Orboni_WTE_Log::error(sprintf('Payment %d: its other pages kept to close were not closed, so they stay kept: %s', $payment_id, $e->getMessage()));
        } finally {
            Orboni_WTE_Lock::release($lock);
        }
        if ($failed) {
            self::check_again($payment_id);
        }
    }

    /** The pages an earlier try of a kept close could not read or close ({@see keep_close()}). @return list<string> */
    private static function failed_before($kept)
    {
        $parts = explode(' ', (string) $kept, 3);

        return isset($parts[2]) && $parts[2] !== '' ? explode(',', $parts[2]) : [];
    }

    /**
     * Each of a paid payment's pages that nobody may be paying, as Orboni
     * shows it now, closed: all but the one that paid it. A payment that
     * waits for crypto again (its money left the chain) closes nothing: its
     * pages are the traveller's to pay. Asked once
     * each, with a short wait. A page that could not be read or closed gets
     * a note, once a page and kind (`$said`: those an earlier try noted, and
     * {@see first_time()}), and is named in the
     * answer, so a later read-back tries it again; one whose mode's key is no
     * longer saved is not.
     *
     * @param  list<string>  $said
     * @return list<string> the pages to try again
     */
    private static function close_what($payment_id, array $said = [])
    {
        $failed = [];
        if (! self::ours($payment_id) || self::waiting($payment_id) || self::unfinished($payment_id)) {
            return $failed;
        }
        foreach (self::closable($payment_id) as $id) {
            $key = Orboni_WTE_Settings::key_for_session($id);
            $api = new Orboni_WTE_Api($key, true);
            $session = $key !== '' ? $api->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
            if (is_wp_error($session)) {
                if ($key !== '' && ! Orboni_WTE_Checkout::not_found($session)) {
                    $failed[] = $id;
                }
                if (! Orboni_WTE_Checkout::not_found($session)) {
                    Orboni_WTE_Log::error(sprintf('Payment %d: session %s could not be read to close it: %s', $payment_id, $id, $session->get_error_message()));
                }
                if (! Orboni_WTE_Checkout::not_found($session) && ! in_array($id, $said, true) && self::first_time($payment_id, 'close_unread:'.$id)) {
                    self::note($payment_id, sprintf(
                        $key !== ''
                            /* translators: %s: Orboni checkout session id */
                            ? __('This booking is paid, but its Orboni payment page %s could not be read, so it was not closed yet: the next check tries again. Check it in the Orboni dashboard if it stays so.', 'orboni-for-wp-travel-engine')
                            /* translators: %s: Orboni checkout session id */
                            : __('This booking is paid, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it.', 'orboni-for-wp-travel-engine'),
                        $id
                    ));
                }

                continue;
            }
            if (! self::is_untouched($payment_id, $session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_WTE_Checkout::not_found($closed)) {
                    $failed[] = $id;
                    Orboni_WTE_Log::error(sprintf('Payment %d: session %s could not be closed: %s', $payment_id, $id, $closed->get_error_message()));
                    if (! in_array($id, $said, true) && self::first_time($payment_id, 'close_failed:'.$id)) {
                        self::note($payment_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This booking is paid, but its Orboni payment page %s could not be closed yet: the next check tries again. Close it in the Orboni dashboard if it stays so, unless a payment is on its way on it.', 'orboni-for-wp-travel-engine'),
                            $id
                        ));
                    }
                }

                continue;
            }
            // Orboni answers a page it would not close as it is: only closed_at says it was.
            if (! empty($closed['closed_at'])) {
                self::$closed[$id] = true;
                Orboni_WTE_Log::info(sprintf('Payment %d: paid, so session %s was closed.', $payment_id, $id));
                self::note($payment_id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('This booking is paid, so its Orboni payment page %s, where nothing was paid and no coin was chosen, was closed: it can no longer be paid as well.', 'orboni-for-wp-travel-engine'),
                    $id
                ));
            }
        }

        return $failed;
    }

    /**
     * The payment's own figures (what it asks, its tax and fees, the part of
     * the booking's total it pays) made those of the page that paid all
     * that was due, before WP Travel Engine records it: it counts what is
     * still due on the booking from them, and the page may have asked another
     * amount than the checkout did (part paid another way, the price
     * changed). Not for a deposit, nor a page paid over what was due.
     *
     * @param  array<string, mixed>  $session
     */
    private static function match_charge($payment_id, array $session)
    {
        $total = self::total(self::booking_id($payment_id));
        $payment = self::payment($payment_id);
        if ($total <= 0 || ! $payment || self::meta($payment_id, self::META_KIND) === 'part') {
            return;
        }
        $currency = self::currency($payment_id);
        $paid = Orboni_WTE_Settings::decimal((int) ($session['amount_total'] ?? 0), $currency);
        $base = max(0.0, $total - self::others($payment_id));
        if (abs(Orboni_WTE_Settings::minor($paid, $currency) - Orboni_WTE_Settings::minor(self::balance_due($payment_id, $base), $currency)) > 1) {
            return;
        }
        $extra = round(max(0.0, $paid - $base), 4);
        $totals = (array) $payment->get_meta('cart_totals');
        $totals['payable_now'] = (string) $paid;
        $totals['total_extra_charges'] = (string) $extra;
        $totals['deposit'] = (string) round($paid - $extra, 4);
        $was = self::$changing;
        self::$changing = true;
        try {
            $payment->sync_metas(['payable' => ['amount' => $paid, 'currency' => $currency], 'cart_totals' => $totals]);
        } finally {
            self::$changing = $was;
        }
    }

    /** An earlier request stopped inside WP Travel Engine's work for this payment: a note, and one email to the admin. */
    private static function stopped_note($payment_id)
    {
        self::note($payment_id, __('An earlier request stopped while WP Travel Engine recorded this payment (another plugin ended it). Nothing was done twice: check that the booking\'s emails went out.', 'orboni-for-wp-travel-engine'));
        Orboni_WTE_Log::error(sprintf('Payment %d: recorded in a request that stopped inside WP Travel Engine\'s work; finished now.', (int) $payment_id));
        self::alert($payment_id, 'stopped', sprintf(
            /* translators: %s: the booking's number */
            __('Booking #%s was being recorded as paid in a request that stopped half way. It is finished now; check that its emails went out.', 'orboni-for-wp-travel-engine'),
            self::code($payment_id)
        ));
    }

    /**
     * The money recorded on the payment without giving the booking (its seats
     * gone, or it was cancelled): the payment Completed for what the page
     * took, as WP Travel Engine records one, and the booking's paid and due
     * totals counted again; its status and emails left alone.
     *
     * @param  array<string, mixed>  $session
     * @return bool whether an earlier request began recording it and stopped
     */
    private static function record_only($payment_id, array $session)
    {
        $payment = self::payment($payment_id);
        if (! $payment) {
            throw new RuntimeException('The payment is gone.');
        }
        if (self::succeeded($payment->get_payment_status())) {
            return self::meta($payment_id, self::META_ACTIONS) === 'began';
        }
        self::set_meta($payment_id, self::META_ACTIONS, 'began');
        $currency = self::currency($payment_id);
        $amount = Orboni_WTE_Settings::decimal((int) ($session['amount_total'] ?? 0), $currency);
        self::$changing = true;
        try {
            $payment->sync_metas([
                'payment_amount' => ['value' => $amount, 'currency' => $currency],
                'transaction_id' => (string) $session['id'],
                'gateway_response' => self::payment_summary($session),
                '_prev_payment_status' => $payment->get_payment_status(),
                'payment_status' => 'completed',
            ]);
            self::recount(self::booking_id($payment_id));
        } finally {
            self::$changing = false;
        }

        return false;
    }

    /**
     * The booking's paid and due totals and its payment status, counted from
     * its payments: WP Travel Engine's own count when it has one (6.9), the
     * same sums otherwise.
     */
    private static function recount($booking_id)
    {
        $booking = wptravelengine_get_booking((int) $booking_id);
        if (! $booking) {
            return;
        }
        if (method_exists($booking, 'sync_totals')) {
            $booking->sync_totals();

            return;
        }
        $paid = 0.0;
        foreach (self::payment_ids($booking_id) as $id) {
            if (get_post_status($id) !== 'trash' && self::succeeded(get_post_meta($id, 'payment_status', true))) {
                $amount = get_post_meta($id, 'payment_amount', true);
                $paid += is_array($amount) ? (float) ($amount['value'] ?? 0) : 0.0;
            }
        }
        $due = max(0.0, self::total($booking_id) - $paid);
        $booking->sync_metas([
            'total_paid_amount' => round($paid, 2),
            'total_due_amount' => round($due, 2),
            'paid_amount' => round($paid, 2),
            'due_amount' => round($due, 2),
            'wp_travel_engine_booking_payment_status' => $paid <= 0 ? 'pending' : ($due > 0.00001 ? 'partially-paid' : 'completed'),
        ]);
    }

    /**
     * Why a booking this plugin cancelled cannot come back: its trip has
     * started ("past"), or its departure no longer has the seats ("taken":
     * booked by others meanwhile); '' while it can.
     */
    public static function unavailable($booking_id)
    {
        $items = get_post_meta((int) $booking_id, 'order_trips', true);
        $cart = get_post_meta((int) $booking_id, 'cart_info', true);
        $lines = is_array($cart) ? (array) ($cart['items'][0]['line_items']['pricing_category'] ?? []) : [];
        foreach (is_array($items) ? $items : [] as $key => $item) {
            if (! is_array($item)) {
                continue;
            }
            $start = self::start((string) ($item['datetime'] ?? ''));
            if ($start === false || $start <= time()) {
                return 'past';
            }
            $pax = is_array($item['pax'] ?? null) ? (int) array_sum(array_map('intval', $item['pax'])) : 0;
            if ($lines !== []) {
                $pax = (int) array_sum(array_map('intval', array_column($lines, 'quantity')));
            }
            if (! self::seats_free((int) ($item['ID'] ?? 0), (string) $key, $pax, (int) $booking_id)) {
                return 'taken';
            }
        }

        return '';
    }

    /** When a trip item starts, as a timestamp in the site's time zone, or false. @return int|false */
    public static function start($datetime)
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{1,2}):(\d{2}))?/', $datetime, $m) !== 1) {
            return false;
        }
        try {
            $at = new DateTime($m[1].' '.(isset($m[2]) ? sprintf('%02d:%s', (int) $m[2], $m[3]) : '00:00'), wp_timezone());
        } catch (Exception $e) {
            return false;
        }

        return $at->getTimestamp();
    }

    /**
     * The departure of a booked trip item still has `$pax` seats for this
     * booking: the package's own capacity and the trip's "Maximum
     * participants" on that date, each less what the other bookings holding
     * seats on it (WP Travel Engine's own record of them) take.
     */
    private static function seats_free($trip_id, $cart_key, $pax, $booking_id)
    {
        if (! class_exists('WPTravelEngine\Core\Booking\Inventory') || $trip_id <= 0 || $pax <= 0) {
            return true;
        }
        $parts = explode('_', $cart_key);
        if (count($parts) < 5 || $parts[0] !== 'cart') {
            return true;
        }
        [, , $package_id, $date] = $parts;
        $inventory = new Inventory($trip_id);
        $record = $inventory->get_inventory_record();
        $original = get_post_meta((int) $package_id, '_original_package_id', true);
        $package_id = $original !== '' && $original !== false ? (int) $original : (int) $package_id;
        $same_package = 0;
        $same_day = 0;
        foreach (is_array($record) ? $record : [] as $key => $held) {
            $key_parts = explode('_', (string) $key);
            if (! is_array($held) || count($key_parts) < 5 || $key_parts[3] !== $date) {
                continue;
            }
            unset($held[$booking_id]);
            $taken = (int) array_sum(array_map('intval', $held));
            $same_day += $taken;
            if ((int) $key_parts[2] === $package_id) {
                $same_package += $taken;
            }
        }
        $trip = wptravelengine_get_trip($trip_id);
        $limit = $trip && method_exists($trip, 'get_maximum_participants') ? $trip->get_maximum_participants() : '';
        if (is_numeric($limit) && (int) $limit > 0 && $same_day + $pax > (int) $limit) {
            return false;
        }
        $capacity = self::package_capacity($trip, $package_id, $date);
        if ($capacity !== null && $same_package + $pax > $capacity) {
            return false;
        }

        return true;
    }

    /**
     * The seats a package offers on a date, as WP Travel Engine's checkout
     * counts them: the date's own "Total Seats" (a departure on that date, or
     * a repeating one that runs then, while the add-on that offers fixed
     * departures is active), and the package's capacity, the fewer; null
     * when it sets neither.
     */
    private static function package_capacity($trip, $package_id, $date)
    {
        $limits = [];
        // A package's own departures and their seats count only while the add-on that offers them does (WP Travel Engine's own check).
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Travel Engine's own filter, asked as its trip packages ask it.
        $fields = apply_filters('wte_rest_fields__trip-packages', [], true);
        $dates = is_array($fields) && ! empty($fields['package-dates']['get_callback']) ? get_post_meta((int) $package_id, 'package-dates', true) : [];
        foreach (is_array($dates) ? $dates : [] as $row) {
            if (! is_array($row) || ! isset($row['seats']) || ! is_numeric($row['seats']) || (int) $row['seats'] <= 0) {
                continue;
            }
            $from = (string) ($row['dtstart'] ?? '');
            $until = is_array($row['rrule'] ?? null) ? (string) ($row['rrule']['r_until'] ?? '') : '';
            if ($from === $date || (! empty($row['is_recurring']) && $from !== '' && $from <= $date && ($until === '' || $date <= $until))) {
                $limits[] = (int) $row['seats'];
            }
        }
        if ($trip && method_exists($trip, 'get_package')) {
            $package = $trip->get_package($package_id);
            if ($package && method_exists($package, 'get_cat_max_cap')) {
                $capacity = $package->get_cat_max_cap(null);
                if (is_numeric($capacity) && (int) $capacity > 0) {
                    $limits[] = (int) $capacity;
                }
            }
        }

        return $limits === [] ? null : min($limits);
    }

    /**
     * Paid, but the booking was not given: a note, and one email to the
     * site's admin to settle it with the customer.
     *
     * @param  array<string, mixed>  $session
     */
    private static function refusal_note($payment_id, array $session, $why)
    {
        $texts = [
            'taken' => __('The payment arrived after the payment page ran out, and the booking had been cancelled meanwhile: its departure no longer has the seats (booked by others since). The money was recorded on the payment, and the booking was left cancelled. Send the money back from your wallet, or book the customer onto another date by hand.', 'orboni-for-wp-travel-engine'),
            'past' => __('The payment arrived after the payment page ran out, and the booking had been cancelled meanwhile: its trip has already started. The money was recorded on the payment, and the booking was left cancelled. Send the money back from your wallet, or book the customer onto another date by hand.', 'orboni-for-wp-travel-engine'),
            'cancelled' => __('The payment arrived for a booking that was cancelled in the meantime. The money was recorded on the payment, and the booking was left cancelled. Send the money back from your wallet, or restore the booking by hand.', 'orboni-for-wp-travel-engine'),
        ];
        $text = ($texts[$why] ?? $texts['taken']).' '.sprintf(
            /* translators: %s: the amount received, with its currency */
            __('Received: %s.', 'orboni-for-wp-travel-engine'),
            self::money($session, 'amount_received')
        );
        self::note($payment_id, $text);
        self::alert($payment_id, 'refused', $text);
    }

    /**
     * What is left of taking a paid payment back: the payment Failed, the
     * booking's totals counted again, and the booking it gave cancelled while
     * its trip has not started; one that has started is left, said in a note
     * and one email.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when it is still not done
     */
    private static function take_back($payment_id, array $session)
    {
        $payment = self::payment($payment_id);
        if ($payment && self::succeeded($payment->get_payment_status())) {
            self::$changing = true;
            try {
                // As WP Travel Engine marks a gateway's payment that did not go through: its money no longer counts.
                self::set_meta($payment_id, self::META_FAILED, 'failed');
                $payment->sync_metas(['_prev_payment_status' => $payment->get_payment_status(), 'payment_status' => 'failed']);
                self::recount(self::booking_id($payment_id));
            } finally {
                self::$changing = false;
            }
            self::note($payment_id, sprintf(
                /* translators: 1: the amount, with its currency, 2: Orboni session id */
                __('The payment (%1$s, Orboni session %2$s) was marked Failed, so the booking\'s paid total no longer counts it.', 'orboni-for-wp-travel-engine'),
                self::money($session, 'amount_total'),
                (string) $session['id']
            ));
        }

        $booking_id = self::booking_id($payment_id);
        // This reversal, told from a later one (paid in full again, then taken back again): each is emailed.
        $round = (string) $session['id'].':'.self::meta($payment_id, self::META_STEP_AT);
        if (self::holds($payment_id, 'granted')) {
            $start = self::first_start($booking_id);
            $others = self::others($payment_id);
            if ($others > 0) {
                // Other money paid part of it (the rest paid another way): not this payment's alone to take back.
                self::set_meta($payment_id, self::META_BOOKING, 'kept');
                $text = sprintf(
                    /* translators: 1: the booking's number, 2: what its other payments paid, with its currency */
                    __('The crypto money that paid booking #%1$s left the chain. Its other payments (%2$s) still count, so the booking was left as it is, holding its seats. Settle the rest with the customer.', 'orboni-for-wp-travel-engine'),
                    self::code($payment_id),
                    Orboni_WTE_Settings::format_minor(Orboni_WTE_Settings::minor($others, self::currency($payment_id)), self::currency($payment_id))
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'reversed_kept:'.$round, $text);
            } elseif ($start !== false && $start > time()) {
                self::move($payment_id, 'reversed', static function () use ($booking_id) {
                    $booking = wptravelengine_get_booking($booking_id);
                    if ($booking) {
                        $booking->update_status(self::CANCELED);
                        $booking = wptravelengine_get_booking($booking_id);
                        if ($booking) {
                            $booking->maybe_update_inventory();
                        }
                    }
                });
                if (self::mark($payment_id) === 'reversed') {
                    self::set_meta($payment_id, self::META_CLOSED, 'reversed');
                    $text = sprintf(
                        /* translators: %s: the booking's number */
                        __('The money that paid booking #%s left the chain (a reorganisation or a double spend), so the payment was marked Failed and the booking cancelled, freeing its seats. It comes back by itself if the payment is paid in full again; otherwise settle it with the customer.', 'orboni-for-wp-travel-engine'),
                        self::code($payment_id)
                    );
                    self::note($payment_id, $text);
                    self::alert($payment_id, 'reversed:'.$round, $text);
                }
            } else {
                self::set_meta($payment_id, self::META_BOOKING, 'kept');
                $text = sprintf(
                    /* translators: %s: the booking's number */
                    __('The money that paid booking #%s left the chain, but its trip had already started, so the booking was left as it is. Settle it with the customer.', 'orboni-for-wp-travel-engine'),
                    self::code($payment_id)
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'started:'.$round, $text);
            }
        } else {
            // The booking is not as this payment left it (set by hand, or never given): nothing to change on it, said all the same.
            $text = sprintf(
                /* translators: %s: the booking's number */
                __('The money that paid booking #%s left the chain (a reorganisation or a double spend), so the payment was marked Failed. The booking was not changed by it (its status was set by hand since, or this payment did not give it): check it, and settle it with the customer.', 'orboni-for-wp-travel-engine'),
                self::code($payment_id)
            );
            self::note($payment_id, $text);
            self::alert($payment_id, 'reversed:'.$round, $text);
        }

        self::settle($payment_id, self::REVERSED_STEP, $session);
    }

    /** When the booking's first trip starts, or false. @return int|false */
    private static function first_start($booking_id)
    {
        $items = get_post_meta((int) $booking_id, 'order_trips', true);
        $first = false;
        foreach (is_array($items) ? $items : [] as $item) {
            $start = is_array($item) ? self::start((string) ($item['datetime'] ?? '')) : false;
            if ($start !== false && ($first === false || $start < $first)) {
                $first = $start;
            }
        }

        return $first;
    }

    /** @throws RuntimeException when it was not saved */
    private static function reach($payment_id, $step, $session_id)
    {
        $value = $step.' '.$session_id;
        if (self::meta($payment_id, self::META_STEP) !== $value) {
            self::set_meta($payment_id, self::META_STEP_AT, (string) microtime(true));
        }
        self::set_meta($payment_id, self::META_STEP, $value);
        if (self::meta($payment_id, self::META_STEP) !== $value) {
            throw new RuntimeException('The payment\'s step was not saved.');
        }
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     */
    private static function settle($payment_id, $step, array $session)
    {
        self::reach($payment_id, $step, (string) $session['id']);
        self::set_state($payment_id, $session);
        self::schedule_at((int) $payment_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /**
     * A payment a page paid: the rest of a step that failed, its money gone
     * or back, and money on another page.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $step  how far the payment got
     * @param  string  $paid_by  the page that paid it
     *
     * @throws RuntimeException when a step was not done
     */
    private static function follow($payment_id, array $session, $event, $step, $paid_by)
    {
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($payment_id)[$id] ?? '') !== $state;

        if ($paid_by === $id) {
            $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
            $grant = $paid_here && in_array($step, [self::PAYING, self::REVERSING, self::REVERSED_STEP], true);
            $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAID, self::REFUSED_STEP], true)));

            if ($grant && $step === self::REVERSED_STEP && ! self::waiting($payment_id)) {
                // Paid another way, or cancelled by an admin, since its money left the chain: left so, said once.
                if ($new) {
                    self::left_alone($payment_id, $session);
                    self::set_state($payment_id, $session);
                }
            } elseif ($grant && ! self::covers($payment_id, $session)) {
                // Paid again, or a step left to do, on a booking that costs more now: left to the site.
                self::set_state($payment_id, $session);
            } elseif ($grant) {
                if ($step !== self::PAYING) {
                    // It was marked Failed when the money left: recorded again, without WP Travel Engine's emails.
                    self::set_meta($payment_id, self::META_AGAIN, $id);
                    self::note($payment_id, sprintf(
                        /* translators: %s: Orboni session id */
                        __('Orboni shows session %s paid in full again: the payment is recorded again (WP Travel Engine\'s emails are not sent again), and the booking given back while its seats are still free.', 'orboni-for-wp-travel-engine'),
                        $id
                    ));
                    self::reach($payment_id, self::PAYING, $id);
                }
                self::grant($payment_id, $session);
            } elseif ($take_back) {
                if ($step !== self::REVERSING) {
                    self::note($payment_id, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this booking left the chain (a reorganisation or a double spend); %s still counts as received. The payment is marked Failed, and the booking is cancelled while its trip has not started, until the Orboni dashboard shows it paid again. The emails sent when it was paid are not undone.', 'orboni-for-wp-travel-engine'),
                        self::money($session, 'amount_received')
                    ));
                    Orboni_WTE_Log::error(sprintf('Payment %d: reversed on session %s.', $payment_id, $id));
                    self::reach($payment_id, self::REVERSING, $id);
                }
                self::take_back($payment_id, $session);
            }

            if ($event === self::EXTRA) {
                $text = sprintf(
                    /* translators: %s: the amount received in all, with its currency */
                    __('More money arrived after this booking was paid: %s received in all. Orboni does not complete a payment twice; send the difference back from your wallet if the customer asks.', 'orboni-for-wp-travel-engine'),
                    self::money($session, 'amount_received')
                );
                self::note($payment_id, $text);
                self::alert($payment_id, 'extra:'.$id.':'.self::money($session, 'amount_received'), $text);
            }

            return;
        }

        if ($paid_here && $new) {
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && self::waiting($payment_id)) {
                // The money that paid it first is gone: this pays it now.
                if (self::complete($payment_id, $session)) {
                    self::set_state($payment_id, $session);
                }

                return;
            }
            if ($step === self::REVERSED_STEP) {
                // Its first payment is gone, and it was cancelled or paid another way since: not "paid as well".
                self::left_alone($payment_id, $session);
                self::set_state($payment_id, $session);

                return;
            }

            // Another of the payment's sessions paid too.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('This booking was already paid, and another payment page (%1$s) was paid as well: %2$s. Send it back to the customer from your wallet.', 'orboni-for-wp-travel-engine'),
                $id,
                self::money($session, 'amount_received')
            );
            self::note($payment_id, $text);
            self::alert($payment_id, 'twice:'.$id, $text);
            self::set_state($payment_id, $session);
            Orboni_WTE_Log::error(sprintf('Payment %d: paid twice, again by session %s.', $payment_id, $id));
        } elseif ($new && $step === self::REVERSED_STEP && self::waiting($payment_id)) {
            // Taken back, and waiting for its money again: its other pages count as a waiting payment's (money on its way,
            // held or part paid said, money gone said, the booking released when its current page runs out unpaid).
            self::note_unpaid($payment_id, $session);
            self::set_state($payment_id, $session);
        } elseif ($new) {
            self::money_elsewhere($payment_id, $session);
        }
    }

    /**
     * Money on its way, held for review, or part of a payment, on another
     * page of a payment that no longer waits for it (a page paid it, or it
     * was cancelled or paid another way since): a note, once a page and
     * kind, and one email when something is to be done (held money, part of
     * it to send back); money on its way gets a note only, and is emailed
     * once it lands ("paid as well") or leaves the chain ({@see vanished()}).
     * The page's state is kept, so money that later leaves the chain there is
     * seen.
     *
     * @param  array<string, mixed>  $session
     */
    private static function money_elsewhere($payment_id, array $session)
    {
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        if ($payment === 'unpaid') {
            // What was on that page left the chain or never confirmed: said, and nothing more to look for there.
            if (self::vanished($payment_id, $session, __('This booking no longer waits for it: nothing is to be sent back for it.', 'orboni-for-wp-travel-engine'))) {
                self::set_state($payment_id, $session);
            }

            return;
        }
        if (! in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            return;
        }
        // Part paid on the page while open, then when it closed, is said once: it is money to send back either way.
        $kind = static function ($payment) {
            return $payment === 'partially_paid' ? 'back' : $payment;
        };
        $was = (string) (explode(':', (string) (self::states($payment_id)[$id] ?? ''), 2)[1] ?? '');
        $now = $kind($payment);
        if ($kind($was) !== $now) {
            if ($now === 'processing') {
                $text = sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('A payment is on its way to Orboni payment page %s of this booking, which no longer waits for it. It is not counted for this booking: once it is final, a note here says so.', 'orboni-for-wp-travel-engine'),
                    $id
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this booking, which no longer waits for it: %2$s, held for your review in the Orboni dashboard. Decide there, and send it back to the customer from your wallet if they paid twice.', 'orboni-for-wp-travel-engine'),
                    $id,
                    self::money($session, 'amount_received')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, 3: the amount the page asked, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this booking, which no longer waits for it: %2$s of %3$s. It is not counted for this booking: send it back to the customer from your wallet.', 'orboni-for-wp-travel-engine'),
                    $id,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            self::note($payment_id, $text);
            Orboni_WTE_Log::error(sprintf('Payment %d: money %s on session %s of a booking that no longer waits for it.', (int) $payment_id, $payment, $id));
            if ($now !== 'processing') {
                self::alert($payment_id, 'elsewhere:'.$id.':'.$now, $text);
            }
        }
        self::set_state($payment_id, $session);
    }

    /**
     * What the payment keeps of what was paid: the coin, its amount and
     * network, and whether it came late.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function payment_summary(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];

        return array_filter([
            'orboni_session' => (string) $session['id'],
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
            'network' => isset($payment['chain']) ? self::chain($payment) : null,
            'received' => self::money($session, 'amount_received'),
            'paid_late' => ! empty($session['paid_late']) ? true : null,
            'test' => empty($session['livemode']) ? true : null,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    public static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-wp-travel-engine') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-wp-travel-engine') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-wp-travel-engine'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::chain($payment),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-wp-travel-engine'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /** "TRON", "BNB Chain". @param  array<string, mixed>  $payment */
    public static function chain(array $payment)
    {
        $chain = (string) ($payment['chain'] ?? '');

        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    public static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_WTE_Settings::decimals($currency), '.', '').' '.$currency;
    }
}
