<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprTaxRate extends MeprBaseModel
{
    /**
     * The customer type.
     *
     * @var string
     */
    public $customer_type = 'customer';

    /**
     * The reverse-charge flag: this rate's VAT is reverse-charged to the
     * customer rather than collected, so no tax is charged and the would-be
     * rate is carried in tax_rate for display. The umbrella flag for every
     * reverse-charge case (a qualifying business customer whose supply is
     * reverse-charged), whether or not the price is stripped;
     * MeprUser::calculate_tax() collects no tax when it is set.
     *
     * @var boolean
     */
    public $reverse_charge = false;

    /**
     * The VAT-removal flag: a reverse-charge that additionally strips the
     * would-be VAT from the advertised price (vat_removal implies
     * reverse_charge).
     *
     * Set if and only if the removal treatment applies — inclusive pricing
     * with the charge-businesses-net-price option on and a qualifying
     * business customer (every engine gates on
     * MeprTransactionsHelper::is_charging_business_net_price()). Consumers:
     * MeprUser::calculate_tax() books the removed VAT as
     * tax_reversal_amount, and MeprVatTaxCtrl::maybe_apply_vat_removal()
     * strips it from the advertised price.
     *
     * @var boolean
     */
    public $vat_removal = false;

    /**
     * The components behind a blended automatic-tax rate: compound
     * jurisdictions levy several percentages on one sale (a federal plus
     * a provincial component, for example); others carry a single
     * component. Stripe rounds each component's tax half away from zero
     * before summing, so estimate math with components present must round
     * per component to match the charged amounts. Empty on rate-based
     * engines, which keep the blended rounding.
     *
     * @var MeprTaxRateComponent[]
     */
    public array $components = [];

    /**
     * Constructor for the MeprTaxRate class.
     *
     * @param mixed $obj Optional object or ID to initialize the tax rate.
     */
    public function __construct($obj = null)
    {
        $this->initialize(
            [
                'id'           => 0,
                'tax_country'  => '',
                'tax_state'    => '',
                'tax_rate'     => 0.00,
                'tax_desc'     => '',
                'tax_priority' => 0,
                'tax_compound' => 0,
                'tax_shipping' => 1,
                'tax_order'    => 0,
                'tax_class'    => 'standard',
                'cities'       => [],
                'postcodes'    => [],
            ],
            $obj
        );

        if (is_int($obj) && $obj > 0) {
            $this->rec->cities    = [];
            $this->rec->postcodes = [];

            $locations = self::get_locations_by_tax_rate($this->id);

            if (is_array($locations) && !empty($locations)) {
                foreach ($locations as $location) {
                    if ($location->location_type === 'city') {
                        $this->rec->cities[] = $location->location_code;
                    } elseif ($location->location_type === 'postcode') {
                        $this->rec->postcodes[] = $location->location_code;
                    }
                }
            }
        }
    }

    /**
     * Compute the tax an amount carries under a set of rate components:
     * each component's tax rounds half away from zero at the requested
     * precision and the rounded components are summed (Stripe Tax's
     * measured arithmetic). The single convention behind every
     * per-component tax and reversal figure; the 6-decimal pre-round makes
     * half-cent ties exact before PHP's round() resolves them away from
     * zero.
     *
     * @param  float                           $amount       The net amount the components apply to.
     * @param  array<int,MeprTaxRateComponent> $components   The rate components.
     * @param  integer                         $num_decimals The number of decimals.
     * @return float The component-rounded tax.
     */
    public static function component_tax(float $amount, array $components, int $num_decimals = 2): float
    {
        $tax_amount = 0.00;

        foreach ($components as $component) {
            $tax_amount += round(round($amount * ($component->percentage / 100.00), 6), $num_decimals);
        }

        return round($tax_amount, $num_decimals);
    }

    /**
     * Compute the tax an amount carries at a single blended rate, settling
     * a tie at the last decimal with the given mode: half up for the tax on
     * a net price, as Stripe rounds an exclusive price, and half down for
     * the tax carved out of a gross, which rounds the net half up, as Stripe
     * splits an inclusive price. The single owner of every rate-based tax
     * figure.
     *
     * @param  float   $amount       The net amount the rate applies to.
     * @param  float   $rate         The tax rate percentage.
     * @param  integer $num_decimals The number of decimals.
     * @param  integer $rounding     PHP_ROUND_HALF_UP or PHP_ROUND_HALF_DOWN.
     * @return float The rounded tax.
     */
    public static function blended_tax(float $amount, float $rate, int $num_decimals, int $rounding): float
    {
        $tax_raw = $amount * ($rate / 100.00);

        // PHP 8.4+ rounds the float as stored, so a tie stored a hair off
        // rounds the wrong way in either mode; settling the product to 6
        // decimals first keeps the tie exact.
        if (PHP_VERSION_ID >= 80400) {
            $tax_raw = round($tax_raw, 6);
        }

        return round($tax_raw, $num_decimals, $rounding);
    }

    /**
     * Magic handler for the deprecated 'reversal' attribute.
     *
     * The VAT-removal flag was historically named 'reversal'; reads and
     * writes under the old name map onto `$vat_removal` so existing
     * mepr_find_tax_rate listeners keep working. A truthy write raises
     * `$reverse_charge` too, because vat_removal implies reverse_charge
     * at every setter: a legacy listener's rate would otherwise reach
     * set_gross() with the percent-zero gate open and strip VAT a second
     * time from an already-net gross. A falsy write leaves the umbrella
     * standing, since reverse-charge exists without removal.
     *
     * @param  string $mgm The magic method (get, set, or isset).
     * @param  mixed  $val The value being set.
     * @return boolean|null
     */
    protected function mgm_reversal(string $mgm, $val = ''): ?bool
    {
        _doing_it_wrong('MeprTaxRate::$reversal', 'Use MeprTaxRate::$vat_removal instead.', '1.12.18');

        switch ($mgm) {
            case 'get':
                return $this->vat_removal;
            case 'set':
                $this->vat_removal = (bool) $val;

                if ($this->vat_removal) {
                    $this->reverse_charge = true;
                }

                return $this->vat_removal;
            case 'isset':
                return true;
        }

        return null;
    }

    /**
     * Retrieves a single tax rate by ID.
     *
     * @param integer $id          The ID of the tax rate.
     * @param string  $return_type The return type (default: OBJECT).
     *
     * @return mixed The tax rate object or array.
     */
    public static function get_one($id, $return_type = OBJECT)
    {
        $mepr_db = new MeprDb();
        $args    = compact('id');
        return $mepr_db->get_one_record($mepr_db->tax_rates, $args, $return_type);
    }

    /**
     * Retrieves locations associated with a tax rate.
     *
     * @param integer $tax_rate_id The ID of the tax rate.
     * @param string  $return_type The return type (default: OBJECT).
     *
     * @return mixed The locations associated with the tax rate.
     */
    public static function get_locations_by_tax_rate($tax_rate_id, $return_type = OBJECT)
    {
        $mepr_db = new MeprDb();
        $args    = compact('tax_rate_id');
        return $mepr_db->get_records($mepr_db->tax_rate_locations, $args, '', '', $return_type);
    }

    /**
     * Finds a tax rate based on provided arguments.
     *
     * @param array  $args        The arguments for finding the tax rate.
     * @param string $return_type The return type (default: OBJECT).
     *
     * @return MeprTaxRate The found tax rate.
     */
    public static function find_rate($args, $return_type = OBJECT)
    {
        global $wpdb;

        // Get product ID if there is data from webhook.
        $prd_id = !empty($args['prd_id']) ? (int) $args['prd_id'] : 0;

        if (empty($prd_id)) {
            $prd_id = (int) ($_POST['mepr_product_id'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only product lookup selecting the tax class.
        }

        $prd = new MeprProduct($prd_id);

        if ($prd && isset($prd->tax_class) && !empty($prd->tax_class)) {
            $args['tax_class'] = $prd->tax_class;
        }

        $defaults = [
            'street'    => '',
            'country'   => '',
            'state'     => '',
            'city'      => '',
            'postcode'  => '',
            'tax_class' => 'standard',
            'user'      => null,
        ];

        $args = wp_parse_args($args, $defaults);

        extract($args, EXTR_SKIP);

        // Just return defaults.
        if (!$country) {
            return new MeprTaxRate();
        }

        $clean_postcode = strtoupper(MeprUtils::clean($postcode));
        $clean_city     = strtoupper(MeprUtils::clean($city));

        // Wildcard tokens: admin shows blank postcode/city as "*", and some stored rows use
        // literal "*" or "" for "all". Always keep those tokens so a concrete customer
        // postcode/city still matches the wildcard rate (cart checkout AJAX regression).
        $valid_postcodes = ['*', '', $clean_postcode];

        // Work out possible valid wildcard postcodes (e.g. PE* for PE12 3AB).
        $wildcard_postcode = $clean_postcode;
        $postcode_length   = strlen($clean_postcode);

        for ($i = 0; $i < $postcode_length; $i++) {
            $wildcard_postcode = substr($wildcard_postcode, 0, -1);
            $valid_postcodes[] = $wildcard_postcode . '*';
        }

        $valid_postcodes = array_values(array_unique($valid_postcodes));
        $valid_cities    = array_values(array_unique(['*', '', $clean_city]));

        // Attempt to cache the rate for a day using transients. The cache version in the key
        // changes whenever rates are saved or deleted, so stale matches are never read.
        $rate_transient_key = 'mepr_tax_rate_id_' . md5(sprintf('%s+%s+%s+%s+%s+%s', $country, $state, $city, implode(',', $valid_postcodes), $tax_class, self::get_cache_version()));
        $tax_rate           = get_transient($rate_transient_key);

        if (!$tax_rate instanceof MeprTaxRate) {
            // Prepare the parameters array.
            $prepare_params = array_merge(
                [
                    $wpdb->mepr_tax_rates,
                    $wpdb->mepr_tax_rate_locations,
                    $wpdb->mepr_tax_rate_locations,
                    strtoupper($country),
                    strtoupper($state),
                    strtolower($tax_class),
                ],
                $valid_postcodes, // First postcode IN clause.
                $valid_cities, // First city IN clause.
                $valid_cities, // Second city IN clause.
                $valid_postcodes // Second postcode IN clause.
            );

            $found_rates = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
                "SELECT txr.*, pc.location_code AS postcode, ct.location_code AS city
          FROM %i AS txr
          LEFT JOIN %i AS pc
            ON pc.tax_rate_id=txr.id
           AND pc.location_type='postcode'
          LEFT JOIN %i AS ct
            ON ct.tax_rate_id=txr.id
           AND ct.location_type='city'
         WHERE txr.tax_country IN ( %s, '' )
           AND txr.tax_state IN ( %s, '' )
           AND txr.tax_class = %s
           AND ((
                pc.location_code IN (" . implode(', ', array_fill(0, count($valid_postcodes), '%s')) . ')
                AND ct.location_code IN (' . implode(', ', array_fill(0, count($valid_cities), '%s')) . ')
             ) OR (
                pc.location_code IS NULL
                AND ct.location_code IN (' . implode(', ', array_fill(0, count($valid_cities), '%s')) . ')
             ) OR (
                pc.location_code IN (' . implode(', ', array_fill(0, count($valid_postcodes), '%s')) . ')
                AND ct.location_code IS NULL
             ) OR (
                pc.location_code IS NULL
                AND ct.location_code IS NULL
             ) ) ORDER BY txr.tax_priority, txr.tax_order',
                ...$prepare_params
            ));

            if (!empty($found_rates)) {
                $tax_rate = new MeprTaxRate($found_rates[0]->id);
            } else {
                $tax_rate = new MeprTaxRate();
            }

            $tax_rate = MeprHooks::apply_filters('mepr_found_tax_rate', $tax_rate, $country, $state, $postcode, $city, $street, $user);

            if ($tax_rate instanceof MeprTaxRate) {
                set_transient($rate_transient_key, $tax_rate, DAY_IN_SECONDS);
            } else {
                $tax_rate = new MeprTaxRate();
            }
        }

        return MeprHooks::apply_filters('mepr_find_tax_rate', $tax_rate, $country, $state, $postcode, $city, $street, $user, $prd_id);
    }

    /**
     * Retrieves the count of tax rates.
     *
     * @return integer The count of tax rates.
     */
    public static function get_count()
    {
        $mepr_db = new MeprDb();
        return $mepr_db->get_count($mepr_db->tax_rates);
    }

    /**
     * Retrieves all tax rates.
     *
     * Location codes are grouped in PHP rather than with GROUP_CONCAT ... SEPARATOR,
     * which is MySQL only, so any separator works on every database engine.
     *
     * @param string $separator   The separator for concatenating location codes.
     * @param string $return_type One of OBJECT (list of objects), OBJECT_K (objects keyed by
     *                            tax rate ID), ARRAY_A (list of associative arrays) or
     *                            ARRAY_N (list of numerically indexed arrays).
     *
     * @return array The list of all tax rates.
     */
    public static function get_all($separator = ',', $return_type = OBJECT)
    {
        global $wpdb;

        $tax_rates = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i', $wpdb->mepr_tax_rates), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $locations = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                'SELECT DISTINCT tax_rate_id, location_type, location_code
                   FROM %i
                  WHERE location_type IN (%s, %s)
                  ORDER BY location_code',
                $wpdb->mepr_tax_rate_locations,
                'postcode',
                'city'
            )
        );

        $codes = [];
        foreach ((array) $locations as $location) {
            $codes[$location->tax_rate_id][$location->location_type][] = $location->location_code;
        }

        foreach ($tax_rates as $key => $tax_rate) {
            $rate_codes = $codes[$tax_rate['id']] ?? [];

            $tax_rates[$key]['postcodes'] = isset($rate_codes['postcode']) ? implode($separator, $rate_codes['postcode']) : null;
            $tax_rates[$key]['cities']    = isset($rate_codes['city']) ? implode($separator, $rate_codes['city']) : null;
        }

        usort($tax_rates, function ($a, $b) {
            foreach (['tax_country', 'tax_state', 'postcodes', 'cities'] as $column) {
                $order = strcasecmp((string) $a[$column], (string) $b[$column]);

                if ($order !== 0) {
                    return $order;
                }
            }

            return 0;
        });

        if ($return_type === ARRAY_A) {
            return $tax_rates;
        }

        if ($return_type === ARRAY_N) {
            return array_map('array_values', $tax_rates);
        }

        $tax_rates = array_map(function ($tax_rate) {
            return (object) $tax_rate;
        }, $tax_rates);

        if ($return_type === OBJECT_K) {
            return array_column($tax_rates, null, 'id');
        }

        return $tax_rates;
    }

    /**
     * Destroys all tax rates and clears related transients.
     *
     * @return void
     */
    public static function destroy_all()
    {
        global $wpdb;
        $tax_rates = self::get_all();

        foreach ($tax_rates as $tr) {
            $obj = new MeprTaxRate($tr->id);
            $obj->destroy();
        }

        // Remove the stored transients too, not just invalidate them.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            $wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, '%_mepr_tax_rate_id_%')
        );
    }

    /**
     * Stores the tax rate in the database.
     *
     * @return mixed The ID of the stored tax rate.
     */
    public function store()
    {
        $this->prepare_fields();

        $mepr_db            = new MeprDb();
        $create_update_vals = $vals = (array)$this->rec;

        if (isset($create_update_vals['cities'])) {
            unset($create_update_vals['cities']);
        }

        if (isset($create_update_vals['postcodes'])) {
            unset($create_update_vals['postcodes']);
        }

        $this->destroy_locations_by_tax_rate();

        if (isset($this->id) && !is_null($this->id) && (int)$this->id > 0) {
            MeprHooks::apply_filters('mepr_tax_rate_update', $mepr_db->update_record($mepr_db->tax_rates, $this->id, $create_update_vals), $create_update_vals);
        } else {
            $this->id = MeprHooks::apply_filters('mepr_tax_rate_create', $mepr_db->create_record($mepr_db->tax_rates, $create_update_vals, false), $create_update_vals);
        }

        $locations = [
            'cities'    => 'city',
            'postcodes' => 'postcode',
        ];
        foreach ($locations as $col => $location) {
            if (isset($vals[$col]) && is_array($vals[$col])) {
                $this->import_locations($this->id, $location, $vals[$col]);
            }
        }

        self::clear_cache();

        return MeprHooks::apply_filters('mepr_tax_rate_store', $this->id, $vals);
    }

    /**
     * Imports tax rates from an array of rows.
     * country code, state code, postcodes, cities, rate, tax name, #priority, #compound, #shipping, #tax class
     *
     * @param array $rows The rows to import.
     *
     * @return void
     */
    public static function import($rows)
    {
        if (!empty($rows) && is_array($rows)) {
            foreach ($rows as $row) {
                self::import_row($row);
            }
        }
    }

    // TODO: Throw some exceptions on error.
    /**
     * Imports a tax rate row.
     *
     * @param array $row The row to import.
     *
     * @return void
     */
    private static function import_row($row)
    {
        $tax_rate_info = [
            'tax_country'  => MeprUtils::clean($row['tax_country']),
            'tax_state'    => MeprUtils::clean($row['tax_state']),
            'tax_rate'     => (float)trim(str_replace('%', '', str_replace(',', '.', $row['tax_rate']))),
            'tax_desc'     => trim($row['tax_desc']),
            'tax_priority' => isset($row['tax_priority']) ? $row['tax_priority'] : '',
            'tax_compound' => isset($row['tax_compound']) ? $row['tax_compound'] : '',
            'tax_shipping' => isset($row['tax_shipping']) ? $row['tax_shipping'] : '',
            // 'tax_order' => 0,
            'tax_class'    => ((isset($row['tax_class']) && !empty($row['tax_class'])) ? $row['tax_class'] : 'standard'),
        ];

        $locations = ['cities', 'postcodes'];
        foreach ($locations as $col) {
            if (isset($row[$col])) {
                $val = trim(MeprUtils::clean($row[$col]));
                if ($val === '*' || empty($val)) {
                    $tax_rate_info[$col] = [];
                } else {
                    $tax_rate_info[$col] = explode(';', preg_replace('#\s*;\s*#', ';', $val));
                }
            }
        }

        $tax_rate = new MeprTaxRate();
        $tax_rate->load_from_array($tax_rate_info);
        $tax_rate->store();
    }

    /**
     * Destroys the tax rate and its associated locations.
     *
     * @return mixed The result of the destruction process.
     */
    public function destroy()
    {
        $mepr_db = new MeprDb();
        $id      = $this->id;
        $args    = compact('id');
        $this->destroy_locations_by_tax_rate();
        $result = $mepr_db->delete_records($mepr_db->tax_rates, $args);
        self::clear_cache();
        return MeprHooks::apply_filters('mepr_tax_rate_destroy', $result, $args);
    }

    /**
     * Gets the version used in the find_rate() transient keys.
     *
     * @return string The cache version.
     */
    public static function get_cache_version()
    {
        return (string) get_option('mepr_tax_rates_cache_version', '0');
    }

    /**
     * Invalidates the cached find_rate() matches so the next lookup reads the current rates.
     *
     * Changing the version in the transient key works with persistent object caches too,
     * where transients aren't stored in the options table.
     *
     * @return void
     */
    public static function clear_cache()
    {
        update_option('mepr_tax_rates_cache_version', uniqid('', true), true);
    }

    /**
     * Imports locations for a tax rate.
     *
     * @param integer $tax_rate_id The ID of the tax rate.
     * @param string  $type        The type of location (e.g., 'city', 'postcode').
     * @param array   $locations   The locations to import.
     *
     * @return void
     */
    public static function import_locations($tax_rate_id, $type, $locations)
    {
        $mepr_db = new MeprDb();
        foreach ($locations as $location) {
            $location = trim((string) $location);
            // "*" / blank mean "all" — store no location row (NULL join matches any value).
            if ($location === '' || $location === '*') {
                continue;
            }
            $vals = [
                'location_code' => $location,
                'location_type' => $type,
                'tax_rate_id'   => $tax_rate_id,
            ];
            MeprHooks::apply_filters('mepr_tax_rate_location_create', $mepr_db->create_record($mepr_db->tax_rate_locations, $vals, false), $vals);
        }
    }

    /**
     * Destroys locations associated with a tax rate.
     *
     * @return mixed The result of the destruction process.
     */
    public function destroy_locations_by_tax_rate()
    {
        $mepr_db     = new MeprDb();
        $tax_rate_id = $this->id;
        $args        = compact('tax_rate_id');
        return MeprHooks::apply_filters('mepr_tax_rate_locations_destroy', $mepr_db->delete_records($mepr_db->tax_rate_locations, $args), $args);
    }

    /**
     * Prepares fields for storing the tax rate.
     *
     * @return void
     */
    private function prepare_fields()
    {
        $this->tax_country = MeprUtils::clean(strtoupper($this->tax_country));
        $this->tax_country = $this->tax_country === '*' ? '' : $this->tax_country;

        $this->tax_state = MeprUtils::clean(strtoupper($this->tax_state));
        $this->tax_state = $this->tax_state === '*' ? '' : $this->tax_state;

        foreach ($this->postcodes as $i => $postcode) {
            $postcode = trim(MeprUtils::clean($postcode));
            // "*" / blank = all postcodes; do not persist a location row for them.
            if ($postcode === '*' || $postcode === '') {
                unset($this->rec->postcodes[$i]);
                continue;
            }
            $this->rec->postcodes[$i] = MeprUtils::clean(strtoupper($postcode));
        }
        $this->rec->postcodes = array_values($this->rec->postcodes);

        foreach ($this->cities as $i => $city) {
            $city = trim(MeprUtils::clean($city));
            if ($city === '*' || $city === '') {
                unset($this->rec->cities[$i]);
                continue;
            }
            $this->rec->cities[$i] = MeprUtils::clean(strtoupper($city));
        }
        $this->rec->cities = array_values($this->rec->cities);
    }
}
