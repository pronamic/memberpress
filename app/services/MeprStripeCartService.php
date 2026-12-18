<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Cart payment handler for the Stripe gateway.
 *
 * Handles PaymentIntent creation/reuse, server-side confirmation, order
 * completion, and saved payment method storage.
 *
 * Charge pattern mirrors develop Elements (`process_payment_ajax`):
 * - Paid cart → PaymentIntent for `$totals['grand_total']`
 * - Stripe Tax: attach a fresh basket calculation via `create_payment_intent($quote)`
 * - $0 first payment with renewals → SetupIntent
 * - Recurring renewals get `automatic_tax` later via `create_subscription`
 *
 * Coupon references are nullable type hints only — they never autoload, so
 * this file is safe in coupon-stripped builds. mepr:coupon-surface
 */
class MeprStripeCartService implements MeprCartPaymentHandlerInterface
{
    /**
     * The Stripe gateway instance this handler wraps.
     *
     * @var MeprStripeGateway
     */
    private MeprStripeGateway $gateway;

    /**
     * Bind the handler to the gateway instance it wraps.
     *
     * @param MeprBaseRealGateway $gateway The configured Stripe gateway instance.
     */
    public function __construct(MeprBaseRealGateway $gateway)
    {
        $this->gateway = $gateway;
    }

    /**
     * The id of the gateway this handler wraps.
     *
     * @return string
     */
    public function gateway_id(): string
    {
        return (string) $this->gateway->id;
    }

    /**
     * Stripe can charge off-session via stored payment methods.
     *
     * @return boolean
     */
    public function supports_off_session(): bool
    {
        return true;
    }

    /**
     * Stripe-specific config for the payment step JS.
     *
     * @return array<string, mixed>
     */
    public function js_config(): array
    {
        return [
            'stripe_key'           => $this->gateway->get_public_key(),
            'manually_complete'    => false,
            'offline_payment_desc' => '',
        ];
    }

    /**
     * Create or reuse the PaymentIntent (or SetupIntent for $0-renew carts) at Pay Now.
     *
     * @param  MeprOrder       $order         The pending order to take payment for.
     * @param  integer         $user_id       The buyer's user ID.
     * @param  MeprCartSession $session       The active cart session.
     * @param  array           $totals        Calculated totals from calculate_totals().
     * @param  boolean         $save_card     Whether the payment method should be stored for reuse.
     * @param  MeprCoupon|null $coupon        The applied coupon, or null.
     * @param  array           $checkout_data Persisted checkout data for the session.
     * @return array<string, mixed>
     * @throws Exception When Stripe Tax at Pay Now throws (fail-closed), or this order's intent is paid or processing.
     */
    public function initiate(
        MeprOrder $order,
        int $user_id,
        MeprCartSession $session,
        array $totals,
        bool $save_card,
        ?MeprCoupon $coupon,
        array $checkout_data
    ): array {
        $this->refuse_if_intent_in_flight($order);

        $active_currency = MeprCurrencyService::get_active_currency();
        $usr             = new MeprUser($user_id);
        $billing         = isset($checkout_data['billing']) && is_array($checkout_data['billing'])
            ? $checkout_data['billing']
            : [];

        // Charge-time address on the WP user so update_customer sends the checkout
        // jurisdiction, not a stale profile. Order creation saves it too, but a reused
        // order skips that step.
        if ($user_id > 0 && $billing !== []) {
            MeprCartCheckoutService::sync_billing_to_user_meta($user_id, $billing, true);
        }

        $customer_id = $this->stripe_customer_for_charge($usr, $active_currency);
        $renewals    = MeprCartCheckoutService::cart_renewal_amounts($totals, $coupon, $active_currency);

        // $0 first payment that still renews → SetupIntent (Stripe rejects a $0 PaymentIntent).
        if ((float) $totals['grand_total'] <= 0.0) {
            return $this->initiate_setup_intent(
                $order,
                $user_id,
                $session,
                $customer_id,
                $active_currency,
                $checkout_data,
                $renewals
            );
        }

        $use_stripe_tax = MeprStripeGateway::use_automatic_tax();
        $quote          = null;
        if ($use_stripe_tax) {
            $quote = $this->charge_quote($totals, $checkout_data, $usr, $active_currency);
        }

        // Tax hooks are create-time. PATCH reuse cannot attach a calculation — always
        // create-new on Stripe Tax sites (slice 0). Non–Stripe Tax keeps amount PATCH.
        $existing_pi_id = isset($checkout_data['payment_intent_id']) ? (string) $checkout_data['payment_intent_id'] : '';
        $pi             = null;

        if (!$use_stripe_tax && $existing_pi_id !== '') {
            try {
                list($pi_min, $pi_max) = $this->gateway->payment_amount_range(
                    (float) $totals['grand_total'],
                    ...$renewals
                );

                // The cart can have changed since this intent was created, and the method list is
                // derived from the payment range, so patching the amount alone would leave an
                // intent that still accepts a method the new range excludes.
                $pi_update_params = [
                    'amount'               => (int) $this->gateway->to_zero_decimal_amount($totals['grand_total'], $active_currency),
                    'payment_method_types' => $this->gateway->get_payment_intent_payment_method_types(
                        $save_card ? 'off_session' : null,
                        $pi_min,
                        $pi_max,
                        $active_currency
                    ),
                ];
                if ($save_card) {
                    $pi_update_params['setup_future_usage'] = 'off_session';
                }
                $this->gateway->send_stripe_request("payment_intents/{$existing_pi_id}", $pi_update_params, 'post');
                $pi = (object) $this->gateway->send_stripe_request("payment_intents/{$existing_pi_id}", [], 'get');
            } catch (\Exception $e) {
                // Stale or cancelled PI — create a fresh one below.
                $pi = null;
            }
        }

        if ($pi === null) {
            $primary_txn     = $this->resolve_primary_txn($order);
            $primary_product = $this->resolve_primary_product($primary_txn, $session);

            list($pi_min, $pi_max) = $this->gateway->payment_amount_range(
                (float) $totals['grand_total'],
                ...$renewals
            );

            $pi = $this->gateway->create_payment_intent(
                $totals['grand_total'],
                $customer_id,
                $primary_txn,
                $primary_product,
                $save_card ? 'off_session' : null,
                $quote,
                $pi_min,
                $pi_max,
                $active_currency
            );

            if ((int) $primary_txn->id > 0) {
                $primary_txn->trans_num = $pi->id;
                $primary_txn->store();
            }

            // PI succeeded: books copy this quote. A throw above never stamps.
            if ($quote instanceof MeprOrderQuote) {
                $this->stamp_quote_on_order_rows($order, $quote);
            }

            // The superseded PI must not stay confirmable — a stale tab could still pay
            // it, double-charging the buyer. Best-effort: an already-consumed or gone PI
            // makes cancel throw, and that is fine to ignore.
            if ($existing_pi_id !== '' && $existing_pi_id !== (string) $pi->id) {
                try {
                    $this->gateway->send_stripe_request("payment_intents/{$existing_pi_id}/cancel", [], 'post');
                } catch (\Exception $e) {
                    MeprUtils::debug_log('Cart superseded PI cancel skipped for ' . $existing_pi_id . ': ' . $e->getMessage());
                }
            }
        }

        $order->update_meta('_mepr_cart_payment_intent_id', $pi->id);
        $order->update_meta('_mepr_cart_save_card', $save_card ? '1' : '0');
        $checkout_data['payment_intent_id'] = $pi->id;
        $checkout_data['calculation_id']    = $quote instanceof MeprOrderQuote ? $quote->calculation_id : '';
        $checkout_data['tax_engine']        = $quote instanceof MeprOrderQuote
            ? MeprOrderQuote::ENGINE_STRIPE_AUTOMATIC
            : (string) ($checkout_data['tax_engine'] ?? '');
        MeprCartCheckoutService::save_checkout_data($session, $checkout_data);

        return [
            'client_secret'    => $pi->client_secret,
            'order_id'         => $order->id,
            'elements_options' => $this->build_elements_options(
                $totals,
                $save_card,
                $active_currency,
                false,
                $renewals
            ),
            'total'            => $totals['grand_total'],
            'saved_methods'    => $this->get_saved_methods($user_id, $active_currency),
        ];
    }

