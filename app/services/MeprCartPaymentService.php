<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Gateway-routing service for cart checkout payments.
 *
 * Acts as a factory: resolves the active gateway, delegates all payment work
 * to a per-gateway handler (MeprCartPaymentHandlerInterface), and exposes a
 * stable public API to the controller.
 *
 * Open/Closed: adding a new gateway requires only a new handler class registered
 * via the 'mepr_cart_payment_handlers' filter — this service never changes.
 *
 * CRITICAL: Do NOT call $gateway->process_payment($txn) from cart.
 *           complete_cart_order() is the only cart completion path.
 *           Do NOT impact the legacy [mepr_signup] checkout flow.
 *
 * Coupon references are nullable type hints only — they never autoload, so
 * this file is safe in coupon-stripped builds. mepr:coupon-surface
 *
 * @see docs/mp-cart/cart-payment-service.md for full edge-case documentation.
 */
class MeprCartPaymentService
{
    // -------------------------------------------------------------------------
    // Gateway detection
    // -------------------------------------------------------------------------

    /**
     * Real gateways available for cart checkout.
     *
     * A gateway is offered only when it has a registered cart handler AND its per-gateway
     * "Enable for cart" setting is on. (The product-level "Customize Payment Methods" setting
     * still applies to the legacy [mepr_signup] checkout; this setting is cart-only.)
     *
     * @return MeprBaseRealGateway[]
     */
    public static function get_available_gateways(): array
    {
        // Only include gateways that have a registered cart handler AND are opted into the cart.
        // Unregistered gateways (PayPal, Square, etc.) continue to work in the legacy
        // [mepr_signup] flow — they are simply not offered in the cart UI.
        // Offline is offered for recurring carts too — legacy parity. Offline subscriptions don't
        // auto-bill; renewals are settled manually (MeprArtificialGateway::process_create_subscription).
        $gateways = [];
        foreach (MeprOptions::fetch()->payment_methods(false) as $pm) {
            if ($pm instanceof MeprBaseRealGateway && self::is_cart_capable($pm) && !empty($pm->settings->enable_for_cart)) {
                $gateways[] = $pm;
            }
        }

        return $gateways;
    }

    /**
     * Whether a gateway has a registered cart handler (e.g. Stripe, Offline).
     * Drives the admin UI: only cart-capable gateways can toggle "Enable for cart".
     *
     * @param  MeprBaseRealGateway $gateway The gateway instance.
     * @return boolean
     */
    public static function is_cart_capable(MeprBaseRealGateway $gateway): bool
    {
        return isset(self::registry()[get_class($gateway)]);
    }

    /**
     * Find a specific gateway by its instance ID, or return the first available one.
     * Returns null when no real gateways are configured.
     *
     * @param  string|null $gateway_id Gateway instance ID to match, or null for the first available.
     * @return MeprBaseRealGateway|null
     */
    public static function get_active_gateway(?string $gateway_id = null): ?MeprBaseRealGateway
    {
        $gateways = self::get_available_gateways();
        if (empty($gateways)) {
            return null;
        }

        // A specific gateway was requested — match it EXACTLY. Never fall back to a
        // different gateway: returning the wrong one would let an order be confirmed
        // or refunded through a gateway it was never set up with.
        if ($gateway_id !== null && $gateway_id !== '') {
            foreach ($gateways as $gw) {
                if ($gw->id === $gateway_id) {
                    return $gw;
                }
            }
            return null;
        }

        // No specific gateway requested — default to the first available
        // (single-gateway auto-select, or initiate with no explicit selection).
        return $gateways[0];
    }

    /**
     * True when the selected (or only) gateway is offline.
     *
     * @param  string|null $gateway_id Gateway instance ID, or null for the first available.
     * @return boolean
     */
    public static function is_offline(?string $gateway_id = null): bool
    {
        return self::get_active_gateway($gateway_id) instanceof MeprArtificialGateway;
    }

    /**
     * True when the selected (or only) gateway supports off-session charging
     * (required for funnel upsells). Delegates to the gateway's handler.
     *
     * @param  string|null $gateway_id Gateway instance ID, or null for the first available.
     * @return boolean
     */
    public static function supports_upsells(?string $gateway_id = null): bool
    {
        $gateway = self::get_active_gateway($gateway_id);
        if (!$gateway) {
            return false;
        }
        $handler = self::handler_for($gateway);
        return $handler ? $handler->supports_off_session() : false;
    }

