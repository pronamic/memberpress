<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Step resolution service for the multi-step cart checkout wizard.
 *
 * Determines the effective list of checkout steps based on:
 *   - Built-in steps: account, billing, shipping (conditional), payment
 *   - Custom fields with Show at Checkout (show_on_signup) -> auto "Your Details" step or admin-configured custom steps
 *   - Logged-in user status -> account step is skipped
 *   - Admin wizard toggle -> is_wizard_enabled() returns false for SPC mode
 *
 * Used by MeprCartCheckoutCtrl::get_checkout_steps() and the frontend wizard.
 */
class MeprCheckoutStepsHelper
{
    /**
     * Get the effective checkout steps for the current context.
     *
     * Resolution order:
     *   1. Start with built-in steps: account, billing, shipping (conditional), payment
     *   2. If any custom fields have Show at Checkout enabled (show_on_signup):
     *      a. If admin has configured custom steps (checkout_steps option): insert custom steps before payment
     *      b. Else: auto-generate a "Your Details" step before payment
     *      c. Fields not assigned to any custom step fall into auto "Your Details" step
     *   3. Apply mepr_checkout_stages filter (addons can modify)
     *   4. Remove steps whose condition returns false
     *   5. Return re-indexed array
     *
     * @param  array $cart_items Cart items (product objects) for multi-product field union.
     * @return array Step arrays with sequential numeric keys.
     */
    public static function get_effective_steps($cart_items = [])
    {
        $steps = [
            [
                'id'              => 'account',
                'label'           => __('Your details', 'memberpress'),
                'view'            => 'account',
                'condition'       => [__CLASS__, 'is_guest'],
                'validate_action' => 'mepr_cart_checkout_validate_step',
                'field_keys'      => [],
            ],
            [
                'id'              => 'billing',
                'label'           => __('Billing', 'memberpress'),
                'view'            => 'billing',
                'condition'       => [__CLASS__, 'needs_billing_step'],
                'validate_action' => 'mepr_cart_checkout_validate_step',
                'field_keys'      => [],
            ],
            [
                'id'              => 'shipping',
                'label'           => __('Shipping', 'memberpress'),
                'view'            => 'shipping',
                'condition'       => [__CLASS__, 'cart_has_physical_products'],
                'validate_action' => 'mepr_cart_checkout_validate_step',
                'field_keys'      => [],
            ],
            [
                'id'              => 'payment',
                'label'           => __('Payment', 'memberpress'),
                'view'            => 'payment',
                'condition'       => null,
                'validate_action' => null,
                'field_keys'      => [],
            ],
        ];

        // Determine checkout-visible custom fields.
        $checkout_fields = self::get_checkout_custom_fields($cart_items);

        if (!empty($checkout_fields)) {
            // Collect all checkout field keys for SPC single-step fallback.
            $all_field_keys = self::field_keys($checkout_fields);

            // Build custom steps array to insert before payment.
            $custom_steps_to_insert = [];

            if (self::is_wizard_enabled()) {
                // Wizard mode: respect admin custom step config.
                $custom_step_config = self::get_custom_step_config();

                // Add admin-configured custom steps. Each eligible field lands in the FIRST step
                // that claims it — a field assigned to multiple steps is never duplicated — and a
                // step left with no eligible/unused fields renders no tab on the checkout page.
                $used_keys = [];
                if (!empty($custom_step_config)) {
                    foreach ($custom_step_config as $custom_step) {
                        $step_field_keys = isset($custom_step['field_keys']) ? (array) $custom_step['field_keys'] : [];
                        $step_field_keys = array_values(array_intersect($step_field_keys, $all_field_keys)); // Checkout-eligible only.
                        $step_field_keys = array_values(array_diff($step_field_keys, $used_keys));            // De-dupe across steps.

                        if (empty($step_field_keys)) {
                            continue;
                        }
                        $used_keys = array_merge($used_keys, $step_field_keys);

                        $step_id    = isset($custom_step['id']) ? sanitize_title($custom_step['id']) : 'custom-step';
                        $step_label = isset($custom_step['label']) ? $custom_step['label'] : __('Details', 'memberpress');

                        $custom_steps_to_insert[] = [
                            'id'              => $step_id,
                            'label'           => $step_label,
                            'view'            => 'custom-fields',
                            'condition'       => null,
                            'validate_action' => 'mepr_cart_checkout_validate_step',
                            'field_keys'      => $step_field_keys,
                        ];
                    }
                }

                // Auto "Your Details" step ONLY as a fallback when the admin configured no custom
                // steps — so checkout fields aren't lost. Once steps ARE defined, a field left
                // unassigned is intentionally excluded from checkout (assignment is authoritative).
                if (empty($custom_step_config)) {
                    $unassigned_fields = array_values(array_diff($all_field_keys, $used_keys));
                    if (!empty($unassigned_fields)) {
                        $custom_steps_to_insert[] = [
                            'id'              => 'your-details',
                            'label'           => __('Your Details', 'memberpress'),
                            'view'            => 'custom-fields',
                            'condition'       => null,
                            'validate_action' => 'mepr_cart_checkout_validate_step',
                            'field_keys'      => $unassigned_fields,
                        ];
                    }
                }
            } else {
                // SPC mode: merge all checkout fields into a single step (no custom step grouping).
                $custom_steps_to_insert[] = [
                    'id'              => 'your-details',
                    'label'           => __('Your Details', 'memberpress'),
                    'view'            => 'custom-fields',
                    'condition'       => null,
                    'validate_action' => 'mepr_cart_checkout_validate_step',
                    'field_keys'      => $all_field_keys,
                ];
            }

            // Insert custom field steps BEFORE the payment step.
            $payment_index = count($steps) - 1; // Payment is last.
            array_splice($steps, $payment_index, 0, $custom_steps_to_insert);
        }

        // HOOK-02: Allow addons/funnel-builder to add, remove, or reorder checkout steps.
        $steps = MeprHooks::apply_filters('mepr_checkout_stages', $steps);

        // Filter out conditional steps whose condition returns false.
        $active_steps = array_values(array_filter($steps, function ($step) {
            return is_null($step['condition']) || call_user_func($step['condition']);
        }));

        return $active_steps;
    }

