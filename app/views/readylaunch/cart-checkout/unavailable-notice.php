<?php

/**
 * Checkout blocked-items notice.
 *
 * Rendered in place of the full checkout form when one or more cart items
 * are unavailable (trashed/deleted). Unpurchasable items keep the checkout
 * form and show an inline alert instead.
 *
 * Variables available:
 *   $cart_url (string) — URL of the cart page.
 *   $message  (string) — Optional primary message override.
 *   $sub      (string) — Optional secondary message override.
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$message = $message ?? __('One or more items in your cart are no longer available.', 'memberpress');
$sub     = $sub ?? __('Please return to your cart and remove them before proceeding.', 'memberpress');
?>
<div class="mepr-checkout-unavailable-wrap">
  <div class="mepr-alert mepr-alert--error mepr-cart-unavailable-notice" role="alert">
    <p class="mepr-cart-unavailable-notice__message"><?php echo esc_html($message); ?></p>
    <p class="mepr-cart-unavailable-notice__sub"><?php echo esc_html($sub); ?></p>
    <a href="<?php echo esc_url($cart_url); ?>" class="mepr-btn mepr-btn--secondary mepr-cart-unavailable-notice__cta">
      <?php esc_html_e('Go to Cart', 'memberpress'); ?>
    </a>
  </div>
</div>
