<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Core business logic service for cart checkout.
 *
 * Handles order creation, totals calculation, checkout data persistence,
 * and processing lock enforcement. This is a static service class following
 * the same pattern as MeprCartSessionService.
 *
 * Architecture rules enforced here:
 *   - 1 MeprOrder per cart checkout (order_type = 'cart')
 *   - 1 MeprTransaction per cart item regardless of quantity
 *   - mepr_txn_store fires for every transaction (via MeprTransaction::store())
 *   - mepr_account_is_active fires via MeprActiveInactiveHooksCtrl on completion
 *   - _mepr_quantity meta stored only when qty > 1; amount = unit_price * qty
 *   - _mepr_cart_origin = 1 on every cart transaction
 *   - Processing lock prevents double-completion of an order
 *   - Correct txn_type assigned: membership→cart_payment, digital→digital_payment, physical→physical_payment
 *
 * @see MeprCartSessionService for session management
 * @see MeprCheckoutCtrl::prepare_transaction() for per-product transaction preparation
 */
class MeprCartCheckoutService
{
    /**
     * Order meta set when a paid order's completion starts; deleted once it is complete.
     */
    public const COMPLETION_STARTED_META = '_mepr_cart_completion_started';

    /**
     * Order meta holding lines that finished before a completion attempt threw.
     */
    public const COMPLETED_LINES_META = '_mepr_cart_completed_lines';

    /**
     * Transaction meta holding a coupon line's proration before the coupon, in the order's currency.
     */
    public const PRORATED_FULL_META = '_mepr_cart_prorated_full';

    // -------------------------------------------------------------------------
    // Order creation
    // -------------------------------------------------------------------------

    /**
     * Create a cart order from the current session.
     *
     * Creates 1 MeprOrder with order_type='cart' and 1 MeprTransaction per cart item.
     * Sets _mepr_cart_origin=1 on all transactions. Sets _mepr_quantity meta when qty > 1.
     * Assigns correct txn_type based on product type. Sets primary_transaction_id to the
     * first transaction created.
     *
     * @param  MeprCartSession $session    The cart session.
     * @param  integer         $user_id    The WordPress user ID of the purchaser.
     * @param  string          $gateway_id The payment gateway identifier (e.g. 'stripe', 'free').
     * @param  MeprCoupon|null $coupon     Optional coupon to apply to all eligible items.
     * @return MeprOrder The newly created order.
     * @throws \Exception If a transaction or subscription cannot be created.
     */
    public static function create_cart_order(
        MeprCartSession $session,
        int $user_id,
        string $gateway_id,
        ?MeprCoupon $coupon = null
    ): MeprOrder {
        $active_currency = MeprCurrencyService::get_active_currency();

        // 1. Create the order record.
        $order             = new MeprOrder();
        $order->order_type = MeprOrder::$cart_type_str;
        $order->gateway    = $gateway_id;
        $order->user_id    = $user_id;
        $order->status     = MeprOrder::$pending_str;
        // Record the charge currency (#3646 pattern; empty/legacy rows assume primary).
        $order->currency   = $active_currency;

        if ($coupon instanceof MeprCoupon) {
            $order->coupon_id   = $coupon->ID;
            $order->coupon_code = $coupon->post_title;
        }

        // Initial store to get the order ID.
        $order->store();

        // Pin the pending order to this session immediately so a later throw (line
        // creation, tax, etc.) does not orphan the header — the next Pay Now reuses it.
        $checkout_data             = self::get_checkout_data($session);
        $checkout_data['order_id'] = (int) $order->id;
        self::save_checkout_data($session, $checkout_data);

        // Record tax-enabled state + inclusive/exclusive at order time for historical accuracy.
        $order->update_meta('_mepr_tax_enabled', get_option('mepr_calculate_taxes') ? 1 : 0);
        $order->update_meta('_mepr_tax_inclusive', MeprCartTaxService::is_inclusive() ? 1 : 0);

        self::populate_cart_order_lines($order, $session, $user_id, $gateway_id, $coupon);

        return $order;
    }

    /**
     * Create transactions (and subscriptions) for the current cart on an existing pending order.
     *
     * Used for a brand-new header and for retrying a pending order that was stored before
     * line creation finished. Caller must authorize the order (pending + same user).
     *
     * @param MeprOrder       $order      The pending cart order to attach lines to.
     * @param MeprCartSession $session    The cart session.
     * @param integer         $user_id    The buyer.
     * @param string          $gateway_id The payment gateway.
     * @param MeprCoupon|null $coupon     The applied coupon, if any.
     *
     * @throws \Exception When the cart holds more than one plan from the same group.
     */
    public static function populate_cart_order_lines(
        MeprOrder $order,
        MeprCartSession $session,
        $user_id,
        $gateway_id,
        $coupon = null
    ) {
        $active_currency = MeprCurrencyService::get_active_currency();

        // 2. Process each cart item.
        $items         = MeprCartSessionService::get_items($session);
        $first_txn_id  = 0;
        $item_index    = 0;
        $checkout_data = self::get_checkout_data($session);
        $billing       = isset($checkout_data['billing']) && is_array($checkout_data['billing'])
            ? $checkout_data['billing']
            : [];
        $order_user    = $user_id > 0 ? new MeprUser($user_id) : null;

        // Use checkout billing as the source for subscription-line pricing,
        // rather than a missing or stale address in the buyer's saved profile.
        if ($user_id > 0 && !empty($billing)) {
            self::sync_billing_to_user_meta((int) $user_id, $billing, true);
        }

        // One basket for the whole order so freeze matches sidebar apportionment.
        if (
            MeprStripeGateway::use_automatic_tax()
            && !empty($billing['country'])
            && MeprCartTaxService::remembered_line_tax((int) array_key_first($items) ?: 0) === null
        ) {
            self::calculate_totals(
                $items,
                (string) ($billing['country'] ?? ''),
                (string) ($billing['state'] ?? ''),
                (string) ($billing['postcode'] ?? ''),
                (string) ($billing['city'] ?? ''),
                (string) ($billing['street'] ?? ''),
                $coupon,
                $active_currency,
                $order_user
            );
        }

        // Usage-limit allocation (#3647): which units of which lines the coupon may discount.
        // Same pricing/ranking helper as the preview, so charge and preview can never diverge.
        $allocation = null;
        if ($coupon instanceof MeprCoupon) {
            list(, $allocation) = self::price_lines_and_allocate(
                $items,
                $coupon,
                $active_currency,
                $order_user
            );
        }

        // Safety net: two lines from the same group can't both become the resulting plan.
        // Add-to-cart (check_group_conflict) normally prevents this; this guards merged/stale sessions.
        $seen_groups = [];
        foreach (array_keys($items) as $pid) {
            $pid = (int) $pid;
            $gid = (int) get_post_meta($pid, MeprProduct::$group_id_str, true);
            if ($gid > 0) {
                if (isset($seen_groups[$gid])) {
                    throw new \Exception(
                        esc_html(
                            sprintf(
                                // phpcs:ignore Squiz.Commenting.BlockComment.SingleLine -- WP translators comment
                                /* translators: 1: plan already in the cart, 2: other plan in the same group */
                                __('Your cart has more than one plan from the same group (%1$s and %2$s). Please remove one before checking out.', 'memberpress'),
                                get_the_title($seen_groups[$gid]),
                                get_the_title($pid)
                            )
                        )
                    );
                }
                $seen_groups[$gid] = $pid;
            }
        }

        foreach ($items as $product_id => $item_data) {
            ++$item_index;
            $product_id = (int) $product_id;
            $qty        = (int) ($item_data['qty'] ?? 1);
            $product    = new MeprProduct($product_id);

            // Use prepare_transaction() with $store=false so we can configure all fields
            // (txn_type, qty, meta) before the single store() call that fires mepr_txn_store.
            list($txn, $sub) = MeprCheckoutCtrl::prepare_transaction(
                $product,
                $order->id,
                $user_id,
                $gateway_id,
                $coupon instanceof MeprCoupon ? $coupon : false,
                false // Do NOT store yet — we configure first.
            );

            // Cart-aware one-time override: add-ons (e.g. gifting) can force a recurring
            // item to one-time per cart item. The subscription is still unstored here, so
            // dropping it prevents a real subscription from ever being created.
            $is_one_time = (bool) MeprHooks::apply_filters(
                'mepr_cart_item_is_one_time',
                $product->is_one_time_payment(),
                $product_id,
                $item_data,
                $session
            );
            if ($is_one_time) {
                $sub = null;
            }

            $is_prorated_line = $sub instanceof MeprSubscription && $sub->prorated_trial;

            // Usage-limit cap (#3647): units of this line the coupon may discount.
            $coupon_units = 0;
            if ((int) $txn->coupon_id > 0) {
                $coupon_units = $allocation === null ? $qty : (int) ($allocation[$product_id] ?? 0);

                if (!self::line_keeps_coupon($product, $coupon, $coupon_units)) {
                    // No allocation for this line — re-init pricing without the coupon (clears
                    // coupon_id and restores the full price; same re-init the reapply path uses).
                    $txn->load_product_vars($product, null, true);
                    if ($sub instanceof MeprSubscription) {
                        $sub->load_product_vars($product, null, true);
                        $sub->maybe_prorate();
                    }
                }
            }

            // Record the charge currency at the freeze point, like the order and subscription
            // (legacy creation paths predate multi-currency and never set it).
            $txn->currency = $active_currency;

            // Normalize the transaction to this line's today-charge — the same basis the preview
            // showed (load_product_vars leaves the recurring price on trial lines). Prorated U/D
            // lines keep their prepare_transaction amount; completion reconciles them from the sub.
            $line_pricing = null;
            if (!$is_prorated_line) {
                $line_pricing = self::normalize_txn_amount($txn, $product, $qty, $coupon, $coupon_units, $active_currency);
            }

            // 3. Store the subscription if one was created (recurring product).
            // Subscription must be stored before the transaction so $txn->subscription_id can be set.
            if ($sub instanceof MeprSubscription) {
                // The upgrade/downgrade proration is already applied: prepare_transaction() ran
                // load_product_vars + maybe_prorate (legacy parity). Do NOT re-run maybe_prorate
                // here — it is not idempotent and would consume the prorated trial as if it were
                // a product trial, subtracting the old-sub credit twice (undercharging).
                // Record the charge currency on the subscription (#3646; empty = assume primary,
                // so legacy subscriptions need no backfill).
                $sub->currency = $active_currency;
                self::apply_currency_trial($sub);

                $sub->store();

                if (empty($sub->id)) {
                    throw new \Exception(esc_html__('Sorry, we were unable to create a subscription.', 'memberpress'));
                }

                $txn->subscription_id = $sub->id;
            }

            // 4. Set product_type and flow_type; txn_type stays at model default 'payment'.
            // Blank/missing type (pre-cart develop products) and cart-off both resolve to membership.
            $txn->product_type = $product->effective_type();
            $txn->flow_type    = MeprTransaction::$flow_type_cart_str;

            // 6. Assign a unique trans_num before store(): order_trans_num-item_index (e.g. mp-ord-abc123-1).
            $txn->trans_num = $order->trans_num . '-' . $item_index;

            // Freeze tax at creation from session billing (same rate completion will honor).
            $line_charge = (float) $txn->amount;
            $tax_freeze  = self::apply_line_tax($txn, $line_charge, $billing, $order_user, false);

            // 7. Store the transaction ONCE — this fires mepr_txn_store exactly once per item.
            $txn->store();

            if (empty($txn->id)) {
                if ($sub instanceof MeprSubscription) {
                    $sub->destroy();
                }
                throw new \Exception(esc_html__('Sorry, we were unable to create a transaction.', 'memberpress'));
            }

            // 8. Set meta AFTER store() so we have a valid $txn->id for the meta table.
            // _mepr_cart_origin: companion flag to flow_type='cart' (the canonical
            // cart-detection in core), kept so add-ons and tests that read it keep working.
            $txn->update_meta('_mepr_cart_origin', 1);
            if ($qty > 1) {
                $txn->update_meta('_mepr_quantity', $qty);
            }
            if ((int) $txn->coupon_id > 0) {
                // Units this coupon discounts on this line (#3647) — completion honors it and
                // usage counting sums it.
                $txn->update_meta('_mepr_coupon_units', $coupon_units);
            }
            if ($is_prorated_line) {
                self::save_prorated_full($txn, $product, $order_user, $active_currency);
            }

            // Prices + tax freeze at order creation: pending displays and completion recompute
            // read this snapshot (tax rate is not looked up again when frozen).
            if ($line_pricing !== null) {
                self::write_price_snapshot($txn, $line_pricing['unit_price'], $line_pricing['line_discount'], $active_currency, false, $tax_freeze);
            } else {
                self::write_price_snapshot($txn, (float) MeprCurrencyService::get_product_price($product_id, $active_currency), 0.0, $active_currency, true, $tax_freeze);
            }

            // Let add-ons persist their cart-item meta onto the transaction so it survives to
            // completion regardless of path (place_order or webhook). E.g. gifting persists
            // gift_intent so create_gift can register the gift without relying on $_POST.
            MeprHooks::do_action('mepr_cart_transaction_created', $txn, $item_data, $session);

            // 8. Track the first transaction for primary_transaction_id.
            if ($first_txn_id === 0) {
                $first_txn_id = (int) $txn->id;
            }
        }

        // Drop the coupon from the order header when no line kept it (e.g. a product-specific
        // coupon whose only eligible product was removed before checkout).
        self::reconcile_order_coupon($order);

        // 7. Persist the primary transaction reference.
        if ($first_txn_id > 0) {
            $order->primary_transaction_id = $first_txn_id;
            $order->store();
        }
    }

    // -------------------------------------------------------------------------
    // Order completion
    // -------------------------------------------------------------------------

    /**
     * Mark a cart order and its transactions as settled.
     *
     * Re-reads the stored status, then guards against double-processing via is_complete() and
     * is_processing(). The processing flag is removed in a finally block, so a throw never leaves
     * the order locked; a retry skips lines that already finished.
     *
     * Settles every transaction — complete, or a confirmation for a $0 free trial — which fires
     * mepr_txn_store and mepr_account_is_active via MeprActiveInactiveHooksCtrl.
     *
     * @param  MeprOrder $order         The order to complete.
     * @param  string    $charge_id     Optional payment gateway charge/transaction ID.
     * @param  boolean   $defer_receipt Allow deferring the receipt for funnel upsells. False (admin
     *                                  manual completion) sends immediately — the funnel window has passed.
     * @return boolean True if the order was successfully completed, false if already complete or processing.
     */
    public static function complete_cart_order(MeprOrder $order, string $charge_id = '', bool $defer_receipt = true): bool
    {
        // The webhook and Pay can race, so the status loaded earlier in this request may be stale.
        self::refresh_order_status($order);

        // Processing lock — prevent double-completion.
        if ($order->is_complete() || $order->is_processing()) {
            return false;
        }

        // Set processing lock against concurrent calls (expires if this request crashes).
        $order->start_processing();

        try {
            self::run_cart_order_completion($order, $charge_id, $defer_receipt);
        } finally {
            // Release even on a throw, or every webhook retry finds the order locked.
            $order->delete_meta('processing');
        }

        return true;
    }

    /**
     * Wait briefly for a concurrent completion of the order to finish.
     *
     * Returns a freshly loaded order; callers check is_complete() on it. The
     * `mepr_cart_order_completion_wait` filter sets the wait in seconds (default 10, capped at 30).
     *
     * @param  MeprOrder $order The order another request may be completing.
     * @return MeprOrder
     */
    public static function await_order_completion(MeprOrder $order): MeprOrder
    {
        $timeout  = (float) MeprHooks::apply_filters('mepr_cart_order_completion_wait', 10, $order);
        $deadline = microtime(true) + min(30.0, max(0.0, $timeout));

        $order = new MeprOrder((int) $order->id);
        while (!$order->is_complete() && $order->is_processing() && microtime(true) < $deadline) {
            usleep(250000);
            $order = new MeprOrder((int) $order->id);
        }

        return $order;
    }

    /**
     * Finish an order whose completion lock another request held.
     *
     * Waits for that request; if it released the lock without completing (it threw), the
     * payment is already confirmed, so completion is retried here once.
     *
     * @param  MeprOrder $order     The order that lost the completion lock.
     * @param  string    $charge_id Gateway charge/transaction ID for the retry.
     * @return MeprOrder The freshly loaded order.
     */
    public static function settle_locked_order(MeprOrder $order, string $charge_id = ''): MeprOrder
    {
        $order = self::await_order_completion($order);

        if (!$order->is_complete() && !$order->is_processing()) {
            self::complete_paid_order($order, $charge_id);
            $order = new MeprOrder((int) $order->id);
        }

        return $order;
    }

    /**
     * Complete an order whose payment is already confirmed.
     *
     * A throw is logged, not surfaced, so the page polls this order instead of offering Pay again.
     *
     * @param  MeprOrder $order     The paid order.
     * @param  string    $charge_id Gateway charge/transaction ID.
     * @return boolean|null True if completed here, false if completed or held elsewhere, null if left pending.
     */
    public static function complete_paid_order(MeprOrder $order, string $charge_id = ''): ?bool
    {
        try {
            return self::complete_cart_order($order, $charge_id);
        } catch (\Throwable $e) {
            MeprUtils::debug_log('Cart order ' . $order->id . ' completion failed after payment: ' . $e->getMessage());

            // A throw after the order was stored complete (e.g. from the receipt) lets the caller finish.
            return (new MeprOrder((int) $order->id))->is_complete() ? false : null;
        }
    }

    /**
     * Complete a paid order, settling it when another request holds or released its lock.
     *
     * @param  MeprOrder $order     The paid order.
     * @param  string    $charge_id Gateway charge/transaction ID.
     * @param  boolean   $backfill  Backfill completion events when another request completed the order.
     * @return MeprOrder|array The complete order, or the retryable 409 result while it is still settling.
     */
    public static function finish_paid_order(MeprOrder $order, string $charge_id = '', bool $backfill = false)
    {
        $completed = self::complete_paid_order($order, $charge_id);
        if ($completed === null) {
            return self::order_processing_result($order);
        }
        if ($completed) {
            return $order;
        }

        $order = self::settle_locked_order($order, $charge_id);
        if (!$order->is_complete()) {
            return self::order_processing_result($order);
        }
        if ($backfill) {
            self::maybe_backfill_completion_events($order);
        }

        return $order;
    }

    /**
     * Whether the order's completion has started, which only happens after its payment was confirmed.
     *
     * @param  MeprOrder $order The order to check.
     * @return boolean
     */
    public static function completion_started(MeprOrder $order): bool
    {
        return !empty($order->get_meta(self::COMPLETION_STARTED_META, true));
    }

    /**
     * The retryable result for an order another request is still completing.
     *
     * @param  MeprOrder $order The order still being completed.
     * @return array<string, mixed>
     */
    public static function order_processing_result(MeprOrder $order): array
    {
        return [
            'error'      => __('Order is still processing. Please wait and try again.', 'memberpress'),
            'status'     => 409,
            'error_code' => 'order_processing',
            'order_id'   => (int) $order->id,
        ];
    }

    /**
     * Copy the stored status onto the in-memory order.
     *
     * @param  MeprOrder $order The order to refresh.
     * @return void
     */
    private static function refresh_order_status(MeprOrder $order): void
    {
        if (!(int) $order->id) {
            return;
        }

        $row = MeprOrder::get_one((int) $order->id);
        if ($row && isset($row->status)) {
            $order->status = $row->status;
        }
    }