    /**
     * Config localized to cart-checkout.js.
     *
     * Keys:
     *   available_gateways — array of {id, key, label, stripe_key, manually_complete,
     *                         offline_payment_desc} — one entry per configured gateway
     */
    public static function get_js_config(): array
    {
        $gateways = [];
        foreach (self::get_available_gateways() as $gw) {
            $handler = self::handler_for($gw);
            if (!$handler) {
                continue;
            }
            $gateways[] = array_merge([
                'id'    => $gw->id,
                'key'   => $gw->key,
                'label' => !empty($gw->label) ? $gw->label : $gw->name,
            ], $handler->js_config());
        }
        return ['available_gateways' => $gateways];
    }

    /**
     * Build the thank-you page URL for a completed or pending order.
     * Public so the controller can use it for the free-checkout and idempotent paths.
     *
     * @param  MeprOrder   $order        The order to link to.
     * @param  MeprOptions $options      The options instance.
     * @param  array       $extra_params Extra query args appended to the URL.
     * @return string
     */
    public static function build_thankyou_url(MeprOrder $order, MeprOptions $options, array $extra_params = []): string
    {
        $base = MeprHooks::apply_filters(
            'mepr_thankyou_page_url',
            $options->thankyou_page_url(),
            [
                'transaction_id' => (int) $order->primary_transaction_id,
                'trans_num' => $order->trans_num,
            ]
        );
        return add_query_arg(
            array_merge([
                'order_id' => $order->id,
                'trans_num' => $order->trans_num,
            ], $extra_params),
            $base
        );
    }

    // -------------------------------------------------------------------------
    // Public payment API — delegates to gateway handler
    // -------------------------------------------------------------------------

    /**
     * Build the payment-step mount config for the active gateway WITHOUT creating an
     * order or gateway intent. Called when the payment step becomes active; the order +
     * intent are deferred to Pay Now (initiate_payment()). Same preamble requirements as
     * initiate_payment(), minus free-checkout (the controller handles $0 separately).
     *
     * @param  integer         $user_id    The buyer's user ID (0 for guests).
     * @param  MeprCartSession $session    The active cart session.
     * @param  array           $totals     Calculated totals from calculate_totals().
     * @param  boolean         $save_card  Whether the payment method should be stored for reuse.
     * @param  MeprCoupon|null $coupon     The applied coupon, or null.
     * @param  string          $gateway_id Gateway instance ID, or empty for the first available.
     * @return array<string, mixed>
     * @throws \Exception On unknown gateway.
     */
    public static function payment_config(
        int $user_id,
        MeprCartSession $session,
        array $totals,
        bool $save_card,
        ?MeprCoupon $coupon,
        string $gateway_id = ''
    ): array {
        return self::resolve_handler($gateway_id)->prepare($user_id, $session, $totals, $save_card, $coupon);
    }

    /**
     * Initiate payment for a cart order.
     * Controller must call this after: nonce, anti-fraud, login, session/items
     * validation, unavailable-items guard, totals calc, free-checkout detection,
     * and save_card resolution.
     *
     * @param  integer         $user_id       The buyer's user ID.
     * @param  MeprCartSession $session       The active cart session.
     * @param  array           $totals        Calculated totals from calculate_totals().
     * @param  boolean         $save_card     Whether the payment method should be stored for reuse.
     * @param  MeprCoupon|null $coupon        The applied coupon, or null.
     * @param  array           $checkout_data Persisted checkout data for the session.
     * @param  string          $gateway_id    Gateway instance ID, or empty for the first available.
     * @return array<string, mixed>
     * @throws \Exception On setup failure or unknown gateway.
     */
    public static function initiate_payment(
        int $user_id,
        MeprCartSession $session,
        array $totals,
        bool $save_card,
        ?MeprCoupon $coupon,
        array $checkout_data,
        string $gateway_id = ''
    ): array {
        $handler = self::resolve_handler($gateway_id);

        // Shared order resolution: one pending order per cart session across all gateways.
        $order = self::resolve_or_create_order($session, $user_id, $handler->gateway_id(), $coupon, $checkout_data, $totals);

        return $handler->initiate($order, $user_id, $session, $totals, $save_card, $coupon, $checkout_data);
    }

