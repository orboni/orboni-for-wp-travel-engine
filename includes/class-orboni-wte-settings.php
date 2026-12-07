<?php

defined('ABSPATH') || exit;

/**
 * The gateway's settings, saved by WP Travel Engine's own settings screen
 * (WP Travel Engine → Settings → Payments → Crypto (Orboni)) through its
 * REST route and nonce, and kept in the plugin's own option. The switch that
 * offers it on the checkout is WP Travel Engine's own (Payments → General →
 * Payment Gateways), kept by WP Travel Engine under the gateway's id.
 *
 * A live key and a test key, as WP Travel Engine's own gateways have a
 * sandbox: its payments "Debug Mode" (Payments → General) decides which one
 * a new booking's payment is made with, the payment keeps that mode, and a
 * session's own id decides which key reads it back. Each mode has its own
 * webhook endpoint in Orboni, so its own signing secret.
 */
class Orboni_WTE_Settings
{
    /** The gateway's id in WP Travel Engine: a payment's `payment_gateway`, and the name of its switch. */
    public const GATEWAY = 'orboni';

    /** The plugin's own option: the keys, the signing secrets and the debug log. */
    public const OPTION = 'orboni_wte_settings';

    /** The name its fields go by in WP Travel Engine's settings (the REST body, the screen's field names). */
    public const REST_KEY = 'orboni';

    public const SECRET_KEY = [
        'live' => '/^sk_live_[A-Za-z0-9]+$/',
        'test' => '/^sk_test_[A-Za-z0-9]+$/',
    ];

    public const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

    /** The keys and secrets, each a field of its own. */
    public const SECRETS = ['live_secret_key', 'live_webhook_secret', 'test_secret_key', 'test_webhook_secret'];

    public const DEBUG = 'debug';

    /**
     * The currencies Orboni takes a price in, and the decimals of each one's
     * smallest unit (ISO 4217): Orboni turns a price into dollars at the
     * rate of the day, the ECB's or the market's.
     */
    public const CURRENCIES = [
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
        'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
        'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
        'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
        'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
        'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
        'VND' => 0,
    ];

    /** Orboni's least payment is worth $1: checked here for a payment in dollars, by Orboni in any other currency. */
    public const MIN_CENTS = 100;

    /** What the settings screen is given in place of a saved key or secret: they never go back to the browser. */
    public const MASK = 'ORBONI_SAVED_KEY';

    /** @var array<string, string>|null the option, read once a request (written through {@see save()}) */
    private static $values = null;

    /** @return array<string, string> the option as saved */
    public static function all()
    {
        if (self::$values === null) {
            $saved = get_option(self::OPTION, []);
            self::$values = [];
            foreach (is_array($saved) ? $saved : [] as $name => $value) {
                if (is_string($name) && is_scalar($value)) {
                    self::$values[$name] = (string) $value;
                }
            }
        }

        return self::$values;
    }

    /** One of the gateway's settings as saved, on one line. */
    public static function saved($name)
    {
        return trim((string) (self::all()[$name] ?? ''), " \t\n\r\0\x0B");
    }

    /** @param  array<string, string>  $values  the whole option */
    public static function save(array $values)
    {
        $values = array_filter($values, static function ($value) {
            return $value !== '';
        });
        if (get_option(self::OPTION, null) === null) {
            add_option(self::OPTION, $values, '', false);
        } else {
            update_option(self::OPTION, $values, false);
        }
        self::$values = null;
    }

    /**
     * One of WP Travel Engine's own settings, read from its option: its
     * settings object writes a default into itself when asked for a setting
     * it lacks, and saves that with the next save of its screen.
     *
     * @return mixed
     */
    public static function host($name, $default = '')
    {
        $settings = get_option('wp_travel_engine_settings', []);

        return is_array($settings) && array_key_exists($name, $settings) && $settings[$name] !== null ? $settings[$name] : $default;
    }

    /** "test" while WP Travel Engine's payments Debug Mode is on, "live" otherwise. */
    public static function mode()
    {
        return self::host('payment_debug', 'no') === 'yes' ? 'test' : 'live';
    }

