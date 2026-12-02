<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprProductsCtrl extends MeprCptCtrl
{
    /**
     * Load hooks for product management.
     *
     * @return void
     */
    public function load_hooks()
    {
        add_action('admin_enqueue_scripts', 'MeprProductsCtrl::enqueue_scripts');
        add_action('manage_pages_custom_column', 'MeprProductsCtrl::custom_columns', 10, 2);
        add_filter('manage_edit-' . MeprProduct::$cpt . '_columns', 'MeprProductsCtrl::columns');
        add_filter('manage_edit-' . MeprProduct::$cpt . '_sortable_columns', 'MeprProductsCtrl::sortable_columns');
        add_filter('template_include', 'MeprProductsCtrl::template_include');
        add_action('save_post', 'MeprProductsCtrl::save_postdata');
        add_filter('the_content', 'MeprProductsCtrl::maybe_suppress_duplicate_product_content', 5);
        add_filter('the_content', 'MeprProductsCtrl::display_registration_form', 10);
        add_action('admin_init', 'MeprProduct::cleanup_db');
        add_action('before_delete_post', 'MeprProductsCtrl::nullify_records_on_delete');
        add_filter('login_redirect', 'MeprProductsCtrl::track_and_override_login_redirect_wp', 999999, 3);
        add_filter(
            'mepr_process_login_redirect_url',
            'MeprProductsCtrl::track_and_override_login_redirect_mepr',
            10,
            2
        );

        MeprHooks::add_shortcode('mepr_product_link', 'MeprProductsCtrl::shortcode_product_link'); // DEPRECATED.
        MeprHooks::add_shortcode('mepr_product_registration_form', 'MeprProductsCtrl::shortcode_registration_form'); // DEPRECATED.
        MeprHooks::add_shortcode('mepr_product_purchased', 'MeprProductsCtrl::shortcode_if_product_was_purchased'); // DEPRECATED.
        MeprHooks::add_shortcode('mepr_product_access_url', 'MeprProductsCtrl::shortcode_access_url_link'); // DEPRECATED.

        MeprHooks::add_shortcode('mepr_membership_link', 'MeprProductsCtrl::shortcode_product_link');
        MeprHooks::add_shortcode('mepr_membership_registration_form', 'MeprProductsCtrl::shortcode_registration_form');
        MeprHooks::add_shortcode('mepr_membership_purchased', 'MeprProductsCtrl::shortcode_if_product_was_purchased');
        MeprHooks::add_shortcode('mepr_membership_access_url', 'MeprProductsCtrl::shortcode_access_url_link');

        MeprHooks::add_shortcode('mepr_membership_price', 'MeprProductsCtrl::shortcode_price');

        add_action('wp_enqueue_scripts', 'MeprProductsCtrl::enqueue_product_page_scripts');
        add_action('wp_ajax_mepr_get_product_price_str', 'MeprProductsCtrl::get_price_str_ajax');

        // Cleanup list view.
        add_filter('views_edit-' . MeprProduct::$cpt, 'MeprAppCtrl::cleanup_list_view');

        // Category filter.
        add_action('init', 'MeprProductsCtrl::register_taxonomy');
        add_action('admin_init', 'MeprProductsCtrl::register_filter_queries');
        add_action('restrict_manage_posts', 'MeprProductsCtrl::render_memberships_filters', 10, 1);
        add_action('admin_footer-edit.php', 'MeprProductsCtrl::render_categories_button');

        // Admin notice when secondary currency zero prices are rejected on save.
        add_action('admin_notices', 'MeprProductsCtrl::display_currency_price_validation_notice');
    }

    /**
     * Register the custom post type for products.
     *
     * @return void
     */
    public function register_post_type()
    {
        $mepr_options = MeprOptions::fetch();
        $labels       = [
            'name'               => __('Products', 'memberpress'),
            'singular_name'      => __('Product', 'memberpress'),
            'add_new'            => __('Add New', 'memberpress'),
            'add_new_item'       => __('Add New Product', 'memberpress'),
            'edit_item'          => __('Edit Product', 'memberpress'),
            'new_item'           => __('New Product', 'memberpress'),
            'view_item'          => __('View Product', 'memberpress'),
            'search_items'       => __('Search Products', 'memberpress'),
            'not_found'          => __('No Product found', 'memberpress'),
            'not_found_in_trash' => __('No Product found in Trash', 'memberpress'),
            'parent_item_colon'  => __('Parent Product:', 'memberpress'),
        ];

        $this->cpt    = (object)[
            'slug'   => MeprProduct::$cpt,
            'config' => [
                'labels'               => $labels,
                'public'               => true,
                'show_ui'              => true,
                'show_in_menu'         => 'memberpress',
                'capability_type'      => 'page',
                'hierarchical'         => true,
                'register_meta_box_cb' => 'MeprProductsCtrl::add_meta_boxes',
                'rewrite'              => [
                    'slug'       => $mepr_options->product_pages_slug,
                    'with_front' => false,
                ],
                'supports'             => ['title', 'editor', 'page-attributes', 'comments', 'thumbnail'],
            ],
        ];
        register_post_type($this->cpt->slug, $this->cpt->config);
    }

    /**
     * Register the taxonomy for product categories.
     *
     * @return void
     */
    public static function register_taxonomy()
    {
        register_taxonomy(
            MeprProduct::$taxonomy_product_category,
            MeprProduct::$cpt,
            [
                'labels'            => [
                    'name'                       => esc_html_x('Categories', 'taxonomy general name', 'memberpress'),
                    'singular_name'              => esc_html_x('Category', 'taxonomy singular name', 'memberpress'),
                    'search_items'               => esc_html__('Search Categories', 'memberpress'),
                    'all_items'                  => esc_html__('All Categories', 'memberpress'),
                    'parent_item'                => esc_html__('Parent Category', 'memberpress'),
                    'parent_item_colon'          => esc_html__('Parent Category:', 'memberpress'),
                    'edit_item'                  => esc_html__('Edit Category', 'memberpress'),
                    'update_item'                => esc_html__('Update Category', 'memberpress'),
                    'add_new_item'               => esc_html__('Add New Category', 'memberpress'),
                    'new_item_name'              => esc_html__('New Category Name', 'memberpress'),
                    'menu_name'                  => esc_html__('Categories', 'memberpress'),
                    'separate_items_with_commas' => esc_html__('Separate Categories with commas', 'memberpress'),
                    'add_or_remove_items'        => esc_html__('Add or remove Categories', 'memberpress'),
                    'choose_from_most_used'      => esc_html__('Choose from the most used', 'memberpress'),
                    'popular_items'              => esc_html__('Popular Categories', 'memberpress'),
                    'not_found'                  => esc_html__('Not Found', 'memberpress'),
                    'no_terms'                   => esc_html__('No Categories', 'memberpress'),
                    'items_list'                 => esc_html__('Categories list', 'memberpress'),
                    'items_list_navigation'      => esc_html__('Categories list navigation', 'memberpress'),
                ],
                'hierarchical'      => false,
                'show_ui'           => true,
                'show_admin_column' => true,
                'rewrite'           => false,
                'capabilities'      => [
                    'manage_terms' => 'manage_options',
                    'edit_terms'   => 'manage_options',
                    'delete_terms' => 'manage_options',
                    'assign_terms' => 'manage_options',
                ],
            ]
        );
    }

    /**
     * Define the columns for the product list table.
     *
     * @param  array $columns The existing columns.
     * @return array
     */
    public static function columns($columns)
    {
        $columns = [
            'cb'    => '<input type="checkbox" />',
            'ID'    => esc_html__('ID', 'memberpress'),
            'title' => esc_html__('Product Title', 'memberpress'),
        ];

        // Product Type is a cart-only concept.
        if (MeprOptions::cart_enabled()) {
            $columns['type'] = esc_html__('Type', 'memberpress');
        }

        $columns['terms'] = esc_html__('Terms', 'memberpress');
        $columns['url']   = esc_html__('URL', 'memberpress');

        return MeprHooks::apply_filters('mepr_admin_memberships_columns', $columns);
    }

    /**
     * Define the sortable columns for the product list table.
     *
     * @param  array $columns The existing columns.
     * @return array
     */
    public static function sortable_columns($columns)
    {
        $columns['ID'] = 'ID';
        return $columns;
    }

    /**
     * Render custom columns in the product list table.
     *
     * @param  string  $column  The name of the column.
     * @param  integer $post_id The ID of the post.
     * @return void
     */
    public static function custom_columns($column, $post_id)
    {
        $mepr_options = MeprOptions::fetch();
        $product      = new MeprProduct($post_id);

        if ($product->ID !== null) {
            if ('ID' === $column) {
                echo esc_html($product->ID);
            } elseif ('type' === $column) {
                $badge = MeprProduct::get_type_badge($product->effective_type());
                printf('<span class="mepr-type-badge %s">%s</span>', esc_attr($badge['class']), esc_html($badge['label']));
            } elseif ('terms' === $column) {
                echo esc_html(MeprProductsHelper::format_currency($product, true, null, false)); // $product, $show_symbol, $coupon_code, $show_prorated
            } elseif ('url' === $column) {
                echo esc_html($product->url());
            }
        }
    }

    /**
     * Handle the template include for product pages.
     *
     * @param  string $template The current template path.
     * @return string The new template path if applicable.
     */
    public static function template_include($template)
    {
        global $post, $wp_query;

        if (!is_singular()) {
            return $template;
        }

        if (isset($post) && is_a($post, 'WP_Post') && $post->post_type === MeprProduct::$cpt) {
            $product      = new MeprProduct($post->ID);
            $new_template = $product->get_page_template();
        }

        if (isset($new_template) && !empty($new_template)) {
            return $new_template;
        }

        return $template;
    }

    /**
     * Add meta boxes for the product edit screen.
     *
     * @return void
     */
    public static function add_meta_boxes()
    {
        global $post_id;

        $product = new MeprProduct($post_id);

        add_meta_box(
            'memberpress-product-meta',
            __('Product Terms', 'memberpress'),
            'MeprProductsCtrl::product_meta_box',
            MeprProduct::$cpt,
            'side',
            'high',
            ['product' => $product]
        );

        add_meta_box(
            'memberpress-custom-template',
            __('Custom Page Template', 'memberpress'),
            'MeprProductsCtrl::custom_page_template',
            MeprProduct::$cpt,
            'side',
            'default',
            ['product' => $product]
        );

        add_meta_box(
            'memberpress-product-options',
            __('Product Options', 'memberpress'),
            'MeprProductsCtrl::product_options_meta_box',
            MeprProduct::$cpt,
            'normal',
            'high',
            ['product' => $product]
        );

        MeprHooks::do_action('mepr_product_meta_boxes', $product); // DEPRECATED.
        MeprHooks::do_action('mepr_membership_meta_boxes', $product);
    }

    /**
     * Save the product's metadata when the post is saved.
     *
     * @param  integer $post_id The ID of the post being saved.
     * @return integer
     */
    public static function save_postdata($post_id)
    {
        $post = get_post($post_id);

        $nonce_value = (isset($_POST[MeprProduct::$nonce_str]))
            ? sanitize_text_field(wp_unslash($_POST[MeprProduct::$nonce_str]))
            : '';
        if (!wp_verify_nonce($nonce_value, MeprProduct::$nonce_str . wp_salt())) {
            return $post_id; // Nonce prevents meta data from being wiped on move to trash.
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return $post_id;
        }

        if (defined('DOING_AJAX')) {
            return;
        }

        if (!empty($post) && $post->post_type === MeprProduct::$cpt) {
            $product = new MeprProduct($post_id);

            $product->price                      = (isset($_POST['_mepr_product_price']))
                ? MeprUtils::format_currency_us_float(sanitize_text_field($_POST['_mepr_product_price']))
                : $product->attrs['price'];
            $product->period                     = (isset($_POST['_mepr_product_period']))
                ? sanitize_text_field($_POST['_mepr_product_period'])
                : $product->attrs['period'];
            $product->period_type                = (isset($_POST['_mepr_product_period_type']))
                ? sanitize_text_field($_POST['_mepr_product_period_type'])
                : $product->attrs['period_type'];
            $product->signup_button_text         = (isset($_POST['_mepr_product_signup_button_text']))
                ? wp_kses_post(trim($_POST['_mepr_product_signup_button_text']))
                : $product->attrs['signup_button_text'];
            $product->limit_cycles               = isset($_POST['_mepr_product_limit_cycles']);
            $product->limit_cycles_num           = (isset($_POST['_mepr_product_limit_cycles_num']))
                ? sanitize_text_field($_POST['_mepr_product_limit_cycles_num'])
                : $product->attrs['limit_cycles_num'];
            $product->limit_cycles_action        = (isset($_POST['_mepr_product_limit_cycles_action'])
                ? sanitize_text_field($_POST['_mepr_product_limit_cycles_action'])
                : $product->attrs['limit_cycles_action']);
            $product->limit_cycles_expires_after = (isset($_POST['_mepr_product_limit_cycles_expires_after'])
                ? sanitize_text_field($_POST['_mepr_product_limit_cycles_expires_after'])
                : $product->attrs['limit_cycles_expires_after']);
            $product->limit_cycles_expires_type  = (isset($_POST['_mepr_product_limit_cycles_expires_type'])
                ? sanitize_text_field($_POST['_mepr_product_limit_cycles_expires_type'])
                : $product->attrs['limit_cycles_expires_type']);
            $product->trial                      = isset($_POST['_mepr_product_trial']);
            $product->trial_days                 = (isset($_POST['_mepr_product_trial_days']))
                ? sanitize_text_field($_POST['_mepr_product_trial_days'])
                : $product->attrs['trial_days'];

            // Make sure the number of trial days is always set to at least 1 day.
            if ($product->trial_days <= 0) {
                $product->trial_days = 1;
            }

            $product->trial_amount       = (isset($_POST['_mepr_product_trial_amount']))
                ? MeprUtils::format_currency_us_float(sanitize_text_field($_POST['_mepr_product_trial_amount']))
                : $product->attrs['trial_amount'];
            $product->trial_once         = isset($_POST['_mepr_product_trial_once']);
            $product->who_can_purchase   = self::get_who_can_purchase_array($_POST);
            $product->is_highlighted     = isset($_POST['_mepr_product_is_highlighted']);
            $product->pricing_title      = (isset($_POST['_mepr_product_pricing_title']))
                ? wp_kses_post(trim($_POST['_mepr_product_pricing_title']))
                : $product->attrs['pricing_title'];
            $product->pricing_show_price = isset($_POST['_mepr_product_pricing_show_price']);
            $product->plan_code          = isset($_POST['_mepr_plan_code'])
                ? sanitize_user($_POST['_mepr_plan_code'], true)
                : $product->attrs['plan_code'];

            $product->pricing_display = isset($_POST['_mepr_product_pricing_display'])
                ? sanitize_text_field($_POST['_mepr_product_pricing_display'])
                : $product->attrs['pricing_display'];

            $product->custom_price      = isset($_POST['_mepr_product_custom_price'])
                ? sanitize_text_field($_POST['_mepr_product_custom_price'])
                : $product->attrs['custom_price'];
            $product->custom_price_term = isset($_POST['_mepr_product_custom_price_term'])
                ? sanitize_text_field($_POST['_mepr_product_custom_price_term'])
                : $product->attrs['custom_price_term'];

            $product->pricing_heading_txt     = (isset($_POST['_mepr_product_pricing_heading_text']))
                ? wp_kses_post($_POST['_mepr_product_pricing_heading_text'])
                : $product->attrs['pricing_heading_txt'];
            $product->pricing_footer_txt      = (isset($_POST['_mepr_product_pricing_footer_text']))
                ? wp_kses_post($_POST['_mepr_product_pricing_footer_text'])
                : $product->attrs['pricing_footer_txt'];
            $product->pricing_button_txt      = (isset($_POST['_mepr_product_pricing_button_text']))
                ? wp_kses_post(trim($_POST['_mepr_product_pricing_button_text']))
                : $product->attrs['pricing_button_txt'];
            $product->pricing_badge_txt       = (isset($_POST['_mepr_product_pricing_badge_text']))
                ? sanitize_text_field(trim($_POST['_mepr_product_pricing_badge_text']))
                : $product->attrs['pricing_badge_txt'];
            $product->pricing_button_position = (isset($_POST['_mepr_product_pricing_button_position']))
                ? sanitize_text_field($_POST['_mepr_product_pricing_button_position'])
                : $product->attrs['pricing_button_position'];
            $product->pricing_benefits        = (isset($_POST['_mepr_product_pricing_benefits']))
                ? array_map(function ($benefit) {
                    return trim(sanitize_text_field($benefit));
                }, $_POST['_mepr_product_pricing_benefits'])
                : $product->attrs['pricing_benefits'];
            $product->register_price_action   = (isset($_POST['_mepr_register_price_action']))
                ? sanitize_text_field($_POST['_mepr_register_price_action'])
                : $product->attrs['register_price_action'];
            $product->register_price          = (isset($_POST['_mepr_register_price']))
                ? sanitize_text_field($_POST['_mepr_register_price'])
                : $product->attrs['register_price'];
            $product->thank_you_page_enabled  = isset($_POST['_mepr_thank_you_page_enabled']);
            $product->thank_you_message       = (!empty($_POST['meprproductthankyoumessage']))
                ? wp_kses_post(wp_unslash($_POST['meprproductthankyoumessage']))
                : $product->attrs['thank_you_message'];
            $product->thank_you_page_type     = (isset($_POST['_mepr_thank_you_page_type'])
                ? sanitize_text_field($_POST['_mepr_thank_you_page_type'])
                : $product->attrs['thank_you_page_type']);
            $product->thank_you_page_id       = (
                isset($_POST['_mepr_product_thank_you_page_id'])
                && is_numeric($_POST['_mepr_product_thank_you_page_id'])
                && (int) $_POST['_mepr_product_thank_you_page_id'] > 0
            )
                ? (int) $_POST['_mepr_product_thank_you_page_id']
                : $product->attrs['thank_you_page_id'];

            /**
            * Sets thank_you_page_id to the id from the POST or Adds the new page.
            */
            if ($product->thank_you_page_type === 'page' && isset($_POST['_mepr_product_thank_you_page_id'])) {
                if (
                    is_numeric($_POST['_mepr_product_thank_you_page_id'])
                    && (int)$_POST['_mepr_product_thank_you_page_id'] > 0
                ) {
                    $product->thank_you_page_id = (int)$_POST['_mepr_product_thank_you_page_id'];
                } elseif (
                    $product->thank_you_page_enabled
                    && preg_match('#^__auto_page:(.*?)$#', $_POST['_mepr_product_thank_you_page_id'], $matches)
                ) {
                    $product->thank_you_page_id = MeprAppHelper::auto_add_page(
                        $matches[1],
                        esc_html__('Your subscription has been set up successfully.', 'memberpress')
                    );
                } else {
                    $product->thank_you_page_id = $product->attrs['thank_you_page_id'];
                }
            }

            $product->simultaneous_subscriptions = isset($_POST['_mepr_allow_simultaneous_subscriptions']);
            $product->use_custom_template        = isset($_POST['_mepr_use_custom_template']);
            $product->custom_template            = isset($_POST['_mepr_custom_template'])
                ? sanitize_text_field($_POST['_mepr_custom_template'])
                : $product->attrs['custom_template'];
            $product->customize_payment_methods  = isset($_POST['_mepr_customize_payment_methods']);
            $product->customize_profile_fields   = isset($_POST['_mepr_customize_profile_fields']);
            $product->custom_profile_fields      = []; // We'll populate it below if we need to.
            $custom_payment_methods              = json_decode(
                sanitize_text_field(wp_unslash($_POST['mepr-product-payment-methods-json'] ?? ''))
            );
            $product->custom_payment_methods     = is_array($custom_payment_methods) ? $custom_payment_methods : [];
            $product->custom_login_urls_enabled  = isset($_POST['_mepr_custom_login_urls_enabled']);
            $product->expire_type                = isset($_POST[MeprProduct::$expire_type_str])
                ? sanitize_text_field(wp_unslash($_POST[MeprProduct::$expire_type_str]))
                : $product->attrs['expire_type'];
            $product->expire_after               = isset($_POST[MeprProduct::$expire_after_str])
                ? sanitize_text_field(wp_unslash($_POST[MeprProduct::$expire_after_str]))
                : $product->attrs['expire_after'];
            $product->expire_unit                = isset($_POST[MeprProduct::$expire_unit_str])
                ? sanitize_text_field(wp_unslash($_POST[MeprProduct::$expire_unit_str]))
                : $product->attrs['expire_unit'];
            $product->expire_fixed               = isset($_POST[MeprProduct::$expire_fixed_str])
                ? sanitize_text_field(wp_unslash($_POST[MeprProduct::$expire_fixed_str]))
                : $product->attrs['expire_fixed'];
            $product->allow_renewal              = (
                ($product->period_type === 'lifetime' || (float) $product->price === 0.00)
                && (
                    ($product->expire_type === 'delay' && isset($_POST[MeprProduct::$allow_renewal_str]))
                    || ($product->expire_type === 'fixed' && isset($_POST[MeprProduct::$allow_renewal_str . '-fixed']))
                )
            );
            $product->access_url                 = isset($_POST['_mepr_access_url'])
                ? sanitize_text_field(wp_unslash(trim($_POST['_mepr_access_url'])))
                : $product->attrs['access_url'];
            $product->cannot_purchase_message    = (!empty($_POST['meprcannotpurchasemessage']))
                ? wp_kses_post(wp_unslash($_POST['meprcannotpurchasemessage']))
                : $product->cannot_purchase_message;

            // Read each of these under the same condition the form uses to draw
            // it: an absent field means the control was never shown, not that
            // the user unchecked it. Keep in sync with the matching conditions
            // in app/views/admin/products/registration.php.
            if (get_option('mepr_calculate_taxes')) {
                $product->tax_exempt = isset($_POST[MeprProduct::$tax_exempt_str]);

                if (!get_option('mepr_tax_stripe_enabled')) {
                    $product->tax_class = isset($_POST[MeprProduct::$tax_class_str])
                        ? sanitize_text_field(wp_unslash($_POST[MeprProduct::$tax_class_str]))
                        : $product->tax_class;
                }
            }

            $mepr_options = MeprOptions::fetch();

            // Only free memberships can disable the address fields, so a price
            // clears the flag whether or not the toggle was on screen.
            if ($product->price > 0.00) {
                $product->disable_address_fields = false;
            } elseif ($mepr_options->show_address_fields && $mepr_options->require_address_fields) {
                $product->disable_address_fields = isset($_POST['_mepr_disable_address_fields']);
            }

            // Notification Settings.
            $emails = [];
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
            foreach ((array) wp_unslash($_POST[MeprProduct::$emails_str] ?? []) as $email => $vals) {
                if (!is_array($vals)) {
                    continue;
                }

                $emails[sanitize_text_field($email)] = [
                    'enabled'      => isset($vals['enabled']),
                    'use_template' => isset($vals['use_template']),
                    'subject'      => sanitize_text_field($vals['subject'] ?? ''),
                    'body'         => MeprUtils::maybe_wpautop(wp_kses_post($vals['body'] ?? '')),
                ];
            }
            $product->emails = $emails;

            if ($product->custom_login_urls_enabled) {
                $product = self::set_custom_login_urls($product, $_POST);
            }

            // Setup the custom profile fields.
            if ($product->customize_profile_fields && isset($_POST['product-profile-fields'])) {
                $slugs = [];

                $profile_fields = (array) map_deep(wp_unslash($_POST['product-profile-fields']), 'sanitize_text_field');
                foreach ($profile_fields as $key => $value) {
                    $slugs[] = sanitize_title_with_dashes($key);
                }

                $product->custom_profile_fields = $slugs;
            }

            $product = self::validate_product($product);
            $product->store_meta(); // Only storing metadata here.

            // Save per-currency prices (multi-currency support).
            if (MeprOptions::cart_enabled()) {
                $mp_enabled = MeprCurrencyService::get_enabled_currencies();
                $mp_primary = MeprOptions::fetch()->currency_code;
                $mp_errors  = [];
                foreach ($mp_enabled as $mp_code) {
                    if ($mp_code === $mp_primary) {
                        continue;
                    }
                    // Price field.
                    $mp_price_key = "mepr_product_price_{$mp_code}";
                    if (isset($_POST[$mp_price_key])) {
                        $mp_price_raw = sanitize_text_field(wp_unslash($_POST[$mp_price_key]));
                        if (self::is_zero_currency_amount($mp_price_raw)) {
                            // Translators: %s: currency code (e.g. EUR).
                            $mp_errors[] = sprintf(__('Price for %s cannot be zero.', 'memberpress'), $mp_code);
                        } else {
                            update_post_meta($post_id, MeprProduct::$price_str . "_{$mp_code}", $mp_price_raw);
                            $mp_source = isset($_POST["{$mp_price_key}_source"]) ? sanitize_text_field(wp_unslash($_POST["{$mp_price_key}_source"])) : 'manual';
                            update_post_meta($post_id, MeprProduct::$price_str . "_{$mp_code}_source", $mp_source);
                        }
                    }
                    // Trial amount field — reject zero only when trial is enabled (column shown).
                    $mp_trial_key = "mepr_product_trial_amount_{$mp_code}";
                    if (isset($_POST[$mp_trial_key])) {
                        $mp_trial_raw = sanitize_text_field(wp_unslash($_POST[$mp_trial_key]));
                        if ($product->trial && self::is_zero_currency_amount($mp_trial_raw)) {
                            // Translators: %s: currency code (e.g. EUR).
                            $mp_errors[] = sprintf(__('Trial amount for %s cannot be zero.', 'memberpress'), $mp_code);
                        } else {
                            update_post_meta($post_id, "_mepr_product_trial_amount_{$mp_code}", $mp_trial_raw);
                            $mp_trial_source = isset($_POST["{$mp_trial_key}_source"]) ? sanitize_text_field(wp_unslash($_POST["{$mp_trial_key}_source"])) : 'manual';
                            update_post_meta($post_id, "_mepr_product_trial_amount_{$mp_code}_source", $mp_trial_source);
                        }
                    }
                }

                if (!empty($mp_errors)) {
                    set_transient('mepr_product_currency_price_errors_' . get_current_user_id(), $mp_errors, 45);
                }

                MeprOptionsCtrl::auto_fill_product_price((int) $post_id);
            }

            // Some themes rely on this meta key to be set to use the custom template, and they don't use locate_template.
            if ($product->use_custom_template && !empty($product->custom_template)) {
                update_post_meta($product->ID, '_wp_page_template', $product->custom_template);
            } elseif (apply_filters('mepr_cpt_allow_resetting_to_default_template', true, $product)) {
                update_post_meta($product->ID, '_wp_page_template', '');
            }

            MeprHooks::do_action('mepr_product_save_meta', $product); // DEPRECATED.
            MeprHooks::do_action('mepr_membership_save_meta', $product);
        }
    }

    /**
     * Whether a posted secondary-currency amount is a numeric zero (0, 0.0, 0.00).
     * Empty values are allowed (auto-fill / exchange-rate fallback).
     *
     * @param string $value Raw sanitized posted value.
     */
    public static function is_zero_currency_amount($value)
    {
        if ($value === '' || $value === null) {
            return false;
        }

        if (!is_numeric($value)) {
            return false;
        }

        return (float) $value === 0.0;
    }

    /**
     * Display admin notice when secondary currency zero prices were rejected on save.
     */
    public static function display_currency_price_validation_notice()
    {
        $transient_key = 'mepr_product_currency_price_errors_' . get_current_user_id();
        $errors        = get_transient($transient_key);

        if (empty($errors) || !is_array($errors)) {
            return;
        }

        delete_transient($transient_key);
        ?>
        <div class="notice notice-error is-dismissible">
            <p>
                <strong><?php esc_html_e('ERROR', 'memberpress'); ?></strong>:
                <?php esc_html_e('Secondary currency amounts cannot be zero. Zero values were not saved.', 'memberpress'); ?>
            </p>
            <ul>
                <?php foreach ($errors as $error) : ?>
                    <li><?php echo esc_html($error); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    /**
     * Set custom login URLs for a product.
     *
     * @param  MeprProduct $product The product object.
     * @param  array       $posted  The submitted product form data.
     * @return MeprProduct
     */
    public static function set_custom_login_urls($product, $posted)
    {
        $custom_login_urls = [];

        $product->custom_login_urls_default = (
            isset($posted['_mepr_custom_login_urls_default']) && !empty($posted['_mepr_custom_login_urls_default'])
        )
            ? stripslashes(trim($posted['_mepr_custom_login_urls_default']))
            : '';

        if (isset($posted['_mepr_custom_login_urls']) && !empty($posted['_mepr_custom_login_urls'])) {
            foreach ($posted['_mepr_custom_login_urls'] as $i => $url) {
                if (!empty($url)) {
                    $custom_login_urls[] = (object)[
                        'url'   => stripslashes(trim($url)),
                        'count' => (int)$posted['_mepr_custom_login_urls_count'][$i],
                    ];
                }
            }
        }

        $product->custom_login_urls = $custom_login_urls;

        return $product;
    }

    /**
     * Get the array of users who can purchase the product.
     *
     * @param  array $posted The submitted product form data.
     * @return array
     */
    public static function get_who_can_purchase_array($posted)
    {
        $rows = [];

        if (empty($posted[MeprProduct::$who_can_purchase_str . '-user_type'])) {
            return $rows;
        }

        $count = count($posted[MeprProduct::$who_can_purchase_str . '-user_type']) - 1;

        for ($i = 0; $i < $count; $i++) {
            $user_type     = sanitize_text_field(
                wp_unslash($posted[MeprProduct::$who_can_purchase_str . '-user_type'][$i] ?? '')
            );
            $product_id    = sanitize_text_field(
                wp_unslash($posted[MeprProduct::$who_can_purchase_str . '-product_id'][$i] ?? '')
            );
            $purchase_type = sanitize_text_field(
                wp_unslash($posted[MeprProduct::$have_or_had_str . '-type'][$i] ?? '')
            );
            $rows[]        = (object)[
                'user_type'     => $user_type,
                'product_id'    => $product_id,
                'purchase_type' => $purchase_type,
            ];
        }

        return $rows;
    }

    /**
     * Validate the product's properties.
     *
     * @param  MeprProduct $product The product object.
     * @return MeprProduct
     */
    public static function validate_product($product)
    {
        // Validate Periods.
        if ($product->period_type === 'weeks' && $product->period > 52) {
            $product->period = 52;
        }

        if ($product->period_type === 'months' && $product->period > 12) {
            $product->period = 12;
        }

        if (!is_numeric($product->period) || $product->period <= 0 || empty($product->period)) {
            $product->period = 1;
        }

        if (!is_numeric($product->trial_days) || $product->trial_days <= 0 || empty($product->trial_days)) {
            $product->trial_days = 0;
        }

        if ($product->trial_days > 365) {
            $product->trial_days = 365;
        }

        // Validate Prices
        // preg_match replaces !is_numeric() to allow comma, period & space before applying (float).
        if (preg_match('/[^0-9., ]/', $product->price) || $product->price < 0.00) {
            $product->price = 0.00;
        }

        if (!is_numeric($product->trial_amount) || $product->trial_amount < 0.00) {
            $product->trial_amount = 0.00;
        }

        // Disable trial && cycles limit if lifetime is set and set period to 1.
        if ($product->period_type === 'lifetime') {
            $product->limit_cycles = false;
            $product->trial        = false;
            $product->period       = 1;
        }

        // Cycles limit must be positive.
        if (
            empty($product->limit_cycles_num)
            || !is_numeric($product->limit_cycles_num)
            || $product->limit_cycles_num <= 0
        ) {
            $product->limit_cycles_num = 2;
        }

        // If price = 0.00 and period type is not lifetime, we need to disable cycles and trials.
        if ((float) $product->price === 0.00 && $product->period_type !== 'lifetime') {
            $product->limit_cycles = false;
            $product->trial        = false;
        }

        // Handle delayed expirations on one-time payments.
        if ($product->period_type === 'lifetime' && $product->expire_type === 'delay') {
            if (!is_numeric($product->expire_after) || $product->expire_after < 0) {
                $product->expire_after = 1;
            }

            if (!in_array($product->expire_unit, ['days', 'weeks', 'months', 'years'], true)) {
                $product->expire_unit = 'days';
            }
        }

        // Handle fixed expirations on one-time payments.
        if ($product->period_type === 'lifetime' && $product->expire_type === 'fixed') {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $product->expire_fixed, $datebit)) {
                if (!checkdate($datebit[2], $datebit[3], $datebit[1])) {
                    $product->expire_type = 'none'; // An invalid date was set, so let's just make this a lifetime.
                }
            } else {
                $product->expire_type = 'none'; // An invalid date was set, so let's just make this a lifetime.
            }
        }

        // Make sure there's at least one payment method selected when customizing payment methods.
        if (
            $product->customize_payment_methods
            && (empty($product->custom_payment_methods) || !is_array($product->custom_payment_methods))
        ) {
            $product->customize_payment_methods = false;
        }

        return $product;
    }

    /**
     * Displays product terms for the meta box.
     * Returns terms from gateway or admin product terms form
     * Don't use $post here, it is null on new membership - use args instead
     *
     * @param  WP_Post $post The post object.
     * @param  array   $args The arguments for the meta box.
     * @return string
     */
    public static function product_meta_box($post, $args)
    {
        $product      = $args['args']['product'];
        $mepr_options = MeprOptions::fetch();
        $gateway_ids  = array_keys($mepr_options->payment_methods());
        foreach ($gateway_ids as $gateway_id) {
            $gateway = $mepr_options->payment_method($gateway_id);
            if ($gateway instanceof MeprBaseExclusiveRecurringGateway) {
                // Return terms from exclusive gateway.
                return $gateway->display_plans_terms($product);
            }
        }

        MeprHooks::do_action('mepr_product_terms_before', $product);

        // Render product terms form.
        MeprView::render('/admin/products/form', get_defined_vars());
    }

    /**
     * Display the product options meta box.
     * Don't use $post here, it is null on new membership - use args instead.
     *
     * @param  WP_Post $post The post object.
     * @param  array   $args The arguments for the meta box.
     * @return void
     */
    public static function product_options_meta_box($post, $args)
    {
        $mepr_options = MeprOptions::fetch();
        $product      = $args['args']['product'];

        MeprView::render('/admin/products/product_options_meta_box', get_defined_vars());
    }

    /**
     * Display the custom page template meta box.
     * Don't use $post here, it is null on new membership - use args instead.
     *
     * @param  WP_Post $post The post object.
     * @param  array   $args The arguments for the meta box.
     * @return void
     */
    public static function custom_page_template($post, $args)
    {
        $product = $args['args']['product'];

        MeprView::render('/admin/products/custom_page_template_form', get_defined_vars());
    }

    /**
     * Suppress theme/FSE post content on cart single product pages when FSE or ReadyLaunch is on.
     *
     * Cart product pages re-render the description inside `.mepr-product-page__description`.
     * With FSE, `readylaunch-membership` still outputs `core/post-content`, and with classic
     * ReadyLaunch the theme `entry-content` wrapper can leave a duplicate. Empty the_content
     * early so only the MemberPress description remains; `display_registration_form` (priority
     * 10) still replaces content with the cart product page when that filter is active.
     *
     * @param  string $content The existing content.
     * @return string
     */
    public static function maybe_suppress_duplicate_product_content($content)
    {
        if (is_admin() || !MeprOptions::cart_enabled()) {
            return $content;
        }

        if (!is_singular(MeprProduct::$cpt)) {
            return $content;
        }

        $fse_on = class_exists('MeprFseHelper') && MeprFseHelper::is_fse_mode_active();
        $cl_on  = class_exists('MeprReadyLaunchCtrl') && MeprReadyLaunchCtrl::template_active('checkout');

        if (!$fse_on && !$cl_on) {
            return $content;
        }

        $post_id = get_queried_object_id();
        if (!$post_id) {
            return $content;
        }

        $prd = new MeprProduct($post_id);
        if ($prd->ID === null || $prd->get_enable_registration_page()) {
            return $content;
        }

        // Classic ReadyLaunch replaces the_content via display_registration_form unless
        // manual append is on; emptying here would blank those pages.
        if (!$fse_on && $prd->manual_append_signup()) {
            return $content;
        }

        return '';
    }

    /**
     * Display the registration form for a product.
     *
     * @param  string  $content The existing content.
     * @param  boolean $manual  Whether the form is displayed manually.
     * @return string
     */
    public static function display_registration_form($content, $manual = false)
    {
        global $user_ID;
        $mepr_options = MeprOptions::fetch();
        $current_post = MeprUtils::get_current_post();

        // This isn't a post? Just return the content then.
        if ($current_post === false) {
            return $content;
        }

        // Stop rendering registration form on Admin side.
        if (is_admin()) {
            return $content;
        }

        // WARNING the_content CAN be run more than once per page load
        // so this static var prevents stuff from happening twice
        // like cancelling a subscr or resuming etc...
        static $already_run    = [];
        static $new_content    = [];
        static $content_length = [];

        // Init this posts static values.
        if (!isset($new_content[$current_post->ID]) || empty($new_content[$current_post->ID])) {
            $already_run[$current_post->ID]    = false;
            $new_content[$current_post->ID]    = '';
            $content_length[$current_post->ID] = -1;
        }

        if ($already_run[$current_post->ID] && strlen($content) === $content_length[$current_post->ID] && !$manual) { // Shortcode may pass.
            return $new_content[$current_post->ID];
        }

        $content_length[$current_post->ID] = strlen($content);
        $already_run[$current_post->ID]    = true;

        if (isset($current_post) && is_a($current_post, 'WP_Post') && $current_post->post_type === MeprProduct::$cpt) {
            if (post_password_required($current_post)) {
                // See notes above.
                $new_content[$current_post->ID] = $content;
                return $new_content[$current_post->ID];
            }

            $prd = new MeprProduct($current_post->ID);

            // Short circuiting for any of the following reasons.
            if (
                $prd->ID === null || // Bad membership for some reason.
                (!$manual && $prd->manual_append_signup()) || // Show manually and the_content filter are enabled.
                ($manual && !$prd->manual_append_signup())
            ) { // Show manually and do_shortcode are disabled
                // See notes above.
                $new_content[$current_post->ID] = $content;
                return $new_content[$current_post->ID];
            }

            // We want to render this form after processing the signup form unless
            // there were errors and when trying to process the paymet form.
            if (
                // phpcs:disable WordPress.Security.NonceVerification -- read-only detection of the checkout step being rendered.
                isset($_REQUEST) and
                ((isset($_POST['mepr_process_signup_form']) and !MeprRequestErrors::has('checkout')) or
                isset($_POST['mepr_process_payment_form']) or
                (isset($_GET['action']) and $_GET['action'] === 'checkout' and isset($_GET['txn'])))
                // phpcs:enable WordPress.Security.NonceVerification
            ) {
                $new_content[$current_post->ID] = MeprView::capture(static function () {
                    try {
                        $checkout_ctrl = MeprCtrlFactory::fetch('checkout');
                        $checkout_ctrl->display_payment_form();
                    } catch (Exception $e) {
                        ?>
                        <div class="mepr_error">
                            <?php // phpcs:ignore Generic.Files.LineLength.TooLong ?>
                            <?php esc_html_e('There was a problem with our payment system. Please come back soon and try again.', 'memberpress'); ?>
                        </div>
                        <?php
                    }
                });

                return $new_content[$current_post->ID];
            }

            $res = self::get_registration_form($prd);
            if ($res->enabled) {
                $content .= $res->content;
            } else {
                $content = $res->content;
            }
        }

        // See notes above.
        $new_content[$current_post->ID] = $content;
        return $new_content[$current_post->ID];
    }

    /**
     * Get the registration form for a product.
     *
     * @param  MeprProduct $prd The product object.
     * @return object
     */
    public static function get_registration_form($prd)
    {
        global $user_ID;
        $mepr_options = MeprOptions::fetch();

        $product_access_str = '';
        if (
            $user_ID && !$prd->simultaneous_subscriptions && !empty($prd->access_url)
        ) {
            $user = new MeprUser($user_ID);
            if ($user->is_already_subscribed_to($prd->ID)) {
                $product_access_str = MeprHooks::apply_filters('mepr_product_access_string', sprintf(
                    // Translators: %1$s: opening div tag, %2$s: opening anchor tag, %3$s: closing anchor and div tags.
                    __('%1$sYou have already subscribed to this item. %2$sClick here to access it%3$s', 'memberpress'),
                    '<div class="mepr-product-access-url">',
                    '<a href="' . stripslashes($prd->access_url) . '">',
                    '</a></div>'
                ), $prd);
            }
        }

        $enabled = false;
        $content = MeprView::capture(static function () use ($prd, $product_access_str, $mepr_options, &$enabled) {
            // Cart product page owns its ATC / cant-purchase UI (ignores gift can_you_buy_me override).
            // Classic registration keeps can_you_buy_me() so legacy gift override still applies there.
            if (!$prd->get_enable_registration_page()) {
                $enabled          = false;
                $session          = MeprCartSessionService::current_session();
                $items            = $session ? MeprCartSessionService::get_items($session) : [];
                $cart_product_ids = array_map('intval', array_keys($items));
                $cart_items       = $items;
                $product          = $prd;
                echo wp_kses($product_access_str, MeprAppHelper::kses_form_tags());
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Cart product page view output includes the admin-authored description.
                echo MeprView::get_string('/shared/cart-product-page', compact('product', 'cart_product_ids', 'cart_items'));
            } elseif (!$prd->can_you_buy_me()) {
                $enabled = false;
                if (!empty($product_access_str)) {
                    $cant_purchase_str = $product_access_str;
                } else {
                    $cant_purchase_str = wpautop(do_shortcode($prd->cannot_purchase_message));
                }

                $cant_purchase_str = MeprHooks::apply_filters(
                    'mepr_product_cant_purchase_string',
                    $cant_purchase_str,
                    $prd
                ); // DEPRECATED.
                echo wp_kses(
                    MeprHooks::apply_filters('mepr_membership_cant_purchase_string', $cant_purchase_str, $prd),
                    MeprAppHelper::kses_form_tags()
                );
            } else {
                // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only payment message page parameters.
                $pm   = isset($_GET['pmt'])
                    ? $mepr_options->payment_method(sanitize_text_field(wp_unslash($_GET['pmt'])))
                    : null;
                $msgp = ($pm && isset($_GET['action']))
                    ? $pm->message_page(sanitize_text_field(wp_unslash($_GET['action'])))
                    : null;
                // phpcs:enable WordPress.Security.NonceVerification.Recommended
                if ($pm && $msgp) {
                    $enabled = false;
                    call_user_func([$pm, $msgp]);
                } else {
                    $enabled = true;
                    echo wp_kses($product_access_str, MeprAppHelper::kses_form_tags());
                    try {
                        $checkout_ctrl = MeprCtrlFactory::fetch('checkout');
                        $checkout_ctrl->display_signup_form($prd);
                    } catch (Exception $e) {
                        ?>
                        <div class="mepr_error">
                          <?php esc_html_e('There was a problem with our payment system. Please come back soon and try again.', 'memberpress'); ?>
                        </div>
                        <?php
                    }
                }
            }
        });

        return (object)compact('enabled', 'content');
    }

    /**
     * Enqueue shop JS/CSS on cart-flow product pages (singular CPT, Registration
     * block, or registration shortcode) when standalone registration is off.
     *
     * @return void
     */
    public static function enqueue_product_page_scripts()
    {
        // Shop assets are cart-only.
        if (!MeprOptions::cart_enabled()) {
            return;
        }

        global $post;

        if (!isset($post)) {
            return;
        }

        // Singular product CPT, or page/post embedding the Registration block/shortcode.
        $prd = MeprProduct::is_product_page($post);

        if (!$prd instanceof MeprProduct || !$prd->ID || $prd->get_enable_registration_page()) {
            return;
        }

        self::enqueue_cart_product_page_assets();
    }

    /**
     * Enqueue CSS/JS for the cart product (add-to-cart) view.
     *
     * Safe to call from frontend or the block editor. Styles alone are enough for
     * the editor SSR preview; shop.js is still enqueued so ATC works on the frontend.
     *
     * @return void
     */
    public static function enqueue_cart_product_page_assets()
    {
        if (!MeprOptions::cart_enabled()) {
            return;
        }

        MeprBaseCartCtrl::register_cart_design_styles();

        $options = MeprOptions::fetch();

        wp_enqueue_style('mp-pro-shop', MEPR_CSS_URL . '/shop.css', ['mepr-cart-tokens', 'mepr-ds-components'], MEPR_VERSION);
        wp_enqueue_style('mepr-product-page', MEPR_CSS_URL . '/readylaunch/cart/product-page.css', ['mepr-cart-tokens', 'mepr-ds-components'], MEPR_VERSION);
        wp_enqueue_script('mepr-shopjs', MEPR_JS_URL . '/readylaunch/shop.js', ['jquery'], MEPR_VERSION, true);
        wp_localize_script('mepr-shopjs', 'MeprShop', [
            'ajax_url'     => admin_url('admin-ajax.php'),
            'nonce'        => wp_create_nonce('mepr_cart_nonce'),
            'cart_url'     => $options->cart_page_url(),
            'checkout_url' => $options->checkout_page_url(),
            'i18n'         => MeprHooks::apply_filters('mepr_shop_js_i18n', [
                'in_cart'             => __('In Cart', 'memberpress'),
                'add_to_cart'         => __('Add To Cart', 'memberpress'),
                // Translators: %s: product name.
                'add_to_cart_named'   => __('Add "%s" to cart', 'memberpress'),
                // Translators: %s: product name.
                'in_cart_named'       => __('"%s" is in your cart', 'memberpress'),
                'adding'              => __('Adding...', 'memberpress'),
                'added_to_cart'       => __('Added to Cart', 'memberpress'),
                // Translators: %d = the corrected quantity.
                'qty_adjusted'        => __('Quantity adjusted to %d', 'memberpress'),
                'continue_shopping'   => __('Continue Shopping', 'memberpress'),
                'proceed_to_checkout' => __('Proceed to Checkout', 'memberpress'),
                // Translators: %count% is replaced with the cart item count in JS.
                'cart_subtotal'       => __('Cart subtotal (%count% items):', 'memberpress'),
                'close'               => __('Close', 'memberpress'),
                'sort_by'             => _x('Sort By', 'shop sort', 'memberpress'),
                'error_generic'       => __('An error occurred. Please try again.', 'memberpress'),
            ]),
        ]);
    }

    /**
     * Enqueue scripts for the product admin page.
     *
     * @param  string $hook The current admin page hook.
     * @return void
     */
    public static function enqueue_scripts($hook)
    {
        global $current_screen;

        if ($current_screen->post_type === MeprProduct::$cpt) {
            wp_register_style(
                'mepr-jquery-ui-smoothness',
                MEPR_CSS_URL . '/vendor/jquery-ui/smoothness.min.css',
                [],
                '1.13.3'
            );
            wp_register_style(
                'jquery-ui-timepicker-addon',
                MEPR_CSS_URL . '/vendor/jquery-ui-timepicker-addon.css',
                ['mepr-jquery-ui-smoothness'],
                MEPR_VERSION
            );
            wp_enqueue_style(
                'mepr-transactions-css',
                MEPR_CSS_URL . '/admin-transactions.css',
                ['jquery-ui-timepicker-addon'],
                MEPR_VERSION
            );
            wp_enqueue_style('mepr-emails-css', MEPR_CSS_URL . '/admin-emails.css', [], MEPR_VERSION);
            wp_enqueue_style(
                'mepr-products-css',
                MEPR_CSS_URL . '/admin-products.css',
                ['mepr-emails-css', 'mepr-settings-table-css', 'jquery-ui-timepicker-addon'],
                MEPR_VERSION
            );

            wp_dequeue_script('autosave'); // Disable auto-saving.

            wp_register_script(
                'mepr-timepicker-js',
                MEPR_JS_URL . '/vendor/jquery-ui-timepicker-addon.js',
                ['jquery-ui-datepicker'],
                MEPR_VERSION,
                true
            );
            wp_register_script(
                'mepr-date-picker-js',
                MEPR_JS_URL . '/date_picker.js',
                ['mepr-timepicker-js'],
                MEPR_VERSION,
                true
            );
            wp_enqueue_script(
                'mepr-products-js',
                MEPR_JS_URL . '/admin_products.js',
                [
                    'jquery-ui-spinner',
                    'mepr-date-picker-js',
                    'jquery-ui-sortable',
                    'mepr-settings-table-js',
                    'mepr-admin-shared-js',
                ],
                MEPR_VERSION,
                true
            );
            $email_locals = [
                'set_email_defaults_nonce' => wp_create_nonce('set_email_defaults'),
                'send_test_email_nonce'    => wp_create_nonce('send_test_email'),
            ];
            wp_enqueue_script(
                'mepr-emails-js',
                MEPR_JS_URL . '/admin_emails.js',
                ['mepr-products-js'],
                MEPR_VERSION,
                true
            );
            wp_localize_script('mepr-emails-js', 'MeprEmail', $email_locals);

            // We need to hide the timepicker stuff here.
            $date_picker_frontend = [
                'timeFormat' => '',
                'showTime'   => false,
            ];
            wp_localize_script('mepr-date-picker-js', 'MeprDatePicker', $date_picker_frontend);

            $options = [
                'removeBenefitStr'         => __('Remove Benefit', 'memberpress'),
                'register_price_action_id' => '#' . MeprProduct::$register_price_action_str,
                'register_price_id'        => '#' . MeprProduct::$register_price_str,
                'wpnonce'                  => wp_create_nonce(MEPR_PLUGIN_SLUG),
            ];

            // Enqueue modern template CSS for Price Box preview if product is in a modern-template group.
            global $post;
            if (isset($post) && is_a($post, 'WP_Post')) {
                $product = new MeprProduct($post->ID);
                if (!empty($product->group_id)) {
                    $group = new MeprGroup($product->group_id);
                    if (!empty($group->modern_template)) {
                        $valid_templates = array_keys(MeprGroup::modern_templates());
                        if (in_array($group->modern_template, $valid_templates, true)) {
                            wp_enqueue_style(
                                'mepr-modern-base-css',
                                MEPR_CSS_URL . '/modern_templates/base.css',
                                [],
                                MEPR_VERSION
                            );
                            wp_enqueue_style(
                                'mepr-modern-template-css',
                                MEPR_CSS_URL . '/modern_templates/' . $group->modern_template . '.css',
                                ['mepr-modern-base-css'],
                                MEPR_VERSION
                            );

                            $template_options                = is_array($group->modern_template_options)
                                ? $group->modern_template_options
                                : [];
                            $options['groupModernTemplate']  = $group->modern_template;
                            $options['groupTemplateOptions'] = $template_options;
                        }
                    }
                }
            }

            wp_localize_script('mepr-products-js', 'MeprProducts', $options);

            // Matches the condition MeprOptionsCtrl::currencies_product_tab_content() renders on.
            $mepr_enabled_currencies   = MeprCurrencyService::get_enabled_currencies();
            $mepr_primary_currency     = MeprOptions::fetch()->currency_code;
            $mepr_secondary_currencies = array_filter(
                $mepr_enabled_currencies,
                function ($c) use ($mepr_primary_currency) {
                    return $c !== $mepr_primary_currency;
                }
            );

            if (!empty($mepr_secondary_currencies)) {
                wp_enqueue_script(
                    'mepr-currencies-js',
                    MEPR_JS_URL . '/admin_currencies.js',
                    ['jquery'],
                    MEPR_VERSION,
                    true
                );
                wp_localize_script('mepr-currencies-js', 'MeprCurrencies', [
                    'reg_checkbox_id'   => '#' . MeprProduct::$enable_registration_page_str,
                    'trial_checkbox_id' => '#' . MeprProduct::$trial_str,
                    // Translators: %s: currency code.
                    'price_zero_msg'    => __('Price for %s cannot be zero.', 'memberpress'),
                    // Translators: %s: currency code.
                    'trial_zero_msg'    => __('Trial amount for %s cannot be zero.', 'memberpress'),
                    'reset_to_auto'     => __('Reset to auto', 'memberpress'),
                ]);
            }

            MeprHooks::do_action('mepr_product_admin_enqueue_script', $hook); // DEPRECATED.
            MeprHooks::do_action('mepr_membership_admin_enqueue_script', $hook);
        }
    }

    /**
     * Nullify records associated with a product upon deletion.
     *
     * @param  integer $id The ID of the product.
     * @return integer
     */
    public static function nullify_records_on_delete($id)
    {
        MeprTransaction::nullify_product_id_on_delete($id);
        MeprSubscription::nullify_product_id_on_delete($id);

        return $id;
    }

    /**
     * Generate a product link shortcode.
     *
     * @param  array  $atts    The shortcode attributes.
     * @param  string $content The content of the shortcode.
     * @return string
     */
    public static function shortcode_product_link($atts, $content = '')
    {
        if (!isset($atts['id']) || !is_numeric($atts['id'])) {
            return $content;
        }

        $product = new MeprProduct($atts['id']);

        if ($product->ID === null) {
            return $content;
        }

        return MeprProductsHelper::generate_product_link_html($product, $content);
    }

    /**
     * Generate a registration form shortcode.
     *
     * @param  array  $atts    The shortcode attributes.
     * @param  string $content The content of the shortcode.
     * @return string
     */
    public static function shortcode_registration_form($atts, $content = '')
    {
        $membership_id = (isset($atts['id'])) ? $atts['id'] : 0;
        $membership_id = ($membership_id === 0 && isset($atts['product_id'])) ? $atts['product_id'] : $membership_id; // Back compat.

        $prd = ($membership_id > 0) ? new MeprProduct($membership_id) : false;

        // After signup or on the checkout action, render the gateway's payment form instead of
        // the signup form so the two-step flow works when the signup form is rendered from a
        // block/shortcode (e.g. the FSE membership template) rather than via the_content.
        $is_payment_step =
            // phpcs:disable WordPress.Security.NonceVerification -- read-only detection of the checkout step being rendered.
            (isset($_POST['mepr_process_signup_form']) && !MeprRequestErrors::has('checkout')) ||
            isset($_POST['mepr_process_payment_form']) ||
            (isset($_GET['action'], $_GET['txn']) && $_GET['action'] === 'checkout');
            // phpcs:enable WordPress.Security.NonceVerification

        if ($is_payment_step) {
            $payment_form_content = MeprView::capture(static function () {
                try {
                    $checkout_ctrl = MeprCtrlFactory::fetch('checkout');
                    $checkout_ctrl->display_payment_form();
                } catch (Exception $e) {
                    ?>
                    <div class="mepr_error">
                        <?php esc_html_e('There was a problem with our payment system. Please come back soon and try again.', 'memberpress'); ?>
                    </div>
                    <?php
                }
            });
            return $payment_form_content;
        }

        if ($prd !== false && isset($prd->ID) && $prd->ID > 0) {
            $res = self::get_registration_form($prd);
            return $res->content;
        }

        return self::display_registration_form('', true);
    }

    /**
     * Generate a shortcode to check if a product was purchased.
     *
     * @param  array  $atts    The shortcode attributes.
     * @param  string $content The content of the shortcode.
     * @return string
     */
    public static function shortcode_if_product_was_purchased($atts, $content = '')
    {
        // Let's keep the protected string hidden if we have garbage input.
        if (
            !isset($atts['id']) or
            !is_numeric($atts['id']) or
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only lookup, input sanitized.
            !isset($_REQUEST['trans_num'])
        ) {
            return '';
        }

        $txn = new MeprTransaction();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only lookup, input sanitized.
        $data = MeprTransaction::get_one_by_trans_num(sanitize_text_field(wp_unslash($_REQUEST['trans_num'])));
        $txn->load_data($data);

        if (!$txn->id or $txn->product_id !== $atts['id']) {
            return '';
        }

        return $content;
    }

    /**
     * Get the thank you page message for a product.
     *
     * @return string
     */
    public static function maybe_get_thank_you_page_message()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only lookup, input sanitized.
        if (isset($_REQUEST['membership_id'])) {
            $product = new MeprProduct(intval($_REQUEST['membership_id']));
        } else {
            if (! isset($_REQUEST['trans_num'])) {
                return '';
            }

            $txn  = new MeprTransaction();
            $data = MeprTransaction::get_one_by_trans_num(sanitize_text_field(wp_unslash($_REQUEST['trans_num'])));
            $txn->load_data($data);

            if (! $txn->id || ! $txn->product_id) {
                return '';
            }

            $product = $txn->product();
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($product->ID === null || !$product->thank_you_page_enabled || empty($product->thank_you_message)) {
            return '';
        }

        // Backwards compatibility check.
        if (!empty($product->thank_you_page_type) && $product->thank_you_page_type !== 'message') {
            return '';
        }

        $message = wpautop(stripslashes($product->thank_you_message));
        $message = do_shortcode($message);
        $message = MeprHooks::apply_filters('mepr_custom_thankyou_message', $message);

        if (isset($txn)) {
            MeprHooks::do_action('mepr_thank_you_page', $txn);
        }

        return '<div id="mepr-thank-you-page-message">' . $message . '</div>';
    }

    /**
     * Track and override the login redirect for a product.
     * wrapper for track_and_override_login_redirect_mepr() to catch regular WP logins
     *
     * @param  string          $url     The original URL.
     * @param  string          $request The request.
     * @param  WP_User|boolean $user    The WordPress user object.
     * @return string
     */
    public static function track_and_override_login_redirect_wp($url, $request, $user)
    {
        return self::track_and_override_login_redirect_mepr($url, $user, true);
    }

    /**
     * Track and override the login redirect for a product.
     *
     * @param  string          $url              The original URL.
     * @param  WP_User|boolean $wp_user          The WordPress user object.
     * @param  boolean         $is_wp_login_page Whether the login page is a WordPress login page.
     * @param  boolean         $track            Whether to track the login.
     * @return string
     */
    public static function track_and_override_login_redirect_mepr(
        $url = '',
        $wp_user = false,
        $is_wp_login_page = false,
        $track = true
    ) {
        static $exsubs     = null;
        static $num_logins = null;

        $mepr_options = MeprOptions::fetch();

        if (empty($wp_user) || is_wp_error($wp_user)) {
            return $url;
        }

        $is_login_page = (
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only login page flag.
            (isset($_POST['mepr_is_login_page']) && $_POST['mepr_is_login_page'] === 'true')
            || $is_wp_login_page
        );

        // Track this login, then get the num total logins for this user.
        $user = new MeprUser($wp_user->ID);

        if ($track) {
            MeprEvent::record('login', $user);
        }

        // Short circuit if user has expired subscriptions and is not an admin.
        if (is_null($exsubs)) {
            $exsubs = $user->subscription_expirations('expired', true);
        }
        if (!empty($exsubs) && !$wp_user->has_cap('delete_users')) {
            return $mepr_options->account_page_url();
        }

        if (is_null($num_logins)) {
            $num_logins = $user->get_num_logins();
        }

        // Get user's active memberships.
        $membership_id = MeprProduct::get_highest_menu_order_active_membership_by_user($user->ID);

        if ($membership_id === false) {
            return $url;
        } else {
            $membership = new MeprProduct($membership_id);
        }

        if (
            $membership->custom_login_urls_enabled
            && (!empty($membership->custom_login_urls_default) || !empty($membership->custom_login_urls))
        ) {
            if (!empty($membership->custom_login_urls)) {
                foreach ($membership->custom_login_urls as $custom_url) {
                    if (!empty($custom_url) && $custom_url->count === $num_logins) {
                        return stripslashes($custom_url->url);
                    }
                }
            }

            return (!empty($membership->custom_login_urls_default) && $is_login_page)
                ? $membership->custom_login_urls_default
                : $url;
        }

        return $url;
    }

    /**
     * Get the price string via AJAX for the price box in the dashboard.
     *
     * @return void
     */
    public static function get_price_str_ajax()
    {
        check_ajax_referer(MEPR_PLUGIN_SLUG, 'wpnonce');

        if (!isset($_POST['product_id']) || !is_numeric($_POST['product_id'])) {
            die(esc_html__('An unknown error has occurred', 'memberpress'));
        }

        $product = new MeprProduct(sanitize_text_field(wp_unslash($_POST['product_id'])));

        if (!isset($product->ID) || (int)$product->ID <= 0) {
            die(esc_html__('Please save membership first to see the Price here.', 'memberpress'));
        }

        wp_die(esc_html(MeprAppHelper::format_price_string($product, $product->price)));
    }

    /**
     * Generate an access URL link shortcode.
     *
     * @param  array  $atts    The shortcode attributes.
     * @param  string $content The content of the shortcode.
     * @return string
     */
    public static function shortcode_access_url_link($atts = [], $content = '')
    {
        if (!isset($atts['id']) || !is_numeric($atts['id'])) {
            return $content;
        }

        $product = new MeprProduct($atts['id']);

        if ($product->ID === null || empty($product->access_url)) {
            return $content;
        }

        if (empty($content)) {
            $link_text = $product->post_title;
        } else {
            $link_text = $content;
        }

        return '<a href="' . $product->access_url . '">' . $link_text . '</a>';
    }

    /**
     * Generate a price shortcode for a product.
     *
     * @param  array  $atts    The shortcode attributes.
     * @param  string $content The content of the shortcode.
     * @return string
     */
    public static function shortcode_price($atts = [], $content = '')
    {
        global $post;

        if (!isset($atts['id']) && !empty($post) && $post->post_type === MeprProduct::$cpt) {
            $membership = new MeprProduct($post->ID);
        } elseif (isset($atts['id'])) {
            $membership = new MeprProduct($atts['id']);
        } else {
            return '';
        }

        // Early return if no membership found.
        if (empty($membership->ID)) {
            return '';
        }

        $diff   = false;
        $coupon = self::resolve_price_shortcode_coupon_code($atts, $membership);

        if ($coupon) {
            if (!empty($atts['diff'])) {
                $diff = true;
            }

            $coupon->maybe_apply_trial_override($membership);
        }

        // Get adjusted price based on coupon.
        if ($membership->trial) {
            $adj_price = $membership->trial_amount;
        } else {
            $adj_price = $membership->adjusted_price($coupon->post_title ?? null);
        }

        if ($diff) {
            $display_price = $membership->adjusted_price() - $adj_price;
        } else {
            $display_price = $adj_price;
        }

        if (isset($atts['format'])) {
            preg_match('!^(\d*)(\.\d*)?$!', $display_price, $price_matches);
            if ($atts['format'] === 'cents') {
                return (isset($price_matches[2]) ? $price_matches[2] : '&nbsp;&nbsp;&nbsp;');
            } elseif ($atts['format'] === 'dollars') {
                return $price_matches[1];
            }
        }

        return MeprUtils::format_float_drop_zero_decimals($display_price);
    }

    /**
     * Resolve coupon object from price shortcode attributes.
     *
     * Handles coupon resolution based on shortcode attributes including:
     * - No coupon attribute: uses auto-apply coupons only
     * - Coupon 'param': validates from request parameter
     * - Direct coupon code: validates and optionally falls back to auto-apply
     *
     * The nullable return type is declaration-only and never triggers
     * autoloading, so this stays safe in stripped builds.
     * Annotation: mepr:coupon-surface.
     *
     * @param  array       $atts       Shortcode attributes.
     * @param  MeprProduct $membership Product instance.
     * @return MeprCoupon|null Resolved coupon object, or null if none found.
     */
    private static function resolve_price_shortcode_coupon_code(array $atts, MeprProduct $membership): ?MeprCoupon
    {
        /**
         * Resolves the coupon for a price shortcode.
         *
         * The resolution logic (auto-apply lookup, request parameter, and
         * direct code with auto-apply fallback) lives in the coupons module,
         * so builds without the feature always resolve to null.
         *
         * @param MeprCoupon|null $coupon     The resolved coupon (default null).
         * @param array           $atts       Shortcode attributes.
         * @param MeprProduct     $membership The product.
         */
        return MeprHooks::apply_filters('mepr_price_shortcode_coupon', null, $atts, $membership);
    }

    /**
     * Render filters for membership products.
     *
     * @param  string $post_type The post type being filtered.
     * @return void
     */
    public static function render_memberships_filters($post_type)
    {
        if ($post_type === MeprProduct::$cpt) {
            $taxonomy      = MeprProduct::$taxonomy_product_category;
            $selected      = MeprAppCtrl::get_param($taxonomy);
            $info_taxonomy = get_taxonomy($taxonomy);

            if (false === $info_taxonomy) {
                return;
            }

            $taxonomy_args = [
                'taxonomy'   => $taxonomy,
                'hide_empty' => false,
                'fields'     => 'ids',
                'number'     => 1,
            ];

            $taxonomy_terms = get_terms($taxonomy_args);

            if (empty($taxonomy_terms)) {
                return;
            }

            wp_dropdown_categories([
                'show_option_all' => sprintf(
                    // Translators: %s: taxonomy label.
                    esc_html__('Show all %s', 'memberpress'),
                    $info_taxonomy->label
                ),
                'taxonomy'        => $taxonomy,
                'name'            => $taxonomy,
                'orderby'         => 'name',
                'selected'        => $selected,
                'show_count'      => true,
                'hide_empty'      => false,
            ]);

            echo wp_kses(
                sprintf(
                    '<input type="submit" id="mepr_filter_submit" class="button" value="%s">',
                    esc_html__('Filter', 'memberpress')
                ),
                [
                    'input' => [
                        'type'  => [],
                        'name'  => [],
                        'id'    => [],
                        'class' => [],
                        'value' => [],
                    ],
                ]
            );
        }
    }

    /**
     * Register filter queries.
     *
     * @return void
     */
    public static function register_filter_queries()
    {
        add_action('parse_query', 'MeprProductsCtrl::filter_memberships');
    }

    /**
     * Filter the memberships as per selected taxonomy.
     *
     * @param  WP_Query $query The query object.
     * @return void
     */
    public static function filter_memberships($query)
    {
        global $pagenow;
        $taxonomy = MeprProduct::$taxonomy_product_category;
        if (
            $pagenow === 'edit.php' && is_admin()
            && isset($query->query_vars['post_type'])
            && $query->query_vars['post_type'] === MeprProduct::$cpt
            && isset($query->query_vars[$taxonomy])
            && is_numeric($query->query_vars[$taxonomy])
            && 0 < absint($query->query_vars[$taxonomy])
        ) {
            $term = get_term_by('id', (int) $query->query_vars[$taxonomy], $taxonomy);
            if ($term && ! is_wp_error($term)) {
                $query->query_vars[$taxonomy] = $term->slug;
            }
        }
    }

    /**
     * Render category button beside 'Add New' button.
     *
     * @return void
     */
    public static function render_categories_button()
    {
        if (MeprProduct::$cpt !== MeprAppCtrl::get_param('post_type')) {
            return;
        }

        $category_link = add_query_arg(
            [
                'taxonomy'  => MeprProduct::$taxonomy_product_category,
                'post_type' => MeprProduct::$cpt,
            ],
            admin_url('edit-tags.php')
        );

        $content = sprintf(
            '<a href="%1$s" class="page-title-action" target="_blank">%2$s</a>',
            esc_url($category_link),
            esc_html__('Categories', 'memberpress')
        );

        $allowed_html = [
            'a' => [
                'href'   => [],
                'class'  => [],
                'target' => [],
            ],
        ];

        $safe_content = wp_kses($content, $allowed_html);

        wp_register_script('mepr-products-categories-button', false, ['jquery'], MEPR_VERSION);
        wp_add_inline_script(
            'mepr-products-categories-button',
            'jQuery(document).ready(function($) {' .
            ' $(\'.wrap .wp-header-end\').before(' . wp_json_encode($safe_content) . ');' .
            ' });'
        );
        wp_print_scripts(['jquery', 'mepr-products-categories-button']);
    }
}
