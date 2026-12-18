<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

require_once(MEPR_GATEWAYS_PATH . '/authorizenet/client.php');

use MemberPress\GroundLevel\Support\Time;

class MeprAuthorizeProfileGateway extends MeprBaseRealGateway
{
    /**
     * Gateway identifier key
     *
     * @var string
     */
    public $key;

    /**
     * The HTTP client for Authorize.net profile gateway
     *
     * @var MeprArtificialAuthorizeNetProfileHttpClient
     */
    protected $client = null;

    /**
     * Used in the view to identify the gateway
     */
    public function __construct()
    {
        $this->name         = 'Authorize.net Profile';
        $this->key          = 'authorizeprofile';
        $this->has_spc_form = true;
        $this->set_defaults();

        $this->capabilities = [
            'process-credit-cards',
            'process-payments',
            'process-refunds',
            'create-subscriptions',
            'cancel-subscriptions',
            'update-subscriptions',
            'send-cc-expirations',
            'order-bumps',
            'multiple-subscriptions',
            'subscription-trial-payment',
        ];

        // Setup the notification actions for this gateway.
        $this->notifiers     = [
            'whk' => 'webhook_listener',
        ];
        $this->message_pages = [];
    }

    /**
     * Load the settings
     *
     * @param array $settings The settings.
     *
     * @return void
     */
    public function load($settings)
    {
        $this->settings = (object) $settings;
        $this->set_defaults();
    }

    /**
     * Set the defaults
     *
     * @return void
     */
    public function set_defaults()
    {
        if (!isset($this->settings)) {
            $this->settings = [];
        }

        $this->settings = (object) array_merge(
            [
                'gateway'         => get_class($this),
                'id'              => $this->generate_id(),
                'label'           => '',
                'use_label'       => true,
                'icon'            => MEPR_IMAGES_URL . '/checkout/cards.png',
                'use_icon'        => true,
                'desc'            => __('Pay with your credit card via Authorize.net', 'memberpress'),
                'use_desc'        => true,
                'login_name'      => '',
                'transaction_key' => '',
                'signature_key'   => '',
                'public_key'      => '',
                'force_ssl'       => false,
                'debug'           => false,
                'test_mode'       => false,
                'aimUrl'          => '',
                'arbUrl'          => '',
            ],
            (array) $this->settings
        );

        $this->id        = $this->settings->id;
        $this->label     = $this->settings->label;
        $this->use_label = $this->settings->use_label;
        $this->icon      = $this->settings->icon;
        $this->use_icon  = $this->settings->use_icon;
        $this->desc      = $this->settings->desc;
        $this->use_desc  = $this->settings->use_desc;
        // $this->recurrence_type = $this->settings->recurrence_type;
        if ($this->is_test_mode()) {
            $this->settings->aimUrl = 'https://test.authorize.net/gateway/transact.dll';
            $this->settings->arbUrl = 'https://apitest.authorize.net/xml/v1/request.api';
        } else {
            $this->settings->aimUrl = 'https://secure2.authorize.net/gateway/transact.dll';
            $this->settings->arbUrl = 'https://api2.authorize.net/xml/v1/request.api';
        }

        // An attempt to correct people who paste in spaces along with their credentials.
        $this->settings->login_name      = trim($this->settings->login_name);
        $this->settings->transaction_key = trim($this->settings->transaction_key);
        $this->settings->signature_key   = trim($this->settings->signature_key);
        $this->settings->public_key      = trim($this->settings->public_key);
    }

