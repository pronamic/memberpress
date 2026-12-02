<?php if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
} ?>
<div class="mp_wrapper mp_invoice">
  <?php if (isset($sub_price_str) && MeprHooks::apply_filters('mepr_invoice_show_terms', true)) : ?>
  <div class="mp_price_str">
    <strong><?php echo esc_html_x('Terms:', 'ui', 'memberpress'); ?></strong> <?php echo esc_html($sub_price_str); ?>
  </div>
  <div class="mp-spacer">&nbsp;</div>
  <?php endif; ?>
  <table class="mp-table">
    <thead>
      <tr>
        <th><?php echo esc_html_x('Description', 'ui', 'memberpress'); ?></th>
        <?php if ($show_quantity) : ?>
          <th><?php echo esc_html_x('Quantity', 'ui', 'memberpress'); ?></th>
        <?php endif; ?>
        <th><?php echo esc_html_x('Amount', 'ui', 'memberpress'); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($invoice['items'] as $item) : ?>
        <tr>
          <td>
            <?php
                echo wp_kses(
                    $item['description'],
                    [
                        'br'    => [],
                        'small' => [],
                    ]
                );
            ?>
          </td>
            <?php if ($show_quantity) : ?>
            <td><?php echo esc_html($item['quantity']); ?></td>
            <?php endif; ?>
          <td class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency($item['amount'], true, false)); ?></td>
        </tr>
      <?php endforeach; ?>
      <?php // Renders only when the coupons module populated the row. mepr:coupon-surface. ?>
      <?php if (!empty($invoice['coupon']) && (int) $invoice['coupon']['id'] !== 0) : ?>
        <tr>
          <td><?php echo esc_html($invoice['coupon']['desc']); ?></td>
            <?php if ($show_quantity) : ?>
            <td>&nbsp;</td>
            <?php endif; ?>
          <td class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency(MeprCouponsHelper::format_coupon_amount($invoice['coupon']['amount']), true, false)); ?></td>
        </tr>
      <?php endif; ?>
    </tbody>
    <tfoot>
      <?php if (is_array($invoice['tax_items']) && count($invoice['tax_items'])) : ?>
        <tr>
            <?php if ($show_quantity) : ?>
            <th>&nbsp;</th>
            <?php endif; ?>
          <th><?php echo esc_html_x('Sub-Total', 'ui', 'memberpress'); ?></th>
          <th class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency($subtotal, true, false)); ?></th>
        </tr>
            <?php foreach ($invoice['tax_items'] as $tax_item) : ?>
                <?php if ($tax_item['amount'] > 0 || $tax_item['percent'] > 0) : ?>
            <tr>
                    <?php if ($show_quantity) : ?>
                <th>&nbsp;</th>
                    <?php endif; ?>
              <th class="mepr-tax-invoice"><?php echo esc_html(MeprUtils::format_tax_percent_for_display($tax_item['percent']) . '% ' . $tax_item['type']); ?> <br /><small><?php echo esc_html($tax_item['post_title']); ?></small></th>
              <th class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency($tax_item['amount'], true, false)); ?></th>
            </tr>
                <?php endif; ?>
            <?php endforeach; ?>
      <?php endif; ?>
      <tr>
        <?php if ($show_quantity) : ?>
          <th>&nbsp;</th>
        <?php endif; ?>
        <th><?php echo esc_html_x('Total', 'ui', 'memberpress'); ?></th>
        <th class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency($total, true, false)); ?></th>
      </tr>
    </tfoot>
  </table>
</div>