    /**
     * Complete the order's transactions and the order itself, under the processing lock.
     *
     * @param  MeprOrder $order         The order to complete.
     * @param  string    $charge_id     Optional payment gateway charge/transaction ID.
     * @param  boolean   $defer_receipt Allow deferring the receipt for funnel upsells.
     * @return void
     */
    private static function run_cart_order_completion(MeprOrder $order, string $charge_id, bool $defer_receipt): void
    {
        // Lets a poll recognize a paid order whose completion threw before any line finished.
        $order->update_meta(self::COMPLETION_STARTED_META, 1);

        // Retrieve checkout_data for billing address and coupon_code (needed for tax).
        $checkout_data = [];
        $session       = MeprCartSessionService::current_session();
        if ($session) {
            $checkout_data = self::get_checkout_data($session) ?: [];
        }
        // Fallback: read from order meta if session already cleared.
        if (empty($checkout_data)) {
            $raw = $order->get_meta('_mepr_checkout_data', true);
            if (!empty($raw)) {
                $checkout_data = json_decode($raw, true) ?: [];
            }
        }

        // Sync the customer's billing address and VAT identity to user meta + the request
        // context BEFORE any tax calc or the transaction loop, so the order recalc, the
        // per-item stored tax, and per-transaction reporting all see the same address/VAT
        // the customer entered — parity with the legacy flow.
        $billing_for_sync = $checkout_data['billing'] ?? [];
        if ((int) $order->user_id > 0 && !empty($billing_for_sync)) {
            self::sync_billing_to_user_meta((int) $order->user_id, $billing_for_sync, true);
            self::apply_vat_context((int) $order->user_id, $billing_for_sync);
        }
        $order_user = (int) $order->user_id > 0 ? new MeprUser((int) $order->user_id) : null;

        // Session items provide the final quantities (sidebar edits after order creation);
        // prices themselves are FROZEN in the per-line snapshot written at order creation —
        // the header is reconciled from the transaction records after the loop below, so a
        // live product edit can never leak into a completing order.
        $session_items = [];
        if ($session) {
            $session_items = MeprCartSessionService::get_items($session);
        }

        // Settle all transactions associated with this order — complete, or a confirmation
        // for a $0 free trial. For recurring products, also activate the MemberPress
        // subscription so access is granted immediately. The Stripe subscription is created by the
        // webhook handler which has access to the Stripe customer/payment method.
        $transactions        = MeprTransaction::get_all_by_order_id($order->id);
        $txn_index           = 0;
        $sum_gross           = 0.0;
        $sum_discount        = 0.0;
        $sum_pre_net         = 0.0;
        $sum_net_discount    = 0.0;
        $order_tax_inclusive = $order->is_tax_inclusive();
        // Active gateway — used to dispatch upgrade/downgrade events/notices (legacy parity).
        $gateway = MeprOptions::fetch()->payment_method((string) $order->gateway);
        // Prefer the charge currency frozen on the order. Webhooks have no cart session/cookie,
        // so get_active_currency() would fall back to the store primary and mis-price / mis-report.
        $active_currency = !empty($order->currency)
            ? strtoupper((string) $order->currency)
            : MeprCurrencyService::get_active_currency();
        // Lines that finished in an earlier attempt that threw, keyed by txn id, with their share of the totals.
        $done_lines = $order->get_meta(self::COMPLETED_LINES_META, true);
        $done_lines = is_array($done_lines) ? $done_lines : [];
        // The first line's hooks fire member-signup-completed, so it already fired if any line finished.
        $member_signup_event_fired = !empty($done_lines);
        foreach ($transactions as $txn) {
            ++$txn_index;

            // A finished line is stored and its hooks ran; recomputing it could drift (e.g. a coupon
            // now at its usage limit), so a retry only adds back its share of the order totals.
            if (isset($done_lines[ (int) $txn->id ])) {
                $share             = (array) $done_lines[ (int) $txn->id ];
                $sum_gross        += (float) ($share['gross'] ?? 0);
                $sum_discount     += (float) ($share['discount'] ?? 0);
                $sum_pre_net      += (float) ($share['pre_net'] ?? 0);
                $sum_net_discount += (float) ($share['net_discount'] ?? 0);
                continue;
            }
            $sums_before = [$sum_gross, $sum_discount, $sum_pre_net, $sum_net_discount];

            $txn->status = MeprTransaction::$complete_str;

            // Assign trans_num: <charge_id>-<sequential_index> for audit trail from Stripe.
            // Keep existing trans_num (mp-ord-xxx-N) if no charge_id provided (e.g. free checkout).
            if (!empty($charge_id)) {
                $txn->trans_num = $charge_id . '-' . $txn_index;
            }

            // Store charge currency and primary-currency equivalent on each transaction.
            $txn->currency = $active_currency;

            // Recalculate amount from live price × qty — covers both currency conversions
            // and qty changes made in the checkout sidebar before payment.
            // Prefer qty from session (authoritative after sidebar edits) over stale meta.
            $product_id_for_price = (int) $txn->product_id;
            $session_qty          = isset($session_items[ $product_id_for_price ]['qty'])
                ? (int) $session_items[ $product_id_for_price ]['qty']
                : 0;
            $qty_for_price        = $session_qty > 0 ? $session_qty : (int) ($txn->get_meta('_mepr_quantity', true) ?: 1);
            // Keep meta in sync so post-completion reads are consistent.
            if ($session_qty > 0) {
                $txn->update_meta('_mepr_quantity', $qty_for_price);
            }
            // Prorated upgrade/downgrade: the first payment is the prorated amount set by
            // maybe_prorate() at line prep, not the full product price.
            $prorated_sub = self::line_subscription($txn);
            $is_prorated  = $prorated_sub instanceof MeprSubscription && $prorated_sub->prorated_trial;

            // Pre-discount unit list price + per-line discount, snapshotted below so order detail,
            // receipts and invoices show what was charged at purchase time — never the live product
            // price (which an admin may edit later). Both held in the active charge currency.
            $snapshot_unit_price = 0.0;
            $snapshot_discount   = 0.0;
            $prorated_full       = 0.0;

            if ($is_prorated) {
                // Already in the order's currency: maybe_prorate() priced it at line prep, in the cart request.
                $prorated_amount = (float) $prorated_sub->trial_amount;
                $txn->amount = $prorated_amount;
                // Snapshot keeps catalog unit_price (renewals / reporting). Coupon delta is the
                // difference between full-price proration and the coupon-adjusted charge — same
                // Model A figures calculate_totals() shows at checkout (line base + discount row).
                $snapshot_unit_price = (float) MeprCurrencyService::get_product_price($product_id_for_price, $active_currency);
                $prorated_full       = $prorated_amount;
                // Without a coupon the full proration is the charge; recomputing could price it in another currency.
                $saved_full = (int) $txn->coupon_id > 0 ? $txn->get_meta(self::PRORATED_FULL_META, true) : '';
                if ($saved_full !== '' && $saved_full !== false) {
                    $prorated_full = (float) $saved_full;
                } elseif ($order_user instanceof MeprUser && (int) $txn->coupon_id > 0) {
                    // Orders created without the saved figure: recompute (needs the buyer logged in).
                    $full_proration = self::maybe_line_proration(
                        new MeprProduct($product_id_for_price),
                        $order_user,
                        null,
                        $active_currency
                    );
                    if ($full_proration !== null) {
                        $prorated_full = round($full_proration, 2);
                    }
                }
                $snapshot_discount = max(0.0, $prorated_full - $prorated_amount);
                // Exclusive header uses listed/gross bases; inclusive nets accumulate after tax split.
                if (!$order_tax_inclusive) {
                    $sum_gross    += $prorated_full;
                    $sum_discount += $snapshot_discount;
                }
            } else {
                // FROZEN unit price: prefer the snapshot written at order creation (same charge
                // currency); fall back to the shared live basis only for snapshot-less legacy rows.
                $frozen         = $txn->get_meta('_mepr_cart_price_snapshot', true);
                // Data-at-rest read rides on the model's availability and degrades to
                // null; other references here are instanceof/nullable. mepr:coupon-surface.
                $snapshot_coupon = (int) $txn->coupon_id > 0 && MeprFeatures::class_usable('MeprCoupon')
                    ? new MeprCoupon((int) $txn->coupon_id) : null;
                $currency_price = (is_array($frozen) && isset($frozen['unit_price']) && empty($frozen['prorated'])
                    && strtoupper((string) ($frozen['currency'] ?? '')) === strtoupper($active_currency))
                    ? (float) $frozen['unit_price']
                    : self::line_unit_price(new MeprProduct($product_id_for_price), $active_currency, $snapshot_coupon);
                if ($currency_price > 0) {
                    // Apply the coupon discount to the frozen basis so the transaction reflects
                    // what was charged, not the live list price. The coupon is read from the
                    // transaction's own coupon_id (set at create), so this is correct on every
                    // completion path including webhooks where the session is gone.
                    $line_coupon = (int) $txn->coupon_id > 0 && MeprFeatures::class_usable('MeprCoupon')
                        ? new MeprCoupon((int) $txn->coupon_id) : null;

                    // Usage-limit cap (#3647): discount only the units allocated at order creation.
                    // Meta absent (pre-cap orders) = all units, today's behavior.
                    $units_meta = (int) $txn->get_meta('_mepr_coupon_units', true);
                    $apply_qty  = $line_coupon instanceof MeprCoupon
                        ? ($units_meta > 0 ? min($units_meta, $qty_for_price) : $qty_for_price)
                        : 0;

                    $discount    = $apply_qty > 0
                        ? self::compute_line_discount(new MeprProduct($product_id_for_price), $currency_price, $apply_qty, $line_coupon, $active_currency)
                        : 0.0;
                    $txn->amount = ($currency_price * $qty_for_price) - $discount;
                    $snapshot_unit_price = (float) $currency_price;
                    $snapshot_discount   = (float) $discount;
                }
                $sum_gross    += $currency_price * $qty_for_price;
                $sum_discount += $snapshot_discount;
            }

            // Charged line before tax split (listed price after discount / prorated charge).
            $line_charge = (float) $txn->amount;
            $billing     = isset($checkout_data['billing']) && is_array($checkout_data['billing'])
                ? $checkout_data['billing']
                : [];

            // Prefer tax rate frozen at order creation; live find_rate only for legacy rows.
            $tax_freeze = self::apply_line_tax($txn, $line_charge, $billing, $order_user, true);

            // Inclusive Approach A: same net header as calculate_totals() Stripe block.
            // Frozen Stripe tax can differ from tax_amounts_for_rate() by 1p — do not
            // treat that remainder as a discount.
            if ($order_tax_inclusive) {
                $post_net      = (float) $txn->amount;
                $disc_gross    = (float) $snapshot_discount;
                $listed_after  = (float) $line_charge;
                $line_net_disc = 0.0;
                if ($disc_gross > 0.0 && $listed_after > 0.0) {
                    $line_net_disc = round($disc_gross * ($post_net / $listed_after), 2);
                }
                $sum_pre_net      += $post_net + $line_net_disc;
                $sum_net_discount += $line_net_disc;
            }

            // Refresh the frozen snapshot with the final figures (qty edits move the discount;
            // tax rate stays frozen; tax_amount is recomputed for the final line charge).
            self::write_price_snapshot($txn, $snapshot_unit_price, $snapshot_discount, $active_currency, $is_prorated, $tax_freeze);

            // Primary equivalent from the stored net amount (post inclusive split).
            $txn->set_amount_primary();

            self::stamp_free_trial_confirmation($txn);

            $txn->store(); // Fires mepr_txn_store and mepr_account_is_active (via hooks).

            // Fire legacy signup hooks so autoresponders and addons get enrollment notifications.
            // Also fires MeprEvent webhook events (bypassed by _mepr_cart_origin guard in
            // send_transaction_receipt_notices / send_signup_notices).
            self::fire_legacy_signup_hooks($txn, (int) $order->user_id, $member_signup_event_fired);

            // Activate pending subscriptions so the user gets immediate access.
            $sub = $txn->is_one_time_payment() ? null : self::line_subscription($txn);
            if ($sub instanceof MeprSubscription && $sub->status !== MeprSubscription::$active_str) {
                $sub->status = MeprSubscription::$active_str;
                // Offline has no webhook to build a gateway subscription — assign a local id like
                // legacy MeprArtificialGateway::process_create_subscription() so the sub is fully
                // formed (manual renewals). Stripe subs get their real subscr_id from the webhook.
                if (empty($sub->subscr_id) && $gateway instanceof MeprArtificialGateway) {
                    $sub->subscr_id = MeprArtificialGateway::generate_subscr_id();
                }
                $sub->store();
            }

            // Legacy parity: cancel the replaced plan and fire the correct upgrade/downgrade
            // events + notices. Covers recurring (sub) and one-time/lifetime (txn) upgrades.
            self::process_upgrade_downgrade($txn, $sub, $gateway);

            // Checkpoint after each line so a retry after a throw skips the lines that finished.
            $done_lines[ (int) $txn->id ] = [
                'gross'        => $sum_gross - $sums_before[0],
                'discount'     => $sum_discount - $sums_before[1],
                'pre_net'      => $sum_pre_net - $sums_before[2],
                'net_discount' => $sum_net_discount - $sums_before[3],
            ];
            $order->update_meta(self::COMPLETED_LINES_META, $done_lines);
        }

        // Reconcile the order header from the transaction records so order == sum(txns) in every
        // completion context (incl. webhooks) — prices are frozen per line, so no live product
        // edit can leak in. Prorated U/D lines use Model A (pre-discount prorated base + coupon
        // delta) — never rewrite subtotal to sum(txn.amount) while leaving a leftover discount.
        $sum_tax   = 0.0;
        $sum_total = 0.0;
        foreach ($transactions as $t) {
            $sum_tax   += (float) $t->tax_amount;
            $sum_total += (float) $t->total;
        }
        if ($order_tax_inclusive) {
            // Legacy Approach A: net subtotal + additive tax (+ net discount row).
            // Includes prorated U/D lines (pre-discount net − post-charge net = coupon delta).
            $order->subtotal       = $sum_pre_net;
            $order->discount_total = $sum_net_discount;
        } else {
            // Exclusive / prorated Model A: pre-discount bases + coupon delta (never leave
            // subtotal=sum(txn.amount) with a leftover discount_total from apply_totals).
            $order->subtotal       = $sum_gross;
            $order->discount_total = $sum_discount;
        }
        $order->tax_total = $sum_tax;
        $order->total     = $sum_total + (float) $order->shipping_total;

        // Ensure order gateway is populated from the first transaction if missing.
        if (empty($order->gateway) && !empty($transactions)) {
            $order->gateway = $transactions[0]->gateway;
        }

        // Persist billing address to order meta for admin display.
        $billing = $checkout_data['billing'] ?? [];
        if (!empty($billing)) {
            $order->update_meta('_mepr_billing_address_1', (string) ($billing['street']   ?? ''));
            $order->update_meta('_mepr_billing_city', (string) ($billing['city']     ?? ''));
            $order->update_meta('_mepr_billing_state', (string) ($billing['state']    ?? ''));
            $order->update_meta('_mepr_billing_zip', (string) ($billing['postcode'] ?? ''));
            $order->update_meta('_mepr_billing_country', (string) ($billing['country']  ?? ''));
        }

        // Persist billing name — prefer account step, fall back to WP user record.
        $account    = $checkout_data['account'] ?? [];
        $first_name = (string) ($account['first_name'] ?? '');
        $last_name  = (string) ($account['last_name']  ?? '');
        if (empty($first_name) && $order->user_id) {
            $wp_user    = get_userdata((int) $order->user_id);
            $first_name = $wp_user ? (string) $wp_user->first_name : '';
            $last_name  = $wp_user ? (string) $wp_user->last_name  : '';
        }
        if (!empty($first_name)) {
            $order->update_meta('_mepr_billing_first_name', $first_name);
            $order->update_meta('_mepr_billing_last_name', $last_name);
        }

        // Store the PaymentIntent ID as order meta for Stripe linking, but keep the mp-ord-xxx format.
        if (!empty($charge_id)) {
            $order->update_meta('_mepr_cart_charge_id', $charge_id);
        }

        // Offline cart on Stripe Tax: mint a fresh unused calculation now so
        // file_order_rows files the charged basket, never a leftover display id.
        if ($gateway instanceof MeprArtificialGateway) {
            self::mint_offline_stripe_tax_calculation($order, $transactions);
        }

        // Complete the order.
        $order->status      = MeprOrder::$complete_str;
        $order->paid_at     = MeprUtils::db_now();
        $order->amount_paid = (float) $order->total;
        $order->store();
        $order->delete_meta(self::COMPLETED_LINES_META);
        $order->delete_meta(self::COMPLETION_STARTED_META);

        // HOOK-01: Fire after cart checkout is complete (addons: invoicing, fulfillment, etc.).
        MeprHooks::do_action('mepr_after_cart_checkout', $order);

        // Cart-level hook — addons can listen for both paid and free cart completions.
        MeprHooks::do_action('mepr_cart_checkout_process', $order, (int) $order->user_id);

        // Send the consolidated receipt now, or defer it when a funnel may add upsells (one per order).
        self::dispatch_cart_receipt($order, $defer_receipt);
    }

    /**
     * Mint a fresh unused Stripe Tax calculation for an offline cart complete.
     *
     * The filing path reads `_mepr_stripe_tax_offline_calculation_id` and files
     * from that id. A throw here is logged and complete continues — filing then
     * falls back to its own mint.
     *
     * @param MeprOrder         $order        The completing order.
     * @param MeprTransaction[] $transactions Chargeable rows already stored.
     */
    private static function mint_offline_stripe_tax_calculation($order, $transactions)
    {
        if (!($order instanceof MeprOrder) || !is_array($transactions)) {
            return;
        }
        if (!MeprStripeGateway::use_automatic_tax()) {
            return;
        }

        $inclusive = MeprOptions::fetch()->attr('tax_calc_type') === 'inclusive';
        $lines     = [];

        foreach ($transactions as $txn) {
            if (!$txn instanceof MeprTransaction) {
                continue;
            }
            if ($txn->txn_type !== MeprTransaction::$payment_str || (float) $txn->amount <= 0) {
                continue;
            }
            $ref = (string) $txn->trans_num;
            if ($ref === '') {
                continue;
            }
            $lines[] = [
                'amount'    => $inclusive ? (float) $txn->total : (float) $txn->amount,
                'reference' => $ref,
                'tax_code'  => MeprStripeTaxIntegration::get_product_tax_code((int) $txn->product_id),
            ];
        }

        if ($lines === []) {
            return;
        }

        $user = (int) $order->user_id > 0 ? new MeprUser((int) $order->user_id) : null;

        // The order's own billing, so the minted calculation files the jurisdiction
        // the buyer was charged under rather than a stale profile field.
        $address = MeprStripeTaxIntegration::order_tax_address($order)
            ?? ($user instanceof MeprUser ? $user->tax_address() : null);

        if (!is_array($address) || empty($address['country'])) {
            return;
        }

        try {
            $basket = MeprStripeTaxIntegration::calculate_basket(
                $address,
                $lines,
                (string) $order->currency,
                $user,
                true
            );
        } catch (\Exception $e) {
            MeprUtils::debug_log('stripe-tax-offline-mint-failed: ' . $e->getMessage());
            return;
        }

        $calc_id = is_array($basket) ? (string) ($basket['calculation_id'] ?? '') : '';
        if ($calc_id !== '') {
            $order->update_meta('_mepr_stripe_tax_offline_calculation_id', $calc_id);
        }
    }

    /**
     * Send consolidated cart receipt emails for the given order.
     *
     * Sends one user receipt email and one admin notification email per order.
     * Per-transaction emails are already suppressed by the _mepr_cart_origin guard
     * in MeprUtils::send_transaction_receipt_notices().
     *
     * Called from complete_cart_order() after order status is set to complete.
     * Wrapped in try/catch because payment already succeeded — email failure must not
     * cause a checkout error.
     *
     * @param  MeprOrder $order The completed cart order.
     * @return void
     */
    public static function send_cart_receipt_notices(MeprOrder $order): void
    {
        try {
            $uemail = MeprEmailFactory::fetch('MeprUserCartReceiptEmail');
            $aemail = MeprEmailFactory::fetch('MeprAdminCartReceiptEmail');

            if ($uemail) {
                $uemail->send($order);
            }

            if ($aemail) {
                $aemail->send($order);
            }
        } catch (\Exception $e) {
            // Log but don't rethrow — payment already succeeded.
            MeprUtils::error_log('Cart receipt email error for order ' . $order->id . ': ' . $e->getMessage());
        }
    }

    /**
     * Fire the refund events for a fully refunded cart transaction (legacy parity, no dup email).
     *
     * Mirrors the event side of MeprUtils::send_refunded_txn_notices() so Quaderno/TaxJar/Stripe-Tax
     * and refund reporting stay in sync, but deliberately omits the legacy per-transaction refund
     * email — cart orders send ONE consolidated Cart Order Refund Notice instead. Legacy (non-cart)
     * refunds keep using send_refunded_txn_notices() unchanged.
     *
     * @param  MeprTransaction $txn The refunded transaction.
     * @return void
     */
    public static function fire_txn_refunded_events(MeprTransaction $txn): void
    {
        MeprEvent::record('transaction-refunded', $txn);

        $sub = $txn->subscription();
        if ($sub && $sub->txn_count > 0) {
            MeprEvent::record('recurring-transaction-refunded', $txn);
        }
    }

    /**
     * Fully settle a transaction, crediting only what this settlement refunds.
     *
     * A transaction never refunded before fires transaction-refunded (a full credit note). One that
     * already had partial refunds (which fired mepr_cart_order_refunded), or that an order-level
     * partial cut short, credits only this amount via that same partial event, so tax integrations
     * aren't double-credited. Either way the transaction is marked refunded so access is revoked.
     *
     * @param  MeprOrder       $order  The parent cart order.
     * @param  MeprTransaction $txn    The transaction to settle.
     * @param  string          $reason Optional refund reason.
     * @param  float           $amount What this settlement refunds and records: the amount sent to the
     *                                 gateway, or the line's share of what the order had left.
     * @param  boolean         $capped Whether an order-level partial cut this line short.
     * @return array The [amount, tax] refunded by this settlement.
     */
    private static function settle_txn_full(MeprOrder $order, MeprTransaction $txn, string $reason, float $amount, bool $capped): array
    {
        $prev      = $txn->get_amount_refunded();
        $remaining = max(0.0, $amount);
        // Tax stays in cents: checkout records line tax to 2 decimals in every currency. A whole-unit
        // amount can sit up to a unit above the line's stored total, so never credit more than its tax.
        $tax = (float) $txn->total > 0.0
            ? min(round($remaining / (float) $txn->total * (float) $txn->tax_amount, 2), (float) $txn->tax_amount)
            : 0.0;

        $txn->status      = MeprTransaction::$refunded_str;
        $txn->refunded_at = MeprUtils::db_now();
        // Always persist settled amount so status flips (e.g. refunded → complete) cannot
        // re-open a gateway refund via an empty _mepr_amount_refunded meta.
        $txn->update_meta('_mepr_amount_refunded', MeprCurrencyService::round_amount($prev + $remaining, (string) $order->currency));
        if (!empty($reason)) {
            $txn->update_meta('_mepr_refund_reason', $reason);
        }

        if ($prev > 0.0 || $capped) {
            // Prior partials (this line's own, or the order-level ones that capped it) already
            // credited via mepr_cart_order_refunded; credit only this amount the same way (a full
            // transaction-refunded would double-credit).
            $txn->store();
            if ($remaining > 0.0) {
                MeprHooks::do_action('mepr_cart_order_refunded', $order, $remaining, $tax, [$txn]);
            }
        } else {
            $txn->store(); // Fires mepr_txn_store → mepr_account_is_inactive.
            self::fire_txn_refunded_events($txn);
        }

        return [$remaining, $tax];
    }

    /**
     * What order-level partial refunds have taken: the order's refunded amount beyond what its lines
     * record. Only that money can cut a line's settlement short; rounding to the currency's unit can't.
     *
     * @param  MeprOrder         $order        The cart order.
     * @param  MeprTransaction[] $transactions The order's transactions.
     * @return float
     */
    private static function order_level_refunded(MeprOrder $order, array $transactions): float
    {
        $lines = 0.0;
        foreach ($transactions as $txn) {
            $lines += $txn->get_amount_refunded();
        }

        return max(0.0, MeprCurrencyService::round_amount((float) $order->amount_refunded - $lines, (string) $order->currency));
    }

    /**
     * Send the consolidated Cart Order Refund Notice (user + admin) for a refund action.
     *
     * @param  MeprOrder $order   The refunded cart order.
     * @param  array     $context Context: {refunded_amount, refunded_tax, mode, refunded_txns}.
     * @return void
     */
    public static function send_cart_refund_notices(MeprOrder $order, array $context): void
    {
        $uemail = MeprEmailFactory::fetch('MeprUserCartRefundEmail');
        $aemail = MeprEmailFactory::fetch('MeprAdminCartRefundEmail');

        if ($uemail) {
            $uemail->set_context($context);
            $uemail->send($order);
        }

        if ($aemail) {
            $aemail->set_context($context);
            $aemail->send($order);
        }
    }

    /**
     * Send the Cart Order Cancellation Notice (user + admin) for a cancelled order.
     *
     * @param  MeprOrder $order   The cancelled cart order.
     * @param  array     $context Context: {reason, refunded_amount}.
     * @return void
     */
    public static function send_cart_cancellation_notices(MeprOrder $order, array $context): void
    {
        try {
            $uemail = MeprEmailFactory::fetch('MeprUserCartCancellationEmail');
            $aemail = MeprEmailFactory::fetch('MeprAdminCartCancellationEmail');

            if ($uemail) {
                $uemail->set_context($context);
                $uemail->send($order);
            }

            if ($aemail) {
                $aemail->set_context($context);
                $aemail->send($order);
            }
        } catch (\Exception $e) {
            MeprUtils::error_log('Cart cancellation email error for order ' . $order->id . ': ' . $e->getMessage());
        }
    }

    /**
     * Queue a completed order's receipt off the request — immediately (0m) or after a funnel delay.
     *
     * Funnels return delay minutes via mepr_cart_receipt_delay_minutes so the receipt waits for
     * post-checkout upsells; core stays funnel-agnostic. Always enqueued so checkout isn't blocked
     * on email; the job calls send_cart_receipt_once() (guarded against duplicates).
     *
     * @param  MeprOrder $order       The completed cart order.
     * @param  boolean   $allow_delay When false (admin manual completion), send asap (0m).
     * @return void
     */
    public static function dispatch_cart_receipt(MeprOrder $order, bool $allow_delay = true): void
    {
        $delay_minutes = $allow_delay
            ? (int) MeprHooks::apply_filters('mepr_cart_receipt_delay_minutes', 0, $order)
            : 0;

        $job           = new MeprCartReceiptJob();
        $job->order_id = (int) $order->id;
        $job->enqueue_in($delay_minutes . 'm'); // 0m = next cron tick; otherwise the funnel window.
    }

    /**
     * Send the receipt exactly once per order — guards the automatic triggers (immediate, delayed
     * job, funnel completion) against duplicates. Manual resend uses send_cart_receipt_notices().
     *
     * @param  MeprOrder $order The completed cart order.
     * @return void
     */
    public static function send_cart_receipt_once(MeprOrder $order): void
    {
        if ($order->get_meta('_mepr_cart_receipt_sent')) {
            return;
        }

        $order->update_meta('_mepr_cart_receipt_sent', time()); // Claim before sending — no duplicates.
        self::send_cart_receipt_notices($order);
    }

    // -------------------------------------------------------------------------
    // Free order completion
    // -------------------------------------------------------------------------

