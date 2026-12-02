<?php

/**
 * ReadyLaunch — Customer account order detail.
 *
 * Variables available:
 *   $order       (MeprOrder) — the order being viewed
 *   $transactions (array)   — MeprTransaction objects for this order
 *   $account_url (string)
 *   $delim       (string)
 */

defined('ABSPATH') || exit;

$back_url     = $account_url . $delim . 'action=orders';
$status_class = 'mepr-order-status mepr-order-status-' . esc_attr($order->status);
$status_label = MeprAppHelper::human_readable_status($order->status);

// Format amounts in the order's own currency, not the site's active currency.
$order_currency = !empty($order->currency) ? $order->currency : MeprCurrencyService::get_active_currency();

// Build billing address from order meta (stored as _mepr_billing_* if available).
$billing_first   = $order->get_meta('_mepr_billing_first_name', true);
$billing_last    = $order->get_meta('_mepr_billing_last_name', true);
$billing_addr1   = $order->get_meta('_mepr_billing_address_1', true);
$billing_addr2   = $order->get_meta('_mepr_billing_address_2', true);
$billing_city    = $order->get_meta('_mepr_billing_city', true);
$billing_state   = $order->get_meta('_mepr_billing_state', true);
$billing_zip     = $order->get_meta('_mepr_billing_zip', true);
$billing_country = $order->get_meta('_mepr_billing_country', true);

$has_billing = !empty($billing_first) || !empty($billing_addr1) || !empty($billing_city);

// Nonce for AJAX cancel.
$cancel_nonce = wp_create_nonce('mepr_cancel_cart_subscription');
?>

