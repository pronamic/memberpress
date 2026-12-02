<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprCoupon extends MeprCptModel
{
    /**
     * Meta key for storing whether the coupon can be used on upgrades and downgrades.
     *
     * @var string
     */
    public static $use_on_upgrades_downgrades_str = '_mepr_coupons_use_on_upgrades_downgrades';

    /**
     * Meta key for storing whether the coupon can be used on upgrades and downgrades if already used in the same group.
     *
     * @var string
     */
    public static $use_on_ud_if_already_used_str = '_mepr_coupons_use_on_ud_if_already_used';

    /**
     * Meta key for storing the specific other coupons that will allow the coupon to be used.
     *
     * @var string
     */
    public static $use_if_specific_coupons_str = '_mepr_coupons_use_if_specific_coupons';

    /**
     * Meta key for storing whether the coupon can be used if other coupons were used.
     *
     * @var string
     */
    public static $use_if_other_coupon_used_str = '_mepr_coupons_use_if_other_coupon_used';

    /**
     * Meta key for storing whether the coupon has a start date.
     *
     * @var string
     */
    public static $should_start_str = '_mepr_coupons_should_start';

    /**
     * Meta key for storing whether the coupon has an expiry date.
     *
     * @var string
     */
    public static $should_expire_str = '_mepr_coupons_should_expire';

    /**
     * Meta key for storing the coupon start date timestamp.
     *
     * @var string
     */
    public static $starts_on_str = '_mepr_coupons_starts_on';

    /**
     * Meta key for storing the coupon expiry date timestamp.
     *
     * @var string
     */
    public static $expires_on_str = '_mepr_coupons_expires_on';

    /**
     * Meta key for storing the coupon usage count.
     *
     * @var string
     */
    public static $usage_count_str = '_mepr_coupons_usage_count';

    /**
     * Meta key for storing the maximum usage amount for the coupon.
     *
     * @var string
     */
    public static $usage_amount_str = '_mepr_coupons_usage_amount';

    /**
     * Meta key for the per-cart cap on discounted units (0 = all). Cart-only (#3647).
     *
     * @var string
     */
    public static $limit_usage_to_x_items_str = '_mepr_coupons_limit_usage_to_x_items';

    /**
     * Meta key for which items win a capped discount: lowest|highest value first. Cart-only (#3647).
     *
     * @var string
     */
    public static $multi_item_discount_order_str = '_mepr_coupons_multi_item_discount_order';

    /**
     * Meta key for storing the coupon discount type.
     *
     * @var string
     */
    public static $discount_type_str = '_mepr_coupons_discount_type';

    /**
     * Meta key for storing the coupon discount mode.
     *
     * @var string
     */
    public static $discount_mode_str = '_mepr_coupons_discount_mode';

    /**
     * Meta key for storing the coupon discount amount.
     *
     * @var string
     */
    public static $discount_amount_str = '_mepr_coupons_discount_amount';

    /**
     * Meta key for storing the products the coupon is valid.
     *
     * @var string
     */
    public static $valid_products_str = '_mepr_coupons_valid_products';

    /**
     * Meta key for storing the trial period days for the coupon.
     *
     * @var string
     */
    public static $trial_days_str = '_mepr_coupons_trial_days';

    /**
     * Meta key for storing the trial amount for the coupon.
     *
     * @var string
     */
    public static $trial_amount_str = '_mepr_coupons_trial_amount';

    /**
     * Meta key for storing the last run time of coupon expiration check.
     *
     * @var string
     */
    public static $last_run_str = 'mepr_coupons_expire_last_run';

    /**
     * Meta key for the coupon nonce.
     *
     * @var string
     */
    public static $nonce_str = 'mepr_coupons_nonce';

    /**
     * Meta key for storing the start month of the coupon.
     *
     * @var string
     */
    public static $starts_on_month_str = 'mepr_coupons_start_month';

    /**
     * Meta key for storing the start day of the coupon.
     *
     * @var string
     */
    public static $starts_on_day_str = 'mepr_coupons_start_day';

    /**
     * Meta key for storing the start year of the coupon.
     *
     * @var string
     */
    public static $starts_on_year_str = 'mepr_coupons_start_year';

    /**
     * Meta key for storing the start hour of the coupon.
     *
     * @var string
     */
    public static $starts_on_hour_str = 'mepr_coupons_start_hour';

    /**
     * Meta key for storing the start minute of the coupon.
     *
     * @var string
     */
    public static $starts_on_minute_str = 'mepr_coupons_start_minute';

    /**
     * Meta key for storing the expiry month of the coupon.
     *
     * @var string
     */
    public static $expires_on_month_str = 'mepr_coupons_ex_month';

    /**
     * Meta key for storing the expiry day of the coupon.
     *
     * @var string
     */
    public static $expires_on_day_str = 'mepr_coupons_ex_day';

    /**
     * Meta key for storing the expiry year of the coupon.
     *
     * @var string
     */
    public static $expires_on_year_str = 'mepr_coupons_ex_year';

    /**
     * Meta key for storing the expiry hour of the coupon.
     *
     * @var string
     */
    public static $expires_on_hour_str = 'mepr_coupons_ex_hour';

    /**
     * Meta key for storing the expiry minute of the coupon.
     *
     * @var string
     */
    public static $expires_on_minute_str = 'mepr_coupons_ex_minute';

    /**
     * Meta key for storing the expiry timezone of the coupon.
     *
     * @var string
     */
    public static $expires_on_timezone_str = '_mepr_coupons_expire_timezone';

    /**
     * Meta key for storing the start timezone of the coupon.
     *
     * @var string
     */
    public static $start_on_timezone_str = '_mepr_coupons_start_timezone';

    /**
     * Meta key for storing the first payment discount type.
     *
     * @var string
     */
    public static $first_payment_discount_type_str = '_mepr_coupons_first_payment_discount_type';

    /**
     * Meta key for storing the first payment discount amount.
     *
     * @var string
     */
    public static $first_payment_discount_amount_str = '_mepr_coupons_first_payment_discount_amount';

    /**
     * Meta key for storing the per-user usage count limit.
     *
     * @var string
     */
    public static $usage_per_user_count_str = '_mepr_coupons_usage_per_user_count';

    /**
     * Meta key for storing the per-user usage count timeframe.
     *
     * @var string
     */
    public static $usage_per_user_count_timeframe_str = '_mepr_coupons_usage_per_user_count_timeframe';

    /**
     * Meta key for storing the membership specific discounts.
     *
     * @var string
     */
    public static $is_membership_specific_str = '_mepr_coupons_is_membership_specific';

    /**
     * Meta key for storing the membership specific discounts.
     *
     * @var string
     */
    public static $membership_specific_str = '_mepr_coupons_membership_specific';

    /**
     * Custom post type name for coupons.
     *
     * @var string
     */
    public static $cpt = 'memberpresscoupon';

    /**
     * Available discount types for coupons.
     *
     * @var array
     */
    public $discount_types;

    /**
     * Available timeframe types for per-user coupon usage.
     *
     * @var array
     */
    public $timeframe_types;

    /**
     * Cached queries for the coupon.
     *
     * @var array
     */
    private static $cached_queries = [];

    /**
     * Per-request code-lookup memo for get_one_from_code().
     *
     * @var array
     */
    private static $code_cache = [];

    /**
     * Constructor for the MeprCoupon class.
     *
     * @param mixed $obj Optional. The object to initialize the coupon with.
     */
    public function __construct($obj = null)
    {
        $this->discount_types                     = ['percent', 'dollar'];
        $this->usage_on_upgrades_downgrades_types = array_keys(MeprCouponsHelper::get_usage_on_upgrades_downgrades_types());
        $this->usage_if_other_coupon_used_types   = array_keys(MeprCouponsHelper::get_usage_if_other_coupon_used_types());

        $this->timeframe_types = MeprCouponsHelper::get_available_time_frame();
        $this->load_cpt(
            $obj,
            self::$cpt,
            [
                'use_on_upgrades_downgrades'     => 'none',
                'use_on_ud_if_already_used'      => false,
                'use_if_other_coupon_used'       => 'unset',
                'use_if_specific_coupons'        => [],
                'should_start'                   => false,
                'should_expire'                  => false,
                'starts_on'                      => null,
                'expires_on'                     => null,
                'usage_count'                    => 0,
                'usage_amount'                   => 0,
                'limit_usage_to_x_items'         => 0,
                'multi_item_discount_order'      => 'lowest',
                'discount_type'                  => 'percent',
                'discount_amount'                => 0.00,
                'first_payment_discount_type'    => 'percent',
                'first_payment_discount_amount'  => 0.00,
                'valid_products'                 => [],
                'discount_mode'                  => 'standard',
                'trial_days'                     => 0,
                'trial_amount'                   => 0.00,
                'expires_on_timezone'            => 0,
                'start_on_timezone'              => 0,
                'usage_per_user_count'           => 0,
                'usage_per_user_count_timeframe' => 'lifetime',
                'is_membership_specific'         => false,
                'membership_specific'            => [],
            ]
        );
    }

    /**
     * Validate the coupon's properties.
     *
     * @return void
     */
    public function validate()
    {
        $this->validate_is_in_array(
            $this->use_on_upgrades_downgrades,
            array_keys(MeprCouponsHelper::get_usage_on_upgrades_downgrades_types()),
            'use_on_upgrades_downgrades'
        );
        $this->validate_is_bool($this->use_on_ud_if_already_used, 'use_on_ud_if_already_used');
        $this->validate_is_in_array(
            $this->use_if_other_coupon_used,
            array_keys(MeprCouponsHelper::get_usage_if_other_coupon_used_types()),
            'use_if_other_coupon_used'
        );
        $this->validate_is_array($this->use_if_specific_coupons, 'use_if_specific_coupons');

        $this->validate_is_bool($this->should_start, 'should_start');
        $this->validate_is_bool($this->should_expire, 'should_expire');
        if ($this->should_start) {
            $this->validate_is_timestamp($this->starts_on, 'starts_on');
        }
        if ($this->should_expire) {
            $this->validate_is_timestamp($this->expires_on, 'expires_on');
        }
        $this->validate_is_numeric($this->usage_count, 0, null, 'usage_count');
        $this->validate_is_numeric($this->usage_amount, 0, null, 'usage_amount');
        $this->validate_is_array($this->valid_products, 'valid_products');

        $this->validate_is_bool($this->is_membership_specific, 'is_membership_specific');
        $this->validate_is_array($this->membership_specific, 'membership_specific');

        if (! $this->is_membership_specific) {
            $this->validate_discount_properties($this);
        } else {
            // Membership specific settings.
            foreach ($this->membership_specific as $membership_id => $settings) {
                $this->validate_discount_properties((object)$settings, '_for_membership_' . $membership_id);
            }
        }

        $this->validate_is_numeric($this->usage_per_user_count, 0, null, 'usage_per_user_count');
        $this->validate_is_in_array($this->usage_per_user_count_timeframe, array_keys($this->timeframe_types), 'usage_per_user_count_timeframe');
        $this->validate_is_numeric($this->limit_usage_to_x_items, 0, null, 'limit_usage_to_x_items');
        $this->validate_is_in_array($this->multi_item_discount_order, ['lowest', 'highest'], 'multi_item_discount_order');
    }

    /**
     * Validate discount properties.
     *
     * @param  object $object               The object to validate.
     * @param  string $error_message_suffix The suffix to add to the error message.
     * @return void
     */
    private function validate_discount_properties($object, $error_message_suffix = '')
    {
        $this->validate_is_in_array($object->discount_type, $this->discount_types, 'discount_type' . $error_message_suffix);
        $this->validate_is_currency($object->discount_amount, 0, null, 'discount_amount' . $error_message_suffix);

        if ($object->discount_mode === 'first-payment') {
            $this->validate_is_currency($object->first_payment_discount_amount, 0, null, 'first_payment_discount_amount' . $error_message_suffix);
            $this->validate_is_in_array($object->first_payment_discount_type, $this->discount_types, 'first_payment_discount_type' . $error_message_suffix);
        } elseif ($object->discount_mode === 'trial-override') {
            $this->validate_is_numeric($object->trial_days, 0, null, 'trial_days' . $error_message_suffix);
            $this->validate_is_currency($object->trial_amount, 0, null, 'trial_amount' . $error_message_suffix);
        }
    }

    /**
     * Get the formatted list of products associated with the coupon.
     *
     * @return array The formatted list of product titles.
     */
    public function get_formatted_products()
    {
        $formatted_array = [];

        if (!empty($this->valid_products)) {
            foreach ($this->valid_products as $p) {
                $product = get_post($p);

                if ($product) {
                    $formatted_array[] = $product->post_title;
                }
            }
        } else {
            $formatted_array[] = __('None Selected', 'memberpress');
        }

        return $formatted_array;
    }

    /**
     * Get all active coupons.
     *
     * @return MeprCoupon[] An array of active coupon objects.
     */
    public static function get_all_active_coupons()
    {
        return MeprCptModel::all('MeprCoupon');
    }

    /**
     * Get a coupon by its code.
     *
     * @param string  $code          The coupon code.
     * @param boolean $ignore_status Optional. Whether to ignore the coupon's status. Default false.
     *
     * @return MeprCoupon|false The coupon object or false if not found.
     */
    public static function get_one_from_code($code, $ignore_status = false)
    {
        global $wpdb;

        if (empty($code)) {
            return false;
        }

        // Per-request memo: the same code is resolved many times during a
        // single checkout recalc and post_title is not indexed in wp_posts.
        $cache_key = (int) (bool) $ignore_status . '|' . $code;
        if (array_key_exists($cache_key, self::$code_cache)) {
            return self::$code_cache[$cache_key];
        }

        if ($ignore_status) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $id = $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT ID FROM %i WHERE post_title = %s AND post_type = %s',
                    $wpdb->posts,
                    $code,
                    self::$cpt
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT ID FROM %i WHERE post_title = %s AND post_type = %s AND post_status = 'publish'",
                    $wpdb->posts,
                    $code,
                    self::$cpt
                )
            );
        }

        $coupon = $id ? new MeprCoupon($id) : false;

        self::$code_cache[$cache_key] = $coupon;
        return $coupon;
    }

    /**
     * Clear the code-lookup memo (tests roll the DB back under it).
     *
     * @return void
     */
    public static function reset_code_cache()
    {
        self::$code_cache = [];
    }

    /**
     * Whether this coupon can be used for upgrades
     *
     * @return boolean True if the coupon is valid, false otherwise.
     */
    public function can_use_on_upgrades(): bool
    {
        return in_array($this->use_on_upgrades_downgrades, ['upgrades', 'both'], true);
    }

    /**
     * Whether this coupon can be used for downgrades
     *
     * @return boolean True if the coupon is valid, false otherwise.
     */
    public function can_use_on_downgrades(): bool
    {
        return in_array($this->use_on_upgrades_downgrades, ['downgrades', 'both'], true);
    }

    /**
     * Whether this coupon can be used on upgrades and downgrades if already used in the same group.
     *
     * @param  integer $user_id    The ID of the user.
     * @param  integer $product_id The ID of the product.
     * @return boolean True if the coupon is valid, false otherwise.
     */
    private function can_use_on_upgrades_downgrades_if_already_used($user_id, $product_id): bool
    {
        $product = new MeprProduct($product_id);
        if (!$product->ID) {
            return MeprHooks::apply_filters('mepr_coupon_can_use_on_upgrades_downgrades_if_already_used', false, $this, $user_id, $product_id);
        }
        $group_id = $product->group_id;

        // Get all transactions for the user in the group.
        $cache_key = md5(
            sprintf(
                '%s|%d|%d|%d',
                __METHOD__,
                $user_id,
                $group_id,
                $this->ID
            )
        );

        global $wpdb;
        if (! isset(self::$cached_queries[$cache_key])) {
            self::$cached_queries[$cache_key] = (int) $wpdb->get_var($wpdb->prepare(
                '
                SELECT COUNT(DISTINCT(id)) FROM %i
                WHERE user_id = %d
                AND status in (%s, %s)
                AND product_id IN (
                    SELECT DISTINCT ID FROM %i JOIN %i
                    ON %i.ID = %i.post_id AND %i.meta_key = %s
                    WHERE %i.meta_value = %d
                )
                AND coupon_id = %d
                ',
                $wpdb->mepr_transactions,
                $user_id,
                MeprTransaction::$complete_str,
                MeprTransaction::$confirmed_str,
                $wpdb->posts,
                $wpdb->postmeta,
                $wpdb->posts,
                $wpdb->postmeta,
                $wpdb->postmeta,
                MeprProduct::$group_id_str,
                $wpdb->postmeta,
                $group_id,
                $this->ID
            ));
        }

        $bool = (bool) self::$cached_queries[$cache_key];
        return MeprHooks::apply_filters(
            'mepr_coupon_can_use_on_upgrades_downgrades_if_already_used',
            $bool,
            $this,
            $user_id,
            $product_id
        );
    }

    /**
     * Whether this coupon can be used depending on the usage of other coupons.
     *
     * @param  integer $user_id The ID of the user.
     * @return boolean True if the coupon can be used, false otherwise.
     */
    private function can_use_depending_on_other_coupons_usage($user_id): bool
    {
        if ($this->use_if_other_coupon_used === 'unset') {
            return MeprHooks::apply_filters(
                'mepr_coupon_can_use_depending_on_other_coupons_usage',
                true,
                $this,
                $user_id
            );
        }


        $coupon_condition_sql = '';

        switch ($this->use_if_other_coupon_used) {
            // Results when negative constraints are applied, will be negated in the return statement.
            case 'none':
            case 'any':
                $coupon_condition_sql = 'AND coupon_id <> 0';
                break;
            case 'noneof':
            case 'anyof':
                /**
                 * Handle empty array case: prepare_ids_in_sql returns empty string for empty arrays,
                 * which would result in invalid SQL syntax (IN ()). Use 'AND 1=0' to ensure query
                 * returns 0 results, which correctly represents:
                 * - 'noneof' with empty array: vacuously true (no coupons to exclude).
                 * - 'anyof' with empty array: vacuously false (no coupons to match).
                 */
                $ids_sql              = MeprUtils::prepare_ids_in_sql($this->use_if_specific_coupons);
                $coupon_condition_sql = empty($ids_sql) ? 'AND 1=0' : 'AND coupon_id IN (' . $ids_sql . ')';
                break;
            case 'noneoranyof':
                /**
                 * Valid if: (no coupon usage) OR (used coupons IN the allowed list) - remember this is in negative constraints.
                 *
                 * Logic:
                 * - If user has no coupon usage → valid
                 * - If user used coupons IN the allowed list → valid
                 * - If user used coupons NOT IN the allowed list → invalid
                 */
                if (empty($this->use_if_specific_coupons)) {
                    // If no allowed list, treat as 'none' (no other coupon usage).
                    $coupon_condition_sql = 'AND coupon_id <> 0';
                } else {
                    // Find transactions with coupons IN the allowed list.
                    $coupon_condition_sql = 'AND coupon_id <> 0 AND coupon_id NOT IN (' . MeprUtils::prepare_ids_in_sql($this->use_if_specific_coupons) . ')';
                }
                break;
        }

        $cache_key = md5(
            sprintf(
                '%s|%d|%d|%s',
                __METHOD__,
                $this->ID,
                $user_id,
                $coupon_condition_sql
            )
        );


        if (! isset(self::$cached_queries[$cache_key])) {
            global $wpdb;
            self::$cached_queries[$cache_key] = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id FROM %i WHERE user_id = %d AND status IN (%s, %s) ' .
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fragment holds literals and IDs already bound as integers.
                    "{$coupon_condition_sql}",
                    $wpdb->mepr_transactions,
                    $user_id,
                    MeprTransaction::$complete_str,
                    MeprTransaction::$confirmed_str
                )
            );
        }

        $bool = in_array($this->use_if_other_coupon_used, ['none', 'noneof', 'noneoranyof'], true) ?
            ! count(self::$cached_queries[$cache_key]) :
            (bool) count(self::$cached_queries[$cache_key]);

        return MeprHooks::apply_filters('mepr_coupon_can_use_depending_on_other_coupons_usage', $bool, $this, $user_id);
    }

    /**
     * Whether this coupon is valid for a given product and user.
     *
     * @param  integer $product_id    The ID of the product.
     * @param  integer $user_id       Optional. The ID of the user. Default 0.
     * @param  boolean $ignore_status Optional. Whether to ignore the coupon's status. Default true. When false, only published coupons are considered valid.
     * @return boolean True if the coupon is valid, false otherwise.
     */
    public function is_valid($product_id, $user_id = 0, $ignore_status = true)
    {
        if (!$ignore_status && $this->post_status !== 'publish') {
            return false;
        }

        // Coupon has reached its usage limit (remember 0 = unlimited).
        if ($this->usage_amount > 0 and $this->usage_count >= $this->usage_amount) {
            return false;
        }

        $user_id = 0 >= (int) $user_id ? get_current_user_id() : $user_id;

        // Check if per user coupon usage is enabled.
        if (MeprUtils::is_user_logged_in() && $this->is_usage_per_user_enabled()) {
            $user_usage = $this->get_user_coupon_usage($user_id);
            if (false === $user_usage || $user_usage >= $this->usage_per_user_count) {
                return false;
            }
        }

        $expire_timestamp = MeprCouponsHelper::convert_timestamp_to_tz($this->expires_on, $this->expires_on_timezone); // Converted expiry UTC timestamp to selected timezone stamp.

        // Coupon has expired
        // This doesn't really need to be here but will be more accurate
        // than waiting every 12 hours for the expiring cron to run.
        if ($this->should_expire and $expire_timestamp <= time()) {
            return false;
        }

        $start_timestamp = MeprCouponsHelper::convert_timestamp_to_tz($this->starts_on, $this->start_on_timezone); // Converted start UTC timestamp to selected timezone stamp.

        // Coupon hasn't started.
        if ($this->should_start and $start_timestamp > time()) {
            return false;
        }

        // Coupon code is not valid for this membership.
        if (!in_array((int) $product_id, array_map('intval', $this->valid_products), true)) {
            return false;
        }

        if (MeprUtils::is_user_logged_in()) {
            // Check whether the coupon can be used on upgrades/downgrades.
            $can_use_on_upgrades   = $this->can_use_on_upgrades();
            $can_use_on_downgrades = $this->can_use_on_downgrades();
            $product               = new MeprProduct($product_id);

            if (
                (
                    !$can_use_on_upgrades &&
                    $product->is_upgrade_for($user_id)
                ) ||
                (
                    !$can_use_on_downgrades &&
                    $product->is_downgrade_for($user_id)
                )
            ) {
                return false;
            }

            // Check reuse restrictions for upgrades/downgrades.
            if (
                ($can_use_on_upgrades || $can_use_on_downgrades)
                && $product->is_upgrade_or_downgrade_for($user_id)
            ) {
                $was_already_used = $this->can_use_on_upgrades_downgrades_if_already_used($user_id, $product_id);

                /**
                 * If reuse is enabled: only allow reuse (block if NOT already used).
                 * If reuse is disabled: prevent reuse (block if already used).
                 */
                if ((bool) $this->use_on_ud_if_already_used !== $was_already_used) {
                    return false;
                }
            }

            // Otherwise: Check if the coupon can be used depending on the usage of other coupons.
            if (! $this->can_use_depending_on_other_coupons_usage($user_id)) {
                return false;
            }
        }

        return MeprHooks::apply_filters('mepr_coupon_is_valid', true, $this, $product_id); // If we made it here, the coupon is good.
    }

    /**
     * Whether the coupon code is valid for a given product.
     * Hmmm...maybe this method should be moved to the Coupon Ctrl instead
     *
     * @param  string  $code       The coupon code.
     * @param  integer $product_id The ID of the product.
     * @param  integer $user_id    Optional. User ID to validate coupon against (default 0, uses current user if 0 or negative).
     * @return boolean True if the coupon is valid, false otherwise.
     */
    public static function is_valid_coupon_code($code, $product_id, $user_id = 0)
    {
        // Only fetch published coupons.
        $c = self::get_one_from_code($code);

        // Coupon does not exist or has expired.
        if ($c === false) {
            return false;
        }

        return $c->is_valid($product_id, $user_id);
    }

    /**
     * Get the trial days for a given product.
     *
     * @param  MeprProduct|null $prd The optional product object.
     * @return integer The trial days.
     */
    public function get_trial_days($prd = null)
    {
        $days = $this->trial_days;

        if ($prd && $this->is_membership_specific) {
            $membership_id = $prd->ID;
            $days          = $this->membership_specific[$membership_id]['trial_days'] ?? $days;
        }

        return MeprHooks::apply_filters('mepr_coupon_get_trial_days', $days, $this, $prd);
    }

    /**
     * Get the trial amount for a given product.
     *
     * @param  MeprProduct|null $prd The optional product object.
     * @return integer The trial amount.
     */
    public function get_trial_amount($prd = null)
    {
        $amount = $this->trial_amount;

        if ($prd && $this->is_membership_specific) {
            $membership_id = $prd->ID;
            $amount        = $this->membership_specific[$membership_id]['trial_amount'] ?? $amount;
        }

        return MeprHooks::apply_filters('mepr_coupon_get_trial_amount', $amount, $this, $prd);
    }

    /**
     * Get the discount mode for a given product.
     *
     * @param  MeprProduct|null $prd The optional product object.
     * @return string The discount mode.
     */
    public function get_discount_mode($prd = null)
    {
        $mode = $this->discount_mode;

        if ($prd && $this->is_membership_specific) {
            $membership_id = $prd->ID;
            $mode          = $this->membership_specific[$membership_id]['discount_mode'] ?? $mode;
        }

        return MeprHooks::apply_filters('mepr_coupon_get_discount_mode', $mode, $this, $prd);
    }

    /**
     * Get the discount type for a given product.
     *
     * @param  MeprProduct|null $prd The optional product object.
     * @return string The discount type.
     */
    public function get_discount_type($prd = null)
    {
        $type = $this->discount_type;

        if ($prd && $this->is_membership_specific) {
            $membership_id = $prd->ID;
            $type          = $this->membership_specific[$membership_id]['discount_type'] ?? $type;
        }

        return MeprHooks::apply_filters('mepr_coupon_get_discount_type', $type, $this, $prd);
    }

    /**
     * Get the first payment discount type for a given product.
     *
     * @param  MeprProduct|null $prd The optional product object.
     * @return string The discount type.
     */
    public function get_first_payment_discount_type($prd = null)
    {
        $type = $this->first_payment_discount_type;

        if ($prd && $this->is_membership_specific) {
            $membership_id = $prd->ID;
            $type          = $this->membership_specific[$membership_id]['first_payment_discount_type'] ?? $type;
        }

        return MeprHooks::apply_filters('mepr_coupon_get_first_payment_discount_type', $type, $this, $prd);
    }

    /**
     * Gets the coupon's fist payment discount amount
     *
     * @param  MeprProduct|null $prd The optional product object.
     * @return float The first payment discount amount.
     */
    public function get_first_payment_discount_amount($prd = null)
    {
        $amount = $this->first_payment_discount_amount;

        if ($prd && $this->is_membership_specific) {
            $membership_id = $prd->ID;
            $amount        = $this->membership_specific[$membership_id]['first_payment_discount_amount'] ?? $amount;
        }

        return MeprHooks::apply_filters('mepr_coupon_get_first_payment_discount_amount', $amount, $this, $prd);
    }

    /**
     * Gets the coupon's amount
     *
     * @param  MeprProduct|null $prd The optional product object.
     * @return float The discount amount.
     */
    public function get_discount_amount($prd = null)
    {
        $amount = $this->discount_amount;

        if ($prd && $this->is_membership_specific) {
            $membership_id = $prd->ID;
            $amount        = $this->membership_specific[$membership_id]['discount_amount'] ?? $amount;
        }

        return MeprHooks::apply_filters('mepr_coupon_get_discount_amount', $amount, $this, $prd);
    }

    /**
     * Apply the discount to a given price.
     *
     * @param  float            $price            The original price.
     * @param  boolean          $is_first_payment Optional. Whether this is the first payment. Default false.
     * @param  MeprProduct|null $prd              Optional. The product object. Default null.
     * @return float The discounted price.
     */
    public function apply_discount($price, $is_first_payment = false, $prd = null)
    {
        if ($is_first_payment && $this->get_discount_mode($prd) === 'first-payment') {
            $discount_amount = $this->get_first_payment_discount_amount($prd);
            $discount_type   = $this->get_first_payment_discount_type($prd);
        } else {
            $discount_amount = $this->get_discount_amount($prd);
            $discount_type   = $this->get_discount_type($prd);
        }

        $value = $price;

        if ($discount_type === 'percent') {
            $value = ((1 - ($discount_amount / 100)) * $price);
        } else {
            $value = ($price - $discount_amount);
        }

        return MeprUtils::format_float(max($value, 0)); // Must only be precise to 2 points.
    }

    /**
     * Applies a trial override where appropriate. $obj must be a MeprProduct or MeprSubscription.
     *
     * @param  MeprProduct|MeprSubscription $obj The product or subscription object.
     * @return void
     */
    public function maybe_apply_trial_override(&$obj)
    {
        $product       = $obj instanceof MeprSubscription ? $obj->product() : $obj;
        $discount_mode = $this->get_discount_mode($product);

        if ($this->get_discount_type($product) === 'percent' && (int) $this->get_discount_amount($product) === 100) {
            $obj->trial        = false;
            $obj->trial_days   = 0;
            $obj->trial_amount = 0;
        } elseif ($discount_mode === 'trial-override') {
            $obj->trial        = true;
            $obj->trial_days   = $this->get_trial_days($product);
            $obj->trial_amount = MeprUtils::maybe_round_to_minimum_amount($this->get_trial_amount($product));
        } elseif ($discount_mode === 'first-payment') {
            $obj->trial      = true;
            $obj->trial_days = (($obj instanceof MeprProduct) ? $obj->days_in_my_period() : $obj->days_in_this_period());

            $obj->trial_amount = MeprUtils::maybe_round_to_minimum_amount($this->apply_discount($product->price, true, $product));
        }

        // Basically, if the subscription does have a trial period
        // because of a coupon then the trial payment should count as one of the limited cycle payments.
        if (
            ($discount_mode === 'trial-override' || $discount_mode === 'first-payment') &&
            $obj instanceof MeprSubscription &&
            $obj->trial_amount > 0 &&
            $obj->limit_cycles &&
            $obj->limit_cycles_num >= 1 &&
            $obj->prorated_trial
        ) {
            $obj->limit_cycles_num = $obj->limit_cycles_num - 1;
        }
    }

    /**
     * Expire old coupons and clean up the database.
     *
     * @return void
     */
    public static function expire_old_coupons_and_cleanup_db()
    {
        global $wpdb;

        if (self::claim_cleanup_run(self::$last_run_str, MeprUtils::hours(12))) { // Runs twice a day just to be sure.
            $date = time();
            // Process expirable coupons in cursor-paginated batches to keep memory flat.
            // Cursor (last seen ID) is stable even when mark_as_expired() trashes rows mid-pass.
            $last_id    = 0;
            $batch_size = 200;
            do {
                $batch = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    $wpdb->prepare(
                        "SELECT p.ID FROM %i p
                         INNER JOIN %i pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = '1'
                         WHERE p.post_type = %s AND p.post_status = 'publish' AND p.ID > %d
                         ORDER BY p.ID ASC
                         LIMIT %d",
                        $wpdb->posts,
                        $wpdb->postmeta,
                        self::$should_expire_str,
                        self::$cpt,
                        $last_id,
                        $batch_size
                    )
                );

                foreach ($batch as $coupon_id) {
                    $coupon    = new MeprCoupon((int) $coupon_id);
                    $expire_on = MeprCouponsHelper::convert_timestamp_to_tz($coupon->expires_on, $coupon->expires_on_timezone);
                    if ($coupon->should_expire && $date > $expire_on) {
                        $coupon->mark_as_expired();
                    }
                    unset($coupon);
                }

                if (!empty($batch)) {
                    $last_id = (int) end($batch);
                }
            } while (count($batch) === $batch_size);

            // While we're in here we should consider deleting auto-draft coupons, waste of db space.
            self::delete_auto_drafts();
        }
    }

    /**
     * Mark the coupon as expired.
     *
     * @return void
     */
    public function mark_as_expired()
    {
        $post = [
            'ID'          => $this->ID,
            'post_status' => 'trash',
        ];

        wp_update_post($post);
    }

    /**
     * Update the usage count for the coupon.
     *
     * @return void
     */
    public function update_usage_count()
    {
        global $wpdb;
        $tcount = 0;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $sqcount = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(DISTINCT subscription_id) FROM %i WHERE coupon_id = %d AND subscription_id > 0 AND ' .
                'txn_type IN (%s,%s) AND status NOT IN (%s, %s);',
                $wpdb->mepr_transactions,
                $this->ID,
                MeprTransaction::$payment_str,
                MeprTransaction::$subscription_confirmation_str,
                MeprSubscription::$pending_str,
                MeprTransaction::$failed_str
            )
        );

        if ($sqcount) {
            $tcount += $sqcount;
        }

        // Query one-time payments next — legacy rows count one use per transaction.
        $lqcount = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE coupon_id = %d AND (subscription_id <= 0 OR subscription_id IS ' .
                'NULL) AND txn_type = %s AND status NOT IN (%s, %s) AND flow_type <> %s',
                $wpdb->mepr_transactions,
                $this->ID,
                MeprTransaction::$payment_str,
                MeprTransaction::$pending_str,
                MeprTransaction::$failed_str,
                MeprTransaction::$flow_type_cart_str
            )
        );

        if ($lqcount) {
            $tcount += $lqcount;
        }

        // Cart one-time rows count one use per DISCOUNTED UNIT (#3647).
        $tcount += $this->count_cart_discounted_units();

        // Update and store.
        $this->usage_count = $tcount;
        $this->store();
    }

    /**
     * Store the coupon's metadata in the database.
     *
     * @return void
     */
    public function store_meta()
    {
        update_post_meta($this->ID, self::$use_on_upgrades_downgrades_str, $this->use_on_upgrades_downgrades);
        update_post_meta($this->ID, self::$use_on_ud_if_already_used_str, $this->use_on_ud_if_already_used);
        update_post_meta($this->ID, self::$use_if_other_coupon_used_str, $this->use_if_other_coupon_used);
        update_post_meta($this->ID, self::$use_if_specific_coupons_str, $this->use_if_specific_coupons);
        update_post_meta($this->ID, self::$should_start_str, $this->should_start);
        update_post_meta($this->ID, self::$should_expire_str, $this->should_expire);
        update_post_meta($this->ID, self::$starts_on_str, $this->starts_on);
        update_post_meta($this->ID, self::$expires_on_str, $this->expires_on);
        update_post_meta($this->ID, self::$usage_count_str, $this->usage_count);
        update_post_meta($this->ID, self::$usage_amount_str, $this->usage_amount);
        update_post_meta($this->ID, self::$discount_type_str, $this->discount_type);
        update_post_meta($this->ID, self::$discount_amount_str, $this->discount_amount);
        update_post_meta($this->ID, self::$valid_products_str, $this->valid_products);
        update_post_meta($this->ID, self::$discount_mode_str, $this->discount_mode);
        update_post_meta($this->ID, self::$trial_days_str, $this->trial_days);
        update_post_meta($this->ID, self::$trial_amount_str, $this->trial_amount);
        update_post_meta($this->ID, self::$first_payment_discount_type_str, $this->first_payment_discount_type);
        update_post_meta($this->ID, self::$first_payment_discount_amount_str, $this->first_payment_discount_amount);
        update_post_meta($this->ID, self::$expires_on_timezone_str, $this->expires_on_timezone);
        update_post_meta($this->ID, self::$start_on_timezone_str, $this->start_on_timezone);
        update_post_meta($this->ID, self::$usage_per_user_count_str, $this->usage_per_user_count);
        update_post_meta($this->ID, self::$limit_usage_to_x_items_str, $this->limit_usage_to_x_items);
        update_post_meta($this->ID, self::$multi_item_discount_order_str, $this->multi_item_discount_order);
        update_post_meta($this->ID, self::$usage_per_user_count_timeframe_str, $this->usage_per_user_count_timeframe);
        update_post_meta($this->ID, self::$is_membership_specific_str, $this->is_membership_specific);
        update_post_meta($this->ID, self::$membership_specific_str, $this->membership_specific);
    }

    /**
     * Get the Stripe Coupon ID.
     *
     * @param  string           $gateway_id      The gateway ID.
     * @param  string           $discount_amount The coupon discount amount.
     * @param  boolean          $onetime         Whether the coupon is one-time use.
     * @param  MeprProduct|null $product         The product object.
     * @param  string|null      $currency        ISO 4217 currency for amount_off (null = primary / legacy).
     * @return string|false The Stripe Coupon ID or false if not found.
     */
    public function get_stripe_coupon_id($gateway_id, $discount_amount, $onetime, $product = null, $currency = null)
    {
        $meta_key = sprintf('_mepr_stripe_coupon_id_%s_%s', $gateway_id, $this->terms_hash($discount_amount, $product, $currency));

        if ($onetime) {
            $meta_key = sprintf('_mepr_stripe_onetime_coupon_id_%s_%s', $gateway_id, $this->terms_hash($discount_amount, $product, $currency));
        }

        return get_post_meta($this->ID, $meta_key, true);
    }

    /**
     * Set the Stripe Coupon ID.
     *
     * @param  string           $gateway_id      The gateway ID.
     * @param  string           $discount_amount The coupon discount amount.
     * @param  string           $coupon_id       The Stripe Coupon ID.
     * @param  boolean          $onetime         Whether the coupon is one-time use.
     * @param  MeprProduct|null $product         The product object.
     * @param  string|null      $currency        ISO 4217 currency for amount_off (null = primary / legacy).
     * @return void
     */
    public function set_stripe_coupon_id($gateway_id, $discount_amount, $coupon_id, $onetime, $product = null, $currency = null)
    {
        $meta_key = sprintf('_mepr_stripe_coupon_id_%s_%s', $gateway_id, $this->terms_hash($discount_amount, $product, $currency));

        if ($onetime) {
            $meta_key = sprintf('_mepr_stripe_onetime_coupon_id_%s_%s', $gateway_id, $this->terms_hash($discount_amount, $product, $currency));
        }

        update_post_meta($this->ID, $meta_key, $coupon_id);
    }

    /**
     * Get the hash of the coupon discount terms
     *
     * If this hash changes then a different Stripe Coupon will be created.
     *
     * @param  string           $discount_amount The coupon discount amount.
     * @param  MeprProduct|null $product         The product object.
     * @param  string|null      $currency        ISO 4217 currency for amount_off (null = primary / legacy).
     * @return string
     */
    private function terms_hash($discount_amount, $product = null, $currency = null)
    {
        $terms = [
            'type'   => $this->get_discount_type($product),
            'amount' => $discount_amount,
        ];

        if ($this->get_discount_type($product) !== 'percent') {
            $mepr_options      = MeprOptions::fetch();
            // Null/empty keeps the legacy primary key; cart passes the plan currency.
            $terms['currency'] = !empty($currency) ? strtoupper($currency) : $mepr_options->currency_code;
        }

        return md5(serialize($terms));
    }

    /**
     * Delete the Stripe Coupon ID
     *
     * @param string $gateway_id The gateway ID.
     * @param string $coupon_id  The Stripe Coupon ID.
     */
    public static function delete_stripe_coupon_id($gateway_id, $coupon_id)
    {
        if (!is_string($coupon_id) || $coupon_id === '') {
            return;
        }

        global $wpdb;

        $meta_ids = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            'SELECT meta_id FROM %i WHERE meta_key LIKE %s AND meta_value = %s',
            $wpdb->postmeta,
            $wpdb->esc_like('_mepr_stripe_coupon_id_' . $gateway_id) . '%',
            $coupon_id
        ));

        if (is_array($meta_ids) && count($meta_ids)) {
            foreach ($meta_ids as $meta_id) {
                delete_metadata_by_mid('post', $meta_id);
            }
        }
    }
    /**
     * Check if user coupon usage is active.
     *
     * @return boolean
     */
    public function is_usage_per_user_enabled()
    {
        return MeprHooks::apply_filters('mepr_coupon_usage_per_user_enabled', (bool) $this->usage_per_user_count > 0, $this);
    }
    /**
     * Get the user usage count.
     *
     * @param  integer $user_id User ID.
     * @return integer User coupon usage.
     */
    public function get_user_coupon_usage($user_id)
    {
        if (0 >= $user_id) {
            return false;
        }
        global $wpdb;

        $total_count = 0;
        $date_query  = '';

        if ('lifetime' !== $this->usage_per_user_count_timeframe) {
            $date_query = MeprCouponsHelper::get_date_query_from_time_frame($this->usage_per_user_count_timeframe);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $subscription_query_count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(id) FROM %i WHERE coupon_id = %d AND status <> %s AND user_id = %d ' .
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed fragment with an integer interval.
                "{$date_query}",
                $wpdb->mepr_subscriptions,
                $this->ID,
                MeprSubscription::$pending_str,
                $user_id
            )
        );

        if ($subscription_query_count) {
            $total_count += $subscription_query_count;
        }

        // Query one-time payments next.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $lifetime_query_count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i
                WHERE coupon_id = %d
                    AND (subscription_id <= 0 OR subscription_id IS NULL)
                    AND txn_type = %s
                    AND status NOT IN (%s, %s)
                    AND user_id = %d
                    AND flow_type <> %s ' .
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed fragment with an integer interval.
                "{$date_query}",
                $wpdb->mepr_transactions,
                $this->ID,
                MeprTransaction::$payment_str,
                MeprTransaction::$pending_str,
                MeprTransaction::$failed_str,
                $user_id,
                MeprTransaction::$flow_type_cart_str
            )
        );

        if ($lifetime_query_count) {
            $total_count += $lifetime_query_count;
        }

        // Cart one-time rows count one use per DISCOUNTED UNIT (#3647), same rule as update_usage_count.
        $total_count += $this->count_cart_discounted_units($user_id, $date_query);

        return MeprHooks::apply_filters('mepr_coupon_usage_per_user_count', $total_count, $user_id, $this);
    }

    /**
     * Count cart-flow discounted units for this coupon (#3647) — the single counting site shared
     * by update_usage_count() and get_user_coupon_usage(). One-time cart rows count one use per
     * discounted unit via the _mepr_coupon_units txn meta (missing meta = 1, pre-cap rows).
     *
     * @param  integer|null $user_id    Optional. Restrict to one user's transactions.
     * @param  string       $date_query Optional. Timeframe clause from get_date_query_from_time_frame().
     * @return integer The discounted-unit count.
     */
    private function count_cart_discounted_units($user_id = null, $date_query = '')
    {
        global $wpdb;

        $sql = "SELECT SUM(COALESCE(tm.meta_value, 1))
                  FROM %i t
             LEFT JOIN %i tm
                    ON tm.transaction_id = t.id AND tm.meta_key = '_mepr_coupon_units'
                 WHERE t.coupon_id = %d
                   AND (t.subscription_id <= 0 OR t.subscription_id IS NULL)
                   AND t.txn_type = %s
                   AND t.status NOT IN (%s, %s)
                   AND t.flow_type = %s";

        $values = [
            $wpdb->mepr_transactions,
            $wpdb->mepr_transaction_meta,
            $this->ID,
            MeprTransaction::$payment_str,
            MeprTransaction::$pending_str,
            MeprTransaction::$failed_str,
            MeprTransaction::$flow_type_cart_str,
        ];

        if (!empty($user_id)) {
            $sql     .= ' AND t.user_id = %d';
            $values[] = (int) $user_id;
        }

        if (!empty($date_query)) {
            $sql .= ' ' . str_replace('created_at', 't.created_at', $date_query);
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds literals, %i table placeholders and a fixed date fragment; values are bound.
        return (int) $wpdb->get_var($wpdb->prepare($sql, $values));
    }
}
