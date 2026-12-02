<?php

/**
 * Checkout step: Billing
 *
 * Collects Country, State/Province (select when country has states, else text),
 * City, Postal Code (required when full address needed).
 * Street address required/optional follows legacy signup (`require_address_fields`).
 *
 * Variables (from form.php $step_vars):
 *   $step_data     (array)   — persisted data for this step
 *   $is_first_step (bool)
 *   $is_last_step  (bool)
 *   $step_index    (int)
 *   $total_steps   (int)
 *   $checkout_mode (string)
 */

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$saved_country  = isset($step_data['country'])  ? $step_data['country']  : '';
$saved_state    = isset($step_data['state'])    ? $step_data['state']    : '';
$saved_city     = isset($step_data['city'])     ? $step_data['city']     : '';
$saved_postcode = isset($step_data['postcode']) ? $step_data['postcode'] : '';
$saved_street   = isset($step_data['street'])   ? $step_data['street']   : '';

// For logged-in users with no billing data yet in this session, pre-fill from
// their saved account address — same source the legacy checkout flow uses.
if (is_user_logged_in() && empty($saved_country) && empty($saved_postcode)) {
    $mepr_user      = new MeprUser(get_current_user_id());
    $saved_country  = (string) $mepr_user->address('country', false);
    $saved_state    = (string) $mepr_user->address('state', false);
    $saved_city     = (string) $mepr_user->address('city', false);
    $saved_postcode = (string) $mepr_user->address('zip', false);
    $saved_street   = (string) $mepr_user->address('one', false);
}

// Two axes, mirroring the legacy signup address settings: "Show at Signup" displays the
// full address fields, tax/required/physical config makes them mandatory. When neither
// applies, only the zip/postal code field is shown.
$session            = MeprCartSessionService::current_session();
$cart_items_for_fa  = $session ? MeprCartSessionService::get_items($session) : [];
$mepr_options       = MeprOptions::fetch();
$needs_full_address = MeprCheckoutStepsHelper::needs_full_address($cart_items_for_fa);
$show_full_address  = $needs_full_address || $mepr_options->show_address_fields;
// Same as classic signup mepr-address-one: required => $mepr_options->require_address_fields.
$street_required    = (bool) $mepr_options->require_address_fields;