    /**
     * Reuse the cart session's existing pending order (any gateway) or create one; re-tag the
     * gateway and apply totals. Single source of truth for the cart order lifecycle.
     *
     * @param  MeprCartSession $session       The active cart session.
     * @param  integer         $user_id       The buyer's user ID.
     * @param  string          $gateway_id    Gateway instance ID to tag the order with.
     * @param  MeprCoupon|null $coupon        The applied coupon, or null.
     * @param  array           $checkout_data Passed by reference so the caller sees the persisted order_id.
     * @param  array           $totals        Calculated totals from calculate_totals().
     * @return MeprOrder
     */
    public static function resolve_or_create_order(
        MeprCartSession $session,
        int $user_id,
        string $gateway_id,
        ?MeprCoupon $coupon,
        array &$checkout_data,
        array $totals
    ): MeprOrder {
        $order_id = isset($checkout_data['order_id']) ? (int) $checkout_data['order_id'] : 0;
        $order    = null;

        if ($order_id > 0) {
            $candidate = new MeprOrder($order_id);
            // Pending + same buyer only — a forged/stale order_id must not attach to another user.
            if (
                (int) $candidate->id > 0
                && $candidate->status === MeprOrder::$pending_str
                && (int) $candidate->user_id === (int) $user_id
            ) {
                $order = $candidate;
            }
        }

        if ($order instanceof MeprOrder) {
            // Re-tag: the order may have been created under a different gateway (method switch).
            $order->gateway = $gateway_id;

            // The coupon can change AFTER the pending order was created (apply/remove coupon
            // only touches checkout_data). Re-apply it to the order and its line items so
            // coupon attribution + trial setup match the final cart — create_cart_order only
            // does this for a brand-new order. subscr_id/token/cc_last4 are left to the webhook.
            if ($coupon instanceof MeprCoupon) {
                $order->coupon_id   = $coupon->ID;
                $order->coupon_code = $coupon->post_title;
            } else {
                $order->coupon_id   = 0;
                $order->coupon_code = '';
            }

            // A prior Pay Now can leave a header with no lines (throw after store()).
            // Rebuild those lines on this same authorized order instead of inserting another.
            $existing_txns = MeprTransaction::get_all_by_order_id($order->id);
            if (empty($existing_txns)) {
                MeprCartCheckoutService::populate_cart_order_lines($order, $session, $user_id, $gateway_id, $coupon);
            } else {
                self::reapply_coupon_to_order_lines($order, $coupon);

                // Drop the coupon from the order header when no line kept it (product-specific coupon
                // whose eligible product is no longer in the cart) — apply_totals below persists it.
                MeprCartCheckoutService::reconcile_order_coupon($order);
            }
        } else {
            $order                     = MeprCartCheckoutService::create_cart_order($session, $user_id, $gateway_id, $coupon);
            $checkout_data['order_id'] = $order->id;
            MeprCartCheckoutService::save_checkout_data($session, $checkout_data);
        }

        // Persist checkout data on the order so completion can read billing/VAT when the customer
        // session is gone — e.g. admin "Mark as Complete" for offline orders — keeping per-transaction
        // tax correct (complete_cart_order falls back to this meta when no session is present).
        $order->update_meta('_mepr_checkout_data', wp_json_encode($checkout_data));

        self::apply_totals($order, $totals);

        return $order;
    }

    /**
     * Apply the calculated totals to the order and persist. Shared by all handlers.
     *
     * @param  MeprOrder $order  The order to update.
     * @param  array     $totals Calculated totals from calculate_totals().
     * @return void
     */
    private static function apply_totals(MeprOrder $order, array $totals): void
    {
        $order->subtotal       = $totals['subtotal'];
        $order->discount_total = $totals['discount_total'];
        $order->tax_total      = $totals['tax_total'];
        $order->shipping_total = $totals['shipping_total'];
        $order->total          = $totals['grand_total'];
        $order->store();
    }

