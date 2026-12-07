<?php

defined('ABSPATH') || exit;

/**
 * The gateway's settings in WP Travel Engine's own settings screen (WP
 * Travel Engine → Settings → Payments → Crypto (Orboni)), drawn and saved by
 * its own app through its REST route (`wptravelengine/v2/settings`, its
 * nonce and its `manage_wte_settings` check); its switch among the gateways
 * of Payments → General; and the crypto box on a booking's screen.
 *
 * The keys and secrets never go back to the browser: the screen is given a
 * mask in their place, which {@see update()} turns back into the saved value
 * when it is posted unchanged. Emptied, a field's value is removed; one of
 * the wrong shape is refused, and WP Travel Engine saves nothing of that
 * save and shows why.
 */
class Orboni_WTE_Admin
{
    public static function register()
    {
        add_filter('wptravelengine_rest_payment_gateways', [self::class, 'gateways'], 10, 2);
        add_filter('wptravelengine_settings_api_schema', [self::class, 'schema'], 10, 1);
        add_filter('wptravelengine_rest_prepare_settings', [self::class, 'prepare'], 10, 3);
        // Late, after WP Travel Engine's own checks of the same save and other plugins' at the usual priority.
        add_action('wptravelengine_api_update_settings', [self::class, 'update'], 100, 2);
        add_filter('wptravelengine_settings:tabs:payments', [self::class, 'tab'], 10, 1);
        add_action('add_meta_boxes_booking', [self::class, 'meta_box'], 10, 1);
    }

    /**
     * Crypto among the gateways Payments → General switches on, as WP Travel
     * Engine's own add-on gateways list themselves.
     *
     * @param  mixed  $gateways
     * @return mixed
     */
    public static function gateways($gateways)
    {
        if (! is_array($gateways)) {
            return $gateways;
        }
        foreach ($gateways as $gateway) {
            if (is_array($gateway) && ($gateway['id'] ?? '') === Orboni_WTE_Settings::GATEWAY) {
                return $gateways;
            }
        }
        $gateways[] = [
            'id' => Orboni_WTE_Settings::GATEWAY,
            'name' => __('Crypto (Orboni)', 'orboni-for-wp-travel-engine'),
            'enable' => Orboni_WTE_Settings::enabled(),
            'icon' => plugins_url('assets/crypto.svg', ORBONI_WTE_FILE),
        ];

        return $gateways;
    }

    /**
     * The gateway's fields in WP Travel Engine's settings, so its REST route
     * takes them.
     *
     * @param  mixed  $schema
     * @return mixed
     */
    public static function schema($schema)
    {
        if (! is_array($schema)) {
            return $schema;
        }
        $properties = [];
        foreach (Orboni_WTE_Settings::SECRETS as $name) {
            $properties[$name] = ['description' => $name, 'type' => 'string'];
        }
        $properties[Orboni_WTE_Settings::DEBUG] = ['description' => 'debug', 'type' => 'boolean'];
        $schema[Orboni_WTE_Settings::REST_KEY] = [
            'description' => 'Crypto (Orboni)',
            'type' => 'object',
            'properties' => $properties,
        ];

        return $schema;
    }

    /**
     * The gateway's fields as the settings screen shows them: a mask for each
     * key and secret saved, never the value.
     *
     * @param  mixed  $settings
     * @return mixed
     */
    public static function prepare($settings, $request = null, $instance = null)
    {
        if (! is_array($settings)) {
            return $settings;
        }
        $values = [];
        foreach (Orboni_WTE_Settings::SECRETS as $name) {
            $values[$name] = Orboni_WTE_Settings::saved($name) !== '' ? Orboni_WTE_Settings::MASK : '';
        }
        $values[Orboni_WTE_Settings::DEBUG] = Orboni_WTE_Settings::debug();
        $settings[Orboni_WTE_Settings::REST_KEY] = $values;

        return $settings;
    }

