<?php

defined('ABSPATH') || exit;

/**
 * Limits a membership's checkout to the payment methods chosen for it, and
 * owns the membership editor's Customize Payment Methods section.
 */
class MeprPerMembershipPaymentMethodsCtrl extends MeprBaseCtrl
{
    /**
     * Load the hooks.
     *
     * @return void
     */
    public function load_hooks()
    {
        add_filter('mepr_options_helper_payment_methods', [self::class, 'filter_payment_methods'], 5, 3);
        add_action('mepr_product_registration_metabox', [self::class, 'display_editor_section']);
        add_action('mepr_membership_admin_enqueue_script', [self::class, 'enqueue_editor_assets']);
        add_action('mepr_membership_save_meta', [self::class, 'store_product_meta'], 20);
        add_filter('mepr_usage_membership_data', [self::class, 'add_usage_data'], 10, 2);
    }

    /**
     * Narrow a membership's checkout payment methods to the ones chosen for it, in their chosen order.
     *
     * The list is left as it is when Customize Payment Methods is off, when no
     * membership is given, or when none of the chosen methods is offered. It
     * runs before the callbacks at the default priority, which then see only
     * the chosen methods.
     *
     * @param  array            $methods    The payment method ids the checkout offers.
     * @param  string           $field_name The name of the checkout's payment method field.
     * @param  MeprProduct|null $product    The membership being bought, when there is one.
     * @return array
     */
    public static function filter_payment_methods(array $methods, string $field_name, $product = null): array
    {
        if (
            !$product instanceof MeprProduct
            || !$product->customize_payment_methods
            || !is_array($product->custom_payment_methods)
        ) {
            return $methods;
        }

        $chosen = array_values(array_intersect($product->custom_payment_methods, $methods));

        return $chosen === [] ? $methods : $chosen;
    }

    /**
     * Render the Customize Payment Methods section of the membership's Registration panel.
     *
     * @param  MeprProduct $product The membership being edited.
     * @return void
     */
    public static function display_editor_section(MeprProduct $product): void
    {
        $mepr_options = MeprOptions::fetch();
        $labels       = [];

        foreach ($product->payment_methods() as $method_id) {
            $method             = $mepr_options->payment_method($method_id);
            $labels[$method_id] = "$method->label ($method->name)";
        }

        $active_ids = array_values(array_intersect((array) $product->custom_payment_methods, array_keys($labels)));

        MeprView::render(
            '/admin/products/payment-methods',
            [
                'product'      => $product,
                'labels'       => $labels,
                'active_ids'   => $active_ids,
                'inactive_ids' => array_values(array_diff(array_keys($labels), $active_ids)),
            ],
            [__DIR__ . '/views']
        );
    }

    /**
     * Enqueue the section's stylesheet and the script that drives its drag and drop list.
     *
     * @return void
     */
    public static function enqueue_editor_assets(): void
    {
        wp_enqueue_style(
            'mepr-per-membership-payment-methods',
            plugins_url('css/admin-product-payment-methods.css', __FILE__),
            [],
            MEPR_VERSION
        );
        wp_enqueue_script(
            'mepr-per-membership-payment-methods',
            plugins_url('js/admin-product-payment-methods.js', __FILE__),
            ['jquery', 'jquery-ui-sortable'],
            MEPR_VERSION,
            true
        );
    }

    /**
     * Save the section's settings from the membership editor.
     *
     * The settings are written only when the section was on the page. A
     * product without a standalone registration page (which only a
     * membership can have), or a save with no method chosen, is stored with
     * Customize Payment Methods off and no list. This runs after the cart's
     * save, so the registration page setting is the one just saved.
     *
     * @param  MeprProduct $product The membership being saved.
     * @return void
     */
    public static function store_product_meta(MeprProduct $product): void
    {
        if (!isset($_POST['mepr_present']['per_membership_payment_methods'])) {
            return;
        }

        $json    = wp_unslash($_POST['mepr-product-payment-methods-json'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each decoded id is sanitized below.
        $decoded = is_string($json) ? json_decode($json) : null;
        $chosen  = is_array($decoded) ? array_map('sanitize_text_field', array_filter($decoded, 'is_string')) : [];
        $chosen  = array_values(array_unique($chosen));

        $customize = isset($_POST[MeprProduct::$customize_payment_methods_str])
            && $chosen !== []
            && $product->get_enable_registration_page();

        update_post_meta($product->ID, MeprProduct::$customize_payment_methods_str, $customize);

        if ($customize) {
            update_post_meta($product->ID, MeprProduct::$custom_payment_methods_str, $chosen);
        } else {
            delete_post_meta($product->ID, MeprProduct::$custom_payment_methods_str);
        }

        $product->customize_payment_methods = $customize;
        $product->custom_payment_methods    = $customize ? $chosen : [];
    }

    /**
     * Add the section's setting to a membership's usage entry.
     *
     * @param  array       $entry   The membership's usage entry.
     * @param  MeprProduct $product The membership.
     * @return array
     */
    public static function add_usage_data(array $entry, MeprProduct $product): array
    {
        $entry['customize_payment_methods'] = (bool) $product->customize_payment_methods;

        return $entry;
    }
}