    /**
     * Complete a $0 cart order without a payment gateway.
     *
     * Settles the rows create_cart_order() already wrote, with gateway='free'. A $0
     * free trial is stored as a confirmation; every other line stays complete.
     * Fires mepr_txn_store (via store()) and legacy signup hooks per transaction.
     * Cancels the replaced Upgrade Path plan and fires the upgrade/downgrade event per transaction.
     * Fires mepr_cart_checkout_process and sends consolidated receipt emails.
     * Clears the cart session on completion.
     *
     * @param  MeprOrder       $order   The pre-created cart order to complete.
     * @param  MeprCartSession $session The active cart session.
     * @param  integer         $user_id The WordPress user ID of the purchaser.
     * @return MeprOrder The completed order.
     */
    public static function complete_cart_order_free(MeprOrder $order, MeprCartSession $session, int $user_id): MeprOrder
    {
        // Mark the order as complete.
        $order->status      = MeprOrder::$complete_str;
        $order->paid_at     = MeprUtils::db_now();
        $order->amount_paid = 0.00;
        $order->store();

        // Settle all transactions on this order (created by create_cart_order before this call).
        $transactions              = MeprTransaction::get_all_by_order_id($order->id);
        $txn_index                 = 0;
        $member_signup_event_fired = false;

        // The built-in free gateway fires the upgrade/downgrade events, as on registration.
        $free_gateway = MeprOptions::fetch()->payment_method(MeprTransaction::$free_gateway_str);

        foreach ($transactions as $txn) {
            ++$txn_index;
            $txn->status     = MeprTransaction::$complete_str;
            $txn->gateway    = MeprTransaction::$free_gateway_str;
            $txn->amount     = 0.00;
            $txn->total      = 0.00;
            $txn->tax_amount = 0.00;

            // Keep existing trans_num (already set by create_cart_order).
            self::stamp_free_trial_confirmation($txn);

            $txn->store(); // Fires mepr_txn_store and mepr_account_is_active (via hooks).

            // Fire legacy signup hooks per transaction.
            self::fire_legacy_signup_hooks($txn, $user_id, $member_signup_event_fired);

            // Activate pending subscriptions.
            $sub = $txn->is_one_time_payment() ? null : self::line_subscription($txn);
            if ($sub instanceof MeprSubscription && $sub->status !== MeprSubscription::$active_str) {
                $sub->status = MeprSubscription::$active_str;
                $sub->store();
            }

            // Registration parity: cancel the replaced Upgrade Path plan and fire the
            // upgrade/downgrade event + notice. No-op for lines outside an upgrade-path group.
            self::process_upgrade_downgrade($txn, $sub, $free_gateway);
        }

        // Cart-level hook — addons listen here for both paid and free cart completions.
        MeprHooks::do_action('mepr_after_cart_checkout', $order);
        MeprHooks::do_action('mepr_cart_checkout_process', $order, $user_id);

        // Send the consolidated receipt now, or defer it when a funnel may add upsells (one per order).
        self::dispatch_cart_receipt($order);

        // Clear the cart session.
        MeprCartSessionService::clear($session);

        return $order;
    }

    /**
     * Whether a line is a trial that charged nothing.
     *
     * Shape, not timing: a finished trial still reads true, so a stored line keeps
     * the meaning it was written with. MeprSubscription::in_free_trial() answers the
     * other question — whether the trial window is open right now.
     *
     * The row's own amount decides whether money moved: a subscription stored before
     * apply_currency_trial() existed can read 0.00 for a trial charged in another currency.
     *
     * @param  MeprTransaction $txn The order line.
     * @return boolean
     */
    public static function is_free_trial_line($txn)
    {
        if (!($txn instanceof MeprTransaction) || $txn->is_one_time_payment() || (int) $txn->subscription_id <= 0) {
            return false;
        }

        if ((float) $txn->amount > 0.00) {
            return false;
        }

        $sub = $txn->subscription();

        return $sub instanceof MeprSubscription
            && !$sub->prorated_trial
            && $sub->trial
            && (int) $sub->trial_days > 0
            && (float) $sub->trial_amount <= 0.00;
    }

    /**
     * Store a cart subscription's trial in its own currency, as adjusted_price() already stores its price.
     *
     * @param  MeprSubscription $sub The cart subscription, with its currency set.
     * @return void
     */
    public static function apply_currency_trial(MeprSubscription $sub): void
    {
        $currency = strtoupper((string) $sub->currency);
        $prd      = $sub->product();

        if (
            !$sub->trial
            || (int) $sub->trial_days <= 0
            || $sub->prorated_trial
            || $currency === ''
            || $currency === MeprCurrencyService::get_primary_currency()
            || !$prd instanceof MeprProduct
        ) {
            return;
        }

        // One unit's charge today, priced the way the line is (coupon-set trials included).
        $coupon            = $sub->coupon();
        $coupon            = $coupon instanceof MeprCoupon ? $coupon : null;
        $unit_price        = self::line_unit_price($prd, $currency, $coupon);
        $sub->trial_amount = $unit_price - self::compute_line_discount($prd, $unit_price, 1, $coupon, $currency);

        $sub->set_trial_taxes();
    }

    /**
     * Record a $0 free trial as a confirmation, matching registration.
     *
     * Complete rows count as payments. A free trial must not, or a limited
     * subscription cancels one cycle early.
     *
     * @param  MeprTransaction $txn The completing line.
     * @return void
     */
    private static function stamp_free_trial_confirmation($txn)
    {
        if (!self::is_free_trial_line($txn)) {
            return;
        }

        $sub = $txn->subscription();

        $txn->status   = MeprTransaction::$confirmed_str;
        $txn->txn_type = MeprTransaction::$subscription_confirmation_str;

        $options    = MeprOptions::fetch();
        $trial_days = $sub->trial_days;
        if (!$options->disable_grace_init_days && $options->grace_init_days > 1) {
            $trial_days += $options->grace_init_days;
        }

        $txn->expires_at = MeprUtils::ts_to_mysql_date(time() + MeprUtils::days($trial_days), 'Y-m-d 23:59:59');
    }

    /**
     * Backfill transaction-completed (and related) events when a cart order was
     * marked complete by a path that skipped fire_legacy_signup_hooks — e.g. the
     * pre-fix Stripe webhook that used record_one_time_payment() while
     * send_transaction_receipt_notices() early-returns for cart.
     *
     * Idempotent: skips txns that already have a transaction-completed event
     * (unique). Syncs billing from order meta first so Stripe Tax / TaxJar see
     * an address when the event fires.
     *
     * @param  MeprOrder $order The completed cart order.
     * @return void
     */
    public static function maybe_backfill_completion_events(MeprOrder $order): void
    {
        if (!$order->is_complete() || (int) $order->user_id <= 0) {
            return;
        }

        $checkout_data = [];
        $raw           = $order->get_meta('_mepr_checkout_data', true);
        if (!empty($raw)) {
            $checkout_data = json_decode($raw, true) ?: [];
        }
        $billing = isset($checkout_data['billing']) && is_array($checkout_data['billing'])
            ? $checkout_data['billing']
            : [];
        if (!empty($billing)) {
            self::sync_billing_to_user_meta((int) $order->user_id, $billing, true);
            self::apply_vat_context((int) $order->user_id, $billing);
        }

        $member_signup_event_fired = true; // Never re-fire member-signup-completed on backfill.
        foreach (MeprTransaction::get_all_by_order_id($order->id) as $txn) {
            if (!$txn instanceof MeprTransaction || (int) $txn->id <= 0) {
                continue;
            }
            if ($txn->status !== MeprTransaction::$complete_str) {
                continue;
            }

            $existing = MeprEvent::get_one_by_event_and_evt_id_and_evt_id_type(
                'transaction-completed',
                (int) $txn->id,
                MeprEvent::$transactions_str
            );
            if (!empty($existing) && isset($existing->id)) {
                continue;
            }

            self::fire_legacy_signup_hooks($txn, (int) $order->user_id, $member_signup_event_fired);
        }
    }

    /**
     * Persist cart billing to mepr-address-* user meta (per-field non-empty
     * overwrite, mirroring MeprUsersCtrl::save_extra_profile_fields). The tax
     * integrations read these keys when reporting on mepr_event_transaction_completed.
     *
     * Order-scoped callers pass $authoritative so a blank field cannot survive and pair
     * with the new country; live checkout AJAX keeps the default or it would clear a
     * field mid-type.
     *
     * @param  integer $user_id       The purchasing user's WordPress ID.
     * @param  array   $billing       Cart billing fields (street/city/state/postcode/country).
     * @param  boolean $authoritative Replace every key as submitted, blanks included.
     * @return void
     */
    public static function sync_billing_to_user_meta(int $user_id, array $billing, bool $authoritative = false): void
    {
        $map = [
            'street'   => 'mepr-address-one',
            'city'     => 'mepr-address-city',
            'state'    => 'mepr-address-state',
            'postcode' => 'mepr-address-zip',
            'country'  => 'mepr-address-country',
        ];

        foreach ($map as $billing_key => $meta_key) {
            $value = isset($billing[$billing_key]) ? trim((string) $billing[$billing_key]) : '';

            if ($value === '' && !$authoritative) {
                continue;
            }

            update_user_meta($user_id, $meta_key, sanitize_text_field($value));
        }

        // When require_address_fields is off, street may be blank. Legacy tax
        // reporting (Stripe Tax create_tax_transaction, TaxJar, etc.) still
        // needs mepr-address-one — fall back to city so line1 is present,
        // but only when the user has no existing street (non-empty overwrite).
        $street = isset($billing['street']) ? trim((string) $billing['street']) : '';
        $city   = isset($billing['city']) ? trim((string) $billing['city']) : '';
        $existing_address_one = trim((string) get_user_meta($user_id, 'mepr-address-one', true));
        if ($street === '' && $city !== '' && $existing_address_one === '') {
            update_user_meta($user_id, 'mepr-address-one', sanitize_text_field($city));
        }
    }

    /**
     * Put this request's VAT identity on $_POST for tax engines.
     *
     * Core VAT, Quaderno, and Stripe Tax (`get_customer_tax_id_data`) all prefer
     * $_POST over user meta. Pricing / Pay Now must use this — not user meta —
     * so an abandoned checkout cannot rewrite the WP user's stored VAT.
     *
     * @param  array   $billing        Cart billing fields (may include vat_number/vat_customer_type).
     * @param  boolean $only_if_absent When true, a live request that already carries VAT identity wins.
     * @return void
     */
    public static function apply_vat_to_request($billing, $only_if_absent = false)
    {
        // Live request VAT (billing-step tax AJAX) wins over saved billing when asked.
        if ($only_if_absent && (isset($_POST['mepr_vat_number']) || isset($_POST['mepr_vat_customer_type']))) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only check.
            return;
        }

        list($vat_number, $customer_type) = self::vat_identity_from_billing($billing);

        if ($vat_number === '' && $customer_type === '') {
            return;
        }

        if ($vat_number !== '') {
            $_POST['mepr_vat_number'] = $vat_number;
        }