    /**
     * Re-apply the current coupon to a reused pending order's transactions and subscriptions.
     *
     * Reuses the model load_product_vars() — the same methods prepare_transaction() uses — so the
     * coupon math, discount and trial-override stay identical (no duplicated logic). A null coupon
     * clears the discount/trial back to product defaults. Only pending (uncharged) orders reach here.
     *
     * @param  MeprOrder       $order  The pending order whose lines are re-priced.
     * @param  MeprCoupon|null $coupon The coupon to apply, or null to clear.
     * @return void
     */
    private static function reapply_coupon_to_order_lines(MeprOrder $order, ?MeprCoupon $coupon): void
    {
        $code = $coupon instanceof MeprCoupon ? $coupon->post_title : null;
        $txns = MeprTransaction::get_all_by_order_id($order->id);

        // Usage-limit allocation (#3647): re-resolve which units the coupon may discount, using
        // the same pricing/ranking as the preview and order creation.
        $allocation = null;
        if ($coupon instanceof MeprCoupon) {
            $items = [];
            foreach ($txns as $t) {
                $items[(int) $t->product_id] = ['qty' => max(1, (int) $t->get_meta('_mepr_quantity', true))];
            }
            $allocation = MeprCartCheckoutService::resolve_coupon_allocation(
                $items,
                $coupon,
                MeprCurrencyService::get_active_currency(),
                new MeprUser((int) $order->user_id)
            );
        }

        $order_currency = !empty($order->currency)
            ? strtoupper((string) $order->currency)
            : MeprCurrencyService::get_active_currency();
        foreach ($txns as $txn) {
            $product = new MeprProduct((int) $txn->product_id);
            if (empty($product->ID)) {
                continue;
            }

            $qty   = max(1, (int) $txn->get_meta('_mepr_quantity', true));
            $units = $coupon instanceof MeprCoupon
                ? ($allocation === null ? $qty : (int) ($allocation[(int) $txn->product_id] ?? 0))
                : 0;

            // Same keep/strip rule as order creation: no allocated units (or an inert coupon)
            // means the line gets no coupon in any form — the cap covers renewal benefits too.
            $sub         = (int) $txn->subscription_id > 0 ? $txn->subscription() : null;
            $is_prorated = $sub instanceof MeprSubscription && $sub->prorated_trial;
            $line_code   = MeprCartCheckoutService::line_keeps_coupon($product, $coupon, $units) ? $code : null;

            // Preserve the type/flow captured at order creation — load_product_vars + store must
            // not reset these to model defaults (which would mislabel digital/physical as membership).
            $orig_product_type = $txn->product_type;
            $orig_flow_type    = $txn->flow_type;

            // Sets coupon_id + discounted subtotal; the final qty/amount is recomputed at completion.
            $txn->load_product_vars($product, $line_code, true);

            $txn->product_type = $orig_product_type;
            $txn->flow_type    = $orig_flow_type;

            // Re-normalize to the line's today-charge — load_product_vars resets trial lines to
            // the recurring price; same shared basis as order creation and the preview. The
            // coupon change also refreshes the frozen price snapshot (a buyer action re-freezes).
            $active_currency = MeprCurrencyService::get_active_currency();
            $line_pricing    = null;
            if (!$is_prorated) {
                $line_pricing = MeprCartCheckoutService::normalize_txn_amount($txn, $product, $qty, $coupon, $units, $active_currency);
            }

            // Re-apply tax for the new line charge using the frozen rate when present.
            $checkout_raw = $order->get_meta('_mepr_checkout_data', true);
            $checkout_arr = is_string($checkout_raw) ? json_decode($checkout_raw, true) : [];
            if (!is_array($checkout_arr)) {
                $checkout_arr = [];
            }
            $billing    = isset($checkout_arr['billing']) && is_array($checkout_arr['billing']) ? $checkout_arr['billing'] : [];
            $order_user = (int) $order->user_id > 0 ? new MeprUser((int) $order->user_id) : null;
            $tax_freeze = MeprCartCheckoutService::apply_line_tax($txn, (float) $txn->amount, $billing, $order_user, true);

            $txn->store();

            if (!$is_prorated && is_array($line_pricing)) {
                MeprCartCheckoutService::write_price_snapshot(
                    $txn,
                    $line_pricing['unit_price'],
                    $line_pricing['line_discount'],
                    $active_currency,
                    false,
                    $tax_freeze
                );
            } elseif ($tax_freeze !== null) {
                $snap = $txn->get_meta('_mepr_cart_price_snapshot', true);
                if (is_array($snap)) {
                    MeprCartCheckoutService::write_price_snapshot(
                        $txn,
                        (float) ($snap['unit_price'] ?? 0),
                        (float) ($snap['line_discount'] ?? 0),
                        (string) ($snap['currency'] ?? $active_currency),
                        !empty($snap['prorated']),
                        $tax_freeze
                    );
                }
            }

            // Units the coupon discounts on this line — completion honors it, counting sums it.
            if ((int) $txn->coupon_id > 0) {
                $txn->update_meta('_mepr_coupon_units', $units);
            } else {
                $txn->delete_meta('_mepr_coupon_units');
            }

            // Recurring line: re-run the trial override so a $0/partial first-payment coupon yields
            // the right trial fields the SetupIntent webhook (create_sub) relies on.
            if ($sub instanceof MeprSubscription) {
                $sub->load_product_vars($product, $line_code, true);
                $sub->maybe_prorate();
                MeprCartCheckoutService::apply_currency_trial($sub);
                $sub->store();
            }

            // The coupon may have changed, so re-save (or clear) the proration before the coupon.
            if ($is_prorated) {
                MeprCartCheckoutService::save_prorated_full($txn, $product, $order_user, $order_currency);
            }
        }
    }

