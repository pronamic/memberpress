<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Cart checkout invoice sidebar.
 *
 * Receives via $vars (all compact()-extracted):
 *
 *   @var array  $cart_items    Items keyed by product_id with 'qty', 'product_type', 'line_total'/'line_base' (gross), etc.
 *   @var array  $totals        ['subtotal', 'discount_total', 'tax_total', 'shipping_total', 'grand_total'].
 *   @var array  $checkout_data Persisted billing/coupon data.
 *   @var string $coupon_code   Applied coupon code (empty string if none).
 *   @var array  $bylines       Map of product_id => coupon-aware billing byline (allocation-aware).
 *   @var array  $order_bumps   Array of MeprProduct bump objects (optional, for sidebar bump display).
 *   @var array  $mandatory_bump_ids   Array of mandatory bump product IDs.
 *   @var string $recurring_note       Optional recurring billing note string.
 */

$coupon_code        = $coupon_code ?? '';
$order_bumps        = $order_bumps ?? [];
$mandatory_bump_ids = $mandatory_bump_ids ?? [];
$recurring_note     = $recurring_note ?? '';
$bylines            = $bylines ?? [];
$cart_items         = is_array($cart_items ?? null) ? $cart_items : [];

?>
<div class="mepr-checkout-sidebar" id="mepr-checkout-sidebar">

  <!-- Mobile: collapsible header showing grand total only -->
  <div class="mepr-checkout-sidebar__mobile-header">
    <span class="mepr-checkout-sidebar__mobile-title"><?php esc_html_e('Order Summary', 'memberpress'); ?></span>
    <span class="mepr-cart-grand-total mepr-checkout-sidebar__mobile-total">
      <?php echo esc_html(MeprAppHelper::format_currency((float) ($totals['grand_total'] ?? 0), true, false)); ?>
    </span>
    <button type="button" class="mepr-checkout-sidebar__toggle" aria-expanded="false" aria-controls="mepr-sidebar-content" aria-label="<?php esc_attr_e('Toggle order summary', 'memberpress'); ?>">
      <span class="mepr-checkout-sidebar__toggle-icon" aria-hidden="true">&#9660;</span>
    </button>
  </div>

  <!-- Expandable content (always visible on desktop) -->
  <div class="mepr-checkout-sidebar__content" id="mepr-sidebar-content">
    <h3 class="mepr-checkout-sidebar__heading"><?php esc_html_e('Order Summary', 'memberpress'); ?></h3>

    <!-- Line items (editable) -->
    <div class="mepr-checkout-sidebar__items" id="mepr-sidebar-items">
      <?php foreach ($cart_items as $product_id => $item) :
            $product_id    = (int) $product_id;
            $product_type  = $item['product_type'] ?? '';
            $item_qty      = (int) ($item['qty'] ?? 1);
            $item_total    = (float) ($item['line_total'] ?? 0.00);
            $product_name  = get_the_title($product_id);
            $is_membership = ($product_type === 'membership' || $product_type === '');

            // Right-hand amount is line_base (net after inclusive split, listed otherwise).
            // Trial/coupon wording lives in the byline; coupon dollars live only in Discount.
            $billing_byline = $bylines[$product_id] ?? '';
            $display_total  = (float) ($item['line_base'] ?? $item_total);
            ?>
      <div class="mepr-sidebar-item" data-product-id="<?php echo esc_attr($product_id); ?>">
        <div class="mepr-sidebar-item__info">
          <div class="mepr-sidebar-item__title">
            <span class="mepr-sidebar-item__name"><?php echo esc_html($product_name); ?></span>
            <?php MeprHooks::do_action('mepr_checkout_sidebar_item_after_name', $item, $product_id); ?>
          </div>
          <div class="mepr-sidebar-item__qty-wrap">
            <?php if (!$is_membership) : ?>
                <?php $item_max_qty = MeprProduct::get_cart_max_qty($product_id); ?>
                <?php if ($item_max_qty > 1) : ?>
              <div class="mepr-ds-qty-stepper mepr-ds-qty-stepper--sm">
                <button type="button"
                        class="mepr-sidebar-qty-btn mepr-sidebar-qty-minus mepr-ds-qty-stepper__btn mepr-ds-qty-stepper__btn--minus"
                        data-product-id="<?php echo esc_attr($product_id); ?>"
                        aria-label="<?php esc_attr_e('Decrease quantity', 'memberpress'); ?>"
                        <?php disabled($item_qty <= 1); ?>>&minus;</button>
                <span class="mepr-sidebar-qty-value mepr-ds-qty-stepper__value" data-product-id="<?php echo esc_attr($product_id); ?>"><?php echo esc_html($item_qty); ?></span>
                <button type="button"
                        class="mepr-sidebar-qty-btn mepr-sidebar-qty-plus mepr-ds-qty-stepper__btn mepr-ds-qty-stepper__btn--plus"
                        data-product-id="<?php echo esc_attr($product_id); ?>"
                        data-max="<?php echo esc_attr($item_max_qty); ?>"
                        aria-label="<?php esc_attr_e('Increase quantity', 'memberpress'); ?>"
                        <?php disabled($item_qty >= $item_max_qty); ?>>+</button>
              </div>
                <?php endif; ?>
            <?php endif; ?>
            <!-- Billing terms: recurring period, coupon, or limited-access wording.
                 Always rendered (CSS hides it when empty) so AJAX updates can clear/restore it. -->
            <span class="mepr-sidebar-item__billing-byline"><?php echo esc_html($billing_byline); ?></span>
          </div>
        </div>
        <div class="mepr-sidebar-item__actions">
          <span class="mepr-sidebar-item__total" id="mepr-sidebar-line-total-<?php echo esc_attr($product_id); ?>">
            <?php echo esc_html(MeprAppHelper::format_currency($display_total, true, false)); ?>
          </span>
            <?php
            $show_remove = (bool) MeprHooks::apply_filters('mepr_checkout_sidebar_item_show_remove', true, $item, $product_id);
            if ($show_remove) :
                ?>
          <button type="button"
                  class="mepr-sidebar-item__remove"
                  data-product-id="<?php echo esc_attr($product_id); ?>"
                  aria-label="<?php echo esc_attr(sprintf(
                      // Translators: %s: product name.
                      __('Remove %s from cart', 'memberpress'),
                      $product_name
                  )); ?>">
                <?php esc_html_e('Remove', 'memberpress'); ?>
          </button>
            <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div><!-- /.mepr-checkout-sidebar__items -->

    <?php // Coupon UI renders only while the coupons feature ships. mepr:coupon-surface. ?>
    <?php if (MeprFeatures::active('coupons')) : ?>
    <!-- Coupon -->
    <div class="mepr-checkout-coupon" id="mepr-checkout-coupon">
        <?php if (!empty($coupon_code)) : ?>
        <!-- Applied coupon tag -->
        <div class="mepr-coupon-applied">
          <span class="mepr-coupon-tag">
            <span class="mepr-coupon-tag__code"><?php echo esc_html($coupon_code); ?></span>
            <button type="button" class="mepr-coupon-remove" aria-label="<?php esc_attr_e('Remove coupon', 'memberpress'); ?>">&times;</button>
          </span>
        </div>
        <?php else : ?>
        <!-- Coupon toggle link -->
        <a href="#" class="mepr-coupon-toggle" id="mepr-coupon-toggle" role="button">
            <?php esc_html_e('Have a discount code?', 'memberpress'); ?>
        </a>
        <div class="mepr-coupon-form" id="mepr-coupon-form" style="display:none;">
          <div class="mepr-coupon-form__row">
            <input type="text"
                   id="mepr-coupon-code"
                   class="mepr-coupon-code-input"
                   placeholder="<?php esc_attr_e('Enter code', 'memberpress'); ?>"
                   aria-label="<?php esc_attr_e('Coupon code', 'memberpress'); ?>" />
            <button type="button" class="mepr-coupon-apply-btn mepr-btn mepr-btn--secondary">
              <?php esc_html_e('Apply', 'memberpress'); ?>
            </button>
          </div>
          <div class="mepr-coupon-error mepr-coupon-feedback" style="display:none;" role="alert"></div>
        </div>
        <?php endif; ?>
    </div><!-- /.mepr-checkout-coupon -->
    <?php endif; ?>

    <!-- Totals breakdown: Subtotal → Discount → Tax → Total (always that order). -->
    <div class="mepr-checkout-totals" id="mepr-checkout-totals">
      <?php
        $tax_items_init = $totals['tax_items'] ?? [];
        $product_tax_rows = array_filter(
            $tax_items_init,
            static function ($item) {
                return !empty($item['product_id']);
            }
        );
        $show_tax_product_title = count($product_tax_rows) > 1;
        ?>
      <div class="mepr-totals-row" id="mepr-sidebar-subtotal-row">
        <span class="mepr-totals-row__label"><?php esc_html_e('Subtotal', 'memberpress'); ?></span>
        <span class="mepr-totals-row__value mepr-cart-subtotal">
          <?php echo esc_html(MeprAppHelper::format_currency($totals['subtotal'] ?? 0, true, false)); ?>
        </span>
      </div>

      <?php if (!empty($totals['discount_total']) && $totals['discount_total'] > 0) : ?>
      <div class="mepr-totals-row mepr-totals-row--discount">
        <span class="mepr-totals-row__label"><?php esc_html_e('Discount', 'memberpress'); ?></span>
        <span class="mepr-totals-row__value mepr-cart-discount">
          -<?php echo esc_html(MeprAppHelper::format_currency((float) $totals['discount_total'], true, false)); ?>
        </span>
      </div>
      <?php endif; ?>

      <?php if (get_option('mepr_calculate_taxes')) : ?>
      <div id="mepr-checkout-tax-section" class="mepr-checkout-tax-section">
            <?php if (!empty($tax_items_init)) : ?>
                <?php foreach ($tax_items_init as $tax_item) :
                    // Server flag is authoritative; the amount<=0 heuristic only covers
                    // legacy rows without it.
                    $is_reversal = array_key_exists('reverse_charge', $tax_item)
                        ? !empty($tax_item['reverse_charge'])
                        : (float) $tax_item['amount'] <= 0;
                    ?>
        <div class="mepr-totals-row mp-cart-tax-item <?php echo $is_reversal ? 'mepr-reverse-charge' : ''; ?>">
          <span class="mepr-totals-row__label mepr-tax-invoice">
                    <?php
                    $tax_label = MeprUtils::format_tax_percent_for_display($tax_item['percent']) . '% ' . $tax_item['type'];
                    if ($is_reversal && (float) $tax_item['percent'] > 0) {
                        $tax_label .= ' (' . _x('reverse charge', 'tax line suffix when VAT is not collected', 'memberpress') . ')';
                    }
                    echo esc_html($tax_label);
                    if ($show_tax_product_title && !empty($tax_item['product_name'])) {
                        echo '<br><small>' . esc_html($tax_item['product_name']) . '</small>';
                    }
                    ?>
          </span>
          <span class="mepr-totals-row__value mp-currency-cell <?php echo $is_reversal ? 'mepr-reverse-charge-amount' : ''; ?>">
                    <?php echo esc_html(MeprAppHelper::format_currency($tax_item['amount'], true, false)); ?>
          </span>
        </div>
                <?php endforeach; ?>
            <?php elseif (!empty($tax_pending)) : ?>
                <?php // Billing is known (saved / user meta) — the boot tax AJAX overwrites this spinner. ?>
        <div class="mepr-totals-row mp-cart-tax-item mepr-tax-loading">
          <span class="mepr-totals-row__label"><?php esc_html_e('Tax', 'memberpress'); ?></span>
          <span class="mepr-totals-row__value mp-currency-cell"><span class="mepr-tax-spinner"></span></span>
        </div>
            <?php else : ?>
        <div class="mepr-totals-row mp-cart-tax-placeholder">
          <span class="mepr-totals-row__label"><?php esc_html_e('Tax', 'memberpress'); ?></span>
          <span class="mepr-totals-row__value mepr-tax-placeholder-text">
                <?php esc_html_e('Enter billing address', 'memberpress'); ?>
          </span>
        </div>
            <?php endif; ?>
      </div><!-- /.mepr-checkout-tax-section -->
      <?php endif; ?>

      <?php if (!empty($totals['shipping_total']) && $totals['shipping_total'] > 0) : ?>
      <div class="mepr-totals-row">
        <span class="mepr-totals-row__label"><?php esc_html_e('Shipping', 'memberpress'); ?></span>
        <span class="mepr-totals-row__value mepr-cart-shipping">
            <?php echo esc_html(MeprAppHelper::format_currency((float) $totals['shipping_total'], true, false)); ?>
        </span>
      </div>
      <?php endif; ?>

      <div class="mepr-totals-row mepr-totals-row--grand">
        <span class="mepr-totals-row__label mepr-totals-row__label--grand"><?php esc_html_e('Total', 'memberpress'); ?></span>
        <span class="mepr-totals-row__value mepr-cart-grand-total">
          <?php echo esc_html(MeprAppHelper::format_currency((float) ($totals['grand_total'] ?? 0), true, false)); ?>
        </span>
      </div>
    </div><!-- /.mepr-checkout-totals -->

    <!-- Recurring billing note (if any recurring items) -->
    <?php if (!empty($recurring_note)) : ?>
    <div class="mepr-checkout-recurring-note">
        <?php echo wp_kses_post($recurring_note); ?>
    </div>
    <?php endif; ?>

  </div><!-- /.mepr-checkout-sidebar__content -->

</div><!-- /.mepr-checkout-sidebar -->