    /**
     * Build the deferred Stripe Element mount config (mode/amount/currency/paymentMethodTypes)
     * WITHOUT creating an order or PaymentIntent — no gateway API write. Used both at payment-step
     * entry (prepare()) and as the elements payload returned by initiate(). For $0-renew carts the
     * Element is mounted in 'setup' mode (the intent becomes a SetupIntent at Pay Now).
     *
     * A cart's payments are the charge taken now plus every renewal its
     * recurring lines commit to, so the mount is judged against that whole
     * range. The setup mount takes nothing today, which leaves the renewals as
     * the only payments there are.
     *
     * @param  array   $totals          Calculated totals from calculate_totals().
     * @param  boolean $save_card       Whether the payment method should be stored for reuse.
     * @param  string  $active_currency The buyer's active currency code.
     * @param  boolean $is_setup        Whether to mount in setup mode ($0-renew carts).
     * @param  float[] $renewals        The amount each recurring line renews at.
     * @return array<string, mixed>
     */
    private function build_elements_options(
        array $totals,
        bool $save_card,
        string $active_currency,
        bool $is_setup,
        array $renewals
    ): array {
        if ($is_setup) {
            list($min_payment, $max_payment) = $this->gateway->payment_amount_range(...$renewals);

            return [
                'mode'               => 'setup',
                'currency'           => strtolower($active_currency),
                'paymentMethodTypes' => $this->gateway->get_setup_intent_payment_method_types(
                    $min_payment,
                    $max_payment,
                    $active_currency
                ),
            ];
        }

        list($min_payment, $max_payment) = $this->gateway->payment_amount_range(
            (float) $totals['grand_total'],
            ...$renewals
        );

        $options = [
            'mode'               => 'payment',
            'amount'             => (int) $this->gateway->to_zero_decimal_amount($totals['grand_total'], $active_currency),
            'currency'           => strtolower($active_currency),
            'paymentMethodTypes' => $this->gateway->get_payment_intent_payment_method_types(
                $save_card ? 'off_session' : null,
                $min_payment,
                $max_payment,
                $active_currency
            ),
        ];
        if ($save_card) {
            $options['setupFutureUsage'] = 'off_session';
        }

        return $options;
    }

