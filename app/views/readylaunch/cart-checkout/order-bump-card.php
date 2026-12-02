<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Single order bump card partial.
 *
 * Displays a checkable card for an optional (or mandatory) order bump product.
 *
 * @var MeprProduct $bump_product  The order bump product object.
 * @var bool        $is_mandatory  Whether this bump is mandatory (pre-checked, non-removable).
 * @var bool        $is_checked    Whether the checkbox should be pre-checked.
 */

$bump_id    = (int) $bump_product->ID;
$bump_price = (float) get_post_meta($bump_id, MeprProduct::$price_str, true);
$bump_name  = get_the_title($bump_id);

?>
<div class="mepr-order-bump-card <?php echo $is_mandatory ? 'mepr-order-bump-card--mandatory' : ''; ?>"
     data-bump-id="<?php echo esc_attr($bump_id); ?>">
  <label class="mepr-order-bump-card__label">
    <input type="checkbox"
           class="mepr-order-bump-card__checkbox"
           name="order_bumps[]"
           value="<?php echo esc_attr($bump_id); ?>"
           <?php checked($is_checked); ?>
           <?php if ($is_mandatory) :
                ?>disabled="disabled"<?php
           endif; ?>
    />
    <span class="mepr-order-bump-card__name"><?php echo esc_html($bump_name); ?></span>
    <?php if ($is_mandatory) : ?>
      <span class="mepr-order-bump-card__badge mepr-order-bump-card__badge--included">
        <?php esc_html_e('Included', 'memberpress'); ?>
      </span>
    <?php endif; ?>
    <span class="mepr-order-bump-card__price">
      +$<?php echo esc_html(number_format($bump_price, 2)); ?>
    </span>
  </label>
</div>
