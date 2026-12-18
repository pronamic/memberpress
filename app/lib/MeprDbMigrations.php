<?php

use MemberPress\GroundLevel\Container\Concerns\InjectsDependencies;
use MemberPress\GroundLevel\InProductNotifications\Services\Store;

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Database migrations.
 *
 * @property Store $ipn_store
 */
#[AllowDynamicProperties]
class MeprDbMigrations
{
    use InjectsDependencies;

    /**
     * Defines the dependencies to be injected.
     */
    protected function inject(): array
    {
        return [
            'ipn_store' => Store::class,
        ];
    }

    /**
     * Array of database migrations indexed by version number.
     *
     * @var array
     */
    private $migrations;

    /**
     * Runs the database migrations.
     *
     * @param string $from_version The starting version number.
     * @param string $to_version   The ending version number.
     *
     * @return void
     */
    public static function run($from_version, $to_version)
    {
        $mig                = new MeprDbMigrations();
        $migration_versions = $mig->get_migration_versions($from_version, $to_version);

        if (empty($migration_versions)) {
            return;
        }

        foreach ($migration_versions as $migration_version) {
            $config = $mig->get_migration($migration_version);
            foreach ($config['migrations'] as $callbacks) {
                // Store current migration config in the database so the
                // progress AJAX endpoint can see what's going on.
                set_transient('mepr_current_migration', $callbacks, MeprUtils::hours(4));
                call_user_func([$mig, $callbacks['migration']]);
                delete_transient('mepr_current_migration');
            }
        }
    }

    /**
     * Records a coupon migration that was skipped because the MeprCoupon
     * model is stripped from this build, so it can run on unstrip.
     *
     * Annotation: mepr:coupon-surface.
     *
     * @param  string $method The migration method name.
     * @return void
     */
    private static function defer_coupon_migration($method)
    {
        $pending = (array) get_option('mepr_pending_coupon_migrations', []);

        if (!in_array($method, $pending, true)) {
            $pending[] = $method;
            update_option('mepr_pending_coupon_migrations', $pending, false);
            MeprUtils::debug_log("Coupon model stripped; deferring migration {$method}");
        }
    }

    /**
     * Runs coupon migrations that were deferred while the MeprCoupon model
     * was stripped. Hooked on admin_init from MeprCouponsCtrl, so it only
     * runs in builds where the coupons feature ships.
     *
     * @return void
     */
    public static function maybe_run_deferred_coupon_migrations()
    {
        $pending = (array) get_option('mepr_pending_coupon_migrations', []);

        if (empty($pending) || !MeprFeatures::class_usable('MeprCoupon')) {
            return;
        }

        $mig = new MeprDbMigrations();

        foreach ($pending as $method) {
            if (method_exists($mig, $method)) {
                MeprUtils::debug_log("Running deferred coupon migration {$method}");
                call_user_func([$mig, $method]);
            }
        }

        delete_option('mepr_pending_coupon_migrations');
    }

