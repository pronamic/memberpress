<?php
defined('ABSPATH') || exit;

/**
 * Mini-cart dropdown partial.
 *
 * Lightweight preview of cart contents — product names, quantities, subtotal,
 * and a View Cart button. Shown on click of the cart icon in the header.
 *
 * Expected variables (passed via compact() from cart-icon.php):
 *
 *   @var MeprCartSession|null $session    Current cart session.
 *   @var int                  $item_count Number of items in the cart.
 *   @var string               $cart_url   URL of the cart page.
 *
 * @package memberpress
 */

$items    = $session ? MeprCartSessionService::get_items($session) : [];
$subtotal = $session ? MeprCartSessionService::subtotal($session) : 0.0;

// Show up to 5 items; display a "+N more" notice if there are additional items.
$show_items = array_slice($items, 0, 5, true);
$remaining  = count($items) - count($show_items);
?>
<?php if (empty($items)) : ?>
  <div class="mepr-cart-dropdown__empty">
    <p><?php esc_html_e('Your cart is empty.', 'memberpress'); ?></p>
  </div>
<?php else : ?>
  <div class="mepr-cart-dropdown__items">
    <?php foreach ($show_items as $pid => $item) : ?>
      <div class="mepr-cart-dropdown__item">
        <span class="mepr-cart-dropdown__name"><?php echo esc_html(get_the_title((int) $pid)); ?></span>
        <span class="mepr-cart-dropdown__qty">&times; <?php echo esc_html($item['qty'] ?? 1); ?></span>
      </div>
    <?php endforeach; ?>
    <?php if ($remaining > 0) : ?>
      <div class="mepr-cart-dropdown__more">
        <?php
        // Translators: %d: number of additional cart items not shown.
        printf(esc_html__('+ %d more item(s)', 'memberpress'), (int) $remaining);
        ?>
      </div>
    <?php endif; ?>
  </div>
  <div class="mepr-cart-dropdown__footer">
    <div class="mepr-cart-dropdown__subtotal">
      <span><?php esc_html_e('Subtotal:', 'memberpress'); ?></span>
      <span><?php echo esc_html(MeprAppHelper::format_currency($subtotal)); ?></span>
    </div>
    <a href="<?php echo esc_url($cart_url); ?>" class="mepr-btn mepr-btn--sm mepr-btn--primary">
      <?php esc_html_e('View Cart', 'memberpress'); ?>
    </a>
  </div>
<?php endif; ?>