// Get WP country list via WC or i18n API if available, otherwise use built-in list.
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

    <h2 class="mepr-checkout-step__title"><?php esc_html_e('Billing Address', 'memberpress'); ?></h2>

    <?php if ($show_full_address) : ?>
    <div class="mepr-checkout-field">
        <label class="mepr-checkout-label" for="mepr-billing-country">
            <?php esc_html_e('Country', 'memberpress'); ?><?php if ($needs_full_address) :
                ?> <span class="mepr-required" aria-hidden="true">*</span><?php
            endif; ?>
        </label>
        <select
            id="mepr-billing-country"
            name="billing[country]"
            class="mepr-checkout-input mepr-checkout-select mepr-billing-field"
            <?php echo $needs_full_address ? 'required' : ''; ?>
        >
            <option value=""><?php esc_html_e('Select Country', 'memberpress'); ?></option>
            <?php foreach ($countries as $code => $name) : ?>
            <option value="<?php echo esc_attr($code); ?>" <?php selected($saved_country, $code); ?>>
                <?php echo esc_html($name); ?>
            </option>
            <?php endforeach; ?>
        </select>
        <div class="mepr-checkout-field__error" id="mepr-billing-country-error" style="display:none;"></div>
    </div>

    <div class="mepr-checkout-field">
        <label class="mepr-checkout-label" for="mepr-billing-state">
            <?php esc_html_e('State / Province', 'memberpress'); ?><?php if ($needs_full_address) :
                ?> <span class="mepr-required mepr-billing-state-required" aria-hidden="true">*</span><?php
            endif; ?>
        </label>
        <?php
        // Dual select/text — same pattern as MeprAppHelper::states_dropdown / classic signup.
        // JS swaps which control posts billing[state] based on MeprUtils::states() for the country.
        ?>
        <select
            name=""
            data-fieldname="billing[state]"
            data-value="<?php echo esc_attr($saved_state); ?>"
            class="mepr-checkout-input mepr-checkout-select mepr-billing-field mepr-states-dropdown mepr-form-input mepr-hidden"
            aria-label="<?php esc_attr_e('State / Province', 'memberpress'); ?>"
            autocomplete="address-level1"
            style="display: none;"
            <?php echo $needs_full_address ? 'required' : ''; ?>
        >
        </select>
        <input
            type="text"
            id="mepr-billing-state"
            name="billing[state]"
            data-fieldname="billing[state]"
            data-value="<?php echo esc_attr($saved_state); ?>"
            class="mepr-checkout-input mepr-billing-field mepr-states-text mepr-form-input"
            value="<?php echo esc_attr($saved_state); ?>"
            autocomplete="address-level1"
            aria-label="<?php esc_attr_e('State / Province', 'memberpress'); ?>"
            <?php echo $needs_full_address ? 'required' : ''; ?>
        />
        <div class="mepr-checkout-field__error" id="mepr-billing-state-error" style="display:none;"></div>
    </div>

    <div class="mepr-checkout-field">
        <label class="mepr-checkout-label" for="mepr-billing-city">
            <?php esc_html_e('City', 'memberpress'); ?><?php if ($needs_full_address) :
                ?> <span class="mepr-required" aria-hidden="true">*</span><?php
            endif; ?>
        </label>
        <input
            type="text"
            id="mepr-billing-city"
            name="billing[city]"
            class="mepr-checkout-input mepr-billing-field"
            value="<?php echo esc_attr($saved_city); ?>"
            autocomplete="address-level2"
            <?php echo $needs_full_address ? 'required' : ''; ?>
        />
        <div class="mepr-checkout-field__error" id="mepr-billing-city-error" style="display:none;"></div>
    </div>

    <div class="mepr-checkout-field">
        <label class="mepr-checkout-label" for="mepr-billing-street">
            <?php esc_html_e('Street Address', 'memberpress'); ?>
            <?php if ($street_required) : ?>
                <span class="mepr-required" aria-hidden="true">*</span>
            <?php else : ?>
                <span class="mepr-checkout-optional"><?php esc_html_e('(Optional)', 'memberpress'); ?></span>
            <?php endif; ?>
        </label>
        <input
            type="text"
            id="mepr-billing-street"
            name="billing[street]"
            class="mepr-checkout-input mepr-billing-field"
            value="<?php echo esc_attr($saved_street); ?>"
            autocomplete="street-address"
            <?php echo $street_required ? 'required' : ''; ?>
        />
        <?php if ($street_required) : ?>
        <div class="mepr-checkout-field__error" id="mepr-billing-street-error" style="display:none;"></div>
        <?php endif; ?>
    </div>

    <?php endif; // $show_full_address ?>

    <div class="mepr-checkout-field">
        <label class="mepr-checkout-label" for="mepr-billing-postcode">
            <?php esc_html_e('Postal Code', 'memberpress'); ?> <span class="mepr-required" aria-hidden="true">*</span>
        </label>
        <input
            type="text"
            id="mepr-billing-postcode"
            name="billing[postcode]"
            class="mepr-checkout-input mepr-billing-field"
            value="<?php echo esc_attr($saved_postcode); ?>"
            autocomplete="postal-code"
            required
        />
        <div class="mepr-checkout-field__error" id="mepr-billing-postcode-error" style="display:none;"></div>
    </div>

    <?php MeprHooks::do_action('mepr_cart_checkout_before_coupon_field'); ?>

    <?php
    // Pass the address values actually rendered in the form (incl. user-meta prefill)
    // so VAT Customer Type can show on first paint for an EU country after refresh.
    do_action('mepr_cart_checkout_billing_fields', array_merge(
        is_array($step_data) ? $step_data : [],
        [
            'country'  => $saved_country,
            'state'    => $saved_state,
            'city'     => $saved_city,
            'postcode' => $saved_postcode,
            'street'   => $saved_street,
        ]
    ));
    ?>

</div><!-- /.mepr-checkout-step__inner -->

<?php if ($checkout_mode !== 'single') : ?>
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
<?php endif; ?>