        if ($customer_type !== '') {
            $_POST['mepr_vat_customer_type'] = $customer_type;
        }
    }

    /**
     * Persist VAT to user meta after the order is committed, and mirror it onto
     * $_POST so completion-time tax matches the checkout identity.
     *
     * @param  integer $user_id The purchasing user's WordPress ID.
     * @param  array   $billing Cart billing fields (may include vat_number/vat_customer_type).
     * @return void
     */
    private static function apply_vat_context($user_id, $billing)
    {
        $user_id = (int) $user_id;
        self::apply_vat_to_request($billing);

        if ($user_id <= 0) {
            return;
        }

        list($vat_number, $customer_type) = self::vat_identity_from_billing($billing);

        if ($vat_number !== '') {
            update_user_meta($user_id, 'mepr_vat_number', sanitize_text_field($vat_number));
        }

        if ($customer_type !== '') {
            update_user_meta($user_id, 'mepr_vat_customer_type', sanitize_text_field($customer_type));
        }
    }

    /**
     * Read VAT number + customer type from cart billing fields.
     *
     * @param  array $billing Cart billing fields.
     * @return array {0: string vat number, 1: string customer type}
     */
    private static function vat_identity_from_billing($billing)
    {
        $billing = is_array($billing) ? $billing : [];

        // The billing step saves these under their form names (getStepFormData collects
        // flat-named inputs); accept the unprefixed names as a fallback.
        $vat_number    = trim((string) ($billing['mepr_vat_number'] ?? $billing['vat_number'] ?? ''));
        $customer_type = trim((string) ($billing['mepr_vat_customer_type'] ?? $billing['vat_customer_type'] ?? ''));

        // A supplied VAT number with no explicit type implies a business customer.
        if ($customer_type === '' && $vat_number !== '') {
            $customer_type = 'business';
        }

        return [$vat_number, $customer_type];
    }

    /**
     * Fire legacy MemberPress signup hooks and MeprEvent webhook events for a completed
     * cart transaction.
     *
     * Two notification channels are covered here:
     *
     * 1. WordPress action hooks — consumed by add-ons (corporate, gifting, autoresponders).
     *    These are fired by MeprCheckoutCtrl for registration-flow purchases; cart must
     *    fire them too so add-on enrollment and tracking scripts receive the same signals.
     *
     * 2. MeprEvent records — consumed by developer-tools webhooks (Zapier, Make, etc.).
     *    send_transaction_receipt_notices() and send_signup_notices() normally record these
     *    events, but both return early for cart transactions (_mepr_cart_origin guard) to
     *    prevent duplicate per-item emails. This method fires the equivalent events directly.
     *
     * $member_signup_event_fired is passed by reference so member-signup-completed fires
     * at most once per order regardless of how many items are in the cart.
     *
     * Hooks fired (per-transaction):
     *   - mepr_track_signup    ($amount, $user, $product_id, $txn_id) — deprecated, compat only
     *   - mepr_process_signup  ($amount, $user, $product_id, $txn_id) — deprecated, compat only
     *   - mepr_{type}_signup   ($txn) where type = 'free'|'non_recurring'|'recurring'
     *   - mepr_signup          ($txn) — primary hook used by addons
     *
     * MeprEvents fired (per-transaction):
     *   - transaction-completed
     *   - recurring-transaction-completed  (subscription items only)
     *   - renewal-transaction-completed    (subscription items, txn_count > 1)
     *   - non-recurring-transaction-completed (non-subscription items)
     *   - member-signup-completed          (once per order, new members only)
     *
     * @param  MeprTransaction $txn                       The completed transaction.
     * @param  integer         $user_id                   The WordPress user ID.
     * @param  boolean         $member_signup_event_fired Tracks whether member-signup-completed already fired this order.
     * @return void
     */
    private static function fire_legacy_signup_hooks(MeprTransaction $txn, int $user_id, bool &$member_signup_event_fired): void
    {
        $usr     = new MeprUser($user_id);
        $product = new MeprProduct((int) $txn->product_id);

        // Determine signup type to match MeprCheckoutCtrl naming.
        if ($txn->gateway === MeprTransaction::$free_gateway_str) {
            $signup_type = 'free';
        } elseif ((int) $txn->subscription_id > 0) {
            $signup_type = 'recurring';
        } else {
            $signup_type = 'non_recurring';
        }

        // --- Channel 1: WordPress action hooks ---
        // Deprecated backward-compat hooks (still used by legacy integrations).
        MeprHooks::do_action('mepr_track_signup', $txn->amount, $usr, $product->ID, $txn->id);
        MeprHooks::do_action('mepr_process_signup', $txn->amount, $usr, $product->ID, $txn->id);

        // Type-specific hook.
        MeprHooks::do_action("mepr_{$signup_type}_signup", $txn);

        // Primary hook — addons listen here for enrollment, activation, invoicing, etc.
        MeprHooks::do_action('mepr_signup', $txn);

        // --- Channel 2: MeprEvent webhook events ---
        MeprEvent::record('transaction-completed', $txn);

        $sub = $txn->subscription();
        if ($sub) {
            MeprEvent::record('recurring-transaction-completed', $txn);
            if ((int) $sub->txn_count > 1) {
                MeprEvent::record('renewal-transaction-completed', $txn);
            }
        } else {
            MeprEvent::record('non-recurring-transaction-completed', $txn);
        }

        // The member-signup-completed event fires once per order for new members only.
        // Uses a ref bool so multi-item carts don't fire it multiple times.
        if (!$member_signup_event_fired) {
            $member_signup_event_fired = true;
            if (!$usr->signup_notice_sent) {
                MeprEvent::record('member-signup-completed', $usr, (object) $txn->rec);
            }
        }

        // Per-product welcome email (if the product enables it). force_global=false so
        // only the product's own welcome fires, never the generic one — same as legacy.
        MeprUtils::maybe_send_product_welcome_notices($txn, $usr, false);
    }

    /**
     * The line's subscription, or null when it has none or its row no longer exists.
     *
     * @param  MeprTransaction $txn The order line.
     * @return MeprSubscription|null
     */
    private static function line_subscription(MeprTransaction $txn): ?MeprSubscription
    {
        $sub = $txn->subscription();

        return $sub instanceof MeprSubscription ? $sub : null;
    }

    /**
     * Reproduce the legacy group upgrade/downgrade orchestration for a completed cart line:
     * detect direction BEFORE cancelling, cancel the replaced plan, then fire the gateway's
     * upgrade/downgrade events + notices. No-op for non-upgrade-path lines.
     *
     * @param  MeprTransaction       $txn     The completed transaction (item context for the filter).
     * @param  MeprSubscription|null $sub     The line's subscription, or null for one-time/lifetime lines.
     * @param  MeprBaseGateway|false $gateway The active payment method, or false to skip the events.
     * @return void
     */
    private static function process_upgrade_downgrade(MeprTransaction $txn, ?MeprSubscription $sub, $gateway): void
    {
        // Add-ons (e.g. gifting) can opt a line out — a gift line must not cancel the gifter's plan.
        if (!MeprHooks::apply_filters('mepr_cart_line_is_upgrade_downgrade', true, $txn, $sub)) {
            return;
        }

        // Recurring → operate on the subscription; one-time/lifetime → on the transaction.
        // Capture direction BEFORE cancelling — cancellation erases the old-plan signal.
        $obj          = $sub instanceof MeprSubscription ? $sub : $txn;
        $is_upgrade   = $obj->is_upgrade();
        $is_downgrade = $obj->is_downgrade();

        // Cancel the replaced plan (silent; self-gates on group is_upgrade_path + a same-group
        // sub; offline manual-complete defers via the artificial-gateway guard). Legacy cancels
        // unconditionally within the group — direction only selects which event/notice fires.
        $event_txn = $obj->maybe_cancel_old_sub();

        if (!is_object($gateway)) {
            return;
        }

        // Fire the matching event/notice (generic new-signup is already handled by the cart).
        if ($is_upgrade) {
            $gateway->upgraded_sub($obj, $event_txn);
        } elseif ($is_downgrade) {
            $gateway->downgraded_sub($obj, $event_txn);
        }
    }

    /**
     * Prorated first-payment amount for a group upgrade/downgrade line, or null when proration
     * does not apply. Mirrors the display-price proration in MeprProductsHelper (temp, unstored sub).
     *
     * @param  MeprProduct     $product  The line product.
     * @param  MeprUser        $user     The purchasing user.
     * @param  MeprCoupon|null $coupon   Applied coupon, if any.
     * @param  string          $currency Currency to return the amount in.
     * @return float|null
     */
    private static function maybe_line_proration(
        MeprProduct $product,
        MeprUser $user,
        ?MeprCoupon $coupon,
        string $currency
    ): ?float {
        if ($product->is_one_time_payment()) {
            return null;
        }

        $tmp_sub          = new MeprSubscription();
        $tmp_sub->id      = 0;
        $tmp_sub->user_id = (int) $user->ID;
        $tmp_sub->load_product_vars($product, $coupon instanceof MeprCoupon ? $coupon->post_title : null, true);
        $tmp_sub->maybe_prorate();

        if (!$tmp_sub->prorated_trial) {
            return null;
        }

        return self::from_display_currency((float) $tmp_sub->trial_amount, $currency);
    }

    /**
     * Saves a prorated coupon line's proration before the coupon, or clears it without a coupon.
     *
     * Call in the buyer's request: completion reads it for the discount figures, and a webhook
     * completion has no current user or cart currency to price it.
     *
     * @param  MeprTransaction $txn      The prorated line transaction (stored).
     * @param  MeprProduct     $product  The line product.
     * @param  MeprUser|null   $user     The purchasing user.
     * @param  string          $currency The order's currency.
     * @return void
     */
    public static function save_prorated_full(
        MeprTransaction $txn,
        MeprProduct $product,
        ?MeprUser $user,
        string $currency
    ): void {
        $full = $user instanceof MeprUser && (int) $txn->coupon_id > 0
            ? self::maybe_line_proration($product, $user, null, $currency)
            : null;

        if ($full === null) {
            $txn->delete_meta(self::PRORATED_FULL_META);
            return;
        }
        $txn->update_meta(self::PRORATED_FULL_META, round($full, 2));
    }

    /**
     * Converts an amount priced by MeprProduct::adjusted_price() into the given currency.
     *
     * MeprProduct::adjusted_price(), and so maybe_prorate(), prices in the request's display
     * currency. On cart requests that is the buyer's; elsewhere it need not match the target.
     *
     * @param  float  $amount   Amount in the display currency.
     * @param  string $currency Target currency code ('' = primary, as in the callers).
     * @return float
     */
    private static function from_display_currency(float $amount, string $currency): float
    {
        $from = strtoupper(MeprCurrencyService::get_display_currency());
        $to   = strtoupper($currency ?: MeprCurrencyService::get_primary_currency());

        if ($amount <= 0 || $from === $to) {
            return $amount;
        }

        return MeprExchangeRateService::convert($amount, $from, $to);
    }

    /**
     * First-payment coupon discount for a single cart line. Single source of truth for the
     * discount math shared by the live preview (calculate_totals), the per-transaction tax base
     * at completion, and the price snapshot — cart always collects the first payment. Derived
     * purely from the coupon (never the charged amount, which proration/trials move independently).
     *
     * @param  MeprProduct     $product    The line product.
     * @param  float           $unit_price The per-unit price (active currency).
     * @param  integer         $qty        The line quantity.
     * @param  MeprCoupon|null $coupon     The applied coupon, if any.
     * @param  string          $currency   Active currency code ('' = primary).
     * @return float The line discount amount (>= 0).
     */
    public static function compute_line_discount(MeprProduct $product, float $unit_price, int $qty, ?MeprCoupon $coupon, string $currency = ''): float
    {
        if (!$coupon instanceof MeprCoupon || !MeprCoupon::is_valid_coupon_code($coupon->post_title, (int) $product->ID)) {
            return 0.0;
        }

        // Legacy rule: a standard-mode discount never touches a paid trial — today's charge is
        // the product's own trial amount as-is (the recurring price still gets the discount).
        if (self::coupon_skips_trial_charge($product, $coupon)) {
            return 0.0;
        }

        $primary  = strtoupper(MeprOptions::fetch()->currency_code ?: 'USD');
        $currency = strtoupper($currency ?: $primary);

        // A trial-replacing coupon (trial-override / first-payment / 100%-off kill) sets today's
        // charge — gross stays $unit_price; discount is the difference (legacy invoice presentation).
        $override = self::coupon_overridden_trial_charge($product, $coupon);
        if ($override !== null) {
            $discount_mode = $coupon->get_discount_mode($product);

            // First-payment: apply the first-payment discount in the line currency. Converting the
            // primary discounted price (e.g. $20→JPY) can equal a per-currency list price and wipe
            // the discount; converting the $ off and subtracting from the buyer unit price does not.
            if ($discount_mode === 'first-payment') {
                $today = self::first_payment_today_amount($product, $coupon, $unit_price, $currency, $primary);

                return max(0.0, ($unit_price - $today) * $qty);
            }

            // A trial-override / 100%-off kill: override is primary-denominated.
            if ($currency !== $primary) {
                $override = MeprExchangeRateService::convert($override, $primary, $currency);
            }

            return max(0.0, ($unit_price - $override) * $qty);
        }

        // Fixed-amount discounts are stored in the primary currency: convert the $ off once
        // into the buyer currency and subtract (GAP-MC-2). Round-tripping the unit price through
        // primary (convert → apply → convert) double-rounds and can drift by 1¢. Percentage
        // coupons are ratio-invariant and need no conversion.
        // The effective type mirrors apply_discount(): first-payment type when that mode is on.
        $is_dollar = ($coupon->get_discount_mode($product) === 'first-payment'
            ? $coupon->get_first_payment_discount_type($product)
            : $coupon->get_discount_type($product)) === 'dollar';

        if ($is_dollar && $currency !== $primary) {
            $off = ($coupon->get_discount_mode($product) === 'first-payment')
                ? (float) $coupon->get_first_payment_discount_amount($product)
                : (float) $coupon->get_discount_amount($product);
            $off              = MeprExchangeRateService::convert($off, $primary, $currency);
            $discounted_price = max(0.0, $unit_price - $off);
        } else {
            $discounted_price = (float) $coupon->apply_discount($unit_price, true, $product);
        }

        return max(0.0, ($unit_price - $discounted_price) * $qty);
    }

    /**
     * Gross unit basis for a line in the given currency — the trial amount for a trial product,
     * the list price otherwise. A first-payment coupon SKIPS the trial and charges the discounted
     * first period (MemberPress docs), so its basis is the price, not the product's own trial.
     * Single basis shared by the preview, order creation, coupon reapply and completion.
     *
     * @param  MeprProduct     $product  The line product.
     * @param  string          $currency Active currency code ('' = primary).
     * @param  MeprCoupon|null $coupon   The applied coupon, if any (decides first-payment basis).
     * @return float
     */
    public static function line_unit_price(MeprProduct $product, string $currency, ?MeprCoupon $coupon = null): float
    {
        $first_payment = $coupon instanceof MeprCoupon
            && MeprCoupon::is_valid_coupon_code($coupon->post_title, (int) $product->ID)
            && $coupon->get_discount_mode($product) === 'first-payment';

        if (!$first_payment && $product->trial && (int) $product->trial_days > 0 && !$product->is_one_time_payment()) {
            return (float) MeprCurrencyService::get_product_trial_amount((int) $product->ID, $currency);
        }

        return (float) MeprCurrencyService::get_product_price((int) $product->ID, $currency);
    }

    /**
     * Set the transaction amount to the line's today-charge: trial-aware unit price × qty minus
     * the discount on the units the coupon covers — the same figures the checkout preview shows.
     * Shared by order creation and the pending-order coupon reapply, so pending displays and the
     * completion recompute always agree.
     *
     * @param  MeprTransaction $txn      The line transaction.
     * @param  MeprProduct     $product  The line product.
     * @param  integer         $qty      The line quantity.
     * @param  MeprCoupon|null $coupon   The applied coupon, if any.
     * @param  integer         $units    Units the coupon covers on this line.
     * @param  string          $currency Active currency code ('' = primary).
     * @return array{unit_price: float, line_discount: float} The resolved unit price and line discount.
     */
    public static function normalize_txn_amount(MeprTransaction $txn, MeprProduct $product, int $qty, ?MeprCoupon $coupon, int $units, string $currency): array
    {
        $unit_price = self::line_unit_price($product, $currency, $coupon);

        $discount = 0.0;
        if ($coupon instanceof MeprCoupon && (int) $txn->coupon_id > 0 && $units > 0) {
            $discount = self::compute_line_discount($product, $unit_price, min($units, $qty), $coupon, $currency);
        }

        $txn->amount = ($unit_price * $qty) - $discount;
        // Tax is unknowable until completion (address-dependent); keep total coherent meanwhile.
        $txn->total  = $txn->amount;

        return [
            'unit_price'    => $unit_price,
            'line_discount' => $discount,
        ];
    }

    /**
     * Persist the line's frozen price snapshot: unit price + line discount in the charge currency,
     * plus a primary-currency unit price for reporting. Written at order creation (prices freeze
     * there), refreshed on coupon reapply and at completion — read sites prefer it over the live
     * product, so an admin price edit can never touch an open or historical order.
     *
     * Tax keys (`tax_amount`, `tax_rate`, `tax_desc`, `tax_reversal`) are preserved across
     * price-only refreshes unless `$tax` is provided (freeze / re-freeze).
     *
     * @param  MeprTransaction $txn           The line transaction (must be stored — meta needs an ID).
     * @param  float           $unit_price    The frozen unit price (charge currency).
     * @param  float           $line_discount The frozen line discount (charge currency).
     * @param  string          $currency      The charge currency code.
     * @param  boolean         $prorated      Whether the line charges a prorated U/D amount.
     * @param  array|null      $tax           Optional tax freeze payload from apply_line_tax().
     * @return void
     */
    public static function write_price_snapshot(MeprTransaction $txn, float $unit_price, float $line_discount, string $currency, bool $prorated, $tax = null): void
    {
        $primary  = strtoupper(MeprOptions::fetch()->currency_code ?: 'USD');
        $existing = $txn->get_meta('_mepr_cart_price_snapshot', true);
        if (!is_array($existing)) {
            $existing = [];
        }

        $snap = [
            'unit_price'         => round($unit_price, 2),
            'line_discount'      => round($line_discount, 2),
            'unit_price_primary' => ($currency !== $primary && $unit_price > 0)
                ? round(MeprExchangeRateService::convert($unit_price, $currency, $primary), 2)
                : round($unit_price, 2),
            'currency'           => $currency,
            'prorated'           => $prorated,
        ];

        if (is_array($tax)) {
            $snap['tax_amount']          = round((float) ($tax['amount'] ?? 0), 2);
            $snap['tax_rate']            = (float) ($tax['rate'] ?? 0);
            $snap['tax_desc']            = (string) ($tax['desc'] ?? '');
            $snap['tax_reversal']        = !empty($tax['reversal']) ? 1 : 0;
            $snap['tax_reversal_amount'] = round((float) ($tax['reversal_amount'] ?? 0), 2);
            $snap['tax_inclusive']       = !empty($tax['inclusive']) ? 1 : 0;
            if (array_key_exists('tax_base', $tax)) {
                $snap['tax_base'] = round((float) $tax['tax_base'], 2);
            } elseif (array_key_exists('tax_base', $existing)) {
                $snap['tax_base'] = $existing['tax_base'];
            }
        } else {
            foreach (['tax_amount', 'tax_rate', 'tax_desc', 'tax_reversal', 'tax_reversal_amount', 'tax_inclusive', 'tax_base'] as $tax_key) {
                if (array_key_exists($tax_key, $existing)) {
                    $snap[$tax_key] = $existing[$tax_key];
                }
            }
        }

        // Option A: freeze the final byline string while U/D context still exists (create /
        // complete call this before maybe_cancel_old_sub). After the old plan is cancelled,
        // live line_billing_byline() loses "(proration)" wording.
        $product = $txn->product();
        if ($product && !empty($product->ID)) {
            $snap['byline'] = self::build_line_byline_for_txn($txn, $product);
        } elseif (array_key_exists('byline', $existing)) {
            $snap['byline'] = (string) $existing['byline'];
        }

        $txn->update_meta('_mepr_cart_price_snapshot', $snap);
    }

    /**
     * Build the checkout byline for a cart line while purchase context still exists.
     *
     * Switches to the transaction user when needed so maybe_prorate() (used inside
     * line_billing_byline) sees the member's old plan — critical on webhook completion
     * where the current user may not be the buyer.
     *
     * @param  MeprTransaction $txn     Line transaction.
     * @param  MeprProduct     $product Line product.
     * @return string
     */
    private static function build_line_byline_for_txn($txn, $product)
    {
        $line_code = null;
        if ((int) $txn->coupon_id > 0) {
            $order = $txn->order();
            if ($order instanceof MeprOrder && !empty($order->coupon_code)) {
                $line_code = (string) $order->coupon_code;
            }
        }

        $uid  = (int) $txn->user_id;
        $prev = get_current_user_id();
        // Price and tax logic reads the current user, so run it as the buyer; restored in the finally block.
        if ($uid > 0 && $uid !== $prev) {
            wp_set_current_user($uid);
        }

        try {
            return self::line_billing_byline($product, $line_code);
        } finally {
            if ($uid > 0 && (int) get_current_user_id() !== $prev) {
                wp_set_current_user($prev);
            }
        }
    }

    /**
     * Placed-order byline: prefer the string frozen in `_mepr_cart_price_snapshot`.
     *
     * Funnel offer snaps omit `byline`. Live catalog rebuild then hits trial_once
     * (the buyer already has this payment), so paint from the stored subscription
     * which still has the purchase-time trial. Otherwise fall back to catalog terms.
     *
     * @param  MeprTransaction  $txn     Line transaction.
     * @param  MeprOrder|null   $order   Parent order (optional; resolved from txn when null).
     * @param  MeprProduct|null $product Line product (optional; resolved from txn when null).
     * @return string
     */
    public static function line_display_byline($txn, $order = null, $product = null)
    {
        $snap = $txn->get_meta('_mepr_cart_price_snapshot', true);
        if (is_array($snap) && array_key_exists('byline', $snap)) {
            return (string) $snap['byline'];
        }

        $from_sub = self::byline_from_stored_subscription($txn);
        if ($from_sub !== '') {
            return $from_sub;
        }

        if (!$product instanceof MeprProduct) {
            $product = $txn->product();
        }
        if (!$product instanceof MeprProduct || empty($product->ID)) {
            return '';
        }

        if (!$order instanceof MeprOrder) {
            $order = $txn->order();
        }

        $line_code = ((int) $txn->coupon_id > 0 && $order instanceof MeprOrder)
            ? (string) $order->coupon_code
            : null;

        return self::line_billing_byline($product, $line_code ?: null);
    }

    /**
     * Thank-you / invoice terms from the stored subscription (purchase-time trial).
     *
     * Catalog rebuild via load_product_vars() strips trial when trial_once is on
     * and the buyer already has this line. The sub row still has trial fields.
     *
     * @param  MeprTransaction $txn Charge or confirmation row.
     * @return string Empty when the line has no stored trial to paint.
     */
    public static function byline_from_stored_subscription($txn)
    {
        if (!$txn instanceof MeprTransaction || (int) $txn->subscription_id <= 0) {
            return '';
        }

        $sub = $txn->subscription();
        if (!$sub instanceof MeprSubscription || empty($sub->trial) || (int) $sub->trial_days <= 0) {
            return '';
        }

        $paint                  = new MeprSubscription();
        $paint->id              = 0;
        $paint->user_id         = (int) $txn->user_id;
        $paint->product_id      = (int) $txn->product_id;
        $paint->price           = (float) $sub->price;
        $paint->period          = (int) $sub->period;
        $paint->period_type     = (string) $sub->period_type;
        $paint->trial           = true;
        $paint->trial_days      = (int) $sub->trial_days;
        $paint->trial_amount    = (float) $sub->trial_amount;
        $paint->trial_total     = (float) $sub->trial_total;
        $paint->prorated_trial  = !empty($sub->prorated_trial);
        $paint->limit_cycles    = $sub->limit_cycles;
        $paint->limit_cycles_num = $sub->limit_cycles_num;

        $currency = !empty($txn->currency)
            ? (string) $txn->currency
            : MeprCurrencyService::get_active_currency();

        if ((float) $txn->tax_rate > 0 && (float) $txn->tax_amount > 0) {
            self::apply_line_tax_to_byline_obj($paint, [
                'rate'   => (float) $txn->tax_rate,
                'amount' => (float) $txn->tax_amount,
                'desc'   => (string) $txn->tax_desc,
            ]);
        }

        return (string) MeprAppHelper::format_price_string(
            $paint,
            (float) $paint->price,
            true,
            null,
            true,
            null,
            $currency
        );
    }

    /**
     * Apply tax to a cart line and return the freeze payload for the price snapshot.
     *
     * Prefer a previously frozen rate (no live find_rate) when the snapshot already has
     * tax keys — completion / qty changes recompute amount only. Otherwise look up the
     * rate from billing (order creation / first freeze).
     *
     * Mutates `$txn` tax fields and amount/total (inclusive split).
     *
     * @param MeprTransaction $txn         Line transaction.
     * @param float           $line_charge Listed/discounted charge before tax split.
     * @param array           $billing     Checkout billing address.
     * @param MeprUser|null   $user        Customer for rate filters / reverse charge.
     * @param boolean         $use_frozen  Prefer frozen snapshot rate when present.
     *
     * @return array|null Tax freeze payload for write_price_snapshot(), or null when no tax applied.
     */
    public static function apply_line_tax(MeprTransaction $txn, $line_charge, array $billing, $user = null, $use_frozen = false)
    {
        $line_charge = (float) $line_charge;
        $frozen      = $txn->get_meta('_mepr_cart_price_snapshot', true);
        $has_frozen  = is_array($frozen) && array_key_exists('tax_rate', $frozen);

        if ($use_frozen && $has_frozen) {
            $reversal  = !empty($frozen['tax_reversal']);
            $rate      = (float) ($frozen['tax_rate'] ?? 0);
            $desc      = (string) ($frozen['tax_desc'] ?? '');
            $inclusive = !empty($frozen['tax_inclusive']);

            if ($reversal) {
                $reversal_amount = (float) ($frozen['tax_reversal_amount'] ?? 0);
                if ($reversal_amount <= 0.0 && $rate > 0.0 && $line_charge > 0.0) {
                    $reversal_amount = MeprCartTaxService::tax_amounts_for_rate($line_charge, $rate)['amount'];
                }
                $item_tax = [
                    'amount'           => 0.0,
                    'rate'             => $rate,
                    'desc'             => $desc !== '' ? $desc : __('Reverse Charge', 'memberpress'),
                    'net_amount'       => $line_charge,
                    'reversal'         => true,
                    'reversal_amount'  => $reversal_amount,
                    'inclusive'        => $inclusive,
                ];
            } elseif ($rate <= 0.0) {
                $item_tax = [
                    'amount'           => 0.0,
                    'rate'             => $rate,
                    'desc'             => $desc,
                    'net_amount'       => $line_charge,
                    'reversal'         => false,
                    'reversal_amount'  => 0.0,
                    'inclusive'        => $inclusive,
                ];
            } else {
                $split = MeprCartTaxService::tax_amounts_for_rate($line_charge, $rate);
                // Copy tax_amount only when this charge is still the one that freeze
                // was booked on. Missing tax_base (legacy) or a moved charge (proration,
                // qty, coupon): apply the frozen rate to the current line.
                $same_base = array_key_exists('tax_base', $frozen)
                    && round((float) $frozen['tax_base'], 2) === round($line_charge, 2);
                if ($same_base && array_key_exists('tax_amount', $frozen)) {
                    $frozen_tax = (float) $frozen['tax_amount'];
                    $item_tax   = [
                        'amount'           => $frozen_tax,
                        'rate'             => $rate,
                        'desc'             => $desc,
                        'net_amount'       => $inclusive ? round($line_charge - $frozen_tax, 2) : $line_charge,
                        'reversal'         => false,
                        'reversal_amount'  => 0.0,
                        'inclusive'        => $inclusive,
                    ];
                } else {
                    $item_tax = [
                        'amount'           => $split['amount'],
                        'rate'             => $rate,
                        'desc'             => $desc,
                        'net_amount'       => $split['net_amount'],
                        'reversal'         => false,
                        'reversal_amount'  => 0.0,
                        'inclusive'        => $inclusive,
                    ];
                }
            }
        } else {
            $country  = (string) ($billing['country']  ?? '');
            $state    = (string) ($billing['state']    ?? '');
            $city     = (string) ($billing['city']     ?? '');
            $postcode = (string) ($billing['postcode'] ?? '');
            $street   = (string) ($billing['street']   ?? '');

            if ($country === '' || !get_option('mepr_calculate_taxes')) {
                $txn->tax_amount          = 0.0;
                $txn->tax_rate            = 0.0;
                $txn->tax_desc            = '';
                $txn->tax_reversal_amount = 0.0;
                $txn->total               = $line_charge;
                return null;
            }

            $item_tax = null;
            $pid      = (int) $txn->product_id;
            $remembered = MeprCartTaxService::remembered_line_tax($pid);
            if (is_array($remembered)) {
                $reversal = !empty($remembered['reverse_charge']);
                $item_tax = [
                    'amount'           => (float) $remembered['amount'],
                    'rate'             => (float) $remembered['rate'],
                    'desc'             => (string) ($remembered['desc'] !== '' ? $remembered['desc'] : ($reversal ? __('Reverse Charge', 'memberpress') : '')),
                    'net_amount'       => (float) $remembered['net_amount'],
                    'reversal'         => $reversal,
                    'reversal_amount'  => (float) ($remembered['reversal_amount'] ?? 0),
                    'inclusive'        => MeprCartTaxService::is_inclusive(),
                    'vat_removal'      => !empty($remembered['vat_removal']),
                ];
            }

            if ($item_tax === null) {
                $live = MeprCartTaxService::calculate_item_tax(
                    (int) $txn->product_id,
                    $line_charge,
                    $country,
                    $state,
                    $city,
                    $postcode,
                    $user,
                    $street
                );

                $rate_obj  = $live['rate_obj'] ?? null;
                $reversal  = $rate_obj instanceof MeprTaxRate && !empty($rate_obj->reverse_charge);
                $inclusive = MeprCartTaxService::is_inclusive();

                $item_tax = [
                    'amount'           => (float) $live['amount'],
                    'rate'             => (float) $live['rate'],
                    'desc'             => (string) ($live['desc'] !== '' ? $live['desc'] : ($reversal ? __('Reverse Charge', 'memberpress') : '')),
                    'net_amount'       => (float) $live['net_amount'],
                    'reversal'         => $reversal,
                    'reversal_amount'  => (float) ($live['reversal_amount'] ?? 0),
                    'inclusive'        => $inclusive,
                    'vat_removal'      => !empty($live['vat_removal']),
                ];
            }
        }

        $vat_removal = !empty($item_tax['vat_removal']);
        if (
            !$vat_removal
            && !empty($item_tax['inclusive'])
            && !empty($item_tax['reversal'])
            && MeprTransactionsHelper::is_charging_business_net_price()
        ) {
            $vat_removal = true;
        }

        if ($vat_removal && !empty($item_tax['inclusive']) && $line_charge > 0.0) {
            $split                       = MeprCartTaxService::tax_amounts_for_rate($line_charge, (float) $item_tax['rate']);
            $item_tax['net_amount']      = $split['net_amount'];
            $item_tax['reversal_amount'] = $split['amount'];
            $item_tax['vat_removal']     = true;
        }

        $item_tax['tax_base']     = round($line_charge, 2);
        $txn->tax_amount          = (float) $item_tax['amount'];
        $txn->tax_rate            = (float) $item_tax['rate'];
        $txn->tax_desc            = (string) $item_tax['desc'];
        $txn->tax_reversal_amount = !empty($item_tax['reversal'])
            ? (float) ($item_tax['reversal_amount'] ?? 0)
            : 0.0;

        // Legacy Approach A: amount stores net when inclusive; tax row is additive toward total.
        if (!empty($item_tax['inclusive']) && (float) $item_tax['amount'] > 0) {
            $txn->amount = (float) $item_tax['net_amount'];
            $txn->total  = (float) $item_tax['net_amount'] + (float) $item_tax['amount'];
        } elseif (!empty($item_tax['vat_removal'])) {
            $txn->amount = (float) $item_tax['net_amount'];
            $txn->total  = (float) $item_tax['net_amount'];
        } else {
            $txn->amount = $line_charge;
            $txn->total  = $line_charge + (float) $item_tax['amount'];
        }

        return $item_tax;
    }

    /**
     * Whether the coupon changes anything about this product's pricing — price, first payment,
     * or trial. Decided by the legacy coupon math itself (apply_discount + maybe_apply_trial_override,
     * both membership-specific-aware), so a coupon set to 0 for a product reads as inert.
     *
     * @param  MeprProduct $product The line product.
     * @param  MeprCoupon  $coupon  The applied coupon.
     * @return boolean
     */
    public static function coupon_affects_product(MeprProduct $product, MeprCoupon $coupon): bool
    {
        $price = (float) MeprUtils::format_float((float) $product->price);

        if (
            (float) $coupon->apply_discount($price, false, $product) !== $price
            || (float) $coupon->apply_discount($price, true, $product) !== $price
        ) {
            return true;
        }

        return self::coupon_changes_trial($product, $coupon);
    }

    /**
     * Whether a line keeps its coupon given the units the allocation granted it (#3647).
     * The cap means at most X items benefit in ANY form (today's discount or renewal discount),
     * so a line with 0 units is stripped — as is an inert coupon (membership-specific value 0).
     *
     * @param  MeprProduct     $product The line product.
     * @param  MeprCoupon|null $coupon  The applied coupon, if any.
     * @param  integer         $units   Units allocated to this line.
     * @return boolean
     */
    public static function line_keeps_coupon(MeprProduct $product, ?MeprCoupon $coupon, int $units): bool
    {
        return $coupon instanceof MeprCoupon
            && self::coupon_affects_product($product, $coupon)
            && $units > 0;
    }

    /**
     * Whether the coupon is still valid for AT LEAST ONE item in the cart — the same applicability
     * test apply_coupon() uses. When false the coupon is orphaned (its product was removed) and
     * should be detached from the session. Items are keyed by product_id (cart session shape).
     *
     * @param  array           $items  Cart session items keyed by product_id.
     * @param  MeprCoupon|null $coupon The applied coupon, if any.
     * @return boolean
     */
    public static function coupon_applies_to_any_item($items, $coupon)
    {
        if (!$coupon instanceof MeprCoupon) {
            return false;
        }

        foreach ($items as $product_id => $item) {
            if (MeprCoupon::is_valid_coupon_code($coupon->post_title, (int) $product_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Clear the order's coupon header when no line actually kept the coupon — a product-specific
     * coupon left in the session with no eligible product must not show on the order. Mutates only;
     * the caller's existing store persists it.
     *
     * @param  MeprOrder $order The cart order (its transactions already stored).
     * @return void
     */
    public static function reconcile_order_coupon(MeprOrder $order): void
    {
        if ((int) $order->coupon_id <= 0) {
            return;
        }

        foreach (MeprTransaction::get_all_by_order_id($order->id) as $txn) {
            if ((int) $txn->coupon_id > 0) {
                return;
            }
        }

        $order->coupon_id   = 0;
        $order->coupon_code = '';
    }

    /**
     * Whether today's charge for this line is a paid trial the coupon leaves untouched — legacy
     * never applies a standard-mode discount to a paid trial (the recurring price still gets it).
     *
     * @param  MeprProduct $product The line product.
     * @param  MeprCoupon  $coupon  The applied coupon.
     * @return boolean
     */
    private static function coupon_skips_trial_charge(MeprProduct $product, MeprCoupon $coupon): bool
    {
        if (!$product->trial || (int) $product->trial_days <= 0 || $product->is_one_time_payment()) {
            return false;
        }

        return !self::coupon_changes_trial($product, $coupon);
    }

    /**
     * Whether the legacy trial override (100% kill / trial-override / first-payment) rewrites
     * this product's trial.
     *
     * @param  MeprProduct $product The line product.
     * @param  MeprCoupon  $coupon  The applied coupon.
     * @return boolean
     */
    private static function coupon_changes_trial(MeprProduct $product, MeprCoupon $coupon): bool
    {
        return self::coupon_overridden_trial_charge($product, $coupon) !== null;
    }

    /**
     * Today's charge (primary currency) when the coupon REPLACES the product's first payment —
     * trial-override, first-payment, or a 100%-off kill — computed by the legacy
     * maybe_apply_trial_override() so the override math is never re-implemented. Null when the
     * coupon leaves the product's trial/first charge unchanged (caller uses the standard discount).
     *
     * @param  MeprProduct $product The line product.
     * @param  MeprCoupon  $coupon  The applied coupon.
     * @return float|null
     */
    private static function coupon_overridden_trial_charge(MeprProduct $product, MeprCoupon $coupon): ?float
    {
        // Throwaway copy — maybe_apply_trial_override() mutates its argument.
        $probe = new MeprProduct((int) $product->ID);
        $coupon->maybe_apply_trial_override($probe);

        $unchanged = (bool) $probe->trial === (bool) $product->trial
            && (int) $probe->trial_days === (int) $product->trial_days
            && (float) $probe->trial_amount === (float) $product->trial_amount;

        if ($unchanged) {
            return null;
        }

        // A 100%-off kill removes the trial entirely — nothing due today.
        return $probe->trial ? (float) $probe->trial_amount : 0.0;
    }

    /**
     * First-payment coupon: today's charge in the line currency.
     *
     * Percent discounts apply on the buyer unit price. Fixed (dollar) amounts are stored in the
     * primary currency and converted before subtracting — same idea as GAP-MC-2 standard coupons.
     *
     * @param  MeprProduct $product    The line product.
     * @param  MeprCoupon  $coupon     The first-payment coupon.
     * @param  float       $unit_price Buyer-currency unit price.
     * @param  string      $currency   Buyer currency (uppercase).
     * @param  string      $primary    Primary / Base currency (uppercase).
     * @return float
     */
    private static function first_payment_today_amount(
        MeprProduct $product,
        MeprCoupon $coupon,
        float $unit_price,
        string $currency,
        string $primary
    ): float {
        if ($coupon->get_first_payment_discount_type($product) === 'percent') {
            return (float) $coupon->apply_discount($unit_price, true, $product);
        }

        $off = (float) $coupon->get_first_payment_discount_amount($product);
        if ($currency !== $primary) {
            $off = MeprExchangeRateService::convert($off, $primary, $currency);
        }

        return max(0.0, $unit_price - $off);
    }

    /**
     * Recurring (rebill) amount in the line currency after the coupon's standard discount.
     *
     * @param  MeprProduct $product    The line product.
     * @param  MeprCoupon  $coupon     The applied coupon.
     * @param  float       $unit_price Buyer-currency list / renewal unit price.
     * @param  string      $currency   Buyer currency (uppercase).
     * @param  string      $primary    Primary / Base currency (uppercase).
     * @return float
     */
    private static function recurring_amount_in_currency(
        MeprProduct $product,
        MeprCoupon $coupon,
        float $unit_price,
        string $currency,
        string $primary
    ): float {
        if ($coupon->get_discount_type($product) === 'percent') {
            return (float) $coupon->apply_discount($unit_price, false, $product);
        }

        $off = (float) $coupon->get_discount_amount($product);
        if ($currency !== $primary) {
            $off = MeprExchangeRateService::convert($off, $primary, $currency);
        }

        return max(0.0, $unit_price - $off);
    }

    /**
     * Allocate how many units of each eligible cart line the coupon may discount (#3647).
     *
     * Cap = min(remaining total uses, remaining per-user uses, limit_usage_to_x_items).
     * Order: unit price charged at checkout — lowest-first by default, highest when the coupon's
     * multi_item_discount_order says so; equal price → lowest product ID wins.
     *
     * @param  array         $eligible_lines Coupon-eligible lines only: [product_id => ['qty' => int, 'unit_price' => float]].
     * @param  MeprCoupon    $coupon         The applied coupon.
     * @param  MeprUser|null $user           The buyer (per-user cap skipped for guests).
     * @return array|null [product_id => units_to_discount], or null = no caps configured (discount all).
     */
    private static function allocate_coupon_units(array $eligible_lines, MeprCoupon $coupon, ?MeprUser $user): ?array
    {
        $remaining = PHP_INT_MAX;

        if ((int) $coupon->usage_amount > 0) {
            $remaining = min($remaining, max(0, (int) $coupon->usage_amount - (int) $coupon->usage_count));
        }

        if ($user instanceof MeprUser && (int) $user->ID > 0 && $coupon->is_usage_per_user_enabled()) {
            $user_usage = $coupon->get_user_coupon_usage((int) $user->ID);
            $remaining  = min($remaining, max(0, (int) $coupon->usage_per_user_count - (int) $user_usage));
        }

        if ((int) $coupon->limit_usage_to_x_items > 0) {
            $remaining = min($remaining, (int) $coupon->limit_usage_to_x_items);
        }

        if ($remaining === PHP_INT_MAX) {
            return null; // No cap configured — every eligible unit gets the discount (today's behavior).
        }

        // Rank by unit price (lowest-first default protects margin), ties by lowest product ID.
        $highest = $coupon->multi_item_discount_order === 'highest';
        uksort($eligible_lines, static function ($a, $b) use ($eligible_lines, $highest) {
            $pa = (float) $eligible_lines[$a]['unit_price'];
            $pb = (float) $eligible_lines[$b]['unit_price'];
            if ($pa !== $pb) {
                return $highest ? ($pb <=> $pa) : ($pa <=> $pb);
            }
            return (int) $a <=> (int) $b;
        });

        $allocation = [];
        foreach ($eligible_lines as $product_id => $line) {
            if ($remaining <= 0) {
                break;
            }
            $take = min((int) $line['qty'], $remaining);
            if ($take > 0) {
                $allocation[$product_id] = $take;
                $remaining              -= $take;
            }
        }

        return $allocation;
    }

    /**
     * Resolve the coupon's unit allocation for a set of items (#3647) — public entry for the
     * payment service's coupon re-apply; same pricing/ranking as the preview and order creation.
     *
     * @param  array         $items    Items array: [product_id => ['qty' => int], ...].
     * @param  MeprCoupon    $coupon   The applied coupon.
     * @param  string        $currency Active currency code ('' = primary).
     * @param  MeprUser|null $user     The buyer.
     * @return array|null [product_id => units], or null = no caps configured (discount all).
     */
    public static function resolve_coupon_allocation(array $items, MeprCoupon $coupon, string $currency, ?MeprUser $user): ?array
    {
        list(, $allocation) = self::price_lines_and_allocate($items, $coupon, $currency, $user);

        return $allocation;
    }

    /**
     * Price a single line — same basis as calculate_totals() / create_cart_order().
     *
     * Shared entry for funnel offers and any other single-line preview/charge path that must
     * match cart coupon math (trial-aware unit price, allocation caps, inert-coupon strip).
     *
     * @param  MeprProduct     $product  The line product.
     * @param  integer         $qty      Line quantity.
     * @param  string          $currency Active currency code ('' = primary).
     * @param  MeprCoupon|null $coupon   The applied coupon, if any.
     * @param  MeprUser|null   $user     The buyer (enables per-user caps).
     * @return array {
     * @type   float           $unit_price    Trial-aware gross unit basis.
     * @type   float           $line_discount Discount on allocated units.
     * @type   float           $line_charge   After-discount charge before tax.
     * @type   integer         $coupon_units  Units the coupon covers on this line.
     * @type   boolean         $keeps_coupon  Whether the coupon attaches to the line.
     * @type   boolean         $eligible      Whether the coupon is eligible for this product.
     * }
     */
    public static function price_line(MeprProduct $product, int $qty, string $currency, ?MeprCoupon $coupon, ?MeprUser $user): array
    {
        $qty        = max(1, $qty);
        $product_id = (int) $product->ID;
        $items      = [$product_id => ['qty' => $qty]];

        list($lines, $allocation) = self::price_lines_and_allocate($items, $coupon, $currency, $user);
        $line       = $lines[$product_id];
        $unit_price = (float) $line['unit_price'];

        $apply_qty = 0;
        if ($line['eligible']) {
            $apply_qty = $allocation === null ? $qty : (int) ($allocation[$product_id] ?? 0);
        }

        if ($line['is_prorated']) {
            $line_discount = $apply_qty > 0 && $line['prorated_coupon'] !== null
                ? max(0.0, ($unit_price - $line['prorated_coupon']) * $qty)
                : 0.0;
        } else {
            $line_discount = $apply_qty > 0 && $coupon instanceof MeprCoupon
                ? self::compute_line_discount($product, $unit_price, $apply_qty, $coupon, $currency)
                : 0.0;
        }

        $line_charge  = ($unit_price * $qty) - $line_discount;
        $coupon_units = self::line_keeps_coupon($product, $coupon, $apply_qty) ? $apply_qty : 0;

        return [
            'unit_price'    => $unit_price,
            'line_discount' => $line_discount,
            'line_charge'   => $line_charge,
            'coupon_units'  => $coupon_units,
            'keeps_coupon'  => $coupon_units > 0,
            'eligible'      => (bool) $line['eligible'],
        ];
    }

    /**
     * Price every cart line (currency, trial, proration) and allocate coupon units (#3647).
     *
     * Single source of truth for the "amount charged at checkout" basis, shared by the totals
     * preview and the charge path so they can never rank or cap differently.
     *
     * @param  array           $items    Items array: [product_id => ['qty' => int], ...].
     * @param  MeprCoupon|null $coupon   The applied coupon, if any.
     * @param  string          $currency Active currency code ('' = primary).
     * @param  MeprUser|null   $user     The buyer (enables proration + per-user caps).
     * @return array [lines, allocation] — lines keyed by product_id with
     *               {product, qty, unit_price, is_prorated, prorated_coupon, eligible};
     *               allocation = [product_id => units] or null (no caps — discount all).
     */
    private static function price_lines_and_allocate(array $items, ?MeprCoupon $coupon, string $currency, ?MeprUser $user): array
    {
        $lines          = [];
        $eligible_lines = [];

        foreach ($items as $product_id => $item_data) {
            $product_id = (int) $product_id;
            $qty        = (int) ($item_data['qty'] ?? 1);
            $product    = new MeprProduct($product_id);

            // Gross basis for this item — trial-aware and currency-specific (a trial product's
            // basis is its trial amount; a first-payment coupon skips the trial → basis is price).
            $unit_price = self::line_unit_price($product, $currency, $coupon instanceof MeprCoupon ? $coupon : null);

            // Legacy parity: a group upgrade/downgrade charges a prorated first payment. Reflect it
            // in the preview for the logged-in buyer (self-gates; charge + order reconcile regardless).
            // Subtotal uses the FULL-price proration; the coupon-adjusted proration is captured so the
            // coupon is applied exactly once (inside maybe_prorate, as legacy does) — never re-applied.
            $prorated_coupon = null;
            $is_prorated     = false;
            if ($user instanceof MeprUser && (int) $user->ID > 0) {
                $prorated_full = self::maybe_line_proration($product, $user, null, $currency);
                if ($prorated_full !== null) {
                    $is_prorated     = true;
                    $prorated_coupon = self::maybe_line_proration($product, $user, $coupon, $currency);

                    $unit_price = $prorated_full;
                }
            }

            // Coupon eligibility for this line: prorated lines resolved it inside maybe_line_proration
            // (null = not eligible on this U/D line); other lines via the standard validation, plus
            // an effect check — an inert coupon (e.g. membership-specific value 0) never attaches.
            $eligible = $coupon instanceof MeprCoupon && (
                $is_prorated
                    ? $prorated_coupon !== null
                    : MeprCoupon::is_valid_coupon_code($coupon->post_title, $product_id)
                        && self::coupon_affects_product($product, $coupon)
            );

            $lines[$product_id] = [
                'product'         => $product,
                'qty'             => $qty,
                'unit_price'      => $unit_price,
                'is_prorated'     => $is_prorated,
                'prorated_coupon' => $prorated_coupon,
                'eligible'        => $eligible,
            ];

            // Every eligible line competes for the capped units. The ranking price is the price
            // the discount actually reduces — for an untouched paid trial that's the renewal
            // price, not today's trial charge (which a standard-mode coupon never discounts).
            if ($eligible) {
                $ranking_price = (!$is_prorated && self::coupon_skips_trial_charge($product, $coupon))
                    ? (float) MeprCurrencyService::get_product_price($product_id, $currency)
                    : $unit_price;

                $eligible_lines[$product_id] = [
                    'qty'        => $qty,
                    'unit_price' => $ranking_price,
                ];
            }
        }

        // A null allocation = no caps configured — every eligible unit gets the discount (today's behavior).
        $allocation = !empty($eligible_lines) && $coupon instanceof MeprCoupon
            ? self::allocate_coupon_units($eligible_lines, $coupon, $user)
            : null;

        return [$lines, $allocation];
    }

    // -------------------------------------------------------------------------
    // Totals calculation
    // -------------------------------------------------------------------------

    /**
     * Calculate a complete totals breakdown for the given cart items.
     *
     * Accepts an items array (keyed by product_id with 'qty' sub-key) and optional
     * address fields for tax calculation. Uses the mepr_find_tax_rate filter for
     * per-item tax rates (same filter used by MeprTaxRate system).
     *
     * @param  array           $items          Items array: [product_id => ['qty' => int], ...].
     * @param  string          $country        ISO country code for tax lookup.
     * @param  string          $state          State/province code for tax lookup.
     * @param  string          $postcode       Postal/ZIP code for tax lookup.
     * @param  string          $city           City name for tax lookup.
     * @param  string          $street         Street address for tax lookup (optional).
     * @param  MeprCoupon|null $coupon         Optional coupon to apply discounts.
     * @param  string          $currency       Active currency code ('' = resolve the active currency).
     * @param  MeprUser|null   $user           The buyer (enables proration + per-user caps).
     * @param  boolean         $skip_tax_cache Price the Stripe Tax basket live, uncached — for callers that own a
     *                                         charged or booked figure (Pay Now, offline place_order).
     * @param  mixed           $pm             Stripe gateway to price on. Null = designated tax method.
     * @return array {
     * @type   float  $subtotal       Sum of base prices * quantities.
     * @type   float  $discount_total Total coupon discounts applied.
     * @type   float  $tax_total      Total tax amount across all items.
     * @type   float  $shipping_total Total shipping cost for physical items.
     * @type   float  $grand_total    Final amount: subtotal + shipping + tax - discount
     *                                (inclusive Approach A uses net subtotal/discount + additive tax).
     * @type   array  $line_items     Per-item breakdown.
     * }
     */
    public static function calculate_totals(
        array $items,
        string $country = '',
        string $state = '',
        string $postcode = '',
        string $city = '',
        string $street = '',
        ?MeprCoupon $coupon = null,
        string $currency = '',
        ?MeprUser $user = null,
        $skip_tax_cache = false,
        $pm = null
    ): array {
        // Resolve active currency if not explicitly passed.
        if (empty($currency)) {
            $currency = MeprCurrencyService::get_active_currency();
        }

        $subtotal        = 0.0;
        $discount_total  = 0.0;
        $shipping_total  = 0.0;
        $line_items      = [];
        $tax_items_input = []; // Keyed by product_id for MeprCartTaxService.
        $tax_inclusive   = MeprCartTaxService::is_inclusive();

        // Pass 1 — pricing + usage-limit allocation (#3647). Shared with the charge path so the
        // preview and the charged amounts can never rank/cap differently.
        list($lines, $allocation) = self::price_lines_and_allocate($items, $coupon, $currency, $user);

        // Pass 2 — discounts, shipping, tax inputs.
        foreach ($lines as $product_id => $line) {
            $product    = $line['product'];
            $qty        = $line['qty'];
            $unit_price = $line['unit_price'];

            $apply_qty = 0;
            if ($line['eligible']) {
                $apply_qty = $allocation === null ? $qty : (int) ($allocation[$product_id] ?? 0);
            }

            // For a prorated U/D line the coupon already lives in the proration, so the visible
            // discount is the difference (full − coupon-adjusted); other lines apply it per
            // allocated unit. Units beyond the allocation are charged full price.
            if ($line['is_prorated']) {
                $line_discount = $apply_qty > 0 && $line['prorated_coupon'] !== null
                    ? max(0.0, ($unit_price - $line['prorated_coupon']) * $qty)
                    : 0.0;
            } else {
                $line_discount = $apply_qty > 0
                    ? self::compute_line_discount($product, $unit_price, $apply_qty, $coupon, $currency)
                    : 0.0;
            }

            $line_base           = $unit_price * $qty;
            $line_after_discount = $line_base - $line_discount;

            // Collect item data for batch tax calculation after the loop.
            $tax_items_input[$product_id] = [
                'qty'                 => $qty,
                'line_after_discount' => $line_after_discount,
            ];

            // Shipping for physical products.
            $line_shipping     = 0.0;
            $requires_shipping = get_post_meta($product_id, MeprProduct::$requires_shipping_str, true);
            if ($requires_shipping) {
                $shipping_cost = (float) get_post_meta($product_id, MeprProduct::$shipping_cost_str, true);
                $line_shipping = $shipping_cost * $qty;
            }

            // Accumulate subtotal, discount, and shipping (tax calculated after loop).
            $subtotal       += $line_base;
            $discount_total += $line_discount;
            $shipping_total += $line_shipping;

            $line_items[] = [
                'product_id'          => $product_id,
                'qty'                 => $qty,
                'unit_price'          => $unit_price,
                'line_base'           => $line_base,
                'line_discount'       => $line_discount,
                'line_after_discount' => $line_after_discount,
                'line_total'          => $line_after_discount,
                'line_shipping'       => $line_shipping,
                'discounted_units'    => $apply_qty,
            ];
        }

        // Exclusive: listed subtotal + additive tax (grouped via tax service).
        // Inclusive Approach A: net lines/subtotal/discount + additive tax = total
        // (checkout sidebar matches thank-you). display_* / line_base_gross stay listed
        // for Stripe Tax / charge amounts.
        $tax_items      = [];
        $tax_total      = 0.0;
        $calculation_id = '';
        $tax_engine     = '';

        // Listed amounts before any inclusive net conversion (checkout sidebar UX).
        $display_subtotal       = $subtotal;
        $display_discount_total = $discount_total;
        foreach ($line_items as $idx => $line_row) {
            $line_items[$idx]['line_base_gross']     = (float) $line_row['line_base'];
            $line_items[$idx]['line_discount_gross'] = (float) $line_row['line_discount'];
        }

        $stripe_basket = null;
        if ($country !== '') {
            $stripe_basket = MeprCartTaxService::price_stripe_basket(
                $tax_items_input,
                $country,
                $state,
                $city,
                $postcode,
                $user,
                $street,
                $currency,
                false,
                $pm,
                $skip_tax_cache
            );
        }

        if (is_array($stripe_basket)) {
            $calculation_id = (string) ($stripe_basket['calculation_id'] ?? '');
            $tax_engine     = class_exists('MeprOrderQuote')
                ? MeprOrderQuote::ENGINE_STRIPE_AUTOMATIC
                : 'stripe-automatic';
            $tax_items      = $stripe_basket['tax_items'];
            $tax_total      = array_sum(array_column($tax_items, 'amount'));

            if ($tax_inclusive && empty($stripe_basket['reverse_charge'])) {
                $net_subtotal = 0.0;
                $net_discount = 0.0;
                $tax_total    = 0.0;

                foreach ($line_items as $idx => $line_row) {
                    $product_id   = (int) ($line_row['product_id'] ?? 0);
                    $lt           = $stripe_basket['line_taxes'][$product_id] ?? null;
                    $qty          = max(1, (int) $line_row['qty']);
                    $line_base    = (float) $line_row['line_base_gross'];
                    $line_tax_amt = is_array($lt) ? (float) $lt['amount'] : 0.0;
                    $rate         = is_array($lt) ? (float) $lt['rate'] : 0.0;

                    if ($rate > 0.0 && $line_tax_amt > 0.0) {
                        // Use Stripe's exclusive split, not the rate-table net. Mixing
                        // those is how listed $140 became a $139.99 PaymentIntent.
                        $post_net      = (float) $lt['net_amount'];
                        $disc_gross    = (float) ($line_row['line_discount_gross'] ?? 0);
                        $listed_after  = $line_base - $disc_gross;
                        $line_net_disc = 0.0;
                        if ($disc_gross > 0.0 && $listed_after > 0.0) {
                            $line_net_disc = round($disc_gross * ($post_net / $listed_after), 2);
                        }
                        $pre_net = $post_net + $line_net_disc;
                        $tax_total    += $line_tax_amt;
                        $net_subtotal += $pre_net;
                        $net_discount += $line_net_disc;

                        $line_items[$idx]['unit_price']          = round($pre_net / $qty, 2);
                        $line_items[$idx]['line_base']           = $pre_net;
                        $line_items[$idx]['line_discount']       = $line_net_disc;
                        $line_items[$idx]['line_after_discount'] = $post_net;
                        $line_items[$idx]['line_total']          = $post_net;
                    } else {
                        $net_subtotal += $line_base;
                        $net_discount += (float) $line_items[$idx]['line_discount_gross'];
                    }
                }

                if ($tax_total > 0.0) {
                    $subtotal       = $net_subtotal;
                    $discount_total = $net_discount;
                }
            }
        } elseif ($tax_inclusive && get_option('mepr_calculate_taxes') && $country !== '') {
            $line_by_pid = [];
            foreach ($line_items as $idx => $line_row) {
                $line_by_pid[(int) $line_row['product_id']] = $idx;
            }

            // One find_rate pass per product; convert to net only after no reverse-charge hit.
            $per_line_tax = [];
            $has_reversal = false;
            foreach ($tax_items_input as $tax_product_id => $tax_item_data) {
                $tax_product_id = (int) $tax_product_id;
                $idx            = $line_by_pid[$tax_product_id] ?? null;
                if ($idx === null) {
                    continue;
                }

                $line_tax = MeprCartTaxService::calculate_item_tax(
                    $tax_product_id,
                    (float) ($tax_item_data['line_after_discount'] ?? 0.0),
                    $country,
                    $state,
                    $city,
                    $postcode,
                    $user,
                    $street
                );
                $rate_obj = $line_tax['rate_obj'] ?? null;
                if ($rate_obj instanceof MeprTaxRate && !empty($rate_obj->reverse_charge)) {
                    $has_reversal = true;
                    break;
                }
                $per_line_tax[$idx] = $line_tax;
            }

            if ($has_reversal) {
                $tax_items = [
                    [
                        'amount'       => 0.00,
                        'percent'      => 0.0,
                        'type'         => 'Reverse Charge',
                        'post_title'   => '',
                        'product_id'   => 0,
                        'product_name' => '',
                    ],
                ];
            } else {
                $tax_rows     = [];
                $net_subtotal = 0.0;
                $net_discount = 0.0;

                foreach ($per_line_tax as $idx => $line_tax) {
                    $line_base    = (float) $line_items[$idx]['line_base_gross'];
                    $qty          = max(1, (int) $line_items[$idx]['qty']);
                    $rate         = (float) $line_tax['rate'];
                    $line_tax_amt = (float) $line_tax['amount'];
                    $rate_obj     = $line_tax['rate_obj'] ?? null;
                    $product_id   = (int) ($line_items[$idx]['product_id'] ?? 0);

                    if ($rate > 0.0 && $line_tax_amt > 0.0) {
                        $pre_net       = MeprCartTaxService::tax_amounts_for_rate($line_base, $rate)['net_amount'];
                        $post_net      = (float) $line_tax['net_amount'];
                        $line_net_disc = max(0.0, $pre_net - $post_net);
                        $desc          = $line_tax['desc'] ?: 'Tax';

                        $tax_rows[] = [
                            'amount'       => round($line_tax_amt, 2),
                            'percent'      => $rate,
                            'type'         => $desc,
                            'post_title'   => ($rate_obj instanceof MeprTaxRate && !empty($rate_obj->tax_class))
                                ? $rate_obj->tax_class
                                : 'standard',
                            'product_id'   => $product_id,
                            'product_name' => MeprCartTaxService::product_name_for_tax_label($product_id),
                        ];
                        $tax_total += $line_tax_amt;

                        $net_subtotal += $pre_net;
                        $net_discount += $line_net_disc;

                        // Money/order path stays Approach A net; gross kept on *_gross for checkout UX.
                        $line_items[$idx]['unit_price']          = round($pre_net / $qty, 2);
                        $line_items[$idx]['line_base']           = $pre_net;
                        $line_items[$idx]['line_discount']       = $line_net_disc;
                        $line_items[$idx]['line_after_discount'] = $post_net;
                        $line_items[$idx]['line_total']          = $post_net;
                    } else {
                        // Exempt / zero-rate: listed amounts are already net of tax.
                        $net_subtotal += $line_base;
                        $net_discount += (float) $line_items[$idx]['line_discount_gross'];
                    }
                }

                if ($tax_total > 0.0) {
                    $tax_items      = $tax_rows;
                    $subtotal       = $net_subtotal;
                    $discount_total = $net_discount;
                }
            }
        } else {
            $tax_items = MeprCartTaxService::calculate_cart_tax_items(
                $tax_items_input,
                $country,
                $state,
                $city,
                $postcode,
                $user,
                $street,
                $currency,
                $skip_tax_cache,
                $pm
            );
            $tax_total = array_sum(array_column($tax_items, 'amount'));
        }

        $removal_map = [];
        if (is_array($stripe_basket) && !empty($stripe_basket['line_taxes'])) {
            $removal_map = $stripe_basket['line_taxes'];
        } else {
            foreach ($tax_items_input as $tax_product_id => $tax_item_data) {
                $split = MeprCartTaxService::vat_removal_split(
                    (int) $tax_product_id,
                    (float) ($tax_item_data['line_after_discount'] ?? 0.0),
                    $country,
                    $state,
                    $city,
                    $postcode,
                    $user,
                    $street
                );
                if (is_array($split)) {
                    $removal_map[(int) $tax_product_id] = $split;
                }
            }
        }

        $stripped = self::apply_vat_removal_line_prices($line_items, $removal_map);
        if (is_array($stripped)) {
            $line_items             = $stripped['line_items'];
            $subtotal               = $stripped['subtotal'];
            $discount_total         = $stripped['discount_total'];
            $display_subtotal       = $subtotal;
            $display_discount_total = $discount_total;
        }

        $grand_total = $subtotal + $shipping_total + $tax_total - $discount_total;

        // Inclusive: listed prices already include tax. Charge that listed total
        // (not net + Stripe tax), or a residual penny appears vs Tax → Transactions.
        if ($tax_inclusive && !is_array($stripped) && $tax_total > 0.0) {
            $grand_total = $display_subtotal + $shipping_total - $display_discount_total;
        }

        return [
            'subtotal'               => round($subtotal, 2),
            'discount_total'         => round($discount_total, 2),
            // Listed/gross for checkout sidebar when inclusive (byline/$30/$11 space).
            'display_subtotal'       => round($display_subtotal, 2),
            'display_discount_total' => round($display_discount_total, 2),
            'tax_total'              => round($tax_total, 2),
            'tax_items'              => $tax_items,
            'shipping_total'         => round($shipping_total, 2),
            'grand_total'            => round($grand_total, 2),
            'line_items'             => $line_items,
            'currency'               => $currency,
            'tax_inclusive'          => $tax_inclusive,
            'calculation_id'         => $calculation_id,
            'tax_engine'             => $tax_engine,
        ];
    }

    // -------------------------------------------------------------------------
    // Checkout data persistence
    // -------------------------------------------------------------------------

    /**
     * Product ids the buyer is signing up with, from a cart session (items are keyed by product id).
     *
     * @param  MeprCartSession|null $session The cart session.
     * @return integer[]
     */
    public static function session_product_ids(?MeprCartSession $session): array
    {
        if (!$session) {
            return [];
        }

        $product_ids = array_map('intval', array_keys(MeprCartSessionService::get_items($session)));

        /**
         * Filters the cart product ids that email add-ons read from mepr_signup_product_ids at signup.
         *
         * Lets add-ons drop cart lines that registration wouldn't count, e.g. funnel order bumps.
         *
         * @param integer[]       $product_ids Cart product ids.
         * @param MeprCartSession $session     The cart session.
         */
        $product_ids = (array) MeprHooks::apply_filters('mepr_cart_signup_product_ids', $product_ids, $session);

        return array_values(array_filter(array_map('intval', $product_ids)));
    }

    /**
     * Runs a callback while mepr_signup_product_ids answers with the cart session's product ids.
     *
     * The ids are answered only while the callback runs; outside it, the filter returns the caller's value.
     *
     * @param  MeprCartSession|null $session  The cart session.
     * @param  callable             $callback Code that fires the signup hooks.
     * @return void
     */
    public static function with_signup_product_ids(?MeprCartSession $session, callable $callback): void
    {
        $product_ids = self::session_product_ids($session);
        $answer      = static function () use ($product_ids): array {
            return $product_ids;
        };

        add_filter('mepr_signup_product_ids', $answer);

        try {
            $callback();
        } finally {
            remove_filter('mepr_signup_product_ids', $answer);
        }
    }

    /**
     * Get the checkout data stored in the cart session.
     *
     * Checkout data (billing/shipping address, custom fields) is stored inside
     * the session's cart_data JSON under the 'checkout_data' key, separate from
     * the 'items' key so they never overwrite each other.
     *
     * @param  MeprCartSession $session The cart session.
     * @return array The checkout data array, or empty array if none stored yet.
     */
    public static function get_checkout_data(MeprCartSession $session): array
    {
        $data = json_decode($session->cart_data, true);

        if (!is_array($data)) {
            return [];
        }

        return isset($data['checkout_data']) && is_array($data['checkout_data'])
            ? $data['checkout_data']
            : [];
    }

    /**
     * Save checkout data into the cart session.
     *
     * Merges checkout_data into the existing cart_data JSON, preserving the
     * 'items' key and any other existing keys. Persists via MeprCartSession::update().
     *
     * @param  MeprCartSession $session       The cart session.
     * @param  array           $checkout_data The checkout form data to persist.
     * @return void
     */
    public static function save_checkout_data(MeprCartSession $session, array $checkout_data): void
    {
        $data = json_decode($session->cart_data, true);

        if (!is_array($data)) {
            $data = ['items' => []];
        }

        $data['checkout_data'] = $checkout_data;
        $session->cart_data    = wp_json_encode($data);
        MeprCartSession::update($session);
    }

    /**
     * Store the display calculation id/engine on checkout data.
     *
     * Empty on rate-path fallback. Slice 2 must mint a fresh id at Pay Now.
     *
     * @param  array $checkout_data Existing checkout data.
     * @param  array $totals        Result from calculate_totals().
     * @return array
     */
    public static function merge_tax_calculation_meta($checkout_data, $totals)
    {
        if (!is_array($checkout_data)) {
            $checkout_data = [];
        }

        $checkout_data['calculation_id'] = (string) ($totals['calculation_id'] ?? '');
        $checkout_data['tax_engine']     = (string) ($totals['tax_engine'] ?? '');

        return $checkout_data;
    }

    /**
     * Whether any cart line requires payment now or at renewal (legacy MeprProduct::is_payment_required).
     *
     * @param  array           $items  Cart items keyed by product_id.
     * @param  MeprCoupon|null $coupon The applied coupon, if any.
     * @return boolean
     */
    public static function cart_requires_payment(array $items, ?MeprCoupon $coupon): bool
    {
        $code = $coupon instanceof MeprCoupon ? $coupon->post_title : null;
        foreach (array_keys($items) as $product_id) {
            if ((new MeprProduct((int) $product_id))->is_payment_required($code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the cart can be completed through the built-in free checkout: nothing is due
     * now and nothing is due at renewal.
     *
     * @param  float           $grand_total Calculated grand total.
     * @param  array           $items       Cart items keyed by product_id.
     * @param  MeprCoupon|null $coupon      The applied coupon, if any.
     * @return boolean
     */
    public static function is_free_checkout(float $grand_total, array $items, ?MeprCoupon $coupon): bool
    {
        return $grand_total <= 0 && !self::cart_requires_payment($items, $coupon);
    }

    /**
     * Coupon-aware pricing terms byline for a cart line, honoring the product's
     * "Product Pricing Terms" setting. Empty when hidden or when the terms
     * would just repeat the bare price.
     *
     * Bylines follow signup `product_terms` tax display: both halves are gross when tax
     * applies, with "(price includes taxes)" from format_price_string. Money columns /
     * calculate_totals / charge path are unchanged (Tax row + Total still own the numbers).
     *
     * Multi-currency: when a coupon is applied, amounts are computed in the buyer currency
     * (same math as compute_line_discount) so Base USD figures are never shown with a ¥/€ symbol.
     *
     * @param  MeprProduct $product     The line product.
     * @param  string|null $coupon_code Applied coupon code, if any.
     * @param  float|null  $unit_price  Charged unit when VAT removal stripped the listed price.
     * @param  boolean     $vat_removal Whether this line charges the exclusive net.
     * @param  array|null  $line_tax    Totals tax for this line (rate/amount/desc). Display only.
     * @return string
     */
    public static function line_billing_byline(MeprProduct $product, ?string $coupon_code, $unit_price = null, $vat_removal = false, $line_tax = null)
    {
        if ($product->register_price_action === 'hidden') {
            return '';
        }

        $line_coupon = null;

        // A coupon only shapes this line's terms when it applies to THIS product AND actually
        // changes its pricing — otherwise the "with coupon" wording would leak onto unrelated
        // lines or onto lines where a membership-specific value of 0 makes it inert.
        if ($coupon_code && MeprFeatures::class_usable('MeprCoupon')) {
            $line_coupon = MeprCoupon::get_one_from_code($coupon_code);
            if (
                !$line_coupon instanceof MeprCoupon
                || !MeprCoupon::is_valid_coupon_code($coupon_code, (int) $product->ID)
                || !self::coupon_affects_product($product, $line_coupon)
            ) {
                $coupon_code = null;
                $line_coupon = null;
            }
        }

        if ($product->register_price_action === 'custom' && !empty($product->register_price) && empty($coupon_code)) {
            return stripslashes($product->register_price);
        }

        $currency = MeprCurrencyService::get_active_currency();

        if ($line_coupon instanceof MeprCoupon) {
            return self::currency_aware_coupon_byline($product, $line_coupon, $currency, $line_tax);
        }

        $terms = self::cart_product_terms($product, $unit_price, $vat_removal, $line_tax);
        $bare  = MeprAppHelper::format_currency(
            (float) MeprCurrencyService::get_product_price((int) $product->ID, $currency),
            true,
            true,
            true,
            $currency
        );

        // Terms are still primarily period/proration wording; skip when they only repeat the bare price.
        return $terms !== $bare ? $terms : '';
    }

    /**
     * Period / proration terms for a cart line (signup-shaped, tax-inclusive when tax applies).
     *
     * @param  MeprProduct $product     The line product.
     * @param  float|null  $unit_price  Charged unit when VAT removal stripped the listed price.
     * @param  boolean     $vat_removal Whether this line charges the exclusive net.
     * @param  array|null  $line_tax    Totals tax for this line (rate/amount/desc). Display only.
     * @return string
     */
    private static function cart_product_terms($product, $unit_price = null, $vat_removal = false, $line_tax = null)
    {
        $user = MeprUtils::get_currentuserinfo();

        if ($product->is_one_time_payment()) {
            if (!$vat_removal && is_array($line_tax)) {
                $currency       = MeprCurrencyService::get_active_currency();
                $display        = clone $product;
                $display->price = (float) MeprCurrencyService::get_product_price((int) $product->ID, $currency);
                self::apply_line_tax_to_byline_obj($display, $line_tax);

                return MeprAppHelper::format_price_string(
                    $display,
                    (float) $display->price,
                    true,
                    null,
                    true,
                    null,
                    $currency
                );
            }

            return MeprProductsHelper::format_currency($product);
        }

        // Same scaffolding as product_terms() — keep tax so both halves are gross with parenthetical.
        $tmp_sub          = new MeprSubscription();
        $tmp_sub->id      = 0;
        $tmp_sub->user_id = ($user === false) ? 0 : $user->ID;
        $tmp_sub->load_product_vars($product, null, true);
        $tmp_sub->maybe_prorate();

        if ($vat_removal) {
            $tmp_sub->tax_amount          = 0;
            $tmp_sub->tax_rate            = 0;
            $tmp_sub->tax_desc            = '';
            $tmp_sub->tax_reversal_amount = 0;
            if ($unit_price !== null) {
                $tmp_sub->price  = (float) $unit_price;
                $tmp_sub->amount = (float) $unit_price;
            }
        }

        $currency = MeprCurrencyService::get_active_currency();
        $primary  = strtoupper(MeprOptions::fetch()->currency_code ?: 'USD');
        $currency = strtoupper($currency ?: $primary);

        // Catalog trial is stored in the primary currency. Convert it (override-aware)
        // so "N Days for $X" is not primary digits with the shopper's symbol. Prorated
        // U/D trials stay on maybe_prorate() amounts.
        if (
            $tmp_sub->trial
            && (int) $tmp_sub->trial_days > 0
            && empty($tmp_sub->prorated_trial)
        ) {
            $tmp_sub->trial_amount = (float) MeprCurrencyService::get_product_trial_amount(
                (int) $product->ID,
                $currency
            );
            if ((float) $tmp_sub->trial_total > 0 && $currency !== $primary) {
                $tmp_sub->trial_total = MeprExchangeRateService::convert(
                    (float) $tmp_sub->trial_total,
                    $primary,
                    $currency
                );
                if ((float) $tmp_sub->trial_tax_amount > 0) {
                    $tmp_sub->trial_tax_amount = MeprExchangeRateService::convert(
                        (float) $tmp_sub->trial_tax_amount,
                        $primary,
                        $currency
                    );
                }
            }
        }

        if (!$vat_removal) {
            self::apply_line_tax_to_byline_obj($tmp_sub, $line_tax);
        }

        return MeprAppHelper::format_price_string($tmp_sub, $tmp_sub->price, true, null, true, null, $currency);
    }

    /**
     * Every renewal a cart's recurring lines commit to, in the buyer's currency.
     *
     * The charge taken at checkout is only the first of a cart's payments. A
     * payment method has to be able to take all of them, so the amounts here
     * join today's total to form the range the Payment Element is judged
     * against.
     *
     * @param  array           $totals   Calculated totals from calculate_totals().
     * @param  MeprCoupon|null $coupon   The applied coupon, or null.
     * @param  string          $currency Buyer currency code.
     * @return float[] The gross amount each recurring line renews at.
     */
    public static function cart_renewal_amounts(array $totals, ?MeprCoupon $coupon, string $currency): array
    {
        $line_items = isset($totals['line_items']) && is_array($totals['line_items']) ? $totals['line_items'] : [];
        $tax_items  = isset($totals['tax_items']) && is_array($totals['tax_items']) ? $totals['tax_items'] : [];
        $renewals   = [];

        foreach ($line_items as $line) {
            $product_id = isset($line['product_id']) ? (int) $line['product_id'] : 0;

            if ($product_id <= 0) {
                continue;
            }

            $product = new MeprProduct($product_id);

            if (empty($product->ID)) {
                continue;
            }

            $renewal = self::line_renewal_amount($product, $coupon, $currency, $line, $tax_items);

            if ($renewal === null) {
                continue;
            }

            $renewals[] = $renewal;
        }

        return $renewals;
    }

    /**
     * The gross amount one cart line renews at, in the buyer's currency.
     *
     * The renewal is the line's recurring price, so proration and trials take
     * no part in it: they shape the first period only. A quantity takes no part
     * either, because create_subscription() sends no quantity and the line
     * renews at one unit however many it bought.
     *
     * @param  MeprProduct     $product   The line product.
     * @param  MeprCoupon|null $coupon    The applied coupon, or null.
     * @param  string          $currency  Buyer currency code.
     * @param  array           $line      The line's row from calculate_totals().
     * @param  array           $tax_items The tax rows from calculate_totals().
     * @return float|null The gross renewal, or null when the line renews nothing.
     */
    private static function line_renewal_amount(
        MeprProduct $product,
        ?MeprCoupon $coupon,
        string $currency,
        array $line,
        array $tax_items
    ): ?float {
        if ($product->is_one_time_payment()) {
            return null;
        }

        $primary  = strtoupper(MeprOptions::fetch()->currency_code ?: 'USD');
        $currency = strtoupper($currency ?: $primary);
        $listed   = (float) MeprCurrencyService::get_product_price((int) $product->ID, $currency);

        // The coupon reaches the renewal only on a line it was actually allocated
        // to. discounted_units is the same count create_cart_order() uses to decide
        // whether the stored subscription keeps the coupon, so the figure here and
        // the amount Stripe rebills agree.
        if ($coupon instanceof MeprCoupon && self::line_keeps_coupon_units($line)) {
            $listed = self::recurring_amount_in_currency($product, $coupon, $listed, $currency, $primary);
        }

        return self::gross_renewal($listed, (int) $product->ID, $tax_items);
    }

    /**
     * Whether the coupon was allocated to this line.
     *
     * @param  array $line The line's row from calculate_totals().
     * @return boolean
     */
    private static function line_keeps_coupon_units(array $line): bool
    {
        if (!array_key_exists('discounted_units', $line)) {
            return false;
        }

        return (int) $line['discounted_units'] > 0;
    }

    /**
     * Gross a listed renewal with the tax rate its own line carries.
     *
     * The rate comes from the line rather than from an address, because the
     * subscription item is created with the line's own rate frozen onto it,
     * and that is the rate the renewal invoice charges. An inclusive listed
     * price is already the gross.
     *
     * @param  float   $listed     The listed recurring amount in the buyer's currency.
     * @param  integer $product_id The line product.
     * @param  array   $tax_items  The tax rows from calculate_totals().
     * @return float
     */
    private static function gross_renewal(float $listed, int $product_id, array $tax_items): float
    {
        // An inclusive listed price already contains its tax.
        if ($listed <= 0.00 || MeprCartTaxService::is_inclusive()) {
            return $listed;
        }

        foreach ($tax_items as $row) {
            if (!is_array($row) || (int) ($row['product_id'] ?? 0) !== $product_id) {
                continue;
            }

            $rate = (float) ($row['percent'] ?? $row['rate'] ?? 0);

            if ($rate <= 0.0) {
                continue;
            }

            // The cart's own line-tax maths, so the renewal rounds the way the
            // charge beside it in the range does.
            $tax = MeprCartTaxService::tax_amounts_for_rate($listed, $rate);

            return round($listed + (float) $tax['amount'], 2);
        }

        return $listed;
    }

    /**
     * Build a coupon byline using buyer-currency today / renewal amounts.
     *
     * Upgrade/downgrade lines mirror signup `product_terms` / `display_invoice`: load with the
     * coupon, run `maybe_prorate()` for the logged-in user, then format — so the byline keeps
     * "N Days for $X (proration) then $Y / Period with coupon CODE" instead of dropping to a
     * full-cycle coupon-only string. Non-prorated lines keep the multi-currency coupon math.
     *
     * @param  MeprProduct $product  The line product.
     * @param  MeprCoupon  $coupon   The applied coupon.
     * @param  string      $currency Buyer currency code.
     * @param  array|null  $line_tax Totals tax for this line (rate/amount/desc). Display only.
     * @return string
     */
    private static function currency_aware_coupon_byline(MeprProduct $product, MeprCoupon $coupon, string $currency, $line_tax = null)
    {
        $primary  = strtoupper(MeprOptions::fetch()->currency_code ?: 'USD');
        $currency = strtoupper($currency ?: $primary);
        $unit     = (float) MeprCurrencyService::get_product_price((int) $product->ID, $currency);

        if ($product->is_one_time_payment()) {
            $discount = self::compute_line_discount($product, $unit, 1, $coupon, $currency);
            $today          = max(0.0, $unit - $discount);
            $display        = clone $product;
            $display->price = $today;
            self::apply_line_tax_to_byline_obj($display, $line_tax);

            return MeprAppHelper::format_price_string(
                $display,
                (float) $display->price,
                true,
                $coupon->post_title,
                true,
                null,
                $currency
            );
        }

        // Signup parity: current user + coupon in load_product_vars + maybe_prorate (see
        // MeprProductsHelper::product_terms / display_invoice). Previously user_id was forced to 0
        // and proration was skipped, so upgrade bylines collapsed to "$Y / Month with coupon".
        // Keep tax on the tmp sub so format_price_string shows gross halves + parenthetical.
        $user         = MeprUtils::get_currentuserinfo();
        $tmp          = new MeprSubscription();
        $tmp->id      = 0;
        $tmp->user_id = ($user === false) ? 0 : (int) $user->ID;
        $tmp->load_product_vars($product, $coupon->post_title, true);
        $tmp->maybe_prorate();

        if ($tmp->prorated_trial) {
            $trial_amount = self::from_display_currency((float) $tmp->trial_amount, $currency);
            $trial_total  = self::from_display_currency((float) $tmp->trial_total, $currency);
            $trial_tax    = self::from_display_currency((float) $tmp->trial_tax_amount, $currency);
            $recurring    = self::from_display_currency((float) $tmp->price, $currency);
            $tax_amount   = self::from_display_currency((float) $tmp->tax_amount, $currency);
            $total        = self::from_display_currency((float) $tmp->total, $currency);

            $tmp->trial_amount     = $trial_amount;
            $tmp->trial_total      = $trial_total;
            $tmp->trial_tax_amount = $trial_tax;
            $tmp->price            = $recurring;
            $tmp->total            = $total;
            $tmp->amount           = $recurring;
            $tmp->tax_amount       = $tax_amount;

            self::apply_line_tax_to_byline_obj($tmp, $line_tax);

            return MeprAppHelper::format_price_string(
                $tmp,
                $recurring,
                true,
                $coupon->post_title,
                true,
                null,
                $currency
            );
        }

        $mode     = $coupon->get_discount_mode($product);
        $override = $mode === 'trial-override' ? self::coupon_overridden_trial_charge($product, $coupon) : null;

        if ($mode === 'first-payment') {
            $today             = self::first_payment_today_amount($product, $coupon, $unit, $currency, $primary);
            $tmp->trial        = true;
            $tmp->trial_amount = $today;
            $tmp->set_trial_taxes();
            // A 100% standard discount kills trial_days in maybe_apply_trial_override;
            // first-payment still needs one billing period so the terms show "1 Month for $X then".
            if ((int) $tmp->trial_days <= 0) {
                $tmp->trial_days = (int) $tmp->days_in_this_period(true);
            }
        } elseif ($override !== null) {
            if ($currency !== $primary) {
                $override = MeprExchangeRateService::convert($override, $primary, $currency);
            }
            $tmp->trial_amount = (float) $override;
            $tmp->set_trial_taxes();
        } elseif ($tmp->trial && (int) $tmp->trial_days > 0) {
            // The coupon keeps the product's own trial, which is stored in the primary currency.
            $tmp->trial_amount = MeprCurrencyService::get_product_trial_amount((int) $product->ID, $currency);
            $tmp->set_trial_taxes();
        }

        // Buyer-currency coupon math may replace list amounts; recompute tax so the byline
        // stays signup-shaped (gross halves + parenthetical) without stripping.
        $recurring = self::recurring_amount_in_currency($product, $coupon, $unit, $currency, $primary);
        $tmp->set_subtotal($recurring);
        $tmp->amount = (float) $tmp->price;

        self::apply_line_tax_to_byline_obj($tmp, $line_tax);

        // 100% standard + paid first-payment: core format_price_string would say
        // "Free forever" / "Free / Month". Keep that helper unchanged; paint this shape here.
        if (
            $mode === 'first-payment'
            && (float) $tmp->price <= 0.00
            && !empty($tmp->trial)
            && (float) $tmp->trial_amount > 0.00
        ) {
            return self::first_payment_then_free_byline($tmp, $coupon, $currency, $line_tax);
        }

        return MeprAppHelper::format_price_string(
            $tmp,
            (float) $tmp->price,
            true,
            $coupon->post_title,
            true,
            null,
            $currency
        );
    }

    /**
     * Cart terms for a paid first period followed by a $0 rebill (standard 100% off).
     *
     * @param MeprSubscription $sub      Throwaway sub already stamped for display.
     * @param MeprCoupon       $coupon   The applied coupon.
     * @param string           $currency Buyer currency.
     * @param array|null       $line_tax Totals tax for this line.
     */
    private static function first_payment_then_free_byline($sub, $coupon, $currency, $line_tax)
    {
        $today = (isset($sub->trial_total) && (float) $sub->trial_total > 0.00)
            ? (float) $sub->trial_total
            : (float) $sub->trial_amount;
        $today_str = MeprAppHelper::format_currency($today, true, false, true, $currency);

        $tax_str = '';
        if (is_array($line_tax) && (float) ($line_tax['amount'] ?? 0) > 0) {
            $tax_str = _x(' (price includes taxes)', 'ui', 'memberpress');
        }

        $period     = isset($sub->period) ? (int) $sub->period : 1;
        $period_str = MeprUtils::period_type_name(
            isset($sub->period_type) ? $sub->period_type : 'months',
            $period
        );

        $byline = sprintf(
            // Translators: %1$s: period count, %2$s: period name, %3$s: first charge, %4$s: tax note.
            __('%1$s %2$s for %3$s%4$s then free', 'memberpress'),
            $period,
            $period_str,
            $today_str,
            $tax_str
        );

        $byline .= sprintf(
            // Translators: %s: coupon code.
            __(' with coupon %s', 'memberpress'),
            $coupon->post_title
        );

        return $byline;
    }

    /**
     * Map of product_id => coupon-aware billing byline for the cart's recurring items.
     *
     * Allocation-aware (#3647): a line the capped coupon doesn't attach to renders its terms
     * without the coupon, so the byline never promises a discount the line won't get.
     *
     * @param  array           $items      Cart items keyed by product_id.
     * @param  MeprCoupon|null $coupon     Applied coupon, if any.
     * @param  MeprUser|null   $user       The buyer — pass the same context as the totals call.
     * @param  array|null      $line_items Totals line rows (vat_removal uses charged unit).
     * @param  array|null      $tax_items  Totals tax rows (display-only stamp onto bylines).
     * @return array
     */
    public static function billing_bylines(array $items, ?MeprCoupon $coupon, ?MeprUser $user = null, $line_items = null, $tax_items = null)
    {
        $code       = $coupon instanceof MeprCoupon ? $coupon->post_title : null;
        $lines      = [];
        $allocation = null;
        if ($coupon instanceof MeprCoupon) {
            list($lines, $allocation) = self::price_lines_and_allocate($items, $coupon, MeprCurrencyService::get_active_currency(), $user);
        }

        $bylines = [];
        foreach ($items as $product_id => $item_data) {
            $product_id = (int) $product_id;
            $product    = $lines[$product_id]['product'] ?? new MeprProduct($product_id);
            $line_code  = $code;
            $qty        = (int) ($item_data['qty'] ?? 1);
            if ($coupon instanceof MeprCoupon) {
                $units     = $allocation === null ? $qty : (int) ($allocation[$product_id] ?? 0);
                $line_code = self::line_keeps_coupon($product, $coupon, $units) ? $code : null;
            }

            $line_row     = null;
            $vat_removal  = false;
            $charged_unit = null;
            if (is_array($line_items)) {
                foreach ($line_items as $row) {
                    if ((int) ($row['product_id'] ?? 0) === $product_id) {
                        $line_row = $row;
                        break;
                    }
                }
                if (is_array($line_row) && !empty($line_row['vat_removal'])) {
                    $vat_removal  = true;
                    $charged_unit = (float) ($line_row['unit_price'] ?? 0);
                }
            }

            $line_tax = ($vat_removal) ? null : self::unit_tax_from_tax_items($tax_items, $product_id, $qty);

            $bylines[$product_id] = self::line_billing_byline($product, $line_code, $charged_unit, $vat_removal, $line_tax);
        }

        return $bylines;
    }

    // -------------------------------------------------------------------------
    // Refund processing
    // -------------------------------------------------------------------------

    /**
     * PaymentIntent id from a cart trans_num (`pi_xxx` or `pi_xxx-1`).
     *
     * @param  string $trans_num Transaction number.
     * @return string The PaymentIntent id, or '' when the trans_num names none.
     */
    private static function payment_intent_id_from_trans_num($trans_num)
    {
        if (!is_string($trans_num) || $trans_num === '') {
            return '';
        }
        if (preg_match('/^(pi_[A-Za-z0-9]+)/', $trans_num, $m)) {
            return $m[1];
        }

        return '';
    }

    /**
     * Rows with no Stripe money to refund: legacy recurring-offer ci_/sub_ ids and
     * free-trial free_ markers. These settle on the records side only.
     *
     * @param  string $trans_num Transaction number.
     * @return boolean
     */
    private static function trans_num_skips_stripe_refund($trans_num)
    {
        if (!is_string($trans_num) || $trans_num === '') {
            return false;
        }

        return strpos($trans_num, 'ci_') === 0
            || strpos($trans_num, 'sub_') === 0
            || strpos($trans_num, 'free_') === 0;
    }

    /**
     * Whether a cart line settles without a Stripe refund request.
     *
     * @param  MeprTransaction $txn The payment line.
     * @return boolean
     */
    public static function refund_skips_gateway(MeprTransaction $txn): bool
    {
        return (bool) MeprHooks::apply_filters('mepr_cart_refund_skip_gateway', false)
            || self::trans_num_skips_stripe_refund((string) $txn->trans_num);
    }

    /**
     * The PaymentIntent that charged a cart line: its own, else the checkout one; '' with no Stripe money.
     *
     * @param  string $trans_num   The line's transaction number.
     * @param  string $checkout_pi The order's checkout PaymentIntent id.
     * @return string
     */
    public static function line_payment_intent_id(string $trans_num, string $checkout_pi): string
    {
        if (self::trans_num_skips_stripe_refund($trans_num)) {
            return '';
        }

        $line_pi = self::payment_intent_id_from_trans_num($trans_num);

        return $line_pi !== '' ? $line_pi : $checkout_pi;
    }

    /**
     * Process a cart order refund through the payment gateway.
     *
     * Handles three refund types:
     *   - Full order refund ($transaction_id=null, $amount=null): Refund everything. Fans out
     *     one Stripe refund per PaymentIntent on the order (checkout PI + each upsell PI).
     *   - Per-item refund ($transaction_id=set, $amount=null): Refund what that transaction can be
     *     refunded now, against its own PI (falling back to the checkout PI for legacy lines).
     *   - Partial amount refund ($transaction_id=set, $amount=set): Refund specific amount.
     *     Order-level partial ($transaction_id=null, $amount=set) targets the checkout PI only.
     *
     * Add the filter hook `mepr_cart_refund_skip_gateway` to bypass actual gateway calls in tests:
     *   add_filter('mepr_cart_refund_skip_gateway', '__return_true')
     *
     * @param  MeprOrder    $order          The cart order to refund.
     * @param  integer|null $transaction_id Optional. Transaction ID for per-item/partial refunds.
     * @param  float|null   $amount         Optional. Specific amount for partial refunds.
     * @param  string       $reason         Optional. Reason for the refund.
     * @return array {
     * @type   bool   $success         Whether the refund succeeded.
     * @type   float  $refunded_amount Amount refunded (on success).
     * @type   string $order_status    New order status (on success).
     * @type   string $error           Error message (on failure).
     * }
     */
    public static function process_cart_refund(
        MeprOrder $order,
        ?int $transaction_id = null,
        ?float $amount = null,
        string $reason = ''
    ): array {
        // Money moves in the currency's smallest unit (whole yen for JPY, cents otherwise), the unit
        // the gateway refunds in, so what is recorded is exactly what is refunded.
        if ($amount !== null) {
            $amount = MeprCurrencyService::round_amount($amount, (string) $order->currency);
        }

        // Per-line-item refund: validate the target transaction up front. The refund may be full
        // (amount omitted, or all the line can take from the order) or partial (less than that).
        // Order-level refunds use transaction_id === null.
        if ($transaction_id !== null) {
            $line_txn = new MeprTransaction($transaction_id);
            if (!$line_txn->id || (int) $line_txn->order_id !== (int) $order->id) {
                return [
                    'success' => false,
                    'error'   => __('Transaction not found in this order.', 'memberpress'),
                ];
            }

            // Confirmation rows carry first-period display figures, not collected money —
            // refunding one would credit money that was never (or separately) charged.
            if ($line_txn->is_confirmation()) {
                return [
                    'success' => false,
                    'error'   => __('This row is a subscription confirmation, not a payment, so there is nothing to refund on it.', 'memberpress'),
                ];
            }

            // Bail before any gateway call when the line is already settled — including when
            // status was flipped locally back to complete after a prior refund — or when the
            // order has nothing left for it.
            if ($line_txn->is_fully_refunded_amount()) {
                $order_exhausted = $line_txn->status !== MeprTransaction::$refunded_str
                    && $line_txn->get_charged_remaining() > 0.0;

                return [
                    'success' => false,
                    'error'   => $order_exhausted
                        ? __('This order has nothing left to refund.', 'memberpress')
                        : __('This cart order line item has already been refunded.', 'memberpress'),
                ];
            }

            // No amount means all the line can take from the order, in the currency's unit: send it,
            // or Stripe refunds the whole PI.
            if ($amount === null) {
                $amount = $line_txn->get_refundable_now();
            }
        }

        // An amount under one unit of the currency rounded to nothing above.
        if ($amount !== null && $amount <= 0.0) {
            return [
                'success' => false,
                'error'   => __('Refund amount must be greater than zero.', 'memberpress'),
            ];
        }

        // Guard (authoritative — runs before the gateway call and regardless of skip_gateway):
        // a refund amount cannot exceed what remains refundable.
        // - Per-line-item: the line total minus what's already been refunded on that line.
        // - Order-level:   the order total minus what's already been refunded on the order.
        // A per-line refund is also capped at what's left on the order (order-level partials stay on it).
        // Both are in the currency's unit, as the gateway charged them (¥366.60 stored was charged ¥367).
        // 0.001 epsilon so an exact full amount (e.g. $20.00) isn't rejected by float rounding.
        if ($amount !== null) {
            if ($transaction_id !== null) {
                // Gross (tax-inclusive) basis: refunds are against what was charged (txn->total),
                // matching the amount shown in the UI and refunded through the gateway.
                $max_refundable = $line_txn->get_refundable_now();
            } else {
                $max_refundable = $order->get_refundable_remaining();
            }

            if ($amount > $max_refundable + 0.001) {
                return [
                    'success' => false,
                    'error'   => sprintf(
                        // phpcs:ignore Squiz.Commenting.InlineComment -- The translators comment must keep the gettext format.
                        // Translators: %s: maximum refundable amount
                        __('Refund amount exceeds the maximum refundable amount of %s.', 'memberpress'),
                        MeprAppHelper::format_currency($max_refundable, true, false, false, $order->currency)
                    ),
                ];
            }
        }

        $skip_gateway = isset($line_txn)
            ? self::refund_skips_gateway($line_txn)
            : (bool) MeprHooks::apply_filters('mepr_cart_refund_skip_gateway', false);

        $pi_id = (string) $order->get_meta('_mepr_cart_payment_intent_id', true);
        if (!$skip_gateway && $transaction_id !== null && isset($line_txn)) {
            $line_pi = self::payment_intent_id_from_trans_num((string) $line_txn->trans_num);
            if ($line_pi !== '') {
                $pi_id = $line_pi;
            }
        }

        // An order-level FULL refund fans out per PaymentIntent in the settle loop below —
        // funnel upsell lines are charged on their own PIs, so one refund against the checkout
        // PI would strand their money at Stripe. Per-line and order-level partial refunds
        // target the single resolved PI here.
        $transactions = null;
        $order_full   = false;
        if ($transaction_id === null) {
            $transactions       = MeprTransaction::get_all_by_order_id($order->id);
            $remaining_on_order = $order->get_refundable_remaining();
            $order_full         = ($amount === null)
                || MeprCurrencyService::round_amount($remaining_on_order - $amount, (string) $order->currency) <= 0.0;
        }

        $gateway = null;
        if (!$skip_gateway) {
            $mepr_options = MeprOptions::fetch();

            // Match gateway by payment method ID (e.g. 'tbji0y-11m') stored on the order.
            foreach ($mepr_options->payment_methods() as $gw) {
                if ($gw->id === $order->gateway) {
                    $gateway = $gw;
                    break;
                }
            }

            if (!($gateway instanceof MeprStripeGateway)) {
                return [
                    'success' => false,
                    'error'   => __('Gateway not available or does not support refunds.', 'memberpress'),
                ];
            }

            if (!$order_full) {
                if (empty($pi_id)) {
                    return [
                        'success' => false,
                        'error'   => __('No payment intent found for this order.', 'memberpress'),
                    ];
                }

                // An order-level partial can only draw from the checkout PI. When the order also
                // holds money on other PIs (funnel upsells), a lump amount is ambiguous — and over
                // the checkout charge it would just fail at Stripe. Require a per-line refund.
                if ($transaction_id === null && is_array($transactions)) {
                    foreach ($transactions as $txn) {
                        if ($txn->status === MeprTransaction::$refunded_str || $txn->is_confirmation()) {
                            continue;
                        }
                        $line_pi = self::payment_intent_id_from_trans_num((string) $txn->trans_num);
                        if ($line_pi !== '' && $line_pi !== $pi_id) {
                            return [
                                'success' => false,
                                'error'   => __('This order has payments on more than one charge. Refund the line items individually instead of a partial order amount.', 'memberpress'),
                            ];
                        }
                    }
                }

                $refund_args = ['payment_intent' => $pi_id];
                $marker_key  = MeprGatewayActionService::idempotency_key();
                if (null !== $marker_key) {
                    $refund_args['metadata'] = ['mepr_marker' => $marker_key];
                }
                if ($amount !== null) {
                    // Zero-decimal currencies (JPY, …) must not be multiplied by 100.
                    $refund_args['amount'] = (int) $gateway->to_zero_decimal_amount($amount, $order->currency);
                }

                try {
                    $gateway->send_stripe_request(
                        'refunds',
                        $refund_args,
                        'post',
                        'https://api.stripe.com/v1/',
                        true,
                        MeprGatewayActionService::idempotency_key() ?? false
                    );
                    MeprGatewayActionService::note_write_sent();
                } catch (\Exception $e) {
                    return [
                        'success'   => false,
                        'error'     => $e->getMessage(),
                        'exception' => $e,
                    ];
                }
            }
        }

        $refund_amount = 0.0;
        $refund_tax    = 0.0;
        $refund_mode   = 'full'; // Modes: full | line | partial.
        $refunded_txns = [];
        $refund_errors = [];
        $is_partial    = false;

        if ($transaction_id !== null) {
            $prev_refunded = $line_txn->get_amount_refunded();

            // PER-LINE-ITEM PARTIAL: amount leaves a meaningful remainder after prior refunds.
            // Uses remaining balance (not line total alone) so a second refund that settles the
            // line routes through settle_txn_full() and flips status to refunded.
            // The transaction stays 'complete'; the refunded amount is tracked in meta and
            // transaction-refunded does NOT fire (its full-refund invariant stays intact).
            // A refund that takes all that's left of the line's charge, or all the order has left,
            // settles the line and records exactly the amount sent.
            $in_order_after = MeprCurrencyService::round_amount($line_txn->get_refundable_now() - (float) $amount, (string) $order->currency);

            if ($in_order_after > 0.0) {
                $refund_mode   = 'partial';
                $is_partial    = true;
                $refund_amount = $amount;
                if (false === $line_txn->update_meta('_mepr_amount_refunded', MeprCurrencyService::round_amount($prev_refunded + $amount, (string) $order->currency))) {
                    return [
                        'success' => false,
                        'error'   => __('The refund was sent, but the line could not be updated.', 'memberpress'),
                    ];
                }
                if (!empty($reason)) {
                    $line_txn->update_meta('_mepr_refund_reason', $reason);
                }
                $refunded_txns[] = $line_txn;
            } else {
                // PER-LINE-ITEM FULL (or remainder after prior partials): settle the line. It's cut
                // short only when an order-level partial took the rest, not by unit rounding.
                $refund_mode = 'line';
                $capped      = (float) $amount < $line_txn->get_charged_remaining() - 0.005
                    && self::order_level_refunded($order, MeprTransaction::get_all_by_order_id($order->id)) > 0.0;

                list($refund_amount, $refund_tax) = self::settle_txn_full($order, $line_txn, $reason, (float) $amount, $capped);
                $refunded_txns[]                 = $line_txn;
            }
        } else {
            // ORDER-LEVEL PARTIAL: an explicit amount meaningfully less than what remains
            // refundable. The transactions stay 'complete'; only order->amount_refunded moves,
            // and transaction-refunded does NOT fire (its full-refund invariant stays intact).
            if (!$order_full) {
                $refund_mode   = 'partial';
                $is_partial    = true;
                $refund_amount = $amount;
            } else {
                // FULL ORDER: group the not-yet-refunded lines by the PI that charged them —
                // upsell lines carry their own pi_ trans_nums, checkout lines share the order
                // meta PI, and no-Stripe-money lines (free_/ci_/sub_) settle locally under ''.
                $groups = [];
                foreach ($transactions as $txn) {
                    // A confirmation carries no money: either its payment row holds it, or it is
                    // a $0 free trial. Settling one would double-count or refund nothing.
                    if ($txn->status === MeprTransaction::$refunded_str || $txn->is_confirmation()) {
                        continue;
                    }

                    $trans_num = (string) $txn->trans_num;
                    $group_pi  = self::line_payment_intent_id($trans_num, $pi_id);

                    // A line with Stripe money but no PaymentIntent can't be refunded at Stripe.
                    if (!$skip_gateway && $group_pi === '' && !self::trans_num_skips_stripe_refund($trans_num)) {
                        return [
                            'success' => false,
                            'error'   => __('No payment intent found for this order.', 'memberpress'),
                        ];
                    }

                    $groups[$group_pi][] = $txn;
                }

                // What the lines settle is what Stripe refunds: what's left of their charges
                // (MeprOrder::get_line_charges(), in the currency's unit), but no more than the order
                // has left, since order-level partials stay on the order. Shipping is on no line.
                $order_left   = $order->get_refundable_remaining();
                $currency     = (string) $order->currency;
                $order_level  = self::order_level_refunded($order, $transactions);
                $line_charges = MeprCurrencyService::is_zero_decimal($currency !== '' ? $currency : MeprCurrencyService::get_primary_currency())
                    ? $order->get_line_charges()
                    : [];
                $charge_left  = []; // What's left of each line's charge.
                foreach ($groups as $group_txns) {
                    foreach ($group_txns as $txn) {
                        $charge_left[(int) $txn->id] = $txn->get_charged_remaining($line_charges);
                    }
                }
                $shares = MeprCurrencyService::split_amount(min($order_left, round(array_sum($charge_left), 2)), $charge_left, $currency);

                // One Stripe refund per PI for whatever remains on it, then settle that PI's lines,
                // each for its share. A PI that fails at Stripe leaves its lines unsettled, so their
                // share stays for the retry that settles them.
                foreach ($groups as $group_pi => $group_txns) {
                    if (!$skip_gateway && $group_pi !== '') {
                        try {
                            $gateway->send_stripe_request('refunds', ['payment_intent' => $group_pi]);
                        } catch (\Exception $e) {
                            $refund_errors[] = $e->getMessage();
                            continue;
                        }
                    }

                    foreach ($group_txns as $txn) {
                        $line_amount     = $shares[(int) $txn->id];
                        $capped          = $order_level > 0.0 && $line_amount < $charge_left[(int) $txn->id] - 0.005;
                        list($amt, $tax) = self::settle_txn_full($order, $txn, $reason, $line_amount, $capped);
                        $refund_amount  += $amt;
                        $refund_tax     += $tax;
                        $refunded_txns[] = $txn;
                    }
                }

                // Every PI failed and nothing settled — surface the plain gateway error, as the
                // single-PI path always has.
                if (!empty($refund_errors) && empty($refunded_txns)) {
                    return [
                        'success' => false,
                        'error'   => implode(' ', $refund_errors),
                    ];
                }
            }
        }

        // Accumulate total refunded on the order + recompute status.
        $order->amount_refunded = round((float) $order->amount_refunded + $refund_amount, 2);
        self::recalculate_order_status($order);

        // For a per-line-item refund, record which line it was — product title + transaction number,
        // frozen into the note at refund time. Order-level refunds have no single line to name.
        $note_product = '';
        $note_txn     = '';
        if ($transaction_id !== null && isset($line_txn)) {
            $note_product = (string) $line_txn->product()->post_title;
            $note_txn     = (string) $line_txn->trans_num;
        }
        $order->add_refund_note((float) $refund_amount, $reason, get_current_user_id(), $note_product, $note_txn);

        // Some PIs refunded, some failed: the amounts above reflect only what actually refunded
        // (the failed PIs' lines stayed unsettled). Send the notices for the settled portion,
        // then surface the failure — a retry picks up the rest.
        if (!empty($refund_errors)) {
            try {
                self::send_cart_refund_notices($order, [
                    'refunded_amount' => $refund_amount,
                    'refunded_tax'    => $refund_tax,
                    'mode'            => $refund_mode,
                    'refunded_txns'   => $refunded_txns,
                ]);
            } catch (\Exception $e) {
                MeprUtils::error_log('Cart refund email error for order ' . $order->id . ': ' . $e->getMessage());
            }

            return [
                'success' => false,
                'error'   => sprintf(
                    // Translators: 1: amount refunded so far, 2: gateway error message(s).
                    __('Refunded %1$s, but some payments could not be refunded: %2$s Retry to refund the remainder.', 'memberpress'),
                    MeprAppHelper::format_currency($refund_amount, true, false, false, $order->currency),
                    implode(' ', $refund_errors)
                ),
            ];
        }

        // Full / per-line-full refunds accumulate their tax inline via settle_txn_full. For a
        // partial refund, derive it here: per-line partial from the line's own rate, order-level
        // proportional to the order's blended tax.
        if ($is_partial) {
            if (!empty($refunded_txns)) {
                $line       = $refunded_txns[0];
                $refund_tax = (float) $line->total > 0
                    ? round($refund_amount / (float) $line->total * (float) $line->tax_amount, 2)
                    : 0.0;
            } else {
                $refund_tax = (float) $order->total > 0
                    ? round($refund_amount * ((float) $order->tax_total / (float) $order->total), 2)
                    : 0.0;
            }
        }

        // Tax integrations: a partial refund (per-line-item or order-level) did NOT fire
        // transaction-refunded, so signal it here with the amount + tax. Providers (Quaderno/TaxJar)
        // hook this to issue a partial credit note. $refunded_txns carries the affected transaction
        // for a per-line-item partial, or is empty for an order-level lump. Full refunds already
        // fired transaction-refunded, so they skip this to avoid double-counting.
        if ($is_partial) {
            MeprHooks::do_action('mepr_cart_order_refunded', $order, $refund_amount, $refund_tax, $refunded_txns);
        }

        // One consolidated refund notice per action. Wrapped: the refund already succeeded, so an
        // email failure must not surface as a refund error.
        try {
            self::send_cart_refund_notices($order, [
                'refunded_amount' => $refund_amount,
                'refunded_tax'    => $refund_tax,
                'mode'            => $refund_mode,
                'refunded_txns'   => $refunded_txns,
            ]);
        } catch (\Exception $e) {
            MeprUtils::error_log('Cart refund email error for order ' . $order->id . ': ' . $e->getMessage());
        }

        return [
            'success'         => true,
            'refunded_amount' => $refund_amount,
            'order_status'    => $order->status,
        ];
    }

    /**
     * Recalculate the order status based on its transaction statuses.
     *
     * Rules:
     *   - ALL transactions refunded → status = 'refunded'
     *   - ALL transactions cancelled → status = 'cancelled'
     *   - Otherwise → keep current status (e.g. 'complete' for partial refund)
     *
     * Note: cancel_cart_order may set order status to cancelled separately when subscription
     * payment txns stay complete (period-end access) so this all-cancelled rule never applies.
     *
     * Always calls order->store() to persist any pending field updates (e.g. amount_refunded).
     *
     * @param  MeprOrder $order The order to recalculate.
     * @return void
     */
    public static function recalculate_order_status(MeprOrder $order): void
    {
        $transactions = MeprTransaction::get_all_by_order_id($order->id);

        if (empty($transactions)) {
            $order->store();
            return;
        }

        $all_refunded  = true;
        $all_cancelled = true;
        $counted       = 0;

        foreach ($transactions as $txn) {
            // Confirmation rows carry no money and are never refunded/cancelled by the refund
            // flow, so they must not block the order status flip.
            if ($txn->is_confirmation()) {
                continue;
            }
            $counted++;
            if ($txn->status !== MeprTransaction::$refunded_str) {
                $all_refunded = false;
            }
            if ($txn->status !== MeprTransaction::$cancelled_str) {
                $all_cancelled = false;
            }
        }

        if ($counted === 0) {
            $order->store();
            return;
        }

        if ($all_refunded) {
            $order->status = MeprOrder::$refunded_str;
        } elseif ($all_cancelled) {
            $order->status = MeprOrder::$cancelled_str;
        }

        $order->store();
    }

    /**
     * Whether the order has nothing left to refund.
     *
     * Guards the Refund Order action so a repeat click cannot credit 0.00 while
     * still writing an order note and sending refund notices. Confirmation rows
     * are skipped — the refund flow never settles them, so counting one would
     * keep this false forever on any order holding a free trial. An order whose
     * only rows are confirmations collected nothing and is therefore settled.
     *
     * @param  integer $order_id The cart order ID.
     * @return boolean
     */
    public static function is_order_fully_refunded($order_id)
    {
        $txns = MeprTransaction::get_all_by_order_id($order_id);

        // An order with no rows at all is not refunded, it is unformed.
        if (empty($txns)) {
            return false;
        }

        // A paid order whose money has all been refunded has nothing left either, even with a line
        // still complete: an order-level partial and a line refund can leave one behind. A last cent
        // still counts as something to refund, as it does for the Refund All button.
        $order = new MeprOrder($order_id);
        if ((float) $order->total > 0.0 && $order->get_refundable_remaining() <= 0.0) {
            return true;
        }

        $money_rows = array_filter($txns, function ($txn) {
            return !$txn->is_confirmation();
        });

        // Reducing an empty list returns true, which is the answer a confirmation-only order
        // wants: a free trial collected nothing, so there is never anything left to refund.
        return array_reduce($money_rows, function ($carry, $txn) {
            return $carry && $txn->status === MeprTransaction::$refunded_str;
        }, true);
    }

    // -------------------------------------------------------------------------
    // Cancellation processing
    // -------------------------------------------------------------------------

    /**
     * Cancel a linked subscription via the same core path as Subscriptions admin.
     *
     * Calls $sub->cancel() → gateway process_cancel_subscription → record_cancel_subscription
     * (gateway cancel, local status, cancelled-sub notices, subscription-stopped event).
     *
     * $sub->cancel() returns exactly false (no exception) only when the subscription's
     * gateway has no cancel-subscriptions capability — e.g. the legacy free/manual
     * gateways, which Subscriptions admin also can't cancel via this path. Falls back
     * to a local-only status flip in that case so cart admin cancel keeps working for
     * those gateways instead of silently no-oping.
     *
     * @param  MeprSubscription $sub The subscription to cancel.
     * @return true|string True when cancelled or already cancelled; error message on failure.
     */
    private static function cancel_linked_subscription($sub)
    {
        if (!($sub instanceof MeprSubscription) || (int) $sub->id <= 0) {
            return true;
        }

        if ($sub->status === MeprSubscription::$cancelled_str) {
            return true;
        }

        try {
            // Same entry point as MeprSubscriptionsCtrl::cancel_subscription().
            $cancelled = $sub->cancel();
        } catch (Exception $e) {
            return $e->getMessage();
        }

        if ($cancelled === false) {
            $sub->status = MeprSubscription::$cancelled_str;
            $sub->store();
        }

        return true;
    }

    /**
     * Whether a cart order line can still be cancelled.
     *
     * Shared by the Orders Cancel button and cancel_cart_order_item() so a
     * button is never shown for a click that would always fail.
     *
     * Cancellable requires all of: a stored row, a linked subscription_id, a status
     * other than cancelled, and a subscription not itself cancelled — plus one of a
     * complete/pending status, a confirmed subscription_confirmation, or a refunded
     * status. The latter two additionally require the sub row to still exist and the
     * product to still read as recurring; complete/pending do not. Any confirmation
     * qualifies, not only a free trial's.
     *
     * Never cancellable, therefore: unstored rows, lines with no subscription_id at all
     * (an ordinary one-time purchase, whatever its status), cancelled txns, lines whose
     * subscription is already cancelled, confirmed or refunded lines whose sub row is gone
     * or whose product was later edited to lifetime/$0, and failed rows.
     *
     * @param  MeprTransaction $txn The order line.
     * @return boolean
     */
    public static function is_line_cancellable($txn)
    {
        if (!($txn instanceof MeprTransaction) || (int) $txn->id <= 0) {
            return false;
        }

        if ($txn->status === MeprTransaction::$cancelled_str) {
            return false;
        }

        if ((int) $txn->subscription_id <= 0) {
            return false;
        }

        $sub = $txn->subscription();
        if ($sub instanceof MeprSubscription && $sub->status === MeprSubscription::$cancelled_str) {
            return false;
        }

        if (in_array($txn->status, [MeprTransaction::$complete_str, MeprTransaction::$pending_str], true)) {
            return true;
        }

        if (
            $txn->status === MeprTransaction::$confirmed_str
            && $txn->txn_type === MeprTransaction::$subscription_confirmation_str
            && $sub instanceof MeprSubscription
            && !$txn->is_one_time_payment()
        ) {
            return true;
        }

        return $txn->status === MeprTransaction::$refunded_str
            && $sub instanceof MeprSubscription
            && !$txn->is_one_time_payment();
    }

    /**
     * Cancel a single cart order item (transaction) with reason tracking.
     *
     * Subscription lines: cancel via $sub->cancel() (Subscriptions admin parity) and leave
     * the payment txn status alone, so access continues until expires_at / period end and
     * an already-refunded txn stays refunded.
     * Lines with no linked subscription are rejected outright — see is_line_cancellable().
     * A line that still carries a subscription_id but reads as one-time (product edited to
     * lifetime/$0, or the sub row is gone) marks the txn cancelled, firing
     * mepr_account_is_inactive immediately.
     *
     * @param  MeprOrder $order          The cart order.
     * @param  integer   $transaction_id The ID of the transaction to cancel.
     * @param  string    $reason         Optional. Reason for cancellation.
     * @return array {
     * @type   bool   $success      Whether the cancellation succeeded.
     * @type   string $order_status New order status (on success).
     * @type   string $error        Error message (on failure).
     * }
     */
    public static function cancel_cart_order_item(MeprOrder $order, int $transaction_id, string $reason = ''): array
    {
        $txn = new MeprTransaction($transaction_id);

        if (!$txn->id || (int) $txn->order_id !== (int) $order->id) {
            return [
                'success' => false,
                'error'   => __('Transaction not found in this order.', 'memberpress'),
            ];
        }

        // Same rule as the Cancel button (MeprCartOrderDisplayHelper), so a visible button
        // always maps to a click that can succeed. Rejects lines with no subscription at
        // all, cancelled txns, already-cancelled subs, confirmed or refunded lines whose sub
        // is gone or whose product now reads one-time, and failed rows.
        if (!self::is_line_cancellable($txn)) {
            $item_sub = $txn->subscription();
            if ($item_sub instanceof MeprSubscription && $item_sub->status === MeprSubscription::$cancelled_str) {
                return [
                    'success' => false,
                    'error'   => __('This subscription has already been cancelled.', 'memberpress'),
                ];
            }

            if (in_array($txn->status, [MeprTransaction::$cancelled_str, MeprTransaction::$refunded_str], true)) {
                return [
                    'success' => false,
                    'error'   => __('This item has already been refunded or cancelled.', 'memberpress'),
                ];
            }

            return [
                'success' => false,
                'error'   => __('This item cannot be cancelled.', 'memberpress'),
            ];
        }

        $is_subscription_line = !$txn->is_one_time_payment() && (int) $txn->subscription_id > 0;

        // Defence in depth, unreachable as written: is_line_cancellable() only admits a
        // refunded line when !is_one_time_payment(), which is exactly $is_subscription_line.
        // Kept so that weakening that rule later still cannot flip refunded → cancelled and
        // skip cancel_linked_subscription().
        if ($txn->status === MeprTransaction::$refunded_str && !$is_subscription_line) {
            return [
                'success' => false,
                'error'   => __('This item has already been refunded or cancelled.', 'memberpress'),
            ];
        }

        if ($is_subscription_line) {
            $item_sub = $txn->subscription();

            if (!empty($reason)) {
                $txn->update_meta('_mepr_cancellation_reason', $reason);
            }

            // Cancel at the gateway first so a failure leaves the cart line unchanged.
            $cancel_result = self::cancel_linked_subscription($item_sub);
            if ($cancel_result !== true) {
                return [
                    'success' => false,
                    'error'   => $cancel_result,
                ];
            }

            // Do NOT set the payment txn to cancelled — that would fire mepr_account_is_inactive
            // and revoke access immediately. Match Subscriptions admin: complete txns stay
            // complete; already-refunded txns stay refunded.
        } else {
            // Reached only when is_one_time_payment() is true while subscription_id is
            // still set: no period end, so cancel the txn to end access now. Lines with
            // no subscription_id never reach here.
            $txn->status = MeprTransaction::$cancelled_str;
            $txn->store(); // Fires mepr_txn_store → mepr_account_is_inactive.

            if (!empty($reason)) {
                $txn->update_meta('_mepr_cancellation_reason', $reason);
            }
        }

        // Per-line cancel note: product + Txn ref (same pattern as add_refund_note).
        $note_product = (string) $txn->product()->post_title;
        $note_txn     = (string) $txn->trans_num;
        $order->add_cancellation_note($reason, get_current_user_id(), 0.0, $note_product, $note_txn);

        self::recalculate_order_status($order);

        return [
            'success'      => true,
            'order_status' => $order->status,
        ];
    }

    /**
     * Cancel all active items in a cart order.
     *
     * Cancels linked subscriptions via $sub->cancel() (same as Subscriptions admin),
     * including when the line txn is already refunded so billing still stops.
     * One-time / non-subscription txns are marked cancelled. Subscription payment
     * txns stay complete so access continues until period end.
     *
     * @param  MeprOrder $order   The cart order to cancel.
     * @param  string    $reason  Optional. Reason for cancellation.
     * @param  array     $options Optional. Supports skip_subscription_ids and refunded_amount.
     * @return array {
     * @type   bool   $success      Whether the cancellation succeeded.
     * @type   string $order_status New order status.
     * @type   string $error        Error message (on failure).
     * }
     */
    public static function cancel_cart_order(MeprOrder $order, string $reason = '', array $options = []): array
    {
        $skip_subscription_ids = isset($options['skip_subscription_ids']) ? (array) $options['skip_subscription_ids'] : [];
        $refunded_amount       = isset($options['refunded_amount']) ? (float) $options['refunded_amount'] : 0.0;

        $transactions = MeprTransaction::get_all_by_order_id($order->id);

        // Cancel linked subscriptions first — even when the txn was already refunded in the
        // cancel wizard — so Stripe/gateway billing stops. Skip only admin-kept subs.
        $cancelled_sub_ids = [];
        foreach ($transactions as $txn) {
            if ($txn->is_one_time_payment() || (int) $txn->subscription_id <= 0) {
                continue;
            }

            $sub_id = (int) $txn->subscription_id;
            if (in_array($sub_id, $skip_subscription_ids, true) || in_array($sub_id, $cancelled_sub_ids, true)) {
                continue;
            }

            $sub = $txn->subscription();
            if (!($sub instanceof MeprSubscription)) {
                continue;
            }

            $cancel_result = self::cancel_linked_subscription($sub);
            if ($cancel_result !== true) {
                return [
                    'success' => false,
                    'error'   => $cancel_result,
                ];
            }

            $cancelled_sub_ids[] = $sub_id;
        }

        foreach ($transactions as $txn) {
            if (in_array($txn->status, [MeprTransaction::$refunded_str, MeprTransaction::$cancelled_str], true)) {
                continue;
            }

            $is_subscription_line = !$txn->is_one_time_payment() && (int) $txn->subscription_id > 0;

            if ($is_subscription_line) {
                // Leave payment txn complete for period-end access (Subscriptions admin parity).
                // Cancelling it would fire mepr_account_is_inactive and revoke access now.
                if (!empty($reason)) {
                    $txn->update_meta('_mepr_cancellation_reason', $reason);
                }
                continue;
            }

            $txn->status = MeprTransaction::$cancelled_str;
            $txn->store(); // Fires mepr_txn_store → mepr_account_is_inactive.

            if (!empty($reason)) {
                $txn->update_meta('_mepr_cancellation_reason', $reason);
            }
        }

        if (!empty($reason)) {
            $order->update_meta('_mepr_cancellation_reason', $reason);
        }

        $order->add_cancellation_note($reason, get_current_user_id(), $refunded_amount);
        self::recalculate_order_status($order);

        // Subscription payment txns stay complete, so all-cancelled never applies.
        // Still mark the order cancelled for cart UI unless already fully refunded.
        if ($order->status !== MeprOrder::$refunded_str) {
            $order->status = MeprOrder::$cancelled_str;
            $order->store();
        }

        // Notify the customer + admin that the order was cancelled.
        self::send_cart_cancellation_notices($order, [
            'reason'          => $reason,
            'refunded_amount' => $refunded_amount,
        ]);

        return [
            'success'      => true,
            'order_status' => $order->status,
        ];
    }

    // -------------------------------------------------------------------------
    // Migration helpers
    // -------------------------------------------------------------------------

    /**
     * Retroactively fix cart transaction trans_nums that share the order's trans_num.
     *
     * Queries all cart orders, finds transactions whose trans_num exactly matches the
     * order's trans_num (no suffix), and assigns sequential suffixes (-1, -2, -3, ...).
     * Transactions that already have a suffix (e.g. "mp-ord-abc123-1") are skipped.
     *
     * Called once during the plugin upgrade path, gated by the
     * `mepr_cart_transnum_fix_applied` option so it only runs once ever.
     *
     * @return integer The count of transactions that were updated.
     */
    public static function fix_cart_transaction_trans_nums(): int
    {
        global $wpdb;

        $fixed = 0;

        // Find all cart orders.
        $mepr_db    = new MeprDb();
        $cart_type  = MeprOrder::$cart_type_str;
        $orders_raw = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
            $wpdb->prepare(
                'SELECT id, trans_num FROM %i WHERE order_type = %s',
                $mepr_db->orders,
                $cart_type
            )
        );

        if (empty($orders_raw)) {
            return 0;
        }

        foreach ($orders_raw as $order_row) {
            $order_id        = (int) $order_row->id;
            $order_trans_num = $order_row->trans_num;

            if (empty($order_trans_num) || empty($order_id)) {
                continue;
            }

            // Get all transactions for this order whose trans_num equals the order's trans_num exactly.
            $txn_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
                $wpdb->prepare(
                    'SELECT id FROM %i WHERE order_id = %d AND trans_num = %s ORDER BY id ASC',
                    $mepr_db->transactions,
                    $order_id,
                    $order_trans_num
                )
            );

            if (empty($txn_ids)) {
                continue;
            }

            // Assign sequential suffixes to each transaction that shares the order trans_num.
            $index = 1;
            foreach ($txn_ids as $txn_id) {
                $new_trans_num = $order_trans_num . '-' . $index;
                $mepr_db->update_record($mepr_db->transactions, (int) $txn_id, ['trans_num' => $new_trans_num]);
                ++$index;
                ++$fixed;
            }
        }

        return $fixed;
    }

    // -------------------------------------------------------------------------
    // Payment method safety checks
    // -------------------------------------------------------------------------

    /**
     * Check whether a saved payment method can safely be deleted.
     *
     * Returns true if it is safe to delete. Returns an error string (translated)
     * if the card is in use by an active Stripe subscription and removing it would
     * leave the user with no valid payment method for renewal.
     *
     * Uses local DB only — no Stripe API calls.
     *
     * Logic:
     *   - Skip check for non-Stripe methods (only Stripe uses saved cards for renewals).
     *   - If the user has any active/suspended Stripe subscription AND this is either
     *     the only saved Stripe method OR the default method, block deletion.
     *
     * Apply `mepr_can_delete_payment_method` filter to allow addons to override.
     * Filter receives: (true|string $result, int $user_id, MeprSavedPaymentMethod $method)
     *
     * @param  integer                $user_id The user ID.
     * @param  MeprSavedPaymentMethod $method  The payment method being deleted.
     * @return true|string True if safe; translated error string if blocked.
     */
    public static function can_delete_payment_method(int $user_id, MeprSavedPaymentMethod $method)
    {
        // Only Stripe methods need the subscription guard.
        if ($method->gateway !== 'stripe') {
            return MeprHooks::apply_filters('mepr_can_delete_payment_method', true, $user_id, $method);
        }

        // Check whether the user has any active or suspended Stripe-based subscriptions.
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $active_stripe_sub_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*)
                   FROM %i AS sub
                   JOIN %i AS t ON sub.id = t.subscription_id
                  WHERE t.user_id = %d
                    AND sub.status IN ('active', 'suspended')
                    AND sub.gateway = %s",
                $wpdb->mepr_subscriptions,
                $wpdb->mepr_transactions,
                $user_id,
                'stripe'
            )
        );

        if ($active_stripe_sub_count > 0) {
            // Check if this is the only saved Stripe method or the default.
            $all_methods = MeprSavedPaymentMethod::get_by_user($user_id);

            $stripe_method_count = 0;
            foreach ($all_methods as $row) {
                if ((string) $row->gateway === 'stripe') {
                    ++$stripe_method_count;
                }
            }

            $is_only_stripe_method = ($stripe_method_count <= 1);
            $is_default            = (bool) (int) $method->is_default;

            if ($is_only_stripe_method || $is_default) {
                // Build a friendly subscription name if possible.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
                $sub_row = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT sub.id, t.product_id
                           FROM %i AS sub
                           JOIN %i AS t ON sub.id = t.subscription_id
                          WHERE t.user_id = %d
                            AND sub.status IN ('active', 'suspended')
                            AND sub.gateway = %s
                          LIMIT 1",
                        $wpdb->mepr_subscriptions,
                        $wpdb->mepr_transactions,
                        $user_id,
                        'stripe'
                    )
                );

                $product_name = '';
                if ($sub_row && !empty($sub_row->product_id)) {
                    $product_name = get_the_title((int) $sub_row->product_id);
                }

                if ($product_name) {
                    $error = sprintf(
                        // phpcs:ignore Squiz.Commenting.InlineComment -- The translators comment must keep the gettext format.
                        // Translators: %s: product name
                        __('This card is used by your %s subscription. Please add a new payment method and set it as default before removing this card.', 'memberpress'),
                        $product_name
                    );
                } else {
                    $error = __('This card is used by an active subscription. Please add a new payment method and set it as default before removing this card.', 'memberpress');
                }

                return MeprHooks::apply_filters('mepr_can_delete_payment_method', $error, $user_id, $method);
            }
        }

        return MeprHooks::apply_filters('mepr_can_delete_payment_method', true, $user_id, $method);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Per-unit tax for signup-shaped bylines. tax_items.amount is the whole
     * line; the byline object is one unit, so amount is divided by $qty.
     *
     * @param  array|null $tax_items  Totals tax_items from calculate_totals().
     * @param  integer    $product_id Cart product id.
     * @param  integer    $qty        Line quantity.
     * @return array|null
     */
    private static function unit_tax_from_tax_items($tax_items, $product_id, $qty)
    {
        if (!is_array($tax_items)) {
            return null;
        }

        $product_id = (int) $product_id;
        $qty        = max(1, (int) $qty);
        foreach ($tax_items as $row) {
            if (!is_array($row) || (int) ($row['product_id'] ?? 0) !== $product_id) {
                continue;
            }

            $rate   = (float) ($row['percent'] ?? $row['rate'] ?? 0);
            $amount = (float) ($row['amount'] ?? 0);
            if ($rate <= 0.0 || $amount <= 0.0) {
                return null;
            }

            if ($qty > 1) {
                $amount = round($amount / $qty, 2);
            }

            return [
                'rate'   => $rate,
                'amount' => $amount,
                'desc'   => (string) ($row['type'] ?? $row['desc'] ?? ''),
            ];
        }

        return null;
    }

    /**
     * Copy totals-line tax onto a throwaway product/sub so format_price_string
     * can print gross + "(price includes taxes)". Does not touch charge math.
     *
     * The formatter always adds tax_amount onto the $price argument, so
     * $obj->price must be net when this returns. Exclusive listed is already
     * net. Inclusive product clones carry listed gross on price; subscriptions
     * after set_subtotal already have net on price and listed gross on total.
     *
     * @param  object     $obj      Product or subscription used only for terms.
     * @param  array|null $line_tax Rate/amount/desc from tax_items.
     * @return void
     */
    private static function apply_line_tax_to_byline_obj($obj, $line_tax)
    {
        if (!is_object($obj) || !is_array($line_tax)) {
            return;
        }

        $rate    = (float) ($line_tax['rate'] ?? 0);
        $due_tax = (float) ($line_tax['amount'] ?? 0);
        $desc    = (string) ($line_tax['desc'] ?? '');
        if ($rate <= 0.0 || $due_tax <= 0.0) {
            return;
        }

        $obj->tax_rate = $rate;
        if ($desc !== '') {
            $obj->tax_desc = $desc;
        }

        $price = (float) ($obj->price ?? 0);
        $total = (float) ($obj->total ?? 0);

        if (MeprCartTaxService::is_inclusive()) {
            // Product clones carry listed gross on price. Subs after set_subtotal
            // already have net on price and listed gross on total — do not net twice.
            $gross           = ($total > $price) ? $total : $price;
            $obj->tax_amount = $due_tax;
            if ($gross > 0.0) {
                $obj->price  = max(0.0, $gross - $due_tax);
                $obj->amount = (float) $obj->price;
            }
        } elseif (!empty($obj->trial)) {
            $split           = MeprCartTaxService::tax_amounts_for_rate($price, $rate);
            $obj->tax_amount = (float) $split['amount'];
        } else {
            $obj->tax_amount = $due_tax;
        }

        if (!empty($obj->trial)) {
            $obj->trial_tax_amount = $due_tax;
            if (MeprCartTaxService::is_inclusive()) {
                // After set_trial_taxes, listed gross is on trial_total and net is on
                // trial_amount. Do not paint the net as the "N Days for $X" half.
                $trial_net   = (float) $obj->trial_amount;
                $trial_gross = (float) $obj->trial_total;
                if ($trial_gross <= $trial_net) {
                    $obj->trial_total = $trial_net;
                }
            } else {
                $obj->trial_total = (float) $obj->trial_amount + $due_tax;
            }
        }
    }

    /**
     * Rewrite listed (gross) line prices to the net VAT-removal amounts for checkout paint.
     *
     * @param  array $line_items Line rows from calculate_totals().
     * @param  array $line_taxes Per-product tax rows; vat_removal lines carry net_amount + rate.
     * @return array|null        Updated line_items + subtotal + discount_total, or null.
     */
    private static function apply_vat_removal_line_prices($line_items, $line_taxes)
    {
        if (!is_array($line_items) || !is_array($line_taxes) || $line_taxes === []) {
            return null;
        }

        $did = false;
        foreach ($line_items as $idx => $line_row) {
            $product_id = (int) ($line_row['product_id'] ?? 0);
            $lt         = $line_taxes[$product_id] ?? null;
            if (!is_array($lt) || empty($lt['vat_removal'])) {
                continue;
            }

            $qty      = max(1, (int) ($line_row['qty'] ?? 1));
            $line_base = (float) ($line_row['line_base_gross'] ?? $line_row['line_base'] ?? 0);
            $rate      = (float) ($lt['rate'] ?? 0);
            $post_net  = (float) ($lt['net_amount'] ?? 0);
            $pre_net   = $rate > 0.0
                ? MeprCartTaxService::tax_amounts_for_rate($line_base, $rate)['net_amount']
                : $post_net;
            $line_net_disc = max(0.0, $pre_net - $post_net);

            $line_items[$idx]['unit_price']          = round($pre_net / $qty, 2);
            $line_items[$idx]['line_base']           = $pre_net;
            $line_items[$idx]['line_discount']       = $line_net_disc;
            $line_items[$idx]['line_after_discount'] = $post_net;
            $line_items[$idx]['line_total']          = $post_net;
            $line_items[$idx]['line_base_gross']     = $pre_net;
            $line_items[$idx]['line_discount_gross'] = $line_net_disc;
            $line_items[$idx]['vat_removal']         = true;
            $did = true;
        }

        if (!$did) {
            return null;
        }

        $subtotal       = 0.0;
        $discount_total = 0.0;
        foreach ($line_items as $line_row) {
            $subtotal       += (float) ($line_row['line_base'] ?? 0);
            $discount_total += (float) ($line_row['line_discount'] ?? 0);
        }

        return [
            'line_items'     => $line_items,
            'subtotal'       => $subtotal,
            'discount_total' => $discount_total,
        ];
    }
}
