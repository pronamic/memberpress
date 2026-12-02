<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables with no WordPress API or object cache to use.
class MeprDb
{
    /**
     * The list of database tables.
     *
     * @var array
     */
    private $tables;

    /**
     * Fetches the MeprDb instance.
     *
     * @param  boolean $force Whether to force a new instance.
     * @return MeprDb The MeprDb instance.
     */
    public static function fetch($force = false)
    {
        static $mepr_db;

        self::define_tables();

        if (!isset($mepr_db) || $force) {
            $mepr_db = new MeprDb();
        }

        return MeprHooks::apply_filters('mepr_fetch_db', $mepr_db);
    }

    /**
     * Constructor for the MeprDb class.
     * Initializes the tables property with default table names.
     */
    public function __construct()
    {
        $this->tables = MeprHooks::apply_filters(
            'mepr_db_tables',
            self::$default_tables
        );
    }

    /**
     * Names of tables confirmed to exist during this request, keyed by the
     * full prefixed table name.
     *
     * @var array
     */
    private static $existing_tables = [];

    /**
     * Default table names (no filters). Used by define_tables() to avoid loading MeprHooks during autoload.
     *
     * @var array
     */
    private static $default_tables = [
        'events',
        'jobs',
        'members',
        'subscriptions',
        'subscription_meta',
        'tax_rates',
        'tax_rate_locations',
        'transactions',
        'transaction_meta',
        'rule_access_conditions',
        'orders',
        'order_meta',
        'cart_sessions',
        'saved_payment_methods',
    ];

    /**
     * Defines our tables in $wpdb so we can use $wpdb->mepr_table_name.
     * Idempotent: safe to call multiple times (e.g. from autoloader or fetch()).
     * Uses default table list only (no filters) so it can run before MeprHooks is loaded.
     */
    public static function define_tables(): void
    {
        global $wpdb;

        $tables = self::$default_tables;

        // Already defined with current prefix (e.g. main plugin file or previous call).
        $first_table = 'mepr_' . $tables[0];
        if (isset($wpdb->$first_table) && $wpdb->$first_table === $wpdb->prefix . $first_table) {
            return;
        }

        foreach ($tables as $table) {
            $name        = 'mepr_' . $table;
            $wpdb->$name = $wpdb->prefix . $name;
            if (!in_array($name, (array) $wpdb->tables, true)) {
                $wpdb->tables[] = $name;
            }
        }
    }

    /**
     * Adds any tables from the mepr_db_tables filter to $wpdb.
     * Call once MeprHooks is available (e.g. on init) so third-party tables are defined.
     */
    public static function define_extra_tables_from_filter(): void
    {
        global $wpdb;

        if (!class_exists('MeprHooks', false)) {
            return;
        }

        $db     = new self();
        $tables = $db->tables;

        foreach ($tables as $table) {
            $name = 'mepr_' . $table;
            if (isset($wpdb->$name)) {
                continue;
            }
            $wpdb->$name = $wpdb->prefix . $name;
            if (!in_array($name, (array) $wpdb->tables, true)) {
                $wpdb->tables[] = $name;
            }
        }
    }

    /**
     * Checks if a database upgrade is needed.
     *
     * @return boolean True if an upgrade is needed, false otherwise.
     */
    public function do_upgrade()
    {
        if (empty(MEPR_VERSION) && defined('TESTS_RUNNING') && TESTS_RUNNING) {
            return true;
        }

        $old_db_version = get_option('mepr_db_version', 0);
        return (version_compare(MEPR_VERSION, $old_db_version, '>'));
    }

    /**
     * Shows the upgrade UI if an upgrade is needed.
     * Upgrades that require migrations should use the db upgrade ui
     * To ensure admins are aware of what's going on
     *
     * @return boolean True if the upgrade UI is shown, false otherwise.
     */
    public function show_upgrade_ui()
    {
        if ($this->do_upgrade()) {
            $from_version = get_option('mepr_db_version', 0);
            return MeprDbMigrations::show_upgrade_ui($from_version, MEPR_VERSION);
        }
        return false;
    }

    /**
     * Upgrades the database for all sites in a multisite network.
     *
     * @throws MeprDbMigrationException When any site failed to upgrade, once every site has run.
     *
     * @return void
     */
    public function upgrade_multisite()
    {
        global $wpdb;

        $bids = $wpdb->get_col($wpdb->prepare('SELECT blog_id FROM %i', $wpdb->blogs));

        $failures = [];

        // Must not name instance vars blog_id ... reserved by multisite apparently.
        foreach ($bids as $bid) {
            switch_to_blog($bid);

            try {
                // Ensure MemberPress is active on the current blog?
                if (MeprUtils::is_plugin_active(MEPR_PLUGIN_SLUG)) {
                    $this->upgrade();
                }
            } catch (MeprDbMigrationException $e) {
                // One site's failure must not stop the rest of the network from upgrading.
                $failures[$bid] = $e;
            } catch (Exception $e) {
                // Anything else gets the same treatment, and recording it here leaves the
                // subsite its own copy of the reason.
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the previous exception is not output.
                $failures[$bid] = new MeprDbMigrationException(esc_html($e->getMessage()), 0, $e);
            } finally {
                restore_current_blog();
            }
        }

        if (!empty($failures)) {
            // Every record above was written under switch_to_blog(), so it lives in the
            // failing subsite's options. This one lands on the site running the sweep,
            // which is where the admin who triggered it looks.
            $first = reset($failures);

            throw new MeprDbMigrationException(
                sprintf(
                    // Translators: %1$s: comma separated site IDs, %2$s: the first site's error.
                    esc_html__('The database upgrade failed on site(s) %1$s. First error: %2$s', 'memberpress'),
                    esc_html(implode(', ', array_keys($failures))),
                    esc_html($first->getMessage())
                ),
                0,
                $first // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the previous exception is not output.
            );
        }
    }