    /**
     * Build the deferred payment-step mount config — no order or intent is created here.
     *
     * Besides the Elements options, it tells the checkout script where the buyer's address
     * comes from (`address_source`), and carries a logged-in buyer's email and name (`buyer`),
     * since the account step that holds them renders only for guests, plus their saved
     * address when a cart without a billing step uses it.
     *
     * @param  integer         $user_id   The buyer's user ID (0 for guests).
     * @param  MeprCartSession $session   The active cart session.
     * @param  array           $totals    Calculated totals from calculate_totals().
     * @param  boolean         $save_card Whether the payment method should be stored for reuse.
     * @param  MeprCoupon|null $coupon    The applied coupon, or null.
     * @return array<string, mixed>
     */
    public function prepare(
        int $user_id,
        MeprCartSession $session,
        array $totals,
        bool $save_card,
        ?MeprCoupon $coupon
    ): array {
        $active_currency = MeprCurrencyService::get_active_currency();
        // $0 first payment that still renews → SetupIntent at Pay Now (Stripe rejects a $0 PaymentIntent).
        $is_setup = (float) $totals['grand_total'] <= 0.0;
        $renewals = MeprCartCheckoutService::cart_renewal_amounts($totals, $coupon, $active_currency);
        $items    = MeprCartSessionService::get_items($session);
        $buyer    = $this->get_buyer_details($user_id);

        if ($user_id > 0 && !MeprCheckoutStepsHelper::needs_billing_step($items)) {
            // As at signup, a logged-in buyer without a billing step pays with their saved address, which the
            // script confirms when it is complete.
            $user   = new MeprUser($user_id);
            $source = MeprStripeAddressSource::for_saved_address($user);

            if ($source->address() === MeprStripeAddressSource::REQUIRED) {
                $buyer['address'] = $this->get_saved_address($user);
            }
        } else {
            $source = MeprStripeAddressSource::for_cart($items);
        }

        return [
            'setup_intent'     => $is_setup,
            'elements_options' => $this->build_elements_options($totals, $save_card, $active_currency, $is_setup, $renewals),
            'total'            => $is_setup ? 0.0 : (float) $totals['grand_total'],
            'saved_methods'    => $this->get_saved_methods($user_id, $active_currency),
            'address_source'   => $source->address(),
            'buyer'            => $buyer,
        ];
    }

    /**
     * A member's saved address, by Stripe address key.
     *
     * @param  MeprUser $user The member.
     * @return array<string, string>
     */
    private function get_saved_address(MeprUser $user): array
    {
        $address = [];

        foreach (
            [
                'line1'       => 'mepr-address-one',
                'line2'       => 'mepr-address-two',
                'city'        => 'mepr-address-city',
                'state'       => 'mepr-address-state',
                'postal_code' => 'mepr-address-zip',
                'country'     => 'mepr-address-country',
            ] as $key => $meta_key
        ) {
            $address[$key] = (string) get_user_meta($user->ID, $meta_key, true);
        }

        return $address;
    }

    /**
     * The email and name of a logged-in buyer, for the Payment Element's billing details.
     *
     * @param  integer $user_id The buyer's user ID (0 for guests).
     * @return array{email: string, name: string}|null Null for a guest.
     */
    private function get_buyer_details(int $user_id): ?array
    {
        if ($user_id <= 0) {
            return null;
        }

        $user = new MeprUser($user_id);

        return [
            'email' => (string) $user->user_email,
            'name'  => $user->full_name(),
        ];
    }