    /** The secret key of a mode, the current one by default; '' while it is missing or not one. */
    public static function secret_key($mode = null)
    {
        $mode = $mode === 'test' || $mode === 'live' ? $mode : self::mode();
        $key = self::saved($mode.'_secret_key');

        return preg_match(self::SECRET_KEY[$mode], $key) === 1 ? $key : '';
    }

    /** The key that can read a session: a cs_test_ session needs the test key, a cs_live_ one the live key. */
    public static function key_for_session($session_id)
    {
        return self::secret_key(strpos((string) $session_id, 'cs_test_') === 0 ? 'test' : 'live');
    }

    /** The signing secret of a mode; '' while it is missing or not one. */
    public static function webhook_secret($mode)
    {
        $secret = self::saved($mode.'_webhook_secret');

        return preg_match(self::WEBHOOK_SECRET, $secret) === 1 ? $secret : '';
    }

    /** @return list<string> the signing secrets saved, live first */
    public static function webhook_secrets()
    {
        return array_values(array_filter([self::webhook_secret('live'), self::webhook_secret('test')]));
    }

    /** The "Debug Log" switch. */
    public static function debug()
    {
        return self::saved(self::DEBUG) === 'yes';
    }

    /** WP Travel Engine's Payment Currency (Settings → Currency → General): what its prices, and so its payments, are in. */
    public static function currency()
    {
        $currency = self::host('currency_code', 'USD');
        $currency = is_string($currency) ? strtoupper(trim($currency, " \t\n\r\0\x0B")) : '';

        return $currency !== '' ? $currency : 'USD';
    }

    /** Switched on under Payments → General → Payment Gateways. */
    public static function enabled()
    {
        $on = self::host(self::GATEWAY, '');

        return is_scalar($on) && (string) $on === '1';
    }

    /** A well-formed key for the current mode, and a currency Orboni takes: crypto can be offered. */
    public static function is_ready()
    {
        return self::secret_key() !== '' && self::supports_currency(self::currency());
    }

    public static function supports_currency($currency)
    {
        return isset(self::CURRENCIES[strtoupper((string) $currency)]);
    }

    public static function decimals($currency)
    {
        return self::CURRENCIES[strtoupper((string) $currency)] ?? 2;
    }

    /** An amount (a decimal, as WP Travel Engine keeps one) in the currency's smallest unit, as Orboni takes it: 4500 for 45.00 EUR, 1500 for 1500 JPY. */
    public static function minor($amount, $currency)
    {
        return (int) round(((float) $amount) * (10 ** self::decimals($currency)));
    }

    /** An amount in the smallest unit back as a decimal: 45.0 for 4500 euro cents. */
    public static function decimal($minor, $currency)
    {
        return round(((int) $minor) / (10 ** self::decimals($currency)), self::decimals($currency));
    }

    /** "12.50 EUR" for 1250 euro cents, "1500 JPY" for 1500 yen. */
    public static function format_minor($amount, $currency)
    {
        $decimals = self::decimals($currency);

        return number_format(((int) $amount) / (10 ** $decimals), $decimals, '.', '').' '.strtoupper((string) $currency);
    }

    /**
     * This site among others on the same Orboni project: in the idempotency
     * key and the session's metadata, so two sites' payment 42 never meet.
     * The address as saved, not as filtered (a translation plugin gives
     * each language its own home address).
     */
    public static function site_key()
    {
        return substr(hash('sha256', untrailingslashit((string) get_option('home'))), 0, 12);
    }

    /** WP Travel Engine → Settings (its Payments tab). */
    public static function settings_url()
    {
        return admin_url('edit.php?post_type=booking&page=class-wp-travel-engine-admin.php');
    }

    /** The Orboni dashboard, for a link in the admin. */
    public static function dashboard_url()
    {
        return untrailingslashit((string) apply_filters('orboni_wp_travel_engine_api_url', 'https://orboni.com')).'/dashboard';
    }
}