    /** What each secret must look like, and what to say when it does not. @return array<string, array{0: string, 1: string}> */
    private static function shapes()
    {
        return [
            'live_secret_key' => [Orboni_WTE_Settings::SECRET_KEY['live'], __('The Live Secret Key was not saved: it is not a live secret key (sk_live_…). A publishable key or a test key does not go there.', 'orboni-for-wp-travel-engine')],
            'test_secret_key' => [Orboni_WTE_Settings::SECRET_KEY['test'], __('The Test Secret Key was not saved: it is not a test secret key (sk_test_…).', 'orboni-for-wp-travel-engine')],
            'live_webhook_secret' => [Orboni_WTE_Settings::WEBHOOK_SECRET, __('The Live Webhook Signing Secret was not saved: it is not a signing secret (whsec_…).', 'orboni-for-wp-travel-engine')],
            'test_webhook_secret' => [Orboni_WTE_Settings::WEBHOOK_SECRET, __('The Test Webhook Signing Secret was not saved: it is not a signing secret (whsec_…).', 'orboni-for-wp-travel-engine')],
        ];
    }

    /**
     * The settings screen saved: the gateway's fields, as posted. The mask
     * posted back keeps the saved value, an empty field removes it, a value
     * of the wrong shape refuses the whole save (WP Travel Engine then saves
     * none of it, and its screen shows why), and the debug log follows its
     * switch. Nothing is saved when WP Travel Engine has refused the same
     * save already (a field of its own): it saves none of its own then.
     *
     * @param  mixed  $request
     * @param  mixed  $instance  WP Travel Engine's settings controller
     */
    public static function update($request, $instance = null)
    {
        if (! $request instanceof WP_REST_Request) {
            return;
        }
        $posted = $request->get_param(Orboni_WTE_Settings::REST_KEY);
        if (! is_array($posted)) {
            return;
        }
        $values = Orboni_WTE_Settings::all();
        $refused = [];
        foreach (self::shapes() as $name => [$pattern, $message]) {
            if (! array_key_exists($name, $posted) || ! is_scalar($posted[$name])) {
                continue;
            }
            $value = trim((string) $posted[$name], " \t\n\r\0\x0B");
            if ($value === Orboni_WTE_Settings::MASK) {
                continue;
            }
            if ($value === '') {
                unset($values[$name]);

                continue;
            }
            if (preg_match($pattern, $value) !== 1) {
                $refused[$name] = $message;

                continue;
            }
            $values[$name] = $value;
        }
        if (array_key_exists(Orboni_WTE_Settings::DEBUG, $posted)) {
            $values[Orboni_WTE_Settings::DEBUG] = $posted[Orboni_WTE_Settings::DEBUG] === true || $posted[Orboni_WTE_Settings::DEBUG] === 'yes' || $posted[Orboni_WTE_Settings::DEBUG] === '1' ? 'yes' : '';
        }
        if ($refused !== []) {
            if (is_object($instance) && method_exists($instance, 'set_bad_request')) {
                foreach ($refused as $name => $message) {
                    $instance->set_bad_request('invalid_param', $message, Orboni_WTE_Settings::REST_KEY.'.'.$name);
                }
            }

            return;
        }
        if (is_object($instance) && method_exists($instance, 'has_errors') && $instance->has_errors()) {
            return;
        }
        Orboni_WTE_Settings::save($values);
    }

