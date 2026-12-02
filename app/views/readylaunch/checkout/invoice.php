<?php if (! defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

  $mepr_coupon_code = $coupon && isset($coupon->ID) ? $coupon->post_title : '';

if ($mepr_coupon_code || ( is_object($tmpsub) && $tmpsub->prorated_trial )) {
    unset($sub_price_str);
}
?>

<div class="mp_wrapper mp_invoice">
  <?php if (isset($sub_price_str)) : ?>
  <div class="mp_price_str">
    <strong><?php echo esc_html_x('Terms:', 'ui', 'memberpress'); ?></strong> <?php echo esc_html($sub_price_str); ?>
  </div>
  <div class="mp-spacer">&nbsp;</div>
  <?php endif; ?>
  <div class="mp-table">

    <ul class="mp-cart-body">
      <?php foreach ($invoice['items'] as $item) : ?>
      <li class="mp-cart-item">
        <div class="mp-cart-item-image">
          <img src="<?php echo esc_url(MEPR_IMAGES_URL . '/checkout/product.png'); ?>" alt="" role="presentation" />
        </div>
        <div class="mp-cart-item-details">
          <p><?php echo esc_html(str_replace(MeprProductsHelper::renewal_str($prd), '', $item['description'])); ?></p>
            <?php if (($prd->register_price_action !== 'hidden') && MeprHooks::apply_filters('mepr_checkout_show_terms', true, $prd)) : ?>
                <?php if (isset($txn, $sub) && !$txn->is_one_time_payment() && $sub instanceof MeprSubscription && $sub->id > 0) : ?>
            <p class="desc"><?php echo esc_html(MeprAppHelper::format_price_string($sub, $sub->price, true, $mepr_coupon_code)); ?></p>
                <?php elseif (isset($txn) && $txn->id > 0 && $txn->txn_type !== 'sub_account') : ?>
            <p class="desc"><?php echo esc_html(MeprAppHelper::format_price_string($txn, $txn->amount)); ?></p>
                <?php elseif (!(isset($txn) && $txn->txn_type === 'sub_account')) : ?>
            <p class="desc">
                    <?php
                    MeprProductsHelper::display_invoice(
                        $prd,
                        $mepr_coupon_code,
                        false,
                        $txn ?? null,
                        isset($sub) && $sub instanceof MeprSubscription ? $sub : null
                    );
                    ?>
            </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
            <?php if ($show_quantity) : ?>
        <div class="mp-cart-item-quantity"><?php echo esc_html($item['quantity']); ?></div>
            <?php endif; ?>
        <div class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency($item['amount'], true, false)); ?></div>
      </li>
      <?php endforeach; ?>
      <?php // Renders only when the coupons module populated the row. mepr:coupon-surface. ?>
      <?php if (! empty($invoice['coupon']) && (int) $invoice['coupon']['id'] !== 0) : ?>
      <li class="mp-cart-coupon">
        <div class="mp-cart-coupon-desc">
            <?php echo esc_html($invoice['coupon']['desc']); ?>
        </div>
        <div class="mp-currency-cell">
            <?php if ('0' !== $invoice['coupon']['amount']) : ?>
                <?php echo esc_html(MeprAppHelper::format_currency(MeprCouponsHelper::format_coupon_amount($invoice['coupon']['amount']), true, false)); ?>
            <?php else : ?>
            &nbsp;
            <?php endif; ?>
        </div>
      </li>
      <?php endif; ?>
    </ul>
    <div class="mp-cart-footer">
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
      <div class="mp-cart-subtotal">
        <div class="bb"><?php echo esc_html_x('Sub-Total', 'ui', 'memberpress'); ?></div>
        <div class="mp-currency-cell bb"><?php echo esc_html(MeprAppHelper::format_currency($subtotal, true, false)); ?></div>
      </div>
            <?php foreach ($tax_items_display as $tax_item) : ?>
                <?php if ($tax_item['amount'] > 0 || $tax_item['percent'] > 0 || ($tax_item['type'] ?? '') === 'Reverse Charge') : ?>
      <div class="<?php echo ($tax_item['type'] === 'Reverse Charge') ? 'mepr-reverse-charge' : ''; ?>">
        <div class="mepr-tax-invoice">
                    <?php echo esc_html(MeprUtils::format_tax_percent_for_display($tax_item['percent']) . '% ' . $tax_item['type']); ?>
                    <?php if (!empty($tax_item['post_title'])) : ?>
          <br><small><?php echo esc_html($tax_item['post_title']); ?></small>
                    <?php endif; ?>
        </div>
        <div class="mp-currency-cell"><?php echo esc_html(MeprAppHelper::format_currency($tax_item['amount'], true, false)); ?></div>
      </div>
                <?php endif; ?>
            <?php endforeach; ?>
      <?php endif; ?>
      <div>
        <div class="bt"><?php echo esc_html_x('Total', 'ui', 'memberpress'); ?></div>
        <div class="mp-currency-cell bt total_cell"><?php echo esc_html(MeprAppHelper::format_currency($total, true, false)); ?></div>
      </div>
    </div>
  </div>
</div>
