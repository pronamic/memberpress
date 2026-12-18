<?php
/**
 * View admin/products/payment-methods: the Customize Payment Methods section of a membership's Registration panel.
 *
 * @var MeprProduct $product      The membership being edited.
 * @var string[]    $labels       The active payment methods' labels, keyed by id.
 * @var string[]    $active_ids   The chosen payment method ids, in checkout order.
 * @var string[]    $inactive_ids The other active payment method ids.
 */

defined('ABSPATH') || exit;
?>
<div
  id="mepr-product-payment-methods-wrap"
  class="mepr-product-adv-item"
  data-show-for-types="membership"
  data-standalone-registration-only
>
  <input type="hidden" name="mepr_present[per_membership_payment_methods]" value="1" />
  <input
    type="checkbox"
    name="<?php echo esc_attr(MeprProduct::$customize_payment_methods_str); ?>"
    id="<?php echo esc_attr(MeprProduct::$customize_payment_methods_str); ?>"
    <?php checked($product->customize_payment_methods); ?>
  />
  <label for="<?php echo esc_attr(MeprProduct::$customize_payment_methods_str); ?>">
    <?php esc_html_e('Customize Payment Methods', 'memberpress'); ?>
  </label>
  <?php
    MeprAppHelper::info_tooltip(
        'mepr-product-customize-payment-methods',
        __('Customize Payment Methods', 'memberpress'),
        __('Enabling this option will reveal a drag and drop list of the available payment methods. You can use this to re-order or even hide payment methods from the dropdown on this membership product registration page.', 'memberpress')
    );
    ?>
  <div id="mepr-product-payment-methods" class="mepr-options-pane mepr_hidden">
    <h4><?php esc_html_e('Active Payment Methods', 'memberpress'); ?></h4>
    <?php if (empty($labels)) : ?>
      <div>
        <?php esc_html_e('No Payment Methods were found. Please go to the options page to configure some.', 'memberpress'); ?>
      </div>
    <?php else : ?>
      <ul id="mepr-product-active-payment-methods" class="mepr-sortable">
        <?php foreach ($active_ids as $method_id) : ?>
          <li>
            <label>
              <input type="checkbox" data-id="<?php echo esc_attr($method_id); ?>" checked="checked" />
              <?php echo esc_html($labels[$method_id]); ?>
            </label>
          </li>
        <?php endforeach; ?>
      </ul>

      <h4 id="mepr-product-inactive-payment-methods-title" class="mepr_hidden">
        <?php esc_html_e('Inactive Payment Methods', 'memberpress'); ?>
      </h4>
      <ul id="mepr-product-inactive-payment-methods" class="mepr_hidden">
        <?php foreach ($inactive_ids as $method_id) : ?>
          <li>
            <label>
              <input type="checkbox" data-id="<?php echo esc_attr($method_id); ?>" />
              <?php echo esc_html($labels[$method_id]); ?>
            </label>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <input
      type="hidden"
      name="mepr-product-payment-methods-json"
      id="mepr-product-payment-methods-json"
      value="<?php echo esc_attr(wp_json_encode($active_ids)); ?>"
    />
  </div>
</div>
