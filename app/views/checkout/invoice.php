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
        <th class="mp-currency-cell"><?php echo esc_html_x('Amount', 'ui', 'memberpress'); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($invoice['items'] as $item) : ?>
        <tr>
          <td style="width: auto !important;"><?php echo esc_html($item['description']); ?></td>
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
          <td class="mp-currency-cell">
            <?php if ('0' !== $invoice['coupon']['amount']) : ?>
                <?php echo esc_html(MeprAppHelper::format_currency(MeprCouponsHelper::format_coupon_amount($invoice['coupon']['amount']), true, false)); ?>
            <?php else : ?>
              &nbsp;
            <?php endif; ?>
          </td>
        </tr>
      <?php endif; ?>
    </tbody>
    <tfoot>
      <?php
        // Support both new tax_items array format and legacy single-tax format.
        $tax_items_display = [];
        if (!empty($invoice['tax_items']) && is_array($invoice['tax_items'])) {
            $tax_items_display = $invoice['tax_items'];
        } elseif (
            !empty($invoice['tax']) &&
            is_array($invoice['tax']) &&
            ( (isset($invoice['tax']['amount']) && $invoice['tax']['amount'] > 0) ||
            (isset($invoice['tax']['percent']) && $invoice['tax']['percent'] > 0) )
        ) {
            // Legacy fallback: convert single tax object to tax_items format.
            $tax_items_display = [
                [
                    'amount'     => $invoice['tax']['amount'],
                    'percent'    => $invoice['tax']['percent'],
                    'type'       => $invoice['tax']['type'] ?? '',
                    'post_title' => '',
                ],
            ];
        }
        ?>
      <?php if (!empty($tax_items_display)) : ?>
        <tr>
            <?php if ($show_quantity) : ?>
            <th>&nbsp;</th>
            <?php endif; ?>
          <th><?php echo esc_html_x('Sub-Total', 'ui', 'memberpress'); ?></th>
          <th class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency($subtotal, true, false)); ?></th>
        </tr>
            <?php foreach ($tax_items_display as $tax_item) : ?>
                <?php if ($tax_item['amount'] > 0 || $tax_item['percent'] > 0 || ($tax_item['type'] ?? '') === 'Reverse Charge') : ?>
        <tr class="<?php echo ($tax_item['type'] === 'Reverse Charge') ? 'mepr-reverse-charge' : ''; ?>">
                    <?php if ($show_quantity) : ?>
            <th>&nbsp;</th>
                    <?php endif; ?>
          <th class="mepr-tax-invoice">
                    <?php echo esc_html(MeprUtils::format_tax_percent_for_display($tax_item['percent']) . '% ' . $tax_item['type']); ?>
                    <?php if (!empty($tax_item['post_title'])) : ?>
            <br /><small><?php echo esc_html($tax_item['post_title']); ?></small>
                    <?php endif; ?>
          </th>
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