    /**
     * Displays the upgrade UI for database migrations.
     *
     * @param string $from_version The starting version number.
     * @param string $to_version   The ending version number.
     *
     * @return boolean|void True if the UI is displayed, false otherwise
     */
    public static function show_upgrade_ui($from_version, $to_version)
    {
        $mig                = new MeprDbMigrations();
        $migration_versions = $mig->get_migration_versions($from_version, $to_version);

        if (empty($migration_versions)) {
            return;
        }

        foreach ($migration_versions as $migration_version) {
            $config = $mig->get_migration($migration_version);
            if (
                isset($config['show_ui']) &&
                $config['show_ui'] !== false &&
                call_user_func([$mig, $config['show_ui']])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Constructor for the MeprDbMigrations class.
     */
    public function __construct()
    {
        // Ensure migration versions are sequential when adding new migration callbacks.
        // During an upgrade, the "from" (old) version is compared to the keys of the array below. If the "from" (old)
        // version number is lower than the version number in the array key, then that migration will run. For this
        // reason, when adding a new migration, the array key should be set to the next (unreleased) version number, not
        // the current version number.
        $this->migrations = [
            '1.3.0'    => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'create_and_migrate_subscriptions_table_001',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.3.9'    => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'sub_post_meta_to_table_token_004',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.3.11'   => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'fix_all_the_expires_006',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.3.19'   => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'migrate_access_rules_007',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.3.36'   => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'remove_ip_addr_gdpr_009',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.3.43b5' => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'refactor_coupon_trial_010',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.4.6a3'  => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'refactor_coupon_first_payment_011',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.4.6a5'  => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'usage_reset_012',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.8.0'    => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'existing_coupons_enable_use_on_upgrades_013',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.8.9'    => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'leap_year_extra_day_014',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.11.6'   => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'move_vat_reversal_negative_tax_016',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.11.36'  => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'migrate_notification_data_017',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.12.7'   => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'migrate_square_gateway_class_name_018',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.12.11'  => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'migrate_transactions_refunds_data_019',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.12.12'  => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'create_proactive_support_table_020',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.12.15'  => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'migrate_coupon_use_on_upgrades_to_dropdown_021',
                        'check'     => false,
                        'message'   => false,
                    ],
                    [
                        'migration' => 'migrate_coupon_start_time_seconds_022',
                        'check'     => false,
                        'message'   => false,
                    ],
                    [
                        'migration' => 'migrate_unified_app_fee_mapper_023',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.12.16'  => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'migrate_drm_fee_cleanup_024',
                        'check'     => false,
                        'message'   => false,
                    ],
                    [
                        'migration' => 'cleanup_bloated_use_on_upgrades_downgrades_025',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.12.17'  => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'flush_stale_update_plugins_transient_026',
                        'check'     => false,
                        'message'   => false,
                    ],
                    [
                        'migration' => 'cleanup_member_data_updater_jobs_027',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.14.4'   => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'convert_cart_free_trial_payments_028',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
            '1.14.5'   => [
                'show_ui'    => false,
                'migrations' => [
                    [
                        'migration' => 'backfill_refund_dates_from_events_029',
                        'check'     => false,
                        'message'   => false,
                    ],
                    [
                        'migration' => 'purge_gateway_debug_logs_030',
                        'check'     => false,
                        'message'   => false,
                    ],
                ],
            ],
        ];
    }

    /**
     * Gets an array of all available migration versions.
     *
     * @param string $from_version The starting version number.
     * @param string $to_version   The ending version number.
     *
     * @return array Array of migration versions
     */
    public function get_migration_versions($from_version, $to_version)
    {
        $mig_versions = array_keys($this->migrations);

        $versions = [];
        foreach ($mig_versions as $mig_version) {
            if (version_compare($from_version, $mig_version, '<')) {
                 // The version_compare($to_version, $mig_version, '>=')).
                $versions[] = $mig_version;
            }
        }

        return $versions;
    }

    /**
     * Gets a specific migration by version number.
     *
     * @param  string $version The version number of the migration.
     * @return array|false Migration details or false if not found
     */
    public function get_migration($version)
    {
        return $this->migrations[$version];
    }

    /**
     * MIGRATIONS
     **/
    /**
     * Migration 001: Creates and migrates subscriptions table.
     */
    public function create_and_migrate_subscriptions_table_001()
    {
        global $wpdb;

        MeprSubscription::upgrade_table(null, true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $max_sub_id = $wpdb->get_var(
            $wpdb->prepare('SELECT max(ID) FROM %i WHERE post_type = %s', $wpdb->posts, 'mepr-subscriptions')
        );

        if (!empty($max_sub_id)) {
            $max_sub_id = (int)$max_sub_id + 1; // Just in case.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->query($wpdb->prepare('ALTER TABLE %i AUTO_INCREMENT=%d', $wpdb->mepr_subscriptions, $max_sub_id));
        }
    }

    /**
     * Migration 004: Migrates subscription post meta to the tables token.
     */
    public function sub_post_meta_to_table_token_004()
    {
        global $wpdb;

        $mepr_db = MeprDb::fetch();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $tokens = $wpdb->get_results($wpdb->prepare(
            'SELECT *
             FROM %i
             WHERE meta_key IN (%s,%s,%s,%s)',
            $wpdb->postmeta,
            '_mepr_authnet_order_invoice', // Use actual string here, becasue Authorize.net Class doens't exist in business edition and what if we change the class names in the future?
            '_mepr_paypal_token',
            '_mepr_paypal_pro_token',
            '_mepr_stripe_plan_id'
        ));

        foreach ($tokens as $token) {
            $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                'UPDATE %i SET token=%s WHERE id=%d',
                $wpdb->mepr_subscriptions,
                $token->meta_value,
                $token->post_id
            ));
        }
    }

    /**
     * Migration 006: Fixes all the expiration dates.
     */
    public function fix_all_the_expires_006()
    {
        global $wpdb;

        // Gimme all the transactions since 2017-07-15 with trials.
        $transactions = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT t.id FROM %i t JOIN %i s ON s.id = t.subscription_id
             WHERE s.trial_days > 0 AND t.status = %s AND t.created_at > '2017-07-15'",
            $wpdb->mepr_transactions,
            $wpdb->mepr_subscriptions,
            MeprTransaction::$complete_str
        ));
        foreach ($transactions as $transaction_id) {
            $transaction  = new MeprTransaction($transaction_id->id);
            $subscription = $transaction->subscription();
            // Get the expiratoin with the bug fix.
            $txn_created_at      = strtotime($transaction->created_at);
            $expected_expiration = $subscription->get_expires_at($txn_created_at);
            $expires_at          = MeprUtils::ts_to_mysql_date($expected_expiration);
            // Do we actually need to fix anything?
            if ($expires_at !== $transaction->expires_at) {
                // We're just going to do this via SQL to skip hooks.
                MeprUtils::debug_log("Found transaction {$transaction->id} to update from {$transaction->expires_at} to {$expires_at}");
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->update($wpdb->mepr_transactions, ['expires_at' => $expires_at], ['id' => $transaction->id]);
            }
        }
    }

    /**
     * Migration 007: Migrates access rules to new format.
     */
    public function migrate_access_rules_007()
    {
        global $wpdb;
        $mepr_db = MeprDb::fetch();

        $post_rules = get_posts(
            [
                'post_type'      => 'memberpressrule',
                'posts_per_page' => -1,
                'post_status'    => ['publish', 'trash'],
            ]
        );

        $rules_count = sizeof($post_rules);
        MeprUtils::debug_log("Found {$rules_count} rules to migrate!");

        foreach ($post_rules as $post) {
            // No longer a mepr_access attribute on the rule
            // model so we do it the old fashioned way here.
            $access_rules = get_post_meta($post->ID, '_mepr_rules_access');

            foreach ($access_rules as $ids) {
                if (!is_array($ids)) {
                    $ids = [$ids];
                }
                $ids = array_unique($ids);

                foreach ($ids as $id) {
                    MeprUtils::debug_log("Adding Rule Access POST:{$post->ID} => MEMBERSHIP:{$id}");
                    $rule_access_condition                   = new MeprRuleAccessCondition();
                    $rule_access_condition->rule_id          = $post->ID;
                    $rule_access_condition->access_type      = 'membership';
                    $rule_access_condition->access_operator  = 'is';
                    $rule_access_condition->access_condition = $id;
                    $rule_access_condition->store();
                }
            }
        }

        MeprUtils::debug_log('All done migrating access rules');
    }