    /**
     * Confirm and complete payment.
     *
     * Returns:
     *   ['redirect' => URL]                    — success
     *   ['redirect' => URL, 'pending' => true] — offline manually_complete
     *   ['error' => msg, 'status' => int]      — failure
     *
     * @param  MeprOrder $order     The order being paid.
     * @param  array     $post_data Sanitized POST data from the Pay Now request.
     * @return array<string, mixed>
     */
    public static function confirm_payment(MeprOrder $order, array $post_data): array
    {
        try {
            // The order's gateway (set by initiate()) is the single source of truth.
            $order_gateway_id = (string) $order->gateway;

            // Guard: never complete an order through a gateway other than the one it
            // was set up with. If the user's selected gateway no longer matches the
            // order (e.g. stale tab, gateway switched after setup), reject rather than
            // silently running the wrong handler.
            $selected_gateway_id = isset($post_data['gateway_id'])
                ? sanitize_text_field((string) $post_data['gateway_id'])
                : '';
            if ($selected_gateway_id !== '' && $selected_gateway_id !== $order_gateway_id) {
                return [
                    'error'  => __('Your selected payment method does not match this order. Please refresh the page and try again.', 'memberpress'),
                    'status' => 409,
                ];
            }

            return self::resolve_handler($order_gateway_id)->confirm($order, $post_data);
        } catch (\Throwable $e) {
            // Once completion has started, a retry settles this order, so the page polls instead of offering Pay.
            $stored = new MeprOrder((int) $order->id);
            if ($stored->is_complete() || MeprCartCheckoutService::completion_started($stored)) {
                MeprUtils::debug_log('Cart order ' . $order->id . ' failed after payment: ' . $e->getMessage());
                return MeprCartCheckoutService::order_processing_result($stored);
            }

            // A PHP error's message can name internal classes and paths, so only an Exception's is shown.
            if (!$e instanceof \Exception) {
                MeprUtils::debug_log('Cart order ' . $order->id . ' confirm failed: ' . $e->getMessage());
                return [
                    'error'  => __('Something went wrong while placing your order. Please try again.', 'memberpress'),
                    'status' => 500,
                ];
            }

            return [
                'error' => $e->getMessage(),
                'status' => 500,
            ];
        }
    }

    /**
     * Process a refund through the active gateway.
     * Offline: no API call — skips gateway, marks transactions refunded.
     * A failure raised as an exception carries it under `exception`.
     *
     * @param  MeprOrder    $order          The order to refund.
     * @param  integer|null $transaction_id Line transaction ID for a per-line refund, or null for order-level.
     * @param  float|null   $amount         Partial amount, or null for a full refund.
     * @param  string       $reason         Admin-entered refund reason.
     * @return array<string, mixed>
     */
    public static function process_refund(
        MeprOrder $order,
        ?int $transaction_id = null,
        ?float $amount = null,
        string $reason = ''
    ): array {
        try {
            return MeprGatewayActionService::synchronized(
                MeprGatewayActionService::cart_refund_locks((int) $order->id, $transaction_id),
                function () use ($order, $transaction_id, $amount, $reason) {
                    $order->load_from_array((array) MeprOrder::get_one((int) $order->id));
                    $txns = null === $transaction_id
                        ? MeprTransaction::get_all_by_order_id($order->id)
                        : [new MeprTransaction($transaction_id)];

                    foreach ($txns as $txn) {
                        MeprGatewayActionService::check_refund_marker($txn);
                    }

                    return self::resolve_handler((string) $order->gateway)
                        ->refund($order, $transaction_id, $amount, $reason);
                }
            );
        } catch (\Exception $e) {
            return [
                'success'   => false,
                'error'     => $e->getMessage(),
                'exception' => $e,
            ];
        }
    }

