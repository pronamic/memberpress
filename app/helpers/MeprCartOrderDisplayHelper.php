<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Shared presentation data for cart order line items (admin + account).
 *
 * Returns arrays of display-ready scalars/flags — templates own HTML/URLs.
 */
class MeprCartOrderDisplayHelper
{
    /**
     * Hydrate visible cart order lines for display.
     *
     * Dedupes subscription-confirmation placeholders when a real payment txn
     * exists for the same subscription (same convention as admin order detail).
     *
     * @param  MeprTransaction[] $transactions     Order transactions.
     * @param  array             $notes            Order notes (for refund/cancel tooltips).
     * @param  string|null       $primary_currency Site primary currency code; resolved if null.
     * @return array[] Line view models keyed 0..n (see get_line_display_data()).
     */
    public static function hydrate_lines_for_display($transactions, $notes = [], $primary_currency = null)
    {
        $transactions = array_values((array) $transactions);
        $notes        = (array) $notes;

        if ($primary_currency === null || $primary_currency === '') {
            $mepr_options      = MeprOptions::fetch();
            $primary_currency  = (string) $mepr_options->currency_code;
        }

        // Core dedup: hide $0 confirmation when a real payment txn exists for the sub.
        $subs_with_payment = [];
        foreach ($transactions as $t) {
            if ((int) $t->subscription_id > 0 && $t->txn_type !== MeprTransaction::$subscription_confirmation_str) {
                $subs_with_payment[(int) $t->subscription_id] = true;
            }
        }

        $lines = [];
        foreach ($transactions as $txn) {
            if (
                $txn->txn_type === MeprTransaction::$subscription_confirmation_str
                && !empty($subs_with_payment[(int) $txn->subscription_id])
            ) {
                continue;
            }
            $lines[] = self::get_line_display_data($txn, $notes, $primary_currency);
        }

        return $lines;
    }

