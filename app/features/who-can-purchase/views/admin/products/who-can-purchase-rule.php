<?php
/**
 * View admin/products/who-can-purchase-rule: one rule of the rules list.
 *
 * The membership choices show only for a Members rule.
 *
 * @var object|null   $who          The rule, or null for a new one.
 * @var MeprProduct   $product      The membership being edited.
 * @var MeprProduct[] $products     Every membership, for the rule's membership choices.
 * @var string[]      $user_types   The rule types' labels, keyed by rule type.
 * @var string[]      $current_only The membership choices that apply only to a current subscription.
 */

defined('ABSPATH') || exit;

$user_type      = $who->user_type ?? null;
$purchase_type  = $who->purchase_type ?? null;
$chosen_product = $who->product_id ?? null;

$purchase_types = [
    'have' => __('who currently have', 'memberpress'),
    'had'  => __('who had', 'memberpress'),
];
$choices        = [
    'nothing'                   => __('no active products', 'memberpress'),
    'anything'                  => __('any product', 'memberpress'),
    'subscribed-before'         => __('subscribed to this product before', 'memberpress'),
    'not-subscribed-before'     => __('NOT subscribed to this product before', 'memberpress'),
    'not-subscribed-any-before' => __('NOT subscribed to any product before', 'memberpress'),
];

foreach ($products as $p) {
    if ((int) $p->ID !== (int) $product->ID) {
        $choices[$p->ID] = $p->post_title;
    }
}
?>
<li>
  <select
    name="<?php echo esc_attr(MeprProduct::$who_can_purchase_str); ?>-user_type[]"
    class="user_types_dropdown"
    aria-label="<?php esc_attr_e('Who the rule applies to', 'memberpress'); ?>"
  >
    <?php foreach ($user_types as $value => $label) : ?>
      <option value="<?php echo esc_attr($value); ?>" <?php selected($user_type, $value); ?>>
        <?php echo esc_html($label); ?>
      </option>
    <?php endforeach; ?>
  </select>
  <span class="mepr-who-memberships<?php echo $user_type === 'members' ? '' : ' mepr-hidden'; ?>">
    <select
      name="<?php echo esc_attr(MeprProduct::$have_or_had_str); ?>-type[]"
      class="purchase_type_dropdown"
      aria-label="<?php esc_attr_e('Current or past members', 'memberpress'); ?>"
    >
      <?php foreach ($purchase_types as $value => $label) : ?>
        <option value="<?php echo esc_attr($value); ?>" <?php selected($purchase_type, $value); ?>>
            <?php echo esc_html($label); ?>
        </option>
      <?php endforeach; ?>
    </select>
    <select
      name="<?php echo esc_attr(MeprProduct::$who_can_purchase_str); ?>-product_id[]"
      class="who_can_purchase_product"
      aria-label="<?php esc_attr_e('Membership', 'memberpress'); ?>"
      data-current-only="<?php echo esc_attr(implode(' ', $current_only)); ?>"
    >
      <?php foreach ($choices as $value => $label) : ?>
        <option value="<?php echo esc_attr($value); ?>" <?php selected($chosen_product, $value); ?>>
            <?php echo esc_html($label); ?>
        </option>
      <?php endforeach; ?>
      <?php MeprHooks::do_action('mepr_get_products_dropdown_options', $chosen_product, $product->ID, $products); ?>
    </select>
  </span>
  <span class="remove-span">
    <a href="#" class="remove-who-can-purchase-rule" title="<?php esc_attr_e('Remove Rule', 'memberpress'); ?>">
      <i class="mp-icon mp-icon-cancel-circled mp-16"></i>
    </a>
  </span>
</li>