    /**
     * Confirm the PaymentIntent (or SetupIntent) server-side and complete the order.
     *
     * @param  MeprOrder $order     The order being paid.
     * @param  array     $post_data Sanitized POST data from the Pay Now request.
     * @return array<string, mixed>
     */
    public function confirm(MeprOrder $order, array $post_data): array
    {
        // SetupIntent ($0 first payment) path — card was collected, no charge; the SetupIntent
        // webhook + create_sub build the Stripe subscription(s). Detected by the stored meta.
        $si_id = (string) $order->get_meta('_mepr_cart_setup_intent_id', true);
        if (!empty($si_id)) {
            return $this->confirm_setup_intent($order, $si_id, $post_data);
        }

        $saved_token = isset($post_data['payment_method'])    ? sanitize_text_field((string) $post_data['payment_method'])    : '';
        $save_card   = !empty($post_data['save_card']) || $order->get_meta('_mepr_cart_save_card', true) === '1';
        $pi_id       = (string) $order->get_meta('_mepr_cart_payment_intent_id', true);

        // Graceful fallback when meta not set yet (race between client POST and meta write).
        if (empty($pi_id)) {
            $pi_id = isset($post_data['payment_intent_id']) ? sanitize_text_field((string) $post_data['payment_intent_id']) : '';
        }

        if (empty($pi_id)) {
            return [
                'error' => __('No payment was initialized for this order.', 'memberpress'),
                'status' => 400,
            ];
        }

        if (!empty($saved_token)) {
            if (!MeprSavedPaymentMethod::find_by_token(get_current_user_id(), $saved_token)) {
                return [
                    'error' => __('Invalid payment method.', 'memberpress'),
                    'status' => 400,
                    'error_code' => 'saved_card_invalid',
                ];
            }
            try {
                $confirmed = (array) $this->gateway->send_stripe_request("payment_intents/{$pi_id}/confirm", ['payment_method' => $saved_token], 'post');
                // A reply without a status proves nothing, so the intent is read back instead.
                $intent = isset($confirmed['status']) ? $confirmed : $this->read_intent("payment_intents/{$pi_id}");
                $status = (string) ($intent['status'] ?? '');
                if ($status === 'processing' || $status === '') {
                    return MeprCartCheckoutService::order_processing_result($order);
                }
                // Anything else unpaid (e.g. requires_action for 3-D Secure) must not complete the order.
                if ($status !== 'succeeded') {
                    return [
                        'error'  => __('This payment needs additional verification. Please pay with a new card.', 'memberpress'),
                        'status' => 402,
                    ];
                }
            } catch (\Exception $e) {
                $failed = $this->confirm_failure_result("payment_intents/{$pi_id}", $e, $order);
                if ($failed) {
                    return $failed;
                }
            }
        } else {
            try {
                $pi_data = $this->gateway->send_stripe_request("payment_intents/{$pi_id}", [], 'get');
                $result  = $this->outcome_result($this->intent_outcome((array) $pi_data), $order, __('Payment has not been confirmed.', 'memberpress'));
                if ($result) {
                    return $result;
                }
            } catch (\Exception $e) {
                return [
                    'error' => $e->getMessage(),
                    'status' => 500,
                ];
            }
        }

        // Stripe already took the payment: a failed or held completion is polled, never offered Pay again.
        // When the webhook won the race, tax/reporting events are backfilled if its path skipped them.
        $finished = MeprCartCheckoutService::finish_paid_order($order, $pi_id, true);
        if (is_array($finished)) {
            return $finished;
        }
        $order = $finished;

        // Exchange mp-sub- placeholders for real Stripe subscriptions now. The webhook also does
        // this, but upgrades cancel the old Stripe sub inside complete_cart_order and often lose
        // the webhook to the processing-lock race — leaving renewals broken.
        $this->ensure_stripe_subscriptions($order);

        if ($save_card && is_user_logged_in()) {
            $this->save_payment_method($pi_id, get_current_user_id());
        }

        return ['redirect' => MeprCartPaymentService::build_thankyou_url($order, MeprOptions::fetch())];
    }

    /**
     * Refund through the shared cart refund pipeline (Stripe API + records).
     *
     * @param  MeprOrder    $order          The order to refund.
     * @param  integer|null $transaction_id Line transaction ID for a per-line refund, or null for order-level.
     * @param  float|null   $amount         Partial amount, or null for a full refund.
     * @param  string       $reason         Admin-entered refund reason.
     * @return array<string, mixed>
     */
    public function refund(MeprOrder $order, ?int $transaction_id, ?float $amount, string $reason): array
    {
        return MeprCartCheckoutService::process_cart_refund($order, $transaction_id, $amount, $reason);
    }

    // -------------------------------------------------------------------------
    // SetupIntent ($0 first payment) — wraps legacy create_setup_intent + the SetupIntent webhook
    // -------------------------------------------------------------------------

    /**
     * Initiate a SetupIntent for a $0-first-payment recurring order — collect the card now, charge
     * nothing. Wraps the legacy gateway create_setup_intent(); the SetupIntent webhook + create_sub
     * build the Stripe subscription(s) for renewals.
     *
     * @param  MeprOrder       $order           The pending order.
     * @param  integer         $user_id         The buyer's user ID.
     * @param  MeprCartSession $session         The active cart session.
     * @param  string          $customer_id     The Stripe customer ID.
     * @param  string          $active_currency The buyer's active currency code.
     * @param  array           $checkout_data   Persisted checkout data for the session.
     * @param  float[]         $renewals        The amount each recurring line renews at.
     * @return array
     */
    private function initiate_setup_intent(
        MeprOrder $order,
        int $user_id,
        MeprCartSession $session,
        string $customer_id,
        string $active_currency,
        array $checkout_data,
        array $renewals
    ): array {
        $primary_txn     = $this->resolve_primary_txn($order);
        $primary_product = $this->resolve_primary_product($primary_txn, $session);

        list($si_min, $si_max) = $this->gateway->payment_amount_range(...$renewals);

        $setup_intent = $this->gateway->create_setup_intent(
            $customer_id,
            $primary_txn,
            $primary_product,
            $si_min,
            $si_max,
            $active_currency
        );

        // The SetupIntent webhook locates the order via this trans_num / order meta.
        if ((int) $primary_txn->id > 0) {
            $primary_txn->trans_num = $setup_intent->id;
            $primary_txn->store();
        }
        $order->update_meta('_mepr_cart_setup_intent_id', $setup_intent->id);
        $order->update_meta('_mepr_cart_save_card', '1');
        $checkout_data['setup_intent_id'] = $setup_intent->id;
        MeprCartCheckoutService::save_checkout_data($session, $checkout_data);

        return [
            'setup_intent'     => true,
            'client_secret'    => $setup_intent->client_secret,
            'order_id'         => $order->id,
            'elements_options' => $this->build_elements_options([], true, $active_currency, true, $renewals),
            'total'            => 0.0,
            'saved_methods'    => $this->get_saved_methods($user_id, $active_currency),
        ];
    }