    /**
     * Build display data for a single cart order line (transaction).
     *
     * @param  MeprTransaction $txn              Line transaction.
     * @param  array           $notes            Order notes (for refund/cancel tooltips).
     * @param  string|null     $primary_currency Site primary currency code; resolved if null.
     * @return array {
     * @type   MeprTransaction $txn
     * @type   int             $txn_id
     * @type   string          $trans_num
     * @type   int             $product_id
     * @type   string          $product_title
     * @type   string          $product_type
     * @type   string          $type_label
     * @type   string          $type_class
     * @type   string          $txn_type
     * @type   string          $txn_type_label
     * @type   int             $qty
     * @type   float           $unit_price        Display unit: charged/qty when prorated, else snap list.
     * @type   float           $line_total        Gross paint: unit × qty (or txn.amount when prorated).
     * @type   float           $line_discount
     * @type   float           $charged           Amount charged (txn.total).
     * @type   float           $line_refunded
     * @type   float           $line_remaining    Refundable now (MeprTransaction::get_refundable_now()): 0, or the line's balance capped at what's left on the order.
     * @type   string          $currency
     * @type   string          $primary_currency
     * @type   bool            $show_currency_code
     * @type   float           $tax_amount
     * @type   float           $tax_rate
     * @type   string          $tax_desc
     * @type   float           $tax_reversal_amount
     * @type   bool            $is_reverse_charge
     * @type   string          $tax_rate_label     e.g. "5% VAT", "20% VAT (reverse charge)", or ''.
     * @type   string          $status            Raw txn status.
     * @type   bool            $is_partially_refunded
     * @type   bool            $is_fully_refunded
     * @type   bool            $is_cancelled_line
     * @type   bool            $line_sub_cancelled
     * @type   bool            $is_subscription_cancelled Alias of line_sub_cancelled.
     * @type   bool            $show_cancelled_badge True when cancelled chip wins (txn or linked sub; not money-first).
     * @type   string          $status_badge_class CSS class slug (incl. mepr-order-status-*).
     * @type   string          $status_badge_label Badge text (Refunded / Partially refunded / Cancelled / human status).
     * @type   string          $status_tooltip_title Generic "Details" when body set, else '' (never for fully refunded).
     * @type   string          $status_tooltip_body Bundled partial-refund/cancel lines (&lt;br&gt;), or '' when fully refunded.
     * @type   int             $subscription_id
     * @type   string          $access_until       Formatted date, or ''.
     * @type   string          $access_until_label Short label for cancelled sub access (optional surfaces).
     * @type   string          $access_until_title Tooltip for cancelled sub access (optional surfaces).
     * @type   bool            $is_actionable
     * @type   bool            $is_refundable
     * @type   bool            $is_cancellable
     * @type   string          $byline            Frozen or live billing terms byline.
     * @type   array           $pricing           Raw cart_line_pricing().
     * }
     */
    public static function get_line_display_data($txn, $notes = [], $primary_currency = null)
    {
        $notes = (array) $notes;

        if ($primary_currency === null || $primary_currency === '') {
            $mepr_options     = MeprOptions::fetch();
            $primary_currency = (string) $mepr_options->currency_code;
        }

        $product    = new MeprProduct($txn->product_id);
        $pricing    = $txn->cart_line_pricing();
        $qty        = (int) $pricing['qty'];
        $list_unit  = (float) $pricing['unit_price'];
        // Prorated: paint pre-discount prorated base (charged + snap coupon delta) so lines sum to
        // the Model A Subtotal and the Discount row can still show. Snapshot unit_price stays
        // catalog for renewals. Legacy snaps with line_discount 0 fall back to charged amount.
        $is_prorated = !empty($pricing['prorated']);
        $line_disc   = (float) ($pricing['line_discount'] ?? 0);
        if ($is_prorated) {
            $line_total = $line_disc > 0
                ? (float) $txn->amount + $line_disc
                : (float) $txn->amount;
        } else {
            $line_total = $list_unit * $qty;
        }
        // Price/Unit column: match Line Total for prorated (qty 1 → same $).
        $unit_price = ($is_prorated && $qty > 0)
            ? round($line_total / $qty, 2)
            : $list_unit;
        $charged    = (float) $txn->total;
        $txn_currency   = !empty($txn->currency) ? (string) $txn->currency : $primary_currency;
        $line_refunded  = $txn->get_amount_refunded();
        // The line's own balance (what's left of its charge), before any order-level cap: a line
        // partly refunded stays "Partially refunded" even once the order has nothing left.
        $own_remaining = $txn->get_charged_remaining();

        $is_partially_refunded = $txn->status === MeprTransaction::$complete_str
            && $line_refunded > 0.0
            && $own_remaining > 0.0;
        $is_fully_refunded = $txn->status === MeprTransaction::$refunded_str;
        $is_cancelled_line = $txn->status === MeprTransaction::$cancelled_str;

        $line_sub                  = (int) $txn->subscription_id > 0 ? new MeprSubscription((int) $txn->subscription_id) : null;
        $line_sub_cancelled        = $line_sub && $line_sub->id > 0 && $line_sub->status === MeprSubscription::$cancelled_str;
        $is_subscription_cancelled = (bool) $line_sub_cancelled;
        // Status chip priority (first match): fully refunded → partially refunded →
        // cancelled (txn or linked sub; period-end may leave txn complete) → human status.
        $show_cancelled_badge = !$is_partially_refunded && !$is_fully_refunded
            && ($is_cancelled_line || $line_sub_cancelled);

        $access = self::build_access_until_display($line_sub, $line_sub_cancelled);

        $status_tooltip = self::build_status_tooltip(
            $txn,
            $notes,
            $is_partially_refunded,
            $is_fully_refunded,
            $line_sub_cancelled,
            $line_refunded,
            $charged,
            $txn_currency,
            $access
        );

        if ($is_fully_refunded) {
            $status_badge_class = 'mepr-order-status-' . $txn->status;
            $status_badge_label = MeprAppHelper::human_readable_status($txn->status);
        } elseif ($is_partially_refunded) {
            $status_badge_class = 'mepr-order-status-partial';
            $status_badge_label = __('Partially refunded', 'memberpress');
        } elseif ($show_cancelled_badge) {
            $status_badge_class = 'mepr-order-status-cancelled';
            $status_badge_label = __('Cancelled', 'memberpress');
        } else {
            $status_badge_class = 'mepr-order-status-' . $txn->status;
            $status_badge_label = self::line_status_label($txn);
        }

        $badge = MeprProduct::get_type_badge($txn->product_type);

        $tax_amount          = (float) $txn->tax_amount;
        $tax_rate            = (float) $txn->tax_rate;
        $tax_desc            = (string) $txn->tax_desc;
        $tax_reversal_amount = (float) $txn->tax_reversal_amount;
        $is_reverse_charge   = $tax_reversal_amount > 0 && $tax_amount <= 0;
        $tax_rate_label      = '';
        if ($tax_rate > 0) {
            $tax_rate_label = MeprUtils::format_tax_percent_for_display($tax_rate) . '% ' . $tax_desc;
            if ($tax_amount <= 0) {
                $tax_rate_label .= ' (' . _x('reverse charge', 'tax line suffix when VAT is not collected', 'memberpress') . ')';
            }
        }

        // The Refund action shows when the server would refund, and offers what it allows: the
        // line's balance, capped at what's left on the order.
        $line_refundable = $txn->get_refundable_now();

        $is_actionable  = in_array($txn->status, [MeprTransaction::$complete_str, MeprTransaction::$pending_str], true);
        $is_refundable  = $txn->status === MeprTransaction::$complete_str && $line_refundable > 0.0;
        $is_cancellable = MeprCartCheckoutService::is_line_cancellable($txn);
        $byline         = MeprCartCheckoutService::line_display_byline($txn, $txn->order(), $product);

        return [
            'txn'                   => $txn,
            'txn_id'                => (int) $txn->id,
            'trans_num'             => (string) $txn->trans_num,
            'product_id'            => (int) $txn->product_id,
            'product_title'         => $product->post_title ?: __('(Unknown Product)', 'memberpress'),
            'product_type'          => (string) $txn->product_type,
            'type_label'            => $badge['label'],
            'type_class'            => $badge['class'],
            'txn_type'              => (string) $txn->txn_type,
            'txn_type_label'        => MeprTransaction::get_txn_type_label($txn->txn_type),
            'qty'                   => $qty,
            'unit_price'            => $unit_price,
            'line_total'            => $line_total,
            'line_discount'         => (float) $pricing['line_discount'],
            'charged'               => $charged,
            'line_refunded'         => $line_refunded,
            'line_remaining'        => $line_refundable,
            'currency'              => $txn_currency,
            'primary_currency'      => $primary_currency,
            'show_currency_code'    => $txn_currency !== $primary_currency,
            'tax_amount'            => $tax_amount,
            'tax_rate'              => $tax_rate,
            'tax_desc'              => $tax_desc,
            'tax_reversal_amount'   => $tax_reversal_amount,
            'is_reverse_charge'     => $is_reverse_charge,
            'tax_rate_label'        => $tax_rate_label,
            'status'                => (string) $txn->status,
            'is_partially_refunded' => $is_partially_refunded,
            'is_fully_refunded'     => $is_fully_refunded,
            'is_cancelled_line'         => $is_cancelled_line,
            'line_sub_cancelled'        => (bool) $line_sub_cancelled,
            'is_subscription_cancelled' => $is_subscription_cancelled,
            'show_cancelled_badge'      => (bool) $show_cancelled_badge,
            'status_badge_class'        => $status_badge_class,
            'status_badge_label'        => $status_badge_label,
            'status_tooltip_title'      => $status_tooltip['title'],
            'status_tooltip_body'       => $status_tooltip['body'],
            'subscription_id'           => (int) $txn->subscription_id,
            'access_until'              => $access['access_until'],
            'access_until_label'        => $access['access_until_label'],
            'access_until_title'        => $access['access_until_title'],
            'is_actionable'             => $is_actionable,
            'is_refundable'             => $is_refundable,
            'is_cancellable'            => $is_cancellable,
            'byline'                    => $byline,
            'pricing'                   => $pricing,
        ];
    }