    /**
     * Whether the selected cart handler sends a refund request for this line.
     *
     * @param  MeprOrder       $order The cart order.
     * @param  MeprTransaction $txn   The payment line.
     * @return boolean
     */
    public static function refund_calls_gateway(MeprOrder $order, MeprTransaction $txn): bool
    {
        return !(self::resolve_handler((string) $order->gateway) instanceof MeprOfflineCartService)
            && !MeprCartCheckoutService::refund_skips_gateway($txn);
    }

    /**
     * Whether an enabled cart gateway has a local offline refund handler.
     *
     * @param  string $gateway_id The gateway instance id.
     * @return boolean
     */
    public static function has_local_refund_handler(string $gateway_id): bool
    {
        $gateway = self::get_active_gateway($gateway_id);

        return $gateway && self::handler_for($gateway) instanceof MeprOfflineCartService;
    }

    // -------------------------------------------------------------------------
    // Handler resolution
    // -------------------------------------------------------------------------

    /**
     * The gateway-class → handler-class registry.
     * New gateways register via 'mepr_cart_payment_handlers' — no changes to this
     * service required (Open/Closed Principle).
     *
     * @return array<class-string, class-string>
     */
    private static function registry(): array
    {
        return MeprHooks::apply_filters('mepr_cart_payment_handlers', [
            MeprStripeGateway::class     => MeprStripeCartService::class,
            MeprArtificialGateway::class => MeprOfflineCartService::class,
        ]);
    }

    /**
     * Instantiate the handler for a specific gateway instance, or null if none registered.
     *
     * @param  MeprBaseRealGateway $gateway The gateway instance.
     * @return MeprCartPaymentHandlerInterface|null
     */
    private static function handler_for(MeprBaseRealGateway $gateway): ?MeprCartPaymentHandlerInterface
    {
        $handler_class = self::registry()[get_class($gateway)] ?? null;

        if (!$handler_class || !class_exists($handler_class)) {
            return null;
        }

        return new $handler_class($gateway);
    }

    /**
     * Saved payment methods usable in the current checkout (Stripe-only concept) — filtered to the
     * active-currency Stripe customer (GAP-MC-3). Empty when no Stripe handler is active.
     *
     * @param  integer $user_id The buyer.
     * @return array The display rows (id, brand, last4, exp, is_default, token).
     */
    public static function saved_methods_for_display(int $user_id): array
    {
        // Saved cards are a Stripe concept — find the Stripe handler among the available
        // gateways (never the "default first" gateway, which may be offline).
        foreach (self::get_available_gateways() as $gateway) {
            $handler = self::handler_for($gateway);
            if ($handler instanceof MeprStripeCartService) {
                return $handler->get_saved_methods($user_id);
            }
        }

        return [];
    }

    /**
     * Resolve the handler for the specified gateway (or first available).
     *
     * @param  string $gateway_id Gateway instance ID, or empty for the first available.
     * @return MeprCartPaymentHandlerInterface
     * @throws \Exception When no gateway is configured or no handler is registered.
     */
    private static function resolve_handler(string $gateway_id = ''): MeprCartPaymentHandlerInterface
    {
        $gateway = self::get_active_gateway($gateway_id ?: null);

        if (!$gateway) {
            throw new \Exception(esc_html__('No payment gateway is configured. Please contact the site administrator.', 'memberpress'));
        }

        $handler = self::handler_for($gateway);

        if (!$handler) {
            throw new \Exception(
                esc_html(
                    sprintf(
                        // Translators: %s: gateway class name.
                        __('No cart payment handler registered for gateway: %s', 'memberpress'),
                        get_class($gateway)
                    )
                )
            );
        }

        return $handler;
    }
}