    /**
     * Confirm a SetupIntent-based ($0 first payment) cart order: verify the card was set up, then
     * complete the order shell. The Stripe subscription(s) are created by the SetupIntent webhook.
     *
     * @param  MeprOrder $order     The order being completed.
     * @param  string    $si_id     The SetupIntent ID stored at initiate time.
     * @param  array     $post_data Sanitized POST data from the Pay Now request.
     * @return array
     */
    private function confirm_setup_intent(MeprOrder $order, string $si_id, array $post_data = []): array
    {
        $saved_token = isset($post_data['payment_method']) ? sanitize_text_field((string) $post_data['payment_method']) : '';

        // Saved card: confirm the SetupIntent server-side with the stored method (new cards
        // are already confirmed client-side via Stripe.js confirmSetup).
        $confirmed_here = false;
        if (!empty($saved_token) && $saved_token !== 'new') {
            if (!MeprSavedPaymentMethod::find_by_token(get_current_user_id(), $saved_token)) {
                return [
                    'error'      => __('Invalid payment method.', 'memberpress'),
                    'status'     => 400,
                    'error_code' => 'saved_card_invalid',
                ];
            }
            try {
                $this->gateway->send_stripe_request("setup_intents/{$si_id}/confirm", ['payment_method' => $saved_token], 'post');
                $confirmed_here = true;
            } catch (\Exception $e) {
                $failed = $this->confirm_failure_result("setup_intents/{$si_id}", $e, $order);
                if ($failed) {
                    return $failed;
                }
            }
        }

        try {
            $si = (array) $this->gateway->retrieve_setup_intent($si_id);
        } catch (\Exception $e) {
            return [
                'error'  => $e->getMessage(),
                'status' => 500,
            ];
        }

        $outcome = $this->intent_outcome($si);
        // This request's own confirm has finished, so an unconfirmed setup is a decline, not one in flight.
        if ($confirmed_here && $outcome === 'pending' && ($si['status'] ?? '') !== 'processing') {
            $outcome = 'failed';
        }
        $result = $this->outcome_result($outcome, $order, __('Card setup has not been confirmed.', 'memberpress'));
        if ($result) {
            return $result;
        }

        // Stripe already set the card up: a failed or held completion is polled, never offered Pay again.
        $finished = MeprCartCheckoutService::finish_paid_order($order, $si_id, true);
        if (is_array($finished)) {
            return $finished;
        }
        $order = $finished;

        // Same sync backfill as the PaymentIntent path (idempotent with the SetupIntent webhook).
        $this->ensure_stripe_subscriptions($order);

        return ['redirect' => MeprCartPaymentService::build_thankyou_url($order, MeprOptions::fetch())];
    }

