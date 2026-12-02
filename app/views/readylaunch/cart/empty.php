<?php

/**
 * Empty cart state template.
 *
 * Variables available:
 *   $shop_url (string) — URL of the shop page
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}
?>

<div class="mepr-cart-empty">
  <div class="mepr-cart-empty__icon">
    <svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false">
      <circle cx="9" cy="21" r="1"/>
      <circle cx="20" cy="21" r="1"/>
      <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
    </svg>
  </div>
  <h2 class="mepr-cart-empty__title"><?php esc_html_e('Your cart is empty', 'memberpress'); ?></h2>
  <p class="mepr-cart-empty__text"><?php esc_html_e("Looks like you haven't added any products yet.", 'memberpress'); ?></p>
  <a href="<?php echo esc_url($shop_url); ?>" class="mepr-btn mepr-btn--primary">
    <?php esc_html_e('Browse Products', 'memberpress'); ?>
  </a>
</div>