    /**
     * Migration 009: Removes IP addresses for GDPR compliance.
     */
    public function remove_ip_addr_gdpr_009()
    {
        global $wpdb;
        $db = new MeprDb();

        if ($db->column_exists($db->events, 'ip')) {
            $db->remove_column($db->events, 'ip');
        }
        if ($db->column_exists($db->subscriptions, 'ip_addr') && $db->column_exists($db->subscriptions, 'response')) {
            $db->remove_columns($db->subscriptions, ['ip_addr', 'response']);
        }
        if ($db->column_exists($db->transactions, 'ip_addr') && $db->column_exists($db->transactions, 'response')) {
            $db->remove_columns($db->transactions, ['ip_addr', 'response']);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->delete($wpdb->prefix . 'usermeta', ['meta_key' => 'user_ip']);
    }

    /**
     * Migration 010: Refactors coupon trial functionality.
     */
    public function refactor_coupon_trial_010()
    {
        if (!MeprFeatures::class_usable('MeprCoupon')) {
            self::defer_coupon_migration(__FUNCTION__);
            return;
        }

        $coupons = MeprCoupon::get_all_active_coupons();
        MeprUtils::debug_log('Migrating Coupon Trials');

        if (empty($coupons)) {
            return;
        }

        foreach ($coupons as $c) {
            $trial = get_post_meta($c->ID, '_mepr_coupons_trial', true);
            if ($trial !== '') { // Empty string indicates not found.
                if ($trial) {
                    update_post_meta($c->ID, MeprCoupon::$discount_mode_str, 'trial-override');
                }

                MeprUtils::debug_log('Migrating Coupon: Deleting trial post_meta');
                delete_post_meta($c->ID, '_mepr_coupons_trial');
            }
        }
    }

    /**
     * Migration 011: Refactors coupon first payment functionality.
     */
    public function refactor_coupon_first_payment_011()
    {
        if (!MeprFeatures::class_usable('MeprCoupon')) {
            self::defer_coupon_migration(__FUNCTION__);
            return;
        }

        MeprUtils::debug_log('Migrating First Payment Discount details');

        $already_ran = get_option('mepr_db_migration_011_ran');

        if ($already_ran) {
            MeprUtils::debug_log('Migrating First Payment Discount details already ran ... aborting migration 011');
            return;
        }

        $posts = get_posts([
            'numberposts' => -1,
            'post_type'   => MeprCoupon::$cpt,
            'post_status' => ['publish', 'trash'],
        ]);

        if (empty($posts) || is_wp_error($posts)) {
            MeprUtils::debug_log('Migrating First Payment Discount failed ... aborting migration 011');
            return;
        }

        foreach ($posts as $p) {
            $c = new MeprCoupon($p->ID);

            if ($c->discount_mode === 'first-payment') {
                MeprUtils::debug_log('Migrating Coupon (first-payment): ' . $c->post_title);
                if ($c->discount_amount > 0 && empty($c->first_payment_discount_amount)) { // Prevent duplicate runs.
                    $c->first_payment_discount_amount = $c->discount_amount;
                    $c->first_payment_discount_type   = $c->discount_type;
                    $c->discount_amount               = 0;
                    $c->discount_type                 = 'percent';
                    $c->store();
                }
            }
        }

        update_option('mepr_db_migration_011_ran', time());
    }

    /**
     * Migration 012: Resets usage data.
     */
    public function usage_reset_012()
    {
        delete_option('mepr_disable_senddata');
    }

    /**
     * Introducing an option for explicitly allowing coupons to be used on upgrades.
     * Since all existing coupons up to this point work for upgrades, we don't want to change the behavior for these coupons.
     * Therefore, we'll enable the new option for existing coupons so that they continue to work for upgrades.
     * Moving forward, users will need to enable the new option for any new coupon to work on upgrades.
     *
     * @since 1.7.3
     */
    public function existing_coupons_enable_use_on_upgrades_013()
    {
        if (!MeprFeatures::class_usable('MeprCoupon')) {
            self::defer_coupon_migration(__FUNCTION__);
            return;
        }

        MeprUtils::debug_log('Migrating Coupons to use on upgrades');

        // Check to see if this migration has already run.
        if (get_option('mepr_db_migration_013_ran')) {
            MeprUtils::debug_log('Migrating Coupons to use on upgrades already ran ... aborting migration 013');
            return;
        }

        // All the coupons.
        $coupons = get_posts(
            [
                'numberposts' => -1,
                'post_type'   => MeprCoupon::$cpt,
                'post_status' => ['publish', 'trash'],
            ]
        );

        if (empty($coupons) || is_wp_error($coupons)) {
            MeprUtils::debug_log('Migrating Coupons to use on upgrades failed ... aborting migration 013');
            return;
        }

        foreach ($coupons as $coupon) {
            $c = new MeprCoupon($coupon->ID);

            MeprUtils::debug_log('Migrating Coupon to use on upgrades: ' . $c->post_title);
            $c->use_on_upgrades = true;
            $c->store();
        }

        // Flag that this migration has run.
        update_option('mepr_db_migration_013_ran', time());
    }

    /**
     * Due to leap year bugs, yearly subscription transactions have an incorrect expires_at date. We'll add an extra day
     * to transactions between 01 Mar 2019 and 31 Dec 2019, and remove a day from transactions between 01 Mar 2020 and
     * 31 Dec 2020.
     */
    public function leap_year_extra_day_014()
    {
        global $wpdb;

        // For transactions between 01 Mar 2019 and 31 Dec 2019 that expire in 365 days, set them to expire in 366 days
        // to account for the leap day.
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "UPDATE %i
      SET expires_at = DATE_ADD(expires_at, INTERVAL 1 DAY)
      WHERE DATE(expires_at) = DATE(DATE_ADD(created_at, INTERVAL 365 DAY))
      AND created_at >= '2019-03-01 00:00:00'
      AND created_at <= '2019-12-31 23:59:59'
      AND expires_at != '0000-00-00 00:00:00'
      AND txn_type = 'payment'
      AND status = 'complete'
    ",
                $wpdb->mepr_transactions
            )
        );

