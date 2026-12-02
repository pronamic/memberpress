<?php

/**
 * ReadyLaunch — Customer account orders list.
 *
 * Variables available:
 *   $orders      (array)   — row objects from mepr_orders table (order_type='cart')
 *   $curr_page   (int)     — current page number
 *   $prev_page   (int|false)
 *   $next_page   (int|false)
 *   $total_pages (int)     — total number of pages
 *   $account_url (string)  — base account page URL
 *   $delim       (string)  — '?' or '&' delimiter
 *   $shop_url    (string)  — shop page URL
 */

defined('ABSPATH') || exit;
?>

<div class="mepr-orders-wrap">
  <h2 class="mepr-orders-title"><?php esc_html_e('Order History', 'memberpress'); ?></h2>

  <?php if (empty($orders)) : ?>
    <div class="mepr-orders-empty">
      <p><?php esc_html_e('You haven\'t placed any orders yet.', 'memberpress'); ?></p>
        <?php if (!empty($shop_url)) : ?>
        <p><a href="<?php echo esc_url($shop_url); ?>"><?php esc_html_e('Browse our shop', 'memberpress'); ?></a></p>
        <?php endif; ?>
    </div>

  <?php else : ?>
    <div class="mepr-orders-table-wrap">
      <table class="mepr-orders-table">
        <thead>
          <tr>
            <th><?php esc_html_e('Order #', 'memberpress'); ?></th>
            <th><?php esc_html_e('Date', 'memberpress'); ?></th>
            <th><?php esc_html_e('Items', 'memberpress'); ?></th>
            <th><?php esc_html_e('Total', 'memberpress'); ?></th>
            <th><?php esc_html_e('Status', 'memberpress'); ?></th>
            <th><?php esc_html_e('Action', 'memberpress'); ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orders as $row) : ?>
                <?php
                // Same rows the order detail lists, so a subscription's confirmation is not counted twice.
                $item_count   = count(MeprTransaction::get_all_by_order_id_for_display($row->id));
                $order_url    = $account_url . $delim . 'action=orders&order_id=' . $row->id;
                $status_class = 'mepr-order-status mepr-order-status-' . esc_attr($row->status);
                $status_label = MeprAppHelper::human_readable_status($row->status);
                // Order's own currency (column already on the row — no extra query).
                $row_currency = !empty($row->currency) ? $row->currency : MeprCurrencyService::get_active_currency();
                ?>
            <tr>
              <td class="mepr-orders-td--num" data-label="<?php esc_attr_e('Order #', 'memberpress'); ?>">
                <?php echo esc_html($row->trans_num); ?>
              </td>
              <td class="mepr-orders-td--date" data-label="<?php esc_attr_e('Date', 'memberpress'); ?>">
                <?php echo esc_html(MeprAppHelper::format_date($row->created_at)); ?>
              </td>
              <td class="mepr-orders-td--items" data-label="<?php esc_attr_e('Items', 'memberpress'); ?>">
                <?php echo esc_html(number_format_i18n($item_count)); ?>
              </td>
              <td class="mepr-orders-td--total" data-label="<?php esc_attr_e('Total', 'memberpress'); ?>">
                <?php echo esc_html(MeprAppHelper::format_currency((float) $row->total, true, false, false, $row_currency)); ?>
              </td>
              <td data-label="<?php esc_attr_e('Status', 'memberpress'); ?>">
                <span class="<?php echo esc_attr($status_class); ?>"><?php echo esc_html($status_label); ?></span>
              </td>
              <td class="mepr-orders-td--actions" data-label="<?php esc_attr_e('Action', 'memberpress'); ?>">
                <a href="<?php echo esc_url($order_url); ?>" class="mepr-orders-view-link">
                  <?php
                    echo esc_html(
                        // Translators: trailing chevron is part of the Figma "View ›" action label.
                        __('View ›', 'memberpress')
                    );
                    ?>
                </a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

      <?php if ($total_pages > 1) : ?>
            <?php
            // Compact page window: first, near-current, last — with ellipsis gaps (Figma).
            $page_links = [];
            for ($p = 1; $p <= $total_pages; $p++) {
                if (
                    1 === $p
                    || $p === $total_pages
                    || abs($p - $curr_page) <= 1
                ) {
                    $page_links[] = $p;
                } elseif (end($page_links) !== '…') {
                    $page_links[] = '…';
                }
            }
            ?>
      <nav class="mepr-orders-pagination" aria-label="<?php esc_attr_e('Order history pagination', 'memberpress'); ?>">
            <?php if ($prev_page) : ?>
          <a class="mepr-orders-page-btn mepr-orders-page-btn--nav" href="<?php echo esc_url($account_url . $delim . 'action=orders&currpage=' . $prev_page); ?>">
                <?php esc_html_e('← Prev', 'memberpress'); ?>
          </a>
            <?php else : ?>
          <span class="mepr-orders-page-btn mepr-orders-page-btn--nav mepr-orders-page-btn--disabled" aria-disabled="true">
                <?php esc_html_e('← Prev', 'memberpress'); ?>
          </span>
            <?php endif; ?>

            <?php foreach ($page_links as $page_link) : ?>
                <?php if ('…' === $page_link) : ?>
            <span class="mepr-orders-page-ellipsis" aria-hidden="true">…</span>
                <?php elseif ((int) $page_link === (int) $curr_page) : ?>
            <span class="mepr-orders-page-btn mepr-orders-page-btn--current" aria-current="page"><?php echo esc_html((string) $page_link); ?></span>
                <?php else : ?>
            <a class="mepr-orders-page-btn" href="<?php echo esc_url($account_url . $delim . 'action=orders&currpage=' . (int) $page_link); ?>">
                    <?php echo esc_html((string) $page_link); ?>
            </a>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($next_page) : ?>
          <a class="mepr-orders-page-btn mepr-orders-page-btn--nav" href="<?php echo esc_url($account_url . $delim . 'action=orders&currpage=' . $next_page); ?>">
                <?php esc_html_e('Next →', 'memberpress'); ?>
          </a>
            <?php else : ?>
          <span class="mepr-orders-page-btn mepr-orders-page-btn--nav mepr-orders-page-btn--disabled" aria-disabled="true">
                <?php esc_html_e('Next →', 'memberpress'); ?>
          </span>
            <?php endif; ?>
      </nav>
      <?php endif; ?>

  <?php endif; ?>
</div>
