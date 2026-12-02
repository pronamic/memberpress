<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprTaxJarIntegration
{
    /**
     * TaxJar API key.
     *
     * @var string
     */
    public static $api_key;

    /**
     * TaxJar API endpoint base URL.
     *
     * @var string
     */
    public static $endpoint_base;

    /**
     * Whether TaxJar integration is enabled.
     *
     * @var boolean
     */
    public static $tax_taxjar_enabled;

    /**
     * Whether sandbox mode is enabled.
     *
     * @var boolean
     */
    public static $sandbox_enabled;

    /**
     * Whether tax calculation is enabled.
     *
     * @var boolean
     */
    public static $calculate_taxes;

    /**
     * Constructor for the Integration class.
     */
    public function __construct()
    {

        add_action('mepr_tax_rate_options', [$this, 'options']);
        add_action('mepr_process_options', [$this, 'store_options']);

        self::$sandbox_enabled = (bool) get_option('mepr_tax_taxjar_enable_sandbox');
        self::$endpoint_base   = self::$sandbox_enabled ? 'https://api.sandbox.taxjar.com/v2/' : 'https://api.taxjar.com/v2/';

        $livemode      = self::$sandbox_enabled ? 'sandbox' : 'live';
        self::$api_key = sanitize_text_field(get_option("mepr_tax_taxjar_api_key_{$livemode}"));

        self::$calculate_taxes    = get_option('mepr_calculate_taxes');
        self::$tax_taxjar_enabled = get_option('mepr_tax_taxjar_enabled');

        // Filter for tax calculation.
        if (self::$calculate_taxes && self::$tax_taxjar_enabled && self::$api_key) {
            add_filter('mepr_found_tax_rate', [$this,'find_rate'], 10, 6);
        }

        // Push order/refund data when TaxJar is enabled.
        if (self::$tax_taxjar_enabled && self::$api_key) {
            add_action('mepr_event_transaction_completed', [$this, 'send_order']);
            add_action('mepr_event_transaction_refunded', [$this, 'send_refund']);
            // Cart partials skip transaction-refunded; report via the cart-specific event.
            add_action('mepr_cart_order_refunded', [$this, 'send_cart_order_refund'], 10, 4);
        }

        // Admin notice when business state is not 2-character code.
        if (self::$calculate_taxes && self::$tax_taxjar_enabled && 2 !== strlen(get_option('mepr_biz_state'))) {
            add_action('mepr_before_options_form', [$this, 'edit_business_state_notice']);
        }
    }

    /**
     * Sends a POST request to TaxJar API at the given endpoint (considers whether sandbox is enabled)
     * For available endpoints, see https://developers.taxjar.com/api/reference/
     *
     * @param string $endpoint API endpoint.
     * @param array  $args     Request args.
     *
     * @return mixed  Response from API if successful, or WP_Error
     */
    public static function request($endpoint, $args)
    {

        $response = wp_remote_post(self::$endpoint_base . $endpoint, [
            'headers' => [
                'Authorization' => 'Bearer ' . self::$api_key,
                'Content-Type'  => 'application/json',
                'x-api-version' => '2022-01-24',
            ],
            'body'    => json_encode($args),
        ]);

        // Log any error.
        if (is_wp_error($response)) {
            MeprUtils::debug_log('', [$response]);
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        // Alert admin about bad requests related to from_* parameters.
        if (isset($body['status']) && 400 === $body['status'] && false !== strpos($body['detail'], 'from_')) {
            $message  = __('The TaxJar API returned the following error after a recent request: ', 'memberpress');
            $message .= sprintf('<pre>%s</pre>', $body['detail']);
            $message .= __('Please resolve the issue to continue using the TaxJar API successfully, or contact MemberPress for support.', 'memberpress');
            MeprUtils::wp_mail_to_admin(
                __('TaxJar API Error: Bad Request', 'memberpress'),
                $message,
                [
                    'Content-type: text/html',
                ]
            );
        }

        return $response;
    }

    /**
     * Edits the business state notice.
     *
     * @return void
     */
    public function edit_business_state_notice()
    {
        /*
         * The notice prints mid-body, so the handler is queued for the footer
         * where WordPress prints it after this markup is already in place.
         */
        wp_enqueue_script('mepr-taxjar-notice', MEPR_JS_URL . '/admin_taxjar_notice.js', ['jquery'], MEPR_VERSION, true);

        ?>
    <div class="notice notice-warning">
      <p>
        <?php
          printf(
            // Translators: %1$s: open link tag, %2$s: close link tag.
              esc_html__('You must use a valid 2-character state code as your %1$sBusiness Address%2$s state field for TaxJar to work properly.', 'memberpress'),
              '<a id="mp-taxjar-update-state" href="' . esc_url(admin_url('admin.php?page=memberpress-options#mepr-info')) . '">',
              '</a>'
          );
        ?>
      </p>
    </div>

        <?php
    }

    /**
     * Render the options on the MP settings page (Taxes section)
     *
     * @return void
     */
    public function options()
    {
        $tax_taxjar_enabled = !empty($_POST['mepr_tax_taxjar_enabled']) ? true : get_option('mepr_tax_taxjar_enabled'); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- re-displays a value submitted through the nonce-verified options form.
        MeprView::render('/admin/taxes/taxjar_options', get_defined_vars());
    }

    /**
     * Save the settings to the database
     *
     * @return void
     */
    public function store_options()
    {
        check_admin_referer('mepr_update_options', 'mepr_options_nonce');

        update_option('mepr_tax_taxjar_enabled', isset($_POST['mepr_tax_taxjar_enabled']));
        update_option('mepr_tax_taxjar_api_key_live', isset($_POST['mepr_tax_taxjar_api_key_live']) ? sanitize_text_field(wp_unslash($_POST['mepr_tax_taxjar_api_key_live'])) : '');
        update_option('mepr_tax_taxjar_api_key_sandbox', isset($_POST['mepr_tax_taxjar_api_key_sandbox']) ? sanitize_text_field(wp_unslash($_POST['mepr_tax_taxjar_api_key_sandbox'])) : '');
        update_option('mepr_tax_taxjar_enable_sandbox', isset($_POST['mepr_tax_taxjar_enable_sandbox']) ? 1 : '');
    }

    /**
     * Determine the tax rate for the customer.
     *
     * @param  object $tax_rate The current tax rate object.
     * @param  string $country  The customer's country.
     * @param  string $state    The customer's state.
     * @param  string $postcode The customer's postal code.
     * @param  string $city     The customer's city.
     * @param  string $street   The customer's street address.
     * @return object The updated tax rate object.
     */
    public function find_rate($tax_rate, $country, $state, $postcode, $city, $street)
    {

        // Zero out tax if user provided a valid VAT.
        $posted = wp_unslash($_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only calculation input, the checkout request handler owns the nonce check.
        if (!empty($posted['mepr_vat_number'])) {
            $vat_ctrl = new MeprVatTaxCtrl();
            if ($vat_ctrl->vat_number_is_valid(sanitize_text_field($posted['mepr_vat_number']), sanitize_text_field($posted['mepr-address-country'] ?? ''))) {
                $tax_rate->tax_rate = 0;
                return $tax_rate;
            }
        }

        // For available and required parameters, see https://developers.taxjar.com/api/reference/?shell#post-calculate-sales-tax-for-an-order.
        $args = MeprHooks::apply_filters('mepr_taxjar_api_find_rate_args', [
            'to_country'   => sanitize_text_field($country),
            'to_state'     => sanitize_text_field($state),
            'to_city'      => sanitize_text_field($city),
            'to_street'    => sanitize_text_field($street),
            'to_zip'       => sanitize_text_field($postcode),
            'from_country' => sanitize_text_field(get_option('mepr_biz_country')),
            'from_zip'     => sanitize_text_field(get_option('mepr_biz_postcode')),
            'from_state'   => sanitize_text_field(get_option('mepr_biz_state')), // This has to be two-letter ISO state code.
            'from_city'    => sanitize_text_field(get_option('mepr_biz_city')),
            'from_street'  => sanitize_text_field(get_option('mepr_biz_address1')),
            'shipping'     => 0.00,
            'amount'       => 1.00,
        ], $tax_rate);

        // Hit the TaxJar API taxes endpoint for fetching the tax rate.
        $response = self::request('taxes', $args);

        if (! is_wp_error($response)) {
            $response_body = json_decode(wp_remote_retrieve_body($response), true);

            // Check for bad requests.
            if (isset($response_body['error'])) {
                MeprUtils::debug_log('', [$response_body]);
                return $tax_rate;
            }

            // Get the rate.
            if (isset($response_body['tax']['rate'])) {
                $tax_rate->tax_rate = $response_body['tax']['rate'] * 100; // MP expects a percent.
                $tax_rate->tax_desc = __('tax', 'memberpress');
            }
        }

        return $tax_rate;
    }

    /**
     * Send purchase data to TaxJar.
     *
     * @param  object $event The event object containing transaction data.
     * @return void
     */
    public function send_order($event)
    {

        $transaction = $event->get_data();
        $user        = $transaction->user();
        $should_send = isset($transaction->tax_amount) && $transaction->tax_amount > 0.00;

        // Only push to TaxJar if transaction has tax.
        if (MeprHooks::apply_filters('mepr_taxjar_should_send_txn', $should_send, $event)) {
            // For available and required parameters, see https://developers.taxjar.com/api/reference/#post-create-an-order-transaction.
            $args = MeprHooks::apply_filters('mepr_taxjar_api_create_order_args', [
                'to_country'       => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-country', true)),
                'to_state'         => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-state', true)),
                'to_city'          => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-city', true)),
                'to_street'        => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-one', true)),
                'to_zip'           => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-zip', true)),
                'from_country'     => sanitize_text_field(get_option('mepr_biz_country')),
                'from_zip'         => sanitize_text_field(get_option('mepr_biz_postcode')),
                'from_state'       => sanitize_text_field(get_option('mepr_biz_state')), // This has to be two-letter ISO state code.
                'from_city'        => sanitize_text_field(get_option('mepr_biz_city')),
                'from_street'      => sanitize_text_field(get_option('mepr_biz_address1')),
                'shipping'         => 0.00,
                'amount'           => MeprUtils::format_float($transaction->amount, 2),
                'sales_tax'        => MeprUtils::format_float($transaction->tax_amount, 3),
                'transaction_id'   => $transaction->trans_num,
                'transaction_date' => $transaction->created_at,
            ], $transaction);

            // Send request.
            $response = self::request('transactions/orders', $args);

            if (! is_wp_error($response)) {
                  $response_body = json_decode(wp_remote_retrieve_body($response), true);

                  // Check for bad requests.
                if (isset($response_body['error'])) {
                    MeprUtils::debug_log('', [$response_body]);
                    return;
                }

                  // $response_body['order]
                  // Order created
            }
        }
    }

    /**
     * Send refund data to TaxJar.
     *
     * @param  object $event The event object containing transaction data.
     * @return void
     */
    public function send_refund($event)
    {

        $transaction = $event->get_data();
        $user        = $transaction->user();
        $should_send = isset($transaction->tax_amount) && $transaction->tax_amount > 0.00;

        // Only push to TaxJar if transaction has tax.
        if (MeprHooks::apply_filters('mepr_taxjar_should_refund_txn', $should_send, $event)) {
            // For available and required parameters, see https://developers.taxjar.com/api/reference/#post-create-a-refund-transaction.
            $args = MeprHooks::apply_filters('mepr_taxjar_api_create_refund_args', [
                'to_country'               => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-country', true)),
                'to_state'                 => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-state', true)),
                'to_city'                  => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-city', true)),
                'to_street'                => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-one', true)),
                'to_zip'                   => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-zip', true)),
                'from_country'             => sanitize_text_field(get_option('mepr_biz_country')),
                'from_zip'                 => sanitize_text_field(get_option('mepr_biz_postcode')),
                'from_state'               => sanitize_text_field(get_option('mepr_biz_state')),
                'from_city'                => sanitize_text_field(get_option('mepr_biz_city')),
                'from_street'              => sanitize_text_field(get_option('mepr_biz_address1')),
                'shipping'                 => 0.00,
                'amount'                   => MeprUtils::format_float($transaction->amount, 2),
                'sales_tax'                => MeprUtils::format_float($transaction->tax_amount, 3),
                'transaction_id'           => $transaction->trans_num,
                'transaction_reference_id' => $transaction->trans_num,
                'transaction_date'         => $transaction->created_at,
            ], $transaction);

            // Send request.
            $response = self::request('transactions/refunds', $args);

            if (! is_wp_error($response)) {
                $response_body = json_decode(wp_remote_retrieve_body($response), true);

                // Check for bad requests.
                if (isset($response_body['error'])) {
                    MeprUtils::debug_log('', [$response_body]);
                    return;
                }

                // $response_body['refund]
                // Refund created
            }
        }
    }

    /**
     * Report a cart partial refund to TaxJar.
     *
     * Full / per-line-full refunds already fire transaction-refunded → send_refund().
     * Partials only fire mepr_cart_order_refunded (parity with Stripe Tax cart handler).
     *
     * @param MeprOrder         $order         The cart order.
     * @param float             $refund_amount Refund total including tax.
     * @param float             $refund_tax    Tax portion of the refund.
     * @param MeprTransaction[] $refunded_txns Affected line txn(s); empty = order-level lump.
     */
    public function send_cart_order_refund($order, $refund_amount, $refund_tax = 0.0, $refunded_txns = [])
    {
        if (!($order instanceof MeprOrder)) {
            return;
        }

        $refund_amount = (float) $refund_amount;
        $refund_tax    = (float) $refund_tax;

        if ($refund_amount <= 0.0) {
            return;
        }

        // Same gate as send_refund: only push when there is tax to report.
        $should_send = $refund_tax > 0.00;
        if (!MeprHooks::apply_filters('mepr_taxjar_should_refund_cart_order', $should_send, $order, $refund_amount, $refund_tax, $refunded_txns)) {
            return;
        }

        $txn = null;
        if (is_array($refunded_txns)) {
            foreach ($refunded_txns as $candidate) {
                if ($candidate instanceof MeprTransaction) {
                    $txn = $candidate;
                    break;
                }
            }
        }

        if (!$txn instanceof MeprTransaction) {
            $txns = MeprTransaction::get_all_by_order_id($order->id);
            $txn  = !empty($txns) ? $txns[0] : null;
        }

        if (!$txn instanceof MeprTransaction) {
            return;
        }

        $user             = $txn->user();
        $amount_excl_tax  = max(0.0, $refund_amount - $refund_tax);
        $reference_id     = !empty($txn->trans_num) ? (string) $txn->trans_num : ('order-' . (int) $order->id);
        $refund_txn_id    = $reference_id . '-partial-' . uniqid('', false);

        $args = MeprHooks::apply_filters('mepr_taxjar_api_create_cart_refund_args', [
            'to_country'               => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-country', true)),
            'to_state'                 => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-state', true)),
            'to_city'                  => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-city', true)),
            'to_street'                => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-one', true)),
            'to_zip'                   => sanitize_text_field(get_user_meta($user->ID, 'mepr-address-zip', true)),
            'from_country'             => sanitize_text_field(get_option('mepr_biz_country')),
            'from_zip'                 => sanitize_text_field(get_option('mepr_biz_postcode')),
            'from_state'               => sanitize_text_field(get_option('mepr_biz_state')),
            'from_city'                => sanitize_text_field(get_option('mepr_biz_city')),
            'from_street'              => sanitize_text_field(get_option('mepr_biz_address1')),
            'shipping'                 => 0.00,
            'amount'                   => MeprUtils::format_float($amount_excl_tax, 2),
            'sales_tax'                => MeprUtils::format_float($refund_tax, 3),
            'transaction_id'           => $refund_txn_id,
            'transaction_reference_id' => $reference_id,
            'transaction_date'         => MeprUtils::db_now(),
        ], $order, $txn, $refund_amount, $refund_tax);

        $response = self::request('transactions/refunds', $args);

        if (!is_wp_error($response)) {
            $response_body = json_decode(wp_remote_retrieve_body($response), true);

            if (isset($response_body['error'])) {
                MeprUtils::debug_log('', [$response_body]);
            }
        }
    }
}

new MeprTaxJarIntegration();
