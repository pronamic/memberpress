<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprVatTaxCtrl extends MeprBaseCtrl
{
    /**
     * Load hooks for VAT tax functionality.
     *
     * @return void
     */
    public function load_hooks()
    {
        // Filter for MP Options page (field to enable VAT and collect VAT country & VAT ID).
        add_action('mepr_tax_rate_options', [$this,'options']);
        add_action('mepr_process_options', [$this,'store_options']);

        $calculate_taxes      = get_option('mepr_calculate_taxes');
        $vat_enabled          = get_option('mepr_vat_enabled');
        $tax_stripe_enabled   = (bool) get_option('mepr_tax_stripe_enabled');
        $tax_quaderno_enabled = (bool) get_option('mepr_tax_quaderno_enabled');

        if ($calculate_taxes && $vat_enabled) {
            // Enqueue scripts.
            add_filter('mepr_signup_scripts', [$this,'product_scripts'], 10, 3);

            // Filter for signup / payment page.
            add_action('mepr_checkout_before_coupon_field', [$this,'signup']);

            // Cart checkout VAT field injection (fires inside the billing step template).
            add_action('mepr_cart_checkout_billing_fields', [$this, 'cart_checkout_vat_field']);

            // Persist the VAT field into the cart session when the billing step is saved
            // (validate_billing_step only whitelists address fields, so the VAT field
            // must be merged in here to survive to place_order / reload).
            add_action('mepr_checkout_billing_step_saved', [$this, 'save_cart_vat_to_session'], 10, 2);

            // Validate the VAT number.
            add_filter('mepr_validate_signup', [$this,'validate_signup']);

            // STORE THE VAT FIELDS WITH THE USER RECORD.
            add_action('mepr_process_signup', [$this,'process_signup'], 10, 4);

            if (!$tax_stripe_enabled && !$tax_quaderno_enabled) {
                // Filter for tax calculation.
                add_filter('mepr_find_tax_rate', [$this, 'find_rate'], 20, 8);
            }

            // Follow use merchant address from here on out?
            // add_filter('mepr_tax_rate_use_customer_address', array($this,'use_customer_address'), 10, 2);.
            add_action('mepr_extra_profile_fields', [$this,'extra_profile_fields']);
            add_action('user_profile_update_errors', [$this, 'validate_extra_profile_fields'], 10, 3);
            add_action('edit_user_profile_update', [$this, 'save_extra_profile_fields']);
            add_action('personal_options_update', [$this, 'save_extra_profile_fields']);

            // TODO: VAT collected by month available as CSV download.
            add_action('mepr_report_footer', [$this,'vat_csv_buttons']);
            add_action('wp_ajax_mepr_vat_country_report', [$this,'country_vat_csv']);
            add_filter('mepr_stripe_product_base_price', [$this, 'maybe_apply_vat_removal'], 10, 3);
        }
    }

    /**
     * Enqueue product scripts for VAT calculation.
     *
     * @param array   $prereqs         Prerequisite scripts.
     * @param boolean $is_product_page Whether it is a product page.
     * @param boolean $is_account_page Whether it is an account page.
     *
     * @return array Updated prerequisite scripts.
     */
    public function product_scripts($prereqs, $is_product_page, $is_account_page)
    {
        $mepr_options = MeprOptions::fetch();

        if ($this->vat_calc_possible()) {
            $vat_enabled = get_option('mepr_vat_enabled');

            if (($mepr_options->global_styles || $is_product_page) && $vat_enabled) {
                $countries   = $this->get_vat_countries();
                $vat_country = strtoupper(get_option('mepr_vat_country'));

                // Check if GB Brexit rule should be applied (for frontend JS).
                $should_apply_gb_brexit_rule = $this->should_apply_gb_brexit_rule();

                wp_enqueue_script('mpvat', MEPR_JS_URL . '/mpvat.js', ['jquery', 'mp-i18n'], MEPR_VERSION);
                wp_localize_script('mpvat', 'MeprVat', [
                    'rates'                       => $countries,
                    'countries'                   => array_keys($countries),
                    'vat_country'                 => $vat_country,
                    'should_apply_gb_brexit_rule' => $should_apply_gb_brexit_rule,
                ]);
                $prereqs[] = 'mpvat';
            }
        }

        return $prereqs;
    }

    /**
     * Render VAT options in the admin panel.
     *
     * @return void
     */
    public function options()
    {
        $vat_enabled                        = get_option('mepr_vat_enabled');
        $vat_country                        = get_option('mepr_vat_country');
        $vat_tax_businesses                 = get_option('mepr_vat_tax_businesses');
        $vat_disable_vies_service           = get_option('mepr_vat_disable_vies_service');
        $charge_business_customer_net_price = get_option('mepr_charge_business_customer_net_price');
        $show_negative_tax_on_invoice       = get_option('mepr_show_negative_tax_on_invoice');

        $countries = $this->get_vat_countries();

        MeprView::render('/admin/taxes/vat_options', get_defined_vars());
    }

    /**
     * Validate VAT information during signup.
     *
     * @param array $errors Existing errors.
     *
     * @return array Updated errors.
     */
    public function validate_signup($errors)
    {
        $prd = new MeprProduct((int) self::posted_value('mepr_product_id'));

        if ($this->vat_calc_possible() && ($prd->price > 0.00 || ($prd->price <= 0.00 && !$prd->disable_address_fields))) {
            $country = strtoupper((string) self::posted_value('mepr-address-country'));

            // The VAT fields are hidden outside the EU, so don't validate what the buyer can't see.
            if (!$this->vat_fields_shown_for_country($country)) {
                return $errors;
            }

            $customer_type      = self::get_customer_type();
            $vat_number         = self::get_vat_number();
            $vat_tax_businesses = get_option('mepr_vat_tax_businesses', false);

            // If customer is a business, then a value must be entered for the vat number
            // Unless tax all eu business is enabled.
            if ($customer_type === 'business' && empty($vat_number) && !$vat_tax_businesses) {
                 $errors['mepr_vat_number'] = __('VAT number is required', 'memberpress');
            } elseif (
                $customer_type === 'business' &&
                !empty($vat_number) &&
                !$this->vat_number_is_valid($vat_number, $country)
            ) {
                $errors['mepr_vat_number'] = __('Your VAT number is invalid', 'memberpress');
            }
        }

        return $errors;
    }

    /**
     * Whether the checkout shows the VAT fields for a billing country.
     *
     * Mirrors the show/hide rule in mpvat.js: the country must be in the VAT
     * country list, and the GB Brexit rule hides the fields for non-GB buyers.
     *
     * @param string $country ISO country code.
     *
     * @return boolean True if the VAT fields are shown.
     */
    private function vat_fields_shown_for_country($country)
    {
        if (!in_array($country, $this->get_vat_country_codes(), true)) {
            return false;
        }

        return !($this->should_apply_gb_brexit_rule() && $country !== 'GB');
    }

    /**
     * Whether the GB Brexit rule applies to the VAT fields.
     *
     * @return boolean True if the rule applies.
     */
    private function should_apply_gb_brexit_rule()
    {
        $mepr_options = MeprOptions::fetch();

        $should_apply_gb_brexit_rule = (
            $mepr_options->attr('tax_calc_location') === 'customer'
            && strtoupper((string) get_option('mepr_vat_country')) === 'GB'
            && strtotime('2020-12-31 23:59:59') < time()
        );

        return (bool) MeprHooks::apply_filters(
            'mepr_vat_should_apply_gb_brexit_rule',
            $should_apply_gb_brexit_rule
        );
    }

    /**
     * Store VAT options from the admin panel.
     *
     * @return void
     */
    public function store_options()
    {
        check_admin_referer('mepr_update_options', 'mepr_options_nonce');

        $vat_enabled                        = isset($_POST['mepr_vat_enabled']);
        $vat_country                        = isset($_POST['mepr_vat_country']) ? sanitize_text_field(wp_unslash($_POST['mepr_vat_country'])) : '';
        $vat_tax_businesses                 = isset($_POST['mepr_vat_tax_businesses']);
        $vat_disable_vies_service           = isset($_POST['mepr_vat_disable_vies_service']);
        $charge_business_customer_net_price = isset($_POST['mepr_charge_business_customer_net_price']);
        $show_negative_tax_on_invoice       = isset($_POST['mepr_show_negative_tax_on_invoice']);

        update_option('mepr_vat_enabled', $vat_enabled);
        update_option('mepr_vat_country', $vat_country);
        update_option('mepr_vat_tax_businesses', $vat_tax_businesses);
        update_option('mepr_vat_disable_vies_service', $vat_disable_vies_service);
        update_option('mepr_charge_business_customer_net_price', $charge_business_customer_net_price);
        update_option('mepr_show_negative_tax_on_invoice', $show_negative_tax_on_invoice);
    }

    /**
     * Render VAT fields during signup.
     *
     * @param integer $prd_id The product ID.
     *
     * @return void
     */
    public function signup($prd_id)
    {
        $prd = new MeprProduct($prd_id);

        if ($this->vat_calc_possible() && $prd->price > 0.00 && !isset($_GET['ca'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
            $vat_customer_type = self::get_customer_type();
            $vat_number        = self::get_vat_number();

            static $unique_suffix = 0;
            ++$unique_suffix;

            MeprView::render('/taxes/vat_signup', get_defined_vars());
        }
    }

    /**
     * Inject the EU VAT field into the cart checkout billing step.
     *
     * Fires via the mepr_cart_checkout_billing_fields action, which is
     * triggered in the billing step template after the address fields.
     * Renders Customer Type + VAT number; visibility matches the EU-country
     * rule used by cart-checkout.js so a refresh keeps the field visible.
     *
     * @param  array $step_data Persisted billing step data (may include VAT fields).
     * @return void
     */
    public function cart_checkout_vat_field($step_data = [])
    {
        if (!get_option('mepr_vat_enabled') || !get_option('mepr_calculate_taxes')) {
            return;
        }

        if (!is_array($step_data)) {
            $step_data = [];
        }

        // Use the same country the billing select shows (session, then user meta prefill).
        $country = isset($step_data['country']) ? strtoupper(sanitize_text_field((string) $step_data['country'])) : '';
        if (
            $country === ''
            && is_user_logged_in()
            && empty($step_data['country'])
            && empty($step_data['postcode'])
        ) {
            $mepr_user = new MeprUser(get_current_user_id());
            $country   = strtoupper((string) $mepr_user->address('country', false));
        }

        $is_eu_country = ($country !== '' && in_array($country, $this->get_vat_country_codes(), true));

        // Session billing first (current checkout), then user meta — signup parity.
        $vat_customer_type = isset($step_data['mepr_vat_customer_type'])
            ? sanitize_text_field((string) $step_data['mepr_vat_customer_type'])
            : '';
        if ($vat_customer_type === '') {
            $vat_customer_type = self::get_customer_type();
        }
        if (!in_array($vat_customer_type, ['consumer', 'business'], true)) {
            $vat_customer_type = 'consumer';
        }

        $vat_number = isset($step_data['mepr_vat_number'])
            ? sanitize_text_field((string) $step_data['mepr_vat_number'])
            : '';
        if ($vat_number === '') {
            $vat_number = self::get_vat_number();
        }

        $wrapper_class = 'mepr-checkout-field mepr-vat-field';
        if (!$is_eu_country) {
            $wrapper_class .= ' mepr-hidden';
        }

        $number_class = 'mepr-vat-number-field';
        if (!$is_eu_country || $vat_customer_type !== 'business') {
            $number_class .= ' mepr-hidden';
        }
        ?>
        <div class="<?php echo esc_attr($wrapper_class); ?>" id="mepr-vat-field-wrapper">
          <span class="mepr-checkout-label"><?php echo esc_html_x('Customer Type', 'ui', 'memberpress'); ?></span>
          <div class="mepr-vat-customer-type" id="mepr-vat-customer-type">
            <label class="mepr-vat-customer-type__option">
              <input type="radio" name="mepr_vat_customer_type" value="consumer" <?php checked($vat_customer_type, 'consumer'); ?> />
              <?php echo esc_html_x('Consumer', 'ui', 'memberpress'); ?>
            </label>
            <label class="mepr-vat-customer-type__option">
              <input type="radio" name="mepr_vat_customer_type" value="business" <?php checked($vat_customer_type, 'business'); ?> />
              <?php echo esc_html_x('Business', 'ui', 'memberpress'); ?>
            </label>
          </div>

          <div class="<?php echo esc_attr($number_class); ?>" id="mepr-vat-number-wrapper">
            <label class="mepr-checkout-label" for="mepr_vat_number"><?php echo esc_html_x('VAT Number', 'ui', 'memberpress'); ?></label>
            <input type="text" id="mepr_vat_number" name="mepr_vat_number"
              class="mepr-checkout-input" autocomplete="off"
              value="<?php echo esc_attr($vat_number); ?>"
              placeholder="<?php esc_attr_e('e.g. BE0123456789', 'memberpress'); ?>" />
            <span class="mepr-vat-error mepr-hidden" id="mepr-vat-error"><?php echo esc_html_x('Invalid VAT Number', 'ui', 'memberpress'); ?></span>
          </div>
        </div>
        <?php
    }

    /**
     * Merge the VAT field values into the cart session's billing checkout_data.
     *
     * Hooked to mepr_checkout_billing_step_saved. validate_billing_step() only persists
     * the address fields, so the VAT identity (flat-named inputs) is captured here so it
     * survives to order completion and is restored on reload.
     *
     * @param  array           $post    The billing-step POST data.
     * @param  MeprCartSession $session The active cart session.
     * @return void
     */
    public function save_cart_vat_to_session($post, $session)
    {
        if (!class_exists('MeprCartCheckoutService') || !$session instanceof MeprCartSession) {
            return;
        }

        $checkout_data = MeprCartCheckoutService::get_checkout_data($session);
        $billing       = isset($checkout_data['billing']) && is_array($checkout_data['billing']) ? $checkout_data['billing'] : [];

        if (isset($post['mepr_vat_number'])) {
            $billing['mepr_vat_number'] = sanitize_text_field(wp_unslash($post['mepr_vat_number']));
        }

        if (isset($post['mepr_vat_customer_type'])) {
            $billing['mepr_vat_customer_type'] = sanitize_text_field(wp_unslash($post['mepr_vat_customer_type']));
        }

        $checkout_data['billing'] = $billing;
        MeprCartCheckoutService::save_checkout_data($session, $checkout_data);
    }

    /**
     * Process VAT information during signup.
     *
     * @param float    $amt The amount.
     * @param MeprUser $usr The user object.
     * @param integer  $pid The product ID.
     * @param integer  $tid The transaction ID.
     *
     * @return void
     */
    public function process_signup($amt, $usr, $pid, $tid)
    {
        if ($this->vat_calc_possible()) {
            if (self::posted_value('mepr_vat_customer_type') !== null) {
                update_user_meta($usr->ID, 'mepr_vat_customer_type', self::get_customer_type());
            }

            if (self::posted_value('mepr_vat_number') !== null) {
                update_user_meta($usr->ID, 'mepr_vat_number', self::get_vat_number());
            }
        }
    }

    /**
     * VAT overrides anything that could possibly be set by the standard tax rate db tables.
     *
     * @param MeprTaxRate   $tax_rate The tax rate object.
     * @param string        $country  The country code.
     * @param string        $state    The state code.
     * @param string        $postcode The postal code.
     * @param string        $city     The city name.
     * @param string        $street   The street address.
     * @param MeprUser|null $usr      The user object.
     * @param integer|null  $prd_id   The product ID.
     *
     * @return MeprTaxRate The updated tax rate object.
     */
    public function find_rate($tax_rate, $country, $state, $postcode, $city, $street, $usr = null, $prd_id = null)
    {
        $mepr_options  = MeprOptions::fetch();
        $countries     = $this->get_vat_countries();
        $customer_type = self::get_customer_type($usr);
        $vat_number    = self::get_vat_number($usr);
        $usr_country   = null;
        $vat_country   = get_option('mepr_vat_country');
        $vies_country  = $country;

        if ($customer_type === 'business') {
            $tax_rate->customer_type = 'business';
        }

        if (!empty($usr) && $usr instanceof MeprUser && $usr->address_is_set()) {
            $usr_country              = $usr->address('country');
            $use_address_from_request = $usr->use_address_from_request();

            // When updating pricing terms string with AJAX,user country should be the POST country.
            if ($use_address_from_request) {
                $usr_country = (string) self::posted_value('mepr-address-country');
            }

            if ($customer_type === 'business') {
                $vies_country = $usr_country;
            }

            // If the user's address is set and their country is outside the UK or EU then bail.
            if ($vat_country !== $usr_country && !array_key_exists($usr_country, $countries)) {
                return $tax_rate;
            }

            // Canary Islands (Spain) has different VAT Rules.
            if ($usr_country === 'ES') {
                $canary_island_zips = ['35','38','51','52'];
                $usr_zip            = (string)trim($usr->address('zip'));

                if ($use_address_from_request) {
                    $usr_zip = (string) self::posted_value('mepr-address-zip');
                }

                foreach ($canary_island_zips as $zip_prefix) {
                    if (strpos($usr_zip, $zip_prefix) === 0) {
                        return $tax_rate;
                    }
                }
            }

            $should_apply_gb_brexit_rule = (
                $mepr_options->attr('tax_calc_location') === 'customer'
                && $vat_country === 'GB'
                && $usr_country !== 'GB'
                && strtotime('2020-12-31 23:59:59') < time()
            );

            $should_apply_gb_brexit_rule = MeprHooks::apply_filters(
                'mepr_vat_should_apply_gb_brexit_rule',
                $should_apply_gb_brexit_rule
            );

            if ($should_apply_gb_brexit_rule) {
                return new MeprTaxRate();
            }
        }

        // Make sure this is an EU country.
        if (array_key_exists($country, $countries)) {
            $is_valid_vat   = $this->vat_number_is_valid($vat_number, $vies_country);
            $is_vat_removal = $this->is_valid_vat_removal_rule($is_valid_vat, $customer_type, $vat_country, $usr_country);

            // Conditions for calculating VAT or not.
            // Reverse charge (skip destination VAT) for valid foreign B2B VAT when
            // "Tax all EU Businesses" is off — see is_reverse_charge_applicable().
            if (
                $customer_type === 'consumer' ||
                ( $customer_type === 'business' && !self::is_reverse_charge_applicable($usr_country, $is_valid_vat) ) ||
                $is_vat_removal
            ) {
                $tax_rate = $this->get_rate($tax_rate, $country, $prd_id);

                if ($is_vat_removal) {
                    $tax_rate->reverse_charge = true;
                    $tax_rate->vat_removal    = true;
                }
            }
        }

        return $tax_rate;
    }

    /**
     * Get the VAT rate for a country and product.
     *
     * @param MeprTaxRate  $tax_rate The tax rate object.
     * @param string       $country  The country code.
     * @param integer|null $prd_id   The product ID.
     *
     * @return MeprTaxRate The updated tax rate object.
     */
    private function get_rate(MeprTaxRate $tax_rate, $country, $prd_id = null)
    {
        $countries = $this->get_vat_countries();

        if (empty($prd_id)) {
            $prd_id = (int) (self::posted_value('prd_id') ?: self::posted_value('mepr_product_id'));
        }

        $prd = new MeprProduct($prd_id);

        $tax_rate->tax_rate = $countries[$country]['rate'];

        if ($prd->ID && $prd->tax_class === 'reduced' && isset($countries[$country]['reduced_rate'])) {
            $tax_rate->tax_rate = $countries[$country]['reduced_rate'];
        }
        $tax_rate->tax_desc = sprintf(
            // Translators: %s: country name.
            __('VAT (%s)', 'memberpress'),
            $countries[$country]['name']
        );
        $tax_rate->tax_class = 'vat';

        return MeprHooks::apply_filters('mepr_vat_tax_rate', $tax_rate, $country, $prd_id);
    }

    /**
     * Validate a VAT number for a given country.
     *
     * @param string $vat_number The VAT number.
     * @param string $country    The country code.
     *
     * @return boolean True if valid, false otherwise.
     */
    public function vat_number_is_valid($vat_number, $country)
    {
        $countries  = $this->get_vat_countries();
        $vat_number = trim(preg_replace('/[-.●]/', '', $vat_number));

        return (
        isset($countries[$country]) &&
        preg_match("/^{$countries[$country]['fmt']}$/i", $vat_number) &&
        $this->vies_says_vat_is_valid($vat_number, $country)
        );
    }

    /**
     * Validate a VAT number using the VIES service.
     * https://ec.europa.eu/taxation_customs/vies/#/technical-information
     *
     * @param string $vat_number The VAT number.
     * @param string $country    The country code.
     *
     * @return boolean True if valid, false otherwise.
     */
    private function vies_says_vat_is_valid($vat_number, $country)
    {
        if (get_option('mepr_vat_disable_vies_service')) {
            return true;
        }

        // If the vat number is prefixed by the country code, cut it out.
        $vat_number = preg_replace('/^' . preg_quote($country) . '/i', '', $vat_number);

        static $result = [];

        if (isset($result[$vat_number])) {
            return $result[$vat_number];
        }

        $response = wp_remote_post('https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number', [
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body'    => wp_json_encode(
                [
                    'countryCode' => $country,
                    'vatNumber'   => $vat_number,
                ]
            ),
        ]);

        // Default to true (so we can proceed if the VIES service is down etc.).
        $result[$vat_number] = MeprHooks::apply_filters('mepr_vat_vies_default_result', true, $vat_number, $country);

        if (wp_remote_retrieve_response_code($response) === 200) {
            $body = json_decode(wp_remote_retrieve_body($response), true);

            if (isset($body['valid']) && is_bool($body['valid'])) {
                $result[$vat_number] = $body['valid'];
            }
        }

        $result[$vat_number] = MeprHooks::apply_filters(
            'mepr_vat_vies_result',
            $result[$vat_number],
            $vat_number,
            $country
        );

        return $result[$vat_number];
    }

    /**
     * Whether EU B2B reverse charge applies for a billing country + VAT validity.
     *
     * Reverse charge only for a valid foreign B2B VAT when "Tax all EU Businesses"
     * is off. When that option is on, destination VAT applies instead.
     *
     * @param string  $country      ISO country code (customer / billing country).
     * @param boolean $is_vat_valid Whether the VAT number validated successfully.
     *
     * @return boolean True when reverse charge should apply.
     */
    public static function is_reverse_charge_applicable($country, $is_vat_valid)
    {
        $vat_country           = strtoupper((string) get_option('mepr_vat_country', ''));
        $tax_all_eu_businesses = (bool) get_option('mepr_vat_tax_businesses');

        return (bool) $is_vat_valid
            && !$tax_all_eu_businesses
            && (strtoupper((string) $country) !== $vat_country);
    }

    /**
     * Read a sanitized value the checkout request posted for the VAT and tax calculation.
     *
     * @param string $key The posted field name.
     *
     * @return string|null The sanitized value, or null when the field was not posted.
     */
    private static function posted_value($key)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only calculation input, the checkout request handler owns the nonce check.
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : null;
    }

    /**
     * Get the customer type for VAT purposes.
     *
     * @param MeprUser|null $usr The user object.
     *
     * @return string The customer type.
     */
    public static function get_customer_type($usr = null)
    {
        $posted_type = self::posted_value('mepr_vat_customer_type');
        if ($posted_type !== null) {
            return $posted_type;
        }

        // If the vat number is empty then grab the current user info.
        if (MeprUtils::is_user_logged_in() && empty($usr)) {
            $usr = MeprUtils::get_currentuserinfo();
        }

        if (!empty($usr)) {
            $ctype = get_user_meta($usr->ID, 'mepr_vat_customer_type', true);
            if (!empty($ctype)) {
                return $ctype;
            }
        }

        // Default customer type right here people.
        return 'consumer';
    }

    /**
     * Get the VAT number for a user.
     *
     * @param MeprUser|null $usr The user object.
     *
     * @return string The VAT number.
     */
    public static function get_vat_number($usr = null): string
    {
        $posted_number = self::posted_value('mepr_vat_number');
        if ($posted_number !== null) {
            return $posted_number;
        }

        // If the vat number is empty then grab the current user info.
        if (MeprUtils::is_user_logged_in() && empty($usr)) {
            $usr = MeprUtils::get_currentuserinfo();
        }

        if (!empty($usr)) {
            $vnum = get_user_meta($usr->ID, 'mepr_vat_number', true);
            if (is_string($vnum) && !empty($vnum)) {
                return $vnum;
            }
        }

        return '';
    }

    /**
     * Render buttons for VAT CSV export.
     *
     * @param string $type The type of export (e.g., 'monthly').
     *
     * @return void
     */
    public function vat_csv_buttons($type = 'monthly')
    {
        // Download transactions with VAT country, business/consumer, and VAT number.
        $totals_url = MeprUtils::admin_url(
            'admin-ajax.php',
            ['export_report','mepr_reports_nonce'],
            [
                'action' => 'mepr_export_report',
                'export' => $type,
                'q'      => [
                    'var' => 'tax_class',
                    'val' => 'vat',
                ],
            ],
            true
        );

        $countries_url = MeprUtils::admin_url(
            'admin-ajax.php',
            ['export_vat_countries', 'mepr_vattaxes_nonce'],
            [
                'action' => 'mepr_vat_country_report',
                'export' => $type,
            ],
            true
        );

        ?>
    <a class="button" href="<?php echo esc_url($totals_url); ?>"><?php esc_html_e('Export VAT Totals', 'memberpress'); ?></a>
    <a class="button" href="<?php echo esc_url($countries_url); ?>"><?php esc_html_e('Export VAT by Country', 'memberpress'); ?></a>
        <?php
    }

    /**
     * Generate a CSV of VAT data by country.
     *
     * @return void
     */
    public function country_vat_csv()
    {
        check_ajax_referer('export_vat_countries', 'mepr_vattaxes_nonce');

        $type = (isset($_REQUEST['export']) && !empty($_REQUEST['export'])) ? sanitize_text_field(wp_unslash($_REQUEST['export'])) : 'monthly';

        if ($type === 'monthly') {
            $month = (isset($_REQUEST['month']) && !empty($_REQUEST['month'])) ? sanitize_text_field(wp_unslash($_REQUEST['month'])) : gmdate('n');
        } else {
            $month = false;
        }

        $year    = (isset($_REQUEST['year']) && !empty($_REQUEST['year'])) ? sanitize_text_field(wp_unslash($_REQUEST['year'])) : gmdate('Y');
        $product = (isset($_REQUEST['product']) && sanitize_text_field(wp_unslash($_REQUEST['product'])) !== 'all') ? sanitize_text_field(wp_unslash($_REQUEST['product'])) : 'all';

        $data = $this->get_country_vat_data($year, $month, $product);

        $countries = $this->get_vat_countries();
        for ($i = 0; $i < count($data); $i++) {
            if (isset($countries[$data[$i][__('Country Code', 'memberpress')]]['name'])) {
                $data[$i][__('Country', 'memberpress')] = $countries[$data[$i][__('Country Code', 'memberpress')]]['name'];
            } else {
                $data[$i][__('Country', 'memberpress')] = $data[$i][__('Country Code', 'memberpress')];
            }
        }

        $filename = sprintf(
            'memberpress%s-vat-by-country%s%s-for%s',
            "-{$type}",
            ($month ? "-{$month}" : ''),
            "-{$year}",
            "-{$product}"
        );

        MeprUtils::render_csv($data, $filename);
        exit();
    }

    /**
     * Get VAT tax data collected by country per month.
     *
     * @param integer|boolean $year    The year to get data for.
     * @param integer|boolean $month   The month to get data for.
     * @param string|integer  $product The product ID or 'all' for all products.
     *
     * @return array Array of VAT data by country.
     */
    public function get_country_vat_data($year = false, $month = false, $product = 'all')
    {
        global $wpdb;

        $use_month   = $month ? 1 : 0;
        $use_year    = $year ? 1 : 0;
        $use_product = (isset($product) && !empty($product) && $product !== 'all') ? 1 : 0;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT um.meta_value AS %i,
                        SUM(CASE WHEN tr.amount > 0
                            THEN tr.tax_amount
                                * (CASE WHEN tr.amount_primary > 0 THEN tr.amount_primary ELSE tr.amount END)
                                / tr.amount
                            ELSE tr.tax_amount END) AS %i
                   FROM %i AS tr
                  INNER JOIN %i AS um
                     ON um.user_id = tr.user_id
                    AND um.meta_key = \'mepr-address-country\'
                  WHERE tr.tax_class = \'vat\'
                    AND tr.txn_type = %s
                    AND tr.status = %s
                    AND (%d = 0 OR MONTH(created_at) = %d)
                    AND (%d = 0 OR YEAR(created_at) = %d)
                    AND (%d = 0 OR product_id = %d)
                  GROUP BY um.meta_value',
                __('Country Code', 'memberpress'),
                __('Total', 'memberpress'),
                $wpdb->mepr_transactions,
                $wpdb->usermeta,
                MeprTransaction::$payment_str,
                MeprTransaction::$complete_str,
                $use_month,
                (int) $month,
                $use_year,
                (int) $year,
                $use_product,
                (int) $product
            ),
            ARRAY_A
        );
    }

    /**
     * Determine whether to use customer address for VAT tax calculation.
     * VAT tax always uses the customer address now.
     *
     * @param boolean  $use Current value of whether to use customer address.
     * @param MeprUser $usr The user object.
     *
     * @return boolean True if customer address should be used, false otherwise.
     */
    public function use_customer_address($use, $usr)
    {
        $countries        = $this->get_vat_countries();
        $customer_country = $usr->address('country');

        if (isset($countries[$customer_country])) {
            return true;
        } else {
            return $use;
        }
    }

    /**
     * Render extra profile fields for VAT.
     *
     * @param MeprUser $usr The user object.
     *
     * @return void
     */
    public function extra_profile_fields($usr)
    {
        $tax_rate = $usr->tax_rate();

        // We're showing these regardless.
        $ctype = self::get_customer_type($usr);
        $vnum  = self::get_vat_number($usr);
        MeprView::render('/admin/taxes/vat_profile_fields', get_defined_vars());
    }

    /**
     * Validate extra profile fields for VAT.
     *
     * @param WP_Error $errors The errors object.
     * @param boolean  $update Whether this is an update.
     * @param WP_User  $user   The user object.
     */
    public function validate_extra_profile_fields($errors, $update, $user)
    {
        if (MeprUtils::is_logged_in_and_an_admin()) {
            if ($update === false) {
                return $errors;
            }

            $ctype   = self::get_customer_type($user);
            $vnum    = self::get_vat_number($user);
            $country = get_user_meta($user->ID, 'mepr-address-country', true);

            if ($ctype === 'business' && !empty($vnum) && !empty($country) && !$this->vat_number_is_valid($vnum, $country)) {
                $errors->add('mepr_vat_number', __('VAT number is invalid', 'memberpress'));
            }
        }
    }

    /**
     * Save extra profile fields for VAT.
     *
     * A change to either field flags a gateway billing sync: the VAT
     * number and the customer type both feed the gateway customer's tax
     * ID, so a stale value means the wrong reverse-charge treatment on
     * the next renewal.
     *
     * @param integer $user_id The user ID.
     *
     * @return void
     */
    public function save_extra_profile_fields($user_id)
    {
        check_admin_referer('update-user_' . $user_id);

        if (MeprUtils::is_logged_in_and_an_admin()) {
            $changed = false;

            if (isset($_POST['mepr_vat_number'])) {
                $changed = update_user_meta($user_id, 'mepr_vat_number', wp_slash(sanitize_text_field(wp_unslash($_POST['mepr_vat_number'])))) !== false;
            }

            if (isset($_POST['mepr_vat_customer_type'])) {
                $changed = update_user_meta($user_id, 'mepr_vat_customer_type', wp_slash(sanitize_text_field(wp_unslash($_POST['mepr_vat_customer_type'])))) !== false || $changed;
            }

            if ($changed) {
                MeprUsersCtrl::mark_billing_sync_needed($user_id);
            }
        }
    }

    /**
     * Return an array of EU/UK VAT country codes (ISO 3166-1 alpha-2).
     *
     * Public wrapper around the private get_vat_countries() method so callers
     * (e.g. MeprCartCheckoutCtrl) can inline the country list for frontend JS
     * without using Reflection.
     *
     * @return array Indexed array of country codes, e.g. ['AT', 'BE', 'BG', ...].
     */
    public function get_vat_country_codes(): array
    {
        return array_keys($this->get_vat_countries());
    }

    /**
     * Get the list of VAT countries.
     *
     * @return array The list of VAT countries.
     */
    private function get_vat_countries()
    {
        $mepr_options = MeprOptions::fetch();

        $moss_country = get_option('mepr_vat_country');
        $countries    = require(MEPR_DATA_PATH . '/taxes/vat_countries.php');

        return $countries;
    }

    /**
     * Determine if VAT calculation is possible.
     *
     * @return boolean True if possible, false otherwise.
     */
    private function vat_calc_possible()
    {
        $mepr_options = MeprOptions::fetch();
        global $post;

        // Remove VAT Inputs on Tax-Exempt Memberships.
        $prd = MeprProduct::is_product_page($post);
        if (false !== $prd) {
            if ($prd->ID && $prd->is_tax_exempt()) {
                return false;
            }
        }

        return (!MeprUtils::is_user_logged_in() ||
            ($mepr_options->show_fields_logged_in_purchases &&
             $mepr_options->show_address_fields &&
             $mepr_options->require_address_fields));
    }

    /**
     * Check if a VAT removal rule is valid.
     *
     * @param boolean $is_valid_vat  Whether the VAT is valid.
     * @param string  $customer_type The customer type.
     * @param string  $vat_country   The VAT country.
     * @param string  $usr_country   The user country.
     *
     * @return boolean True if valid, false otherwise.
     */
    private function is_valid_vat_removal_rule($is_valid_vat, $customer_type, $vat_country, $usr_country)
    {
        if (!$is_valid_vat) {
            return false;
        }

        if ($customer_type !== 'business') {
            return false;
        }

        if (!MeprTransactionsHelper::is_charging_business_net_price()) {
            return false;
        }

        $vat_countries = $this->get_vat_countries();

        if (!array_key_exists($vat_country, $vat_countries)) {
            return false;
        }

        if (empty($usr_country) || !array_key_exists($usr_country, $vat_countries)) {
            return false;
        }

        // VAT is charged if Customer is a business with a valid VAT number, but the merchant and customer are both from the same country.
        if ($usr_country === $vat_country) {
            return false;
        }

        return true;
    }

    /**
     * Remove the VAT portion from the given price, if charging net price with a valid VAT number.
     *
     * The rate's vat_removal flag comes from the mepr_find_tax_rate chain —
     * the legacy VAT tables, or the Stripe Tax preview when Stripe Tax is
     * enabled — and is set only when the removal treatment applies. The
     * removal reads that flag alongside the net-price gates and strips the
     * VAT from the inclusive price. Under automatic tax, Stripe
     * reverse-charges 0% on the net price this filter produces, so the
     * customer pays exactly the net amount.
     *
     * @param string      $price The price.
     * @param MeprProduct $prd   The product object.
     * @param MeprUser    $usr   The user object.
     *
     * @return string The updated price.
     */
    public function maybe_apply_vat_removal($price, $prd, $usr)
    {
        $mepr_options = MeprOptions::fetch();

        if (
            get_option('mepr_calculate_taxes') &&
            $mepr_options->attr('tax_calc_type') === 'inclusive' &&
            get_option('mepr_vat_enabled') &&
            MeprTransactionsHelper::is_charging_business_net_price()
        ) {
            $tax_rate = $usr->tax_rate($prd->ID);

            if ($tax_rate->customer_type === 'business' && $tax_rate->vat_removal) {
                // MeprUser::calculate_tax_from_gross() owns the strip:
                // under VAT removal its total is the net price (clamped to
                // the minimum charge and left at the gross when no reversal
                // applies), so the charged base price always matches the
                // booked figures.
                list(, $price) = $usr->calculate_tax_from_gross((float) $price, 2, (int) $prd->ID);
            }
        }

        return $price;
    }
}