<div class="mepr-order-detail-wrap">

  <a class="mepr-order-detail-back" href="<?php echo esc_url($back_url); ?>">
    &larr; <?php esc_html_e('Back to Orders', 'memberpress'); ?>
  </a>

  <!-- Order header -->
  <div class="mepr-order-detail-header">
    <div class="mepr-order-detail-header__main">
      <h1>
        <?php
        printf(
            // Translators: %s: order transaction number.
            esc_html__('Order #%s', 'memberpress'),
            esc_html($order->trans_num)
        );
        ?>
      </h1>
      <span class="<?php echo esc_attr($status_class); ?>"><?php echo esc_html($status_label); ?></span>
      <span class="mepr-order-detail-date"><?php echo esc_html(MeprAppHelper::format_date($order->created_at)); ?></span>
    </div>
    <?php
    /**
     * Fires in the customer order detail header. Add-ons can render order-level
     * actions here (e.g. pdf-invoice adds a "Download PDF" link). Core renders
     * nothing itself — it only exposes the location.
     *
     * @param MeprOrder $order The order being viewed.
     */
    do_action('mepr_cart_account_order_detail_actions', $order);
    ?>
  </div>

  <!-- Line items — column order matches Figma; Tax kept when applicable. -->
  <div class="mepr-order-items-table-wrap">
  <table class="mepr-order-items-table">
    <thead>
      <tr>
        <th class="mepr-order-col-product"><?php esc_html_e('Product', 'memberpress'); ?></th>
        <th class="mepr-order-col-num mepr-order-col-qty"><?php esc_html_e('Qty', 'memberpress'); ?></th>
        <th class="mepr-order-col-num mepr-order-col-price"><?php esc_html_e('Price', 'memberpress'); ?></th>
        <th class="mepr-order-col-status"><?php esc_html_e('Status', 'memberpress'); ?></th>
        <?php if (!empty($show_tax)) : ?>
        <th class="mepr-order-col-num mepr-order-col-tax"><?php esc_html_e('Tax', 'memberpress'); ?></th>
        <?php endif; ?>
        <th class="mepr-order-col-num mepr-order-col-total"><?php esc_html_e('Total', 'memberpress'); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($transactions as $txn) : ?>
            <?php
            $product    = $txn->product();
            // Snapshot-first: list unit price + gross line total. The order Discount row below carries
            // the coupon, so lines show pre-discount list (consistent with the gross Subtotal).
            $pricing   = $txn->cart_line_pricing();
            $qty       = $pricing['qty'];
            $list_unit = (float) $pricing['unit_price'];
            // Same paint as thank-you: prorated pre-discount base (charged + coupon delta).
            // Snapshot list unit_price stays catalog; legacy snaps with discount 0 use charged.
            $is_prorated = !empty($pricing['prorated']);
            $line_disc   = (float) ($pricing['line_discount'] ?? 0);
            if ($is_prorated) {
                $line_total = $line_disc > 0
                    ? (float) $txn->amount + $line_disc
                    : (float) $txn->amount;
            } else {
                $line_total = $list_unit * $qty;
            }
            $unit_price = ($is_prorated && (int) $qty > 0)
                ? round($line_total / (int) $qty, 2)
                : $list_unit;
            $txn_status = MeprCartOrderDisplayHelper::line_status_label($txn);

            // Check if this transaction has an active subscription that can be cancelled.
            $subscription     = null;
            $can_cancel_sub   = false;
            $cancel_end_date  = '';
            $is_sub_cancelled = false;

            if ((int) $txn->subscription_id > 0) {
                $subscription = new MeprSubscription((int) $txn->subscription_id);
                if ($subscription->id > 0) {
                    // Access rides on the last paid transaction until it expires.
                    $exp_txn = $subscription->expiring_txn();
                    if ($exp_txn && !empty($exp_txn->expires_at)) {
                        $cancel_end_date = MeprAppHelper::format_date($exp_txn->expires_at);
                    } elseif ($subscription->status === MeprSubscription::$active_str) {
                        // Fallback: calculate from subscription period.
                        $period_end_ts   = $subscription->get_expires_at(time());
                        $cancel_end_date = MeprAppHelper::format_date(MeprUtils::ts_to_mysql_date($period_end_ts));
                    }

                    if ($subscription->status === MeprSubscription::$active_str) {
                        $can_cancel_sub = true;
                    } elseif ($subscription->status === MeprSubscription::$cancelled_str) {
                        $is_sub_cancelled = true;
                    }
                }
            }
            ?>
        <tr data-txn-id="<?php echo esc_attr($txn->id); ?>">
          <td class="mepr-order-item-name" data-label="<?php esc_attr_e('Product', 'memberpress'); ?>">
            <div class="mepr-order-item-title"><?php echo esc_html($product ? $product->post_title : __('(Unknown Product)', 'memberpress')); ?></div>
            <?php
            /**
             * Fires after the product name on a customer account cart order line item.
             * Add-ons can render badges (e.g. Gift) here.
             *
             * @param MeprTransaction    $txn     Line transaction.
             * @param MeprProduct|false  $product Product object, or false when missing.
             */
            do_action('mepr_cart_account_order_detail_line_item_after_name', $txn, $product);
            ?>
            <?php
            // Prefer byline frozen at complete (keeps proration wording after old plan cancel).
            // A cancelled subscription renews no more — its badge carries the story instead.
            $billing_byline = ($product && !$is_sub_cancelled)
                ? MeprCartCheckoutService::line_display_byline($txn, $order, $product)
                : '';
            if ($billing_byline) : ?>
              <div class="mepr-order-item-byline"><small><?php echo esc_html($billing_byline); ?></small></div>
            <?php endif; ?>

            <?php if ($can_cancel_sub) : ?>
              <button
                type="button"
                class="mepr-cancel-sub-btn"
                aria-expanded="false"
                aria-controls="mepr-cancel-sub-form-<?php echo esc_attr($subscription->id); ?>"
                data-sub-id="<?php echo esc_attr($subscription->id); ?>"
                data-end-date="<?php echo esc_attr($cancel_end_date); ?>"
                data-nonce="<?php echo esc_attr($cancel_nonce); ?>"
              >
                <?php esc_html_e('Cancel Subscription', 'memberpress'); ?>
              </button>
              <div
                id="mepr-cancel-sub-form-<?php echo esc_attr($subscription->id); ?>"
                class="mepr-cancel-sub-form"
                style="display:none;"
                data-sub-id="<?php echo esc_attr($subscription->id); ?>"
                data-end-date="<?php echo esc_attr($cancel_end_date); ?>"
                data-nonce="<?php echo esc_attr($cancel_nonce); ?>"
              >
                <label for="mepr-cancel-reason-<?php echo esc_attr($subscription->id); ?>">
                  <?php esc_html_e('Why are you cancelling?', 'memberpress'); ?>
                </label>
                <?php $cancel_reasons = MeprCartCtrl::subscription_cancel_reasons(); ?>
                <select id="mepr-cancel-reason-<?php echo esc_attr($subscription->id); ?>" class="mepr-cancel-reason-select">
                  <option value=""><?php esc_html_e('— Select a reason —', 'memberpress'); ?></option>
                  <?php foreach ($cancel_reasons as $value => $label) : ?>
                    <option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="mepr-cancel-other-wrap" style="display:none;">
                  <label for="mepr-cancel-reason-text-<?php echo esc_attr($subscription->id); ?>">
                    <?php esc_html_e('Please tell us more:', 'memberpress'); ?>
                  </label>
                  <textarea
                    id="mepr-cancel-reason-text-<?php echo esc_attr($subscription->id); ?>"
                    class="mepr-cancel-reason-text"
                    rows="3"
                    placeholder="<?php esc_attr_e('Optional details...', 'memberpress'); ?>"
                  ></textarea>
                </div>
                <?php if (!empty($cancel_end_date)) : ?>
                  <p class="mepr-cancel-sub-access-msg">
                    <?php
                    printf(
                        // Translators: %s: access end date.
                        esc_html__('Your access will continue until %s.', 'memberpress'),
                        '<strong>' . esc_html($cancel_end_date) . '</strong>'
                    );
                    ?>
                  </p>
                <?php endif; ?>
                <div class="mepr-cancel-sub-actions">
                  <button type="button" class="mepr-cancel-sub-confirm-btn">
                    <?php esc_html_e('Confirm Cancellation', 'memberpress'); ?>
                  </button>
                  <button type="button" class="mepr-cancel-sub-keep-btn">
                    <?php esc_html_e('Keep My Subscription', 'memberpress'); ?>
                  </button>
                </div>
              </div>
            <?php elseif ($is_sub_cancelled) : ?>
              <span class="mepr-cancel-sub-scheduled">
                <?php
                if (!empty($cancel_end_date)) {
                    printf(
                        // Translators: %s: access end date.
                        esc_html__('Subscription cancelled — access until %s', 'memberpress'),
                        esc_html($cancel_end_date)
                    );
                } else {
                    esc_html_e('Subscription cancelled', 'memberpress');
                }
                ?>
              </span>
            <?php endif; ?>
          </td>
          <td class="mepr-order-item-qty" data-label="<?php esc_attr_e('Qty', 'memberpress'); ?>">
            <?php echo esc_html(number_format_i18n($qty)); ?>
          </td>
          <td class="mepr-order-item-price" data-label="<?php esc_attr_e('Price', 'memberpress'); ?>">
            <?php echo esc_html(MeprAppHelper::format_currency($unit_price, true, false, false, $order_currency)); ?>
          </td>
          <td class="mepr-order-item-status" data-label="<?php esc_attr_e('Status', 'memberpress'); ?>">
            <span class="mepr-order-status mepr-order-status-<?php echo esc_attr($txn->status); ?>">
              <?php echo esc_html($txn_status); ?>
            </span>
          </td>
            <?php if (!empty($show_tax)) : ?>
          <td class="mepr-order-item-tax" data-label="<?php esc_attr_e('Tax', 'memberpress'); ?>">
                <?php echo esc_html(MeprAppHelper::format_currency((float) $txn->tax_amount, true, false, false, $order_currency)); ?>
                <?php
                if ((float) $txn->tax_rate > 0) {
                    $tax_label = MeprUtils::format_tax_percent_for_display($txn->tax_rate) . '% ' . $txn->tax_desc;
                    if ((float) $txn->tax_amount <= 0) {
                        $tax_label .= ' (' . _x('reverse charge', 'tax line suffix when VAT is not collected', 'memberpress') . ')';
                    }
                    echo '<br><span class="description">' . esc_html($tax_label) . '</span>';
                }
                ?>
          </td>
            <?php endif; ?>
          <td class="mepr-order-item-total" data-label="<?php esc_attr_e('Total', 'memberpress'); ?>">
            <?php echo esc_html(MeprAppHelper::format_currency($line_total, true, false, false, $order_currency)); ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <!-- Order totals -->
  <div class="mepr-order-totals">
    <div class="mepr-order-totals-inner">
      <div class="mepr-order-totals-row">
        <span><?php esc_html_e('Subtotal', 'memberpress'); ?></span>
        <span><?php echo esc_html(MeprAppHelper::format_currency((float) $order->subtotal, true, false, false, $order_currency)); ?></span>
      </div>
      <?php if ((float) $order->discount_total > 0) : ?>
        <div class="mepr-order-totals-row mepr-order-totals-row--muted">
          <span>
            <?php
            if (!empty($order->coupon_code)) {
                printf(
                // Translators: %s: coupon code.
                    esc_html__('Discount (%s)', 'memberpress'),
                    esc_html($order->coupon_code)
                );
            } else {
                esc_html_e('Discount', 'memberpress');
            }
            ?>
          </span>
          <span>&minus;<?php echo esc_html(MeprAppHelper::format_currency((float) $order->discount_total, true, false, false, $order_currency)); ?></span>
        </div>
      <?php endif; ?>
      <?php if (!empty($show_tax)) : ?>
        <div class="mepr-order-totals-row mepr-order-totals-row--muted">
          <span><?php esc_html_e('Tax', 'memberpress'); ?></span>
          <span><?php echo esc_html(MeprAppHelper::format_currency((float) $order->tax_total, true, false, false, $order_currency)); ?></span>
        </div>
      <?php endif; ?>
      <?php if ((float) $order->shipping_total > 0) : ?>
        <div class="mepr-order-totals-row mepr-order-totals-row--muted">
          <span><?php esc_html_e('Shipping', 'memberpress'); ?></span>
          <span><?php echo esc_html(MeprAppHelper::format_currency((float) $order->shipping_total, true, false, false, $order_currency)); ?></span>
        </div>
      <?php endif; ?>
      <div class="mepr-order-totals-row mepr-order-totals-row--total">
        <span><?php esc_html_e('Total', 'memberpress'); ?></span>
        <span><?php echo esc_html(MeprAppHelper::format_currency((float) $order->total, true, false, false, $order_currency)); ?></span>
      </div>
      <?php if ((float) $order->amount_refunded > 0) : ?>
        <div class="mepr-order-totals-row mepr-order-totals-row--muted">
          <span><?php esc_html_e('Refunded', 'memberpress'); ?></span>
          <span>&minus;<?php echo esc_html(MeprAppHelper::format_currency((float) $order->amount_refunded, true, false, false, $order_currency)); ?></span>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Customer notes -->
  <?php if (!empty($customer_notes)) : ?>
    <div class="mepr-order-notes">
      <h2><?php esc_html_e('Order Notes', 'memberpress'); ?></h2>
      <ul class="mepr-order-notes-list">
        <?php foreach ($customer_notes as $note) : ?>
          <li class="mepr-order-note">
            <span class="mepr-order-note-date">
              <?php echo esc_html(MeprAppHelper::format_date($note['created_at'] ?? '')); ?>
            </span>
            <p class="mepr-order-note-message">
              <?php echo nl2br(esc_html($note['message'] ?? '')); ?>
            </p>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <!-- Billing address -->
  <?php if ($has_billing) : ?>
    <div class="mepr-order-billing">
      <h2><?php esc_html_e('Billing Address', 'memberpress'); ?></h2>
      <address>
        <?php if (!empty($billing_first) || !empty($billing_last)) : ?>
            <?php echo esc_html(trim($billing_first . ' ' . $billing_last)); ?><br>
        <?php endif; ?>
        <?php if (!empty($billing_addr1)) : ?>
            <?php echo esc_html($billing_addr1); ?><br>
        <?php endif; ?>
        <?php if (!empty($billing_addr2)) : ?>
            <?php echo esc_html($billing_addr2); ?><br>
        <?php endif; ?>
        <?php
        $city_state_zip = array_filter([$billing_city, $billing_state, $billing_zip]);
        if (!empty($city_state_zip)) :
            ?>
            <?php echo esc_html(implode(', ', $city_state_zip)); ?><br>
        <?php endif; ?>
        <?php if (!empty($billing_country)) : ?>
            <?php echo esc_html($billing_country); ?>
        <?php endif; ?>
      </address>
    </div>
  <?php endif; ?>