    /**
     * The gateway's tab under WP Travel Engine → Settings → Payments: what
     * keeps crypto off the checkout now, the live and the test keys and
     * signing secrets, the webhook address and the debug log.
     *
     * @param  mixed  $tab
     * @return mixed
     */
    public static function tab($tab)
    {
        if (! is_array($tab)) {
            return $tab;
        }
        $tab['sub_tabs'] = isset($tab['sub_tabs']) && is_array($tab['sub_tabs']) ? $tab['sub_tabs'] : [];
        foreach ($tab['sub_tabs'] as $sub) {
            if (is_array($sub) && ($sub['id'] ?? '') === 'payment-orboni') {
                return $tab;
            }
        }

        $fields = [
            ['field_type' => 'DEBUG_MODE', 'name' => 'debug_mode'],
            [
                'field_type' => 'ALERT',
                'content' => esc_html__('Customers pay in crypto on Orboni\'s payment page, straight to your own wallets. Their bookings wait as Pending and hold their seats until the payment arrives, or until the payment page runs out unpaid. Switch Crypto (Orboni) on under Payments → General → Payment Gateways.', 'orboni-for-wp-travel-engine'),
                'status' => 'info',
            ],
        ];
        foreach (self::lines() as $line) {
            $fields[] = ['field_type' => 'ALERT', 'content' => esc_html($line), 'status' => 'warning'];
        }
        $fields = array_merge($fields, [
            ['field_type' => 'TITLE', 'title' => __('Live', 'orboni-for-wp-travel-engine')],
            [
                'divider' => true,
                'label' => __('Live Secret Key', 'orboni-for-wp-travel-engine'),
                'help' => __('Your live secret key (sk_live_…), from the Orboni dashboard under Developers.', 'orboni-for-wp-travel-engine'),
                'field_type' => 'PASSWORD',
                'name' => Orboni_WTE_Settings::REST_KEY.'.live_secret_key',
            ],
            [
                'divider' => true,
                'label' => __('Live Webhook Signing Secret', 'orboni-for-wp-travel-engine'),
                'help' => __('The signing secret (whsec_…) of your live webhook endpoint in the Orboni dashboard.', 'orboni-for-wp-travel-engine'),
                'field_type' => 'PASSWORD',
                'name' => Orboni_WTE_Settings::REST_KEY.'.live_webhook_secret',
            ],
            ['field_type' => 'TITLE', 'title' => __('Test', 'orboni-for-wp-travel-engine')],
            [
                'divider' => true,
                'label' => __('Test Secret Key', 'orboni-for-wp-travel-engine'),
                'help' => __('Your test secret key (sk_test_…): used while Debug Mode (Payments → General) is on.', 'orboni-for-wp-travel-engine'),
                'field_type' => 'PASSWORD',
                'name' => Orboni_WTE_Settings::REST_KEY.'.test_secret_key',
            ],
            [
                'divider' => true,
                'label' => __('Test Webhook Signing Secret', 'orboni-for-wp-travel-engine'),
                'help' => __('The signing secret (whsec_…) of your test webhook endpoint in the Orboni dashboard.', 'orboni-for-wp-travel-engine'),
                'field_type' => 'PASSWORD',
                'name' => Orboni_WTE_Settings::REST_KEY.'.test_webhook_secret',
            ],
            ['field_type' => 'TITLE', 'title' => __('Other Settings', 'orboni-for-wp-travel-engine')],
            [
                'divider' => true,
                'label' => __('Webhook URL', 'orboni-for-wp-travel-engine'),
                'help' => __('Add this address in the Orboni dashboard under Developers → Webhooks, once for live and once for test.', 'orboni-for-wp-travel-engine'),
                'field_type' => 'COPY_CODE',
                'readOnly' => true,
                'code' => Orboni_WTE_Webhook::url(),
            ],
            [
                'label' => __('Debug Log', 'orboni-for-wp-travel-engine'),
                'help' => __('Write requests and webhooks to the site\'s PHP error log.', 'orboni-for-wp-travel-engine'),
                'field_type' => 'SWITCH',
                'name' => Orboni_WTE_Settings::REST_KEY.'.'.Orboni_WTE_Settings::DEBUG,
            ],
        ]);
        $tab['sub_tabs'][] = [
            'title' => __('Crypto (Orboni)', 'orboni-for-wp-travel-engine'),
            'order' => 14,
            'id' => 'payment-orboni',
            'fields' => $fields,
        ];

        return $tab;
    }

    /** @return list<string> what keeps crypto from taking payments now */
    public static function lines()
    {
        $lines = [];
        $mode = Orboni_WTE_Settings::mode();
        $currency = Orboni_WTE_Settings::currency();
        if ($mode === 'test') {
            $lines[] = __('Debug Mode (Payments → General) is on: new bookings use the test key, and their payment pages are Orboni test pages.', 'orboni-for-wp-travel-engine');
        }
        if (Orboni_WTE_Settings::secret_key($mode) === '') {
            $lines[] = $mode === 'test'
                ? __('No test secret key is saved: crypto is not offered while Debug Mode is on.', 'orboni-for-wp-travel-engine')
                : __('No live secret key is saved: crypto is not offered while Debug Mode is off.', 'orboni-for-wp-travel-engine');
        }
        if (! Orboni_WTE_Settings::supports_currency($currency)) {
            $lines[] = sprintf(
                /* translators: %s: currency code */
                __('Orboni does not take payments in %s, WP Travel Engine\'s Payment Currency (Settings → Currency): crypto is not offered.', 'orboni-for-wp-travel-engine'),
                $currency
            );
        }
        if (Orboni_WTE_Settings::webhook_secret($mode) === '') {
            $lines[] = __('No webhook signing secret of this mode is saved: payments are recorded by the plugin\'s own checks, minutes later, instead of at once.', 'orboni-for-wp-travel-engine');
        }
        if (! Orboni_WTE_Settings::enabled()) {
            $lines[] = __('Crypto (Orboni) is switched off under Payments → General → Payment Gateways.', 'orboni-for-wp-travel-engine');
        }

        return $lines;
    }

