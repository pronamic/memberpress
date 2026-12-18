<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprUser extends MeprBaseModel
{
    /**
     * Maximum password length to prevent DoS attacks
     */
    const MAX_PASSWORD_LENGTH = 512;

    /**
     * Database field name for user ID
     *
     * @var string
     */
    public static $id_str = 'ID';

    /**
     * Database field name for user first name
     *
     * @var string
     */
    public static $first_name_str = 'first_name';

    /**
     * Database field name for user last name
     *
     * @var string
     */
    public static $last_name_str = 'last_name';

    /**
     * Database field name for username
     *
     * @var string
     */
    public static $username_str = 'user_login';

    /**
     * Database field name for user email
     *
     * @var string
     */
    public static $email_str = 'user_email';

    /**
     * Database field name for user password
     *
     * @var string
     */
    public static $password_str = 'user_pass';

    /**
     * Database field name for user message
     *
     * @var string
     */
    public static $user_message_str = 'mepr_user_message';

    /**
     * Database field name for user UUID
     *
     * @var string
     */
    public static $uuid_str = 'uuid';

    /**
     * Nonce field name for user operations
     *
     * @var string
     */
    public static $nonce_str = 'mepr_users_nonce';

    /**
     * Field used to prevent welcome notification from sending multiple times
     *
     * @var string
     */
    public static $signup_notice_sent_str = 'signup_notice_sent';

    /**
     * Constructor for the MeprUser class.
     *
     * @param integer|null $id The ID of the user to load.
     */
    public function __construct($id = null)
    {
        $this->attrs = [];
        $this->initialize_new_user(); // A bit redundant I know - But this prevents a nasty error when Standards = STRICT in PHP.
        $this->load_user_data_by_id($id);
    }

    /**
     * Validate password length to prevent DoS attacks.
     *
     * @param string $password The password to validate.
     *
     * @return boolean True if the password length is valid, false otherwise.
     */
    public static function validate_password_length($password)
    {
        return strlen($password) <= self::MAX_PASSWORD_LENGTH;
    }

    /**
     * Get all users.
     *
     * @param  string $type     The type of data to return ('objects' or 'ids').
     * @param  array  $args     The arguments for filtering users.
     * @param  string $order_by The order by clause.
     * @param  string $limit    The limit clause.
     * @return array
     */
    public static function all($type = 'objects', $args = [], $order_by = '', $limit = '')
    {
        global $wpdb;

        $mepr_db = MeprDb::fetch();

        if ($type === 'objects') {
            $records = $mepr_db->get_records($wpdb->users, $args, $order_by, $limit);

            $users = [];
            foreach ($records as $record) {
                $users[] = new MeprUser($record->ID);
            }
        } elseif ($type === 'ids') {
            $users = $mepr_db->get_col($wpdb->users, 'id', $args, $order_by, $limit);
        }

        return $users;
    }

    /**
     * Validate the user's properties.
     *
     * @return void
     */
    public function validate()
    {
        $this->validate_is_email($this->user_email, 'user_email');
        $this->validate_not_empty($this->user_login, 'user_login');
    }

    /**
     * Load user data by ID.
     *
     * @param  integer|null $id The ID of the user.
     * @return void
     */
    public function load_user_data_by_id($id = null)
    {
        if (empty($id) or !is_numeric($id)) {
            $this->initialize_new_user();
        } else {
            $wp_user_obj = MeprUtils::get_user_by('id', $id);
            if ($wp_user_obj instanceof WP_User) {
                $this->load_wp_user($wp_user_obj);
                $this->load_meta();
            } else {
                $this->initialize_new_user();
            }
        }

        // This must be here to ensure that we don't pull an encrypted
        // password, encrypt it a second time and store it.
        unset($this->user_pass);
    }

    /**
     * Load user data by login.
     *
     * @param  string|null $login The login of the user.
     * @return void
     */
    public function load_user_data_by_login($login = null)
    {
        if (empty($login)) {
            $this->initialize_new_user();
        } else {
            $wp_user_obj = MeprUtils::get_user_by('login', $login);
            if ($wp_user_obj instanceof WP_User) {
                $this->load_wp_user($wp_user_obj);
                $this->load_meta($wp_user_obj);
            } else {
                $this->initialize_new_user();
            }
        }

        // This must be here to ensure that we don't pull an encrypted
        // password, encrypt it a second time and store it.
        unset($this->user_pass);
    }

    /**
     * Load user data by email.
     *
     * @param  string|null $email The email of the user.
     * @return void
     */
    public function load_user_data_by_email($email = null)
    {
        if (empty($email)) {
            $this->initialize_new_user();
        } else {
            $wp_user_obj = MeprUtils::get_user_by('email', $email);
            if ($wp_user_obj instanceof WP_User) {
                $this->load_wp_user($wp_user_obj);
                $this->load_meta($wp_user_obj);
            } else {
                $this->initialize_new_user();
            }
        }

        // This must be here to ensure that we don't pull an encrypted
        // password, encrypt it a second time and store it.
        unset($this->user_pass);
    }

    /**
     * Load user data by UUID.
     *
     * @param  string|null $uuid The UUID of the user.
     * @return boolean|void
     */
    public function load_user_data_by_uuid($uuid = null)
    {
        $users = get_users([
            'meta_key'   => self::$uuid_str,
            'meta_value' => $uuid,
            'number'     => 1,
        ]);

        return !empty($users) ? $this->load_user_data_by_id($users[0]->ID) : false;
    }

    /**
     * Initialize a new user.
     *
     * @return object
     */
    protected function initialize_new_user()
    {
        if (!isset($this->attrs) or !is_array($this->attrs)) {
            $this->attrs = [];
        }

        $u = [
            'ID'                  => null,
            'first_name'          => null,
            'last_name'           => null,
            'user_login'          => null,
            'user_nicename'       => null,
            'user_email'          => null,
            'user_url'            => null,
            'user_pass'           => null,
            'user_message'        => null,
            'user_registered'     => null,
            'user_activation_key' => null,
            'user_status'         => null,
            'signup_notice_sent'  => null,
            'display_name'        => null,
        ];

        // Initialize user_meta variables.
        foreach ($this->attrs as $var) {
            $u[$var] = null;
        }

        $this->rec = (object)$u;

        return $this->rec;
    }

    /**
     * Load WordPress user data.
     *
     * @param  WP_User $wp_user_obj The WordPress user object.
     * @return void
     */
    public function load_wp_user($wp_user_obj)
    {
        $this->rec->ID                  = $wp_user_obj->ID;
        $this->rec->user_login          = $wp_user_obj->user_login;
        $this->rec->user_nicename       = (isset($wp_user_obj->user_nicename)) ? $wp_user_obj->user_nicename : '';
        $this->rec->user_email          = $wp_user_obj->user_email;
        $this->rec->user_url            = (isset($wp_user_obj->user_url)) ? $wp_user_obj->user_url : '';
        $this->rec->user_pass           = $wp_user_obj->user_pass;
        $this->rec->user_message        = stripslashes($wp_user_obj->user_message);
        $this->rec->user_registered     = $wp_user_obj->user_registered;
        $this->rec->user_activation_key = (isset($wp_user_obj->user_activation_key)) ? $wp_user_obj->user_activation_key : '';
        $this->rec->user_status         = (isset($wp_user_obj->user_status)) ? $wp_user_obj->user_status : '';
        // We don't need this, and as of WP 3.9 -- this causes wp_update_user() to wipe users role/caps!!!
        // $this->rec->role = (isset($wp_user_obj->role))?$wp_user_obj->role:'';.
        $this->rec->display_name = (isset($wp_user_obj->display_name)) ? $wp_user_obj->display_name : '';
    }

    /**
     * Load user meta data.
     *
     * @return void
     */
    public function load_meta()
    {
        $this->rec->first_name         = get_user_meta($this->ID, self::$first_name_str, true);
        $this->rec->last_name          = get_user_meta($this->ID, self::$last_name_str, true);
        $this->rec->signup_notice_sent = get_user_meta($this->ID, self::$signup_notice_sent_str, true);
        $this->rec->user_pass          = get_user_meta($this->ID, self::$password_str, true);
        $this->rec->user_message       = get_user_meta($this->ID, self::$user_message_str, true);
        $this->rec->uuid               = $this->load_uuid();
    }

    /**
     * Retrieve or generate the UUID.
     *
     * @param  boolean $force Whether to force generation of a new UUID.
     * @return string
     */
    public function load_uuid($force = false)
    {
        $uuid = get_user_meta($this->ID, self::$uuid_str, true);

        if ($force or empty($uuid)) {
            $uuid = md5(base64_encode(uniqid()));
            update_user_meta($this->ID, self::$uuid_str, $uuid);
        }

        return $uuid;
    }

    /**
     * Check if the user is active on any membership.
     *
     * @return boolean
     */
    public function is_active()
    {
        $subscriptions = $this->active_membership_ids(true);
        return !empty($subscriptions);
    }

    /**
     * Check if the user has any membership, active or expired.
     *
     * @return boolean
     */
    public function has_expired()
    {
        $subscriptions = $this->active_membership_ids(true, false);
        return !empty($subscriptions);
    }

    /**
     * Check if the user is already subscribed to a membership.
     *
     * @param  integer $product_id The product ID.
     * @return boolean
     */
    public function is_already_subscribed_to($product_id)
    {
        $active_subs = $this->active_product_subscriptions('ids', true);
        return in_array((int) $product_id, array_map('intval', $active_subs), true);
    }

    /**
     * Check if the user is active on a membership.
     *
     * @param  mixed $obj The object to check.
     * @return boolean
     */
    public function is_active_on_membership($obj)
    {
        $id = 0;

        if ($obj instanceof MeprProduct) {
            $id = $obj->ID;
        } elseif ($obj instanceof MeprTransaction || $obj instanceof MeprSubscription) {
            $id = $obj->product_id;
        } elseif (is_numeric($obj) && $obj > 0) {
            $id = $obj;
        } else {
            return false;
        }

        return $this->is_already_subscribed_to($id);
    }

    /**
     * Check if a condition exists for the user or the user's memberships.
     *
     * @param  integer $rule_id The rule ID.
     * @return boolean
     */
    public function has_access_from_rule($rule_id)
    {
        global $wpdb;

        $rule = new MeprRule($rule_id);
        $user = new \WP_User($this->ID);

        $active_subscriptions = $this->active_product_subscriptions();

        // Check for role or capability.
        $has_role_or_cap = false;
        foreach ($rule->access_conditions() as $condition) {
            if ('role' === $condition->access_type) {
                if (in_array($condition->access_condition, (array) $user->roles, true)) {
                    $has_role_or_cap = true;
                    break;
                }
            } elseif ('capability' === $condition->access_type && $user->has_cap($condition->access_condition)) {
                $has_role_or_cap = true;
                break;
            }
        }

        /*
         * The membership branch is switched off with a bound integer when the
         * user has no active memberships, so the IN list always holds at least
         * one value and never matches on its placeholder.
         */
        $membership_ids = empty($active_subscriptions) ? [0] : $active_subscriptions;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $user_has_access = (1 === $wpdb->query($wpdb->prepare(
            'SELECT 1 FROM %i WHERE rule_id=%d ' .
            "AND ((access_type='member' AND access_operator='is' AND access_condition=%s) " .
            "OR (%d = 1 AND access_type='membership' AND access_operator='is' AND access_condition IN (" .
            implode(',', array_fill(0, count($membership_ids), '%d')) . '))) LIMIT 1',
            array_merge(
                [
                    $wpdb->mepr_rule_access_conditions,
                    $rule_id,
                    $this->user_login,
                    empty($active_subscriptions) ? 0 : 1,
                ],
                $membership_ids
            )
        ))) || $has_role_or_cap;

        return MeprHooks::apply_filters('mepr_user_has_access_from_rule', $user_has_access, $this, $rule_id);
    }

    /**
     * Retrieve the current subscription within a group (with upgrade paths enabled).
     *
     * @param  integer|MeprGroup $group_id        The group ID or object.
     * @param  boolean           $look_for_lapsed Whether to look for lapsed subscriptions.
     * @param  boolean           $omit_id         Whether to omit a specific ID.
     * @return MeprSubscription|false
     */
    public function subscription_in_group($group_id, $look_for_lapsed = false, $omit_id = false)
    {
        if ($group_id instanceof MeprGroup && isset($group_id->ID) && $group_id->ID) {
            $group_id = $group_id->ID;
        }

        $subs = MeprSubscription::get_all_active_by_user_id($this->ID, 'sub.id DESC', '', false, $look_for_lapsed);

        if (empty($subs)) {
            return false;
        }

        foreach ($subs as $sub_data) {
            // Do not return an ID that should be omitted from the results.
            if ($omit_id && (int) $omit_id === (int) $sub_data->id) {
                continue;
            }

            $sub = new MeprSubscription($sub_data->id);
            $prd = $sub->product();
            if ((int) $prd->group_id === (int) $group_id) {
                return $sub;
            }
        }

        return false;
    }

    /**
     * Retrieve the lifetime subscription within a group.
     *
     * @param  integer|MeprGroup $group_id          The group ID or object.
     * @param  array             $exclude_txn_types The transaction types to exclude.
     * @return MeprTransaction|false
     */
    public function lifetime_subscription_in_group($group_id, $exclude_txn_types = [])
    {
        if ($group_id instanceof MeprGroup && isset($group_id->ID) && $group_id->ID) {
            $group_id = $group_id->ID;
        }

        $txns = $this->active_product_subscriptions('transactions');

        if (empty($txns)) {
            return false;
        }

        // Let's get the one with the lowest ID to prevent getting our most recent signup.
        $lowest_id_txn = false;

        foreach ($txns as $txn) {
            // Skip if the transaction type is in the exclude list.
            if (!empty($exclude_txn_types) && in_array($txn->txn_type, $exclude_txn_types, true)) {
                continue;
            }

            $p = $txn->product();

            if ((int) $txn->subscription_id === 0 && (int) $p->group_id === (int) $group_id) {
                if ($lowest_id_txn === false || $txn->id < $lowest_id_txn->id) {
                    $lowest_id_txn = $txn;
                }
            }
        }

        return $lowest_id_txn;
    }

    /**
     * Check if the user is logged in and is the current user.
     *
     * @return boolean
     */
    public function is_logged_in_and_current_user()
    {
        return MeprUtils::is_logged_in_and_current_user($this->ID);
    }

    /**
     * Get active product subscriptions.
     *
     * @param  string  $return_type     The return type ('ids', 'products', 'transactions').
     * @param  boolean $force           Whether to force the query.
     * @param  boolean $exclude_expired Whether to exclude expired subscriptions.
     * @return array
     */
    public function active_product_subscriptions($return_type = 'ids', $force = false, $exclude_expired = true)
    {
        static $items; // Prevents a butt load of queries on the front end.

        if (empty($this->ID)) {
            return [];
        }

        $user_id = $this->ID;

        // Setup caching array.
        if (!isset($items) || !is_array($items)) {
            $items = [];
        }

        // Setup caching array for this user.
        if (!isset($items[$user_id]) || !is_array($items[$user_id])) {
            $items[$user_id] = [];
        }

        // I'm assuming we may run into instances where we need to force the query to run
        // so $force should allow that.
        if ($force || !isset($items[$user_id][$return_type]) || !is_array($items[$user_id][$return_type])) {
            $txns = MeprTransaction::get_all_complete_by_user_id(
                $user_id, // The user_id.
                'product_id, created_at DESC', // The order_by.
                '', // The limit.
                false, // The count.
                $exclude_expired, // The exclude_expired.
                true, // The include_confirmations.
                true // Allow custom where clause override.
            );

            $result = [];
            $ids    = [];

            foreach ($txns as $txn) {
                if ($return_type === 'ids' && ! in_array((int) $txn->product_id, array_map('intval', $ids), true)) {
                    $result[] = $txn->product_id;
                } elseif (($return_type === 'products' || $return_type === true) && ! in_array((int) $txn->product_id, array_map('intval', $ids), true)) {
                    $result[] = new MeprProduct($txn->product_id);
                } elseif ($return_type === 'transactions') {
                    $result[] = new MeprTransaction($txn->id);
                }
                $ids[] = $txn->product_id;
            }

            // Do not static cache result if $exclude_expired is false.
            if (!$exclude_expired) {
                return $result;
            } else {
                $items[$user_id][$return_type] = $result;
            }
        }

        return MeprHooks::apply_filters('mepr_user_active_product_subscriptions', $items[$user_id][$return_type], $user_id, $return_type);
    }

    /**
     * Active product IDs whose effective type is membership.
     *
     * @param  boolean $force           Whether to force the query.
     * @param  boolean $exclude_expired Whether to exclude expired memberships.
     * @return array
     */
    public function active_membership_ids($force = false, $exclude_expired = true)
    {
        $membership_ids = [];

        foreach ((array) $this->active_product_subscriptions('ids', $force, $exclude_expired) as $product_id) {
            if (MeprProduct::effective_type_for($product_id) === MeprProduct::TYPE_MEMBERSHIP) {
                $membership_ids[] = $product_id;
            }
        }

        return $membership_ids;
    }

    /**
     * Get active subscription titles.
     *
     * @param  string $sep The separator for titles.
     * @return string
     */
    public function get_active_subscription_titles($sep = ', ')
    {
        $formatted_titles = '';
        $res              = $this->active_product_subscriptions();

        if (!empty($res)) {
            // Do not list the same name multiple times.
            $products = array_values(array_unique($res));
            $titles   = [];

            for ($i = 0; $i < count($products); $i++) {
                $titles[] = get_the_title($products[$i]);
            }

            sort($titles);

            $formatted_titles = implode($sep, $titles);
        }

        return $formatted_titles;
    }

    /**
     * Gets the product_id's of the subscriptions this user has which are marked as "Enabled".
     * This does NOT mean they are active, just that they are recurring and marked as "Enabled".
     *
     * @param  integer|null $prd_id The product ID.
     * @return int[]
     */
    public function get_enabled_product_ids($prd_id = null)
    {
        global $wpdb;

        if (isset($prd_id) && $prd_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $res = $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT product_id FROM %i WHERE status = %s AND user_id = %d AND product_id = %d',
                    $wpdb->mepr_subscriptions,
                    MeprSubscription::$active_str,
                    $this->ID,
                    $prd_id
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $res = $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT product_id FROM %i WHERE status = %s AND user_id = %d',
                    $wpdb->mepr_subscriptions,
                    MeprSubscription::$active_str,
                    $this->ID
                )
            );
        }

        return array_unique(array_map('intval', $res));
    }

    /**
     * Get the fallback transaction for a product.
     *
     * @param  integer $product_id The product ID.
     * @return MeprTransaction|false
     */
    public function fallback_txn($product_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $result = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE user_id = %d AND product_id = %d AND gateway = %s ' .
                "AND expires_at = '0000-00-00 00:00:00' ORDER BY id DESC LIMIT 1",
                $wpdb->mepr_transactions,
                $this->ID,
                $product_id,
                MeprTransaction::$fallback_gateway_str
            )
        );

        if ($result) {
            return new MeprTransaction($result);
        } else {
            return false;
        }
    }

    /**
     * Get the full name of the user.
     *
     * @return string
     */
    public function get_full_name()
    {
        return $this->full_name();
    }

    /**
     * Get the full name of the user.
     *
     * @return string
     */
    public function full_name()
    {
        $name = '';

        if (!empty($this->first_name)) {
            $name = $this->first_name;
        }

        if (!empty($this->last_name)) {
            if (empty($name)) {
                $name = $this->last_name;
            } else {
                $name .= " {$this->last_name}";
            }
        }

        if (empty(trim($name))) {
            $name = $this->display_name;
        }

        return $name;
    }

    /**
     * Get the registration date of the current user.
     * Make sure user is logged in before calling this function
     *
     * @return string
     */
    public static function get_current_user_registration_date()
    {
        global $user_ID;

        return self::get_user_registration_date($user_ID);
    }

    /**
     * Get the registration date of a user.
     *
     * @param  integer $user_id The user ID.
     * @return string
     */
    public static function get_user_registration_date($user_id)
    {
        $user = get_user_by('id', $user_id);
        return $user ? $user->user_registered : gmdate('Y-m-d H:i:s');
    }

    /**
     * Get the signup date for a user's product.
     * This used to be called "get_ts_of_product_signup"
     *
     * @param  integer $user_id    The user ID.
     * @param  integer $product_id The product ID.
     * @return string|false
     */
    public static function get_user_product_signup_date($user_id, $product_id)
    {
        global $wpdb;

        $prd = new MeprProduct($product_id);

        // If this is a renewal type product, we should grab the first txn instead of the last.
        $order = ($prd->is_one_time_payment() && $prd->allow_renewal) ? 'ASC' : 'DESC';
        $order = MeprHooks::apply_filters('mepr_user_membership_signup_date_txn_order', $order, $user_id, $product_id);

        // Grab  complete payment OR confirmed confirmation type for this user.
        $txn_id = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            'SELECT id FROM %i WHERE product_id = %d AND user_id = %d ' .
            'AND ( (txn_type IN (%s,%s,%s,%s) AND status = %s) OR (txn_type = %s AND status = %s) )',
            $wpdb->mepr_transactions,
            $product_id,
            $user_id,
            MeprTransaction::$payment_str,
            MeprTransaction::$sub_account_str,
            MeprTransaction::$woo_txn_str,
            MeprTransaction::$fallback_str,
            MeprTransaction::$complete_str,
            MeprTransaction::$subscription_confirmation_str,
            MeprTransaction::$confirmed_str
        ) . ('ASC' === strtoupper((string) $order) ? ' ORDER BY id ASC' : ' ORDER BY id DESC') . ' LIMIT 1');

        // No txn for this user for this product.
        if (empty($txn_id) || $txn_id <= 0) {
            return false;
        }

        // Load up the txn object duh!
        $txn = new MeprTransaction($txn_id);

        // This isn't a subscription, so this should be the only txn for this product.
        $sub = $txn->subscription();
        if (empty($sub)) {
            return $txn->created_at;
        }

        // Get the first real payment txn in this $sub unless it had a free trial - if free trial then we want the drips to start when the free trial started, not when the first payment happened.
        if (!$sub->trial || ($sub->trial && $sub->trial_amount > 0.00)) {
            $_REQUEST['mepr_get_real_payment'] = true; // Try to get a real payment instead of a confirmation txn.
        }

        $first_txn = $sub->first_txn();

        if (!($first_txn instanceof MeprTransaction)) {
            return false;
        } else {
            return $first_txn->created_at;
        }
    }

    /**
     * Get the expiration date for a user's product.
     *
     * @param  integer $user_id    The user ID.
     * @param  integer $product_id The product ID.
     * @param  boolean $return_txn Whether to return the transaction object.
     * @return string|MeprTransaction|false
     */
    public static function get_user_product_expires_at_date($user_id, $product_id, $return_txn = false)
    {
        global $wpdb;

        $select = ($return_txn) ? 'id' : 'expires_at';

        $result = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            'SELECT %i FROM %i WHERE status IN(%s, %s) AND product_id = %d AND user_id = %d ' .
            'ORDER BY expires_at DESC LIMIT 1',
            $select,
            $wpdb->mepr_transactions,
            MeprTransaction::$complete_str,
            MeprTransaction::$confirmed_str,
            $product_id,
            $user_id
        ));

        if ($result && $return_txn) {
            return new MeprTransaction((int)$result);
        }

        return ($result) ? $result : false;
    }

    /**
     * Store the user data.
     *
     * @return integer The user ID.
     * @throws MeprCreateException If the user cannot be saved.
     */
    public function store()
    {
        if (isset($this->ID) and !is_null($this->ID)) {
            $id = wp_update_user((array)$this->rec);
        } else {
            // Check if the email is already in use.
            $maybe_user = get_user_by('email', $this->user_email);

            if (! empty($maybe_user->ID)) { // User with this email, so update.
                $this->ID      = $maybe_user->ID;
                $this->rec->ID = $maybe_user->ID;
                $id            = wp_update_user((array)$this->rec);
            } else { // Insert the user.
                $id = wp_insert_user((array)$this->rec);
            }
        }

        if (is_wp_error($id)) {
            throw new MeprCreateException(sprintf(
                // Translators: %s: error message.
                esc_html__('The user was unable to be saved: %s', 'memberpress'),
                esc_html($id->get_error_message())
            ));
        } else {
            $this->rec->ID = $id;
        }

        $this->store_meta();

        return $id;
    }

    /**
     * Alias of store
     *
     * @return integer The user ID.
     */
    public function save()
    {
        return $this->store();
    }

    /**
     * Store the user meta data.
     *
     * @return void
     */
    public function store_meta()
    {
        update_user_meta($this->ID, self::$first_name_str, $this->first_name);
        update_user_meta($this->ID, self::$last_name_str, $this->last_name);
        update_user_meta($this->ID, self::$signup_notice_sent_str, $this->signup_notice_sent);
    }

    /**
     * Alias of store_meta
     *
     * @return void
     */
    public function save_meta()
    {
        $this->store_meta();
    }

    /**
     * Destroy the user.
     *
     * @param integer|null $reassign The id of the user that takes over the posts and links, or null to delete them.
     *
     * @return MeprUser
     * @throws MeprCreateException If the user cannot be deleted.
     */
    public function destroy($reassign = null)
    {
        if (!function_exists('wp_delete_user')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }

        $res = wp_delete_user($this->ID, $reassign);

        if (false === $res) {
            throw new MeprCreateException(esc_html__('This user was unable to be deleted.', 'memberpress'));
        }

        return $this;
    }

    /**
     * Check if the reset form key is valid.
     *
     * @param  string $key The reset form key.
     * @return boolean
     */
    public function reset_form_key_is_valid($key)
    {
        $wp_user = check_password_reset_key($key, $this->user_login);
        return !is_wp_error($wp_user);
    }

    /**
     * Check if the reset form key has expired.
     *
     * @param  string $key The reset form key.
     * @return boolean
     */
    public function reset_form_key_has_expired($key)
    {
        $wp_user = check_password_reset_key($key, $this->user_login);
        return is_wp_error($wp_user) && 'expired_key' === $wp_user->get_error_code() ? true : false;
    }

    /**
     * Backwards compatibility
     *
     * @deprecated Use send_password_notification('reset')
     * @param      boolean $force_send Whether to force the send.
     * @return     void
     */
    public function send_reset_password_requested_notification($force_send = false)
    {
        $this->send_password_notification('reset', $force_send);
    }

    /**
     * Send reset or set password email
     *
     * @param  string  $type       Reset|Set.
     * @param  boolean $force_send Ignore already_sent.
     * @return void
     */
    public function send_password_notification($type, $force_send = false)
    {
        static $already_sent;

        // Prevent duplicate emails.
        if ($force_send === false && $already_sent === true) {
            return;
        }

        $already_sent = true;
        // Locals for email view.
        $link = $this->reset_password_link();
        if ($link) {
            $locals = [
                'user_login'          => $this->user_login,
                'user_data'           => get_user_by('login', $this->user_login),
                'first_name'          => $this->first_name,
                'mepr_blogname'       => MeprUtils::blogname(),
                'mepr_blogurl'        => home_url(),
                'reset_password_link' => $link,
            ];

            if ($type === 'reset') {
                $this->send_reset_password_notification($locals);
            } else {
                $this->send_set_password_notification($locals);
            }
        }
    }

    /**
     * Send reset password email
     *
     * @param  array $locals Local variables used in view.
     * @return void
     */
    private function send_reset_password_notification($locals = [])
    {
        // Translators: In this string, %s is the Blog Name/Title.
        $subject = apply_filters('retrieve_password_title', sprintf(__('[%s] Password Reset', 'memberpress'), $locals['mepr_blogname']), $locals['user_login'], $locals['user_data']); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHookname

        $view_vars = get_defined_vars();
        $message   = MeprView::capture(static function () use ($view_vars) {
            MeprView::render('/emails/user_reset_password', $view_vars);
        });

        MeprUtils::wp_mail($this->formatted_email(), $subject, $message, ['Content-Type: text/html']);
    }

    /**
     * Send set password email
     *
     * @param  array $locals Local variables used in view.
     * @return void
     */
    private function send_set_password_notification($locals = [])
    {
        // Translators: In this string, %s is the Blog Name/Title.
        $subject = MeprHooks::apply_filters('mepr_set_new_password_title', sprintf(__('[%s] Set Your New Password', 'memberpress'), $locals['mepr_blogname']));

        $view_vars = get_defined_vars();
        $message   = MeprView::capture(static function () use ($view_vars) {
            MeprView::render('/emails/user_set_password', $view_vars);
        });

        MeprUtils::wp_mail($this->formatted_email(), $subject, $message, ['Content-Type: text/html']);
    }

    /**
     * Set the password and send notifications.
     *
     * @param  string $key      The reset key.
     * @param  string $password The new password.
     * @return boolean|void
     */
    public function set_password_and_send_notifications($key, $password)
    {
        static $already_sent;

        // Prevent duplicate emails.
        if ($already_sent === true) {
            return;
        }

        $already_sent = true;


        $mepr_options  = MeprOptions::fetch();
        $mepr_blogname = MeprUtils::blogname();
        $mepr_blogurl  = home_url();

        if ($this->reset_form_key_is_valid($key)) {
            add_filter('send_password_change_email', '__return_false'); // DISABLE WP'S PW CHANGE NOTIFICATION.

            $this->rec->user_pass = $password;
            $this->store();

            $username   = $this->user_login;
            $first_name = $this->first_name;

            // Translators: In this string, %s is the Blog Name/Title.
            $subject = MeprHooks::apply_filters('mepr_admin_pw_reset_title', sprintf(__('[%s] Password Lost/Changed', 'memberpress'), $mepr_blogname));

            $view_vars = get_defined_vars();
            $message   = MeprView::capture(static function () use ($view_vars) {
                MeprView::render('/emails/admin_password_reset', $view_vars);
            });

            MeprUtils::wp_mail_to_admin($subject, $message, ['Content-Type: text/html']);

            $login_link = $mepr_options->login_page_url();

            // Send password email to new user.
            $recipient = $this->formatted_email();

            // Translators: In this string, %s is the Blog Name/Title.
            $subject = MeprHooks::apply_filters('mepr_user_pw_reset_title', sprintf(_x('[%s] Your new Password', 'ui', 'memberpress'), $mepr_blogname));

            $view_vars = get_defined_vars();
            $message   = MeprView::capture(static function () use ($view_vars) {
                MeprView::render('/emails/user_password_was_reset', $view_vars);
            });

            MeprUtils::wp_mail($recipient, $subject, $message, ['Content-Type: text/html']);

            return true;
        }

        return false;
    }

    /**
     * Validate the account.
     *
     * @param  array $params The parameters to validate.
     * @param  array $errors The existing errors.
     * @return array
     */
    public static function validate_account($params, $errors = [])
    {
        $mepr_options = MeprOptions::fetch();

        extract($params, EXTR_SKIP);

        if ($mepr_options->require_fname_lname && (empty($user_first_name) || empty($user_last_name))) {
            $errors[] = __('You must enter both your First and Last name', 'memberpress');
        }

        if (empty($user_email) || !is_email(stripslashes($user_email))) {
            $errors[] = __('You must enter a valid email address', 'memberpress');
        }

        // Old email is not the same as the new, so let's make sure no else has it.
        $user = MeprUtils::get_currentuserinfo(); // Old user info is here since we haven't stored the new stuff yet.
        if ($user !== false && $user->user_email !== stripslashes($user_email) && email_exists(stripslashes($user_email))) {
            $errors[] = __('This email is already in use by another member', 'memberpress');
        }

        return $errors;
    }

    /**
     * Validate the signup.
     *
     * @param  array  $params      The parameters to validate.
     * @param  array  $errors      The existing errors.
     * @param  string $current_url The current URL.
     * @return array
     */
    public static function validate_signup($params, $errors, $current_url = '')
    {
        $mepr_options         = MeprOptions::fetch();
        $custom_fields_errors = [];

        extract($params, EXTR_SKIP);

        if (!MeprUtils::is_user_logged_in()) {
            // Don't validate username shiz if there's no username yo!
            if (!$mepr_options->username_is_email) {
                $user_login = sanitize_user($user_login);

                if (empty($user_login)) {
                    $errors['user_login'] = __('Username must not be blank', 'memberpress');
                }

                if (!preg_match('#^[a-zA-Z0-9_@\.\-\+ ]+$#', $user_login)) { // Emails can have a few more characters - so let's not block an email here.
                    $errors['user_login'] = __('Username must only contain letters, numbers, spaces and/or underscores', 'memberpress');
                }

                if (username_exists($user_login)) {
                    $current_url = urlencode(esc_url_raw($current_url ? $current_url : wp_unslash($_SERVER['REQUEST_URI'] ?? '')));
                    $login_url   = $mepr_options->login_page_url("redirect_to={$current_url}");

                    $errors['user_login'] = sprintf(
                        // Translators: %1$s: opening anchor tag, %2$s: closing anchor tag.
                        __('This username has already been taken. If you are an existing user, please %1$sLogin%2$s first. You will be redirected back here to complete your sign-up afterwards.', 'memberpress'),
                        "<a href=\"{$login_url}\"><strong>",
                        '</strong></a>'
                    );
                }
            }

            if (!is_email(stripslashes($user_email))) {
                $errors['user_email'] = __('Email must be a real and properly formatted email address', 'memberpress');
            }

            if (email_exists($user_email)) {
                $current_url = $current_url ? $current_url : urlencode(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')));
                $login_url   = $mepr_options->login_page_url("redirect_to={$current_url}");

                $errors['user_email'] = sprintf(
                    // Translators: %1$s: opening anchor tag, %2$s: closing anchor tag.
                    __('This email address has already been used. If you are an existing user, please %1$sLogin%2$s to complete your purchase. You will be redirected back here to complete your sign-up afterwards.', 'memberpress'),
                    "<a href=\"{$login_url}\"><strong>",
                    '</strong></a>'
                );
            }

            if ($mepr_options->disable_checkout_password_fields === false) {
                if (empty($mepr_user_password)) {
                    $errors['mepr_user_password'] = __('You must enter a Password.', 'memberpress');
                } else {
                    // Validate password length to prevent DoS attacks.
                    if (! self::validate_password_length($mepr_user_password)) {
                        $errors['mepr_user_password'] = __('Password is too long.', 'memberpress');
                    }
                }

                if (empty($mepr_user_password_confirm)) {
                    $errors['mepr_user_password_confirm'] = __('You must enter a Password Confirmation.', 'memberpress');
                } else {
                    // Validate password confirmation length to prevent DoS attacks.
                    if (! self::validate_password_length($mepr_user_password_confirm)) {
                        $errors['mepr_user_password_confirm'] = __('Password confirmation is too long.', 'memberpress');
                    }
                }

                if ($mepr_user_password !== $mepr_user_password_confirm) {
                    $errors['mepr_user_password_confirm'] = __('Your Password and Password Confirmation don\'t match.', 'memberpress');
                }
            }
        }

        // Honeypot (for logged in and logged out users now).
        if ((isset($mepr_no_val) && !empty($mepr_no_val))) {
            $errors[] = __('Only humans are allowed to register.', 'memberpress');
        }

        if (
            ($mepr_options->show_fname_lname and $mepr_options->require_fname_lname) &&
            (empty($user_first_name) || empty($user_last_name))
        ) {
            $errors[] = __('You must enter both your First and Last name', 'memberpress');
        }

        /*
         * Coupon code validation is added by the coupons module via the
         * mepr_validate_signup filter that both checkout call sites apply.
         */

        if ($mepr_options->require_tos && !isset($mepr_agree_to_tos)) {
            $errors[] = __('You must agree to the Terms of Service', 'memberpress');
        }

        if ($mepr_options->require_privacy_policy && !isset($mepr_agree_to_privacy_policy)) {
            $errors[] = __('You must agree to the Privacy Policy', 'memberpress');
        }

        // The posted membership ID must be a positive whole number naming an existing membership.
        $mepr_product_id = filter_var($mepr_product_id ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $product         = $mepr_product_id === false ? null : new MeprProduct($mepr_product_id);

        if ($product === null || empty($product->ID)) {
            $errors[] = __('Sorry, we were unable to find the membership.', 'memberpress');

            return $errors;
        }

        $product_coupon_code = isset($mepr_coupon_code) ? $mepr_coupon_code : null;
        $product_price       = $product->adjusted_price($product_coupon_code);

        if (!$product->can_you_buy_me()) {
            $user = MeprUtils::get_currentuserinfo();

            if (
                $user instanceof MeprUser &&
                $user->is_already_subscribed_to($product->ID) &&
                !$product->simultaneous_subscriptions &&
                !$product->allow_renewal
            ) {
                $errors[] = sprintf(
                    // Translators: %1$s: product name, %2$s: open link tag, %3$s: close link tag.
                    esc_html__('You are already subscribed to %1$s, %2$sclick here%3$s to view your subscriptions.', 'memberpress'),
                    esc_html($product->post_title),
                    '<a href="' . esc_url(add_query_arg(['action' => 'subscriptions'], $mepr_options->account_page_url())) . '">',
                    '</a>'
                );
            } else {
                if (!empty($product->cannot_purchase_message)) {
                    $errors[] = wpautop(do_shortcode($product->cannot_purchase_message));
                } else {
                    $errors[] = _x('You don\'t have access to purchase this item.', 'ui', 'memberpress');
                }
            }
        }

        // Validate the posted order bumps against the product once. Reused below for the
        // payment-method checks; an unrelated posted product ID therefore cannot force the
        // payment-method requirement, and an invalid bump is reported here.
        $order_bump_product_ids = isset($params['mepr_order_bumps']) && is_array($params['mepr_order_bumps']) ? array_filter(array_map('intval', $params['mepr_order_bumps'])) : [];
        $order_bump_products    = [];
        if (!empty($order_bump_product_ids)) {
            try {
                $order_bump_products = MeprCheckoutCtrl::get_order_bump_products($mepr_product_id, $order_bump_product_ids);
            } catch (Exception $ex) {
                $errors[] = $ex->getMessage();
            }
        }

        // A coupon can zero the base product while a required order bump still needs paying for,
        // so the payment-method check below still fires on an otherwise-free base.
        $order_bump_payment_required = false;
        foreach ($order_bump_products as $order_bump_product) {
            if ($order_bump_product->is_payment_required()) {
                $order_bump_payment_required = true;
                break;
            }
        }

        if (empty($mepr_payment_method) && ($product_price > 0.00 || $order_bump_payment_required)) {
            $errors[] = __('There are no active Payment Methods right now ... please contact the system administrator for help.', 'memberpress');
        }

        // When payment is due, the posted payment method must be among those the checkout offers for this membership.
        if (!empty($mepr_payment_method) && ($product_price > 0.00 || $order_bump_payment_required)) {
            $offered_ids = MeprHooks::apply_filters(
                'mepr_options_helper_payment_methods',
                $product->payment_methods(),
                'mepr_payment_method',
                $product
            );

            if (!in_array($mepr_payment_method, $offered_ids, true)) {
                $errors[] = __('Invalid Payment Method', 'memberpress');
            }
        }

        // Make sure this isn't the logged in purchases form.
        if (!isset($logged_in_purchase) || (isset($logged_in_purchase) && $mepr_options->show_fields_logged_in_purchases)) {
            $custom_fields_errors = MeprUsersCtrl::validate_extra_profile_fields(null, null, null, true, $product);
        }

        // Make sure this isn't the logged in purchases form.
        if (!isset($logged_in_purchase)) {
            $product_required_order_bumps = $product->get_required_order_bumps();

            // If the membership requires order bumps and they are not found in the POST request, enqueue a validation error.
            if (empty($order_bump_product_ids) && ! empty($product_required_order_bumps)) {
                $errors[] = __('Required add-on(s) cannot be removed from this sale.', 'memberpress');
            } elseif (! empty($product_required_order_bumps) && ! empty($order_bump_product_ids)) {
                foreach ($product_required_order_bumps as $required_order_bump_id) {
                    if (! in_array($required_order_bump_id, $order_bump_product_ids, true)) {
                         $errors[] = __('One of the required add-ons cannot be removed from this sale.', 'memberpress');
                         break;
                    }
                }
            }
        }

        return array_merge($errors, $custom_fields_errors);
    }

    /**
     * Validate the login.
     *
     * @param  array $params The parameters to validate.
     * @param  array $errors The existing errors.
     * @return array
     */
    public static function validate_login($params, $errors)
    {
        extract($params, EXTR_SKIP);
        $log = stripcslashes($log); // Necessary to allow apostrophes in email addresses. Yeah, I didn't know that was a thing either.

        if (empty($log)) {
            $errors[] = __('Username must not be blank', 'memberpress');
        }

        // Validate password length to prevent DoS attacks before expensive wp_check_password call.
        if (!empty($pwd) && !self::validate_password_length($pwd)) {
            $errors[] = __('Your username or password was incorrect', 'memberpress');
        }

        // If no errors at this point, let's validate further as it involved DB calls.
        if (empty($errors)) {
            if (is_email($log)) {
                $user = get_user_by('email', $log);

                // Try one more thing before giving up in case their username is an email address but doesn't match their current email address (user_email != user_login).
                if ($user === false) {
                    $user = get_user_by('login', $log);
                }
            } else {
                $user = get_user_by('login', $log);
            }

            if ($user === false) {
                $errors[] = __('Your username or password was incorrect', 'memberpress');
            }
        }

        // If no errors at this point, let's check their password.
        if (empty($errors)) {
            if (! MeprUtils::wp_check_password($user, $pwd)) {
                $errors[] = __('Your username or password was incorrect', 'memberpress');
            }
        }

        return $errors;
    }

    /**
     * Validate the forgot password form.
     *
     * @param  array $params The parameters to validate.
     * @param  array $errors The existing errors.
     * @return array
     */
    public static function validate_forgot_password($params, $errors)
    {
        if (empty($params['mepr_user_or_email'])) {
            $errors[] = __('You must enter a Username or Email', 'memberpress');
        }

        return $errors;
    }

    /**
     * Validate the reset password form.
     *
     * @param  array $params The parameters to validate.
     * @param  array $errors The existing errors.
     * @return array
     */
    public static function validate_reset_password($params, $errors)
    {
        $mepr_options = MeprOptions::fetch();

        if ($mepr_options->enforce_strong_password && isset($params['mp-pass-strength']) && (int) $params['mp-pass-strength'] < MeprZxcvbnCtrl::get_required_int()) {
            $errors[] = __('Your password must meet the minimum strength requirement.', 'memberpress');
        }

        $password         = isset($params['mepr_user_password']) ? $params['mepr_user_password'] : '';
        $password_confirm = isset($params['mepr_user_password_confirm']) ? $params['mepr_user_password_confirm'] : '';

        if (empty($password)) {
            $errors[] = __('You must enter a Password.', 'memberpress');
        } else {
            // Validate password length to prevent DoS attacks.
            if (! self::validate_password_length($password)) {
                $errors[] = __('Password is too long.', 'memberpress');
            }
        }

        if (empty($password_confirm)) {
            $errors[] = __('You must enter a Password Confirmation.', 'memberpress');
        } else {
            // Validate password confirmation length to prevent DoS attacks.
            if (! self::validate_password_length($password_confirm)) {
                $errors[] = __('Password confirmation is too long.', 'memberpress');
            }
        }

        if ($password !== $password_confirm) {
            $errors[] = __("Your Password and Password Confirmation don't match.", 'memberpress');
        }

        return $errors;
    }

    /**
     * Mark a renewal as sent.
     *
     * @param  integer $txn_id The transaction ID.
     * @return boolean
     */
    public function sent_renewal($txn_id)
    {
        return add_user_meta($this->ID, 'mepr_renewal', $txn_id);
    }

    /**
     * Get the renewals for the user.
     *
     * @return array
     */
    public function get_renewals()
    {
        return get_user_meta($this->ID, 'mepr_renewal', false);
    }

    /**
     * Check if a renewal has already been sent.
     *
     * @param  integer $txn_id The transaction ID.
     * @return boolean
     */
    public function renewal_already_sent($txn_id)
    {
        $renewals = $this->get_renewals();
        return (!empty($renewals) and in_array((int) $txn_id, array_map('intval', $renewals), true));
    }

    /**
     * Get the subscriptions for the user.
     *
     * @return array
     */
    public function subscriptions()
    {
        $table = MeprSubscription::account_subscr_table(
            'created_at',
            'DESC',
            '',
            '',
            'any',
            '',
            false,
            [
                'member'   => $this->rec->user_login,
                'statuses' => [
                    MeprSubscription::$active_str,
                    MeprSubscription::$suspended_str,
                    MeprSubscription::$cancelled_str,
                ],
            ],
            MeprHooks::apply_filters('mepr_user_subscriptions_query_cols', ['id','created_at'])
        );

        $subscriptions = [];
        foreach ($table['results'] as $row) {
            if ($row->sub_type === 'subscription') {
                $sub = new MeprSubscription($row->id);
            } elseif ($row->sub_type === 'transaction') {
                $sub = new MeprTransaction($row->id);
            }

            $subscriptions[] = MeprHooks::apply_filters('mepr_user_subscriptions_customize_subscription', $sub, $row, $this);
        }

        return $subscriptions;
    }

    /**
     * Get the transactions for the user.
     *
     * @param  string|null $where Extra WHERE conditions as raw SQL; any values in it must already be prepared.
     * @param  string      $order The column to order by.
     * @param  string      $sort  The sort direction.
     * @return array
     */
    public function transactions($where = null, $order = 'created_at', $sort = 'DESC')
    {
        global $wpdb;

        $sql = $wpdb->prepare('SELECT * FROM %i WHERE user_id=%d', $wpdb->mepr_transactions, $this->ID) .
            (is_null($where) ? '' : " AND {$where}") .
            $wpdb->prepare(' ORDER BY %i', $order) .
            ('ASC' === strtoupper((string) $sort) ? ' ASC' : ' DESC');

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- $where is a SQL fragment the caller has already prepared.
        return $wpdb->get_results($sql);
    }

    /**
     * Get transactions for a product.
     * Does NOT get sub confirmation txns. For right now this is only used for Reminders, but could be used in other places
     *
     * @param  integer $product_id  The product ID.
     * @param  boolean $expired     Whether to include expired transactions.
     * @param  boolean $non_expired Whether to include non-expired transactions.
     * @return array
     */
    public function transactions_for_product($product_id, $expired = false, $non_expired = false)
    {
        global $wpdb;

        $db_lifetime = ($expired) ? '' : $wpdb->prepare('OR expires_at IS NULL OR expires_at = %s', MeprUtils::db_lifetime());
        $where       = $wpdb->prepare(
            'product_id = %d AND txn_type = %s AND status = %s AND (expires_at ',
            $product_id,
            MeprTransaction::$payment_str,
            MeprTransaction::$complete_str
        ) . ($expired ? '<= ' : '>= ') . $wpdb->prepare('%s ', MeprUtils::db_now()) . $db_lifetime . ')';

        return $this->transactions($where);
    }

    /**
     * Get recent transactions for the user.
     *
     * @param  integer $limit The number of transactions to retrieve.
     * @return array
     */
    public function recent_transactions($limit = 5)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $txn_ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE user_id=%d ORDER BY id DESC LIMIT %d',
                $wpdb->mepr_transactions,
                $this->ID,
                $limit
            )
        );

        if (empty($txn_ids)) {
            return [];
        }

        $txns = [];
        foreach ($txn_ids as $txn_id) {
            $txns[] = new MeprTransaction($txn_id);
        }

        return $txns;
    }

    /**
     * Get recent subscriptions for the user.
     *
     * @param  integer $limit The number of subscriptions to retrieve.
     * @return array
     */
    public function recent_subscriptions($limit = 5)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $sub_ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT sub.id FROM %i AS sub WHERE sub.user_id = %d ORDER BY id DESC LIMIT %d',
                $wpdb->mepr_subscriptions,
                $this->ID,
                $limit
            )
        );

        if (empty($sub_ids)) {
            return [];
        }

        $subs = [];
        foreach ($sub_ids as $sub_id) {
            $subs[] = new MeprSubscription($sub_id);
        }

        return $subs;
    }

    /**
     * Get the renewal link for a transaction.
     *
     * @param  integer $txn_id The transaction ID.
     * @return string
     */
    public function renewal_link($txn_id)
    {
        $txn     = new MeprTransaction($txn_id);
        $product = new MeprProduct($txn->product_id);

        if ($product->allow_renewal) {
            return $product->url("?renew=true&uid={$this->uuid}&tid={$txn_id}");
        }

        return '';
    }

    /**
     * Get the reset password link.
     *
     * @return string|false
     */
    public function reset_password_link()
    {
        $mepr_options = MeprOptions::fetch();

        $wp_user = MeprUtils::get_user_by('id', $this->ID);
        // Creates and stores key (user_activation_key) with default expiration of 1 day.
        add_filter('allow_password_reset', 'MeprUser::allow_password_reset', 99, 2);
        $key = get_password_reset_key($wp_user);
        remove_filter('allow_password_reset', 'MeprUser::allow_password_reset', 99);

        $permalink = $mepr_options->login_page_url();
        $delim     = MeprAppCtrl::get_param_delimiter_char($permalink);

        if (is_wp_error($key)) {
            $_REQUEST['error'] = $key->get_error_message();
            return false;
        }

        return "{$permalink}{$delim}action=reset_password&mkey={$key}&u=" . urlencode($this->user_login);
    }

    /**
     * Allow password reset.
     *
     * @param  boolean $allow   Whether to allow password reset.
     * @param  integer $user_id The user ID.
     * @return boolean
     */
    public static function allow_password_reset($allow, $user_id)
    {
        return true;
    }

    /**
     * Returns a list of product ids that the user has or is currently subscribed to
     *
     * @return array
     */
    public function current_and_prior_subscriptions()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $wpdb->get_col(
            $wpdb->prepare(
                'SELECT DISTINCT(product_id) FROM %i WHERE user_id = %d ' .
                'AND ( (txn_type IN (%s,%s,%s,%s) AND status = %s) OR ((txn_type = %s AND status = %s)) )',
                $wpdb->mepr_transactions,
                $this->ID,
                MeprTransaction::$payment_str,
                MeprTransaction::$sub_account_str,
                MeprTransaction::$woo_txn_str,
                MeprTransaction::$fallback_str,
                MeprTransaction::$complete_str,
                MeprTransaction::$subscription_confirmation_str,
                MeprTransaction::$confirmed_str
            )
        );
    }

    /**
     * Get subscription expirations.
     *
     * @param  string  $type            The type of expiration ('all', 'expired').
     * @param  boolean $exclude_stopped Whether to exclude stopped subscriptions.
     * @return array
     */
    public function subscription_expirations($type = 'all', $exclude_stopped = false)
    {
        global $wpdb;

        // Get all recurring subscriptions that
        // are expired but still have an active status.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $res = $wpdb->get_results($wpdb->prepare(
            'SELECT sub.id as id, tr.expires_at AS expires_at ' .
            'FROM %i AS sub ' .
            'JOIN %i AS tr ' .
              'ON tr.id = ( CASE ' .
                           // When 1 or more lifetime txns exist for this sub.
                           'WHEN ( SELECT COUNT(*) ' .
                                    'FROM %i AS etc ' .
                                   'WHERE etc.subscription_id=sub.id ' .
                                     'AND etc.status IN (%s,%s) ' .
                                     'AND etc.expires_at=%s ) > 0 ' .
                           // Use the latest lifetime txn for expiring_txn.
                           'THEN ( SELECT max(etl.id) ' .
                                    'FROM %i AS etl ' .
                                   'WHERE etl.subscription_id=sub.id ' .
                                     'AND etl.status IN (%s,%s) ' .
                                     'AND etl.expires_at=%s ) ' .
                           // Otherwise use the latest complete txn for expiring_txn.
                           'ELSE ( SELECT etr.id ' .
                                    'FROM %i AS etr ' .
                                   'WHERE etr.subscription_id=sub.id ' .
                                     'AND etr.status IN (%s,%s) ' .
                                   'ORDER BY etr.expires_at DESC ' .
                                   'LIMIT 1 ) ' .
                           'END ) ' .
            'WHERE sub.user_id=%d ' .
              'AND tr.expires_at IS NOT NULL ' .
              'AND tr.expires_at > %s ' .
              'AND DATE_ADD(tr.created_at, INTERVAL 1 DAY) <= %s ', // At least a day old here.
            $wpdb->mepr_subscriptions,
            $wpdb->mepr_transactions,
            $wpdb->mepr_transactions,
            MeprTransaction::$complete_str,
            MeprTransaction::$confirmed_str,
            MeprUtils::db_lifetime(),
            $wpdb->mepr_transactions,
            MeprTransaction::$complete_str,
            MeprTransaction::$confirmed_str,
            MeprUtils::db_lifetime(),
            $wpdb->mepr_transactions,
            MeprTransaction::$complete_str,
            MeprTransaction::$confirmed_str,
            $this->ID, // User ID.
            MeprUtils::db_lifetime(),
            MeprUtils::db_now()
        ) .
            ('expired' === $type ? 'AND tr.expires_at <= ' : 'AND tr.expires_at > ') .
            $wpdb->prepare('%s', MeprUtils::db_now()) .
            ($exclude_stopped ? $wpdb->prepare(' AND sub.status = %s', MeprSubscription::$active_str) : ''));

        return $res;
    }

    /**
     * Get the number of logins for the user.
     *
     * @return integer
     */
    public function get_num_logins()
    {
        $mepr_db = MeprDb::fetch();
        $args    = [
            'evt_id_type' => MeprEvent::$users_str,
            'evt_id'      => $this->ID,
            'event'       => MeprEvent::$login_event_str,
        ];
        return $mepr_db->get_count($mepr_db->events, $args);
    }

    /**
     * Get the last login data for the user.
     *
     * @return object|false
     */
    public function get_last_login_data()
    {
        $mepr_db = MeprDb::fetch();
        $args    = [
            'evt_id_type' => MeprEvent::$users_str,
            'evt_id'      => $this->ID,
            'event'       => MeprEvent::$login_event_str,
        ];
        $rec     = $mepr_db->get_records($mepr_db->events, $args, '`created_at` DESC', 1);
        return ( empty($rec) ? false : $rec[0] );
    }

    /**
     * Set the address for the user.
     *
     * @param  array $params The address parameters.
     * @return void
     */
    public function set_address($params)
    {
        update_user_meta($this->ID, 'mepr-address-one', sanitize_text_field(wp_unslash($params['mepr-address-one'])));
        update_user_meta($this->ID, 'mepr-address-two', sanitize_text_field(wp_unslash($params['mepr-address-two'])));
        update_user_meta($this->ID, 'mepr-address-city', sanitize_text_field(wp_unslash($params['mepr-address-city'])));
        update_user_meta($this->ID, 'mepr-address-state', sanitize_text_field(wp_unslash($params['mepr-address-state'])));
        update_user_meta($this->ID, 'mepr-address-zip', sanitize_text_field(wp_unslash($params['mepr-address-zip'])));
        update_user_meta($this->ID, 'mepr-address-country', sanitize_text_field(wp_unslash($params['mepr-address-country'])));
    }

    /**
     * Get the full address for the user.
     *
     * @param  boolean $fallback_to_biz_addr Whether to fallback to business address.
     * @return array
     */
    public function full_address($fallback_to_biz_addr = true)
    {
        return [
            'mepr-address-one'     => $this->address('one', $fallback_to_biz_addr),
            'mepr-address-two'     => $this->address('two', $fallback_to_biz_addr),
            'mepr-address-city'    => $this->address('city', $fallback_to_biz_addr),
            'mepr-address-state'   => $this->address('state', $fallback_to_biz_addr),
            'mepr-address-zip'     => $this->address('zip', $fallback_to_biz_addr),
            'mepr-address-country' => $this->address('country', $fallback_to_biz_addr),
        ];
    }

    /**
     * Get the address for a specific field.
     *
     * @param  string  $field                The address field.
     * @param  boolean $fallback_to_biz_addr Whether to fallback to business address.
     * @return string
     */
    public function address($field, $fallback_to_biz_addr = true)
    {
        if ($this->address_is_set()) {
            return get_user_meta($this->ID, "mepr-address-{$field}", true);
        } elseif ($fallback_to_biz_addr) {
            $mepr_options = MeprOptions::fetch();

            if ($mepr_options->attr('tax_default_address') === 'none') {
                return get_user_meta($this->ID, "mepr-address-{$field}", true);
            } else {
                switch ($field) {
                    case 'one':
                        return $mepr_options->attr('biz_address1');
                    case 'two':
                        return $mepr_options->attr('biz_address2');
                    case 'city':
                        return $mepr_options->attr('biz_city');
                    case 'state':
                        return $mepr_options->attr('biz_state');
                    case 'zip':
                        return $mepr_options->attr('biz_postcode');
                    case 'country':
                        return $mepr_options->attr('biz_country');
                    default:
                        return get_user_meta($this->ID, "mepr-address-{$field}", true);
                }
            }
        } else {
            return '';
        }
    }

    /**
     * Check if the address is set.
     *
     * @return boolean
     */
    public function address_is_set()
    {
        $one = get_user_meta($this->ID, 'mepr-address-one', true);
        // $two      = get_user_meta( $this->ID, 'mepr-address-two', true);
        $city     = get_user_meta($this->ID, 'mepr-address-city', true);
        $state    = get_user_meta($this->ID, 'mepr-address-state', true);
        $country  = get_user_meta($this->ID, 'mepr-address-country', true);
        $postcode = get_user_meta($this->ID, 'mepr-address-zip', true);

        // To update pricing terms string with AJAX, we need to send the POST address
        // This only runs when running AJAX, that's the only place the two actions are set.
        if ($this->use_address_from_request()) {
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- address preview for the checkout AJAX handlers.
            $one      = isset($_POST['mepr-address-one']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-one'])) : '';
            $city     = isset($_POST['mepr-address-city']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-city'])) : '';
            $state    = isset($_POST['mepr-address-state']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-state'])) : '';
            $country  = isset($_POST['mepr-address-country']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-country'])) : '';
            $postcode = isset($_POST['mepr-address-zip']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-zip'])) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Missing
        }

        // Countries that don't have states/provinces don't need state field.
        $state_required = !in_array($country, MeprUtils::get_countries_without_states(), true);

        return (!empty($country) && !empty($postcode) && !empty($city) && !empty($one) && (!$state_required || !empty($state)));
    }

    /**
     * Whether the address in the request data should override the saved user address
     *
     * @return boolean
     */
    public function use_address_from_request()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- address preview for the checkout AJAX handlers.
        $use_address_from_request = false;
        $action                   = isset($_POST['action']) ? sanitize_text_field(wp_unslash($_POST['action'])) : '';

        if (!empty($action) && $action === 'mepr_get_checkout_state') {
            $mepr_options = MeprOptions::fetch();

            if (!MeprUtils::is_user_logged_in() || ($mepr_options->show_address_fields && $mepr_options->show_fields_logged_in_purchases)) {
                $use_address_from_request = true;
            }
        }

        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return $use_address_from_request;
    }

    /**
     * Check if address fields are required for active products
     *
     * @return boolean
     */
    public function show_address_fields()
    {
        $active_products = $this->active_product_subscriptions('products');
        foreach ($active_products as $product) {
            if (!$product->disable_address_fields) {
                return true;
            }
        }
        return empty($active_products); // If the user has no memberships, let's just show the address fields.
    }

    /**
     * Get the tax rate for the user.
     *
     * @param  integer|null $prd_id The product ID.
     * @return MeprTaxRate
     */
    public function tax_rate($prd_id = null)
    {
        // No taxes enabled?
        if (!get_option('mepr_calculate_taxes', false)) {
            return new MeprTaxRate();
        }

        $address = $this->tax_address();

        if ($address === null) {
            return new MeprTaxRate();
        }

        return MeprTaxRate::find_rate([
            'street'   => sprintf('%s %s', $address['line1'], $address['line2']),
            'country'  => $address['country'],
            'state'    => $address['state'],
            'postcode' => $address['postal_code'],
            'city'     => $address['city'],
            'user'     => $this,
            'prd_id'   => $prd_id,
        ]);
    }

    /**
     * Resolve the address the tax system prices this user's purchases with:
     * the merchant's business address by default, replaced by the member's
     * address (or the checkout request's, mid price-string AJAX) when the
     * calculation location is 'customer' or the
     * `mepr_tax_rate_use_customer_address` filter returns true. Returns null
     * when tax is priced without an address — the member has no address
     * while the default-address setting is 'none'.
     *
     * Values are returned as resolved — the state is not validated or
     * converted — so tax_rate() and any consumer recording tax see the same
     * inputs.
     *
     * @return array{line1:string,line2:string,postal_code:string,city:string,state:string,country:string}|null
     */
    public function tax_address(): ?array
    {
        $mepr_options = MeprOptions::fetch();

        $line1    = $mepr_options->attr('biz_address1');
        $line2    = $mepr_options->attr('biz_address2');
        $city     = $mepr_options->attr('biz_city');
        $state    = $mepr_options->attr('biz_state');
        $postcode = $mepr_options->attr('biz_postcode');
        $country  = $mepr_options->attr('biz_country');

        if ($this->address_is_set()) {
            if (
                $mepr_options->attr('tax_calc_location') === 'customer' ||
                MeprHooks::apply_filters('mepr_tax_rate_use_customer_address', false, $this)
            ) {
                if ($this->use_address_from_request()) {
                    // phpcs:disable WordPress.Security.NonceVerification.Missing -- address preview for the checkout AJAX handlers.
                    $line1    = isset($_POST['mepr-address-one']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-one'])) : '';
                    $line2    = isset($_POST['mepr-address-two']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-two'])) : '';
                    $city     = isset($_POST['mepr-address-city']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-city'])) : '';
                    $state    = isset($_POST['mepr-address-state']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-state'])) : '';
                    $country  = isset($_POST['mepr-address-country']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-country'])) : '';
                    $postcode = isset($_POST['mepr-address-zip']) ? sanitize_text_field(wp_unslash($_POST['mepr-address-zip'])) : '';
                    // phpcs:enable WordPress.Security.NonceVerification.Missing
                } else {
                    $line1    = $this->address('one');
                    $line2    = $this->address('two');
                    $city     = $this->address('city');
                    $state    = $this->address('state');
                    $country  = $this->address('country');
                    $postcode = $this->address('zip');
                }
            }
        } elseif ($mepr_options->attr('tax_default_address') === 'none') {
            return null;
        }

        return [
            'line1'       => $line1,
            'line2'       => $line2,
            'postal_code' => $postcode,
            'city'        => $city,
            'state'       => $state,
            'country'     => strtoupper((string) $country),
        ];
    }

    /**
     * Calculate the tax for a subtotal.
     *
     * For a reverse-charged business rate, no tax is collected: tax_amount
     * zeroes. Under net-price VAT removal the VAT on the net books as
     * tax_reversal_amount, recorded so the invoice can show it. Without
     * removal the customer pays the full price and no reversal books.
     *
     * The subtotal is a net price, so a half-cent tax rounds half up, as
     * Stripe rounds the tax it computes on an exclusive price.
     *
     * @param  float   $subtotal     The subtotal amount.
     * @param  integer $num_decimals The number of decimals.
     * @param  integer $prd_id       The product ID.
     * @return array{string, string, float, float, string, string, float} The amount, total, tax_rate, tax_amount, tax_desc, tax_class, and tax_reversal_amount.
     */
    public function calculate_tax($subtotal, $num_decimals = 2, $prd_id = null)
    {
        return $this->calculate_tax_split((float) $subtotal, (int) $num_decimals, $prd_id, PHP_ROUND_HALF_UP);
    }

    /**
     * Split a subtotal into its net, total and tax fields, settling a tie at
     * the last decimal of the tax on a rate without components with the
     * given mode.
     *
     * A rate with components rounds each component half away from zero
     * whatever the mode, matching Stripe Tax.
     *
     * @param  float        $subtotal     The net amount.
     * @param  integer      $num_decimals The number of decimals.
     * @param  integer|null $prd_id       The product ID.
     * @param  integer      $rounding     PHP_ROUND_HALF_UP for a net price, PHP_ROUND_HALF_DOWN for a net carved out of a gross.
     * @return array{string, string, float, float, string, string, float} The amount, total, tax_rate, tax_amount, tax_desc, tax_class, and tax_reversal_amount.
     */
    private function calculate_tax_split(float $subtotal, int $num_decimals, $prd_id, int $rounding): array
    {
        $rate = $this->tax_rate($prd_id);

        if (!empty($rate->components)) {
            // An automatic-tax rate carries its component percentages
            // (compound jurisdictions levy several on one sale). The
            // estimate replicates Stripe's per-component rounding to match
            // the charged amounts.
            $tax_amount = MeprTaxRate::component_tax($subtotal, $rate->components, $num_decimals);
        } else {
            // A rate without components (any rate-based engine) rounds the
            // tax on the whole blended rate.
            $tax_amount = MeprTaxRate::blended_tax($subtotal, (float) $rate->tax_rate, $num_decimals, $rounding);
        }

        $total               = MeprUtils::format_float(($subtotal + $tax_amount), $num_decimals);
        $tax_reversal_amount = 0.00;

        if ($rate->customer_type === 'business' && $rate->vat_removal) {
            if ($subtotal > 0) {
                $minimum_amount = MeprUtils::get_minimum_amount();

                if ($minimum_amount && $subtotal < $minimum_amount) {
                    $subtotal   = $minimum_amount;
                    $tax_amount = 0.00;
                }
            }

            $total               = MeprUtils::format_float($subtotal, $num_decimals);
            $tax_reversal_amount = $tax_amount;
            $tax_amount          = 0.00;
        } elseif ($rate->customer_type === 'business' && $rate->reverse_charge) {
            // Reverse-charge without removal: collect no tax and charge the
            // listed price in full; the would-be rate is display-only and no
            // reversal is booked (nothing is stripped from the price).
            $total      = MeprUtils::format_float($subtotal, $num_decimals);
            $tax_amount = 0.00;
        }

        return [MeprUtils::format_float($total - $tax_amount), $total, $rate->tax_rate, $tax_amount, $rate->tax_desc, $rate->tax_class, $tax_reversal_amount];
    }

    /**
     * Calculate the tax fields for a known gross (tax-inclusive) amount.
     *
     * The gross is authoritative: the tax is carved out of it (per component
     * under automatic tax) and the net is the remainder. The returned total
     * therefore always equals the gross to the cent. Use this whenever the
     * caller knows the amount the customer sees or was charged, such as an
     * advertised inclusive price or a recorded charge. Recomposing a total
     * from a rounded net and a rounded tax can drift a cent off the real
     * amount. A VAT-removal result (a qualifying business charged the net
     * price) keeps its net-total semantics untouched: the total is the net
     * and the removed VAT books as tax_reversal_amount.
     *
     * A half-cent tax carved out of the gross rounds half down, so the net
     * rounds half up and the tax is the rest of the gross, as Stripe splits
     * an inclusive price. The same split recovers the tax Stripe added to an
     * exclusive price from the charged gross.
     *
     * @param  float        $gross        The tax-inclusive gross amount.
     * @param  integer      $num_decimals The number of decimals.
     * @param  integer|null $prd_id       The product ID.
     * @return array{string, string, float, float, string, string, float} The amount, total, tax_rate, tax_amount, tax_desc, tax_class, and tax_reversal_amount.
     */
    public function calculate_tax_from_gross(float $gross, int $num_decimals = 2, ?int $prd_id = null): array
    {
        $prd      = empty($prd_id) ? null : new MeprProduct($prd_id);
        $subtotal = $this->calculate_subtotal($gross, null, $num_decimals, $prd);
        $result   = $this->calculate_tax_split($subtotal, $num_decimals, $prd_id, PHP_ROUND_HALF_DOWN);

        // A positive tax_reversal_amount means VAT removal applied (a
        // qualifying business charged the net price): the total IS the net
        // with the removed VAT booked aside, so the gross is deliberately
        // not preserved there.
        if ($result[6] > 0) {
            return $result;
        }

        $total      = MeprUtils::format_float($gross, $num_decimals);
        $tax_amount = $result[3];

        return [MeprUtils::format_float($gross - $tax_amount, $num_decimals), $total, $result[2], $tax_amount, $result[4], $result[5], $result[6]];
    }

    /**
     * Calculate the subtotal from a total.
     *
     * @param  float            $total        The total amount.
     * @param  float|null       $percent      The tax percentage.
     * @param  integer          $num_decimals The number of decimals.
     * @param  MeprProduct|null $prd          The product object.
     * @return float
     */
    public function calculate_subtotal($total, $percent = null, $num_decimals = 2, $prd = null)
    {
        $prd_id = $prd instanceof MeprProduct ? $prd->ID : null;
        if (is_null($percent)) {
            $rate    = $this->tax_rate($prd_id);
            $percent = $rate->tax_rate;
        }

        if (! is_null($prd) && $prd->is_tax_exempt()) {
            $percent = 0;
        }

        return ($total / (1 + ($percent / 100)));
    }

    /**
     * Get the formatted address for the user.
     *
     * @return string
     */
    public function formatted_address()
    {
        $addr1   = get_user_meta($this->ID, 'mepr-address-one', true);
        $addr2   = get_user_meta($this->ID, 'mepr-address-two', true);
        $city    = get_user_meta($this->ID, 'mepr-address-city', true);
        $state   = get_user_meta($this->ID, 'mepr-address-state', true);
        $zip     = get_user_meta($this->ID, 'mepr-address-zip', true);
        $country = get_user_meta($this->ID, 'mepr-address-country', true);

        // Check if state is required for this country.
        $state_required = !in_array($country, MeprUtils::get_countries_without_states(), true);

        if (
            empty($addr1) or empty($city) or
            empty($zip) or ($state_required && empty($state))
        ) {
            return '';
        }

        $addr = $addr1;

        if ($addr2 and !empty($addr2)) {
            $addr .= "<br/>{$addr2}";
        }
        if ($country and !empty($country)) {
            $country = "<br/>{$country}";
        } else {
            $country = '';
        }

        // Format address differently based on whether state is provided.
        if (!empty($state)) {
            $addr = sprintf(
                // Translators: %1$s: address line 1, %2$s: city, %3$s: state, %4$s: zip, %5$s: country.
                __('<br/>%1$s<br/>%2$s, %3$s %4$s%5$s<br/>', 'memberpress'),
                $addr,
                $city,
                $state,
                $zip,
                $country
            );
        } else {
            $addr = sprintf(
                // Translators: %1$s: address line 1, %2$s: city, %3$s: zip, %4$s: country.
                __('<br/>%1$s<br/>%2$s %3$s%4$s<br/>', 'memberpress'),
                $addr,
                $city,
                $zip,
                $country
            );
        }

        return MeprHooks::apply_filters('mepr_user_formatted_address', $addr, $this);
    }

    /**
     * Get the formatted email for the user.
     *
     * @return string
     */
    public function formatted_email()
    {
        return str_replace(',', '', (string) $this->full_name()) . " <{$this->user_email}>";
    }

    /**
     * Check if the account form is manually placed.
     *
     * @param  WP_Post $post The post object.
     * @return boolean
     */
    public static function manually_place_account_form($post)
    {
        return ($post instanceof WP_Post && ( preg_match('~\[(mepr_account_form|mepr-account-form)~', $post->post_content) || has_block('memberpress/pro-account-tabs') || has_block('memberpress/readylaunch-account') ) );
    }

    /**
     * Check if the page is an account page.
     *
     * @param  WP_Post $post The post object.
     * @return boolean
     */
    public static function is_account_page($post)
    {
        $mepr_options = MeprOptions::fetch();

        $is_account_page = (
        ($post instanceof WP_Post && $post->ID === $mepr_options->account_page_id) ||
        self::manually_place_account_form($post)
        );

        return MeprHooks::apply_filters('mepr_is_account_page', $is_account_page, $post);
    }

    /**
     * Check if the page is a login page.
     *
     * @param  WP_Post $post The post object.
     * @return boolean
     */
    public static function is_login_page($post)
    {
        $mepr_options = MeprOptions::fetch();
        return ($post instanceof WP_Post &&
            ($post->ID === $mepr_options->login_page_id ||
             preg_match('~\[(mepr_login_form|mepr-login-form)~', $post->post_content))
             || has_block('memberpress/pro-login-form'));
    }

    /**
     * Get custom profile values.
     *
     * @param  boolean $force_all Whether to force all fields.
     * @return array
     */
    public function custom_profile_values($force_all = false)
    {
        $fields = $this->custom_profile_fields($force_all);
        $values = [];

        foreach ($fields as $field) {
            $values[$field->field_key] = get_user_meta($this->ID, $field->field_key, true);
        }

        return $values;
    }

    /**
     * Get custom profile field definitions for this member (membership active-field rules).
     *
     * When any membership uses "Customize User Information Fields", only fields set as Active
     * Fields on the member's subscription(s) are included. Otherwise all global fields are
     * included (including members without an active subscription).
     *
     * Registration forms use MeprProduct::custom_profile_fields(). For the account page use
     * account_custom_profile_fields(), which also requires global Show in Account.
     *
     * @param  boolean $force_all Whether to force all fields.
     * @return array
     */
    public function custom_profile_fields($force_all = false)
    {
        return $this->resolve_custom_profile_fields(
            $force_all,
            $this->show_all_custom_fields_on_account($force_all)
        );
    }

    /**
     * Get custom profile fields for the member account page.
     *
     * A field must be Active on a membership the user subscribes to (see custom_profile_fields())
     * and have global Show in Account enabled.
     *
     * @param  boolean $force_all Whether to force all fields (ignores show_in_account).
     * @return array
     */
    public function account_custom_profile_fields($force_all = false)
    {
        $show_all = $this->show_all_custom_fields_on_account($force_all);
        $fields   = $this->resolve_custom_profile_fields($force_all, $show_all);

        if ($show_all) {
            return $fields;
        }

        return array_values(array_filter($fields, static function ($row) {
            if (!is_object($row)) {
                return false;
            }

            return !isset($row->show_in_account) || $row->show_in_account;
        }));
    }

    /**
     * Resolve custom fields from Active Field slugs on the member's subscriptions.
     *
     * @return array
     */
    private function fields_for_member_membership_active_slugs()
    {
        $mepr_options = MeprOptions::fetch();
        $slugs        = [];
        $rows         = [];

        $prods = $this->active_product_subscriptions('products');

        if (empty($prods)) {
            return [];
        }

        foreach ($prods as $p) {
            if (!$p instanceof MeprProduct) {
                continue;
            }

            if ($p->customize_profile_fields) {
                $slugs = array_merge($slugs, (array) $p->custom_profile_fields);
            } else {
                return $mepr_options->custom_fields;
            }
        }

        if (empty($slugs)) {
            return [];
        }

        $slugs = array_unique($slugs, SORT_STRING);

        foreach ($mepr_options->custom_fields as $row) {
            if (in_array($row->field_key, $slugs, true)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Whether to bypass membership active-field rules and use all global fields.
     *
     * @param  boolean $force_all Whether to force all fields.
     * @return boolean
     */
    private function show_all_custom_fields_on_account($force_all)
    {
        return $force_all || MeprHooks::apply_filters('mepr_show_all_custom_fields_on_account', $force_all);
    }

    /**
     * Resolve custom profile field definitions for this member.
     *
     * @param  boolean $force_all Whether to force all fields.
     * @param  boolean $show_all  Whether show-all filter already evaluated.
     * @return array
     */
    private function resolve_custom_profile_fields($force_all, $show_all)
    {
        $mepr_options = MeprOptions::fetch();
        $fields       = is_array($mepr_options->custom_fields) ? $mepr_options->custom_fields : [];

        if ($show_all || 0 === $this->count_memberships_with_customized_profile_fields()) {
            return $this->apply_custom_profile_fields_filter($fields, $force_all);
        }

        return $this->apply_custom_profile_fields_filter(
            $this->fields_for_member_membership_active_slugs(),
            $force_all
        );
    }

    /**
     * Count published memberships with customized profile fields enabled.
     *
     * @return integer
     */
    private function count_memberships_with_customized_profile_fields()
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            'SELECT COUNT(*)
            FROM %i AS pm
            WHERE pm.meta_key = %s
            AND pm.meta_value = %s
            AND pm.post_id IN (
                SELECT p.ID
                FROM %i AS p
                WHERE p.post_status = %s
                AND p.post_type = %s
            )',
            $wpdb->postmeta,
            MeprProduct::$customize_profile_fields_str,
            '1',
            $wpdb->posts,
            'publish',
            MeprProduct::$cpt
        ));
    }

    /**
     * Apply the mepr_user_custom_profile_fields filter.
     *
     * @param  array   $fields    Field definitions.
     * @param  boolean $force_all Whether all fields were forced.
     * @return array
     */
    private function apply_custom_profile_fields_filter($fields, $force_all)
    {
        return MeprHooks::apply_filters('mepr_user_custom_profile_fields', $fields, $this, $force_all);
    }

    /**
     * Set the password for the user.
     * We have to bypass the magic attribute for this since it's a special property.
     *
     * @param  string $password The password.
     * @return void
     */
    public function set_password($password)
    {
        $this->rec->user_pass = $password;
    }

    /**
     * Update the transaction meta for the user.
     * No longer used - we should verify that this isn't used anywhere in MP or our add-ons
     * before deleting this function
     *
     * @return void
     */
    public function update_txn_meta()
    {
        $latest_txn = $this->latest_txn;
        if ($latest_txn instanceof MeprTransaction && $latest_txn->id > 0) {
            update_user_meta($this->ID, 'mepr_latest_txn_date', $latest_txn->created_at);
        } else {
            update_user_meta($this->ID, 'mepr_latest_txn_date', false);
        }

        update_user_meta($this->ID, 'mepr_txn_count', $this->txn_count);
        update_user_meta($this->ID, 'mepr_active_txn_count', $this->active_txn_count);
        update_user_meta($this->ID, 'mepr_expired_txn_count', $this->expired_txn_count);
        update_user_meta($this->ID, 'mepr_total_spent', $this->total_spent);
        update_user_meta($this->ID, 'mepr_memberships', $this->memberships);
    }

    /**
     * List users in a table.
     *
     * @param  string     $order_by       The order by clause.
     * @param  string     $order          The order direction.
     * @param  string     $paged          The paged parameter.
     * @param  string     $search         The search term.
     * @param  string     $search_field   The search field.
     * @param  integer    $perpage        The number of items per page.
     * @param  array|null $params         The additional parameters.
     * @param  boolean    $include_fields Whether to include custom fields.
     * @return array
     */
    public static function list_table(
        $order_by = '',
        $order = '',
        $paged = '',
        $search = '',
        $search_field = 'any',
        $perpage = 10,
        $params = null,
        $include_fields = false
    ) {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        if (is_null($params)) {
            $params = MeprUtils::list_params([
                'month'      => ['absint'],
                'day'        => ['absint'],
                'year'       => ['absint'],
                'status'     => ['sanitize_key'],
                'membership' => ['absint'],
                'prd_id'     => ['absint'],
            ]);
        }

        $mepr_options = MeprOptions::fetch();

        if (empty($order_by)) {
            $order_by = 'registered';
            $order    = 'DESC';
        }

        $membership_ids = self::members_list_membership_ids();

        $cols = [
            'ID'                   => 'u.ID',
            'username'             => 'u.user_login',
            'email'                => 'u.user_email',
            'name'                 => "CONCAT(pm_last_name.meta_value, ', ', pm_first_name.meta_value)",
            'first_name'           => 'pm_first_name.meta_value',
            'last_name'            => 'pm_last_name.meta_value',
            'txn_count'            => 'IFNULL(m.txn_count,0)',
            'active_txn_count'     => 'IFNULL(m.active_txn_count,0)',
            'expired_txn_count'    => 'IFNULL(m.expired_txn_count,0)',
            'trial_txn_count'      => 'IFNULL(m.trial_txn_count,0)',
            'sub_count'            => 'IFNULL(m.sub_count,0)',
            'active_sub_count'     => 'IFNULL(m.active_sub_count,0)',
            'pending_sub_count'    => 'IFNULL(m.pending_sub_count,0)',
            'suspended_sub_count'  => 'IFNULL(m.suspended_sub_count,0)',
            'cancelled_sub_count'  => 'IFNULL(m.cancelled_sub_count,0)',
            'latest_txn_date'      => 'IFNULL(latest_txn.created_at,NULL)',
            'first_txn_date'       => 'IFNULL(first_txn.created_at,NULL)',
            'status'               => self::members_list_status_sql($membership_ids),
            'memberships'          => "IFNULL(m.memberships,'')",
            'inactive_memberships' => "IFNULL(m.inactive_memberships,'')",
            'last_login_date'      => 'IFNULL(last_login.created_at, NULL)',
            'login_count'          => 'IFNULL(m.login_count,0)',
            'total_spent'          => 'IFNULL(m.total_spent,0.00)',
            'registered'           => 'u.user_registered',
        ];

        $args = [];

        if (is_multisite()) {
            // $blog_id = get_current_blog_id();
            // $blog_user_ids = get_users(array('blog_id'=>$blog_id,'fields'=>'ID'));
            // $args[] = 'u.ID IN (' . implode(',',$blog_user_ids) . ')';
            $args[] = $wpdb->prepare(
                '
          (SELECT COUNT(*)
             FROM %i AS um_cap
            WHERE um_cap.user_id=u.ID
              AND um_cap.meta_key=%s) > 0
        ',
                $wpdb->usermeta,
                $wpdb->get_blog_prefix() . 'user_level'
            );
        }

        if (isset($params['month']) && is_numeric($params['month'])) {
            $args[] = $wpdb->prepare('MONTH(u.user_registered) = %s', $params['month']);
        }

        if (isset($params['day']) && is_numeric($params['day'])) {
            $args[] = $wpdb->prepare('DAY(u.user_registered) = %s', $params['day']);
        }

        if (isset($params['year']) && is_numeric($params['year'])) {
            $args[] = $wpdb->prepare('YEAR(u.user_registered) = %s', $params['year']);
        }

        if (isset($params['status']) && in_array($params['status'], ['active', 'inactive', 'expired', 'none'], true)) {
            if ($params['status'] === 'active') {
                $args[] = '(' . self::members_list_active_sql($membership_ids) . ' OR ' .
                    self::members_list_trial_sql($membership_ids) . ')';
            } elseif ($params['status'] === 'inactive') {
                $args[] = 'NOT (' . self::members_list_active_sql($membership_ids) . ')';
                $args[] = self::members_list_expired_sql($membership_ids);
                $args[] = 'NOT (' . self::members_list_trial_sql($membership_ids) . ')';
            } elseif ($params['status'] === 'expired') {
                if (null === $membership_ids) {
                    $args[] = "m.inactive_memberships <> ''";  // $args[] = 'm.expired_txn_count > 0'; Does not work here, will pull all members because active subscriptions will have expired transactions.
                } else {
                    $args[] = self::members_list_ids_sql('m.inactive_memberships', $membership_ids);
                }
            } elseif ($params['status'] === 'none') {
                $args[] = 'NOT (' . self::members_list_active_sql($membership_ids) . ')';
                $args[] = 'NOT (' . self::members_list_expired_sql($membership_ids) . ')';
                $args[] = 'NOT (' . self::members_list_trial_sql($membership_ids) . ')';
            }
        }

        if (isset($params['membership']) && !empty($params['membership']) && is_numeric($params['membership'])) {
            // $args[] = $wpdb->prepare("%s IN (m.memberships)",$params['membership']);
            if (isset($params['status']) && !in_array($params['status'], ['all', 'none'], true)) {
                if ($params['status'] === 'active') {
                    // Search in active memberships only.
                    $args[] = $wpdb->prepare("m.memberships RLIKE '(^|,)%d(,|$)'", $params['membership']);
                } elseif ($params['status'] === 'expired' || $params['status'] === 'inactive') {
                    // Search in inactive memberships only.
                    $args[] = $wpdb->prepare("m.inactive_memberships RLIKE '(^|,)%d(,|$)'", $params['membership']);
                }
            } else {
                // Search in both.
                $args[] = $wpdb->prepare("(m.memberships RLIKE '(^|,)%d(,|$)' OR m.inactive_memberships RLIKE '(^|,)%d(,|$)')", $params['membership'], $params['membership']);
            }
        }

        if (isset($params['prd_id']) && !empty($params['prd_id']) && is_numeric($params['prd_id'])) {
            // $args[] = $wpdb->prepare("%s IN (m.memberships)",$params['prd_id']);
            if (isset($params['status']) && !in_array($params['status'], ['all', 'none'], true)) {
                if ($params['status'] === 'active') {
                    // Search in active memberships only.
                    $args[] = $wpdb->prepare("m.memberships RLIKE '(^|,)%d(,|$)'", $params['prd_id']);
                } elseif ($params['status'] === 'expired' || $params['status'] === 'inactive') {
                    // Search in inactive memberships only.
                    $args[] = $wpdb->prepare("m.inactive_memberships RLIKE '(^|,)%d(,|$)'", $params['prd_id']);
                }
            } else {
                // Search in both.
                $args[] = $wpdb->prepare("(m.memberships RLIKE '(^|,)%d(,|$)' OR m.inactive_memberships RLIKE '(^|,)%d(,|$)')", $params['prd_id'], $params['prd_id']);
            }
        }

        $joins = [
            $wpdb->prepare(
                "LEFT JOIN %i AS pm_first_name ON pm_first_name.user_id = u.ID AND pm_first_name.meta_key='first_name'",
                $wpdb->usermeta
            ),
            $wpdb->prepare(
                "LEFT JOIN %i AS pm_last_name ON pm_last_name.user_id = u.ID AND pm_last_name.meta_key='last_name'",
                $wpdb->usermeta
            ),
            $wpdb->prepare('/* IMPORTANT */ JOIN %i AS m ON m.user_id=u.ID', $mepr_db->members),
            $wpdb->prepare('LEFT JOIN %i AS first_txn ON m.first_txn_id=first_txn.id', $mepr_db->transactions),
            $wpdb->prepare('LEFT JOIN %i AS latest_txn ON m.latest_txn_id=latest_txn.id', $mepr_db->transactions),
            $wpdb->prepare('LEFT JOIN %i AS last_login ON m.last_login_id=last_login.id', $mepr_db->events),
        ];

        // Include custom fields in results?
        if ($include_fields) {
            $custom_fields = array_merge($mepr_options->address_fields, $mepr_options->custom_fields);

            foreach ($custom_fields as $i => $field) {
                $col = "pm_col_{$i}";
                // One row per user, read whole: GROUP_CONCAT truncates at group_concat_max_len
                // (1KB default), corrupting serialized values. Oldest row wins, as get_user_meta() does.
                $cols[$field->field_key] = $wpdb->prepare(
                    "
            IFNULL(
              (
                SELECT %i.meta_value
                  FROM %i AS %i
                 WHERE %i.meta_key=%s
                   AND %i.user_id=u.ID
                 ORDER BY %i.umeta_id ASC
                 LIMIT 1
              ),
              ''
            )
          ",
                    $col,
                    $wpdb->usermeta,
                    $col,
                    $col,
                    $field->field_key,
                    $col,
                    $col
                );
            }

            if (get_option('mepr_calculate_taxes') && get_option('mepr_vat_enabled')) {
                $vat_id_keys = ['mepr_vat_customer_type', 'mepr_vat_number'];
                foreach ($vat_id_keys as $vat_id_key) {
                    $cols[$vat_id_key] = $wpdb->prepare(
                        "
            IFNULL(
              (
                SELECT meta_value
                FROM %i
                WHERE meta_key = %s
                AND user_id = u.ID
                LIMIT 1
              ),
              ''
            )
            ",
                        $wpdb->usermeta,
                        $vat_id_key
                    );
                }
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $stripe_customer_id_keys = $wpdb->get_col($wpdb->prepare(
                'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s',
                $wpdb->usermeta,
                $wpdb->esc_like('_mepr_stripe_customer_id_') . '%'
            ));

            if (is_array($stripe_customer_id_keys)) {
                foreach ($stripe_customer_id_keys as $stripe_customer_id_key) {
                    $cols[$stripe_customer_id_key] = $wpdb->prepare(
                        "
            IFNULL(
              (
                SELECT meta_value
                FROM %i
                WHERE meta_key = %s
                AND user_id = u.ID
                LIMIT 1
              ),
              ''
            )
            ",
                        $wpdb->usermeta,
                        $stripe_customer_id_key
                    );
                }
            }
        }

        $list = MeprDb::list_table($cols, "{$wpdb->users} AS u", $joins, $args, $order_by, $order, $paged, $search, $search_field, $perpage); // , false, true);

        if (null !== $membership_ids) {
            foreach ((array) $list['results'] as $row) {
                self::members_list_keep_row($row, $membership_ids);
            }
        }

        return $list;
    }

    /**
     * Stored member row of one user with the status and product columns the Members list shows.
     *
     * @param  integer $user_id The user ID.
     * @return object|null Null when the user has no stored member row.
     */
    public static function members_list_row(int $user_id)
    {
        global $wpdb;

        $mepr_db        = MeprDb::fetch();
        $membership_ids = self::members_list_membership_ids();
        $status         = self::members_list_status_sql($membership_ids);

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table and status SQL are built internally.
        $query = "SELECT m.*, {$status} AS status FROM {$mepr_db->members} AS m WHERE m.user_id = %d";
        $row   = $wpdb->get_row($wpdb->prepare($query, $user_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        if (!is_object($row)) {
            return null;
        }

        if (null !== $membership_ids) {
            self::members_list_keep_row($row, $membership_ids);
        }

        return $row;
    }

    /**
     * Keeps only Membership products in the product columns of a members row.
     *
     * @param  object $row            The members row.
     * @param  array  $membership_ids Membership product IDs.
     * @return void
     */
    private static function members_list_keep_row($row, array $membership_ids)
    {
        $is_membership = array_flip($membership_ids);

        $row->memberships          = self::members_list_keep_ids($row->memberships, $is_membership);
        $row->inactive_memberships = self::members_list_keep_ids($row->inactive_memberships, $is_membership);
    }

    /**
     * Membership product IDs for the Members list status column, filters and product columns.
     *
     * Null when the cart is off or no product is Digital or Physical, so they keep their cached values.
     *
     * @return array|null
     */
    private static function members_list_membership_ids()
    {
        if (!MeprOptions::cart_enabled()) {
            return null;
        }

        $product_query = [
            'post_type'        => MeprProduct::$cpt,
            'post_status'      => array_keys(get_post_stati()),
            'fields'           => 'ids',
            'numberposts'      => -1,
            'suppress_filters' => true,
        ];

        $other_ids = get_posts(array_merge($product_query, [
            'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                [
                    'key'     => MeprProduct::$type_str,
                    'value'   => MeprProduct::non_membership_types(),
                    'compare' => 'IN',
                ],
            ],
        ]));

        if (empty($other_ids)) {
            return null;
        }

        $membership_ids = [];

        foreach (get_posts($product_query) as $product_id) {
            if (!in_array($product_id, $other_ids, true)) {
                $membership_ids[] = (int) $product_id;
            }
        }

        return $membership_ids;
    }

    /**
     * Membership product IDs from a cached product IDs column value.
     *
     * @param  string $ids           Comma separated product IDs.
     * @param  array  $is_membership Membership product IDs as keys.
     * @return string
     */
    private static function members_list_keep_ids($ids, array $is_membership)
    {
        $kept = [];

        foreach (explode(',', (string) $ids) as $id) {
            if (isset($is_membership[(int) $id])) {
                $kept[] = $id;
            }
        }

        return implode(',', $kept);
    }

    /**
     * SQL condition for a members row with an active purchase and an active Membership product.
     *
     * @param  array|null $membership_ids Membership product IDs, or null to use the cached count alone.
     * @return string
     */
    private static function members_list_active_sql($membership_ids)
    {
        if (null === $membership_ids) {
            return 'm.active_txn_count > 0';
        }

        return '(m.active_txn_count > 0 AND ' . self::members_list_ids_sql('m.memberships', $membership_ids) . ')';
    }

    /**
     * SQL condition for a members row with a free trial and an active Membership product.
     *
     * @param  array|null $membership_ids Membership product IDs, or null to use the cached count alone.
     * @return string
     */
    private static function members_list_trial_sql($membership_ids)
    {
        if (null === $membership_ids) {
            return 'm.trial_txn_count > 0';
        }

        return '(m.trial_txn_count > 0 AND ' . self::members_list_ids_sql('m.memberships', $membership_ids) . ')';
    }

    /**
     * SQL for the Members list status column (CSV export and Status sort).
     *
     * @param  array|null $membership_ids Membership product IDs, or null to use the cached counts alone.
     * @return string
     */
    private static function members_list_status_sql($membership_ids)
    {
        if (null === $membership_ids) {
            return "CASE WHEN active_txn_count>0 THEN 'active' WHEN trial_txn_count>0 THEN 'active' " .
                "WHEN expired_txn_count>0 THEN 'expired' ELSE 'none' END";
        }

        return 'CASE WHEN ' . self::members_list_active_sql($membership_ids) . " THEN 'active'" .
            ' WHEN ' . self::members_list_trial_sql($membership_ids) . " THEN 'active'" .
            ' WHEN ' . self::members_list_expired_sql($membership_ids) . " THEN 'expired'" .
            " ELSE 'none' END";
    }

    /**
     * SQL condition for a members row with an expired purchase and a Membership product, expired or still held.
     *
     * @param  array|null $membership_ids Membership product IDs, or null to use the cached count alone.
     * @return string
     */
    private static function members_list_expired_sql($membership_ids)
    {
        if (null === $membership_ids) {
            return 'm.expired_txn_count > 0';
        }

        // The inactive column drops products still held, so a held Membership is matched in the memberships column.
        $held = self::members_list_ids_sql('m.inactive_memberships', $membership_ids) . ' OR ' .
            self::members_list_ids_sql('m.memberships', $membership_ids);

        return "(m.expired_txn_count > 0 AND ({$held}))";
    }

    /**
     * SQL condition for a cached product IDs column that holds a Membership product.
     *
     * @param  string $column         The cached product IDs column.
     * @param  array  $membership_ids Membership product IDs.
     * @return string
     */
    private static function members_list_ids_sql($column, array $membership_ids)
    {
        global $wpdb;

        if (empty($membership_ids)) {
            return '0 = 1';
        }

        // Small patterns keep the regular expression within every database engine's limits.
        $conditions = [];

        foreach (array_chunk($membership_ids, 50) as $chunk) {
            $pattern = '(^|,)(' . implode('|', $chunk) . ')(,|$)';

            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The column is fixed by list_table().
            $conditions[] = $wpdb->prepare("IFNULL({$column}, '') RLIKE %s", $pattern);
        }

        return '(' . implode(' OR ', $conditions) . ')';
    }

    /*****
     * MAGIC METHOD HANDLERS
     *****/

    /**
     * Magic Method: Get the first transaction for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return MeprTransaction|false
     */
    protected function mgm_first_txn($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $id = $wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT t.id FROM %i AS t WHERE t.user_id = %d AND t.status IN (%s, %s) ' .
                        'ORDER BY t.created_at ASC LIMIT 1',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$complete_str,
                        MeprTransaction::$confirmed_str
                    )
                );

                return empty($id) ? false : new MeprTransaction($id);
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the latest transaction for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return MeprTransaction|false
     */
    protected function mgm_latest_txn($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $id = $wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT t.id FROM %i AS t WHERE t.user_id = %d AND t.status IN (%s, %s) ' .
                        'ORDER BY t.created_at DESC LIMIT 1',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$complete_str,
                        MeprTransaction::$confirmed_str
                    )
                );
                return empty($id) ? false : new MeprTransaction($id);
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the number of transactions for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return integer
     */
    protected function mgm_txn_count($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT COUNT(*) FROM %i AS t WHERE t.user_id=%d AND t.status IN (%s,%s)',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$complete_str,
                        MeprTransaction::$confirmed_str
                    )
                );
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the number of trial transactions for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return integer
     */
    protected function mgm_trial_txn_count($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $wpdb->get_var(
                    $wpdb->prepare(
                        '
                        SELECT COUNT(*)
                            FROM %i AS t
                        JOIN %i AS sub
                            ON t.subscription_id = sub.id
                        WHERE t.user_id = %d
                            AND t.txn_type = %s
                            AND (
                                t.expires_at IS NULL
                                OR t.expires_at = %s
                                OR t.expires_at > %s
                            )
                            AND sub.trial IS TRUE
                        AND sub.trial_amount = 0.00
                        ',
                        $wpdb->mepr_transactions,
                        $wpdb->mepr_subscriptions,
                        $this->rec->ID,
                        MeprTransaction::$subscription_confirmation_str,
                        MeprUtils::db_lifetime(),
                        MeprUtils::db_now()
                    )
                );
            default:
                return 0;
        }
    }

    /**
     * Magic Method: Get the number of active transactions for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return integer
     */
    protected function mgm_active_txn_count($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $wpdb->get_var(
                    $wpdb->prepare(
                        '
                        SELECT COUNT(*)
                            FROM %i AS t
                        WHERE t.user_id=%d
                            AND t.status IN (%s,%s)
                            AND (
                                t.expires_at IS NULL
                                OR t.expires_at = %s
                                OR t.expires_at > %s
                            )
                        ',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$complete_str,
                        MeprTransaction::$confirmed_str,
                        MeprUtils::db_lifetime(),
                        MeprUtils::db_now()
                    )
                );
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the number of expired transactions for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return integer
     */
    protected function mgm_expired_txn_count($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $wpdb->get_var(
                    $wpdb->prepare(
                        '
                        SELECT COUNT(*)
                            FROM %i AS t
                        WHERE t.user_id = %d
                            AND t.status IN (%s,%s)
                            AND ( (
                                t.expires_at IS NOT NULL
                                AND t.expires_at <> %s
                                AND t.expires_at < %s
                                )
                            )
                        ',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$complete_str,
                        MeprTransaction::$confirmed_str,
                        MeprUtils::db_lifetime(),
                        MeprUtils::db_now()
                    )
                );
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the total amount spent by the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return float
     */
    protected function mgm_total_spent($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                return MeprUtils::format_float(
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    $wpdb->get_var(
                        $wpdb->prepare(
                            // A completed transaction carries spend. A
                            // subscription's first period is booked on both a
                            // payment row (complete) and a confirmation row
                            // (confirmed); summing the completed rows avoids
                            // double-counting it, since a confirmation row is
                            // never complete.
                            'SELECT sum(t.total) FROM %i AS t WHERE t.user_id = %d AND t.status = %s',
                            $wpdb->mepr_transactions,
                            $this->rec->ID,
                            MeprTransaction::$complete_str
                        )
                    )
                );
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the number of confirmations for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return integer
     */
    protected function mgm_confirmations($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT t.id FROM %i AS t WHERE t.user_id = %d AND t.status = %s',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$confirmed_str
                    )
                );

                if (empty($ids)) {
                      return false;
                }

                $txns = [];
                foreach ($ids as $id) {
                    $txns[] = new MeprTransaction($id);
                }

                return $txns;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the payments for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return array
     */
    protected function mgm_payments($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT t.id FROM %i AS t WHERE t.user_id = %d AND t.status = %s AND t.amount > 0',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$complete_str
                    )
                );

                if (empty($ids)) {
                      return false;
                }

                $txns = [];
                foreach ($ids as $id) {
                    $txns[] = new MeprTransaction($id);
                }

                return $txns;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the transactions for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return array
     */
    protected function mgm_transactions($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT t.id FROM %i AS t WHERE t.user_id = %d',
                        $wpdb->mepr_transactions,
                        $this->rec->ID
                    )
                );

                if (empty($ids)) {
                      return false;
                }

                $txns = [];
                foreach ($ids as $id) {
                    $txns[] = new MeprTransaction($id);
                }

                return $txns;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the refunds for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return array
     */
    protected function mgm_refunds($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT t.id FROM %i AS t WHERE t.user_id = %d AND t.status = %s',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$refunded_str
                    )
                );

                if (empty($ids)) {
                      return false;
                }

                $txns = [];
                foreach ($ids as $id) {
                    $txns[] = new MeprTransaction($id);
                }

                return $txns;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the pending payments for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return array
     */
    protected function mgm_pending_payments($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT t.id FROM %i AS t WHERE t.user_id = %d AND t.status = %s',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$pending_str
                    )
                );

                if (empty($ids)) {
                      return false;
                }

                $txns = [];
                foreach ($ids as $id) {
                    $txns[] = new MeprTransaction($id);
                }

                return $txns;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the failed payments for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return array
     */
    protected function mgm_failed_payments($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT t.id FROM %i AS t WHERE t.user_id = %d AND t.status = %s',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprTransaction::$failed_str
                    )
                );

                if (empty($ids)) {
                      return false;
                }

                $txns = [];
                foreach ($ids as $id) {
                    $txns[] = new MeprTransaction($id);
                }

                return $txns;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the memberships for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return array
     */
    protected function mgm_memberships($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        '
                        SELECT DISTINCT t.product_id
                            FROM %i AS t
                        WHERE t.user_id = %d
                            AND (
                                t.expires_at IS NULL
                                OR t.expires_at = %s
                                OR t.expires_at > %s
                            )
                            AND ( (
                                t.txn_type IN (%s,%s,%s,%s)
                                AND t.status=%s
                                ) OR (
                                t.txn_type=%s
                                AND t.status=%s
                                )
                        )
                        ',
                        $wpdb->mepr_transactions,
                        $this->rec->ID,
                        MeprUtils::db_lifetime(),
                        MeprUtils::db_now(),
                        MeprTransaction::$payment_str,
                        MeprTransaction::$sub_account_str,
                        MeprTransaction::$woo_txn_str,
                        MeprTransaction::$fallback_str,
                        MeprTransaction::$complete_str,
                        MeprTransaction::$subscription_confirmation_str,
                        MeprTransaction::$confirmed_str
                    )
                );

                if (empty($ids)) {
                      return false;
                }

                $memberships = [];
                foreach ($ids as $id) {
                    $memberships[] = new MeprProduct($id);
                }

                return $memberships;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the logins for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return array
     */
    protected function mgm_logins($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT e.id FROM %i AS e WHERE e.evt_id=%d AND e.evt_id_type=%s AND e.event=%s',
                        $wpdb->mepr_events,
                        $this->rec->ID,
                        MeprEvent::$users_str,
                        MeprEvent::$login_event_str
                    )
                );

                if (empty($ids)) {
                      return false;
                }

                $logins = [];
                foreach ($ids as $id) {
                    $logins[] = new MeprEvent($id);
                }

                return $logins;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the last login for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return MeprEvent|false
     */
    protected function mgm_last_login($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $eid = $wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT e.id FROM %i AS e WHERE e.evt_id=%d AND e.evt_id_type=%s AND e.event=%s ' .
                        'ORDER BY e.created_at DESC LIMIT 1',
                        $wpdb->mepr_events,
                        $this->rec->ID,
                        MeprEvent::$users_str,
                        MeprEvent::$login_event_str
                    )
                );
                return !empty($eid) ? new MeprEvent($eid) : false;
            default:
                return false;
        }
    }

    /**
     * Magic Method: Get the login count for the user.
     *
     * @param  string $mgm The magic method.
     * @param  string $val The value.
     * @return integer
     */
    protected function mgm_login_count($mgm, $val = '')
    {
        global $wpdb;

        switch ($mgm) {
            case 'get':
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT COUNT(*) FROM %i AS e WHERE e.evt_id=%d AND e.evt_id_type=%s AND e.event=%s',
                        $wpdb->mepr_events,
                        $this->rec->ID,
                        MeprEvent::$users_str,
                        MeprEvent::$login_event_str
                    )
                );
            default:
                return false;
        }
    }

    /*
     *  MEMBER DATA METHODS
        Member Data is statically stored, dynamic data which is acquired by utilizing the member_data static
        method. This will run some moderately expensive queries which will be cached in the members table
        so that the expensive queries can be run once, at the point when individual members are updated.
        Utilizing this approach reduces the strain on the server and increases performance because these
        queries are only run once when a user is updated and are usually only run for one member at a time.
     */

    /**
     * Get member data.
     *
     * Member Data is statically stored, dynamic data which is acquired by utilizing the member_data static
     * method. This will run some moderately expensive queries which will be cached in the members table
     * so that the expensive queries can be run once, at the point when individual members are updated.
     * Utilizing this approach reduces the strain on the server and increases performance because these
     * queries are only run once when a user is updated and are usually only run for one member at a time.
     *
     * Every derived column is recomputed together, so `updated_at` always
     * marks a complete recompute and a row can never be left part fresh.
     *
     * @param  integer|null $u User ID to get data for. If null, returns data for all users.
     * @return object|array    Member data object for a single user or array of objects for multiple users.
     */
    public static function member_data($u = null)
    {
        global $wpdb;

        $select_cols = [
            'first_txn_id'         => self::member_col_first_txn_id(),
            'latest_txn_id'        => self::member_col_latest_txn_id(),
            'txn_count'            => self::member_col_txn_count(),
            'expired_txn_count'    => self::member_col_expired_txn_count(),
            'active_txn_count'     => self::member_col_active_txn_count(),
            'trial_txn_count'      => self::member_col_trial_txn_count(),
            'sub_count'            => self::member_col_sub_count(),
            'pending_sub_count'    => self::member_col_sub_count(MeprSubscription::$pending_str),
            'active_sub_count'     => self::member_col_sub_count(MeprSubscription::$active_str),
            'suspended_sub_count'  => self::member_col_sub_count(MeprSubscription::$suspended_str),
            'cancelled_sub_count'  => self::member_col_sub_count(MeprSubscription::$cancelled_str),
            'memberships'          => self::member_col_memberships(),
            'inactive_memberships' => self::member_col_inactive_memberships(),
            'last_login_id'        => self::member_col_last_login_id(),
            'login_count'          => self::member_col_login_count(),
            'total_spent'          => self::member_col_total_spent(),
        ];

        $selects = '';
        foreach ($select_cols as $col_name => $col_query) {
            $selects .= "\n{$col_query} AS {$col_name},";
        }
        // $selects = rtrim($selects, ',');
        $where = self::get_member_where($u);

        $q = 'SELECT u.ID AS user_id, ' . $selects .
            $wpdb->prepare(' %s AS updated_at FROM %i AS u ', MeprUtils::db_now(), $wpdb->users) . $where;

        if (!is_null($u)) {
            $q .= '
        LIMIT 1
      ';

            $data = $wpdb->get_row($q); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joins prepared column subqueries.
        } else {
            $data = $wpdb->get_results($q); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joins prepared column subqueries.
        }

        foreach ((is_array($data) ? $data : [$data]) as $row) {
            if (is_object($row)) {
                $row->memberships          = self::sort_id_list($row->memberships);
                $row->inactive_memberships = self::sort_id_list($row->inactive_memberships);
            }
        }

        $active_memberships = [];
        if (isset($data->memberships)) {
            $active_memberships = explode(',', str_replace('|', ',', $data->memberships));
        }
        $inactive_memberships = [];
        if (isset($data->inactive_memberships)) {
            $inactive_memberships = explode(',', str_replace('|', ',', $data->inactive_memberships));
        }

        if (!empty($active_memberships) && !empty($inactive_memberships)) {
            foreach ($inactive_memberships as $key => $id) {
                if (in_array((int) $id, array_map('intval', $active_memberships), true)) {
                    unset($inactive_memberships[$key]);
                }
            }

            if (empty($inactive_memberships)) {
                $data->inactive_memberships = '';
            } else {
                $data->inactive_memberships = implode(',', $inactive_memberships);
            }
        }

        return $data;
    }

    /**
     * Sort a comma separated list of IDs in ascending numeric order.
     *
     * GROUP_CONCAT ordering is not portable across database engines, so the
     * aggregated membership lists are ordered here instead.
     *
     * @param  string|null $list The comma separated IDs.
     * @return string|null The sorted list, or the original value when empty.
     */
    private static function sort_id_list($list)
    {
        if (empty($list)) {
            return $list;
        }

        $ids = explode(',', $list);
        sort($ids, SORT_NUMERIC);

        return implode(',', $ids);
    }

    /***
     * SQL FOR MEMBER COLUMNS
     ***/
    private static function member_col_first_txn_id()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(SELECT t.id FROM %i AS t WHERE t.user_id = u.ID AND t.status = %s ORDER BY t.created_at ASC LIMIT 1)',
            $mepr_db->transactions,
            MeprTransaction::$complete_str
        );
    }

    /**
     * SQL for the latest transaction ID for the user.
     *
     * @return string
     */
    private static function member_col_latest_txn_id()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(SELECT t.id FROM %i AS t WHERE t.user_id = u.ID AND t.status = %s ORDER BY t.created_at DESC LIMIT 1)',
            $mepr_db->transactions,
            MeprTransaction::$complete_str
        );
    }

    /**
     * SQL for the number of transactions for the user.
     *
     * @return string
     */
    private static function member_col_txn_count()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(SELECT COUNT(*) FROM %i AS t WHERE t.user_id=u.ID AND t.txn_type IN (%s,%s,%s))',
            $mepr_db->transactions,
            MeprTransaction::$payment_str,
            MeprTransaction::$sub_account_str,
            MeprTransaction::$woo_txn_str
        );
    }

    /**
     * SQL for the number of expired transactions for the user.
     *
     * @return string
     */
    private static function member_col_expired_txn_count()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(
        SELECT COUNT(*)
          FROM %i AS t
         WHERE t.user_id = u.ID
           AND t.status = %s
           AND t.txn_type IN (%s,%s,%s)
           AND ( (
               t.expires_at IS NOT NULL
               AND t.expires_at <> %s
               AND t.expires_at < %s
             )
           )
      )',
            $mepr_db->transactions,
            MeprTransaction::$complete_str,
            MeprTransaction::$payment_str,
            MeprTransaction::$sub_account_str,
            MeprTransaction::$woo_txn_str,
            MeprUtils::db_lifetime(),
            MeprUtils::db_now()
        );
    }

    /**
     * SQL for the number of active transactions for the user.
     *
     * @return string
     */
    private static function member_col_active_txn_count()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(
        SELECT COUNT(*)
          FROM %i AS t
         WHERE t.user_id=u.ID
           AND t.status = %s
           AND t.txn_type IN (%s,%s,%s)
           AND (
             t.expires_at IS NULL
             OR t.expires_at = %s
             OR t.expires_at > %s
           )
      )',
            $mepr_db->transactions,
            MeprTransaction::$complete_str,
            MeprTransaction::$payment_str,
            MeprTransaction::$sub_account_str,
            MeprTransaction::$woo_txn_str,
            MeprUtils::db_lifetime(),
            MeprUtils::db_now()
        );
    }

    /**
     * SQL for the number of trial transactions for the user.
     *
     * @return string
     */
    private static function member_col_trial_txn_count()
    {
        global $wpdb;

        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(
        SELECT COUNT(*)
          FROM %i AS t
          JOIN %i AS sub
            ON t.subscription_id = sub.id
         WHERE t.user_id=u.ID
           AND t.txn_type = %s
           AND (
             t.expires_at IS NULL
             OR t.expires_at = %s
             OR t.expires_at > %s
           )
           AND sub.trial IS TRUE
           AND sub.trial_amount = 0.00
      )',
            $mepr_db->transactions,
            $mepr_db->subscriptions,
            MeprTransaction::$subscription_confirmation_str,
            MeprUtils::db_lifetime(),
            MeprUtils::db_now()
        );
    }

    /**
     * SQL for the number of subscriptions for the user.
     *
     * @param  string|null $status The status of the subscriptions to count.
     * @return string
     */
    private static function member_col_sub_count($status = null)
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(
      SELECT COUNT(*)
        FROM %i AS s
       WHERE s.user_id=u.ID
         AND (%d = 0 OR s.status=%s)
    )',
            $mepr_db->subscriptions,
            empty($status) ? 0 : 1,
            (string) $status
        );
    }

    /**
     * SQL for the number of inactive memberships for the user.
     *
     * @return string
     */
    private static function member_col_inactive_memberships()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(
        SELECT GROUP_CONCAT(DISTINCT t.product_id)
          FROM %i AS t
         WHERE t.user_id = u.ID
           AND (
             t.expires_at < %s
             AND t.expires_at <> %s
           )
           AND (
                t.txn_type IN (%s,%s)
                AND t.status=%s
           )
      )',
            $mepr_db->transactions,
            MeprUtils::db_now(),
            MeprUtils::db_lifetime(),
            MeprTransaction::$payment_str,
            MeprTransaction::$sub_account_str,
            MeprTransaction::$complete_str
        );
    }

    /**
     * SQL for the memberships for the user.
     *
     * @return string
     */
    private static function member_col_memberships()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(
        SELECT GROUP_CONCAT(DISTINCT t.product_id)
          FROM %i AS t
         WHERE t.user_id = u.ID
           AND (
             t.expires_at > %s
             OR t.expires_at = %s
             OR t.expires_at IS NULL
           )
           AND ( (
                t.txn_type IN (%s,%s,%s,%s)
                AND t.status=%s
             ) OR (
                t.txn_type=%s
                AND t.status=%s
             )
           )
      )',
            $mepr_db->transactions,
            MeprUtils::db_now(),
            MeprUtils::db_lifetime(),
            MeprTransaction::$payment_str,
            MeprTransaction::$sub_account_str,
            MeprTransaction::$woo_txn_str,
            MeprTransaction::$fallback_str,
            MeprTransaction::$complete_str,
            MeprTransaction::$subscription_confirmation_str,
            MeprTransaction::$confirmed_str
        );
    }

    /**
     * SQL for the last login ID for the user.
     *
     * @return string
     */
    private static function member_col_last_login_id()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(SELECT e.id FROM %i AS e WHERE e.evt_id=u.ID AND e.evt_id_type=%s AND e.event=%s ' .
            'ORDER BY e.created_at DESC LIMIT 1)',
            $mepr_db->events,
            MeprEvent::$users_str,
            MeprEvent::$login_event_str
        );
    }

    /**
     * SQL for the login count for the user.
     *
     * @return string
     */
    private static function member_col_login_count()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(SELECT COUNT(*) FROM %i AS e WHERE e.evt_id=u.ID AND e.evt_id_type=%s AND e.event=%s)',
            $mepr_db->events,
            MeprEvent::$users_str,
            MeprEvent::$login_event_str
        );
    }

    /**
     * SQL for the total amount spent for the user.
     *
     * @return string
     */
    private static function member_col_total_spent()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        return $wpdb->prepare(
            '(SELECT sum(t.total) FROM %i AS t WHERE t.user_id=u.ID AND t.status IN (%s))',
            $mepr_db->transactions,
            MeprTransaction::$complete_str
        );
    }

    /**
     * Update the member data for this user.
     */
    public function update_member_data()
    {
        self::update_member_data_static($this->ID);
    }

    /**
     * Update the member data for the given user.
     *
     * @param  integer $user_id The ID of the user.
     * @return boolean True when the row was written, or cleared for a user
     *                 who is gone; false when a query failed and the row was
     *                 left as it was.
     */
    public static function update_member_data_static($user_id)
    {
        global $wpdb;

        if (empty($user_id)) {
            return false;
        }

        $mepr_db = MeprDb::fetch();

        // Return if the `members` table does not exist (fix for multisite).
        if (!$mepr_db->table_exists($mepr_db->members)) {
            return false;
        }

        $data = self::member_data($user_id);

        if (!empty($data) && is_object($data) && isset($data->user_id)) {
            $member = $mepr_db->get_one_record($mepr_db->members, ['user_id' => $data->user_id]);

            if (empty($member)) {
                return false !== $mepr_db->create_record($mepr_db->members, $data);
            }

            return false !== $mepr_db->update_record($mepr_db->members, $member->id, $data);
        }

        if (empty($wpdb->last_error)) {
            // A failed recompute is reported by wpdb as a null result, exactly
            // as a user who does not exist is, so the row is only cleared when
            // the read succeeded and the user really is gone. On error the row
            // is left in place for a later sync to retry.
            return false !== $mepr_db->delete_records($mepr_db->members, ['user_id' => $user_id]);
        }

        return false;
    }

    /**
     * Get the user IDs to update member data on.
     *
     * @param  boolean $exclude_already_updated Exclude members who have already been updated.
     * @param  integer $limit                   Limit the update to this number of members.
     * @return integer[]                        The array of user IDs.
     */
    public static function get_update_all_member_data_user_ids($exclude_already_updated = false, $limit = 0)
    {
        global $wpdb;

        /*
         * An empty limit means every matching user. The multisite and
         * exclusion switches are bound as integers so a single literal query
         * covers every combination. The exclusion correlates on the outer
         * alias, so it reads as the users row it means rather than depending
         * on how the server resolves an unqualified column across the two
         * tables in scope.
         */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $user_ids = $wpdb->get_col($wpdb->prepare(
            'SELECT u.ID FROM %i AS u WHERE 1=1 ' .
            'AND (%d = 0 OR (SELECT COUNT(*) FROM %i AS um_cap ' .
            'WHERE um_cap.user_id=u.ID AND um_cap.meta_key=%s) > 0) ' .
            'AND (%d = 0 OR NOT EXISTS (SELECT 1 FROM %i AS m WHERE m.user_id = u.ID)) ' .
            'LIMIT %d',
            $wpdb->users,
            is_multisite() ? 1 : 0,
            $wpdb->usermeta,
            $wpdb->get_blog_prefix() . 'user_level',
            $exclude_already_updated ? 1 : 0,
            $wpdb->mepr_members,
            empty($limit) ? PHP_INT_MAX : $limit
        ));

        return array_map('intval', $user_ids);
    }

    /**
     * Get the user IDs of members table rows that are due for a re-sync.
     *
     * Selects rows whose updated_at is NULL, the lifetime placeholder, or
     * older than the given age, oldest first, so a rolling sweep revisits
     * every row on a predictable cycle.
     *
     * @param  integer $limit       The maximum number of user IDs to return.
     * @param  integer $stale_after The minimum age of a row, in seconds, before it is due.
     * @return integer[] The array of user IDs.
     */
    public static function get_stale_member_user_ids(int $limit, int $stale_after): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $user_ids = $wpdb->get_col($wpdb->prepare(
            'SELECT m.user_id FROM %i AS m WHERE ' .
            '(%d = 0 OR (SELECT COUNT(*) FROM %i AS um_cap ' .
            'WHERE um_cap.user_id=m.user_id AND um_cap.meta_key=%s) > 0) ' .
            'AND (
                m.updated_at IS NULL
                OR m.updated_at = %s
                OR m.updated_at <= DATE_SUB(%s, INTERVAL %d SECOND)
            )
            ORDER BY m.updated_at
            LIMIT %d',
            $wpdb->mepr_members,
            is_multisite() ? 1 : 0,
            $wpdb->usermeta,
            $wpdb->get_blog_prefix() . 'user_level',
            MeprUtils::db_lifetime(),
            MeprUtils::db_now(),
            $stale_after,
            $limit
        ));

        return array_map('intval', $user_ids);
    }

    /**
     * Delete the member data for the user.
     *
     * @return integer The number of rows deleted.
     */
    public function delete_member_data()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE user_id=%s',
                $wpdb->mepr_members,
                $this->ID
            )
        );
    }

    /**
     * Delete member rows whose user no longer exists.
     *
     * Such a row is unreachable on multisite, where both selectors require the
     * current blog's capability meta and a deleted user has none, so no
     * recompute can visit the row and remove it. It also counts towards the
     * table size the sweep paces against, so clearing it keeps that arithmetic
     * honest.
     *
     * @return integer The number of rows deleted.
     */
    public static function delete_orphan_member_data(): int
    {
        global $wpdb;

        // Every row looks orphaned against an empty users table, so match only
        // when there is something to match against.
        if (!$wpdb->get_var($wpdb->prepare('SELECT EXISTS (SELECT 1 FROM %i)', $wpdb->users))) {
            return 0;
        }

        return (int) $wpdb->query($wpdb->prepare(
            'DELETE FROM %i
            WHERE NOT EXISTS (SELECT 1 FROM %i AS u WHERE u.ID = %i.user_id)',
            $wpdb->mepr_members,
            $wpdb->users,
            $wpdb->mepr_members
        ));
    }

    /**
     * Delete all member data.
     *
     * @return integer The number of rows deleted.
     */
    public static function delete_all_member_data()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->mepr_members));
    }

    /**
     * Get the where clause for the member data.
     *
     * @param  mixed $u The user or users to get the member data for.
     * @return string The where clause.
     */
    private static function get_member_where($u = null)
    {
        global $wpdb;

        $where = '';

        if (!is_null($u)) {
            if (is_array($u)) {
                // An empty list matches nothing, and `IN ()` is not valid SQL.
                $where = empty($u) ? 'WHERE 0' : $wpdb->prepare(
                    'WHERE u.ID IN (' . implode(',', array_fill(0, count($u), '%d')) . ')',
                    $u
                );
            } else {
                $where = $wpdb->prepare('WHERE u.ID = %d', $u);
            }
        }

        return $where;
    }

    /**
     * Get the Stripe Customer ID
     *
     * @param  string      $gateway_id    The gateway ID.
     * @param  string|null $currency_code ISO 4217 currency code. Null uses active currency.
     * @return string|false
     */
    public function get_stripe_customer_id($gateway_id, $currency_code = null)
    {
        if ($currency_code === null) {
            $currency_code = MeprCurrencyService::get_active_currency();
        }

        return get_user_meta(
            $this->ID,
            self::stripe_customer_id_meta_key_prefix($gateway_id) . strtoupper($currency_code),
            true
        );
    }

    /**
     * Get the member's Stripe Customer IDs on a gateway, one per currency.
     *
     * Matches the per-currency meta keys exactly, so a live gateway id never
     * picks up the test-mode keys stored under "{gateway_id}_test", and keeps
     * only values that are Stripe Customer IDs.
     *
     * @param  string $gateway_id The gateway ID, as returned by get_meta_gateway_id().
     * @return string[] The distinct customer IDs.
     */
    public function get_stripe_customer_ids(string $gateway_id): array
    {
        $all_meta = get_user_meta($this->ID);

        if (!is_array($all_meta)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(
                fn(string $meta_key): string => $all_meta[$meta_key][0],
                preg_grep(
                    '/^' . preg_quote(self::stripe_customer_id_meta_key_prefix($gateway_id), '/') . '[A-Z]{3}$/',
                    array_keys($all_meta)
                )
            ),
            fn(string $customer_id): bool => strpos($customer_id, 'cus_') === 0
        )));
    }

    /**
     * Set the Stripe Customer ID
     *
     * @param string      $gateway_id    The gateway ID.
     * @param string      $customer_id   The Stripe Customer ID.
     * @param string|null $currency_code ISO 4217 currency code. Null uses active currency.
     */
    public function set_stripe_customer_id($gateway_id, $customer_id, $currency_code = null)
    {
        if ($currency_code === null) {
            $currency_code = MeprCurrencyService::get_active_currency();
        }

        update_user_meta(
            $this->ID,
            self::stripe_customer_id_meta_key_prefix($gateway_id) . strtoupper($currency_code),
            $customer_id
        );
    }

    /**
     * Delete the Stripe Customer ID
     *
     * @param string $gateway_id  The gateway ID.
     * @param string $customer_id The Stripe Customer ID.
     */
    public static function delete_stripe_customer_id($gateway_id, $customer_id)
    {
        if (!is_string($customer_id) || $customer_id === '') {
            return;
        }

        global $wpdb;

        $meta_ids = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            'SELECT umeta_id FROM %i WHERE meta_key LIKE %s AND meta_value = %s',
            $wpdb->usermeta,
            $wpdb->esc_like(self::stripe_customer_id_meta_key_prefix($gateway_id)) . '%',
            $customer_id
        ));

        if (is_array($meta_ids) && count($meta_ids)) {
            foreach ($meta_ids as $meta_id) {
                delete_metadata_by_mid('user', $meta_id);
            }
        }
    }

    /**
     * The meta key prefix for a member's Stripe Customer IDs on a gateway. Each
     * key ends with the ISO 4217 code of the currency the customer charges in.
     *
     * @param  string $gateway_id The gateway ID, as returned by get_meta_gateway_id().
     * @return string
     */
    private static function stripe_customer_id_meta_key_prefix(string $gateway_id): string
    {
        return "_mepr_stripe_customer_id_{$gateway_id}_";
    }
}
