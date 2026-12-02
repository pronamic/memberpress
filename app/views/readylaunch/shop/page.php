<?php

defined('ABSPATH') || exit;

/**
 * ReadyLaunch shop page template.
 *
 * Variables passed from MeprShopCtrl::shop_shortcode():
 *
 * @var WP_Query $shop_query       The main product query.
 * @var array    $categories       Array of WP_Term objects for mepr_product_category.
 * @var array    $product_types    Array of product type strings e.g. ['membership', 'digital', 'physical'].
 * @var string   $current_category Currently active category slug (from $_GET).
 * @var string   $current_type     Currently active product type filter (from $_GET).
 * @var string   $current_search   Current search term (from $_GET['s']).
 * @var array    $cart_product_ids Array of product IDs already in the cart.
 * @var int      $per_page         Products per page (default 12).
 */
?>

<div class="mepr-shop-wrap" id="mepr-shop-wrap">

  <h1 class="mepr-shop-sr-only"><?php esc_html_e('Shop', 'memberpress'); ?></h1>

  <?php MeprView::render('/readylaunch/shop/filters', get_defined_vars()); ?>

  <?php
    // Results count line shown only when filters are active, so users know how many products matched.
    $has_active_filter = !empty($current_category) || !empty($current_type) || !empty($current_search);
    if ($has_active_filter && $shop_query->found_posts > 0) :
        ?>
    <p class="mepr-shop-results-count">
        <?php
        // Translators: %d = number of products found.
        printf(esc_html(_n('%d product found', '%d products found', $shop_query->found_posts, 'memberpress')), (int) $shop_query->found_posts);
        ?>
    </p>
    <?php endif; ?>

  <div class="mepr-shop-grid" id="mepr-shop-grid">
    <?php if ($shop_query->have_posts()) : ?>
        <?php while ($shop_query->have_posts()) :
            $shop_query->the_post(); ?>
            <?php
            $product = new MeprProduct(get_the_ID());
            MeprView::render('/readylaunch/shop/product-card', compact('product', 'cart_product_ids', 'cart_items'));
            ?>
        <?php endwhile; ?>
    <?php else : ?>
      <div class="mepr-shop-empty">
        <p><?php esc_html_e('No products found.', 'memberpress'); ?></p>
      </div>
    <?php endif; ?>
    <?php wp_reset_postdata(); ?>
  </div>

  <nav class="mepr-shop-pagination" id="mepr-shop-pagination" aria-label="<?php esc_attr_e('Products pagination', 'memberpress'); ?>">
    <?php
    $pagination = paginate_links([
        'total'     => $shop_query->max_num_pages,
        'current'   => max(1, get_query_var('paged')),
        'format'    => '?paged=%#%',
        'prev_text' => '<span aria-hidden="true">&laquo;</span><span class="mepr-shop-sr-only">' . esc_html__('Previous page', 'memberpress') . '</span>',
        'next_text' => '<span aria-hidden="true">&raquo;</span><span class="mepr-shop-sr-only">' . esc_html__('Next page', 'memberpress') . '</span>',
    ]);
    if ($pagination) {
        echo wp_kses($pagination, MeprAppHelper::kses_form_tags());
    }
    ?>
  </nav>

  <!-- AJAX loading overlay — toggled by shop.js during filter/pagination requests -->
  <div class="mepr-shop-loading" id="mepr-shop-loading" role="status" aria-live="polite" aria-hidden="true" style="display:none;">
    <span class="mepr-shop-loading__spinner" aria-hidden="true"></span>
    <span class="mepr-shop-sr-only"><?php esc_html_e('Loading products', 'memberpress'); ?></span>
  </div>

  <!-- Dedicated results announcer — separate from loading so AT hears the count after updates -->
  <div id="mepr-shop-results-status" class="mepr-shop-sr-only" role="status" aria-live="polite" aria-atomic="true"></div>

</div>