    /**
     * Whether a custom field is visible at cart checkout (Show at Checkout).
     *
     * Positive check on show_on_signup (UI label: Show at Checkout). Accepts array or
     * object field definitions. Related: MeprUsersHelper::is_signup_custom_field_visible()
     * also reads show_on_signup for classic signup, but adds product-level profile-field
     * customization — keep that signup path separate; cart/checkout uses this method.
     *
     * @param  array|object $field Custom field definition.
     * @return boolean
     */
    public static function is_checkout_custom_field_visible($field)
    {
        return is_array($field) ? !empty($field['show_on_signup']) : !empty($field->show_on_signup);
    }

    /**
     * Get all checkout-visible custom fields for a set of cart items.
     *
     * For multi-product carts: union of all products' checkout fields, deduplicated by field_key.
     * When no cart items are provided (or item-specific customization is not set),
     * returns the global checkout-visible fields from MeprOptions.
     *
     * @param  array $cart_items Cart product objects.
     * @return array Custom field objects with Show at Checkout enabled (checkout-eligible).
     */
    public static function get_checkout_custom_fields($cart_items = [])
    {
        $mepr_options = MeprOptions::fetch();

        // Logged-in buyers already have a profile — only re-ask their fields when
        // "Show the fields below for logged-in purchases" is enabled.
        if (MeprUtils::is_user_logged_in() && !$mepr_options->show_fields_logged_in_purchases) {
            return [];
        }

        $all_fields = $mepr_options->custom_fields ?? [];

        $checkout_fields = [];
        $seen_keys       = [];

        foreach ($all_fields as $field) {
            $field_key = is_array($field) ? $field['field_key'] : $field->field_key;

            if (self::is_checkout_custom_field_visible($field) && !in_array($field_key, $seen_keys, true)) {
                $checkout_fields[] = $field;
                $seen_keys[]       = $field_key;
            }
        }

        return $checkout_fields;
    }

    /**
     * Whether the checkout wizard is enabled (vs SPC/single-page mode).
     *
     * @return boolean True = wizard mode (step-by-step), false = single-page mode.
     */
    public static function is_wizard_enabled()
    {
        $mepr_options = MeprOptions::fetch();
        return isset($mepr_options->enable_checkout_wizard)
            ? (bool) $mepr_options->enable_checkout_wizard
            : true;
    }

    /**
     * Get custom step config from admin settings.
     *
     * Returns array of custom steps, each with 'id', 'label', 'field_keys' => [...].
     *
     * @return array
     */
    public static function get_custom_step_config()
    {
        $mepr_options = MeprOptions::fetch();
        return isset($mepr_options->checkout_steps) ? (array) $mepr_options->checkout_steps : [];
    }

    /**
     * Sanitize the custom checkout steps submitted from the options form.
     *
     * Field keys are kept only when they name an existing custom field. Not sanitize_key():
     * generated keys can hold percent-encoded emoji, and stripping `%` breaks the match.
     * Checkout visibility is not checked here; get_effective_steps() applies it at checkout.
     *
     * @param  mixed $raw_steps     Submitted steps, each with `label` and `field_keys`.
     * @param  array $custom_fields Custom field definitions (arrays or objects).
     * @return array
     */
    public static function sanitize_steps($raw_steps, $custom_fields)
    {
        $known = self::field_keys($custom_fields);
        $steps = [];
        foreach ((array) $raw_steps as $step_data) {
            if (!is_array($step_data)) {
                continue;
            }
            $label = sanitize_text_field(wp_unslash($step_data['label'] ?? ''));
            if (empty($label)) {
                continue; // Skip unnamed steps.
            }

            // Form input is slashed; unslash so keys compare exactly with the stored field keys.
            $field_keys = array_map('wp_unslash', array_filter((array) ($step_data['field_keys'] ?? []), 'is_string'));

            $steps[] = [
                'id'         => sanitize_title($label) ?: 'step-' . (count($steps) + 1),
                'label'      => $label,
                'field_keys' => array_values(array_unique(array_intersect($field_keys, $known))),
                'sort_order' => count($steps),
            ];
        }

        return $steps;
    }

