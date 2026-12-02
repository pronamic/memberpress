<?php

defined('ABSPATH') || exit;

/**
 * ReadyLaunch shop product card partial.
 *
 * Figma ProductCard layout: image → category → title → price → persistent actions.
 * Behavioral hooks (classes / data-*) are preserved for shop.js.
 *
 * @var MeprProduct $product         The product model instance.
 * @var array       $cart_product_ids Array of product IDs currently in the cart.
 */

$product_id   = (int) $product->ID;
$product_type = $product->effective_type();
$in_cart      = in_array($product_id, $cart_product_ids, true);
$cart_items   = isset($cart_items) ? $cart_items : [];
$cart_qty     = $in_cart && isset($cart_items[$product_id]) ? (int) ($cart_items[$product_id]['qty'] ?? 1) : 1;

$product_title = get_the_title($product_id);

// Featured image with fallback placeholder.
$thumbnail = get_the_post_thumbnail($product_id, 'large');
if (empty($thumbnail)) {
    $thumbnail = '<div class="mepr-shop-card__image-placeholder" role="img" aria-label="' . esc_attr__('No product image', 'memberpress') . '"><svg aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg></div>';
} else {
    $thumbnail = '<div class="mepr-shop-card__image">' . $thumbnail . '</div>';
}

// Price display with billing period (use adjusted_price for multi-currency).
$price       = (float) $product->adjusted_price();
$period      = (int) ($product->period ?? 0);
$period_type = $product->period_type ?? '';

$price_display = MeprAppHelper::format_currency($price);

$period_labels = [
    'months' => _x('month', 'billing period', 'memberpress'),
    'years'  => _x('year', 'billing period', 'memberpress'),
    'weeks'  => _x('week', 'billing period', 'memberpress'),
    'days'   => _x('day', 'billing period', 'memberpress'),
];

$price_suffix = '';
if (!empty($period_type) && isset($period_labels[$period_type])) {
    if ($period > 1) {
        $price_suffix = '/' . $period . ' ' . $period_labels[$period_type] . 's';
    } else {
        $price_suffix = '/' . $period_labels[$period_type];
    }
}

// Type badge labels.
$type_labels = MeprProduct::type_labels();
$type_label  = $type_labels[$product_type] ?? '';

// Group ID for data attribute.
$group_id    = (int) ($product->group_id ?? 0);
$product_url = get_permalink($product_id);

// Legacy/signup products are sold via their standalone registration page, not the cart —
// the shop links to the product page ("View Details") instead of offering "Add To Cart".
// Catalog gate uses can_self_purchase() so gifting's can_you_buy_me override cannot keep
// ATC visible. Gift-only cards keep ATC so the gift modal can proceed with gift_intent.
$catalog_gate      = MeprCartSessionService::product_catalog_gate($product);
$is_giftable       = $catalog_gate['is_giftable'];
$is_gift_only      = $catalog_gate['is_gift_only'];
$show_view_details = $catalog_gate['show_view_details'];

$show_qty = !$show_view_details && $product_type !== 'membership';
?>

<div class="mepr-shop-card" data-product-id="<?php echo esc_attr($product_id); ?>" data-group-id="<?php echo esc_attr($group_id); ?>"<?php echo $is_giftable ? ' data-giftable="1"' : ''; ?><?php echo $is_gift_only ? ' data-gift-only="1"' : ''; ?>>

  <div class="mepr-shop-card__image-wrap">
    <a href="<?php echo esc_url($product_url); ?>" class="mepr-shop-card__image-link" tabindex="-1" aria-hidden="true">
      <?php echo wp_kses($thumbnail, MeprAppHelper::kses_form_tags()); ?>
    </a>
  </div>

  <div class="mepr-shop-card__body">
    <?php if ($type_label !== '') : ?>
      <span class="mepr-shop-card__type"><?php echo esc_html($type_label); ?></span>
    <?php endif; ?>

    <h2 class="mepr-shop-card__title">
      <a href="<?php echo esc_url($product_url); ?>"><?php echo esc_html($product_title); ?></a>
    </h2>

    <div class="mepr-shop-card__price">
      <?php echo esc_html($price_display); ?>
      <?php if ($price_suffix) : ?>
        <span class="mepr-shop-card__price-period"><?php echo esc_html($price_suffix); ?></span>
      <?php endif; ?>
    </div>

    <?php // Class kept as __overlay so shop.js closest() / inline transform still resolve. ?>
    <div class="mepr-shop-card__overlay">
      <?php if ($show_view_details) : ?>
        <a
          href="<?php echo esc_url($product_url); ?>"
          class="mepr-shop-card__view-details"
          aria-label="<?php
            // Translators: %s: product name.
            echo esc_attr(sprintf(__('View details for "%s"', 'memberpress'), $product_title));
            ?>"
        >
            <?php echo esc_html__('View Details', 'memberpress'); ?>
        </a>
      <?php else : ?>
          <?php if ($show_qty) :
                $qty_limit = (int) ($product->max_quantity ?? 0);
                ?>
          <div class="mepr-shop-stepper mepr-ds-qty-stepper">
            <button
              type="button"
              class="mepr-shop-stepper__btn mepr-shop-stepper__minus mepr-ds-qty-stepper__btn mepr-ds-qty-stepper__btn--minus"
              data-product-id="<?php echo esc_attr($product_id); ?>"
              aria-label="<?php esc_attr_e('Decrease quantity', 'memberpress'); ?>"
                <?php disabled($in_cart || $cart_qty <= 1); ?>
            >−</button>
            <input
              type="number"
              class="mepr-shop-qty mepr-ds-qty-stepper__input"
              data-product-id="<?php echo esc_attr($product_id); ?>"
              value="<?php echo esc_attr($cart_qty); ?>"
              min="1"
                <?php echo $qty_limit > 0 ? 'max="' . esc_attr($qty_limit) . '"' : ''; ?>
              step="1"
              aria-label="<?php esc_attr_e('Quantity', 'memberpress'); ?>"
                <?php echo $in_cart ? 'disabled' : ''; ?>
            />
            <button
              type="button"
              class="mepr-shop-stepper__btn mepr-shop-stepper__plus mepr-ds-qty-stepper__btn mepr-ds-qty-stepper__btn--plus"
              data-product-id="<?php echo esc_attr($product_id); ?>"
              aria-label="<?php esc_attr_e('Increase quantity', 'memberpress'); ?>"
                <?php disabled($in_cart || ($qty_limit > 0 && $cart_qty >= $qty_limit)); ?>
            >+</button>
          </div>
          <?php endif; ?>
        <button
          type="button"
          class="mepr-add-to-cart<?php echo $in_cart ? ' --in-cart' : ''; ?>"
          data-product-id="<?php echo esc_attr($product_id); ?>"
          data-product-name="<?php echo esc_attr($product_title); ?>"
          aria-label="<?php
            if ($in_cart) {
                // Translators: %s: product name.
                echo esc_attr(sprintf(__('"%s" is in your cart', 'memberpress'), $product_title));
            } else {
                // Translators: %s: product name.
                echo esc_attr(sprintf(__('Add "%s" to cart', 'memberpress'), $product_title));
            }
            ?>"
        >
          <?php echo $in_cart ? esc_html__('In Cart', 'memberpress') : esc_html__('Add To Cart', 'memberpress'); ?>
        </button>
      <?php endif; ?>
    </div>
  </div>

</div>