    /**
     * Create any missing Stripe subscriptions for a completed cart order.
     *
     * Payment already succeeded — failures are logged and left for the webhook retry path.
     *
     * @param  MeprOrder $order The completed cart order.
     * @return void
     */
    private function ensure_stripe_subscriptions(MeprOrder $order)
    {
        try {
            $this->gateway->ensure_cart_stripe_subscriptions($order);
        } catch (\Exception $e) {
            MeprUtils::debug_log(
                'Cart Stripe subscription ensure failed for order ' . $order->id . ': ' . $e->getMessage()
            );
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * The order's primary transaction, or an empty stub when none exists yet.
     *
     * @param  MeprOrder $order The order to read from.
     * @return MeprTransaction
     */
    private function resolve_primary_txn(MeprOrder $order): MeprTransaction
    {
        if ((int) $order->primary_transaction_id > 0) {
            $row = MeprTransaction::get_one($order->primary_transaction_id);
            if (!empty($row) && isset($row->id)) {
                return new MeprTransaction((int) $row->id);
            }
        }
        $stub     = new MeprTransaction();
        $stub->id = 0;
        return $stub;
    }

    /**
     * The product behind the primary transaction, falling back to the first cart item.
     *
     * @param  MeprTransaction $txn     The primary transaction.
     * @param  MeprCartSession $session The active cart session.
     * @return MeprProduct
     */
    private function resolve_primary_product(MeprTransaction $txn, MeprCartSession $session): MeprProduct
    {
        if ((int) $txn->product_id > 0) {
            $product = new MeprProduct((int) $txn->product_id);
            if ((int) $product->ID > 0) {
                return $product;
            }
        }
        $items = MeprCartSessionService::get_items($session);
        reset($items);
        return new MeprProduct((int) key($items));
    }

    /**
     * Saved payment methods for the buyer, filtered to the active-currency Stripe customer.
     *
     * @param  integer $user_id         The buyer's user ID.
     * @param  string  $active_currency The buyer's active currency code, or empty for primary.
     * @return array The display rows (id, brand, last4, exp, is_default, token).
     */
    public function get_saved_methods(int $user_id, string $active_currency = ''): array
    {
        $methods = [];
        foreach (MeprSavedPaymentMethod::get_by_user($user_id) as $row) {
            $obj       = new MeprSavedPaymentMethod((array) $row);
            $methods[] = [
                'id'         => (int) $obj->id,
                'brand'      => $obj->brand ?? '',
                'last4'      => $obj->last4 ?? '',
                'exp'        => ($obj->exp_month ?? '') . '/' . ($obj->exp_year ?? ''),
                'is_default' => (bool) $obj->is_default,
                'token'      => $obj->token,
            ];
        }

        if (empty($methods)) {
            return [];
        }

        // Only methods attached to the ACTIVE-currency Stripe customer are usable — customers are
        // per-currency, and confirming a PI with a token from another currency's customer fails at
        // pay time (GAP-MC-3). Stripe is the source of truth, same as legacy's customer-scoped
        // listing. Meta-only customer lookup: this runs on render paths that must not write.
        $currency    = $active_currency ?: MeprCurrencyService::get_active_currency();
        $customer_id = (new MeprUser($user_id))->get_stripe_customer_id($this->gateway->get_meta_gateway_id(), $currency);

        // Test/add-on seam: supply the attached token list directly and skip the API.
        $attached = MeprHooks::apply_filters('mepr_cart_saved_methods_attached_tokens', null, $customer_id, $currency, $user_id);

        if (!is_array($attached)) {
            if (!is_string($customer_id) || strpos($customer_id, 'cus_') !== 0) {
                return []; // No customer in this currency yet — nothing can be attached to it.
            }

            try {
                $res      = (object) $this->gateway->send_stripe_request(
                    "customers/{$customer_id}/payment_methods",
                    [
                        'type' => 'card',
                        'limit' => '100',
                    ],
                    'get'
                );
                $attached = array_column((array) ($res->data ?? []), 'id');
            } catch (\Exception $e) {
                return $methods; // Fail open — an API hiccup must never block checkout.
            }
        }

        return array_values(array_filter($methods, static function ($m) use ($attached) {
            return in_array($m['token'], $attached, true);
        }));
    }

    /**
     * The result for a saved-card /confirm call that threw, or null when the intent was charged anyway.
     *
     * Pay comes back (402) for an intent that can't charge, or when Stripe gave a conclusive error and the
     * intent is unconfirmed or records the failure; anything inconclusive is polled (409).
     *
     * @param  string     $endpoint The intent endpoint, e.g. "payment_intents/{id}".
     * @param  \Exception $error    What the /confirm call threw.
     * @param  MeprOrder  $order    The order being paid.
     * @return array|null
     */
    private function confirm_failure_result(string $endpoint, \Exception $error, MeprOrder $order): ?array
    {
        $intent = $this->read_intent($endpoint);
        if ($intent === null) {
            return MeprCartCheckoutService::order_processing_result($order);
        }

        $outcome = $this->intent_outcome($intent);
        if ($outcome === 'charged') {
            return null;
        }

        // A timeout, a codeless error or a clash with another request says nothing about this confirm.
        $code         = $error instanceof MeprRemoteException ? $error->get_error_code() : '';
        $inconclusive = in_array($code, ['', 'payment_intent_unexpected_state', 'setup_intent_unexpected_state', 'lock_timeout', 'rate_limit'], true);
        $status       = (string) ($intent['status'] ?? '');
        $unusable     = in_array($status, ['requires_action', 'canceled'], true);
        $unconfirmed  = in_array($status, ['requires_payment_method', 'requires_confirmation'], true);
        if ($unusable && $inconclusive) {
            // The thrown error (e.g. a timeout) says nothing about why the intent can't be paid.
            return [
                'error'  => $status === 'canceled'
                    ? __('This payment was cancelled. Please try again.', 'memberpress')
                    : __('This payment needs additional verification. Please pay with a new card.', 'memberpress'),
                'status' => 402,
            ];
        }
        if ($unusable || (!$inconclusive && ($outcome === 'failed' || $unconfirmed))) {
            return [
                // The gateway appends Stripe's error type, e.g. "(card_error)"; the customer doesn't need it.
                'error'  => (string) preg_replace('/\s*\([a-z_]+_error\)$/', '', $error->getMessage()),
                'status' => 402,
            ];
        }

        return MeprCartCheckoutService::order_processing_result($order);
    }

    /**
     * The intent as Stripe holds it now, or null when it can't be read.
     *
     * @param  string $endpoint The intent endpoint, e.g. "payment_intents/{id}".
     * @return array|null
     */
    private function read_intent(string $endpoint): ?array
    {
        try {
            return (array) $this->gateway->send_stripe_request($endpoint, [], 'get');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * The 409 or 402 result for an intent outcome, or null when it was charged.
     *
     * @param  string    $outcome The intent_outcome() value.
     * @param  MeprOrder $order   The order being paid.
     * @param  string    $decline The message for an outcome that took nothing.
     * @return array|null
     */
    private function outcome_result(string $outcome, MeprOrder $order, string $decline): ?array
    {
        if ($outcome === 'charged') {
            return null;
        }
        if ($outcome === 'pending') {
            return MeprCartCheckoutService::order_processing_result($order);
        }

        return [
            'error'  => $decline,
            'status' => 402,
        ];
    }

    /**
     * Refuse a new intent while this order's own intent is paid or still processing.
     *
     * Stripe can't update or cancel a processing intent, so a new one could charge the buyer twice. A paid
     * order that was never completed is left to the payment_intent.succeeded webhook.
     *
     * @param  MeprOrder $order The order about to get a new or updated intent.
     * @return void
     * @throws \Exception When the order's intent is processing or succeeded.
     */
    private function refuse_if_intent_in_flight(MeprOrder $order): void
    {
        $intents = [
            'payment_intents' => '_mepr_cart_payment_intent_id',
            'setup_intents'   => '_mepr_cart_setup_intent_id',
        ];
        foreach ($intents as $type => $meta_key) {
            $intent_id = (string) $order->get_meta($meta_key, true);
            $intent    = $intent_id !== '' ? $this->read_intent("{$type}/{$intent_id}") : null;
            $status    = $intent ? (string) ($intent['status'] ?? '') : '';
            if ($status === 'succeeded') {
                throw new \Exception(esc_html__('This order is already paid. Please check your email or account.', 'memberpress'));
            }
            if ($status === 'processing') {
                throw new \Exception(esc_html__('A payment for this order is already being processed. Please check your email or account before paying again.', 'memberpress'));
            }
        }
    }

    /**
     * What a request that did not confirm the intent itself should conclude from it.
     *
     * Unconfirmed with no failed attempt on record means another request may still be confirming it.
     *
     * @param  array $intent The PaymentIntent or SetupIntent data.
     * @return string 'charged', 'pending' (poll) or 'failed' (nothing taken and nothing in flight).
     */
    private function intent_outcome(array $intent): string
    {
        $status     = (string) ($intent['status'] ?? '');
        $last_error = $intent['last_payment_error'] ?? ($intent['last_setup_error'] ?? null);

        if ($status === 'succeeded') {
            return 'charged';
        }
        if ($status === 'processing') {
            return 'pending';
        }
        if (in_array($status, ['requires_payment_method', 'requires_confirmation'], true) && empty($last_error)) {
            return 'pending';
        }

        // Includes requires_action: 3-D Secure on a saved card isn't supported here, so it is a decline.
        return 'failed';
    }

    /**
     * Persist the PaymentIntent's card as a saved payment method for reuse.
     *
     * @param  string  $pi_id   The PaymentIntent ID.
     * @param  integer $user_id The buyer's user ID.
     * @return void
     */
    private function save_payment_method(string $pi_id, int $user_id): void
    {
        try {
            $pi_response = $this->gateway->send_stripe_request(
                "payment_intents/{$pi_id}",
                ['expand' => ['latest_charge.payment_method_details']],
                'get'
            );

            if (empty($pi_response)) {
                return;
            }

            $pm_raw           = $pi_response['payment_method'] ?? '';
            $pm_id_to_save    = is_array($pm_raw) ? ($pm_raw['id'] ?? '') : (string) $pm_raw;
            $has_future_usage = !empty($pi_response['setup_future_usage']);

            if (!$has_future_usage && !empty($pm_id_to_save)) {
                try {
                    $customer_id = $this->gateway->get_customer_id(new MeprUser($user_id));
                    $this->gateway->send_stripe_request("payment_methods/{$pm_id_to_save}/attach", ['customer' => $customer_id], 'post');
                } catch (\Exception $e) {
                    MeprUtils::debug_log('Cart save card: PM attach failed: ' . $e->getMessage());
                    return;
                }
            }

            $pi_obj = json_decode(wp_json_encode($pi_response));
            MeprSavedPaymentMethod::save_from_payment_intent($user_id, 'stripe', $pi_obj);
        } catch (\Exception $e) {
            MeprUtils::debug_log('Cart save card error: ' . $e->getMessage());
        }
    }

    /**
     * Existing Stripe customer: refresh address before charge. Missing: create.
     *
     * @param  MeprUser $usr             The buyer.
     * @param  string   $active_currency Charge currency.
     * @return string Stripe customer id.
     */
    private function stripe_customer_for_charge($usr, $active_currency)
    {
        $existing = $usr->get_stripe_customer_id($this->gateway->get_meta_gateway_id(), $active_currency);
        if (!is_string($existing) || strpos($existing, 'cus_') !== 0) {
            return $this->gateway->get_customer_id($usr);
        }

        $this->gateway->update_customer($existing, $usr);

        return $existing;
    }

    /**
     * Fresh unused basket calculation wrapped as the PI quote. Null when Stripe
     * cannot price (unpriceable address) — attach helpers no-op. API throw aborts Pay Now.
     *
     * @param  array    $totals        Result from calculate_totals().
     * @param  array    $checkout_data Session checkout data (billing).
     * @param  MeprUser $usr           The buyer.
     * @param  string   $currency      Charge currency.
     * @return MeprOrderQuote|null
     * @throws Exception When tax/calculations throws.
     */
    private function charge_quote($totals, $checkout_data, $usr, $currency)
    {
        $billing = isset($checkout_data['billing']) && is_array($checkout_data['billing'])
            ? $checkout_data['billing']
            : [];
        $country = (string) ($billing['country'] ?? '');
        if ($country === '') {
            return null;
        }

        $items = $this->listed_tax_items($totals);
        if ($items === []) {
            return null;
        }

        $priced = MeprCartTaxService::price_stripe_basket(
            $items,
            $country,
            (string) ($billing['state'] ?? ''),
            (string) ($billing['city'] ?? ''),
            (string) ($billing['postcode'] ?? ''),
            $usr,
            (string) ($billing['street'] ?? ''),
            $currency,
            true,
            $this->gateway
        );

        return $this->quote_from_priced($priced, $totals);
    }

    /**
     * Copy the Pay Now quote onto pending order rows and freeze those figures.
     *
     * Complete's frozen path reads the snapshot; without this stamp it can
     * re-run rate math on a display-time freeze and book a penny off Stripe.
     *
     * @param MeprOrder      $order The pending order.
     * @param MeprOrderQuote $quote The unused calculation attached to the PI.
     */
    private function stamp_quote_on_order_rows($order, $quote)
    {
        $by_product = [];
        foreach ($quote->lines as $line) {
            if ($line instanceof MeprOrderQuoteLine) {
                $by_product[(int) $line->product_id] = $line;
            }
        }

        foreach (MeprTransaction::get_all_by_order_id($order->id) as $txn) {
            $line = $by_product[(int) $txn->product_id] ?? null;
            if (!$line instanceof MeprOrderQuoteLine) {
                continue;
            }

            $line->apply_to($txn);

            $existing = $txn->get_meta('_mepr_cart_price_snapshot', true);
            $existing = is_array($existing) ? $existing : [];

            $inclusive = MeprCartTaxService::is_inclusive();
            // Exclusive complete passes the pre-tax quote amount. Inclusive complete
            // passes the listed (gross) line, which is amount + tax on the quote.
            $tax_base = $inclusive
                ? round((float) $line->amount + (float) $line->tax_amount, 2)
                : round((float) $line->amount, 2);

            MeprCartCheckoutService::write_price_snapshot(
                $txn,
                (float) ($existing['unit_price'] ?? $txn->amount),
                (float) ($existing['line_discount'] ?? 0),
                (string) ($existing['currency'] ?? ($txn->currency ?: MeprCurrencyService::get_active_currency())),
                !empty($existing['prorated']),
                [
                    'amount'          => $line->tax_amount,
                    'rate'            => $line->tax_rate,
                    'desc'            => $line->tax_desc,
                    'reversal'        => $line->tax_reversal_amount > 0.0,
                    'reversal_amount' => $line->tax_reversal_amount,
                    'inclusive'       => $inclusive,
                    'tax_base'        => $tax_base,
                ]
            );

            $txn->store();
        }
    }

    /**
     * Listed (pre-inclusive-net) line amounts for a charge-time basket calc.
     *
     * @param  array $totals Result from calculate_totals().
     * @return array Keyed by product_id.
     */
    private function listed_tax_items($totals)
    {
        $items = [];
        foreach ((array) ($totals['line_items'] ?? []) as $row) {
            $product_id = (int) ($row['product_id'] ?? 0);
            if ($product_id <= 0) {
                continue;
            }

            if (isset($row['line_base_gross'])) {
                $listed = (float) $row['line_base_gross'] - (float) ($row['line_discount_gross'] ?? 0);
            } else {
                $listed = (float) ($row['line_after_discount'] ?? 0);
            }

            if ($listed <= 0) {
                continue;
            }

            $items[$product_id] = [
                'qty'                 => max(1, (int) ($row['qty'] ?? 1)),
                'line_after_discount' => $listed,
            ];
        }

        return $items;
    }

    /**
     * Minimal submit quote so gateway attach helpers can set tax hooks + L2/L3.
     *
     * @param  array|null $priced Result from price_stripe_basket().
     * @param  array      $totals Result from calculate_totals().
     * @return MeprOrderQuote|null
     */
    private function quote_from_priced($priced, $totals)
    {
        if (!is_array($priced) || empty($priced['calculation_id']) || empty($priced['line_taxes'])) {
            return null;
        }

        $lines = [];
        $net   = 0.0;
        $tax   = 0.0;
        $first = true;

        foreach ((array) ($totals['line_items'] ?? []) as $row) {
            $product_id = (int) ($row['product_id'] ?? 0);
            if ($product_id <= 0 || !isset($priced['line_taxes'][$product_id])) {
                continue;
            }

            $lt      = $priced['line_taxes'][$product_id];
            $amount  = (float) ($lt['net_amount'] ?? 0);
            $tax_amt = (float) ($lt['amount'] ?? 0);
            $total   = $amount + $tax_amt;
            $net    += $amount;
            $tax    += $tax_amt;

            $lines[] = new MeprOrderQuoteLine(
                (string) $product_id,
                $product_id,
                $first ? MeprOrderQuoteLine::KIND_MAIN : MeprOrderQuoteLine::KIND_BUMP,
                $amount,
                $tax_amt,
                $total,
                (float) ($lt['rate'] ?? 0),
                (string) ($lt['desc'] ?? ''),
                (string) ($lt['class'] ?? 'standard'),
                (float) ($lt['reversal_amount'] ?? 0)
            );
            $first = false;
        }

        if ($lines === []) {
            return null;
        }

        try {
            return new MeprOrderQuote(
                MeprOrderQuote::ENGINE_STRIPE_AUTOMATIC,
                MeprOrderQuote::STAGE_SUBMIT,
                (string) $priced['calculation_id'],
                '',
                '',
                $lines,
                [
                    'net'   => round($net, 2),
                    'tax'   => round($tax, 2),
                    'total' => round($net + $tax, 2),
                ]
            );
        } catch (InvalidArgumentException $e) {
            return null;
        }
    }
}
