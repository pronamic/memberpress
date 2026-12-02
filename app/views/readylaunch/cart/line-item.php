<?php

/**
 * Cart line item — Figma card layout (thumb | info + controls | price).
 *
 * Rendered inside the cart items card. Structure changed from a table row to a
 * flex card, but every behavioral class/id/data-attr is preserved so
 * js/readylaunch/cart.js keeps working: .mepr-cart-row (#mepr-cart-row-<id>),
 * .mepr-cart-qty-stepper with sibling .mepr-cart-qty-btn--minus/.mepr-cart-qty-input
 * /.mepr-cart-qty-btn--plus, #mepr-line-total-<id>, and .mepr-cart-remove-btn.
 *
 * Variables available:
 *   $product        (MeprProduct)
 *   $item           (array)       — cart item data: 'qty', 'added_at'
 *   $product_id     (int|string)
 *   $line_total     (float)
 *   $is_unavailable         (bool)   — true when product is trashed or deleted.
 *   $unpurchasable_message  (string) — plain-text reason when buyer cannot purchase.
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$is_unavailable        = $is_unavailable ?? false;
$unpurchasable_message = $unpurchasable_message ?? '';
$is_blocked            = $is_unavailable || $unpurchasable_message !== '';

// Blank/missing type (pre-cart develop products) and cart-off both resolve to membership.
$mepr_type_key = $product->effective_type();

// Price shown = today's charge (trial amount in the shopper currency when applicable).
$display_price = (float) MeprCartCheckoutService::line_unit_price(
    $product,
    MeprCurrencyService::get_active_currency()
);

// Billing byline — the product's pricing terms (recurring period, limited-access term,
// or the admin's custom text), honoring the "Product Pricing Terms" setting.
$billing_byline = MeprCartCheckoutService::line_billing_byline($product, null);

// A hard-deleted product loads as a new model with ID 0 — get_the_title(0) would fall
// back to the global post (the Cart page itself), so label the row explicitly instead.
$mepr_item_name = (int) $product->ID > 0 ? get_the_title($product->ID) : '';
$mepr_item_name = '' !== trim((string) $mepr_item_name) ? $mepr_item_name : __('Deleted product', 'memberpress');

// Type byline (Membership / Digital / Physical) from the canonical label source.
$mepr_type_labels = MeprProduct::type_labels();
$mepr_type_label = $mepr_type_labels[$mepr_type_key] ?? '';

// Optional product thumbnail (featured image); placeholder when none.
$mepr_thumb_url = (int) $product->ID > 0 ? get_the_post_thumbnail_url($product->ID, 'thumbnail') : '';
?>

<div
  class="mepr-cart-row mepr-cart-item"
  data-product-id="<?php echo esc_attr($product_id); ?>"
  data-checkout-blocked="<?php echo $is_blocked ? '1' : '0'; ?>"
  id="mepr-cart-row-<?php echo esc_attr($product_id); ?>"
>

  <div class="mepr-cart-item__thumb">
    <?php if ($mepr_thumb_url) : ?>
      <img class="mepr-cart-item__thumb-img" src="<?php echo esc_url($mepr_thumb_url); ?>" alt="<?php echo esc_attr($mepr_item_name); ?>" loading="lazy" />
    <?php else : ?>
      <span class="mepr-cart-item__thumb-placeholder"><?php esc_html_e('Image', 'memberpress'); ?></span>
    <?php endif; ?>
  </div>

  <div class="mepr-cart-td--product mepr-cart-item__info">
    <div class="mepr-cart-product-info">
      <span class="mepr-cart-product-name"><?php echo esc_html($mepr_item_name); ?></span>
      <?php MeprHooks::do_action('mepr_cart_line_item_after_name', $item, $product_id, $product); ?>
      <?php if ($mepr_type_label) : ?>
        <span class="mepr-cart-product-type"><?php echo esc_html($mepr_type_label); ?></span>
      <?php endif; ?>
      <?php if ($is_unavailable) : ?>
        <span class="mepr-cart-item-unavailable"><?php esc_html_e('This item is no longer available. Please remove it to proceed.', 'memberpress'); ?></span>
      <?php elseif ($unpurchasable_message !== '') : ?>
        <span class="mepr-cart-item-unavailable"><?php echo esc_html($unpurchasable_message); ?></span>
      <?php endif; ?>
    </div>

    <div class="mepr-cart-item__controls">
      <?php if (MeprProduct::TYPE_MEMBERSHIP !== $mepr_type_key) : ?>
            <?php
            $cart_item_qty     = (int) $item['qty'];
            $cart_item_max_qty = MeprProduct::get_cart_max_qty($product->ID);
            ?>
        <div class="mepr-cart-td--qty">
          <div class="mepr-cart-qty-stepper mepr-ds-qty-stepper">
            <button type="button" class="mepr-cart-qty-btn mepr-cart-qty-btn--minus mepr-ds-qty-stepper__btn mepr-ds-qty-stepper__btn--minus" data-product-id="<?php echo esc_attr($product_id); ?>" aria-label="<?php esc_attr_e('Decrease quantity', 'memberpress'); ?>" <?php disabled($is_blocked || $cart_item_qty <= 1); ?>>&minus;</button>
            <input
              type="number"
              class="mepr-cart-qty-input mepr-ds-qty-stepper__input"
              data-product-id="<?php echo esc_attr($product_id); ?>"
              value="<?php echo esc_attr($cart_item_qty); ?>"
              min="1"
              max="<?php echo esc_attr($cart_item_max_qty); ?>"
              aria-label="<?php esc_attr_e('Quantity', 'memberpress'); ?>"
              <?php echo ($is_blocked || $cart_item_max_qty === 1) ? 'readonly' : ''; ?>
              <?php disabled($is_blocked); ?>
            />
            <button type="button" class="mepr-cart-qty-btn mepr-cart-qty-btn--plus mepr-ds-qty-stepper__btn mepr-ds-qty-stepper__btn--plus" data-product-id="<?php echo esc_attr($product_id); ?>" aria-label="<?php esc_attr_e('Increase quantity', 'memberpress'); ?>" <?php disabled($is_blocked || $cart_item_qty >= $cart_item_max_qty); ?>>+</button>
          </div>
        </div>
      <?php endif; ?>

      <div class="mepr-cart-td--remove">
        <button
          type="button"
          class="mepr-cart-remove-btn"
          data-product-id="<?php echo esc_attr($product_id); ?>"
          data-product-name="<?php echo esc_attr($mepr_item_name); ?>"
          data-qty="<?php echo esc_attr($item['qty']); ?>"
          aria-label="<?php echo esc_attr(sprintf(
              // Translators: %s: product name.
              __('Remove %s from cart', 'memberpress'),
              $mepr_item_name
          )); ?>"
        ><svg class="mepr-cart-remove-btn__icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" x2="10" y1="11" y2="17"/><line x1="14" x2="14" y1="11" y2="17"/></svg><span class="mepr-cart-remove-btn__label"><?php esc_html_e('Remove', 'memberpress'); ?></span></button>
      </div>
    </div>
  </div>

  <div class="mepr-cart-item__price">
    <span class="mepr-cart-td--total" id="mepr-line-total-<?php echo esc_attr($product_id); ?>"><?php echo esc_html(MeprAppHelper::format_currency($line_total, true, false)); ?></span>
    <span class="mepr-cart-td--price"><?php echo esc_html(MeprAppHelper::format_currency($display_price, true, false)); ?></span>
    <?php if ($billing_byline) : ?>
      <span class="mepr-cart-product-billing"><?php echo wp_kses($billing_byline, MeprAppHelper::kses_allowed_tags()); ?></span>
    <?php endif; ?>
  </div>

</div>
