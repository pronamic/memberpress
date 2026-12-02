<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Cart payment handler for the offline (artificial) gateway.
 *
 * Handles the two offline completion paths:
 *   - manually_complete = false  → complete_cart_order() immediately on placement
 *   - manually_complete = true   → order stays pending, admin completes via "Mark as Complete"
 *
 * Coupon references are nullable type hints only — they never autoload, so
 * this file is safe in coupon-stripped builds. mepr:coupon-surface
 */
class MeprOfflineCartService implements MeprCartPaymentHandlerInterface
{
    /**
     * The offline gateway instance this handler wraps.
     *
     * @var MeprArtificialGateway
     */
    private MeprArtificialGateway $gateway;

    /**
     * Bind the handler to the gateway instance it wraps.
     *
     * @param MeprBaseRealGateway $gateway The configured offline gateway instance.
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
     * Offline cannot charge off-session — no funnel upsells.
     *
     * @return boolean
     */
    public function supports_off_session(): bool
    {
        return false;
    }

    /**
     * Offline-specific config for the payment step JS.
     *
     * @return array<string, mixed>
     */
    public function js_config(): array
    {
        return [
            'stripe_key'           => '',
            'manually_complete'    => !empty($this->gateway->settings->manually_complete),
            'offline_payment_desc' => (string) $this->gateway->spc_payment_fields(),
        ];
    }

    /**
     * Payment-step mount config — offline needs no order or intent at mount.
     *
     * @param  integer         $user_id   The buyer's user ID (0 for guests).
     * @param  MeprCartSession $session   The active cart session.
     * @param  array           $totals    Calculated totals from calculate_totals().
     * @param  boolean         $save_card Whether the payment method should be stored for reuse (unused offline).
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
        // Offline needs no order or intent at mount — Place Order creates the order on click.
        return [
            'offline'           => true,
            'manually_complete' => !empty($this->gateway->settings->manually_complete),
            'total'             => (float) $totals['grand_total'],
        ];
    }

    /**
     * Tag the pending order for offline payment — no gateway API call is made.
     *
     * @param  MeprOrder       $order         The pending order.
     * @param  integer         $user_id       The buyer's user ID.
     * @param  MeprCartSession $session       The active cart session.
     * @param  array           $totals        Calculated totals from calculate_totals().
     * @param  boolean         $save_card     Whether the payment method should be stored (unused offline).
     * @param  MeprCoupon|null $coupon        The applied coupon, or null.
     * @param  array           $checkout_data Persisted checkout data for the session.
     * @return array<string, mixed>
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
        // Offline supports recurring products (legacy parity) — renewals are settled manually,
        // there is no automated recurring profile. The subscription is created at completion.
        // Drop any abandoned Stripe PaymentIntent — offline never charges it.
        $order->delete_meta('_mepr_cart_payment_intent_id');
        $order->delete_meta('_mepr_cart_save_card');

        return [
            'offline'           => true,
            'manually_complete' => !empty($this->gateway->settings->manually_complete),
            'order_id'          => $order->id,
            'total'             => $totals['grand_total'],
        ];
    }

    /**
     * Complete the order immediately, or leave it pending for manual completion.
     *
     * @param  MeprOrder $order     The order being placed.
     * @param  array     $post_data Sanitized POST data from the Pay Now request.
     * @return array<string, mixed>
     */
    public function confirm(MeprOrder $order, array $post_data): array
    {
        $options = MeprOptions::fetch();

        if (!empty($this->gateway->settings->manually_complete)) {
            // When always_send_welcome is set, send the welcome email at placement
            // even though the order is still pending admin completion.
            if (!empty($this->gateway->settings->always_send_welcome)) {
                foreach (MeprTransaction::get_all_by_order_id($order->id) as $txn_row) {
                    MeprUtils::send_signup_notices(new MeprTransaction((array) $txn_row), false, true);
                }
            }
            // Receipt fires only when admin marks the order complete.
            // pending=1 tells the thank-you template to show "awaiting confirmation".
            return [
                'redirect' => MeprCartPaymentService::build_thankyou_url($order, $options, ['pending' => 1]),
                'pending'  => true,
            ];
        }

        $finished = MeprCartCheckoutService::finish_paid_order($order);
        if (is_array($finished)) {
            return $finished;
        }
        $order = $finished;

        // Fire offline-payment-{status} webhook events per transaction.
        foreach (MeprTransaction::get_all_by_order_id($order->id) as $txn_row) {
            $this->gateway::capture_txn_status_for_events(new MeprTransaction((array) $txn_row));
        }

        return ['redirect' => MeprCartPaymentService::build_thankyou_url($order, $options)];
    }

    /**
     * Refund on the records side only — offline has no gateway API to call.
     *
     * @param  MeprOrder    $order          The order to refund.
     * @param  integer|null $transaction_id Line transaction ID for a per-line refund, or null for order-level.
     * @param  float|null   $amount         Partial amount, or null for a full refund.
     * @param  string       $reason         Admin-entered refund reason.
     * @return array<string, mixed>
     */
    public function refund(MeprOrder $order, ?int $transaction_id, ?float $amount, string $reason): array
    {
        // No PaymentIntent, no API call — skip the gateway via the existing filter
        // and process the refund on the DB side only.
        add_filter('mepr_cart_refund_skip_gateway', '__return_true');
        try {
            return MeprCartCheckoutService::process_cart_refund($order, $transaction_id, $amount, $reason);
        } finally {
            remove_filter('mepr_cart_refund_skip_gateway', '__return_true');
        }
    }
}
