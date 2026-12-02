<?php if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

// Format amounts in the order's own currency, not the site's active currency.
$order_currency = !empty($order->currency) ? $order->currency : MeprCurrencyService::get_active_currency();
$grand_total    = MeprAppHelper::format_currency((float) $order->total, true, false, false, $order_currency);

// Pending orders (e.g. offline gateway awaiting admin confirmation) must NOT claim
// payment succeeded — the charge hasn't been received yet.
$is_pending = ($order->status === MeprOrder::$pending_str);
?>

<div class="mepr-signup-form mepr-form">
    <div class="mepr-checkout-container thankyou mp_wrapper alignwide">

        <div class="invoice-wrapper thankyou mepr-thankyou-cart">

            <?php if ($is_pending) : ?>
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                stroke="currentColor" class="w-6 h-6 thankyou">
                <path stroke-linecap="round" stroke-linejoin="round"
                    d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            <?php else : ?>
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2"
                stroke="currentColor" class="w-6 h-6 thankyou">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" />
            </svg>
            <?php endif; ?>

            <div class="mepr-order-no">
                <p><?php echo $is_pending
                    ? esc_html_x('Order Received', 'ui', 'memberpress')
                    : esc_html_x('Payment Successful', 'ui', 'memberpress'); ?></p>
                <p>
                    <?php
                    echo esc_html_x('Order: ', 'ui', 'memberpress');
                    echo esc_html($order->trans_num);
                    ?>
                </p>
                <?php if ($is_pending) : ?>
                <p class="mepr-thankyou-pending-note">
                    <?php echo esc_html_x('Your order is awaiting payment confirmation.', 'ui', 'memberpress'); ?>
                </p>
                <?php endif; ?>
            </div>

            <div class="mp-form-row mepr_bold mepr_price">
                <div class="mepr_price_cell invoice-amount">
                    <?php echo esc_html($grand_total); ?>
                </div>
            </div>

            <?php
            // Show credentials notice for new users.
            $first_txn = reset($transactions);
            if ($first_txn instanceof MeprTransaction) {
                $mepr_credentials_email = '';
                if (! empty($first_txn->member) && is_numeric($first_txn->member)) {
                    $user = get_userdata((int) $first_txn->member);
                    if ($user) {
                        $mepr_credentials_email = $user->user_email;
                    }
                }
                if (! empty($mepr_credentials_email) && ! MeprUtils::is_user_logged_in()) : ?>
                    <div class="mepr-thankyou-credentials-notice">
                        <?php
                        echo esc_html(
                            sprintf(
                                // Translators: %s: the new account's email address.
                                _x('Your login credentials have been emailed to %s', 'ui', 'memberpress'),
                                $mepr_credentials_email
                            )
                        );
                        ?>
                    </div>
                <?php endif;
            }
            ?>

            <?php
            // Show a Qty column only when any line actually has a quantity — keeps the common
            // single-qty invoice clean. The totals labels span the extra column when present.
            $show_qty = false;
            foreach ($transactions as $qty_txn) {
                if ((int) ($qty_txn->get_meta('_mepr_quantity', true) ?: 1) > 1) {
                    $show_qty = true;
                    break;
                }
            }
            $label_colspan = $show_qty ? 3 : 2;
            ?>
            <div class="mp_wrapper mp_invoice">
                <table class="mp-table">
                    <tbody>
                        <?php foreach ($transactions as $txn) :
                            $product = new MeprProduct($txn->product_id);
                            $sub     = $txn->subscription();
                            $desc    = esc_html($product->post_title);

                            // Same read path AND presentation as the account/admin order pages:
                            // gross line totals that sum to the Subtotal row, with the coupon in
                            // the Discount row. Prorated lines paint pre-discount base (charged +
                            // snap coupon delta); legacy snaps with discount 0 use charged amount.
                            $pricing     = $txn->cart_line_pricing();
                            $qty         = (int) $pricing['qty'];
                            $list_unit   = (float) $pricing['unit_price'];
                            $is_prorated = !empty($pricing['prorated']);
                            $line_disc   = (float) ($pricing['line_discount'] ?? 0);
                            if ($is_prorated) {
                                $line_total = $line_disc > 0
                                    ? (float) $txn->amount + $line_disc
                                    : (float) $txn->amount;
                            } else {
                                $line_total = $list_unit * $qty;
                            }
                            // Qty×price cell (qty > 1 only): match line total unit when prorated.
                            $display_unit = ($is_prorated && $qty > 0)
                                ? round($line_total / $qty, 2)
                                : $list_unit;

                            // Prefer byline frozen at complete (keeps proration wording after old
                            // plan cancel). Old orders without a snap byline fall back to live.
                            $billing_byline = MeprCartCheckoutService::line_display_byline($txn, $order, $product);
                            if ($billing_byline) {
                                $desc .= '<br><small>' . esc_html($billing_byline) . '</small>';
                            }
                            ?>
                            <?php
                            $is_recurring          = $sub instanceof MeprSubscription;
                            $line_item_icon_markup = MeprView::capture(static function () use ($is_recurring) {
                                if ($is_recurring) : ?>
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 12c0-1.232-.046-2.453-.138-3.662a4.006 4.006 0 00-3.7-3.7 48.678 48.678 0 00-7.324 0 4.006 4.006 0 00-3.7 3.7c-.017.22-.032.441-.046.662M19.5 12l3-3m-3 3l-3-3m-12 3c0 1.232.046 2.453.138 3.662a4.006 4.006 0 003.7 3.7 48.656 48.656 0 007.324 0 4.006 4.006 0 003.7-3.7c.017-.22.032-.441.046-.662M4.5 12l3 3m-3-3l-3 3" />
                                </svg>
                                <?php else : ?>
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" />
                                </svg>
                                <?php endif;
                            });
                            // Add-ons can swap the line-item icon (e.g. gifting shows a gift icon).
                            $line_item_icon = MeprHooks::apply_filters('mepr_cart_thankyou_line_item_icon', $line_item_icon_markup, $txn, $product);
                            $line_icon_class = $is_recurring
                                ? 'mepr-thankyou-line-icon mepr-thankyou-line-icon--recurring'
                                : 'mepr-thankyou-line-icon mepr-thankyou-line-icon--onetime';
                            ?>
                            <tr>
                                <td>
                                    <span class="<?php echo esc_attr($line_icon_class); ?>">
                                        <?php echo wp_kses($line_item_icon, MeprAppHelper::kses_form_tags()); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php
                                    echo wp_kses($desc, [
                                        'br'    => [],
                                        'small' => [],
                                    ]);
                                    // Add-ons can render a per-item badge here (e.g. gifting's "Gift" tag).
                                    MeprHooks::do_action('mepr_cart_thankyou_line_item', $txn, $product);
                                    ?>
                                </td>
                                <?php if ($show_qty) : ?>
                                    <td class="mp-currency-cell mepr-thankyou-qty">
                                        <?php if ($qty > 1) : ?>
                                            <?php echo esc_html(number_format_i18n($qty) . ' × ' . MeprAppHelper::format_currency($display_unit, true, false, false, $order_currency)); ?>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                                <td class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency($line_total, true, false, false, $order_currency)); ?></td>
                            </tr>
                            <?php
                            // Per-product custom thank-you message, shown under its line item
                            // (page-type custom thank-you can't apply to a multi-item cart).
                            $custom_message = trim((string) $product->thank_you_message);
                            $message_enabled = $product->thank_you_page_enabled
                                && in_array($product->thank_you_page_type, ['message', ''], true)
                                && $custom_message !== '';
                            if ($message_enabled) : ?>
                            <tr class="mepr-thankyou-item-message-row">
                                <td></td>
                                <td colspan="<?php echo $show_qty ? 3 : 2; ?>">
                                    <div class="mepr-thankyou-item-message">
                                        <?php echo wp_kses_post(wpautop(stripslashes($custom_message))); ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th colspan="<?php echo esc_attr($label_colspan); ?>"><?php echo esc_html_x('Subtotal', 'ui', 'memberpress'); ?></th>
                            <th class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency((float) $order->subtotal, true, false, false, $order_currency)); ?></th>
                        </tr>
                        <?php if ((float) $order->discount_total > 0) : ?>
                            <tr>
                                <th colspan="<?php echo esc_attr($label_colspan); ?>">
                                    <?php
                                    esc_html_e('Discount', 'memberpress');
                                    ?>
                                </th>
                                <th class="mp-currency-cell">-<?php echo esc_html(MeprAppHelper::format_currency((float) $order->discount_total, true, false, false, $order_currency)); ?></th>
                            </tr>
                        <?php endif; ?>
                        <?php if ((float) $order->shipping_total > 0) : ?>
                            <tr>
                                <th colspan="<?php echo esc_attr($label_colspan); ?>"><?php echo esc_html_x('Shipping', 'ui', 'memberpress'); ?></th>
                                <th class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency((float) $order->shipping_total, true, false, false, $order_currency)); ?></th>
                            </tr>
                        <?php endif; ?>
                        <?php
                        // Itemize tax per product (match the legacy invoice). Fall back to the
                        // order-level total for orders whose transactions predate per-line tax.
                        $tax_rows = array_filter($transactions, static function ($t) {
                            return (float) $t->tax_amount > 0
                                || (float) $t->tax_rate > 0
                                || (float) $t->tax_reversal_amount > 0;
                        });
                        ?>
                        <?php if (!empty($tax_rows)) : ?>
                            <?php $show_tax_product_title = count($tax_rows) > 1; ?>
                            <?php foreach ($tax_rows as $tax_txn) :
                                $tax_product = new MeprProduct($tax_txn->product_id); ?>
                            <tr>
                                <th class="mepr-tax-invoice" colspan="<?php echo esc_attr($label_colspan); ?>">
                                    <?php
                                    $tax_label = MeprUtils::format_tax_percent_for_display($tax_txn->tax_rate) . '% ' . $tax_txn->tax_desc;
                                    if ((float) $tax_txn->tax_amount <= 0 && (float) $tax_txn->tax_rate > 0) {
                                        $tax_label .= ' (' . _x('reverse charge', 'tax line suffix when VAT is not collected', 'memberpress') . ')';
                                    }
                                    echo esc_html($tax_label);
                                    if ($show_tax_product_title) {
                                        echo '<br><small>' . esc_html($tax_product->post_title) . '</small>';
                                    }
                                    ?>
                                </th>
                                <th class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency((float) $tax_txn->tax_amount, true, false, false, $order_currency)); ?></th>
                            </tr>
                            <?php endforeach; ?>
                        <?php elseif ((float) $order->tax_total > 0) : ?>
                            <tr>
                                <th colspan="<?php echo esc_attr($label_colspan); ?>"><?php echo esc_html_x('Tax', 'ui', 'memberpress'); ?></th>
                                <th class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency((float) $order->tax_total, true, false, false, $order_currency)); ?></th>
                            </tr>
                        <?php endif; ?>
                        <tr>
                            <th class="total_cell" colspan="<?php echo esc_attr($label_colspan); ?>"><strong><?php echo esc_html_x('Total', 'ui', 'memberpress'); ?></strong></th>
                            <th class="mp-currency-cell total_cell"><strong><?php echo esc_html(MeprAppHelper::format_currency((float) $order->total, true, false, false, $order_currency)); ?></strong></th>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <?php if (!empty($order->customer_note)) : ?>
                <div class="mepr-thankyou-note">
                    <h4><?php echo esc_html_x('Order Note', 'ui', 'memberpress'); ?></h4>
                    <p><?php echo esc_html($order->customer_note); ?></p>
                </div>
            <?php endif; ?>

            <?php MeprHooks::do_action('mepr_readylaunch_cart_thank_you_page_after_content', $order); ?>

            <div class="mepr-thankyou-actions">
                <button type="button" class="mepr-button" onclick="window.print();">
                    <?php echo esc_html_x('Print', 'ui', 'memberpress'); ?>
                </button>

                <?php if (MeprUtils::is_user_logged_in()) : ?>
                    <a class="mepr-button" href="<?php echo esc_url(add_query_arg(
                        [
                            'action' => 'orders',
                            'order_id' => (int) $order->id,
                        ],
                        MeprOptions::fetch()->account_page_url()
                    )); ?>">
                        <?php echo esc_html_x('View Order', 'ui', 'memberpress'); ?>
                    </a>
                <?php endif; ?>
            </div>

            <p>
                <a href="<?php echo esc_url(home_url()); ?>"><?php echo esc_html_x('Back to home', 'ui', 'memberpress'); ?></a>
            </p>

        </div>

    </div>
</div>