</div>

<?php
$mepr_order_detail_js = <<<'JS'
jQuery(document).ready(function($) {
    var ajaxUrl  = __MEPR_AJAX_URL__;

    // Toggle cancel form when "Cancel Subscription" button is clicked.
    $(document).on('click', '.mepr-cancel-sub-btn', function() {
        var $btn  = $(this);
        var $form = $btn.siblings('.mepr-cancel-sub-form');
        $form.toggle();
        $btn.attr('aria-expanded', $form.is(':visible') ? 'true' : 'false');
    });

    // Show/hide the free-text area when "Other" is selected.
    $(document).on('change', '.mepr-cancel-reason-select', function() {
        var $wrap = $(this).siblings('.mepr-cancel-other-wrap');
        if ($(this).val() === 'other') {
            $wrap.show();
        } else {
            $wrap.hide();
        }
    });

    // Keep subscription — hide form.
    $(document).on('click', '.mepr-cancel-sub-keep-btn', function() {
        var $form = $(this).closest('.mepr-cancel-sub-form');
        $form.hide();
        $form.siblings('.mepr-cancel-sub-btn').attr('aria-expanded', 'false').trigger('focus');
    });

    // Confirm cancellation — submit via AJAX.
    $(document).on('click', '.mepr-cancel-sub-confirm-btn', function() {
        var $confirmBtn = $(this);
        var $form       = $confirmBtn.closest('.mepr-cancel-sub-form');
        var $btn        = $form.siblings('.mepr-cancel-sub-btn');
        // Prefer form attrs (always present with the confirm UI); fall back to the toggle button.
        var subId       = $form.attr('data-sub-id') || $btn.attr('data-sub-id');
        var nonce       = $form.attr('data-nonce') || $btn.attr('data-nonce');
        var endDate     = $form.attr('data-end-date') || $btn.attr('data-end-date') || '';
        var reason      = $form.find('.mepr-cancel-reason-select').val();
        var reasonText  = $form.find('.mepr-cancel-reason-text').val();
        var genericErr  = __MEPR_GENERIC_ERROR__;
        var confirmLabel = __MEPR_CONFIRM_LABEL__;

        if (!reason) {
            alert(__MEPR_SELECT_REASON__);
            return;
        }

        if (!subId || !nonce) {
            alert(genericErr);
            return;
        }

        $confirmBtn.prop('disabled', true).text(__MEPR_CANCELLING__);

        $.post(ajaxUrl, {
            action:      'mepr_cancel_cart_subscription',
            nonce:       nonce,
            sub_id:      subId,
            reason:      reason,
            reason_text: reasonText
        }, function(response) {
            if (response && response.success) {
                var accessUntil = (response.data && response.data.access_until) ? response.data.access_until : endDate;
                var scheduledMsg = accessUntil
                    ? __MEPR_CANCELLED_UNTIL__.replace('%s', accessUntil)
                    : __MEPR_CANCELLED__;

                $form.hide();
                if ($btn.length) {
                    $btn.replaceWith('<span class="mepr-cancel-sub-scheduled">' + scheduledMsg + '</span>');
                } else {
                    $form.replaceWith('<span class="mepr-cancel-sub-scheduled">' + scheduledMsg + '</span>');
                }
            } else {
                var errMsg = (response && response.data && response.data.message) ? response.data.message : genericErr;
                alert(errMsg);
                $confirmBtn.prop('disabled', false).text(confirmLabel);
            }
        }).fail(function(xhr) {
            // Prefer the JSON error body when the server used a non-2xx status.
            var errMsg = genericErr;
            if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
                errMsg = xhr.responseJSON.data.message;
            }
            alert(errMsg);
            $confirmBtn.prop('disabled', false).text(confirmLabel);
        });
    });
});
JS;