    /**
     * Status label for a cart order line.
     *
     * "Free trial" says nothing was charged yet, where "Confirmed" is vague and
     * "Complete" reads like a payment went through. The trial is read off the
     * subscription rather than assumed from the row shape: a confirmation can also be
     * a grace period, or an upsell whose payment row never landed, and neither is a
     * trial.
     *
     * Confirmed is resolved here rather than in MeprAppHelper::human_readable_status()
     * to keep the label cart-local; every other status defers to the shared helper.
     *
     * @param  MeprTransaction $txn The order line.
     * @return string
     */
    public static function line_status_label($txn)
    {
        if ($txn->status === MeprTransaction::$confirmed_str) {
            return $txn->is_confirmation() && MeprCartCheckoutService::is_free_trial_line($txn)
                ? __('Free trial', 'memberpress')
                : __('Confirmed', 'memberpress');
        }

        return MeprAppHelper::human_readable_status($txn->status);
    }

    /**
     * Resolve the currency code to use for order-level totals display.
     *
     * @param  MeprTransaction[] $transactions Order transactions.
     * @param  string|null       $fallback     Fallback currency; site primary if null.
     * @return string
     */
    public static function resolve_order_currency($transactions, $fallback = null)
    {
        if ($fallback === null || $fallback === '') {
            $mepr_options = MeprOptions::fetch();
            $fallback     = (string) $mepr_options->currency_code;
        }

        $transactions = (array) $transactions;
        if (!empty($transactions)) {
            $first = $transactions[0];
            if (!empty($first->currency)) {
                return (string) $first->currency;
            }
        }

        return (string) $fallback;
    }