    /**
     * Will automatically run once when the plugin is upgraded
     *
     * @throws MeprDbMigrationException When the schema did not land, or a migration failed.
     *
     * @return void
     */
    public function upgrade()
    {
        global $wpdb;

        // This line makes it safe to check this code during admin_init action.
        if ($this->do_upgrade()) {
            // Ensure our big queries can run in an upgrade
            // $wpdb->hide_errors(); //Errors will still be logged correctly.
            $wpdb->query('SET SQL_BIG_SELECTS=1'); // This may be getting set back to 0 when SET MAX_JOIN_SIZE is executed.
            $wpdb->query('SET MAX_JOIN_SIZE=18446744073709551615');
            // $wpdb->query('SET GLOBAL innodb_large_prefix=1'); //Will fail on some installs without proper privileges still
            $old_db_version = get_option('mepr_db_version', 0);
            $this->before_upgrade($old_db_version);

            // This was introduced in WordPress 3.5
            // $char_col = $wpdb->get_charset_collate(); //This doesn't work for most non english setups.
            $char_col  = '';
            $collation = $wpdb->get_row(
                $wpdb->prepare('SHOW FULL COLUMNS FROM %i WHERE field = %s', $wpdb->posts, 'post_content')
            );

            if (isset($collation->Collation)) {
                $charset = explode('_', $collation->Collation);

                if (is_array($charset) && count($charset) > 1) {
                    $charset  = $charset[0]; // Get the charset from the collation.
                    $char_col = "DEFAULT CHARACTER SET {$charset} COLLATE {$collation->Collation}";
                }
            }

            // Fine we'll try it your way this time.
            if (empty($char_col)) {
                $char_col = $wpdb->get_charset_collate();
            }

            // Create/Upgrade Board Posts Table.
            $txns =
            "CREATE TABLE {$this->transactions} (
          id bigint(20) NOT NULL auto_increment,
          amount decimal(16,2) NOT NULL,
          total decimal(16,2) DEFAULT 0,
          tax_amount decimal(16,2) DEFAULT 0,
          tax_reversal_amount decimal(16,2) DEFAULT 0,
          tax_rate decimal(6,3) DEFAULT 0,
          tax_desc varchar(255) DEFAULT '',
          tax_compound int(1) DEFAULT 0,
          tax_shipping int(1) DEFAULT 1,
          tax_class varchar(255) DEFAULT 'standard',
          user_id bigint(20) NOT NULL,
          product_id bigint(20) NOT NULL,
          coupon_id bigint(20) DEFAULT NULL,
          trans_num varchar(255) DEFAULT NULL,
          status varchar(255) DEFAULT '" . MeprTransaction::$pending_str . "',
          txn_type varchar(255) DEFAULT '" . MeprTransaction::$payment_str . "',
          response text DEFAULT NULL,
          gateway varchar(255) DEFAULT '" . MeprTransaction::$manual_gateway_str . "',
          subscription_id bigint(20) DEFAULT NULL,
          prorated tinyint(1) DEFAULT 0,
          created_at datetime NOT NULL,
          expires_at datetime DEFAULT '" . MeprUtils::db_lifetime() . "',
          corporate_account_id bigint(20) DEFAULT 0,
          parent_transaction_id bigint(20) DEFAULT 0,
          order_id bigint(20) DEFAULT 0,
          refunded_at datetime DEFAULT NULL,
          currency varchar(3) DEFAULT '',
          amount_primary decimal(16,2) DEFAULT 0,
          product_type varchar(100) DEFAULT 'membership',
          flow_type varchar(50) DEFAULT 'legacy',
          PRIMARY KEY  (id),
          KEY amount (amount),
          KEY total (total),
          KEY tax_amount (tax_amount),
          KEY tax_reversal_amount (tax_reversal_amount),
          KEY tax_rate (tax_rate),
          KEY tax_desc (tax_desc(191)),
          KEY tax_compound (tax_compound),
          KEY tax_shipping (tax_shipping),
          KEY tax_class (tax_class(191)),
          KEY user_id (user_id),
          KEY status (status(191)),
          KEY txn_type (txn_type(191)),
          KEY product_id (product_id),
          KEY coupon_id (coupon_id),
          KEY trans_num (trans_num(191)),
          KEY subscription_id (subscription_id),
          KEY gateway (gateway(191)),
          KEY prorated (prorated),
          KEY created_at (created_at),
          KEY expires_at (expires_at),
          KEY corporate_account_id (corporate_account_id),
          KEY parent_transaction_id (parent_transaction_id),
          KEY order_id (order_id),
          KEY refunded_at (refunded_at),
          KEY currency (currency),
          KEY amount_primary (amount_primary),
          KEY product_type (product_type(100)),
          KEY flow_type (flow_type(50))
        ) {$char_col};";


            // Create/Upgrade Transaction Meta Table.
            $txnmeta =
            "CREATE TABLE {$this->transaction_meta} (
          id bigint(20) NOT NULL auto_increment,
          transaction_id bigint(20) DEFAULT 0,
          meta_key varchar(191) DEFAULT NULL,
          meta_value longtext,
          PRIMARY KEY  (id),
          KEY transaction_id (transaction_id),
          KEY meta_key (meta_key)
        ) {$char_col};";