    /**
     * Webhook listener. Responds to select Auth.net webhook notifications.
     *
     * @throws MeprGatewayLockedException When the record is locked by another request.
     */
    public function webhook_listener()
    {
        $this->email_status(
            'Webhook Just Came In (' . sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) . "):\n" . MeprUtils::object_to_string($_REQUEST, true) . "\n",
            $this->settings->debug
        );
        require_once(__DIR__ . '/MeprAuthorizeWebhooks.php');
        $webhook_handler = new MeprAuthorizeWebhooks($this->settings, $this->getHttpClient());
        try {
            $webhook_handler->process_webhook();
        } catch (MeprGatewayLockedException $e) {
            // The notifier route answers 503 so Authorize.net retries.
            throw $e;
        } catch (Exception $e) {
            MeprUtils::debug_log('MeprAuthorizeGateway Webhook Error: ' . $e->getMessage());
        }
    }

    /**
     * Displays the form for the given payment gateway on the MemberPress Options page
     */
    public function display_options_form()
    {
        $mepr_options = MeprOptions::fetch();

        $login_name    = trim($this->settings->login_name);
        $txn_key       = trim($this->settings->transaction_key);
        $signature_key = trim($this->settings->signature_key);
        $public_key    = trim($this->settings->public_key);
        $test_mode     = ($this->settings->test_mode === 'on' or $this->settings->test_mode === true);
        $debug         = ($this->settings->debug === 'on' or $this->settings->debug === true);
        ?>
        <table>
            <tr>
                <td><?php esc_html_e('API Login ID*:', 'memberpress'); ?></td>
                <td><input type="text" class="mepr-auto-trim"
                           name="<?php echo esc_attr($mepr_options->integrations_str); ?>[<?php echo esc_attr($this->id); ?>][login_name]"
                           value="<?php echo esc_attr($login_name); ?>" /></td>
            </tr>
            <tr>
                <td><?php esc_html_e('Transaction Key*:', 'memberpress'); ?></td>
                <td><input type="text" class="mepr-auto-trim"
                           name="<?php echo esc_attr($mepr_options->integrations_str); ?>[<?php echo esc_attr($this->id); ?>][transaction_key]"
                           value="<?php echo esc_attr($txn_key); ?>" /></td>
            </tr>
            <tr>
                <td><?php esc_html_e('Signature Key*:', 'memberpress'); ?></td>
                <td><input type="text" class="mepr-auto-trim"
                           name="<?php echo esc_attr($mepr_options->integrations_str); ?>[<?php echo esc_attr($this->id); ?>][signature_key]"
                           value="<?php echo esc_attr($signature_key); ?>" /></td>
            </tr>
            <tr>
                <td><?php esc_html_e('Public Key*:', 'memberpress'); ?></td>
                <td><input type="text" class="mepr-auto-trim"
                           name="<?php echo esc_attr($mepr_options->integrations_str); ?>[<?php echo esc_attr($this->id); ?>][public_key]"
                           value="<?php echo esc_attr($public_key); ?>" /></td>
            </tr>
            <tr>
                <td colspan="2"><input type="checkbox"
                                       name="<?php echo esc_attr($mepr_options->integrations_str); ?>[<?php echo esc_attr($this->id); ?>][test_mode]"<?php checked($test_mode); ?> />&nbsp;<?php esc_html_e('Use Authorize.net Sandbox', 'memberpress'); ?>
                </td>
            </tr>
            <tr>
                <td><?php esc_html_e('Webhook URL:', 'memberpress'); ?></td>
                <td>
                    <?php MeprAppHelper::clipboard_input($this->notify_url('whk')); ?>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * Get the public key
     *
     * @return string The public key
     */
    private function get_public_key()
    {
        if (empty($this->settings->public_key)) {
            return '5FcB6WrfHGS76gHW3v7btBCE3HuuBuke9Pj96Ztfn5R32G5ep42vne7MCWZtAucY';
        }

        return $this->settings->public_key;
    }

    /**
     * Process the payment form
     *
     * @param MeprTransaction $transaction The transaction.
     *
     * @return void
     * @throws Exception When submit-stage pricing fails (the attempt aborts).
     */
    public function process_payment_form($transaction)
    {
        $this->process_signup_form($transaction);
    }

    /**
     * Record the payment
     *
     * @return void
     */
    public function record_payment()
    {
        // TODO: Implement record_payment() method.
    }

    /**
     * Process the refund
     *
     * @param MeprTransaction $txn The transaction.
     *
     * @return void
     */
    public function process_refund(MeprTransaction $txn)
    {
        $this->getHttpClient()->refund_transaction($txn);
    }

    /**
     * Record the refund
     *
     * @return void
     */
    public function record_refund()
    {
        // TODO: Implement record_refund() method.
    }

    /**
     * Record the subscription payment
     *
     * @return void
     */
    public function record_subscription_payment()
    {
        // TODO: Implement record_subscription_payment() method.
    }

    /**
     * Record the payment failure
     *
     * @return void
     */
    public function record_payment_failure()
    {
        // TODO: Implement record_payment_failure() method.
    }

    /**
     * Process the trial payment
     *
     * @param MeprTransaction $transaction The transaction.
     *
     * @return void
     */
    public function process_trial_payment($transaction)
    {
        // TODO: Implement process_trial_payment() method.
    }

    /**
     * Record the trial payment
     *
     * @param MeprTransaction $transaction The transaction.
     *
     * @return void
     */
    public function record_trial_payment($transaction)
    {
        // TODO: Implement record_trial_payment() method.
    }

    /**
     * Process the create subscription
     *
     * @param MeprTransaction $transaction The transaction.
     *
     * @return void
     * @throws Exception When submit-stage pricing fails (the attempt aborts).
     */
    public function process_create_subscription($transaction)
    {
        $this->process_signup_form($transaction);
    }

    /**
     * Record the create subscription
     *
     * @return void
     */
    public function record_create_subscription()
    {
        // TODO: Implement record_create_subscription() method.
    }

    /**
     * Record the update subscription
     *
     * @return void
     */
    public function record_update_subscription()
    {
        // TODO: Implement record_update_subscription() method.
    }

    /**
     * Process the cancel subscription
     *
     * @param integer $subscription_id The subscription ID.
     *
     * @return void
     * @throws MeprGatewayException When the subscription does not exist.
     * @throws MeprException        When the gateway refuses to cancel the schedule.
     *
     * phpcs:ignore Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
     */
    public function process_cancel_subscription($subscription_id)
    {
        $sub = new MeprSubscription($subscription_id);

        if (!($sub->id > 0)) {
            throw new MeprGatewayException(wp_kses(__('Subscription not found', 'memberpress'), []));
        }

        // A subscription can reach here with no schedule at the gateway, so the
        // cancellation is recorded locally, and the gateway is left alone. Asked
        // to cancel a schedule it does not have, the gateway answers with an
        // error, which would leave the subscription active.
        if ($sub->has_gateway_subscr_id()) {
            $cancelled = $this->getHttpClient()->cancel_subscription($sub->subscr_id);

            if (!$cancelled) {
                return;
            }
        }

        $_REQUEST['subscr_id'] = $sub->subscr_id;

        $this->record_cancel_subscription();
    }

    /**
     * Record the cancel subscription
     *
     * @return mixed
     */
    public function record_cancel_subscription()
    {
        $recurring_payment_id = sanitize_text_field(wp_unslash($_REQUEST['recurring_payment_id'] ?? ''));
        $subscr_id            = isset($_REQUEST['subscr_id']) ? sanitize_text_field(wp_unslash($_REQUEST['subscr_id'])) : $recurring_payment_id;
        $sub                  = MeprSubscription::get_one_by_subscr_id($subscr_id);

        if (!$sub) {
            return false;
        }

        /*
         * Wait briefly for the lock so the common case records now, and check the status again
         * inside it so a racing request records the cancellation once. A lock still held after the
         * wait answers 503, and Authorize.net sends the event again.
         */
        return MeprGatewayActionService::synchronized(
            MeprGatewayActionService::subscription_locks((int) $sub->id),
            function () use ($sub) {
                $sub = new MeprSubscription($sub->id);

                // Seriously ... if sub was already cancelled what are we doing here?
                if ($sub->status === MeprSubscription::$cancelled_str) {
                    return $sub;
                }

                $sub->status = MeprSubscription::$cancelled_str;
                $sub->store();

                if (isset($_REQUEST['expire'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                    $sub->limit_reached_actions();
                }

                if (!isset($_REQUEST['silent']) || (bool) $_REQUEST['silent'] === false) {
                    MeprUtils::send_cancelled_sub_notices($sub);
                }

                return $sub;
            },
            MeprGatewayActionService::WEBHOOK_LOCK_WAIT
        );
    }

    /**
     * Get the HTTP client
     *
     * @return MeprArtificialAuthorizeNetProfileHttpClient The HTTP client
     */
    protected function getHttpClient()
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $this->client = new MeprArtificialAuthorizeNetProfileHttpClient(
            $this->is_test_mode(),
            $this->settings->arbUrl,
            $this->id,
            $this->settings->login_name,
            $this->settings->transaction_key
        );

        return $this->client;
    }

    /**
     * Resolve the CIM customer and the one card the checkout will use, as
     * `{ customerProfileId, customerPaymentProfileId }`.
     *
     * This is the only place that knows which card the buyer just submitted,
     * so the card is resolved here once and then used by both the capture and
     * the schedules. That is what keeps a schedule on the same card the
     * capture charged.
     *
     * The card comes from the Accept.js nonce every time: a stored card is
     * never selected from the customer's profile, because
     * `getCustomerProfile` states no ordering for the cards it returns and
     * marks only the default one, so any selection among them would be a
     * guess at which card the buyer meant. When the nonce yields no payment
     * profile, the signup fails here rather than charging a card the buyer did
     * not choose.
     *
     * A new customer is built from the creation response's own ids, which are
     * immediately usable for charges; re-reading a just-created profile races
     * Authorize.net's eventually consistent GET path.
     *
     * @param  MeprUser $usr             The purchasing user.
     * @param  string   $data_value      The Accept.js data value.
     * @param  string   $data_descriptor The Accept.js data descriptor.
     * @return array{customerProfileId:string,customerPaymentProfileId:string}
     * @throws MeprGatewayException When no payment profile can be resolved.
     */
    private function ensure_customer_profile(MeprUser $usr, string $data_value, string $data_descriptor): array
    {
        $client                = $this->getHttpClient();
        $authorizenet_customer = $client->get_customer_profile($usr->ID);

        if (is_array($authorizenet_customer)) {
            $payment_profile_id = $client->create_customer_payment_profile(
                $usr,
                $authorizenet_customer,
                $data_value,
                $data_descriptor
            );

            if (empty($payment_profile_id)) {
                throw new MeprGatewayException(wp_kses(__('Your card could not be saved, so the payment was not taken. Please check the card details and try again.', 'memberpress'), []));
            }

            return [
                'customerProfileId'        => (string) $authorizenet_customer['customerProfileId'],
                'customerPaymentProfileId' => $payment_profile_id,
            ];
        }

        $created            = $client->create_customer_profile($usr, $data_value, $data_descriptor);
        $payment_profile_id = $created['customerPaymentProfileIdList']['numericString'] ?? null;

        if (!isset($created['customerProfileId']) || !is_scalar($payment_profile_id) || (string) $payment_profile_id === '') {
            throw new MeprGatewayException(wp_kses(__('The payment profile could not be created.', 'memberpress'), []));
        }

        return [
            'customerProfileId'        => (string) $created['customerProfileId'],
            'customerPaymentProfileId' => (string) $payment_profile_id,
        ];
    }

    /**
     * Assert that Authorize.net can express this subscription's billing
     * period, before any money moves.
     *
     * ARB accepts a day-based interval of 7 through 365 and a month-based one
     * of 1 through 12, rejecting anything else with E00022 (measured against
     * the sandbox). A period the schedule cannot express must therefore stop
     * the signup while it is still free to stop: after the capture, a schedule
     * failure leaves the member paid up on a subscription that never renews.
     *
     * A subscription whose payment cycles are limited to the period settled at
     * checkout gets no schedule at all, so it has nothing to validate.
     *
     * @param  array $schedule A computed schedule.
     * @return void
     * @throws MeprGatewayException When ARB cannot express the billing period.
     */
    private function validate_schedule(array $schedule): void
    {
        if ($schedule['total_occurrences'] < 1) {
            return;
        }

        $length = (int) $schedule['length'];

        if ($schedule['unit'] === 'months') {
            $expressible = $length >= 1 && $length <= 12;
        } elseif ($schedule['unit'] === 'days') {
            $expressible = $length >= 7 && $length <= 365;
        } else {
            $expressible = false;
        }

        if (!$expressible) {
            throw new MeprGatewayException(wp_kses(__('This membership\'s billing period is not supported by this payment method. Please contact us.', 'memberpress'), []));
        }
    }

    /**
     * Compute the ARB schedule for a subscription whose first period is
     * settled at checkout.
     *
     * The schedule never bills the first period: it starts one trial (for
     * a trialing subscription) or one billing period out, and with a
     * payment-cycle limit, a non-trial subscription's occurrence count
     * drops by one, because the checkout capture consumed cycle one. Each
     * schedule carries its own invoice number, so identical pricing terms
     * in one order cannot collide in ARB duplicate detection.
     *
     * The base timestamp is passed in rather than read from the subscription,
     * because the subscription's own `created_at` is stamped again when it is
     * activated, after this runs. On a two-page checkout the stored value can
     * be from the earlier page, which would start the schedule before the
     * period the member is actually granted.
     *
     * @param  MeprSubscription $sub     The subscription.
     * @param  integer          $base_ts The instant the first period begins.
     * @return array<string,mixed> The schedule fields for the ARB request.
     */
    private function arb_schedule(MeprSubscription $sub, int $base_ts): array
    {
        if ($sub->period_type === 'weeks') {
            $length = $sub->period * 7;
            $unit   = 'days';
        } elseif ($sub->period_type === 'years') {
            $length = $sub->period * 365;
            $unit   = 'days';
        } else {
            $length = $sub->period;
            $unit   = $sub->period_type;
        }

        if ($sub->trial && $sub->trial_days > 0) {
            $start_ts = $base_ts + MeprUtils::days($sub->trial_days);
        } elseif ($sub->period_type === 'months') {
            $start_ts = $base_ts + MeprUtils::months((int) $sub->period, $base_ts);
        } elseif ($sub->period_type === 'years') {
            $start_ts = $base_ts + MeprUtils::years((int) $sub->period, $base_ts);
        } elseif ($sub->period_type === 'weeks') {
            $start_ts = $base_ts + MeprUtils::weeks((int) $sub->period);
        } else {
            $start_ts = $base_ts + MeprUtils::days((int) $sub->period);
        }

        if (empty($sub->limit_cycles)) {
            $total_occurrences = 9999;
        } elseif ($sub->trial && $sub->trial_days > 0) {
            $total_occurrences = (int) $sub->limit_cycles_num;
        } else {
            // The checkout capture consumed cycle one.
            $total_occurrences = (int) $sub->limit_cycles_num - 1;
        }

        return [
            'length'            => $length,
            'unit'              => $unit,
            'start_date'        => gmdate('Y-m-d', $start_ts),
            'total_occurrences' => $total_occurrences,
            'amount'            => MeprUtils::format_float((float) $sub->total),
            'invoice_number'    => (string) $sub->id,
        ];
    }

    /**
     * Record a checkout row the combined capture settled.
     *
     * Order rows carry synthetic ids, and the order alone carries the
     * gateway transaction number; a row outside an order keeps the
     * gateway id. A row needing no payment books through the free
     * gateway, which supplies its own number when no capture ran. A
     * recurring row books its confirmation row, and a charged first
     * period books a payment row carrying the row's own stamped figures.
     *
     * Both paid doors below are reached only for a row the capture paid
     * for, so the number they receive is always the gateway's own: the
     * capture takes the sum of every row's total, and a row reaches
     * `record_one_time_payment()` only when payment is required on a
     * one-time row, which means its own total is positive.
     *
     * @param  MeprTransaction       $txn       The stored row.
     * @param  MeprSubscription|null $sub       The row's subscription when recurring.
     * @param  MeprOrder|null        $order     The order, when the checkout has one.
     * @param  string|null           $trans_num The capture's transaction number, or null when nothing was captured.
     * @param  array|null            $card      The charged card, as `{ last4 }`, when money moved.
     * @return void
     */
    private function record_checkout_row(MeprTransaction $txn, ?MeprSubscription $sub, ?MeprOrder $order, ?string $trans_num, ?array $card): void
    {
        $row_trans_num = $order instanceof MeprOrder ? 'mi_' . $order->id . '_' . uniqid() : $trans_num;

        if (!$txn->is_payment_required()) {
            MeprTransaction::create_free_transaction($txn, false, $row_trans_num);

            return;
        }

        if ($txn->is_one_time_payment() || !($sub instanceof MeprSubscription)) {
            $this->record_one_time_payment($txn, $row_trans_num);

            return;
        }

        $amount_breakdown = $txn->amount_breakdown();

        $this->record_create_sub($sub);

        if ((float) $txn->total > 0) {
            $expires_at = null;

            if ($sub->trial && $sub->trial_days > 0) {
                $expires_at = MeprUtils::ts_to_mysql_date(time() + MeprUtils::days($sub->trial_days));
            }

            $this->record_sub_payment(
                $sub,
                (float) $txn->total,
                $row_trans_num,
                $card,
                $expires_at,
                $order instanceof MeprOrder ? $order->id : 0,
                $amount_breakdown
            );
        }
    }

    /**
     * Processes the signup form for a given transaction.
     *
     * One committing quote prices the whole order, and ONE capture takes
     * the sum of the stamped rows. Every recurring row's ARB schedule is
     * created after the money, starting one period (or one trial) out,
     * so no schedule ever bills the first period. A pricing failure or a
     * decline aborts before anything exists at Authorize.net; a schedule
     * failure after a successful capture is logged, and the paid rows
     * still record.
     *
     * @param MeprTransaction $txn The transaction object.
     *
     * @throws Exception When submit-stage pricing fails or the capture is declined (the attempt aborts).
     */
    public function process_signup_form($txn)
    {
        if (!isset($_POST['dataValue'])) {
            return;
        }

        $order_bump_product_ids = isset($_POST['mepr_order_bumps']) && is_array($_POST['mepr_order_bumps']) ? array_map('intval', $_POST['mepr_order_bumps']) : [];
        $order_bump_products    = MeprCheckoutCtrl::get_order_bump_products($txn->product_id, $order_bump_product_ids);
        $order_bumps            = $this->process_order($txn, $order_bump_products);

        $sub = $txn->subscription();

        // One fresh submit-stage quote prices the whole order before any
        // money moves: the capture below reads the stamped rows, and a
        // pricing failure propagates, so the attempt aborts before
        // anything is charged.
        (new MeprOrderQuoteBuilder())->price_order($txn, $sub instanceof MeprSubscription ? $sub : null, $order_bumps);

        $data_value      = sanitize_text_field(wp_unslash($_POST['dataValue']));
        $data_descriptor = sanitize_text_field(wp_unslash($_POST['dataDescriptor'] ?? ''));
        $cvc_code        = isset($_POST['cvc-code']) ? sanitize_text_field(wp_unslash($_POST['cvc-code'])) : null;

        $client                = $this->getHttpClient();
        $authorizenet_customer = $this->ensure_customer_profile($txn->user(), $data_value, $data_descriptor);

        // Pair every row with its own subscription instance, so the
        // schedule id set below is the instance the recording reads.
        $pairs       = [];
        $order_total = 0.00;

        // One instant begins every first period in this order, and every
        // schedule is measured from it.
        $now = Time::now();

        foreach (array_merge([$txn], $order_bumps) as $row) {
            $row_sub  = $row->subscription();
            $row_sub  = $row_sub instanceof MeprSubscription ? $row_sub : null;
            $schedule = null;

            // Each schedule is computed once here and checked before the
            // capture, so a billing period the gateway cannot express stops the
            // signup while stopping is still free.
            if ($row_sub instanceof MeprSubscription && $row->is_payment_required()) {
                $schedule = $this->arb_schedule($row_sub, $now);

                $this->validate_schedule($schedule);
            }

            $pairs[]      = [$row, $row_sub, $schedule];
            $order_total += (float) $row->total;
        }

        // The capture is the atomic decision: one transaction takes the
        // displayed total, so a decline aborts the whole order before
        // any schedule exists. The order alone carries the capture's
        // transaction number.
        $order     = $txn->order();
        $trans_num = null;
        $card      = null;

        if ($order_total > 0) {
            $capture   = $client->charge_customer($authorizenet_customer, $txn, $order_total, $cvc_code);
            $trans_num = $capture['trans_num'];
            $card      = $capture['card'];

            // The order is the only home of the capture's number, so it is
            // stored the moment the capture succeeds: the number survives a
            // failure anywhere in the schedule loop below, the admin UI can
            // always reconstitute it for the rows, and a webhook for this
            // capture can recognize it as already recorded.
            if ($order instanceof MeprOrder) {
                $order->trans_num = $trans_num;
                $order->store();
            }
        }

        // The schedules bill renewals only. After a successful capture, a
        // schedule failure is not a customer loss: the paid rows still
        // record below, and the affected subscription simply carries no
        // schedule and lapses when the period ends. With nothing captured,
        // the failure aborts the signup instead.
        foreach ($pairs as [$row, $row_sub, $schedule]) {
            if (!is_array($schedule) || $schedule['total_occurrences'] < 1) {
                continue;
            }

            try {
                $row_sub->subscr_id = $client->create_subscription_from_customer($authorizenet_customer, $row, $row_sub, $schedule);
            } catch (Exception $e) {
                if (!($order_total > 0)) {
                    throw $e;
                }

                // The captured period is granted below, and this subscription
                // simply carries no schedule: it never renews and lapses when
                // the period ends. It stays active while a subscription whose
                // single cycle is paid is cancelled at checkout, so an active
                // subscription holding a locally generated number is one whose
                // schedule failed.
                MeprUtils::debug_log("authorize-arb-create-failed: subscription $row_sub->id: " . $e->getMessage());
            }
        }

        foreach ($pairs as [$row, $row_sub]) {
            $this->record_checkout_row($row, $row_sub, $order instanceof MeprOrder ? $order : null, $trans_num, $card);

            // The hook announces a schedule that exists at the gateway, so it
            // carries the row that owns that schedule and fires once for each
            // of them, after the row is recorded.
            if ($row_sub instanceof MeprSubscription && $row_sub->has_gateway_subscr_id()) {
                MeprHooks::do_action('mepr_auth_net_subscription_initialized', $row);
            }
        }

        // Completing the order declares its processing pass done, which is
        // what fires the order-level tax filing.
        if ($order instanceof MeprOrder && !$order->is_complete()) {
            $order->status = MeprOrder::$complete_str;
            $order->store();
        }

        $product = $txn->product();

        $thank_you_page_args = [
            'membership'     => sanitize_title($product->post_title),
            'membership_id'  => $product->ID,
            'transaction_id' => $txn->id,
        ];

        if ($sub instanceof MeprSubscription) {
            $thank_you_page_args['subscription_id'] = $sub->id;
        }

        $thank_you_url = MeprOptions::fetch()->thankyou_page_url($thank_you_page_args);

        add_filter('mepr_signup_checkout_url', static fn() => $thank_you_url);

        if (isset($_POST['mepr_payment_method'])) {
            unset($_POST['mepr_payment_method']);
        }
    }

    /**
     * Display the payment page
     *
     * @param  MeprTransaction $txn The transaction.
     * @return string
     */
    public function display_payment_page($txn)
    {
        $payment_method      = $this;
        $public_key          = $this->get_public_key();
        $is_test             = $this->is_test_mode();
        $login_id            = $this->settings->login_name;
        $payment_form_action = 'mepr-authorize-net-payment-form';

        return MeprView::get_string('/checkout/MeprAuthorizeProfileGateway/payment_gateway_fields', get_defined_vars());
    }

    /**
     * Enqueue the payment form scripts
     *
     * @return void
     */
    public function enqueue_payment_form_scripts()
    {
        wp_enqueue_script(
            'mepr-authorizenet-form',
            MEPR_GATEWAYS_URL . '/authorizenet/form.js',
            ['mepr-checkout-js', 'jquery.payment'],
            MEPR_VERSION
        );
        wp_enqueue_style('mepr-authorizenet-form', MEPR_GATEWAYS_URL . '/authorizenet/form.css');
        wp_enqueue_style('cardjs-css', MEPR_GATEWAYS_URL . '/authorizenet/card-js.min.css');
        wp_enqueue_script('cardjs-js', MEPR_GATEWAYS_URL . '/authorizenet/card-js.min.js', ['jquery'], null, true);
    }

    /**
     * Display the payment form
     *
     * @param  float    $amount         The amount.
     * @param  MeprUser $user           The user.
     * @param  integer  $product_id     The product ID.
     * @param  integer  $transaction_id The transaction ID.
     * @return void
     */
    public function display_payment_form($amount, $user, $product_id, $transaction_id)
    {
        $payment_method         = $this;
        $is_test                = $this->is_test_mode();
        $public_key             = $this->get_public_key();
        $login_id               = $this->settings->login_name;
        $payment_form_action    = 'mepr-authorize-net-payment-form';
        $mepr_options           = MeprOptions::fetch();
        $prd                    = new MeprProduct($product_id);
        $coupon                 = false;
        $order_bump_product_ids = isset($_REQUEST['obs']) && is_array($_REQUEST['obs']) ? array_map('intval', $_REQUEST['obs']) : [];
        $txn                    = new MeprTransaction($transaction_id);

        // Artifically set the price of the $prd in case a coupon was used.
        if ((float) $prd->price !== (float) $amount) {
            $coupon     = true;
            $prd->price = $amount;
        }

        // The buyer selected these on the first page, so the second page
        // itemizes them: the amount on screen is the amount the capture takes.
        $order_bumps = $this->get_order_bumps((int) $txn->product_id);

        if (count($order_bumps)) {
            echo wp_kses(
                MeprTransactionsHelper::get_invoice_order_bumps($txn, '', $order_bumps),
                MeprAppHelper::kses_form_tags()
            );
        } else {
            echo wp_kses(MeprTransactionsHelper::get_invoice($txn), MeprAppHelper::kses_form_tags());
        }
        ?>
        <form action="" method="post" id="mepr-authorizenet-payment-form">
            <input type="hidden" name="mepr_process_payment_form" value="Y" />
            <input type="hidden" name="mepr_transaction_id" value="<?php echo esc_attr($txn->id); ?>" />
            <?php MeprTransactionsHelper::checkout_token_field($txn); ?>
            <?php
            foreach ($order_bump_product_ids as $order_id) {
                ?>
                <input type="hidden" name="mepr_order_bumps[]" value="<?php echo intval($order_id); ?>" />
                <?php
            }
            ?>
            <div class="mepr-payment-method-desc-text mp_wrapper" style="display: block;">
                <?php
                echo wp_kses(
                    MeprView::get_string('/checkout/MeprAuthorizeProfileGateway/payment_gateway_fields', get_defined_vars()),
                    MeprAppHelper::kses_form_tags()
                );
                ?>
                <br>
                <input type="submit" class="mepr-submit"
                       value="<?php echo esc_attr_x('Submit', 'ui', 'memberpress'); ?>" />
                <img src="<?php echo esc_url(admin_url('images/loading.gif')); ?>"
                     alt="<?php esc_attr_e('Loading...', 'memberpress'); ?>" style="display: none;" class="mepr-loading-gif" />
            </div>
        </form>
        <?php
    }

    /**
     * Validate the payment form
     *
     * @param  array $errors The errors.
     * @return void
     */
    public function validate_payment_form($errors)
    {
        // TODO: Implement validate_payment_form() method.
    }

    /**
     * Validate the options form
     *
     * @param  array $errors The errors.
     * @return array The updated errors array.
     */
    public function validate_options_form($errors)
    {
        // TODO: Implement validate_options_form() method.
        return $errors;
    }

    /**
     * Used to cancel a subscription by the given gateway. This method should be used
     * by the class to record a successful cancellation from the gateway. This method
     * should also be used by any IPN requests or Silent Posts.
     *
     * @param  integer $sub_id The subscription ID.
     * @return mixed
     * @throws MeprGatewayException When payment details are invalid.
     */
    public function process_update_subscription($sub_id)
    {
        $mepr_options = MeprOptions::fetch();

        $sub = new MeprSubscription($sub_id);
        if (!isset($sub->id) || (int) $sub->id <= 0) {
            throw new MeprGatewayException(esc_html__('Your payment details are invalid, please check them and try again.', 'memberpress'));
        }

        $usr = $sub->user();
        if (!isset($usr->ID) || (int) $usr->ID <= 0) {
            throw new MeprGatewayException(esc_html__('Your payment details are invalid, please check them and try again.', 'memberpress'));
        }

        // A subscription with no schedule at the gateway has nothing to bill,
        // so there is no card on it to change.
        if (!$sub->has_gateway_subscr_id()) {
            throw new MeprGatewayException(wp_kses(__('This subscription has no future payments scheduled, so its payment method cannot be updated.', 'memberpress'), []));
        }

        $args = [
            'refId'          => $sub->id,
            'subscriptionId' => $sub->subscr_id,
            'subscription'   => [
                'payment' => [
                    'creditCard' => [
                        'cardNumber'     => sanitize_text_field(wp_unslash($_POST['update_cc_num'] ?? '')),
                        'expirationDate' => sanitize_text_field(wp_unslash($_POST['update_cc_exp_month'] ?? '')) . '-' . sanitize_text_field(wp_unslash($_POST['update_cc_exp_year'] ?? '')),
                        'cardCode'       => sanitize_text_field(wp_unslash($_POST['update_cvv_code'] ?? '')),
                    ],
                ],
            ],
        ];

        if (!empty($usr->first_name) && !empty($usr->last_name)) {
            $args['subscription']['billTo'] = [
                'firstName' => $usr->first_name,
                'lastName'  => $usr->last_name,
            ];
        }

        if ($mepr_options->show_address_fields && $mepr_options->require_address_fields && isset($args['subscription']['billTo'])) {
            $args['subscription']['billTo'] =
                array_merge(
                    $args['subscription']['billTo'],
                    [
                        'address' => get_user_meta($usr->ID, 'mepr-address-one', true),
                        'city'    => get_user_meta($usr->ID, 'mepr-address-city', true),
                        'state'   => get_user_meta($usr->ID, 'mepr-address-state', true),
                        'zip'     => get_user_meta($usr->ID, 'mepr-address-zip', true),
                        'country' => get_user_meta(
                            $usr->ID,
                            'mepr-address-country',
                            true
                        ),
                    ]
                );
        }

        if (isset($_POST['update_zip_post_code'])) {
            $args['subscription']['billTo']['zip'] = sanitize_text_field(wp_unslash($_POST['update_zip_post_code']));
        }

        $args = MeprHooks::apply_filters('mepr_authorize_update_subscription_args', $args, $sub);

        $res = $this->getHttpClient()->update_subscription($args);

        return $res;
    }

    /**
     * Displays the update account form on the subscription account page
     *
     * @param  integer $sub_id  The subscription ID.
     * @param  array   $errors  The errors array.
     * @param  string  $message The message to display.
     * @return void
     */
    public function display_update_account_form($sub_id, $errors = [], $message = '')
    {
        $sub = new MeprSubscription($sub_id);

        $last4     = isset($_POST['update_cc_num']) ? substr(sanitize_text_field(wp_unslash($_POST['update_cc_num'])), -4) : $sub->cc_last4;
        $exp_month = isset($_POST['update_cc_exp_month']) ? sanitize_text_field(wp_unslash($_POST['update_cc_exp_month'])) : $sub->cc_exp_month;
        $exp_year  = isset($_POST['update_cc_exp_year']) ? sanitize_text_field(wp_unslash($_POST['update_cc_exp_year'])) : $sub->cc_exp_year;

        // Only include the full cc number if there are errors.
        if (strtolower(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) === 'post' and empty($errors)) {
            $sub->cc_last4     = $last4;
            $sub->cc_exp_month = $exp_month;
            $sub->cc_exp_year  = $exp_year;
            $sub->store();

            unset($_POST['update_cvv_code']); // Unset this for security.
        } else { // If there are errors then show the full cc num ... if it's there.
            $last4 = isset($_POST['update_cc_num']) ? sanitize_text_field(wp_unslash($_POST['update_cc_num'])) : $sub->cc_last4;
        }

        $ccv_code = (isset($_POST['update_cvv_code'])) ? sanitize_text_field(wp_unslash($_POST['update_cvv_code'])) : '';
        $exp      = sprintf('%02d', $exp_month) . " / {$exp_year}";

        ?>
        <div class="mp_wrapper">
            <form action="" method="post" id="mepr_authorize_net_update_cc_form" class="mepr-checkout-form mepr-form"
                  novalidate>
                <input type="hidden" name="_mepr_nonce"
                       value="<?php echo esc_attr(wp_create_nonce('mepr_process_update_account_form')); ?>" />
                <div class="mepr_update_account_table">
                    <div><strong><?php esc_html_e('Update your Credit Card information below', 'memberpress'); ?></strong></div>
                    <?php MeprView::render('/shared/errors', get_defined_vars()); ?>
                    <div class="mp-form-row">
                        <label><?php esc_html_e('Credit Card Number', 'memberpress'); ?></label>
                        <input type="text" class="mepr-form-input cc-number validation" pattern="\d*"
                               autocomplete="cc-number" placeholder="<?php echo esc_attr(MeprUtils::cc_num($last4)); ?>"
                               required />
                        <input type="hidden" class="mepr-cc-num" name="update_cc_num" />
                        <?php
                        MeprUtils::print_cc_number_script('mepr-authorize-profile-update');
                        ?>
                    </div>

                    <input type="hidden" name="mepr-cc-type" class="cc-type" value="" />

                    <div class="mp-form-row">
                        <div class="mp-form-label">
                            <label><?php esc_html_e('Expiration', 'memberpress'); ?></label>
                            <span class="cc-error"><?php esc_html_e('Invalid Expiration', 'memberpress'); ?></span>
                        </div>
                        <input type="text" class="mepr-form-input cc-exp validation" value="<?php echo esc_attr($exp); ?>"
                               pattern="\d*" autocomplete="cc-exp" placeholder="mm/yy" required>
                        <input type="hidden" class="cc-exp-month" name="update_cc_exp_month" />
                        <input type="hidden" class="cc-exp-year" name="update_cc_exp_year" />
                        <?php
                        MeprUtils::print_cc_exp_script('mepr-authorize-profile-update');
                        ?>
                    </div>

                    <div class="mp-form-row">
                        <div class="mp-form-label">
                            <label><?php esc_html_e('CVC', 'memberpress'); ?></label>
                            <span class="cc-error"><?php esc_html_e('Invalid CVC Code', 'memberpress'); ?></span>
                        </div>
                        <input type="text" name="update_cvv_code" class="mepr-form-input card-cvc cc-cvc validation"
                               pattern="\d*" autocomplete="off" required />
                    </div>

                    <div class="mp-form-row">
                        <div class="mp-form-label">
                            <label><?php esc_html_e('Zip code for Card', 'memberpress'); ?></label>
                        </div>
                        <input type="text" name="update_zip_post_code" class="mepr-form-input" autocomplete="off"
                               value="" required />
                    </div>
                </div>

                <div class="mepr_spacer">&nbsp;</div>

                <input type="submit" class="mepr-submit" value="<?php esc_attr_e('Update Credit Card', 'memberpress'); ?>" />
                <img src="<?php echo esc_url(admin_url('images/loading.gif')); ?>"
                     alt="<?php esc_attr_e('Loading...', 'memberpress'); ?>" style="display: none;" class="mepr-loading-gif" />
                <?php MeprView::render('/shared/has_errors', get_defined_vars()); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Validates the payment form before a payment is processed
     *
     * @param  array $errors The errors array.
     * @return array
     */
    public function validate_update_account_form($errors = [])
    {
        if (
            !isset($_POST['_mepr_nonce']) or empty($_POST['_mepr_nonce']) or
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_mepr_nonce'])), 'mepr_process_update_account_form')
        ) {
            $errors[] = __('An unknown error has occurred. Please try again.', 'memberpress');
        }

        if (!isset($_POST['update_cc_num']) || empty($_POST['update_cc_num'])) {
            $errors[] = __('You must enter your Credit Card number.', 'memberpress');
        } elseif (!$this->is_credit_card_valid(sanitize_text_field(wp_unslash($_POST['update_cc_num'])))) {
            $errors[] = __('Your credit card number is invalid.', 'memberpress');
        }

        if (!isset($_POST['update_cvv_code']) || empty($_POST['update_cvv_code'])) {
            $errors[] = __('You must enter your CVV code.', 'memberpress');
        }

        return $errors;
    }

    /**
     * Actually pushes the account update to the payment processor
     *
     * @param  integer $sub_id The subscription ID.
     * @return mixed
     */
    public function process_update_account_form($sub_id)
    {
        return $this->process_update_subscription($sub_id);
    }

    /**
     * Check if the test mode is enabled
     *
     * @return boolean
     */
    public function is_test_mode()
    {
        return $this->settings->test_mode;
    }

    /**
     * Force SSL
     *
     * @return boolean
     */
    public function force_ssl()
    {
        return false;
    }

    /**
     * Returs the payment for and required fields for the gateway
     */
    public function spc_payment_fields()
    {
        $payment_method      = $this;
        $public_key          = $this->get_public_key();
        $is_test             = $this->is_test_mode();
        $login_id            = $this->settings->login_name;
        $payment_form_action = 'mepr-authorize-net-payment-form';

        return MeprView::get_string('/checkout/MeprAuthorizeProfileGateway/payment_gateway_fields', get_defined_vars());
    }

    /**
     * Process the suspend subscription
     *
     * @param  integer $subscription_id The subscription ID.
     * @return void
     */
    public function process_suspend_subscription($subscription_id)
    {
        // TODO: Implement process_suspend_subscription() method.
    }

    /**
     * Record the suspend subscription
     *
     * @return void
     */
    public function record_suspend_subscription()
    {
        // TODO: Implement record_suspend_subscription() method.
    }

    /**
     * Process the resume subscription
     *
     * @param  integer $subscription_id The subscription ID.
     * @return void
     */
    public function process_resume_subscription($subscription_id)
    {
        // TODO: Implement process_resume_subscription() method.
    }

    /**
     * Record the resume subscription
     *
     * @return void
     */
    public function record_resume_subscription()
    {
        // TODO: Implement record_resume_subscription() method.
    }

    /**
     * Process the payment
     *
     * @param  MeprTransaction $transaction The transaction.
     * @return void
     */
    public function process_payment($transaction)
    {
        $this->process_signup_form($transaction);
    }
}