    /**
     * Resolve the display name for the order's payment method.
     *
     * $order->gateway holds the payment method instance ID (e.g. "ta8uzj-1b9"), not a
     * display name, so resolve it to the configured gateway like
     * MeprTransactionsHelper::get_email_params() does for signup emails.
     *
     * @param  MeprOrder $order The cart order.
     * @return string
     */
    public static function payment_method_name($order)
    {
        if (!is_object($order) || empty($order->gateway)) {
            return __('Unknown Payment Method', 'memberpress');
        }

        if ($order->gateway === MeprTransaction::$free_gateway_str) {
            return __('Free', 'memberpress');
        }

        $pm = MeprOptions::fetch()->payment_method((string) $order->gateway);

        if ($pm && is_object($pm) && (!empty($pm->label) || !empty($pm->name))) {
            return !empty($pm->label) ? $pm->label : $pm->name;
        }

        return __('Unknown Payment Method', 'memberpress');
    }

    /**
     * Build one bundled status Details tooltip (partial refund and/or linked-sub cancel).
     *
     * Title is always generic ("Details"). Badge may say Partially refunded / Cancelled;
     * tooltip carries the refund/cancel detail lines. Fully refunded: no Details tooltip.
     *
     * @param MeprTransaction $txn                   The line transaction.
     * @param array           $notes                 Order notes for the parent order.
     * @param boolean         $is_partially_refunded Whether the line is partially refunded.
     * @param boolean         $is_fully_refunded     Whether the line is fully refunded.
     * @param boolean         $line_sub_cancelled    Whether the linked subscription is cancelled.
     * @param float           $line_refunded         Amount refunded on the line.
     * @param float           $charged               Amount charged on the line.
     * @param string          $txn_currency          The transaction currency code.
     * @param array           $access                The access_until display strings from build_access_until_display().
     */
    private static function build_status_tooltip(
        $txn,
        $notes,
        $is_partially_refunded,
        $is_fully_refunded,
        $line_sub_cancelled,
        $line_refunded,
        $charged,
        $txn_currency,
        $access
    ) {
        // No Details for fully refunded — badge is enough; cancel-only content is misleading.
        if ($is_fully_refunded) {
            return [
                'title' => '',
                'body'  => '',
            ];
        }

        // Show Details only for partial refund and/or linked subscription cancel.
        if (!$is_partially_refunded && !$line_sub_cancelled) {
            return [
                'title' => '',
                'body'  => '',
            ];
        }

        $lines = [];

        if ($is_partially_refunded && $line_refunded > 0.0) {
            $refund_amt   = MeprAppHelper::format_currency($line_refunded, true, false, false, $txn_currency);
            $charged_amt  = MeprAppHelper::format_currency($charged, true, false, false, $txn_currency);
            $refund_date  = '';

            // Transactions carry no per-partial-refund timestamp; use matching order note.
            // Translators: %s: transaction number.
            $refund_note_needle = sprintf(' (' . __('Txn %s', 'memberpress') . ')', $txn->trans_num);
            foreach ($notes as $note) {
                if (($note['type'] ?? '') === 'system' && strpos($note['message'] ?? '', $refund_note_needle) !== false) {
                    $partial_refund_time = $note['created_at'] ?? '';
                    if ($partial_refund_time !== '') {
                        $refund_date = MeprAppHelper::format_date($partial_refund_time);
                    }
                    break;
                }
            }

            if ($refund_date !== '') {
                $lines[] = sprintf(
                    // Translators: 1: refunded amount, 2: line total, 3: refund date.
                    __('Refunded %1$s of %2$s — %3$s', 'memberpress'),
                    $refund_amt,
                    $charged_amt,
                    $refund_date
                );
            } else {
                $lines[] = sprintf(
                    // Translators: 1: refunded amount, 2: line total.
                    __('Refunded %1$s of %2$s', 'memberpress'),
                    $refund_amt,
                    $charged_amt
                );
            }
        }

        // Cancel meta only while txn is not fully refunded (gated above).
        if ($line_sub_cancelled) {
            $access_until = isset($access['access_until']) ? (string) $access['access_until'] : '';
            // Only add a cancel line when there is useful detail beyond the badge label.
            if ($access_until !== '') {
                $lines[] = sprintf(
                    // Translators: %s: access end date.
                    __('Cancelled — Access until %s', 'memberpress'),
                    $access_until
                );
            }
        }

        if (empty($lines)) {
            return [
                'title' => '',
                'body'  => '',
            ];
        }

        return [
            'title' => __('Details', 'memberpress'),
            'body'  => implode('<br>', $lines),
        ];
    }


