<?php
if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}
$member_login = MeprAppCtrl::get_param('member', null) !== null ? __('for', 'memberpress') . ' ' . MeprAppCtrl::get_param('member') : '';
?>

<div class="wrap">
  <h1 class="wp-heading-inline"><?php esc_html_e('Subscriptions', 'memberpress'); ?> <?php echo esc_html($member_login); ?></h1>
  <a href="<?php echo esc_url(admin_url('admin.php?page=memberpress-' . ($sub_table->lifetime ? 'lifetimes' : 'subscriptions') . '&action=new')); ?>" class="page-title-action"><?php esc_html_e('Add New', 'memberpress'); ?></a>
  <hr class="wp-header-end">
  <?php $sub_table->display(); ?>
</div>
