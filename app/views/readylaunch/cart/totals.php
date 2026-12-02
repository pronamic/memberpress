<?php

/**
 * Cart Order Summary card — totals + checkout CTA.
 *
 * Variables available:
 *   $subtotal          (float)
 *   $tax_total         (float)
 *   $shipping_total    (float)
 *   $grand_total       (float)
 *   $checkout_url      (string)
 *   $shop_url          (string)
 *   $has_unavailable   (bool)   True when any cart item is trashed/deleted or unpurchasable.
 *   $taxes_enabled     (bool)   True when mepr_calculate_taxes is on.
 *   $item_count        (int)    Number of line items (for the subtotal label).
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$has_unavailable = $has_unavailable ?? false;
$taxes_enabled   = $taxes_enabled   ?? false;
$item_count      = isset($item_count) ? (int) $item_count : 0;
?>

<div class="mepr-cart-totals" id="mepr-cart-totals">
  <h2 class="mepr-cart-totals__title"><?php esc_html_e('Order Summary', 'memberpress'); ?></h2>

  <div class="mepr-cart-totals__rows" aria-live="polite" aria-atomic="true">
    <div class="mepr-cart-totals__row">
      <span><?php esc_html_e('Subtotal', 'memberpress'); ?> (<span class="mepr-js-item-count"><?php
        // Translators: %d: cart item count.
        printf(esc_html(_n('%d item', '%d items', $item_count, 'memberpress')), (int) $item_count);
        ?></span>)</span>
      <span id="mepr-cart-subtotal"><?php echo esc_html(MeprAppHelper::format_currency($subtotal)); ?></span>
    </div>

    <div class="mepr-cart-totals__row mepr-cart-totals__row--total">
      <span><?php esc_html_e('Total', 'memberpress'); ?></span>
      <span id="mepr-cart-total"><?php echo esc_html(MeprAppHelper::format_currency($grand_total)); ?></span>
    </div>
  </div>

  <div class="mepr-cart-actions">
    <?php if ($has_unavailable) : ?>
    <span class="mepr-btn mepr-btn--primary mepr-checkout-btn mepr-btn--disabled" aria-disabled="true">
        <?php esc_html_e('Proceed to Checkout', 'memberpress'); ?>
    </span>
    <?php else : ?>
    <a href="<?php echo esc_url($checkout_url); ?>" class="mepr-btn mepr-btn--primary mepr-checkout-btn">
        <?php esc_html_e('Proceed to Checkout', 'memberpress'); ?>
    </a>
    <?php endif; ?>
  </div>
</div>