    /**
     * The crypto box on a booking's screen, for a booking with a crypto
     * payment.
     *
     * @param  mixed  $post
     */
    public static function meta_box($post)
    {
        if (! $post instanceof WP_Post) {
            return;
        }
        $ours = array_values(array_filter(Orboni_WTE_Payments::payment_ids($post->ID), static function ($id) {
            return Orboni_WTE_Payments::meta($id, Orboni_WTE_Payments::META_MODE) !== '';
        }));
        if ($ours === []) {
            return;
        }
        add_meta_box('orboni-wte-payment', __('Crypto payment (Orboni)', 'orboni-for-wp-travel-engine'), [self::class, 'box'], 'booking', 'side', 'default', ['payments' => $ours]);
    }

    /**
     * What was paid, the payment's pages and its notes, and "View in Orboni".
     *
     * @param  mixed  $post
     * @param  mixed  $box
     */
    public static function box($post, $box = [])
    {
        $payments = is_array($box) && isset($box['args']['payments']) ? (array) $box['args']['payments'] : [];
        foreach ($payments as $payment_id) {
            $payment_id = (int) $payment_id;
            $summary = json_decode(Orboni_WTE_Payments::meta($payment_id, Orboni_WTE_Payments::META_PAID), true);
            $states = Orboni_WTE_Payments::states($payment_id); ?>
			<div class="orboni-wte-box">
				<p><strong><?php echo esc_html(sprintf(
				    /* translators: %d: the payment's number */
				    __('Payment #%d', 'orboni-for-wp-travel-engine'),
				    $payment_id
				)); ?></strong><br>
				<?php
				echo esc_html(sprintf(
				    /* translators: 1: "live" or "test", 2: what is due, with its currency */
				    __('Mode: %1$s. Due from crypto now: %2$s.', 'orboni-for-wp-travel-engine'),
				    Orboni_WTE_Payments::mode($payment_id),
				    Orboni_WTE_Settings::format_minor(Orboni_WTE_Payments::due_minor($payment_id), Orboni_WTE_Payments::currency($payment_id))
				));
            if (is_array($summary) && isset($summary['amount'], $summary['coin'])) {
                echo '<br>'.esc_html(sprintf(
                    /* translators: 1: coin amount, 2: coin, 3: network, 4: what it counted for */
                    __('Paid: %1$s %2$s on %3$s (%4$s).', 'orboni-for-wp-travel-engine'),
                    (string) $summary['amount'],
                    (string) $summary['coin'],
                    (string) ($summary['network'] ?? ''),
                    (string) ($summary['received'] ?? '')
                ));
            } ?>
				</p>
				<ul>
					<?php foreach (array_reverse(Orboni_WTE_Payments::sessions($payment_id)) as $session) { ?>
						<li><code><?php echo esc_html($session); ?></code> <?php echo esc_html((string) ($states[$session] ?? '')); ?></li>
					<?php } ?>
				</ul>
				<?php if (Orboni_WTE_Payments::notes($payment_id) !== []) { ?>
					<ul class="orboni-wte-notes">
						<?php foreach (array_reverse(Orboni_WTE_Payments::notes($payment_id)) as $note) { ?>
							<li><small><?php echo esc_html(wp_date((string) get_option('date_format').' '.(string) get_option('time_format'), (int) $note[0])); ?></small><br><?php echo esc_html($note[1]); ?></li>
						<?php } ?>
					</ul>
				<?php } ?>
			</div>
			<?php
        } ?>
		<p><a href="<?php echo esc_url(Orboni_WTE_Settings::dashboard_url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View in Orboni', 'orboni-for-wp-travel-engine'); ?></a></p>
		<?php
    }
}
