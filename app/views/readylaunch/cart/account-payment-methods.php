<?php

/**
 * ReadyLaunch — Customer account payment methods tab.
 *
 * Variables available:
 *   $methods   (MeprSavedPaymentMethod[]) — saved payment method objects for this user
 *   $user_id   (int)                      — current user ID
 *   $nonce     (string)                   — nonce for AJAX calls
 */

defined('ABSPATH') || exit;
?>

<div class="mepr-payment-methods-wrap">
  <h2 class="mepr-payment-methods-title"><?php esc_html_e('Payment Methods', 'memberpress'); ?></h2>

  <div class="mepr-pm-notice" style="display:none;"></div>

  <?php if (empty($methods)) : ?>
    <div class="mepr-orders-empty">
      <p><?php esc_html_e('No saved payment methods.', 'memberpress'); ?></p>
      <p><?php esc_html_e('Payment methods are saved automatically when you make a purchase.', 'memberpress'); ?></p>
    </div>

  <?php else : ?>
    <table class="mepr-orders-table mepr-pm-table">
      <thead>
        <tr>
          <th><?php esc_html_e('Card', 'memberpress'); ?></th>
          <th><?php esc_html_e('Expires', 'memberpress'); ?></th>
          <th><?php esc_html_e('Status', 'memberpress'); ?></th>
          <th></th>
        </tr>
      </thead>
      <tbody id="mepr-pm-list">
        <?php foreach ($methods as $method) : ?>
          <tr class="mepr-pm-row" data-method-id="<?php echo esc_attr($method->id); ?>">
            <td data-label="<?php esc_attr_e('Card', 'memberpress'); ?>">
              <span class="mepr-pm-brand"><?php echo esc_html(ucfirst((string) $method->brand)); ?></span>
              &bull;&bull;&bull;&bull; <?php echo esc_html((string) $method->last4); ?>
            </td>
            <td data-label="<?php esc_attr_e('Expires', 'memberpress'); ?>">
              <?php
                $exp_month = str_pad((string) intval($method->exp_month), 2, '0', STR_PAD_LEFT);
                $exp_year  = substr((string) intval($method->exp_year), -2);
                echo esc_html($exp_month . '/' . $exp_year);
                ?>
            </td>
            <td data-label="<?php esc_attr_e('Status', 'memberpress'); ?>">
              <?php if ((int) $method->is_default) : ?>
                <span class="mepr-pm-default-badge"><?php esc_html_e('Default', 'memberpress'); ?></span>
              <?php endif; ?>
            </td>
            <td class="mepr-orders-td--actions mepr-pm-actions">
              <?php if (!(int) $method->is_default) : ?>
                <button type="button"
                        class="mepr-pm-set-default-btn mepr-orders-view-link"
                        data-method-id="<?php echo esc_attr($method->id); ?>"
                        data-nonce="<?php echo esc_attr($nonce); ?>">
                    <?php esc_html_e('Set Default', 'memberpress'); ?>
                </button>
              <?php endif; ?>
              <?php
                $pm_label = trim(
                    sprintf(
                        // Translators: 1: card brand, 2: last 4 digits.
                        __('%1$s ending in %2$s', 'memberpress'),
                        ucfirst((string) $method->brand),
                        (string) $method->last4
                    )
                );
                ?>
              <button type="button"
                      class="mepr-pm-delete-btn"
                      data-method-id="<?php echo esc_attr($method->id); ?>"
                      data-nonce="<?php echo esc_attr($nonce); ?>"
                      data-label="<?php echo esc_attr($pm_label); ?>">
                <?php esc_html_e('Delete', 'memberpress'); ?>
              </button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

  <?php endif; ?>
</div>