    /**
     * Access-until strings when a linked subscription is cancelled.
     *
     * @param  MeprSubscription|null $line_sub           The linked subscription, or null.
     * @param  boolean               $line_sub_cancelled Whether the linked subscription is cancelled.
     * @return array{access_until: string, access_until_label: string, access_until_title: string}
     */
    private static function build_access_until_display($line_sub, $line_sub_cancelled)
    {
        $empty = [
            'access_until'       => '',
            'access_until_label' => '',
            'access_until_title' => '',
        ];

        if (!$line_sub_cancelled || !$line_sub || $line_sub->id <= 0) {
            return $empty;
        }

        $sub_exp_txn      = $line_sub->expiring_txn();
        $sub_access_until = ($sub_exp_txn && !empty($sub_exp_txn->expires_at))
            ? MeprAppHelper::format_date($sub_exp_txn->expires_at)
            : '';

        if ($sub_access_until !== '') {
            return [
                'access_until'       => $sub_access_until,
                'access_until_label' => sprintf(
                    // Translators: %s: access end date.
                    __('Access until %s', 'memberpress'),
                    $sub_access_until
                ),
                'access_until_title' => sprintf(
                    // Translators: %s: access end date.
                    __('Subscription cancelled — access until %s', 'memberpress'),
                    $sub_access_until
                ),
            ];
        }

        return [
            'access_until'       => '',
            'access_until_label' => __('Subscription cancelled', 'memberpress'),
            'access_until_title' => '',
        ];
    }
}
