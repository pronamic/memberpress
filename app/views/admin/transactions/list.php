<?php
if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$member          = in_array(MeprAppCtrl::get_param('search-field'), ['user', 'email'], true) ? MeprAppCtrl::get_param('search') : '';
$member_str      = !empty($member) ? __('for', 'memberpress') . ' ' . rawurldecode($member) : '';
$subscription_id = intval(MeprAppCtrl::get_param('subscription'));

$add_new_txn_url = admin_url('admin.php?page=memberpress-trans&action=new&user=' . urlencode($member));
if ($subscription_id > 0) {
    $add_new_txn_url .= '&subscription=' . $subscription_id;
}
?>
<div class="wrap">
  <h1 class="wp-heading-inline"><?php esc_html_e('Transactions', 'memberpress'); ?> <?php echo esc_html($member_str); ?></h1>
  <a href="<?php echo esc_url($add_new_txn_url); ?>" class="page-title-action"><?php esc_html_e('Add New', 'memberpress'); ?></a>
  <hr class="wp-header-end">
  <input type="hidden" name="mepr-update-transactions" value="Y" />

    <?php MeprHooks::do_action('mepr_admin_transactions_list_header'); ?>

    <?php $list_table->display(); ?>
</div>