    /**
     * Map step field keys saved with `%` stripped back to the real percent-encoded keys.
     *
     * Steps saved before sanitize_steps() existed ran keys through sanitize_key(), so an
     * emoji-keyed field fell out of its step. An exact key match always wins.
     *
     * @param  array $steps         Saved custom steps.
     * @param  array $custom_fields Custom field definitions (arrays or objects).
     * @return array
     */
    public static function restore_stripped_keys($steps, $custom_fields)
    {
        $keys     = self::field_keys($custom_fields);
        $stripped = [];
        foreach ($keys as $key) {
            if (sanitize_key($key) !== $key) {
                $stripped[sanitize_key($key)] = $key;
            }
        }
        if (empty($stripped)) {
            return $steps;
        }

        foreach ($steps as &$step) {
            if (!is_array($step) || !isset($step['field_keys'])) {
                continue;
            }
            foreach ((array) $step['field_keys'] as $i => $key) {
                if (!in_array($key, $keys, true) && isset($stripped[$key])) {
                    $step['field_keys'][$i] = $stripped[$key];
                }
            }
        }
        unset($step);

        return $steps;
    }

    /**
     * Get the keys of custom field definitions stored as arrays or objects.
     *
     * @param  array $fields Custom field definitions.
     * @return string[]
     */
    private static function field_keys($fields)
    {
        $keys = [];
        foreach ((array) $fields as $field) {
            $keys[] = is_array($field) ? $field['field_key'] : $field->field_key;
        }

        return $keys;
    }

    /**
     * Condition callable: returns true when the current user is a guest (not logged in).
     * Used as condition for the account step — guests must create/validate account.
     *
     * @return boolean
     */
    public static function is_guest()
    {
        return !MeprUtils::is_user_logged_in();
    }

    /**
     * Condition callable: returns true when the billing step should be shown.
     *
     * The billing step is needed when full address fields are required (taxes,
     * physical products, or admin setting). When only zip/postal code would be
     * shown, Stripe's Payment Element already collects it, so the step is redundant.
     *
     * @param array|null $cart_items The cart's items, or null to read them from the current cart session.
     *
     * @return boolean
     */
    public static function needs_billing_step(?array $cart_items = null): bool
    {
        // "Show at Signup" displays the address fields; tax/required/physical config makes
        // them mandatory. For logged-in buyers the show-only trigger also honors
        // "Show the fields below for logged-in purchases" (their address is already on file).
        $mepr_options = MeprOptions::fetch();
        if (
            $mepr_options->show_address_fields
            && (!MeprUtils::is_user_logged_in() || $mepr_options->show_fields_logged_in_purchases)
        ) {
            return true;
        }

        if ($cart_items === null) {
            $session    = MeprCartSessionService::current_session();
            $cart_items = $session ? MeprCartSessionService::get_items($session) : [];
        }

        return self::needs_full_address($cart_items);
    }

    /**
     * Determine if the billing step needs full address fields or just zip/postal code.
     *
     * Full address (country, state, city, street) is required when:
     *   - Tax calculations are enabled (needs address for tax rate lookup)
     *   - Admin has explicitly required address fields (require_address_fields option)
     *   - Cart contains physical products (shipping requires full address)
     *
     * Zip-only when none of the above conditions are true.
     *
     * @param  array|null $cart_items Cart items array to check for physical products.
     *                                If null, the current session items will not be checked.
     * @return boolean True = full address required, false = zip code only.
     */
    public static function needs_full_address($cart_items = null)
    {
        // Tax configuration requires full address for rate lookup.
        if (get_option('mepr_calculate_taxes')) {
            return true;
        }

        $mepr_options = MeprOptions::fetch();

        // Admin explicitly requires address fields.
        if ($mepr_options->require_address_fields) {
            return true;
        }

        // Physical product in cart requires full address for shipping.
        if (!is_null($cart_items) && is_array($cart_items)) {
            foreach ($cart_items as $product_id => $item) {
                $type = $item['product_type'] ?? MeprProduct::effective_type_for($product_id);
                if ($type === MeprProduct::TYPE_PHYSICAL) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Condition callable: returns true when the current cart has physical products.
     * Used as condition for the shipping step.
     *
     * @return boolean
     */
    public static function cart_has_physical_products()
    {
        if (!class_exists('MeprCartSessionService')) {
            return false;
        }

        $session = MeprCartSessionService::current_session();

        if (!$session) {
            return false;
        }

        $items = MeprCartSessionService::get_items($session);

        foreach ($items as $product_id => $item) {
            $type = $item['product_type'] ?? MeprProduct::effective_type_for($product_id);
            if ($type === MeprProduct::TYPE_PHYSICAL) {
                return true;
            }
        }

        return false;
    }
}