        // For transactions between 01 Mar 2020 and 31 Dec 2020 that expire in 366 days, set them to expire in 365 days
        // since there is no leap day in the period.
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "UPDATE %i
      SET expires_at = DATE_SUB(expires_at, INTERVAL 1 DAY)
      WHERE DATE(expires_at) = DATE(DATE_ADD(created_at, INTERVAL 366 DAY))
      AND created_at >= '2020-03-01 00:00:00'
      AND created_at <= '2020-12-31 23:59:59'
      AND expires_at != '0000-00-00 00:00:00'
      AND txn_type = 'payment'
      AND status = 'complete'
    ",
                $wpdb->mepr_transactions
            )
        );
    }

    /**
     * In versions 1.11.5 and earlier, VAT reversals were stored as a negative tax amount, this migration moves this amount
     * to a new tax_reversal_amount column for both transactions and subscriptions.
     */
    public function move_vat_reversal_negative_tax_016()
    {
        global $wpdb;

        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "UPDATE %i
       SET amount = total,
           tax_reversal_amount = -tax_amount,
           tax_amount = 0
       WHERE tax_amount < 0 AND tax_class = 'vat'
    ",
                $wpdb->mepr_transactions
            )
        );

        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "UPDATE %i
       SET price = total,
           tax_reversal_amount = -tax_amount,
           tax_amount = 0
       WHERE tax_amount < 0 AND tax_class = 'vat'
    ",
                $wpdb->mepr_subscriptions
            )
        );

        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "UPDATE %i
       SET trial_amount = trial_total,
           trial_tax_reversal_amount = -trial_tax_amount,
           trial_tax_amount = 0
       WHERE trial_tax_amount < 0 AND tax_class = 'vat'
    ",
                $wpdb->mepr_subscriptions
            )
        );
    }

    /**
     * Migrates notification data from the mepr_notifications option to use
     * {@see \MemberPress\GroundLevel\InProductNotifications\Services\Store}.
     */
    public function migrate_notification_data_017()
    {
        $scheduled_event = 'mepr_admin_notifications_update';
        $ts              = wp_next_scheduled($scheduled_event);
        if ($ts) {
            wp_unschedule_event($ts, $scheduled_event);
        }

        /*
         * A build without the IPN package has no destination to migrate into.
         * The legacy cron above and the option below are still cleared, so an
         * upgrading site is left with neither a scheduled task nor an orphaned
         * option, which is the part of this migration that matters when the
         * inbox itself is gone.
         */
        if (class_exists('MeprNotifications')) {
            $option     = get_option('mepr_notifications', []);
            $to_migrate = array_merge(
                $option['events'] ?? [],
                $option['feed'] ?? []
            );
            $dismissed  = $option['dismissed'] ?? [];

            try {
                $store = $this->ipn_store->fetch();

                foreach ($to_migrate as $notification) {
                    if (empty($notification['id'])) {
                        continue;
                    }
                    (new MeprNotifications())->add($notification);
                    if (in_array($notification['id'], $dismissed, true)) {
                        continue;
                    }
                    $store->markRead($notification['id']);
                }
                $store->persist();
            } catch (Exception $e) {
                // Ignore failures during notification migration to avoid blocking other migrations.
            }
        }

        delete_option('mepr_notifications');
    }

    /**
     * Migrates the Square gateway class name for stored integrations.
     */
    public function migrate_square_gateway_class_name_018()
    {
        $mepr_options = MeprOptions::fetch();

        if (!isset($mepr_options->integrations) || !is_array($mepr_options->integrations)) {
            return;
        }

        $updated = false;

        foreach ($mepr_options->integrations as $id => $integration) {
            if (
                is_array($integration) &&
                isset($integration['gateway']) &&
                $integration['gateway'] === 'MeprSquareGateway' &&
                array_key_exists('production_connected', $integration)
            ) {
                $mepr_options->integrations[$id]['gateway'] = 'MeprSquarePaymentsGateway';
                $updated                                    = true;
            }
        }

        if ($updated) {
            $mepr_options->store(false);
        }
    }

    /**
     * Migrate the refunded_at column from events.
     */
    public function migrate_transactions_refunds_data_019()
    {
        // Check to see if this migration has already run.
        if (get_option('mepr_db_migration_019_ran')) {
            MeprUtils::debug_log('Migrating Transactions Refunds data already ran aborting migration');
            return;
        }

        $mepr_db = MeprDb::fetch();

        // Check if column already exists.
        if (!$mepr_db->column_exists($mepr_db->transactions, 'refunded_at')) {
            $mepr_db->add_column($mepr_db->transactions, 'refunded_at', 'datetime DEFAULT NULL', true);
        }

        MeprUtils::debug_log('Migrating Transactions Refunds data');

        // Migrate the refunded_at column from events.
        $this->migrate_refunded_at_from_events();

        update_option('mepr_db_migration_019_ran', time());
    }

    /**
     * Migrate refunded_at column from transaction-refunded events.
     */
    private function migrate_refunded_at_from_events()
    {
        $mepr_db = MeprDb::fetch();

        MeprUtils::debug_log('Starting to migrate refunded_at column from events');

        // Get all transaction-refunded events.
        $refund_events = MeprEvent::get_all_by_event('transaction-refunded', 'created_at ASC');

        if (empty($refund_events)) {
            MeprUtils::debug_log('No transaction-refunded events found');
            return;
        }

        $updated_count = 0;
        $error_count   = 0;

        foreach ($refund_events as $event) {
            // Skip if event doesn't have evt_id (transaction ID) or created_at date.
            if (empty($event->evt_id) || empty($event->created_at)) {
                MeprUtils::debug_log('Skipping event ID ' . $event->id . ' - no evt_id or created_at date');
                continue;
            }

            // Check if transaction exists.
            $transaction = new MeprTransaction($event->evt_id);
            if (empty($transaction->id) || $transaction->id <= 0) {
                MeprUtils::debug_log(
                    'Skipping event ID ' . $event->id . ' - transaction ' . $event->evt_id . ' not found'
                );
                continue;
            }

            // Skip if transaction is not refunded status.
            if ($transaction->status !== MeprTransaction::$refunded_str) {
                MeprUtils::debug_log(
                    'Skipping event ID ' . $event->id . ' - transaction ' . $event->evt_id . ' status is not refunded'
                );
                continue;
            }

            // Update the transaction with refunded_at date.
            $update_args = ['refunded_at' => $event->created_at];
            $result      = $mepr_db->update_record($mepr_db->transactions, $transaction->id, $update_args);

            if ($result !== false) {
                ++$updated_count;
            } else {
                ++$error_count;
                MeprUtils::debug_log(
                    'Failed to update transaction ' . $transaction->id . ' with refunded_at: ' . $event->created_at
                );
            }
        }

        MeprUtils::debug_log(
            "Completed migrating refunded_at column. Updated: {$updated_count}, Errors: {$error_count}"
        );
    }

    /**
     * Create proactive support tracking table.
     *
     * @return void
     */
    public function create_proactive_support_table_020()
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'mepr_proactive_support';
        $mepr_db    = MeprDb::fetch();

        if (get_option('mepr_db_migration_020_ran') && $mepr_db->table_exists($table_name)) {
            return;
        }

        $charset = $wpdb->get_charset_collate();

        $sql = "
            CREATE TABLE {$table_name} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                admin_email varchar(255) NOT NULL,
                trigger_type varchar(50) NOT NULL,
                email_sent_at datetime DEFAULT NULL,
                reply_received tinyint(1) DEFAULT 0,
                send_count smallint(5) unsigned NOT NULL DEFAULT 0,
                resolved_by bigint(20) unsigned DEFAULT NULL,
                resolved_at datetime DEFAULT NULL,
                status varchar(20) NOT NULL DEFAULT 'pending',
                created_at datetime NOT NULL,
                updated_at datetime DEFAULT NULL,
                meta longtext,
                PRIMARY KEY  (id),
                KEY trigger_type_user (trigger_type(32), user_id),
                KEY admin_trigger (admin_email(191), trigger_type(32), id),
                KEY status (status(20)),
                KEY status_created_at (status(20), created_at),
                KEY created_at (created_at)
            ) {$charset};
        ";

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        dbDelta($sql);

        if ($mepr_db->table_exists($table_name)) {
            update_option('mepr_db_migration_020_ran', time());
        }
    }

    /**
     * Migrate coupon use_on_upgrades boolean meta to use_on_upgrades_downgrades dropdown.
     *
     * This migration converts the old boolean `_mepr_coupons_use_on_upgrades` meta field
     * to the new dropdown `_mepr_coupons_use_on_upgrades_downgrades` field.
     *
     * Mapping:
     * - false => 'none' (coupon cannot be used on upgrades or downgrades)
     * - true => 'both' (coupon can be used on both upgrades and downgrades)
     *
     * Note: The old implementation (incorrectly?) applied the boolean to both upgrades
     * and downgrades, so true maps to 'both' to maintain backward compatibility.
     */
    public function migrate_coupon_use_on_upgrades_to_dropdown_021()
    {
        if (!MeprFeatures::class_usable('MeprCoupon')) {
            self::defer_coupon_migration(__FUNCTION__);
            return;
        }

        // Check to see if this migration has already run.
        if (get_option('mepr_db_migration_021_ran')) {
            MeprUtils::debug_log('Migrating coupon use_on_upgrades to dropdown already ran ... aborting migration 021');
            return;
        }

        MeprUtils::debug_log('Migrating coupon use_on_upgrades boolean to use_on_upgrades_downgrades dropdown');

        // Get all published coupons.
        $coupons = get_posts(
            [
                'numberposts' => -1,
                'post_type'   => MeprCoupon::$cpt,
                'post_status' => ['publish', 'trash'],
                'orderby'     => 'ID',
                'order'       => 'ASC',
            ]
        );

        if (empty($coupons) || is_wp_error($coupons)) {
            MeprUtils::debug_log('Migrating coupon use_on_upgrades to dropdown failed ... aborting migration 021');
            return;
        }

        $migrated_count = 0;
        $skipped_count  = 0;

        foreach ($coupons as $coupon) {
            // Skip if new meta exists.
            if (metadata_exists('post', $coupon->ID, MeprCoupon::$use_on_upgrades_downgrades_str)) {
                ++$skipped_count;
                continue;
            }

            // Check if coupon has the old meta key.
            $old_value = get_post_meta($coupon->ID, '_mepr_coupons_use_on_upgrades', true);

            /**
             * Map old boolean value to new dropdown value.
             * - If old meta doesn't exist (false) or is empty ('') → treat as empty → 'none'
             * - If old meta is truthy (true, '1', 1) → 'both'
             *
             * WordPress stores checkbox values as '1' for checked, '' for unchecked, or false if meta doesn't exist.
             */
            $new_value = $old_value ? 'both' : 'none';

            // To avoid race conditions creating an array of values, make sure the meta is unique.
            if (!add_post_meta($coupon->ID, MeprCoupon::$use_on_upgrades_downgrades_str, $new_value, true)) {
                ++$skipped_count;
                continue;
            }

            MeprUtils::debug_log("Migrated coupon ID {$coupon->ID} ({$coupon->post_title}): old value '{$old_value}' => new value '{$new_value}'");
            ++$migrated_count;
        }

        // Flag that this migration has run.
        update_option('mepr_db_migration_021_ran', time());

        MeprUtils::debug_log(
            "Completed migrating coupon use_on_upgrades to dropdown. Migrated: {$migrated_count}, Skipped: {$skipped_count}"
        );
    }

    /**
     * Migrate coupon start times from 00:00:01 to 00:00:00.
     *
     * This migration fixes a 1-second gap issue where coupons started at 00:00:01
     * but expired at 23:59:59, leaving the first second (00:00:00) uncovered.
     * By changing start times to 00:00:00, we ensure full coverage without gaps.
     */
    public function migrate_coupon_start_time_seconds_022()
    {
        if (!MeprFeatures::class_usable('MeprCoupon')) {
            self::defer_coupon_migration(__FUNCTION__);
            return;
        }

        // Check to see if this migration has already run.
        if (get_option('mepr_db_migration_022_ran')) {
            MeprUtils::debug_log('Migrating coupon start time seconds already ran ... aborting migration 022');
            return;
        }

        MeprUtils::debug_log('Migrating coupon start times from 00:00:01 to 00:00:00');

        // Get all published coupons.
        $coupons = get_posts(
            [
                'numberposts' => -1,
                'post_type'   => MeprCoupon::$cpt,
                'post_status' => ['publish', 'trash'], // Only published and trashed coupons.
                'orderby'     => 'ID',
                'order'       => 'ASC',
            ]
        );

        if (empty($coupons) || is_wp_error($coupons)) {
            MeprUtils::debug_log('Migrating coupon start time seconds failed ... aborting migration 022');
            return;
        }

        $migrated_count = 0;
        $skipped_count  = 0;

        foreach ($coupons as $coupon) {
            // Get the current starts_on timestamp.
            $starts_on = get_post_meta($coupon->ID, MeprCoupon::$starts_on_str, true);

            // Skip if no start time is set.
            if (empty($starts_on) || !is_numeric($starts_on)) {
                ++$skipped_count;
                continue;
            }

            // Get the seconds component of the timestamp.
            $seconds = (int) MeprUtils::get_date_from_ts($starts_on, 's');

            // Only migrate if seconds are 01 (the old default).
            if ($seconds !== 1) {
                ++$skipped_count;
                continue;
            }

            // Change seconds from 01 to 00 by subtracting 1 second.
            $new_starts_on = $starts_on - 1;

            // Update the meta.
            update_post_meta($coupon->ID, MeprCoupon::$starts_on_str, $new_starts_on);

            MeprUtils::debug_log(
                "Migrated coupon ID {$coupon->ID} ({$coupon->post_title}): start time seconds changed from 01 to 00"
            );

            ++$migrated_count;
        }

        // Flag that this migration has run.
        update_option('mepr_db_migration_022_ran', time());

        MeprUtils::debug_log(
            "Completed migrating coupon start time seconds. Migrated: {$migrated_count}, Skipped: {$skipped_count}"
        );
    }

    /**
     * Clean up orphaned crons from the old two-mechanism app fee system.
     * The unified mapper (mepr_drm_app_fee_mapper) replaces these.
     *
     * @return void
     */
    public function migrate_unified_app_fee_mapper_023()
    {
        MeprUtils::debug_log('Cleaning up orphaned app fee crons (migration 023)');

        wp_clear_scheduled_hook('mepr_process_application_fee', ['add']);
        wp_clear_scheduled_hook('mepr_process_application_fee', ['remove']);
        wp_clear_scheduled_hook('mepr_process_application_fee', ['adjust']);
        wp_clear_scheduled_hook('mepr_drm_app_fee_reversal', [false]);

        MeprUtils::debug_log('Completed cleaning up orphaned app fee crons (migration 023)');
    }

    /**
     * Migration 024: unschedule the dead DRM application-fee crons and clear residual options.
     *
     * The `MeprDrmAppFee` class and the DRM-fee helpers were deleted from the
     * plugin. On existing installs the `mepr_drm_app_fee_mapper` and
     * `mepr_drm_app_fee_revision` cron events may still be scheduled — their
     * handlers are gone, so the events would be silent no-ops in WP-cron after
     * upgrade. This migration unschedules both events, deletes the fee-enable
     * / fee-version options, and clears the cached fee transient so no stale
     * fee data lingers in the options table.
     *
     * The `mepr_drm_no_license` / `mepr_drm_invalid_license` options are NOT
     * touched: they are live DRM site-locking state, separate from the fee
     * plumbing.
     *
     * @return void
     */
    public function migrate_drm_fee_cleanup_024()
    {
        MeprUtils::debug_log('Cleaning up DRM app fee plumbing (migration 024).');

        wp_clear_scheduled_hook('mepr_drm_app_fee_mapper', [false]);
        wp_clear_scheduled_hook('mepr_drm_app_fee_revision', [false]);

        delete_option('mepr_drm_app_fee_enabled');
        delete_option('mepr_drm_application_fee_version');
        // The misspelling 'dimissed' is intentional — it matches the historical option name.
        delete_option('mepr_drm_app_fee_notice_dimissed');
        delete_transient('mepr_drm_app_fee');

        MeprUtils::debug_log('Completed cleaning up DRM app fee plumbing (migration 024).');
    }

    /**
     * Clean up duplicate / corrupted _mepr_coupons_use_on_upgrades_downgrades rows
     * produced by the migration 021 TOCTOU race and amplified by the
     * MeprCptModel::load_meta + store_meta cycle. Reads only LENGTH/LIKE on
     * meta_value so megabyte-sized bloated values never hydrate into PHP.
     *
     * @return void
     */
    public function cleanup_bloated_use_on_upgrades_downgrades_025()
    {
        if (!MeprFeatures::class_usable('MeprCoupon')) {
            self::defer_coupon_migration(__FUNCTION__);
            return;
        }

        global $wpdb;
        $meta_key = MeprCoupon::$use_on_upgrades_downgrades_str;

        MeprUtils::debug_log('Cleaning up bloated use_on_upgrades_downgrades postmeta (migration 025)');

        // Find affected post_ids — multiple rows for this key, OR any row whose value
        // isn't one of the four allowed scalars. Catches every corrupted shape
        // (serialized arrays of any size, empty values, junk) without selecting
        // meta_value (which can be megabytes).
        $post_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id
             FROM %i
             WHERE meta_key = %s
             GROUP BY post_id
             HAVING COUNT(*) > 1
                 OR SUM(meta_value NOT IN ('none','upgrades','downgrades','both')) > 0",
            $wpdb->postmeta,
            $meta_key
        ));

        if (empty($post_ids)) {
            MeprUtils::debug_log('No bloated use_on_upgrades_downgrades rows found (migration 025)');
            return;
        }

        $cleaned = 0;
        foreach ($post_ids as $post_id) {
            $post_id = (int) $post_id;

            // Recover the original intent without hydrating the bloated tree
            // into PHP memory. The aggregate runs entirely in MySQL — even on
            // a 6 MB meta_value, the LIKE substring search never crosses into
            // PHP. We check both literal scalars (the unamplified race state
            // — two raw 'both'/'none' rows that never got compounded) and the
            // serialized-leaf form `s:4:"both"` / `s:4:"none"` (the bloated
            // tree). 'both' wins over 'none' when both are present, matching
            // the more permissive of the original migration's two outputs.
            // Fall back to 'none' (the model default) only if neither shape
            // is detectable.
            $inferred = $wpdb->get_var($wpdb->prepare(
                "SELECT CASE
                    WHEN SUM(meta_value = 'both' OR meta_value LIKE %s) > 0 THEN 'both'
                    WHEN SUM(meta_value = 'none' OR meta_value LIKE %s) > 0 THEN 'none'
                    ELSE 'none'
                 END
                 FROM %i
                 WHERE post_id = %d AND meta_key = %s",
                '%s:4:"both"%',
                '%s:4:"none"%',
                $wpdb->postmeta,
                $post_id,
                $meta_key
            ));

            $inferred = $inferred ?: 'none';

            // Collapse duplicate rows in two atomic statements so concurrent
            // runners converge on the same single-row end state. The naive
            // approach (delete-all + add_post_meta with unique=true) reopens
            // the same TOCTOU shape that migration 021's race used: two
            // cleanup runners DELETE the rows, both SELECT zero matches,
            // both INSERT — and we'd end up creating duplicates while
            // cleaning duplicates.
            //
            // Step 1: rewrite every matching row's value to the canonical
            // scalar. Concurrent runners both compute the same canonical
            // (the inference aggregate is deterministic) and both UPDATE
            // idempotently. After this step every row holds 4–9 bytes —
            // the megabyte payload is gone whether or not step 2 runs.
            $wpdb->query($wpdb->prepare(
                'UPDATE %i
                 SET meta_value = %s
                 WHERE post_id = %d AND meta_key = %s',
                $wpdb->postmeta,
                $inferred,
                $post_id,
                $meta_key
            ));

            // Step 2: keep only the lowest meta_id row (the original,
            // pre-race row) and delete the rest. meta_id is AUTO_INCREMENT
            // so MIN() is monotonic — two concurrent runners pick the same
            // survivor. The subquery is wrapped in a derived table because
            // MySQL forbids referencing the target table directly in a
            // DELETE subquery.
            $wpdb->query($wpdb->prepare(
                'DELETE FROM %i
                 WHERE post_id = %d AND meta_key = %s
                 AND meta_id > (
                     SELECT min_id FROM (
                         SELECT MIN(meta_id) AS min_id
                         FROM %i
                         WHERE post_id = %d AND meta_key = %s
                     ) AS t
                 )',
                $wpdb->postmeta,
                $post_id,
                $meta_key,
                $wpdb->postmeta,
                $post_id,
                $meta_key
            ));

            wp_cache_delete($post_id, 'post_meta');
            ++$cleaned;
        }

        // Flush the latent bloated cache (admin dropdown / migration 010 path).
        delete_transient('mepr_all_models_for_class_meprcoupon');

        MeprUtils::debug_log("Completed migration 025. Cleaned coupons: {$cleaned}");
    }

    /**
     * Flushes the plugin update transient so a stale "update available" entry
     * written by the pre-1.12.16 updater is discarded.
     */
    public function flush_stale_update_plugins_transient_026(): void
    {
        delete_site_transient('update_plugins');
    }

    /**
     * Clears the one-time member data population cron, its progress
     * transient, and any queued MeprUpdateMemberDataJob rows. The recurring
     * MeprMemberDataSyncJob keeps the members table populated and re-synced,
     * so none of them are processed anymore.
     *
     * Also drops the member data heartbeat event, which carries a next-run
     * timestamp from whatever interval it was scheduled under. Controllers load
     * before the upgrade runs, so the event is already scheduled by the time
     * this clears it and MeprMembersCtrl::load_hooks() schedules a fresh one on
     * the next request, on the current interval.
     */
    public function cleanup_member_data_updater_jobs_027(): void
    {
        global $wpdb;

        wp_clear_scheduled_hook('mepr_migrate_members_table_015');
        wp_clear_scheduled_hook('mepr_member_data_updater_worker');
        delete_transient('mepr_members_migrate_start');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE class = %s', $wpdb->mepr_jobs, 'MeprUpdateMemberDataJob'));
    }

    /**
     * Converts cart $0 free-trial payments into subscription confirmations.
     *
     * Cart checkout stored a free trial as a complete payment, so txn_count
     * counted it and a limited subscription cancelled one cycle early. New
     * checkouts already write a confirmation; this fixes the rows written before.
     *
     * Only core cart rows (_mepr_cart_origin) are matched. Funnels also writes
     * flow_type=cart, and an auto-completed offline upsell keeps the same $0
     * payment shape. Raw SQL so no store() hooks fire. expires_at is kept: moving
     * it to the trial end would cut short access members already have.
     *
     * Each row gets _mepr_cart_free_trial_migrated before its update, so no
     * converted row is left without it. The meta is never written twice.
     *
     * A failed query throws so MeprDb::upgrade() leaves mepr_db_version unstamped and the
     * next request retries. The audit insert skips ids it already wrote, and the select only
     * returns unconverted rows, so a retry resumes rather than duplicating work.
     *
     * @param integer $batch_size Rows per batch.
     *
     * @throws MeprDbMigrationException When a database query fails.
     */
    public function convert_cart_free_trial_payments_028($batch_size = 1000)
    {
        global $wpdb;

        $batch_size = max(1, (int) $batch_size);
        $audit_key  = '_mepr_cart_free_trial_migrated';
        $last_id    = 0;
        $converted  = 0;

        MeprUtils::debug_log('Converting cart free-trial payments to confirmations (migration 028)');

        do {
            // Stricter than is_free_trial_line(), which reads amount alone: a one-way rewrite of
            // historical rows also requires total <= 0, so a row carrying tax is never converted.
            // No current path writes amount 0 with a total above it — tax on 0 is 0, and prorated
            // trials are excluded — so the extra condition only guards rows this code never saw.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $ids = $wpdb->get_col($wpdb->prepare(
                'SELECT t.id
                 FROM %i t
                 INNER JOIN %i s ON s.id = t.subscription_id
                 WHERE t.id > %d
                   AND t.flow_type = %s
                   AND t.txn_type = %s
                   AND t.status = %s
                   AND t.subscription_id > 0
                   AND t.amount <= 0
                   AND t.total <= 0
                   AND s.trial = 1
                   AND s.prorated_trial = 0
                   AND s.trial_days > 0
                   AND s.trial_amount <= 0
                   AND EXISTS (
                       SELECT 1
                       FROM %i m
                       WHERE m.transaction_id = t.id
                         AND m.meta_key = %s
                         AND m.meta_value = %s
                   )
                 ORDER BY t.id ASC
                 LIMIT %d',
                $wpdb->mepr_transactions,
                $wpdb->mepr_subscriptions,
                $last_id,
                MeprTransaction::$flow_type_cart_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$complete_str,
                $wpdb->mepr_transaction_meta,
                '_mepr_cart_origin',
                '1',
                $batch_size
            ));

            // A failed get_col() returns an empty array, so the error is the only signal.
            if ('' !== $wpdb->last_error) {
                throw new MeprDbMigrationException(sprintf(
                    // Translators: %s: the database error message.
                    esc_html__('The cart free-trial conversion failed to read payments: %s', 'memberpress'),
                    esc_html($wpdb->last_error)
                ));
            }

            if (empty($ids)) {
                break;
            }

            $ids     = array_map('intval', $ids);
            $last_id = max($ids);

            // The IN list is built from int-cast %d placeholders; prepare() gets one merged array.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off migration writes to the custom tables.
            $inserted = $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (transaction_id, meta_key, meta_value)
                 SELECT t.id, %s, %s
                 FROM %i t
                 WHERE t.id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')
                   AND NOT EXISTS (
                       SELECT 1
                       FROM %i existing
                       WHERE existing.transaction_id = t.id
                         AND existing.meta_key = %s
                   )',
                array_merge(
                    [$wpdb->mepr_transaction_meta, $audit_key, '1', $wpdb->mepr_transactions],
                    $ids,
                    [$wpdb->mepr_transaction_meta, $audit_key]
                )
            ));

            if (false === $inserted) {
                throw new MeprDbMigrationException(sprintf(
                    // Translators: %s: the database error message.
                    esc_html__('The cart free-trial conversion failed to record audit meta: %s', 'memberpress'),
                    esc_html($wpdb->last_error)
                ));
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off migration writes to the custom tables.
            $updated = $wpdb->query($wpdb->prepare(
                'UPDATE %i
                 SET txn_type = %s,
                     status = %s
                 WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')
                   AND txn_type = %s
                   AND status = %s',
                array_merge(
                    [
                        $wpdb->mepr_transactions,
                        MeprTransaction::$subscription_confirmation_str,
                        MeprTransaction::$confirmed_str,
                    ],
                    $ids,
                    [MeprTransaction::$payment_str, MeprTransaction::$complete_str]
                )
            ));

            if (false === $updated) {
                throw new MeprDbMigrationException(sprintf(
                    // Translators: %s: the database error message.
                    esc_html__('The cart free-trial conversion failed to convert payments: %s', 'memberpress'),
                    esc_html($wpdb->last_error)
                ));
            }

            // A row refunded or changed after the SELECT no longer matches the UPDATE.
            if ($updated !== count($ids)) {
                MeprUtils::debug_log(sprintf(
                    'Migration 028 converted %d of %d selected payments; the rest changed after selection',
                    $updated,
                    count($ids)
                ));
            }

            $converted += $updated;
        } while (count($ids) === $batch_size);

        MeprUtils::debug_log("Completed migration 028. Converted cart free-trial payments: {$converted}");
    }

    /**
     * Dates refunded transactions that have a refund event but no refund date.
     *
     * Each one takes the time of its first transaction-refunded event, the moment the
     * refund was recorded. A refund date already set is never replaced, so a rerun only
     * dates what is still missing.
     *
     * Rows are selected in batches by id and updated by primary key, so each UPDATE
     * locks only its own batch.
     *
     * A failed query throws so MeprDb::upgrade() leaves mepr_db_version unstamped and
     * the next request retries.
     *
     * @param integer $batch_size Rows per batch.
     *
     * @throws MeprDbMigrationException When a database query fails.
     */
    public function backfill_refund_dates_from_events_029(int $batch_size = 1000): void
    {
        global $wpdb;

        $batch_size = max(1, $batch_size);
        $zero_date  = '0000-00-00 00:00:00';
        $last_id    = 0;
        $dated      = 0;

        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off migration reads the custom tables.
            $ids = $wpdb->get_col($wpdb->prepare(
                'SELECT t.id
                 FROM %i t
                 WHERE t.id > %d
                   AND t.status = %s
                   AND (t.refunded_at IS NULL OR t.refunded_at = %s)
                   AND EXISTS (
                       SELECT 1
                       FROM %i e
                       WHERE e.evt_id = t.id
                         AND e.event = %s
                         AND e.evt_id_type = %s
                   )
                 ORDER BY t.id ASC
                 LIMIT %d',
                $wpdb->mepr_transactions,
                $last_id,
                MeprTransaction::$refunded_str,
                $zero_date,
                $wpdb->mepr_events,
                'transaction-refunded',
                MeprEvent::$transactions_str,
                $batch_size
            ));

            // A failed get_col() returns an empty array, so the error is the only signal.
            if ('' !== $wpdb->last_error) {
                throw new MeprDbMigrationException(
                    // Translators: %s: the database error message.
                    sprintf(__('The refund date backfill could not read refunds: %s', 'memberpress'), $wpdb->last_error) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where the upgrade error is shown.
                );
            }

            if (empty($ids)) {
                break;
            }

            $ids     = array_map('intval', $ids);
            $last_id = max($ids);

            // The IN list is built from int-cast %d placeholders; prepare() gets one merged array.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off migration writes to the custom tables.
            $updated = $wpdb->query($wpdb->prepare(
                'UPDATE %i
                 SET refunded_at = COALESCE(
                     (
                         SELECT MIN(e.created_at)
                         FROM %i e
                         WHERE e.evt_id = %i.id
                           AND e.event = %s
                           AND e.evt_id_type = %s
                     ),
                     refunded_at
                 )
                 WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')
                   AND status = %s
                   AND (refunded_at IS NULL OR refunded_at = %s)',
                array_merge(
                    [
                        $wpdb->mepr_transactions,
                        $wpdb->mepr_events,
                        $wpdb->mepr_transactions,
                        'transaction-refunded',
                        MeprEvent::$transactions_str,
                    ],
                    $ids,
                    [MeprTransaction::$refunded_str, $zero_date]
                )
            ));

            if (false === $updated) {
                throw new MeprDbMigrationException(
                    // Translators: %s: the database error message.
                    sprintf(__('The refund date backfill could not date refunds: %s', 'memberpress'), $wpdb->last_error) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where the upgrade error is shown.
                );
            }

            $dated += $updated;
        } while (count($ids) === $batch_size);

        MeprUtils::debug_log("Completed migration 029. Dated refunded transactions: $dated");
    }

    /**
     * Deletes the PayPal Connect and Authorize.net debug logs from the content directory, where
     * they could be read over the web.
     */
    public function purge_gateway_debug_logs_030(): void
    {
        $paths = [WP_CONTENT_DIR . '/paypal-connect.log', WP_CONTENT_DIR . '/authorize-net.log'];

        foreach ($paths as $path) {
            wp_delete_file($path);
        }

        $remaining = [];
        foreach ($paths as $path) {
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {
                $remaining[] = basename($path);
            }
        }

        if ($remaining) {
            update_option('mepr_gateway_log_purge_warning', $remaining, false);
        } else {
            delete_option('mepr_gateway_log_purge_warning');
        }
    }
}
