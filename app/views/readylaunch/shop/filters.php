<?php

defined('ABSPATH') || exit;

/**
 * ReadyLaunch shop toolbar: tab-style product type navigation + sort dropdown.
 *
 * Matches the reference design with horizontal tabs on the left and a
 * Sort By dropdown on the right.
 *
 * @var string    $current_search   Current search term.
 * @var int       $per_page         Products per page.
 * @var WP_Term[] $categories       Product category terms.
 * @var string[]  $product_types    Available product types (e.g. 'membership', 'digital', 'physical').
 * @var string    $current_category Currently selected category slug.
 * @var string    $current_type     Currently selected product type.
 * @var string    $current_sort     Currently selected sort option.
 */

$current_sort = isset($current_sort) ? $current_sort : '';

// Tabs derive from $product_types (MeprProduct::available_types()) — a new type gets its
// tab automatically, labeled from the canonical type_labels() unless overridden here.
$mepr_shop_tab_labels = [
    MeprProduct::TYPE_MEMBERSHIP => _x('Memberships', 'shop tab', 'memberpress'),
];

$type_tab_labels = ['' => _x('All Products', 'shop tab', 'memberpress')];
foreach ((array) $product_types as $mepr_type) {
    $type_tab_labels[$mepr_type] = $mepr_shop_tab_labels[$mepr_type] ?? (MeprProduct::type_labels()[$mepr_type] ?? $mepr_type);
}

// Sort options matching the reference design.
$sort_options = [
    ''           => _x('Sort By', 'shop sort', 'memberpress'),
    'price_asc'  => _x('Price: Low To High', 'shop sort', 'memberpress'),
    'price_desc' => _x('Price: High To Low', 'shop sort', 'memberpress'),
    'featured'   => _x('Featured', 'shop sort', 'memberpress'),
];

if (!empty($current_sort) && isset($sort_options[$current_sort])) {
    // Translators: %s: selected sort option label.
    $sort_label = sprintf(_x('Sort By: %s', 'shop sort label', 'memberpress'), $sort_options[$current_sort]);
} else {
    $sort_label = _x('Sort By', 'shop sort', 'memberpress');
}
?>

<div class="mepr-shop-toolbar" id="mepr-shop-toolbar">

  <!-- Product type tabs -->
  <div class="mepr-shop-tabs" id="mepr-shop-tabs" role="tablist">
    <?php foreach ($type_tab_labels as $type_value => $tab_label) :
        $is_active    = ($current_type === $type_value);
        $active_class = $is_active ? ' mepr-shop-tab--active' : '';
        ?>
      <button
        type="button"
        class="mepr-shop-tab<?php echo esc_attr($active_class); ?>"
        data-type="<?php echo esc_attr($type_value); ?>"
        role="tab"
        aria-selected="<?php echo $is_active ? 'true' : 'false'; ?>"
      >
        <?php echo esc_html($tab_label); ?>
      </button>
    <?php endforeach; ?>
  </div>

  <div class="mepr-shop-toolbar__right">
    <!-- Search input -->
    <div class="mepr-shop-toolbar__search" id="mepr-shop-search-wrap">
      <svg class="mepr-shop-search-icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      <input
        type="search"
        class="mepr-shop-search"
        id="mepr-shop-search"
        placeholder="<?php esc_attr_e('Search', 'memberpress'); ?>"
        value="<?php echo esc_attr($current_search); ?>"
        aria-label="<?php esc_attr_e('Search products', 'memberpress'); ?>"
      />
    </div>

    <!-- Sort dropdown -->
    <div class="mepr-shop-sort" id="mepr-shop-sort">
      <button type="button" class="mepr-shop-sort__btn" id="mepr-shop-sort-btn" aria-haspopup="listbox" aria-expanded="false" aria-controls="mepr-shop-sort-dropdown">
        <span class="mepr-shop-sort__label"><?php echo esc_html($sort_label); ?></span>
        <svg class="mepr-shop-sort__arrow" xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M7 10l5 5 5-5z"/></svg>
      </button>
      <div class="mepr-shop-sort__dropdown" id="mepr-shop-sort-dropdown" role="listbox" style="display:none;">
        <?php foreach ($sort_options as $sort_value => $sort_text) :
            if ($sort_value === '') {
                continue; // Skip the default "Sort By" placeholder.
            }
            $selected_class = ($current_sort === $sort_value) ? ' mepr-shop-sort__option--active' : '';
            ?>
          <button
            type="button"
            class="mepr-shop-sort__option<?php echo esc_attr($selected_class); ?>"
            data-sort="<?php echo esc_attr($sort_value); ?>"
            role="option"
            aria-selected="<?php echo ($current_sort === $sort_value) ? 'true' : 'false'; ?>"
          >
            <?php echo esc_html($sort_text); ?>
          </button>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

</div>