// Translators: %s: access end date (replaced in JS).
$mepr_order_detail_cancelled_until = __('Subscription cancelled — access until %s', 'memberpress');

$mepr_order_detail_js = strtr($mepr_order_detail_js, [
    '__MEPR_AJAX_URL__'        => wp_json_encode(admin_url('admin-ajax.php')),
    '__MEPR_GENERIC_ERROR__'   => wp_json_encode(__('An error occurred. Please try again.', 'memberpress')),
    '__MEPR_CONFIRM_LABEL__'   => wp_json_encode(__('Confirm Cancellation', 'memberpress')),
    '__MEPR_SELECT_REASON__'   => wp_json_encode(__('Please select a cancellation reason.', 'memberpress')),
    '__MEPR_CANCELLING__'      => wp_json_encode(__('Cancelling...', 'memberpress')),
    '__MEPR_CANCELLED_UNTIL__' => wp_json_encode($mepr_order_detail_cancelled_until),
    '__MEPR_CANCELLED__'       => wp_json_encode(__('Subscription cancelled', 'memberpress')),
]);

/*
 * One handle for the whole request: the handlers are delegated on the document, so a repeated render
 * must not queue a second copy that would bind them twice.
 */
$mepr_order_detail_cancel_subscription_handle = 'mepr-order-detail-cancel-subscription';
if (!wp_script_is($mepr_order_detail_cancel_subscription_handle, 'registered')) {
    wp_register_script($mepr_order_detail_cancel_subscription_handle, false, ['jquery'], MEPR_VERSION);
    wp_add_inline_script($mepr_order_detail_cancel_subscription_handle, $mepr_order_detail_js);
}
wp_enqueue_script($mepr_order_detail_cancel_subscription_handle);
?>