            $events =
            "CREATE TABLE {$this->events} (
          id bigint(20) NOT NULL auto_increment,
          event varchar(255) NOT NULL DEFAULT 'login',
          args varchar(255) DEFAULT NULL,
          evt_id bigint(20) NOT NULL,
          evt_id_type varchar(255) NOT NULL,
          created_at datetime NOT NULL,
          PRIMARY KEY  (id),
          KEY event_args (args(191)),
          KEY event_event (event(191)),
          KEY event_evt_id (evt_id),
          KEY event_evt_id_type (evt_id_type(191)),
          KEY event_created_at (created_at)
        ) {$char_col};";


            $jobs =
            "CREATE TABLE {$this->jobs} (
          id bigint(20) NOT NULL auto_increment,
          runtime datetime NOT NULL,
          firstrun datetime NOT NULL,
          lastrun datetime DEFAULT NULL,
          priority bigint(20) DEFAULT 10,
          tries bigint(20) DEFAULT 0,
          class varchar(255) NOT NULL,
          batch varchar(255) DEFAULT NULL,
          args text DEFAULT NULL,
          reason text DEFAULT NULL,
          status varchar(255) DEFAULT 'pending',
          created_at datetime NOT NULL,
          PRIMARY KEY  (id),
          KEY job_runtime (runtime),
          KEY job_firstrun (firstrun),
          KEY job_lastrun (lastrun),
          KEY job_status (status(191)),
          KEY job_priority (priority),
          KEY job_tries (tries),
          KEY job_class (class(191)),
          KEY job_batch (batch(191)),
          KEY job_created_at (created_at)
        ) {$char_col};";


            $tax_rates =
            "CREATE TABLE {$this->tax_rates} (
          id bigint(20) NOT NULL auto_increment,
          tax_country varchar(255) NOT NULL DEFAULT '',
          tax_state varchar(255) NOT NULL DEFAULT '',
          tax_rate varchar(255) NOT NULL DEFAULT '',
          tax_desc varchar(255) NOT NULL DEFAULT '',
          tax_priority bigint(20) NOT NULL DEFAULT 0,
          tax_compound int(1) NOT NULL DEFAULT 0,
          tax_shipping int(1) NOT NULL DEFAULT 1,
          tax_order bigint(20) NOT NULL,
          tax_class varchar(255) NOT NULL DEFAULT 'standard',
          PRIMARY KEY  (id),
          KEY mp_tax_country (tax_country(191)),
          KEY mp_tax_state (tax_state(191)),
          KEY mp_tax_rate (tax_rate(191)),
          KEY mp_tax_desc (tax_desc(191)),
          KEY mp_tax_order (tax_order),
          KEY mp_tax_class (tax_class(191)),
          KEY mp_tax_priority (tax_priority),
          KEY mp_tax_compound (tax_compound),
          KEY mp_tax_shipping (tax_shipping)
        ) {$char_col};";


            // This is purely so we can lump multiple cities and zips into the same rate.
            $tax_rate_locations =
            "CREATE TABLE {$this->tax_rate_locations} (
          id bigint(20) NOT NULL auto_increment,
          tax_rate_id bigint(20) NOT NULL,
          location_code varchar(200) NOT NULL,
          location_type varchar(40) NOT NULL,
          PRIMARY KEY  (id),
          KEY mp_tax_rate_id (tax_rate_id),
          KEY mp_location_type (location_type),
          KEY mp_location_code (location_code(191)),
          KEY mp_location_type_code (location_type,location_code(191))
        ) {$char_col};";


            $subscriptions =
            "CREATE TABLE {$this->subscriptions} (
           id bigint(20) NOT NULL auto_increment,
           user_id bigint(20) NOT NULL,
           product_id bigint(20) NOT NULL,
           coupon_id bigint(20) DEFAULT NULL,
           subscr_id varchar(255) DEFAULT '',
           price decimal(16,2) NOT NULL,
           total decimal(16,2) DEFAULT 0,
           tax_amount decimal(16,2) DEFAULT 0,
           tax_reversal_amount decimal(16,2) DEFAULT 0,
           tax_rate decimal(6,3) DEFAULT 0,
           tax_desc varchar(255) DEFAULT '',
           tax_compound int(1) DEFAULT 0,
           tax_shipping int(1) DEFAULT 1,
           tax_class varchar(255) DEFAULT 'standard',
           gateway varchar(255) DEFAULT 'manual',
           response longtext DEFAULT NULL,
           period int(11) DEFAULT 1,
           period_type varchar(20) DEFAULT 'months',
           limit_cycles tinyint(1) DEFAULT 0,
           limit_cycles_num int(11) DEFAULT 1,
           limit_cycles_action varchar(255) DEFAULT 'lifetime',
           limit_cycles_expires_after int(11) DEFAULT 1,
           limit_cycles_expires_type varchar(255) DEFAULT 'days',
           prorated_trial tinyint(1) DEFAULT 0,
           trial tinyint(1) DEFAULT 0,
           trial_days int(11) DEFAULT 1,
           trial_amount decimal(16,2) DEFAULT 0.00,
           trial_tax_amount decimal(16,2) DEFAULT 0,
           trial_tax_reversal_amount decimal(16,2) DEFAULT 0,
           trial_total decimal(16,2) DEFAULT 0,
           status varchar(20) DEFAULT '" . MeprSubscription::$pending_str . "',
           created_at datetime NOT NULL,
           cc_last4 varchar(10) DEFAULT '4242',
           cc_exp_month varchar(10) DEFAULT '01',
           cc_exp_year varchar(10) DEFAULT '1999',
           token varchar(64) DEFAULT NULL,
           order_id bigint(20) DEFAULT 0,
           currency varchar(3) DEFAULT '',
           PRIMARY KEY  (id),
           KEY mp_user_id (user_id),
           KEY mp_product_id (product_id),
           KEY mp_coupon_id (coupon_id),
           KEY mp_subscr_id (subscr_id(191)),
           KEY mp_gateway (gateway(191)),
           KEY mp_period (period),
           KEY mp_period_type (period_type),
           KEY mp_limit_cycles (limit_cycles),
           KEY mp_limit_cycles_num (limit_cycles_num),
           KEY mp_limit_cycles_action (limit_cycles_action(191)),
           KEY mp_prorated_trial (prorated_trial),
           KEY mp_trial (trial),
           KEY mp_trial_days (trial_days),
           KEY mp_status (status),
           KEY mp_created_at (created_at),
           KEY mp_cc_last4 (cc_last4),
           KEY mp_cc_exp_month (cc_exp_month),
           KEY mp_cc_exp_year (cc_exp_year),
           KEY mp_token (token),
           KEY mp_order_id (order_id)
        ) {$char_col};";


            // Create/Upgrade Subscription Meta Table.
            $submeta =
            "CREATE TABLE {$this->subscription_meta} (
          id bigint(20) NOT NULL auto_increment,
          subscription_id bigint(20) DEFAULT 0,
          meta_key varchar(191) DEFAULT NULL,
          meta_value longtext,
          PRIMARY KEY  (id),
          KEY subscription_id (subscription_id),
          KEY meta_key (meta_key)
        ) {$char_col};";


            $members = "
        CREATE TABLE {$this->members} (
          id bigint(20) NOT NULL auto_increment,
          user_id bigint(20) NOT NULL,
          first_txn_id bigint(20),
          latest_txn_id bigint(20),
          txn_count bigint(20),
          expired_txn_count bigint(20),
          active_txn_count bigint(20),
          sub_count bigint(20),
          pending_sub_count bigint(20),
          active_sub_count bigint(20),
          suspended_sub_count bigint(20),
          cancelled_sub_count bigint(20),
          memberships longtext,
          inactive_memberships longtext,
          last_login_id bigint(20),
          login_count bigint(20),
          total_spent decimal(16,2) DEFAULT 0,
          created_at datetime NOT NULL,
          updated_at datetime NOT NULL,
          trial_txn_count bigint(20),
          PRIMARY KEY  (id),
          UNIQUE KEY mp_user_id (user_id),
          KEY mp_first_txn_id (latest_txn_id),
          KEY mp_latest_txn_id (latest_txn_id),
          KEY mp_txn_count (txn_count),
          KEY mp_expired_txn_count (expired_txn_count),
          KEY mp_active_txn_count (active_txn_count),
          KEY mp_sub_count (sub_count),
          KEY mp_pending_sub_count (pending_sub_count),
          KEY mp_active_sub_count (active_sub_count),
          KEY mp_suspended_sub_count (suspended_sub_count),
          KEY mp_cancelled_sub_count (cancelled_sub_count),
          KEY mp_last_login_id (last_login_id),
          KEY mp_login_count (login_count),
          KEY mp_total_spent (total_spent),
          KEY mp_created_at (created_at),
          KEY mp_updated_at (updated_at),
          KEY mp_trial_txn_count (trial_txn_count)
        ) {$char_col};
      ";


            $rule_access =
            "CREATE TABLE {$this->rule_access_conditions} (
          id bigint(20) NOT NULL auto_increment,
          rule_id bigint(20) NOT NULL,
          access_type varchar(20) NOT NULL,
          access_operator varchar(20) NOT NULL,
          access_condition varchar(60) NOT NULL,
          PRIMARY KEY  (id),
          KEY mp_access_rule_id (rule_id),
          KEY mp_access_type (access_type),
          KEY mp_access_condition (access_condition)
        ) {$char_col};";


            $orders =
            "CREATE TABLE {$this->orders} (
          id bigint(20) NOT NULL auto_increment,
          user_id bigint(20) NOT NULL,
          primary_transaction_id bigint(20) DEFAULT 0,
          trans_num varchar(255) DEFAULT NULL,
          status varchar(20) DEFAULT '" . MeprOrder::$pending_str . "',
          gateway varchar(255) DEFAULT NULL,
          created_at datetime NOT NULL,
          order_type varchar(20) DEFAULT 'order_bumps',
          currency varchar(3) DEFAULT 'USD',
          subtotal decimal(16,2) DEFAULT 0.00,
          discount_total decimal(16,2) DEFAULT 0.00,
          tax_total decimal(16,2) DEFAULT 0.00,
          shipping_total decimal(16,2) DEFAULT 0.00,
          total decimal(16,2) DEFAULT 0.00,
          amount_paid decimal(16,2) DEFAULT 0.00,
          amount_refunded decimal(16,2) DEFAULT 0.00,
          coupon_id bigint(20) DEFAULT NULL,
          coupon_code varchar(255) DEFAULT NULL,
          gateway_order_id varchar(255) DEFAULT NULL,
          payment_method_id bigint(20) DEFAULT NULL,
          ip_address varchar(45) DEFAULT NULL,
          updated_at datetime DEFAULT NULL,
          paid_at datetime DEFAULT NULL,
          completed_at datetime DEFAULT NULL,
          customer_note text DEFAULT NULL,
          PRIMARY KEY  (id),
          KEY user_id (user_id),
          KEY trans_num (trans_num(191)),
          KEY status (status),
          KEY gateway (gateway(191)),
          KEY created_at (created_at),
          KEY order_type (order_type)
        ) {$char_col};";


            $ordermeta =
            "CREATE TABLE {$this->order_meta} (
          id bigint(20) NOT NULL auto_increment,
          order_id bigint(20) DEFAULT 0,
          meta_key varchar(255) DEFAULT NULL,
          meta_value longtext,
          PRIMARY KEY  (id),
          KEY order_id (order_id),
          KEY meta_key (meta_key(191))
        ) {$char_col};";


            $cart_sessions =
            "CREATE TABLE {$this->cart_sessions} (
          id bigint(20) NOT NULL auto_increment,
          session_key varchar(64) NOT NULL,
          user_id bigint(20) DEFAULT NULL,
          cart_data longtext NOT NULL,
          ip_address varchar(45) DEFAULT NULL,
          created_at datetime NOT NULL,
          expires_at datetime NOT NULL,
          PRIMARY KEY  (id),
          UNIQUE KEY session_key (session_key),
          KEY user_id (user_id),
          KEY expires_at (expires_at)
        ) {$char_col};";


            $saved_payment_methods =
            "CREATE TABLE {$this->saved_payment_methods} (
          id bigint(20) NOT NULL auto_increment,
          user_id bigint(20) NOT NULL,
          gateway varchar(255) NOT NULL,
          token varchar(255) NOT NULL,
          type varchar(50) DEFAULT 'card',
          brand varchar(50) DEFAULT NULL,
          last4 varchar(4) DEFAULT NULL,
          exp_month varchar(2) DEFAULT NULL,
          exp_year varchar(4) DEFAULT NULL,
          is_default tinyint(1) DEFAULT 0,
          created_at datetime NOT NULL,
          PRIMARY KEY  (id),
          KEY user_id (user_id),
          KEY gateway (gateway(191)),
          KEY is_default (is_default)
        ) {$char_col};";


            // One list: the sweep and the verification below read the same definitions,
            // so a table can never be created without also being verified.
            $definitions = [
                $txns,
                $txnmeta,
                $events,
                $jobs,
                $tax_rates,
                $tax_rate_locations,
                $subscriptions,
                $submeta,
                $members,
                $rule_access,
                $orders,
                $ordermeta,
                $cart_sessions,
                $saved_payment_methods,
            ];

            if (!function_exists('dbDelta')) {
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            }

            foreach ($definitions as $definition) {
                dbDelta($definition);
            }

            $missing = $this->missing_schema($definitions);

            if (!empty($missing)) {
                // Nothing below may run: mepr_db_version staying behind is what makes the
                // next request retry, and the exception records the reason and stops the
                // caller reporting a completed upgrade.
                delete_transient('_mepr_table_columns_info');

                throw new MeprDbMigrationException(sprintf(
                    // Translators: %s: comma separated list of the missing tables and columns.
                    esc_html__(
                        'The database upgrade could not be applied to: %s. It will be retried on the next request.',
                        'memberpress'
                    ),
                    esc_html(implode(', ', $missing))
                ));
            }

            try {
                $this->after_upgrade($old_db_version);
            } catch (MeprDbMigrationException $e) {
                throw $e;
            } catch (Exception $e) {
                // Same reasoning: a failed migration or backfill must not stamp the version.
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the previous exception is not output.
                throw new MeprDbMigrationException(esc_html($e->getMessage()), 0, $e);
            }

            // Update the version in the DB now that we've run the upgrade.
            update_option('mepr_db_version', MEPR_VERSION);

            // Ensure that the rewrite rules are flushed & in place.
            MeprUtils::flush_rewrite_rules();

            // Clear the column info transient in case schemas changed.
            delete_transient('_mepr_table_columns_info');
        }
    }

    /**
     * Tables and columns declared by the given CREATE TABLE statements that the database lacks.
     *
     * Note that dbDelta reports the changes it meant to make, not the ones that
     * landed, so a rejected or interrupted ALTER leaves no trace here. Presence only:
     * types, indexes and collations legitimately drift from the definition.
     *
     * @param array $definitions The CREATE TABLE statements handed to dbDelta.
     *
     * @return array Missing "table" and "table.column" names, empty when the schema is current.
     */
    protected function missing_schema(array $definitions)
    {
        global $wpdb;

        $missing = [];

        foreach ($definitions as $definition) {
            if (!preg_match('/CREATE TABLE\s+`?(\w+)`?\s*\(/i', $definition, $matches)) {
                continue;
            }

            $table = $matches[1];

            if (!$this->table_exists($table)) {
                $missing[] = $table;
                continue;
            }

            $columns = $this->table_columns($table);

            // A table that exists always has columns, so an empty read means the schema
            // could not be inspected. Report the table rather than treating an
            // unverified schema as current.
            if (empty($columns)) {
                MeprUtils::debug_log("Could not read the columns of {$table}: " . $wpdb->last_error);
                $missing[] = $table;
                continue;
            }

            foreach (self::definition_columns($definition) as $column) {
                if (!in_array(strtolower($column), $columns, true)) {
                    $missing[] = "{$table}.{$column}";
                }
            }
        }

        return $missing;
    }

    /**
     * Lowercased column names of a table, empty when they could not be read.
     *
     * SHOW COLUMNS needs only a privilege on the table itself, so it answers on hosts
     * where information_schema is filtered, and it reads a whole table in one query
     * rather than one per column as column_exists() does.
     *
     * @param string $table The name of the table.
     *
     * @return array
     */
    protected function table_columns($table)
    {
        global $wpdb;

        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table));

        return array_map('strtolower', (array) $columns);
    }

    /**
     * Column names declared by a CREATE TABLE statement.
     *
     * Our definitions put one column per line, so the first token of a line that
     * does not open an index or constraint is a column name.
     *
     * @param string $definition The CREATE TABLE statement.
     *
     * @return array
     */
    protected static function definition_columns($definition)
    {
        $columns  = [];
        $keywords = [
            'create',
            'primary',
            'key',
            'unique',
            'index',
            'fulltext',
            'spatial',
            'constraint',
            'foreign',
            'check',
            'default',
            'engine',
            'charset',
            'collate',
        ];

        foreach (preg_split('/\R/', $definition) as $line) {
            $line = trim($line);

            if (!preg_match('/^(`?)([a-zA-Z0-9_]+)\1\s+\S/', $line, $matches)) {
                continue;
            }

            // Backticks mark an identifier, so a quoted reserved word is a column name.
            if ($matches[1] === '' && in_array(strtolower($matches[2]), $keywords, true)) {
                continue;
            }

            $columns[] = $matches[2];
        }

        return $columns;
    }

    /**
     * Actions to perform before upgrading the database.
     *
     * @param string $from_version The version from which the upgrade is occurring.
     *
     * @return void
     */
    public function before_upgrade($from_version)
    {
        global $wpdb;

        // TODO: We should delete this at some point in the future when we're
        // confident that no members are still using version 1.0.6 of MemberPress.
        MeprOptions::migrate_to_new_unauth_system();

        // Move the background email jobs setting to its prefixed option name.
        $bkg_email_jobs_enabled = get_option('mp-bkg-email-jobs-enabled', null);

        if (null !== $bkg_email_jobs_enabled) {
            update_option('mepr-bkg-email-jobs-enabled', $bkg_email_jobs_enabled);
            delete_option('mp-bkg-email-jobs-enabled');
        }
    }

    /**
     * Actions to perform after upgrading the database.
     *
     * @param string $from_version The version from which the upgrade occurred.
     *
     * @return boolean True on success, false otherwise.
     */
    public function after_upgrade($from_version)
    {
        MeprDbMigrations::run($from_version, MEPR_VERSION);

        // Backfill currency and amount_primary for existing transactions.
        $this->do_currency_backfill();

        return true;
    }

    /**
     * Backfill currency and amount_primary columns for existing transactions.
     *
     * Fills an empty currency from the row's subscription, else the primary code. Then fills
     * amount_primary from amount on primary-currency rows. A non-primary row needs an exchange
     * rate, so it stays 0 and on the MeprReports fallback.
     *
     * Processes in batches of 5,000 rows to avoid timeouts on large datasets.
     * Idempotent -- safe to re-run; skips immediately once marked complete.
     *
     * @throws MeprDbMigrationException When the currency columns are missing or an update fails.
     *
     * @return void
     */
    public function do_currency_backfill(): void
    {
        // A new flag: the v1 pass stamped the primary code on every blank row, so this runs once more.
        if (get_option('mepr_currency_backfill_v2_complete')) {
            return;
        }

        global $wpdb;

        // A failed UPDATE returns false, which ends the batch loop exactly like a
        // finished backfill does, so both failures below have to be raised: the
        // completion flag is only ever written once, and nothing re-runs after it.
        // Read the columns the way missing_schema() does: information_schema is the
        // source a filtered host answers wrongly, and here a wrong answer is fatal.
        $columns = $this->table_columns($this->transactions);

        if (!in_array('currency', $columns, true) || !in_array('amount_primary', $columns, true)) {
            throw new MeprDbMigrationException(
                esc_html__('The currency backfill cannot run: the currency columns are missing.', 'memberpress')
            );
        }

        $primary_code = strtoupper(MeprOptions::fetch()->currency_code ?: 'USD');

        // Subquery, not a join: MySQL rejects LIMIT on a multi-table UPDATE, which would lose
        // the batching. UPPER() because create() stores uppercased codes and pass two below
        // compares against an uppercased primary.
        //
        // No first-transaction tier, unlike MeprTransaction::resolve_currency(): a non-primary
        // currency only comes from the cart, which stamps the subscription too, so a blank
        // s.currency means a legacy subscription whose rows are primary. Adding the tier would
        // also mean selecting from the table being updated, which MySQL rejects.
        $this->run_currency_backfill_batches(
            "UPDATE %i AS t
             SET t.currency = COALESCE(
                 UPPER(NULLIF((SELECT s.currency FROM %i AS s WHERE s.id = t.subscription_id), '')),
                 %s
             )
             WHERE t.currency = '' OR t.currency IS NULL
             LIMIT 5000",
            [$this->transactions, $this->subscriptions, $primary_code]
        );

        // Primary-currency rows only. A non-primary row needs a rate, so it keeps
        // amount_primary at 0 and MeprReports::primary_amount_sql() falls back to its
        // `amount`. Do not "fix" that by copying amount here: it would put a foreign figure
        // in a primary-currency column and read as authoritative.
        $this->run_currency_backfill_batches(
            'UPDATE %i AS t
             SET t.amount_primary = t.amount
             WHERE t.amount_primary = 0 AND t.amount <> 0 AND t.currency = %s
             LIMIT 5000',
            [$this->transactions, $primary_code]
        );

        update_option('mepr_currency_backfill_v2_complete', MEPR_VERSION);

        // The v1 flag has no readers left; drop it so it cannot confuse a later migration.
        delete_option('mepr_currency_backfill_complete');
    }

    /**
     * Run one backfill statement in batches until it stops matching rows.
     *
     * @param string  $sql  The UPDATE statement, already carrying its own LIMIT.
     * @param mixed[] $args The values to prepare the statement with.
     *
     * @throws MeprDbMigrationException When an update fails.
     *
     * @return void
     */
    private function run_currency_backfill_batches(string $sql, array $args): void
    {
        global $wpdb;

        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Callers pass a literal statement with placeholders.
            $updated = $wpdb->query($wpdb->prepare($sql, $args));

            if ($updated === false) {
                throw new MeprDbMigrationException(sprintf(
                    // Translators: %s: the database error message.
                    esc_html__('The currency backfill failed: %s', 'memberpress'),
                    esc_html($wpdb->last_error)
                ));
            }
        } while ($updated > 0);
    }

    /**
     * Checks if a column exists in a table.
     *
     * @param string $table  The name of the table.
     * @param string $column The name of the column.
     *
     * @return boolean True if the column exists, false otherwise.
     */
    public function column_exists($table, $column)
    {
        global $wpdb;

        $res = $wpdb->get_results($wpdb->prepare(
            'SELECT * ' .
            'FROM information_schema.COLUMNS ' .
            'WHERE TABLE_SCHEMA = %s ' .
            'AND TABLE_NAME = %s ' .
            'AND COLUMN_NAME = %s',
            DB_NAME,
            $table,
            $column
        ));

        return !empty($res);
    }

    /**
     * Adds a column to a table.
     *
     * @param string  $table  The name of the table.
     * @param string  $column The name of the column to add.
     * @param string  $type   The data type of the column.
     * @param boolean $index  Whether to add an index to the column.
     *
     * @return integer|false The number of rows affected, or false on error.
     */
    public function add_column($table, $column, $type, $index = false)
    {
        global $wpdb;

        // The column definition is raw SQL, so a literal percent sign in it is escaped for prepare().
        $query = 'ALTER TABLE %i ADD COLUMN %i ' . str_replace('%', '%%', $type);
        $args  = [$table, $column];
        if ($index) {
            $query .= ', ADD INDEX %i (%i)';
            $args[] = 'mp_' . $column;
            $args[] = $column;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only the column definition is unprepared, it comes from the caller.
        return $wpdb->query($wpdb->prepare($query, $args));
    }

    /**
     * Removes a column from a table.
     *
     * @param string $table  The name of the table.
     * @param string $column The name of the column to remove.
     * @param string $type   The type of removal (default is 'COLUMN').
     *
     * @return integer|false The number of rows affected, or false on error.
     */
    public function remove_column($table, $column, $type = 'COLUMN')
    {
        global $wpdb;

        $type = strtoupper($type);

        if ('COLUMN' === $type) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping a column is the purpose of this helper.
            return $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP COLUMN %i', $table, $column));
        }

        if ('INDEX' === $type || 'KEY' === $type) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping an index is the purpose of this helper.
            return $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP INDEX %i', $table, $column));
        }

        return false;
    }

    /**
     * Removes multiple columns from a table.
     *
     * @param string $table   The name of the table.
     * @param array  $columns An array of column names to remove.
     *
     * @return integer|false The number of rows affected, or false on error.
     */
    public function remove_columns($table, $columns)
    {
        global $wpdb;

        return $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %i per column.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping columns is the purpose of this helper.
                'ALTER TABLE %i ' . implode(', ', array_fill(0, count($columns), 'DROP COLUMN %i')),
                array_merge([$table], array_values($columns))
            )
        );
    }

    /**
     * Creates a new record in a table.
     *
     * @param string  $table             The name of the table.
     * @param array   $args              An associative array of column-value pairs.
     * @param boolean $record_created_at Whether to record the creation timestamp.
     *
     * @return integer|false The ID of the inserted record, or false on error.
     */
    public function create_record($table, $args, $record_created_at = true)
    {
        global $wpdb;

        $cols   = [];
        $vars   = [];
        $values = [];

        $i = 0;

        foreach ($args as $key => $value) {
            if ($key === 'id' && empty($value)) {
                // To prevent issue with SQL MODE NO_AUTO_VALUE_ON_ZERO.
                continue;
            }

            $cols[$i] = $key;
            if (is_numeric($value) and preg_match('!\.!', $value)) {
                $vars[$i] = '%f';
            } elseif (is_int($value) or is_bool($value)) {
                $vars[$i] = '%d';
            } else {
                $vars[$i] = '%s';
            }

            if (is_bool($value)) {
                $values[$i] = $value ? 1 : 0;
            } elseif (is_array($value) || is_object($value)) {
                $values[$i] = serialize($value);
            } else {
                $values[$i] = $value;
            }

            ++$i;
        }

        if ($record_created_at) {
            $cols[$i]   = 'created_at';
            $vars[$i]   = '%s';
            $values[$i] = MeprUtils::db_now();
        }

        if (empty($cols)) {
            return false;
        }

        // Identifiers first, then the values, in the order their placeholders appear.
        $query_results = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %i per column and one value placeholder per value.
            $wpdb->prepare(
                'INSERT INTO %i (' . implode(',', array_fill(0, count($cols), '%i')) . ')'
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $vars only holds %d, %f and %s.
                . ' VALUES (' . implode(',', $vars) . ')',
                array_merge([$table], $cols, $values)
            )
        );

        if ($query_results) {
            return $wpdb->insert_id;
        } else {
            return false;
        }
    }

    /**
     * Updates a record in a table.
     *
     * @param string  $table The name of the table.
     * @param integer $id    The ID of the record to update.
     * @param array   $args  An associative array of column-value pairs to update.
     *
     * @return integer|false The ID of the updated record, or false on error.
     */
    public function update_record($table, $id, $args)
    {
        global $wpdb;

        if (empty($args) or empty($id)) {
            return false;
        }

        $set    = [];
        $values = [$table];
        foreach ($args as $key => $value) {
            if (is_numeric($value) and preg_match('!\.!', $value)) {
                $set[] = '%i=%f';
            } elseif (is_int($value) or is_bool($value)) {
                $set[] = '%i=%d';
            } else {
                $set[] = '%i=%s';
            }

            $values[] = $key;

            if (is_bool($value)) {
                $values[] = $value ? 1 : 0;
            } elseif (is_array($value) || is_object($value)) {
                $values[] = serialize($value);
            } else {
                $values[] = $value;
            }
        }

        $values[] = $id;

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $set only holds %i=%d, %i=%f and %i=%s.
        $result = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %i and one value placeholder per column.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $set only holds %i=%d, %i=%f and %i=%s.
                'UPDATE %i SET ' . implode(',', $set) . ' WHERE id=%d',
                $values
            )
        );

        // A query that wrote identical values back reports zero affected rows,
        // so only a false return, a query error, counts as failure.
        return false === $result ? false : $id;
    }

    /**
     * Deletes records from a table based on conditions.
     *
     * @param string $table The name of the table.
     * @param array  $args  An associative array of conditions for deletion.
     *
     * @return integer|false The number of rows deleted, or false on error.
     */
    public function delete_records($table, $args)
    {
        global $wpdb;

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The WHERE clause is prepared by prepared_where().
        return $wpdb->query($wpdb->prepare('DELETE FROM %i', $table) . self::prepared_where($table, $args));
    }

    /**
     * Checks if a record exists in a table based on conditions.
     *
     * @param string $table The name of the table.
     * @param array  $args  An associative array of conditions to check.
     *
     * @return boolean True if the record exists, false otherwise.
     */
    public function record_exists($table, $args = [])
    {
        $count = $this->get_count($table, $args);
        return !empty($count);
    }

    /**
     * Gets the count of records in a table based on conditions.
     *
     * @param string $table The name of the table.
     * @param array  $args  An associative array of conditions to check.
     *
     * @return integer The count of records.
     */
    public function get_count($table, $args = [])
    {
        global $wpdb;

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The WHERE clause is prepared by prepared_where().
        return (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i', $table) . self::prepared_where($table, $args)
        );
    }

    /**
     * Gets the WHERE clause and values for a query based on conditions.
     *
     * Each column name is a %i placeholder, so the values array holds the column name
     * followed by its value, for every condition.
     *
     * @param string $table The name of the table.
     * @param array  $args  An associative array of conditions.
     *
     * @return array An array containing the WHERE clause and values.
     */
    public static function get_where_clause_and_values($table, $args)
    {
        $mepr_db = self::fetch();

        $where  = '';
        $values = [];
        foreach ($args as $key => $value) {
            $where   .= (empty($where) ? ' WHERE' : ' AND');
            $where   .= ' %i=';
            $where   .= $mepr_db->get_column_prepare_type($table, $key, $value);
            $values[] = $key;

            if (is_bool($value)) {
                $values[] = $value ? 1 : 0;
            } else {
                $values[] = $value;
            }
        }

        return compact('where', 'values');
    }

    /**
     * Gets the prepared WHERE clause for a query based on conditions.
     *
     * @param string $table The name of the table.
     * @param array  $args  An associative array of conditions.
     *
     * @return string The prepared WHERE clause, empty when there are no conditions.
     */
    private static function prepared_where($table, $args)
    {
        global $wpdb;

        $clause = self::get_where_clause_and_values($table, $args);

        if (empty($clause['values'])) {
            return '';
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- %i=%d, %i=%f, %i=%s.
        return $wpdb->prepare($clause['where'], $clause['values']);
    }

    /**
     * Gets a single record from a table based on conditions.
     *
     * @param string $table       The name of the table.
     * @param array  $args        An associative array of conditions.
     * @param string $return_type The return type (OBJECT, ARRAY_A, etc.).
     *
     * @return mixed The record, or null if not found.
     */
    public function get_one_record($table, $args = [], $return_type = OBJECT)
    {
        global $wpdb;

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The WHERE clause is prepared by prepared_where().
        return $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i', $table) . self::prepared_where($table, $args) . ' LIMIT 1',
            $return_type
        );
    }

    /**
     * Gets a model instance from the database based on conditions.
     *
     * @param string $model_name The name of the model class.
     * @param array  $args       An associative array of conditions to find the model.
     *
     * @return MeprBaseModel|false The model instance, or false if not found.
     */
    public function get_model($model_name, $args = [])
    {
        if (!$this->is_model_class($model_name)) {
            return false;
        }

        $table   = $this->table_name_from_class_name($model_name);
        $results = $this->get_one_record($table, $args, ARRAY_A);

        if (empty($results)) {
            return false;
        }

        $r     = new ReflectionClass($model_name);
        $model = $r->newInstance();
        $model->load_from_array($results);

        return $model;
    }

    /**
     * Builds the ORDER BY and LIMIT clauses for the record getters.
     *
     * The order is accepted only as a comma separated list of column names, each with an optional
     * backtick quoting, table prefix and ASC or DESC. The limit is accepted only as one or two
     * integers. A value that does not match is left out of the query.
     *
     * @param string         $order_by The ORDER BY expression, without the keyword.
     * @param string|integer $limit    The LIMIT value, without the keyword.
     *
     * @return string The clauses with a leading space, or an empty string.
     */
    private static function order_and_limit($order_by, $limit)
    {
        global $wpdb;

        $clauses  = '';
        $column   = '(?:`\w+`|\w+)';
        $term     = $column . '(?:\.' . $column . ')?(?:\s+(?:ASC|DESC))?';
        $order_by = trim((string) $order_by);

        if (!empty($order_by) && preg_match("/^{$term}(?:\s*,\s*{$term})*$/i", $order_by)) {
            $clauses .= " ORDER BY {$order_by}";
        }

        if (!empty($limit) && preg_match('/^(\d+)(?:\s*,\s*(\d+))?$/', trim((string) $limit), $matches)) {
            $clauses .= isset($matches[2])
                ? $wpdb->prepare(' LIMIT %d, %d', $matches[1], $matches[2])
                : $wpdb->prepare(' LIMIT %d', $matches[1]);
        }

        return $clauses;
    }

    /**
     * Gets multiple records from a table based on conditions.
     *
     * @param string $table       The name of the table.
     * @param array  $args        An associative array of conditions.
     * @param string $order_by    The column to order by.
     * @param string $limit       The limit of records to return.
     * @param string $return_type The return type (OBJECT, ARRAY_A, etc.).
     *
     * @return array An array of records.
     */
    public function get_records($table, $args = [], $order_by = '', $limit = '', $return_type = OBJECT)
    {
        global $wpdb;

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The WHERE clause is prepared by prepared_where(), ORDER BY is allowlisted and LIMIT is bound by order_and_limit().
        return $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i', $table)
            . self::prepared_where($table, $args) . self::order_and_limit($order_by, $limit),
            $return_type
        );
    }

    // Same as get_records but will return an array of MeprBaseModel objects.
    /**
     * Retrieves multiple records from a table as MeprBaseModel objects.
     *
     * @param string $model_name The name of the model class.
     * @param array  $args       An associative array of conditions.
     * @param string $order_by   The column to order by.
     * @param string $limit      The limit of records to return.
     *
     * @return array An array of MeprBaseModel objects.
     */
    public function get_models($model_name, $args = [], $order_by = '', $limit = '')
    {
        if (!$this->is_model_class($model_name)) {
            return false;
        }

        $table   = $this->table_name_from_class_name($model_name);
        $results = $this->get_records($table, $args, $order_by, $limit, ARRAY_A);

        if (empty($results)) {
            return false;
        }

        $r = new ReflectionClass($model_name);

        $models = [];
        foreach ($results as $row) {
            $model = $r->newInstance();
            $model->load_from_array($row);
            $models[] = $model;
        }

        return $models;
    }

    /**
     * Gets a single column from a table based on conditions.
     *
     * @param string $table    The name of the table.
     * @param string $col      The column to retrieve.
     * @param array  $args     An associative array of conditions.
     * @param string $order_by The column to order by.
     * @param string $limit    The limit of records to return.
     *
     * @return array An array of column values.
     */
    public function get_col($table, $col, $args = [], $order_by = '', $limit = '')
    {
        global $wpdb;

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The WHERE clause is prepared by prepared_where(), ORDER BY is allowlisted and LIMIT is bound by order_and_limit().
        return $wpdb->get_col(
            $wpdb->prepare('SELECT %i.%i FROM %i', $table, $col, $table)
            . self::prepared_where($table, $args) . self::order_and_limit($order_by, $limit)
        );
    }

    // Built to work with WordPress' built in WP_List_Table class.
    /**
     * Retrieves a list of records from a table based on conditions.
     *
     * @param array   $cols         The columns to select.
     * @param string  $from         The table to select from.
     * @param array   $joins        The joins to use.
     * @param array   $args         The arguments to use.
     * @param string  $order_by     The column to order by.
     * @param string  $order        The order to use.
     * @param integer $paged        The page number to use.
     * @param string  $search       The search term to use.
     * @param string  $search_field The field to search.
     * @param integer $perpage      The number of records per page.
     * @param boolean $countonly    Whether to count only.
     * @param boolean $queryonly    Whether to query only.
     *
     * @return array The list of records.
     */
    public static function list_table(
        $cols,
        $from,
        $joins = [],
        $args = [],
        $order_by = '',
        $order = '',
        $paged = '',
        $search = '',
        $search_field = 'any',
        $perpage = 10,
        $countonly = false,
        $queryonly = false
    ) {
        global $wpdb;

        $joins = MeprHooks::apply_filters('mepr_list_table_joins', $joins);
        $args  = MeprHooks::apply_filters('mepr_list_table_args', $args);

        // Setup selects.
        $col_str_array = [];
        foreach ($cols as $col => $code) {
            $col_str_array[] = "{$code} AS `{$col}`";
        }

        $col_str = implode(', ', $col_str_array);

        // Setup Joins.
        $important_joins = $normal_joins = [];

        if (!empty($joins)) {
            foreach ($joins as $join) {
                if (preg_match('/\/\*\sIMPORTANT/', $join)) {
                    $important_joins[] = $join;
                } else {
                    $normal_joins[] = $join;
                }
            }
            $important_join_str = ' ' . implode(' ', $important_joins);
            $normal_join_str    = ' ' . implode(' ', $normal_joins);
            $join_str           = ' ' . implode(' ', $joins);
        }

        $args_str = implode(' AND ', $args);

        /*
            -- Ordering parameters --
        */
        // Parameters that are going to be used to order the result.
        if (!(empty($order_by) && empty($order))) {
            $order_by_str = ' ORDER BY ';
            if (preg_match('/^`[\w\.]+`$/', $order_by)) {
                $order_by_str .= $order_by;
            } elseif (preg_match('/^[\w\.]+$/', $order_by)) {
                $order_by_str .= '`' . $order_by . '`';
            } else {
                $order_by_str = '';
                $order        = '';
            }
            if (preg_match('/^(ASC|DESC)$/i', $order)) {
                $order_by_str .= " {$order}";
            }
        } else {
            $order_by_str = '';
        }

        // Page Number.
        if (empty($paged) or !is_numeric($paged) or $paged <= 0) {
            $paged = 1;
        }

        $limit = '';
        // Adjust the query to take pagination into account.
        if (!empty($paged) and !empty($perpage)) {
            $offset = ($paged - 1) * $perpage;
            $limit  = ' LIMIT ' . (int)$offset . ',' . (int)$perpage;
        }

        // Searching.
        $search_str = '';
        $searches   = [];
        if (!empty($search)) {
            if ($search_field === 'any' || empty($search_field)) {
                $terms = explode(' ', $search); // BOOM, much more robust search now.

                foreach ($terms as $term) {
                    foreach ($cols as $col => $code) {
                        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $code is a column expression from the caller's column map.
                        $searches[] = $wpdb->prepare("{$code} LIKE %s", '%' . $wpdb->esc_like($term) . '%');
                    }
                }

                if (!empty($searches)) {
                    $search_str = implode(' OR ', $searches);
                }

                // If we're doing a search we need all the joins in place or we get errors.
                $important_join_str = $join_str;
            } else {
                $search_fields = explode(',', $search_field);

                foreach ($search_fields as $search_field) {
                    $search_join     = explode('.', trim($search_field));
                    $search_join_str = $search_join[0];
                    if (strpos($important_join_str, "AS {$search_join_str}") === false) {
                        // We know we have find the join.
                        foreach ($normal_joins as $join) {
                            if (strpos($join, $search_join_str) !== false) {
                                // Include it in importants.
                                $important_joins[] = $join;
                            }
                        }
                        $important_join_str = ' ' . implode(' ', $important_joins);
                    }

                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $search_field is a column chosen from the caller's allowed list.
                    $searches[] = $wpdb->prepare("{$search_field} LIKE %s", '%' . $wpdb->esc_like($search) . '%');
                }

                if (!empty($searches)) {
                    $search_str = implode(' OR ', $searches);
                }
            }
        }

        $conditions = '';

        // Pull Searching into where.
        if (!empty($args)) {
            if (!empty($searches)) {
                $conditions = " WHERE $args_str AND ({$search_str})";
            } else {
                $conditions = " WHERE $args_str";
            }
        } else {
            if (!empty($searches)) {
                $conditions = " WHERE {$search_str}";
            }
        }

        $query       = "SELECT {$col_str} FROM {$from}{$join_str}{$conditions}{$order_by_str}{$limit}";
        $total_query = "SELECT COUNT(*) FROM {$from}{$important_join_str}{$conditions}";

        MeprUtils::debug_log("List Table Query: {$query}");
        MeprUtils::debug_log("List Table Total Query: {$total_query}");

        if ($queryonly) {
            return compact('query', 'total_query');
        } else {
            // Allows us to run the bazillion JOINS we use on the list tables.
            $wpdb->query('SET SQL_BIG_SELECTS=1');

            $st = microtime(true);

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from the callers' fragments, search terms are prepared above.
            $results = $wpdb->get_results($query);

            $results_exetime = microtime(true) - $st;
            MeprUtils::debug_log("List Table Query Time: {$results_exetime} sec");

            $st = microtime(true);

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from the callers' fragments, search terms are prepared above.
            $count = $wpdb->get_var($total_query);

            $count_exetime = microtime(true) - $st;
            MeprUtils::debug_log("List Table Total Query Time: {$count_exetime} sec");

            return [
                'results' => $results,
                'count'   => $count,
                'time'    => [
                    'results' => $results_exetime,
                    'count'   => $count_exetime,
                ],
            ];
        }
    }

    /**
     * Gets the table name from a class name.
     *
     * @param string $class_name The class name.
     *
     * @return string The table name.
     */
    private function table_name_from_class_name($class_name)
    {
        global $wpdb;

        $name  = MeprUtils::snakecase($class_name);
        $name .= 's'; // At some point we may want a more sophisticated way to pluralize.

        return $wpdb->prefix . $name;
    }

    /**
     * Checks if a class is a model class.
     *
     * @param string $model_name The model class name.
     *
     * @return boolean True if the class is a model class, false otherwise.
     */
    private function is_model_class($model_name)
    {
        if (!class_exists($model_name)) {
            return false;
        }

        $r     = new ReflectionClass($model_name);
        $model = $r->newInstance();

        return ($model instanceof MeprBaseModel);
    }

    /**
     * Magic method to get the table name for a given property.
     *
     * @param string $name The property name.
     *
     * @return string The table name.
     */
    public function __get($name)
    {
        if (in_array($name, $this->tables, true)) {
            global $wpdb;
            return "{$wpdb->prefix}mepr_{$name}";
        }
    }

    /**
     * Forgets which tables were found to exist.
     *
     * The record lasts for the life of the request, which outlives a single
     * test, so a suite that creates or drops tables resets it between cases.
     *
     * @return void
     */
    public static function forget_existing_tables(): void
    {
        self::$existing_tables = [];
    }

    /**
     * Checks if a table exists in the database.
     *
     * Tables that were found are remembered for the rest of the request, so
     * callers in a loop pay for one query rather than one per iteration. Only
     * hits are remembered: a table can be created part way through a request,
     * as the migrations do, but nothing here drops one. The key is the full
     * prefixed name, so a blog switch looks up its own tables.
     *
     * @param string $table The name of the table.
     *
     * @return boolean True if the table exists, false otherwise.
     */
    public function table_exists($table)
    {
        global $wpdb;

        if (isset(self::$existing_tables[$table])) {
            return true;
        }

        $table_res = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        $exists    = is_null($table_res) ? false : (strtolower($table_res) === strtolower($table));

        if ($exists) {
            self::$existing_tables[$table] = true;
        }

        return $exists;
    }

    /**
     * Gets the collation of a table.
     *
     * @param string $table The name of the table.
     *
     * @return string|false The collation, or false if not found.
     */
    public function get_collation($table)
    {
        global $wpdb;

        $statuses = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS FROM %i WHERE Name=%s', DB_NAME, $table));

        if (!empty($statuses)) {
            return $statuses->Collation;
        }

        return false;
    }

    /**
     * Gets the charset of a table.
     *
     * @param string $table The name of the table.
     *
     * @return string|false The charset, or false if not found.
     */
    public function get_charset($table)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- SHOW CREATE TABLE only reads the table definition.
        $create = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_A);

        if (
            !empty($create) &&
            preg_match('!\bCHARSET=([\S]*)\b!', $create['Create Table'], $m) &&
            isset($m[1]) && !empty($m[1])
        ) {
            return $m[1];
        }

        return false;
    }

    /**
     * Gets column information for a table.
     *
     * @param string $table The name of the table.
     *
     * @return array An array of column information.
     */
    public function get_column_info($table)
    {
        global $wpdb;

        $table_columns_info = get_transient('_mepr_table_columns_info');
        if (false === $table_columns_info) {
            $table_columns_info = [];
        }

        if (!isset($table_columns_info[$table])) {
            $columns_info = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE table_name = %s',
                    $table
                ),
                ARRAY_A
            );

            $table_columns_info[$table] = [];
            foreach ($columns_info as $c) {
                $table_columns_info[$table][$c['COLUMN_NAME']] = $c;
            }

            set_transient('_mepr_table_columns_info', $table_columns_info);
        }

        return $table_columns_info[$table];
    }

    /**
     * Gets the prepare type for a column based on its data type.
     *
     * @param string $table  The name of the table.
     * @param string $column The name of the column.
     * @param mixed  $value  The value to check.
     *
     * @return string The prepare type (%s, %d, %f).
     */
    public function get_column_prepare_type($table, $column, $value = null)
    {
        $info = $this->get_column_info($table);

        $patterns = (object)[
            'integer' => '/(bit|binary|bool|boolean|tinyint|smallint|mediumint|integer|int|bigint)/',
            'float'   => '/(real|double|float|dec|decimal|numeric)/',
            'string'  => '/(datetime|date|timestamp|time|year|tinyblob|blob|mediumblob|longblob|varchar|char|varbinary|tinytext|text|mediumtext|longtext|enum|set)/',
        ];

        $prepare_type = '%s';
        if (isset($info[$column])) {
            if (preg_match($patterns->integer, strtolower($info[$column]['DATA_TYPE']))) {
                $prepare_type = '%d';
            } elseif (preg_match($patterns->float, strtolower($info[$column]['DATA_TYPE']))) {
                $prepare_type = '%f';
            }
        } else {
            if (is_numeric($value) and preg_match('!\.!', $value)) {
                $prepare_type = '%f';
            } elseif (is_int($value) or is_bool($value)) {
                $prepare_type = '%d';
            }
        }

        return $prepare_type;
    }

    /**
     * Get a metadata field for a given meta table
     *
     * Mimics the behavior of 'get_{type}_meta'
     *
     * @param string  $table      Tablename of the meta table.
     * @param string  $object_col Column containing the foreign id of the associated object.
     * @param integer $object_id  Foreign id of the associated object.
     * @param string  $meta_key   Meta key.
     * @param boolean $single     Return a single value or not.
     */
    public function get_metadata($table, $object_col, $object_id, $meta_key, $single = false)
    {
        if (empty($meta_key) || empty($object_id) || !is_numeric($object_id)) {
            return false;
        }

        $meta_value = '';

        if ($single) {
            $row = $this->get_one_record(
                $table,
                [
                    $object_col => $object_id,
                    'meta_key'  => $meta_key,
                ]
            );

            if (!empty($row)) {
                $meta_value = maybe_unserialize($row->meta_value);
            }
        } else {
            $meta_value = $this->get_col(
                $table,
                'meta_value',
                [
                    $object_col => $object_id,
                    'meta_key'  => $meta_key,
                ]
            );
            $meta_value = array_map('maybe_unserialize', $meta_value);
        }

        return $meta_value;
    }

    /**
     * Add a metadata field for a given meta table
     *
     * Mimics the behavior of 'add_{type}_meta'
     *
     * @param  string  $table      Tablename of the meta table.
     * @param  string  $object_col Column containing the foreign id of the associated object.
     * @param  integer $object_id  Foreign id of the associated object.
     * @param  string  $meta_key   Meta key.
     * @param  mixed   $meta_value Meta value. Will be serialized if an object or an array.
     * @param  boolean $unique     Value should be unique for the meta_key/object_id.
     * @return integer|false The meta ID on success, false on failure.
     */
    public function add_metadata($table, $object_col, $object_id, $meta_key, $meta_value, $unique = false)
    {
        global $wpdb;

        if (empty($meta_key) || empty($object_id) || !is_numeric($object_id)) {
            return false;
        }

        $object_id = absint($object_id);
        if (
            $unique && $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE meta_key = %s AND %i = %d',
                $table,
                $meta_key,
                $object_col,
                $object_id
            ))
        ) {
            return false;
        }

        // The expected_slashed ($meta_key).
        $meta_key   = wp_unslash($meta_key);
        $meta_value = wp_unslash($meta_value);
        $meta_value = maybe_serialize($meta_value);

        $result = $wpdb->insert($table, [
            $object_col  => $object_id,
            'meta_key'   => $meta_key,
            'meta_value' => $meta_value,
        ]);

        if (empty($result)) {
            return false;
        }

        $mid = (int) $wpdb->insert_id;

        return $mid;
    }

    /**
     * Update a metadata field for a given meta table
     *
     * Mimics the behavior of 'update_{type}_meta'
     *
     * @param  string  $table      Tablename of the meta table.
     * @param  string  $object_col Column containing the foreign id of the associated object.
     * @param  integer $object_id  Foreign id of the associated object.
     * @param  string  $meta_key   Meta key.
     * @param  mixed   $meta_value Meta value. Will be serialized if an object or an array.
     * @param  string  $prev_value Prev value.
     * @return integer|boolean Meta ID if the key didn't exist, true on successful update, false on failure.
     */
    public function update_metadata($table, $object_col, $object_id, $meta_key, $meta_value, $prev_value = '')
    {
        global $wpdb;

        if (empty($meta_key) || empty($object_id) || !is_numeric($object_id)) {
            return false;
        }

        // The expected_slashed ($meta_key).
        $raw_meta_key = $meta_key;
        $meta_key     = wp_unslash($meta_key);
        $passed_value = $meta_value;
        $meta_value   = wp_unslash($meta_value);
        $meta_value   = maybe_serialize($meta_value);

        $args = [
            $object_col => $object_id,
            'meta_key'  => $meta_key,
        ];

        $data = ['meta_value' => $meta_value];

        if (!empty($prev_value)) {
            $prev_value = $args['meta_value'] = maybe_serialize($prev_value);
        }

        $meta_count  = $this->get_count($table, $args);
        $meta_exists = ($meta_count > 0);

        if ($meta_exists) {
            $result = $wpdb->update($table, $data, $args);

            if (empty($result)) {
                return false;
            }
        } else {
            return $this->add_metadata($table, $object_col, $object_id, $raw_meta_key, $passed_value);
        }

        return true;
    }

    /**
     * Delete metadata for the specified object.
     *
     * @global wpdb $wpdb WordPress database abstraction object.
     *
     * @param  string  $table      Tablename of the metadata object we're deleting.
     * @param  string  $object_col Column of the object foreign id.
     * @param  integer $object_id  ID of the object metadata is for.
     * @param  string  $meta_key   Metadata key.
     * @param  mixed   $meta_value Optional. Metadata value. Must be serializable if non-scalar. If specified, only delete
     *                            metadata entries with this value. Otherwise, delete all entries with the specified meta_key.
     *                            Pass `null, `false`, or an empty string to skip this check. (For backward compatibility,
     *                            it is not possible to pass an empty string to delete those entries with an empty string
     *                            for a value.).
     * @param  boolean $delete_all Optional, default is false. If true, delete matching metadata entries for all objects,
     *                            ignoring the specified object_id. Otherwise, only delete matching metadata entries for
     *                            the specified object_id.
     * @return boolean True on successful delete, false on failure.
     */
    public function delete_metadata($table, $object_col, $object_id, $meta_key, $meta_value = '', $delete_all = false)
    {
        global $wpdb;

        if (empty($meta_key) || empty($object_id) || !is_numeric($object_id)) {
            return false;
        }

        $object_id = absint($object_id);
        if (!$object_id && !$delete_all) {
            return false;
        }

        // The expected_slashed ($meta_key).
        $meta_key   = wp_unslash($meta_key);
        $meta_value = wp_unslash($meta_value);

        $meta_value = maybe_serialize($meta_value);

        $query = $wpdb->prepare('SELECT id FROM %i WHERE meta_key = %s', $table, $meta_key);

        if (!$delete_all) {
            $query .= $wpdb->prepare(' AND %i = %d', $object_col, $object_id);
        }

        if ('' !== $meta_value && null !== $meta_value && false !== $meta_value) {
            $query .= $wpdb->prepare(' AND meta_value = %s', $meta_value);
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query only holds prepared fragments.
        $meta_ids = $wpdb->get_col($query);
        if (!count($meta_ids)) {
            return false;
        }

        if ($delete_all) {
            if ('' !== $meta_value && null !== $meta_value && false !== $meta_value) {
                $object_ids = $wpdb->get_col($wpdb->prepare(
                    'SELECT id FROM %i WHERE meta_key = %s AND meta_value = %s',
                    $table,
                    $meta_key,
                    $meta_value
                ));
            } else {
                $object_ids = $wpdb->get_col(
                    $wpdb->prepare('SELECT id FROM %i WHERE meta_key = %s', $table, $meta_key)
                );
            }
        }

        $count = $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE id IN (' . implode(',', array_fill(0, count($meta_ids), '%d')) . ')',
                array_merge([$table], $meta_ids)
            )
        );
        return !empty($count);
    }
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
