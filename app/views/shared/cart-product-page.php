<?php

defined('ABSPATH') || exit;

/**
 * Cart product detail page.
 *
 * Rendered via get_registration_form() when enable_registration_page = false.
 * shop.js binds to .mepr-add-to-cart, .mepr-shop-qty, and .mepr-shop-stepper
 * by class — same markup as product-card.php so no additional JS is needed.
 *
 * @var MeprProduct $product          The product model instance.
 * @var int[]       $cart_product_ids Product IDs currently in the cart.
 * @var array       $cart_items       Cart items keyed by product ID.
 */

$product_id   = (int) $product->ID;
$product_type = $product->effective_type();
$in_cart      = in_array($product_id, $cart_product_ids, true);
$cart_qty     = $in_cart && isset($cart_items[$product_id]) ? (int) ($cart_items[$product_id]['qty'] ?? 1) : 1;

// Featured image with fallback placeholder; fall back to the product title when the media library has no alt text.
$thumb_alt = trim((string) get_post_meta(get_post_thumbnail_id($product_id), '_wp_attachment_image_alt', true));
$thumbnail = get_the_post_thumbnail($product_id, 'large', $thumb_alt === '' ? ['alt' => get_the_title($product_id)] : []);
if (empty($thumbnail)) {
    $thumbnail = '<div class="mepr-product-page__image-placeholder" role="img" aria-label="' . esc_attr__('No product image', 'memberpress') . '"><svg aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg></div>';
}


// Type badge.
$type_labels = MeprProduct::type_labels();
$type_label  = $type_labels[$product_type] ?? '';

// Qty input — non-membership only.
$qty_limit = (int) ($product->max_quantity ?? 0);
?>

<?php // Root is the size container so row/stack layout follows available width (block/shortcode embeds), not only the viewport. ?>
<div class="mepr-product-page-root">
<div class="mepr-product-page" data-product-id="<?php echo esc_attr($product_id); ?>">

  <div class="mepr-product-page__image-wrap">
    <?php echo wp_kses($thumbnail, MeprAppHelper::kses_form_tags()); ?>
  </div>

  <div class="mepr-product-page__details">

    <?php if ($type_label) : ?>
    <div class="mepr-product-page__meta">
      <span class="mepr-product-page__type mepr-ds-badge mepr-ds-badge--neutral"><?php echo esc_html($type_label); ?></span>
    </div>
    <?php endif; ?>

    <h1 class="mepr-product-page__title">
      <?php echo esc_html(get_the_title($product_id)); ?>
    </h1>

    <?php
    // Cart-aware self-purchase (ignores gifting's can_you_buy_me force-true).
    // Giftable / gift-only products may still show ATC for an explicit gift_intent path.
    $catalog_gate         = MeprCartSessionService::product_catalog_gate($product);
    $self_purchase_block  = $catalog_gate['self_purchase_block'];
    $is_giftable_product  = $catalog_gate['is_giftable'];
    $is_gift_only_product = $catalog_gate['is_gift_only'];
    $show_cant_purchase   = $catalog_gate['show_cant_purchase'];
    ?>

    <?php // Pricing terms — same renderer/hidden-guard as classic; omitted when visitor cannot purchase. ?>
    <?php if (!$show_cant_purchase && ($product->register_price_action !== 'hidden') && MeprHooks::apply_filters('mepr_checkout_show_terms', true, $product)) : ?>
    <div class="mepr-product-page__pricing">
      <span class="mepr-product-page__price">
        <?php MeprProductsHelper::display_invoice($product); ?>
      </span>
    </div>
    <?php endif; ?>

    <?php
    // Product description (post content). This page replaces the_content, so the description
    // would otherwise be dropped; render it here. Process shortcodes/paragraphs/blocks directly
    // rather than re-applying the_content, which would recurse back into this cart product page.
    $mepr_description = get_post_field('post_content', $product_id);
    if (trim((string) $mepr_description) !== '') :
        ?>
    <div class="mepr-product-page__description">
        <?php echo do_blocks(wpautop(do_shortcode($mepr_description))); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Product description is admin-authored content. ?>
    </div>
        <?php
    endif;
    ?>

    <?php if ($show_cant_purchase) : ?>
        <?php // Ownership / who-can-purchase blocks this visitor — message replaces the buy panel. ?>
    <div class="mepr-product-page__cant-purchase">
        <?php
        if ($self_purchase_block !== '') {
            MeprView::render('/shared/cart-atc-error-notice', ['message' => $self_purchase_block]);
        } else {
            // Content only — do not use mepr_membership_cant_purchase_string (ReadyLaunch wraps a full template).
            $cant_purchase_message = (string) MeprHooks::apply_filters(
                'mepr_product_cant_purchase_string',
                wpautop(do_shortcode($product->cannot_purchase_message)),
                $product
            );
            MeprView::render('/shared/cart-atc-error-notice', ['message' => $cant_purchase_message]);
        }
        ?>
    </div>
    <?php else : ?>
    <div class="mepr-product-page__atc">
        <?php
        // Owned + giftable (not gift-only yet): show classic already-subscribed copy above gift UI
        // so unchecked ATC cannot look like a normal self-purchase.
        if ($self_purchase_block && $is_giftable_product && !$is_gift_only_product) {
            MeprView::render('/shared/cart-atc-error-notice', ['message' => $self_purchase_block]);
        }
        ?>

        <?php MeprHooks::do_action('mepr_cart_product_page_before_add_to_cart', $product_id); ?>

      <div class="mepr-product-page__atc-row">
        <?php if ($product_type !== MeprProduct::TYPE_MEMBERSHIP) : ?>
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
          class="mepr-add-to-cart mepr-ds-btn mepr-ds-btn--primary<?php echo $in_cart ? ' --in-cart' : ''; ?>"
          data-product-id="<?php echo esc_attr($product_id); ?>"
          aria-label="<?php
            if ($in_cart) {
                // Translators: %s: product name.
                echo esc_attr(sprintf(__('"%s" is in your cart', 'memberpress'), get_the_title($product_id)));
            } else {
                // Translators: %s: product name.
                echo esc_attr(sprintf(__('Add "%s" to cart', 'memberpress'), get_the_title($product_id)));
            }
            ?>"
        >
          <?php echo $in_cart ? esc_html__('In Cart', 'memberpress') : esc_html__('Add To Cart', 'memberpress'); ?>
        </button>
      </div>
    </div>
    <?php endif; ?>

  </div>

</div>
</div>
