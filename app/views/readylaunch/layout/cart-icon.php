<?php
defined('ABSPATH') || exit;

/**
 * Mini-cart icon for the ReadyLaunch header.
 *
 * Simple link to the cart page with a badge showing item count.
 * Badge is green and hidden when cart is empty.
 *
 * Respects the `mepr_show_empty_cart_icon` filter (HOOK-02).
 */

$session    = MeprCartSessionService::current_session();
$item_count = $session ? MeprCartSessionService::item_count($session) : 0;
$cart_url   = MeprOptions::fetch()->cart_page_url();

$show_empty_icon = (bool) MeprHooks::apply_filters('mepr_show_empty_cart_icon', true);

// Accessible name includes count; data-* templates let JS keep aria-label in sync with the badge.
$cart_label_empty = __('Shopping cart', 'memberpress');
// Translators: %d: number of items in the shopping cart.
$cart_label_one   = __('Shopping cart, %d item', 'memberpress');
// Translators: %d: number of items in the shopping cart.
$cart_label_many  = __('Shopping cart, %d items', 'memberpress');
if ($item_count > 0) {
    // Translators: %d: cart item count.
    $cart_aria_label = sprintf(_n('Shopping cart, %d item', 'Shopping cart, %d items', $item_count, 'memberpress'), $item_count);
} else {
    $cart_aria_label = $cart_label_empty;
}

if ($item_count === 0 && !$show_empty_icon) {
    echo '<div class="mepr-cart-icon-wrap" id="mepr-cart-icon-wrapper" style="display:none;"></div>';
    return;
}
?>
<div class="mepr-cart-icon-wrap" id="mepr-cart-icon-wrapper">
  <a href="<?php echo esc_url($cart_url); ?>" class="mepr-cart-icon-link" id="mepr-cart-icon-link"
     aria-label="<?php echo esc_attr($cart_aria_label); ?>"
     data-label-empty="<?php echo esc_attr($cart_label_empty); ?>"
     data-label-one="<?php echo esc_attr($cart_label_one); ?>"
     data-label-many="<?php echo esc_attr($cart_label_many); ?>">
    <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
      <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
    </svg>
    <?php if ($item_count > 0) : ?>
      <span class="mepr-cart-badge" id="mepr-cart-badge" aria-hidden="true"><?php echo esc_html($item_count); ?></span>
    <?php else : ?>
      <span class="mepr-cart-badge" id="mepr-cart-badge" aria-hidden="true" style="display:none;">0</span>
    <?php endif; ?>
  </a>
</div>
