<?php

/**
 * Checkout step: Shipping
 *
 * Appears only when cart has physical products (conditional step).
 * "Same as billing" checkbox pre-checked; unchecking reveals full shipping form.
 *
 * Variables (from form.php $step_vars):
 *   $step_data      (array)   — persisted data for this step
 *   $checkout_data  (array)   — all checkout data (for billing address reference)
 *   $is_first_step  (bool)
 *   $is_last_step   (bool)
 *   $step_index     (int)
 *   $total_steps    (int)
 *   $checkout_mode  (string)
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$same_as_billing = isset($step_data['same_as_billing']) ? (bool) $step_data['same_as_billing'] : true;
$saved_street    = isset($step_data['street']) ? $step_data['street'] : '';
$saved_city      = isset($step_data['city']) ? $step_data['city'] : '';
$saved_state     = isset($step_data['state']) ? $step_data['state'] : '';
$saved_postcode  = isset($step_data['postcode']) ? $step_data['postcode'] : '';
$saved_country   = isset($step_data['country']) ? $step_data['country'] : '';

// Get country list same way as billing.php.
$countries = [];
if (function_exists('WC') && class_exists('WC_Countries')) {
    $wc_countries = new WC_Countries();
    $countries    = $wc_countries->get_countries();
}
if (empty($countries) && function_exists('wp_get_country_names')) {
    $countries = wp_get_country_names();
}
if (empty($countries)) {
    $countries = [
        'US' => 'United States',
        'CA' => 'Canada',
        'GB' => 'United Kingdom',
        'AU' => 'Australia',
        'NZ' => 'New Zealand',
        'IE' => 'Ireland',
        'DE' => 'Germany',
        'FR' => 'France',
        'IT' => 'Italy',
        'ES' => 'Spain',
        'NL' => 'Netherlands',
        'BE' => 'Belgium',
        'AT' => 'Austria',
        'CH' => 'Switzerland',
        'SE' => 'Sweden',
        'NO' => 'Norway',
        'DK' => 'Denmark',
        'FI' => 'Finland',
        'PT' => 'Portugal',
        'PL' => 'Poland',
        'CZ' => 'Czech Republic',
        'JP' => 'Japan',
        'CN' => 'China',
        'IN' => 'India',
        'BR' => 'Brazil',
        'MX' => 'Mexico',
        'AR' => 'Argentina',
        'CL' => 'Chile',
        'CO' => 'Colombia',
        'ZA' => 'South Africa',
        'KR' => 'South Korea',
        'SG' => 'Singapore',
        'MY' => 'Malaysia',
        'PH' => 'Philippines',
        'TH' => 'Thailand',
        'IL' => 'Israel',
        'AE' => 'United Arab Emirates',
    ];
}
?>

<div class="mepr-checkout-step__inner">

    <h2 class="mepr-checkout-step__title"><?php esc_html_e('Shipping Address', 'memberpress'); ?></h2>

    <!-- Same as billing toggle -->
    <div class="mepr-checkout-field mepr-checkout-field--checkbox">
        <label class="mepr-checkout-checkbox-label" for="mepr-same-as-billing">
            <input
                type="checkbox"
                id="mepr-same-as-billing"
                name="shipping[same_as_billing]"
                class="mepr-checkout-checkbox"
                value="1"
                <?php checked($same_as_billing); ?>
            />
            <?php esc_html_e('Same as billing address', 'memberpress'); ?>
        </label>
    </div>

    <!-- Shipping form — hidden when same-as-billing is checked -->
    <div class="mepr-checkout-shipping-fields" id="mepr-shipping-fields"<?php echo $same_as_billing ? ' style="display:none;"' : ''; ?>>

        <div class="mepr-checkout-field">
            <label class="mepr-checkout-label" for="mepr-shipping-street">
                <?php esc_html_e('Street Address', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
            </label>
            <input
                type="text"
                id="mepr-shipping-street"
                name="shipping[street]"
                class="mepr-checkout-input"
                value="<?php echo esc_attr($saved_street); ?>"
                autocomplete="shipping street-address"
            />
            <div class="mepr-checkout-field__error" id="mepr-shipping-street-error" style="display:none;"></div>
        </div>

        <div class="mepr-checkout-field">
            <label class="mepr-checkout-label" for="mepr-shipping-city">
                <?php esc_html_e('City', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
            </label>
            <input
                type="text"
                id="mepr-shipping-city"
                name="shipping[city]"
                class="mepr-checkout-input"
                value="<?php echo esc_attr($saved_city); ?>"
                autocomplete="shipping address-level2"
            />
            <div class="mepr-checkout-field__error" id="mepr-shipping-city-error" style="display:none;"></div>
        </div>

        <div class="mepr-checkout-field">
            <label class="mepr-checkout-label" for="mepr-shipping-state">
                <?php esc_html_e('State / Province', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
            </label>
            <input
                type="text"
                id="mepr-shipping-state"
                name="shipping[state]"
                class="mepr-checkout-input"
                value="<?php echo esc_attr($saved_state); ?>"
                autocomplete="shipping address-level1"
            />
            <div class="mepr-checkout-field__error" id="mepr-shipping-state-error" style="display:none;"></div>
        </div>

        <div class="mepr-checkout-field">
            <label class="mepr-checkout-label" for="mepr-shipping-postcode">
                <?php esc_html_e('Postal Code', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
            </label>
            <input
                type="text"
                id="mepr-shipping-postcode"
                name="shipping[postcode]"
                class="mepr-checkout-input"
                value="<?php echo esc_attr($saved_postcode); ?>"
                autocomplete="shipping postal-code"
            />
            <div class="mepr-checkout-field__error" id="mepr-shipping-postcode-error" style="display:none;"></div>
        </div>

        <div class="mepr-checkout-field">
            <label class="mepr-checkout-label" for="mepr-shipping-country">
                <?php esc_html_e('Country', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
            </label>
            <select
                id="mepr-shipping-country"
                name="shipping[country]"
                class="mepr-checkout-input mepr-checkout-select"
            >
                <option value=""><?php esc_html_e('Select Country', 'memberpress'); ?></option>
                <?php foreach ($countries as $code => $name) : ?>
                <option value="<?php echo esc_attr($code); ?>" <?php selected($saved_country, $code); ?>>
                    <?php echo esc_html($name); ?>
                </option>
                <?php endforeach; ?>
            </select>
            <div class="mepr-checkout-field__error" id="mepr-shipping-country-error" style="display:none;"></div>
        </div>

    </div><!-- /.mepr-checkout-shipping-fields -->

    <?php do_action('mepr_cart_checkout_shipping_fields', $step_data); ?>

</div><!-- /.mepr-checkout-step__inner -->

<!-- Step navigation -->
<div class="mepr-checkout-step__nav">
    <?php if (!$is_first_step) : ?>
    <button type="button" class="mepr-btn mepr-btn--secondary mepr-checkout-back">
        <?php esc_html_e('Back', 'memberpress'); ?>
    </button>
    <?php endif; ?>

    <button type="button" class="mepr-btn mepr-btn--primary mepr-checkout-next">
        <?php esc_html_e('Continue', 'memberpress'); ?>
    </button>
</div>
