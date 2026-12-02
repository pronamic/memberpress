<?php

/**
 * Cart page template — full-width table layout.
 *
 * Variables available:
 *   $session        (MeprCartSession|null)
 *   $items          (array)  — cart items keyed by product_id
 *   $products       (array)  — MeprProduct objects keyed by product_id
 *   $subtotal       (float)
 *   $shipping_total (float)
 *   $tax_total      (float)
 *   $grand_total    (float)
 *   $shop_url       (string)
 *   $checkout_url   (string)
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}
?>

<div class="mepr-cart-wrap" id="mepr-cart-wrap">
  <div class="mepr-cart-header">
    <h1 class="mepr-cart-title"><?php esc_html_e('Cart', 'memberpress'); ?></h1>
    <?php if (!empty($items)) : ?>
    <a href="<?php echo esc_url($shop_url); ?>" class="mepr-cart-continue-shopping">
      <svg class="mepr-cart-continue-shopping__icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" x2="5" y1="12" y2="12"/><path d="M12 19l-7-7 7-7"/></svg>
        <?php esc_html_e('Continue Shopping', 'memberpress'); ?>
    </a>
    <?php endif; ?>
  </div>

  <?php if (empty($items)) : ?>
        <?php MeprView::render('/readylaunch/cart/empty', compact('shop_url')); ?>
  <?php else : ?>
    <!-- Cart items card -->
      <?php $mepr_item_count = MeprCartSessionService::item_count($session); ?>
    <div class="mepr-cart-table" id="mepr-cart-table">
      <div class="mepr-cart-items__head">
        <svg class="mepr-cart-items__icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
        <h2 class="mepr-cart-items__title"><?php esc_html_e('Shopping Cart', 'memberpress'); ?> (<span class="mepr-js-item-count"><?php
          // Translators: %d: cart item count.
          printf(esc_html(_n('%d item', '%d items', $mepr_item_count, 'memberpress')), (int) $mepr_item_count);
        ?></span>)</h2>
      </div>

      <?php // Column labels kept for assistive tech; hidden in the card layout. ?>
      <div class="mepr-cart-colheads mepr-cart-sr-only">
        <span class="mepr-cart-th--product"><?php esc_html_e('PRODUCT', 'memberpress'); ?></span>
        <span class="mepr-cart-th--price"><?php esc_html_e('PRICE', 'memberpress'); ?></span>
        <span class="mepr-cart-th--qty"><?php esc_html_e('QUANTITY', 'memberpress'); ?></span>
        <span class="mepr-cart-th--total"><?php esc_html_e('TOTAL', 'memberpress'); ?></span>
        <span class="mepr-cart-th--remove"></span>
      </div>

      <div class="mepr-cart-items__list">
        <?php
        // Per-line reasons (already subscribed / who-can-purchase). Any blocked line disables checkout.
        $unpurchasable_by_id = MeprCartSessionService::unpurchasable_messages_by_product_id($items, $session);
        $has_unavailable     = !empty($unpurchasable_by_id);
        foreach ($items as $product_id => $item) :
            $product = $products[ $product_id ] ?? null;
            if (!$product) {
                continue;
            }
            $today_price           = MeprCartCheckoutService::line_unit_price(
                $product,
                MeprCurrencyService::get_active_currency()
            );
            $line_total            = $today_price * $item['qty'];
            $is_unavailable        = !$product->is_available();
            $unpurchasable_message = $unpurchasable_by_id[(int) $product_id] ?? '';
            if ($is_unavailable) {
                $has_unavailable = true;
            }
            MeprView::render(
                '/readylaunch/cart/line-item',
                compact('product', 'item', 'product_id', 'line_total', 'is_unavailable', 'unpurchasable_message')
            );
        endforeach;
        ?>
      </div>
    </div>

      <?php // Coupon entry is handled on the checkout page, not the cart. ?>

    <!-- Right column: Order Summary + trust badges (one grid cell so tall carts don't stretch the gap) -->
    <div class="mepr-cart-sidebar">
      <?php
        $taxes_enabled = (bool) get_option('mepr_calculate_taxes');
        $item_count    = $mepr_item_count;
        MeprView::render('/readylaunch/cart/totals', compact('subtotal', 'tax_total', 'shipping_total', 'grand_total', 'checkout_url', 'shop_url', 'has_unavailable', 'taxes_enabled', 'item_count'));
        ?>

      <div class="mepr-cart-reassurance">
        <div class="mepr-cart-reassurance__row">
          <svg class="mepr-cart-reassurance__icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/></svg>
          <div class="mepr-cart-reassurance__text">
            <span class="mepr-cart-reassurance__title"><?php esc_html_e('Instant Access', 'memberpress'); ?></span>
            <span class="mepr-cart-reassurance__desc"><?php esc_html_e('Products activate immediately after checkout', 'memberpress'); ?></span>
          </div>
        </div>
        <div class="mepr-cart-reassurance__row">
          <svg class="mepr-cart-reassurance__icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
          <div class="mepr-cart-reassurance__text">
            <span class="mepr-cart-reassurance__title"><?php esc_html_e('Secure Checkout', 'memberpress'); ?></span>
            <span class="mepr-cart-reassurance__desc"><?php esc_html_e('SSL encrypted &amp; PCI compliant payment', 'memberpress'); ?></span>
          </div>
        </div>
      </div>
    </div>

  <?php endif; ?>
</div>

<!-- Toast container for undo notifications -->
<div class="mepr-toast-container" id="mepr-toast-container"></div>
