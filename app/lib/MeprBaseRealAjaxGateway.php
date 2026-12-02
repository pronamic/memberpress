<?php

defined('ABSPATH') || exit;

abstract class MeprBaseRealAjaxGateway extends MeprBaseRealGateway
{
    /**
     * Process a payment via Ajax.
     *
     * The nullable coupon type hint is declaration-only and never triggers
     * autoloading, so this class stays loadable in brand builds that strip
     * the MeprCoupon model. Annotation: mepr:coupon-surface.
     *
     * @param MeprProduct           $prd The product.
     * @param MeprUser              $usr The user.
     * @param MeprTransaction       $txn The transaction.
     * @param MeprSubscription|null $sub The subscription (null for one-time payments).
     * @param MeprCoupon|null       $cpn The coupon (null if no coupon).
     */
    abstract public function process_payment_ajax(
        MeprProduct $prd,
        MeprUser $usr,
        MeprTransaction $txn,
        ?MeprSubscription $sub = null,
        ?MeprCoupon $cpn = null
    );

    /**
     * Is this gateway configured to support Ajax processing?
     *
     * @return boolean
     */
    public function validate_ajax_gateway(): bool
    {
        return true;
    }

    /**
     * Process the order bumps in the request and return the created transactions, total amount, whether at least
     * one order bump is a subscription, and each of those subscriptions.
     *
     * A bump's payment-required test takes no coupon code, matching how
     * prepare_order_bumps() prepares the same bump. The two have to agree, or a
     * bump is previewed on one footing and submitted on another.
     *
     * @param  MeprProduct           $prd The product.
     * @param  MeprUser              $usr The user.
     * @param  MeprTransaction       $txn The transaction.
     * @param  MeprSubscription|null $sub The subscription (null for one-time payments and coupon-zeroed recurring mains).
     * @return array{0: MeprTransaction[], 1: float, 2: boolean, 3: MeprSubscription[]} The array of order bump
     *         transactions, the amount, whether any of the order bumps is a recurring subscription, and the
     *         subscription of each one that is.
     */
    protected function process_order_bumps(MeprProduct $prd, MeprUser $usr, MeprTransaction $txn, ?MeprSubscription $sub = null): array
    {
        try {
            $product_ids      = isset($_POST['mepr_order_bumps']) && is_array($_POST['mepr_order_bumps']) ? array_map('intval', $_POST['mepr_order_bumps']) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the checkout handler verifies the nonce or the transaction checkout token before invoking the gateway.
            $products         = MeprCheckoutCtrl::get_order_bump_products($prd->ID, $product_ids);
            $total              = 0.00;
            $transactions       = [];
            $has_subscription   = false;
            $bump_subscriptions = [];

            if (count($products)) {
                $order                         = new MeprOrder();
                $order->user_id                = $usr->ID;
                $order->primary_transaction_id = $txn->id;
                $order->gateway                = $this->id;
                $order->store();

                $txn->order_id = $order->id;
                $txn->store();

                if ($sub instanceof MeprSubscription) {
                    $sub->order_id = $order->id;
                    $sub->store();
                }

                foreach ($products as $product) {
                    list($transaction, $subscription) = MeprCheckoutCtrl::prepare_transaction(
                        $product,
                        $order->id,
                        $usr->ID,
                        $this->id
                    );

                    if ($product->is_one_time_payment() || !$product->is_payment_required()) {
                        if ((float) $transaction->total > 0) {
                            $total += (float) $transaction->total;
                        }
                    } else {
                        if (!($subscription instanceof MeprSubscription)) {
                            wp_send_json_error(__('Subscription not found', 'memberpress'));
                        }

                        $has_subscription     = true;
                        $bump_subscriptions[] = $subscription;

                        if ($subscription->trial && $subscription->trial_days > 0) {
                            if ((float) $subscription->trial_total > 0) {
                                $total += (float) $subscription->trial_total;
                            }
                        } else {
                            if ((float) $subscription->total > 0) {
                                $total += (float) $subscription->total;
                            }
                        }
                    }

                    $transactions[] = $transaction;
                }
            }

            return [$transactions, $total, $has_subscription, $bump_subscriptions];
        } catch (Exception $e) {
            wp_send_json_error($e->getMessage());
        }
    }

    /**
     * Process an account update form via Ajax.
     *
     * @param MeprSubscription $sub The subscription to be updated.
     *
     * @throws MeprGatewayException Always thrown, unless this method is implemented in a subclass.
     */
    public function process_update_account_form_ajax(MeprSubscription $sub)
    {
        throw new MeprGatewayException('Not implemented');
    }
}
