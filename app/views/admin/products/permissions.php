<?php if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
} ?>
<?php
/**
 * Product
 *
 * @var MeprProduct $product
 */
$group = $product->group();

if ($group !== false && $group instanceof MeprGroup && $group->is_upgrade_path) {
    $product_in_upgrade_path = true;
} else {
    $product_in_upgrade_path = false;
}

?>
<div class="product-options-panel">
  <?php if (!$product_in_upgrade_path) { ?>
  <div id="mepr-simultaneous-purchases" data-show-for-types="membership" style="margin-bottom: 1.5em;">
    <input type="checkbox" name="<?php echo esc_attr(MeprProduct::$simultaneous_subscriptions_str); ?>" id="<?php echo esc_attr(MeprProduct::$simultaneous_subscriptions_str); ?>" <?php checked($product->simultaneous_subscriptions); ?> />
    <label for="<?php echo esc_attr(MeprProduct::$simultaneous_subscriptions_str); ?>"><?php esc_html_e('Allow users to create multiple, active subscriptions to this membership product', 'memberpress'); ?></label>
  </div>
  <?php } ?>
  <?php MeprHooks::do_action('mepr_products_permissions_tab_before_cannot_purchase_message', $product); ?>
  <div id="cannot_purchase_message">
    <label><?php esc_html_e('No permissions message', 'memberpress'); ?></label>
    <?php wp_editor(stripslashes($product->cannot_purchase_message), 'meprcannotpurchasemessage'); ?>
  </div>

  <?php MeprHooks::do_action('mepr_products_permissions_tab', $product); ?>
</div>
