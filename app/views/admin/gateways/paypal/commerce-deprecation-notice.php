<?php if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
} ?>
<div class="notice notice-warning is-dismissible mepr-paypal-commerce-deprecation-notice">
  <p>
    <?php
    printf(
        // Translators: %1$s: open b tag, %2$s: payment method name, %3$s: close b tag, %4$s: open settings link tag, %5$s: open docs link tag, %6$s: close link tag.
        esc_html__('%1$sYour payment method "%2$s" uses PayPal Commerce Platform, which is deprecated.%3$s Please set up PayPal Complete Payments for new signups in %4$sSettings → Payments%6$s. Do not delete or disconnect "%2$s" while existing subscriptions still bill through it, or MemberPress will stop recording those payments. %5$sLearn how to migrate%6$s.', 'memberpress'),
        '<b>',
        esc_html($label),
        '</b>',
        '<a href="' . esc_url(admin_url('admin.php?page=memberpress-options#mepr-integration')) . '">',
        '<a href="' . esc_url(MeprUtils::get_link_url('docs_paypal_commerce_migration') ?: MeprUtils::get_link_url('docs')) . '" target="_blank" rel="noopener noreferrer">',
        '</a>'
    );
    ?>
  </p>
</div>
