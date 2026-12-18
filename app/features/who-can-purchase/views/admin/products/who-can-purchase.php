<?php
/**
 * View admin/products/who-can-purchase: the rules list in a membership's Permissions panel.
 *
 * @var MeprProduct        $product  The membership being edited.
 * @var array<object|null> $rules    The membership's rules in order, or one null for a new rule.
 * @var MeprProduct[]      $products Every membership, for each rule's membership choices.
 */

defined('ABSPATH') || exit;
?>
<div id="mepr-who-can-purchase">
  <input type="hidden" name="mepr_present[who_can_purchase]" value="1" />
  <label><?php esc_html_e('Who can purchase this Product', 'memberpress'); ?></label>
  <ol id="who-can-purchase-list" class="mepr-sortable">
    <?php foreach ($rules as $who) : ?>
        <?php MeprWhoCanPurchaseCtrl::display_rule_row($who, $product, $products); ?>
    <?php endforeach; ?>
  </ol>
  <a href="#" class="add-new-who" title="<?php esc_attr_e('Add Rule', 'memberpress'); ?>">
    <i class="mp-icon mp-icon-plus-circled mp-24"></i>
  </a>
  <template id="mepr-who-can-purchase-template">
    <?php MeprWhoCanPurchaseCtrl::display_rule_row(null, $product, $products); ?>
  </template>
</div>
