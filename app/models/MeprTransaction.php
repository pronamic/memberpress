<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

use MemberPress\GroundLevel\Support\Time;

#[AllowDynamicProperties]
class MeprTransaction extends MeprBaseMetaModel implements MeprProductInterface, MeprTransactionInterface
{
    /**
     * INSTANCE VARIABLES & METHODS
     **/
    /**
     * Constructor for the MeprTransaction class.
     *
     * @param object|null $obj The object to initialize the transaction with.
     */
    public function __construct($obj = null)
    {
        parent::__construct($obj);
        $this->initialize(
            [
                'id'                    => 0,
                'amount'                => 0.00,
                'total'                 => 0.00,
                'tax_amount'            => 0.00,
                'tax_reversal_amount'   => 0.00,
                'tax_rate'              => 0.00,
                'tax_desc'              => '',
                'tax_class'             => 'standard',
                'user_id'               => null,
                'product_id'            => null,
                'coupon_id'             => 0,
                'trans_num'             => MeprTransaction::generate_trans_num(),
                'status'                => self::$pending_str,
                'txn_type'              => self::$payment_str,
                'gateway'               => 'manual',
                'prorated'              => null,
                'created_at'            => null,
                'expires_at'            => null, // 0 = lifetime, null = default expiration for membership
                'subscription_id'       => 0,
                'corporate_account_id'  => 0,
                'parent_transaction_id' => 0,
                'order_id'              => 0,
                'refunded_at'           => null, // Date when transaction was refunded.
                'currency'              => '',
                'amount_primary'        => 0.00,
                'product_type'          => MeprProduct::TYPE_MEMBERSHIP,
                'flow_type'             => self::$flow_type_legacy_str,
            ],
            $obj
        );
    }

    // Transaction Types.
    /**
     * Payment transaction type.
     *
     * @var string
     */
    public static $payment_str = 'payment';
    /**
     * Subscription confirmation transaction type.
     *
     * @var string
     */
    public static $subscription_confirmation_str = 'subscription_confirmation';
    /**
     * Sub-account transaction type.
     *
     * @var string
     */
    public static $sub_account_str = 'sub_account';
    /**
     * WooCommerce transaction type.
     *
     * @var string
     */
    public static $woo_txn_str = 'wc_transaction';
    /**
     * Fallback transaction type.
     *
     * @var string
     */
    public static $fallback_str = 'fallback';

    // Flow types.
    /**
     * Cart checkout flow type.
     *
     * @var string
     */
    public static $flow_type_cart_str = 'cart';
    /**
     * Legacy signup flow type.
     *
     * @var string
     */
    public static $flow_type_legacy_str = 'legacy';

    /**
     * Returns a human-readable label for a transaction type.
     *
     * @param  string $txn_type One of the txn_type string constants.
     * @return string
     */
    public static function get_txn_type_label(string $txn_type): string
    {
        $labels = [
            self::$payment_str                   => __('One-time Payment', 'memberpress'),
            self::$subscription_confirmation_str => __('Subscription', 'memberpress'),
            self::$sub_account_str               => __('Sub-account', 'memberpress'),
            self::$woo_txn_str                   => __('WooCommerce', 'memberpress'),
            self::$fallback_str                  => __('Fallback', 'memberpress'),
        ];

        return $labels[$txn_type] ?? ucwords(str_replace('_', ' ', $txn_type));
    }

    // Statuses.
    /**
     * Pending transaction status.
     *
     * @var string
     */
    public static $pending_str = 'pending';
    /**
     * Failed transaction status.
     *
     * @var string
     */
    public static $failed_str = 'failed';
    /**
     * Complete transaction status.
     *
     * @var string
     */
    public static $complete_str = 'complete';
    /**
     * Confirmed transaction status.
     *
     * @var string
     */
    public static $confirmed_str = 'confirmed';
    /**
     * Refunded transaction status.
     *
     * @var string
     */
    public static $refunded_str = 'refunded';

    /**
     * Cancelled transaction status.
     *
     * @var string
     */
    public static $cancelled_str = 'cancelled';

    // Static Gateways.
    /**
     * Free gateway identifier.
     *
     * @var string
     */
    public static $free_gateway_str = 'free';
    /**
     * Manual gateway identifier.
     *
     * @var string
     */
    public static $manual_gateway_str = 'manual';
    /**
     * Fallback gateway identifier.
     *
     * @var string
     */
    public static $fallback_gateway_str = 'fallback';

    /**
     * Validate the transaction properties.
     *
     * @return void
     */
    public function validate()
    {
        $mepr_options = MeprOptions::fetch();

        $statuses = [
            self::$pending_str,
            self::$failed_str,
            self::$complete_str,
            self::$confirmed_str,
            self::$refunded_str,
            self::$cancelled_str,
        ];

        $gateways = array_merge(
            array_keys($mepr_options->integrations),
            [self::$free_gateway_str,self::$manual_gateway_str]
        );

        $this->validate_is_currency($this->amount, 0.00, null, 'amount');
        $this->validate_is_numeric($this->user_id, 1, null, 'user_id');
        $this->validate_is_numeric($this->product_id, 1, null, 'product_id');
        $this->validate_is_numeric($this->coupon_id, 0, null, 'coupon_id');
        $this->validate_not_empty($this->trans_num, 'trans_num');
        $this->validate_is_in_array($this->status, $statuses, 'status');
        $this->validate_is_in_array($this->gateway, $gateways, 'gateway');
        $this->validate_is_numeric($this->subscription_id, 0, null, 'subscription_id');
    }

    /**
     * Resolve the currency this row should carry.
     *
     * A stamped row wins, so a caller that knows the charged currency keeps it. Otherwise
     * the subscription's, which is what recurring charges are billed in, then its first
     * transaction's, then the site's primary.
     *
     * Resolution belongs to create(), not update(): the unstamped branch reads the
     * subscription, which is one query per payment event here but would be one per write
     * on the update path.
     *
     * Not checked against the enabled currencies: that list governs what a buyer may pick
     * at checkout, not what already-charged money is denominated in. A subscription still
     * bills its own currency after the code is disabled, so overriding it here would label
     * the row with a currency the amount is not in.
     *
     * @return string The ISO 4217 currency code.
     */
    public function resolve_currency(): string
    {
        if (!empty($this->currency)) {
            return strtoupper($this->currency);
        }

        if ((int) $this->subscription_id > 0) {
            $sub = new MeprSubscription($this->subscription_id);

            if (!empty($sub->currency)) {
                return strtoupper($sub->currency);
            }

            $first_txn = $sub->first_txn();

            if ($first_txn instanceof MeprTransaction && !empty($first_txn->currency)) {
                return strtoupper($first_txn->currency);
            }
        }

        return MeprCurrencyService::get_primary_currency();
    }

    /**
     * Set amount_primary from amount, converting when the row is not in the primary currency.
     *
     * Zeroed when the rate table cannot answer the pair. convert() returns the amount
     * unconverted in that case, and a foreign figure stored here reads as an authoritative
     * primary-currency total; at 0 the MeprReports fallback covers the row and it stays
     * repairable. Zeroed rather than left alone so a recompute on an existing row cannot
     * keep a figure that no longer matches its amount or currency.
     *
     * @return void
     */
    public function set_amount_primary(): void
    {
        $primary  = MeprCurrencyService::get_primary_currency();
        $currency = strtoupper((string) $this->currency);

        if ($currency === $primary) {
            $this->amount_primary = (float) $this->amount;
            return;
        }

        // The same three conditions convert() treats as unconvertible.
        $rates = MeprExchangeRateService::get_rates();

        if (!isset($rates[$currency], $rates[$primary]) || (float) $rates[$currency] <= 0) {
            $this->amount_primary = 0.00;

            MeprUtils::debug_log(
                sprintf('No %1$s to %2$s rate: amount_primary left unset on transaction %3$d.', $currency, $primary, (int) $this->id)
            );

            return;
        }

        $this->amount_primary = round(
            MeprExchangeRateService::convert((float) $this->amount, $currency, $primary),
            2
        );
    }

    /**
     * STATIC CRUD METHODS
     **/
    /**
     * Create a new transaction record in the database.
     *
     * An amount_primary of 0.0 is treated as unset and filled from amount. A non-zero
     * precomputed figure is kept.
     *
     * @param MeprTransaction $txn The transaction object to create.
     *
     * @return integer The ID of the created transaction.
     */
    public static function create($txn)
    {
        $mepr_db = new MeprDb();

        if (is_null($txn->created_at) || empty($txn->created_at)) {
            $txn->created_at = MeprUtils::ts_to_mysql_date(Time::now());
        }

        if (is_null($txn->expires_at)) {
            if ($txn->subscription_id > 0) {
                $obj = new MeprSubscription($txn->subscription_id);
            } else {
                $obj = new MeprProduct($txn->product_id);
            }

            $expires_at_ts = $obj->get_expires_at(strtotime($txn->created_at));

            if (is_null($expires_at_ts) || empty($expires_at_ts)) {
                $txn->expires_at = MeprUtils::db_lifetime();
            } else {
                $txn->expires_at = MeprUtils::ts_to_mysql_date($expires_at_ts, 'Y-m-d 23:59:59');
            }
        }

        if (is_null($txn->prorated)) {
            $prd           = new MeprProduct($txn->product_id);
            $txn->prorated = ( $prd->is_one_time_payment() && $prd->is_prorated() );
        }

        $txn->currency = $txn->resolve_currency();

        // 0.0 is the model default ("not yet set"), so a caller that already computed
        // a non-zero figure keeps it. Compared against === 0.0 rather than <= 0, which
        // would restamp a precomputed negative.
        if ((float) $txn->amount_primary === 0.0) {
            $txn->set_amount_primary();
        }

        $args = (array)$txn->get_values();
        // Let the DB default these to 0000-00-00 00:00:00.
        if (empty($txn->expires_at)) {
            unset($args['expires_at']);
        }

        return MeprHooks::apply_filters('mepr_create_transaction', $mepr_db->create_record($mepr_db->transactions, $args, false), $args, $txn->user_id);
    }

    /**
     * Update an existing transaction record in the database.
     *
     * @param MeprTransaction $txn The transaction object to update.
     *
     * @return integer The ID of the updated transaction.
     */
    public static function update($txn)
    {
        $mepr_db = new MeprDb();
        $args    = (array)$txn->get_values();

        return MeprHooks::apply_filters('mepr_update_transaction', $mepr_db->update_record($mepr_db->transactions, $txn->id, $args), $args, $txn->user_id);
    }

    /**
     * Update specific fields of a transaction record in the database.
     *
     * @param integer $id   The ID of the transaction to update.
     * @param array   $args The fields to update.
     *
     * @return void
     */
    public static function update_partial($id, $args)
    {
        $mepr_db = new MeprDb();
        $mepr_db->update_record($mepr_db->transactions, $id, $args);
    }

    /**
     * Delete the transaction record from the database.
     *
     * @return boolean True on success, false on failure.
     */
    public function destroy()
    {
        $mepr_db = new MeprDb();
        $user    = $this->user();
        $id      = $this->id;
        $args    = compact('id');

        MeprHooks::do_action('mepr_txn_destroy', $this);
        MeprHooks::do_action('mepr_pre_delete_transaction', $this);
        $result = MeprHooks::apply_filters('mepr_delete_transaction', $mepr_db->delete_records($mepr_db->transactions, $args), $args);
        MeprHooks::do_action('mepr_post_delete_transaction', $id, $user, $result, $this);

        if ($user && $user->ID > 0) {
            $user->update_member_data();
        }

        return $result;
    }

    /*
     * Deletes all transactions associated with a specific user ID.
     * Currently disabled/unused.
     *
        public function delete_by_user_id($user_id)
        {
            $mepr_db = new MeprDb();
            $args = compact('user_id');
            return MeprHooks::apply_filters('mepr_delete_transaction', $mepr_db->delete_records($mepr_db->transactions, $args), $args);
        }
     */

    /**
     * Retrieves a transaction by its ID.
     *
     * @param  integer $id          The transaction ID.
     * @param  string  $return_type The type of object to return.
     * @return stdClass The transaction object.
     */
    public static function get_one($id, $return_type = OBJECT)
    {
        $mepr_db = new MeprDb();
        $args    = compact('id');

        return $mepr_db->get_one_record($mepr_db->transactions, $args, $return_type);
    }

    /**
     * Retrieves a transaction by its transaction number.
     *
     * @param  string $trans_num   The transaction number.
     * @param  string $return_type The type of object to return.
     * @return stdClass The transaction object.
     */
    public static function get_one_by_trans_num($trans_num, $return_type = OBJECT)
    {
        $mepr_db = new MeprDb();
        $args    = compact('trans_num');

        return $mepr_db->get_one_record($mepr_db->transactions, $args, $return_type);
    }

    /**
     * Get a transaction instance by transaction number.
     *
     * @param  string $trans_num The transaction number.
     * @return MeprTransaction|false The transaction instance or false if not found.
     */
    public static function get_instance_by_trans_num(string $trans_num)
    {
        $txn = new MeprTransaction(self::get_one_by_trans_num($trans_num, ARRAY_A));

        if ($txn->id > 0) {
            return $txn;
        }

        return false;
    }

    /**
     * Retrieve a transaction by its subscription ID.
     *
     * @param integer $subscription_id The subscription ID.
     *
     * @return stdClass|false The transaction object or false if not found.
     */
    public static function get_one_by_subscription_id($subscription_id)
    {
        if (is_null($subscription_id) || empty($subscription_id) || !$subscription_id) {
            return false;
        }

        $mepr_db = new MeprDb();
        $args    = compact('subscription_id');
        return $mepr_db->get_one_record($mepr_db->transactions, $args);
    }

    /**
     * Retrieve all transactions by their subscription ID.
     *
     * @param integer $subscription_id The subscription ID.
     *
     * @return array|false An array of transaction objects or false if none found.
     */
    public static function get_all_by_subscription_id($subscription_id)
    {
        if (is_null($subscription_id) || empty($subscription_id) || !$subscription_id) {
            return false;
        }

        $mepr_db = new MeprDb();
        $args    = compact('subscription_id');

        return $mepr_db->get_records($mepr_db->transactions, $args);
    }

    /**
     * Get all transactions with the given order ID
     *
     * An order is created with one gateway and every row in it is prepared
     * with that gateway id, so an order's rows never belong to another
     * gateway and the order id alone scopes them. Free items record under
     * the reserved free gateway, and this read gathers them with the
     * order's paying rows.
     *
     * @param  integer      $order_id       The order ID.
     * @param  integer|null $exclude_txn_id Optionally exclude this transaction ID.
     * @return MeprTransaction[]
     */
    public static function get_all_by_order_id($order_id, $exclude_txn_id = null)
    {
        global $wpdb;

        $transactions = [];

        if (empty($order_id)) {
            return $transactions;
        }

        // Transaction IDs start at 1, so excluding ID 0 excludes nothing.
        $exclude_txn_id = is_numeric($exclude_txn_id) ? (int) $exclude_txn_id : 0;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $results = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE order_id = %d AND id <> %d',
                $wpdb->mepr_transactions,
                $order_id,
                $exclude_txn_id
            )
        );

        foreach ($results as $txn_id) {
            $txn = new MeprTransaction($txn_id);

            if ($txn->id > 0) {
                $transactions[] = $txn;
            }
        }

        return $transactions;
    }

    /**
     * Drop a confirmation when this list also has a non-confirmation row for that subscription.
     *
     * A free trial's only row is a confirmation and stays. A confirmation next to
     * any other row for the same subscription is the duplicate — the sibling only
     * has to be a non-confirmation, so a pending or failed line counts too.
     *
     * @param  MeprTransaction[]|array $transactions Transactions to filter.
     * @return MeprTransaction[]
     */
    public static function exclude_subscription_confirmations($transactions)
    {
        $transactions = array_values((array) $transactions);
        $paid_sub_ids = [];

        foreach ($transactions as $txn) {
            if (
                $txn instanceof self
                && $txn->txn_type !== self::$subscription_confirmation_str
                && (int) $txn->subscription_id > 0
            ) {
                $paid_sub_ids[(int) $txn->subscription_id] = true;
            }
        }

        return array_values(array_filter(
            $transactions,
            function ($t) use ($paid_sub_ids) {
                if (!($t instanceof self) || $t->txn_type !== self::$subscription_confirmation_str) {
                    return true;
                }

                return !isset($paid_sub_ids[(int) $t->subscription_id]);
            }
        ));
    }

    /**
     * Order transactions for customer/admin line-item display.
     *
     * A confirmation is omitted when a payment row for the same subscription is present.
     *
     * @param  integer      $order_id       The order ID.
     * @param  integer|null $exclude_txn_id Optionally exclude this transaction ID.
     * @return MeprTransaction[]
     */
    public static function get_all_by_order_id_for_display($order_id, $exclude_txn_id = null)
    {
        return self::exclude_subscription_confirmations(
            self::get_all_by_order_id($order_id, $exclude_txn_id)
        );
    }

    /**
     * Get all transactions with the given order ID and gateway
     *
     * An order's free items record under the free gateway, so they are
     * gathered alongside the paying gateway's rows; a read scoped to the
     * paying gateway alone would drop them and the items would vanish
     * from the surfaces that render an order.
     *
     * @deprecated Use {@see self::get_all_by_order_id()} instead. An order
     *             carries a single gateway, so the order id alone scopes its
     *             rows; passing a row's own gateway narrows the read to that
     *             row's kind, and a free primary then hides the order's paid
     *             items.
     *
     * @param  integer      $order_id       The order ID.
     * @param  string       $gateway        The gateway ID.
     * @param  integer|null $exclude_txn_id Optionally exclude this transaction ID.
     * @return MeprTransaction[]
     */
    public static function get_all_by_order_id_and_gateway($order_id, $gateway, $exclude_txn_id = null)
    {
        global $wpdb;

        $transactions = [];

        if (empty($order_id)) {
            return $transactions;
        }

        // Transaction IDs start at 1, so excluding ID 0 excludes nothing.
        $exclude_txn_id = is_numeric($exclude_txn_id) ? (int) $exclude_txn_id : 0;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $results = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE order_id = %d AND gateway IN (%s, %s) AND id <> %d',
                $wpdb->mepr_transactions,
                $order_id,
                $gateway,
                self::$free_gateway_str,
                $exclude_txn_id
            )
        );

        foreach ($results as $txn_id) {
            $txn = new MeprTransaction($txn_id);

            if ($txn->id > 0) {
                $transactions[] = $txn;
            }
        }

        return $transactions;
    }

    /**
     * Retrieve the first transaction of a subscription.
     *
     * @param integer $subscription_id The subscription ID.
     *
     * @return stdClass|false The first transaction object or false if not found.
     */
    public static function get_first_subscr_transaction($subscription_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE subscription_id=%s ORDER BY created_at LIMIT 1',
                $wpdb->mepr_transactions,
                $subscription_id
            )
        );
    }

    /**
     * Get the total count of transactions.
     *
     * @return integer The total count of transactions.
     */
    public static function get_count()
    {
        $mepr_db = new MeprDb();
        return $mepr_db->get_count($mepr_db->transactions);
    }

    /**
     * Get the count of transactions for a specific user.
     *
     * @param integer $user_id The user ID.
     *
     * @return integer The count of transactions for the user.
     */
    public static function get_count_by_user_id($user_id)
    {
        $mepr_db = new MeprDb();
        return $mepr_db->get_count($mepr_db->transactions, compact('user_id'));
    }

    /**
     * Get the count of transactions for a specific user and product.
     *
     * @param integer $user_id    The user ID.
     * @param integer $product_id The product ID.
     * @param string  $status     The transaction status.
     *
     * @return integer The count of transactions for the user and product.
     */
    public static function get_count_by_user_and_product($user_id, $product_id, $status = 'complete')
    {
        $mepr_db = new MeprDb();
        return $mepr_db->get_count($mepr_db->transactions, compact('user_id', 'product_id', 'status'));
    }

    /**
     * Retrieve all transactions.
     *
     * @param string $order_by The order by clause.
     * @param string $limit    The limit clause.
     *
     * @return array An array of transaction objects.
     */
    public static function get_all($order_by = '', $limit = '')
    {
        $mepr_db = new MeprDb();
        return $mepr_db->get_records($mepr_db->transactions, [], $order_by, $limit);
    }

    /**
     * Retrieve all transactions for a specific user.
     *
     * @param integer $user_id               The user ID.
     * @param string  $order_by              The order by clause.
     * @param string  $limit                 The limit clause.
     * @param boolean $exclude_confirmations Whether to exclude confirmation transactions.
     *
     * @return array An array of transaction objects.
     */
    public static function get_all_by_user_id($user_id, $order_by = '', $limit = '', $exclude_confirmations = false)
    {
        $mepr_db = new MeprDb();
        $args    = ['user_id' => $user_id];

        if ($exclude_confirmations) {
            $args['txn_type'] = self::$payment_str;
        }

        return $mepr_db->get_records($mepr_db->transactions, $args, $order_by, $limit);
    }

    /**
     * Retrieve all complete transactions for a specific user.
     *
     * @param integer $user_id               The user ID.
     * @param string  $order_by              The order by clause.
     * @param string  $limit                 The limit clause.
     * @param boolean $count                 Whether to return a count instead of transactions.
     * @param boolean $exclude_expired       Whether to exclude expired transactions.
     * @param boolean $include_confirmations Whether to include confirmation transactions.
     * @param boolean $include_custom_where  Whether to include custom where clauses.
     *
     * @return array|integer An array of transaction objects or the count of transactions.
     */
    public static function get_all_complete_by_user_id(
        $user_id,
        $order_by = '',
        $limit = '',
        $count = false,
        $exclude_expired = false,
        $include_confirmations = false,
        $include_custom_where = false
    ) {
        global $wpdb;

        $fields = $count ? 'COUNT(*)' : 't.*, p.post_title, m.meta_value AS access_url';

        $order_by = MeprUtils::sanitize_order_by($order_by);
        $order_by = $order_by ? "ORDER BY {$order_by}" : '';
        $limit    = empty($limit) ? '' : MeprUtils::sanitize_limit($limit);
        $limit    = $limit !== '' ? "LIMIT {$limit}" : '';

        $where = $exclude_expired ? $wpdb->prepare(
            'AND (t.expires_at > %s OR t.expires_at = %s OR t.expires_at IS NULL) ',
            MeprUtils::db_now(),
            MeprUtils::db_lifetime()
        ) : '';

        if ($include_confirmations) {
            // Also include sub_account transactions if there are any.
            $where .= $wpdb->prepare(
                'AND (( t.txn_type IN (%s,%s,%s,%s) AND t.status=%s ) OR ( t.txn_type=%s AND t.status=%s )) ',
                self::$payment_str,
                self::$sub_account_str,
                self::$woo_txn_str,
                self::$fallback_str,
                self::$complete_str,
                self::$subscription_confirmation_str,
                self::$confirmed_str
            );
        } else {
            $where .= $wpdb->prepare(
                'AND t.txn_type = %s AND t.status = %s ',
                self::$payment_str,
                self::$complete_str
            );
        }

        if ($include_custom_where) {
            $where .= MeprHooks::apply_filters('mepr_transaction_get_complete_by_user_id_custom_where', $where, $user_id);
        }

        $query = "SELECT {$fields}
                FROM %i AS t
                  JOIN %i AS p
                    ON t.product_id = p.ID
                  LEFT JOIN %i AS m
                    ON t.product_id = m.post_id AND m.meta_key = %s
                WHERE user_id = %d
              {$where}
              {$order_by}
              {$limit}";

        // $query holds literals, %i table placeholders, prepared fragments and the validated order and limit clauses.
        $prepared = $wpdb->prepare(
            $query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See comment above.
            $wpdb->mepr_transactions,
            $wpdb->posts,
            $wpdb->postmeta,
            MeprProduct::$access_url_str,
            $user_id
        );

        if ($count) {
            return $wpdb->get_var($prepared); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above.
        } else {
            return $wpdb->get_results($prepared); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above.
        }
    }

    /**
     * Retrieve all transaction IDs for a specific user.
     *
     * @param integer $user_id  The user ID.
     * @param string  $order_by The order by clause.
     * @param string  $limit    The limit clause.
     *
     * @return array An array of transaction IDs.
     */
    public static function get_all_ids_by_user_id($user_id, $order_by = '', $limit = '')
    {
        global $wpdb;

        $order_by = MeprUtils::sanitize_order_by($order_by);
        $order_by = $order_by ? " ORDER BY {$order_by}" : '';
        $limit    = MeprUtils::sanitize_limit($limit);
        $limit    = $limit !== '' ? " LIMIT {$limit}" : '';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $wpdb->get_col(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $order_by and $limit are validated above.
                "SELECT id FROM %i WHERE user_id=%d{$order_by}{$limit}",
                $wpdb->mepr_transactions,
                $user_id
            )
        );
    }

    /**
     * Retrieve all transaction objects for a specific user.
     *
     * @param integer $user_id  The user ID.
     * @param string  $order_by The order by clause.
     * @param string  $limit    The limit clause.
     *
     * @return array An array of transaction objects.
     */
    public static function get_all_objects_by_user_id($user_id, $order_by = '', $limit = '')
    {
        $all_records = self::get_all_by_user_id($user_id, $order_by, $limit);
        $my_objects  = [];

        foreach ($all_records as $record) {
            $my_objects[] = self::get_stored_object($record->id);
        }

        return $my_objects;
    }

    /**
     * Retrieve all transaction objects.
     *
     * @param string $order_by The order by clause.
     * @param string $limit    The limit clause.
     *
     * @return array An array of transaction objects.
     */
    public static function get_all_objects($order_by = '', $limit = '')
    {
        $all_records = self::get_all($order_by, $limit);
        $my_objects  = [];

        foreach ($all_records as $record) {
            $my_objects[] = self::get_stored_object($record->id);
        }

        return $my_objects;
    }

    /**
     * Retrieve a stored transaction object by its ID.
     *
     * @param integer $id The transaction ID.
     *
     * @return MeprTransaction The stored transaction object.
     */
    public static function get_stored_object($id)
    {
        static $my_objects;

        if (!isset($my_objects)) {
            $my_objects = [];
        }

        if (!isset($my_objects[$id]) || empty($my_objects[$id]) || !is_object($my_objects[$id])) {
            $my_objects[$id] = new MeprTransaction($id);
        }

        return $my_objects[$id];
    }

    /**
     * Store the transaction in the database.
     *
     * @param boolean $keep_expires_at_time Whether to keep the original expiration time.
     *
     * @return integer The ID of the stored transaction.
     */
    public function store($keep_expires_at_time = false)
    {
        $old_txn = new self($this->id);

        // TODO - Add real validation here.
        if ((int)$this->user_id <= 0) {
            return $this->id;
        }

        // Force 23:59:59 to help cover some overlaps.
        if (!$keep_expires_at_time && isset($this->expires_at) && !empty($this->expires_at) && $this->expires_at !== MeprUtils::db_lifetime()) {
            $this->expires_at = MeprUtils::ts_to_mysql_date(strtotime($this->expires_at), 'Y-m-d 23:59:59');
        }

        if (isset($this->id) && !is_null($this->id) && (int)$this->id > 0) {
            $this->id = self::update($this);
        } else {
            $this->id = self::create($this);
        }

        $sub = $this->subscription();
        if (
            ($this->status === self::$failed_str || $this->status === self::$refunded_str) && $sub
        ) {
            // If we have a failure or refund before the confirmation period
            // is over then we expire the subscription confirmation transaction.
            $sub->expire_confirmation_txn();
        }

        // This should happen after everything is done processing including the subscr txn_count.
        MeprHooks::do_action('mepr_txn_transition_status', $old_txn->status, $this->status, $this);
        MeprHooks::do_action('mepr_txn_store', $this, $old_txn); // 2018-03-10 BW: now including old_txn to allow for comparisons.
        MeprHooks::do_action('mepr_txn_status_' . $this->status, $this);

        return $this->id;
    }

    /**
     * This method will return an array of transactions that are or have expired.
     *
     * TODO: Modify this function and query to work for expiring trials as well.
     */
    public static function get_expiring_transactions()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $wpdb->get_results(
            $wpdb->prepare(
                "
                SELECT txn.*
                FROM %i AS txn
                LEFT JOIN %i AS e
                ON e.evt_id = txn.id
                AND e.event = 'transaction-expired'
                AND e.evt_id_type = 'transactions'
                WHERE txn.status='complete'
                AND txn.user_id > 0
                AND txn.expires_at BETWEEN DATE_SUB(%s,INTERVAL 2 DAY) AND %s
                AND e.id IS NULL
                ",
                $wpdb->mepr_transactions,
                $wpdb->mepr_events,
                MeprUtils::db_now(),
                MeprUtils::ts_to_mysql_date(Time::now())
            )
        );
    }

    /**
     * List transactions in a table format.
     *
     * @param string  $order_by     The order by clause.
     * @param string  $order        The order direction.
     * @param string  $paged        The current page number.
     * @param string  $search       The search term.
     * @param string  $search_field The field to search in.
     * @param integer $perpage      The number of items per page.
     * @param array   $params       Additional parameters for filtering.
     *
     * @return array The list of transactions.
     */
    public static function list_table(
        $order_by = '',
        $order = '',
        $paged = '',
        $search = '',
        $search_field = 'any',
        $perpage = 10,
        $params = null
    ) {
        global $wpdb;
        $mepr_db = new MeprDb();
        if (is_null($params)) {
            $params = MeprUtils::list_params([
                'month'                 => ['absint'],
                'day'                   => ['absint'],
                'year'                  => ['absint'],
                'prd_id'                => ['absint'],
                'membership'            => ['absint'],
                'status'                => ['sanitize_key'],
                'subscription'          => ['absint'],
                'transaction'           => ['absint'],
                'member'                => ['sanitize_text_field'],
                'gateway'               => ['sanitize_text_field'],
                'coupon_id'             => ['absint'],
                'date_range_filter'     => ['sanitize_text_field'],
                'date_field'            => ['sanitize_text_field'],
                'date_start'            => ['sanitize_text_field'],
                'date_end'              => ['sanitize_text_field'],
                'include-confirmations' => ['flag'],
            ]);
        }

        $args = [];

        $mepr_options = MeprOptions::fetch();
        $pmt_methods  = $mepr_options->payment_methods();

        if (!empty($pmt_methods)) {
            $pmt_method = '(SELECT CASE tr.gateway';

            foreach ($pmt_methods as $method) {
                $pmt_method .= $wpdb->prepare(' WHEN %s THEN %s', $method->id, "{$method->label} ({$method->name})");
            }

            $pmt_method .= $wpdb->prepare(' ELSE %s END)', __('Unknown', 'memberpress'));
        } else {
            $pmt_method = 'tr.gateway';
        }

        $cols = [
            'id'              => 'tr.id',
            'created_at'      => 'tr.created_at',
            'expires_at'      => 'tr.expires_at',
            'user_login'      => 'm.user_login',
            'user_email'      => 'm.user_email',
            'first_name'      => $wpdb->prepare(
                '(SELECT um_fname.meta_value FROM %i AS um_fname WHERE um_fname.user_id = m.ID ' .
                "AND um_fname.meta_key = 'first_name' LIMIT 1)",
                $wpdb->usermeta
            ),
            'last_name'       => $wpdb->prepare(
                '(SELECT um_lname.meta_value FROM %i AS um_lname WHERE um_lname.user_id = m.ID ' .
                "AND um_lname.meta_key = 'last_name' LIMIT 1)",
                $wpdb->usermeta
            ),
            'user_id'         => 'm.ID',
            'product_id'      => 'tr.product_id',
            'product_name'    => 'p.post_title',
            'gateway'         => $pmt_method,
            'gateway_id'      => 'tr.gateway',
            'subscr_id'       => $wpdb->prepare('IFNULL(sub.subscr_id, %s)', __('None', 'memberpress')),
            'sub_id'          => 'tr.subscription_id',
            'trans_num'       => 'tr.trans_num',
            'amount'          => 'tr.amount',
            'total'           => 'tr.total',
            'tax_amount'      => 'tr.tax_amount',
            'tax_rate'        => 'tr.tax_rate',
            'tax_class'       => 'tr.tax_class',
            'tax_desc'        => 'tr.tax_desc',
            'status'          => 'tr.status',
            'coupon_id'       => 'tr.coupon_id',
            'coupon'          => 'c.post_title',
            'order_trans_num' => 'ord.trans_num',
            'currency'        => 'tr.currency',
            'flow_type'       => 'tr.flow_type',
        ];
        $cols = MeprHooks::apply_filters('mepr_admin_transaction_list_table_columns', $cols);

        if (isset($params['month']) && is_numeric($params['month'])) {
            $args[] = $wpdb->prepare('MONTH(tr.created_at) = %s', $params['month']);
        }

        if (isset($params['day']) && is_numeric($params['day'])) {
            $args[] = $wpdb->prepare('DAY(tr.created_at) = %s', $params['day']);
        }

        if (isset($params['year']) && is_numeric($params['year'])) {
            $args[] = $wpdb->prepare('YEAR(tr.created_at) = %s', $params['year']);
        }

        if (isset($params['prd_id']) && $params['prd_id'] !== 'all' && is_numeric($params['prd_id'])) {
            $args[] = $wpdb->prepare('tr.product_id = %d', $params['prd_id']);
        }

        if (isset($params['membership']) && $params['membership'] !== 'all' && is_numeric($params['membership'])) {
            $args[] = $wpdb->prepare('tr.product_id = %d', $params['membership']);
        }

        if (isset($params['status']) && $params['status'] !== 'all') {
            $args[] = $wpdb->prepare('tr.status = %s', $params['status']);
        }

        if (isset($params['subscription']) && is_numeric($params['subscription'])) {
            $args[] = $wpdb->prepare('tr.subscription_id = %d', $params['subscription']);
        }

        if (isset($params['transaction']) && is_numeric($params['transaction'])) {
            $args[] = $wpdb->prepare('tr.id = %d', $params['transaction']);
        }

        if (isset($params['member']) && !empty($params['member'])) {
            $args[] = $wpdb->prepare('m.user_login = %s', $params['member']);
        }

        if (isset($params['gateway']) && $params['gateway'] !== 'all') {
            $args[] = $wpdb->prepare('tr.gateway = %s', $params['gateway']);
        }

        if (isset($params['coupon_id']) && !empty($params['coupon_id'])) {
            $args[] = $wpdb->prepare('tr.coupon_id = %s', $params['coupon_id']);
        }

        // Date range filtering - only apply if date_range_filter is not 'all'.
        $date_range_filter = isset($params['date_range_filter']) ? sanitize_text_field($params['date_range_filter']) : 'all';
        $date_field        = isset($params['date_field']) ? sanitize_text_field($params['date_field']) : 'created_at';

        $date_range_sql = self::build_date_filter_query($date_range_filter, $date_field, $params);
        if ('' !== $date_range_sql) {
            $args[] = $date_range_sql;
        }

        // Don't include any subscription confirmation or sub account transactions in the list table.
        if (!isset($params['include-confirmations'])) {
            $args[] = $wpdb->prepare(
                'tr.txn_type = %s',
                self::$payment_str
            );
            $args[] = $wpdb->prepare('tr.status <> %s', self::$confirmed_str);
        }

        if (isset($params['statuses'])) {
            $qry = [];
            foreach ($params['statuses'] as $st) {
                $qry[] = $wpdb->prepare('tr.status = %s', $st);
            }

            $args[] = '(' . implode(' OR ', $qry) . ')';
        }

        $joins = [
            $wpdb->prepare('/* IMPORTANT */ LEFT JOIN %i AS m ON tr.user_id = m.ID', $wpdb->users),
            $wpdb->prepare('/* IMPORTANT */ LEFT JOIN %i AS p ON tr.product_id = p.ID', $wpdb->posts),
            $wpdb->prepare('/* IMPORTANT */ LEFT JOIN %i AS c ON tr.coupon_id = c.ID', $wpdb->posts),
            $wpdb->prepare('/* IMPORTANT */ LEFT JOIN %i AS sub ON tr.subscription_id=sub.id', $mepr_db->subscriptions),
            $wpdb->prepare('/* IMPORTANT */ LEFT JOIN %i AS ord ON tr.order_id=ord.id', $mepr_db->orders),
        ];

        $from = $wpdb->prepare('%i AS tr', $mepr_db->transactions);

        return MeprDb::list_table(
            $cols,
            $from,
            $joins,
            $args,
            $order_by,
            $order,
            $paged,
            $search,
            $search_field,
            $perpage
        );
    }

    /**
     * Sets membership ID to 0 if for some reason a membership is deleted.
     *
     * @param integer $id The membership ID.
     */
    public static function nullify_product_id_on_delete($id)
    {
        global $wpdb, $post_type;

        if ($post_type === MeprProduct::$cpt) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->query(
                $wpdb->prepare('UPDATE %i SET product_id = 0 WHERE product_id = %d', $wpdb->mepr_transactions, $id)
            );
        }
    }

    /**
     * Sets user ID to 0 if for some reason a user is deleted.
     *
     * @param integer $id The user ID.
     *
     * @return void
     */
    public static function nullify_user_id_on_delete($id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            $wpdb->prepare('UPDATE %i SET user_id = 0 WHERE user_id = %d', $wpdb->mepr_transactions, $id)
        );
    }

    /**
     * Map a subscription status to a transaction status.
     *
     * @param string $status The subscription status.
     *
     * @return string|array|false The mapped transaction status or false if no equivalent.
     */
    public static function map_subscr_status($status)
    {
        switch ($status) {
            case MeprSubscription::$pending_str:
                return self::$pending_str;
            case MeprSubscription::$active_str:
                return [self::$complete_str, self::$confirmed_str];
            case MeprSubscription::$suspended_str:
            case MeprSubscription::$cancelled_str:
                return false; // These don't have an equivalent.
        }
    }

    /**
     * Check if the transaction is active.
     *
     * @param integer $offset The time offset for checking expiration.
     *
     * @return boolean True if the transaction is active, false otherwise.
     */
    public function is_active($offset = 0)
    {
        return ( ( $this->rec->status === self::$complete_str ||
               $this->rec->status === self::$confirmed_str ) &&
            !$this->is_expired($offset) );
    }

    /**
     * Check if the transaction is expired.
     *
     * @param integer $offset The time offset for checking expiration.
     *
     * @return boolean True if the transaction is expired, false otherwise.
     */
    public function is_expired($offset = 0)
    {
        // Check for a lifetime first.
        if (is_null($this->expires_at) || $this->expires_at === MeprUtils::db_lifetime()) {
            return false;
        }

        $todays_ts  = Time::now() + $offset; // Use the offset to check when a txn will expire.
        $expires_ts = strtotime($this->expires_at);

        return ($this->status === 'complete' && $expires_ts < $todays_ts);
    }

    /**
     * Retrieve the product associated with the transaction.
     *
     * @return MeprProduct The product object.
     */
    public function product()
    {
        // Don't do static caching stuff here.
        return MeprHooks::apply_filters('mepr_transaction_product', new MeprProduct($this->product_id), $this);
    }

    /**
     * Retrieve the group associated with the transaction.
     *
     * @return MeprGroup The group object.
     */
    public function group()
    {
        $prd = $this->product();

        return $prd->group();
    }

    /**
     * Retrieve the user associated with the transaction.
     *
     * @param boolean $force Whether to force a new user object.
     *
     * @return MeprUser The user object.
     */
    public function user($force = false)
    {
        // Don't do static caching stuff here.
        return new MeprUser($this->user_id);
    }

    /**
     * Retrieve the subscription associated with the transaction.
     *
     * @return MeprSubscription|false The subscription object or false if not found.
     */
    public function subscription()
    {
        // Don't do static caching stuff here.
        if (!isset($this->subscription_id) || empty($this->subscription_id)) {
            return false;
        }

        // For some reason when the free gateway is invoked a subscription is temporarily created
        // then stored with the txn, then deleted, this causes issues so we need to check here
        // that the $sub actually still exists.
        $sub = new MeprSubscription($this->subscription_id);

        if (!isset($sub->id) || (int)$sub->id <= 0) {
            return false;
        }

        return $sub;
    }

    /**
     * Get the order associated with this transaction
     *
     * @return MeprOrder|false
     */
    public function order()
    {
        // Don't do static caching stuff here.
        if (empty($this->order_id)) {
            return false;
        }

        $order = new MeprOrder($this->order_id);

        if ((int) $order->id <= 0) {
            return false;
        }

        return $order;
    }

    /**
     * Retrieve the coupon associated with the transaction.
     *
     * @return MeprCoupon|false The coupon object or false if not found.
     */
    public function coupon()
    {
        // Don't do static caching stuff here.
        if (!isset($this->coupon_id) || (int)$this->coupon_id <= 0) {
            return false;
        }

        $coupon = false;

        /*
         * Data-at-rest read: the stored coupon_id must stay readable in
         * brand builds that strip only the coupons feature tier, so the
         * lookup rides on the model's availability, not the module's.
         */
        if (MeprFeatures::class_usable('MeprCoupon')) {
            $found = new MeprCoupon($this->coupon_id);

            if (isset($found->ID) && $found->ID > 0) {
                $coupon = $found;
            }
        }

        /**
         * Filters the coupon resolved from the transaction's stored coupon_id.
         *
         * The default is the guarded lookup above; builds that also strip
         * the MeprCoupon model degrade to "no coupon" instead of fataling.
         *
         * @param false|MeprCoupon $coupon      The resolved coupon (false when unresolvable).
         * @param MeprTransaction  $transaction The transaction.
         */
        return MeprHooks::apply_filters('mepr_transaction_coupon', $coupon, $this);
    }

    /**
     * Retrieve the payment method associated with the transaction.
     *
     * @return MeprBaseRealGateway|false The payment method object or false if not found.
     */
    public function payment_method()
    {
        $mepr_options = MeprOptions::fetch();
        return $mepr_options->payment_method($this->gateway);
    }

    /**
     * Create a fallback transaction for the user.
     *
     * @return integer The ID of the created fallback transaction.
     */
    public function create_fallback_transaction()
    {
        $purchased_product   = $this->product();
        $group               = $purchased_product->group();
        $fallback_membership = $group->fallback_membership();
        $user                = $this->user();
        $fallback_txn        = new MeprTransaction([
            'user_id'    => $this->user_id,
            'product_id' => $fallback_membership->ID,
            'status'     => MeprTransaction::$complete_str,
            'txn_type'   => MeprTransaction::$fallback_str,
            'gateway'    => MeprTransaction::$fallback_gateway_str,
            'expires_at' => MeprUtils::db_lifetime(),
        ]);

        $fallback_txn->store();
        MeprEvent::record('transaction-completed', $fallback_txn, [
            'txn_type'   => MeprTransaction::$fallback_str,
            'user_id'    => $this->user_id,
            'product_id' => $fallback_membership->ID,
        ]);
        return $fallback_txn->id;
    }

    /**
     * Is payment required for this transaction?
     *
     * With a 100% off coupon, payment may not be required.
     *
     * @return boolean
     */
    public function is_payment_required()
    {
        $payment_required = true;

        if ($this->is_one_time_payment()) {
            if ($this->total <= 0.00) {
                $payment_required = false;
            }
        } else {
            $sub = $this->subscription();

            if ($sub instanceof MeprSubscription && $sub->total <= 0.00) {
                $payment_required = false;
            }
        }

        return $payment_required;
    }

    // Where the magic happens when creating a free transaction ... this is
    // usually called when the price of the membership has been set to zero.
    /**
     * Create a free transaction.
     *
     * @param MeprTransaction $txn       The transaction object.
     * @param boolean         $redirect  Whether to redirect the user.
     * @param string          $trans_num The transaction number.
     *
     * @return void
     */
    public static function create_free_transaction($txn, $redirect = true, $trans_num = null)
    {
        $mepr_options = MeprOptions::fetch();

        // Just short circuit if the transaction has already completed.
        if ($txn->status === self::$complete_str) {
            return;
        }

        $product = new MeprProduct($txn->product_id);

        // Expires at is now more difficult to calculate with our new membership terms.
        if ($product->period_type !== 'lifetime') { // A free recurring subscription? Nope - let's make it lifetime for free here folks.
            $expires_at = MeprUtils::db_lifetime();
        } else {
            $product_expiration = $product->get_expires_at(strtotime($txn->created_at));

            if (is_null($product_expiration)) {
                $expires_at = MeprUtils::db_lifetime();
            } else {
                $expires_at = MeprUtils::ts_to_mysql_date($product_expiration, 'Y-m-d 23:59:59');
            }
        }

        $txn->trans_num  = is_null($trans_num) ? MeprTransaction::generate_trans_num() : $trans_num;
        $txn->status     = self::$pending_str; // This needs to remain as "pending" until we've called maybe_cancel_old_subscription() below.
        $txn->txn_type   = self::$payment_str;
        $txn->expires_at = $expires_at;
        $txn->gateway    = self::$free_gateway_str;

        // This will only work before maybe_cancel_old_sub is run.
        $upgrade   = $txn->is_upgrade();
        $downgrade = $txn->is_downgrade();

        // No such thing as a free subscription in MemberPress
        // So let's clean up this mess right now.
        if (!empty($txn->subscription_id) && (int)$txn->subscription_id > 0) {
            MeprHooks::do_action('mepr_before_subscription_destroy_create_free_transaction', $txn);

            $sub = new MeprSubscription($txn->subscription_id);

            $txn->subscription_id = 0;
            $txn->store(); // Store txn here, otherwise it will get deleted during $sub->destroy().

            $sub->destroy();
        }

        // This needs to happen below the $sub destroy or maybe_cancel_old_sub() will fail
        // $txn->store(); //Force store a "pending" status.
        $event_txn   = $txn->maybe_cancel_old_sub();
        $txn->status = self::$complete_str;
        $txn->store();

        $free_gateway = new MeprBaseStaticGateway(self::$free_gateway_str, __('Free', 'memberpress'), __('Free', 'memberpress'));

        if ($upgrade) {
            $free_gateway->upgraded_sub($txn, $event_txn);
        } elseif ($downgrade) {
            $free_gateway->downgraded_sub($txn, $event_txn);
        }

        MeprUtils::send_signup_notices($txn);
        // $free_gateway->send_transaction_receipt_notices($txn); //Maybe don't need to send a receipt for a free txn
        MeprEvent::record('transaction-completed', $txn); // Delete this if we use $free_gateway->send_transaction_receipt_notices later.
        MeprEvent::record('non-recurring-transaction-completed', $txn); // Delete this if we use $free_gateway->send_transaction_receipt_notices later.

        if ($redirect) {
            $sanitized_title = sanitize_title($product->post_title);
            $query_params    = [
                'membership'    => $sanitized_title,
                'trans_num'     => $txn->trans_num,
                'membership_id' => $product->ID,
            ];

            MeprUtils::wp_redirect($mepr_options->thankyou_page_url(build_query($query_params)));
        }
    }

    /**
     * Check if the transaction is an upgrade.
     *
     * @return boolean True if the transaction is an upgrade, false otherwise.
     */
    public function is_upgrade()
    {
        return $this->is_upgrade_or_downgrade('upgrade');
    }

    /**
     * Check if the transaction is a downgrade.
     *
     * @return boolean True if the transaction is a downgrade, false otherwise.
     */
    public function is_downgrade()
    {
        return $this->is_upgrade_or_downgrade('downgrade');
    }

    /**
     * Check if the transaction is an upgrade or downgrade.
     *
     * @param string|false $type The type to check ('upgrade' or 'downgrade').
     *
     * @return boolean True if the transaction is of the specified type, false otherwise.
     */
    public function is_upgrade_or_downgrade($type = false)
    {
        $prd = $this->product();
        $usr = $this->user();

        return ($prd->is_upgrade_or_downgrade($type, $usr));
    }

    /**
     * Check if the transaction is a one-time payment.
     *
     * @return boolean True if the transaction is a one-time payment, false otherwise.
     */
    public function is_one_time_payment()
    {
        $prd = $this->product();

        return ($prd->is_one_time_payment() || !$this->subscription());
    }

    /**
     * Whether this transaction originated from the shopping cart flow.
     *
     * @return boolean
     */
    public function is_cart_order()
    {
        return $this->flow_type === self::$flow_type_cart_str;
    }

    /**
     * Amount already refunded against this cart line (_mepr_amount_refunded meta).
     *
     * @return float
     */
    public function get_amount_refunded()
    {
        return (float) ($this->get_meta('_mepr_amount_refunded', true) ?: 0);
    }

    /**
     * Gross remaining refundable on this line (txn total minus prior refunds), to 2 decimals as
     * core stores amounts in every currency. A JPY line can hold a fraction of a yen; see
     * get_refundable_now() for what a refund would send.
     *
     * @return float
     */
    public function get_refundable_remaining(): float
    {
        return max(0.0, round((float) $this->total - $this->get_amount_refunded(), 2));
    }

    /**
     * What's left of what this line was charged, in the currency's unit (whole yen for JPY, cents
     * otherwise): its share of its PaymentIntent's charge (MeprOrder::get_line_charges()) minus what
     * it has refunded. Outside a cart order, its total rounded to the unit. Order-level partial
     * refunds are recorded on the order only, so they don't reduce this.
     *
     * @param  array<int, float>|null $line_charges The order's line charges when the caller already has
     *                                              them (one lookup for many lines), else null.
     * @return float
     */
    public function get_charged_remaining(?array $line_charges = null): float
    {
        $order = $line_charges === null && $this->is_cart_order() ? $this->order() : false;

        return $this->charged_remaining($order, $line_charges);
    }

    /**
     * What refunding this cart line now would send to the gateway: what's left of its charge
     * (get_charged_remaining()), capped at what's left on the order. 0 when it is already refunded,
     * or nothing is left (meta still blocks re-refund after a local status flip back to complete).
     *
     * @return float
     */
    public function get_refundable_now(): float
    {
        if ($this->status === self::$refunded_str) {
            return 0.0;
        }

        $order     = $this->is_cart_order() ? $this->order() : false;
        $remaining = $this->charged_remaining($order);

        return $order ? min($remaining, $order->get_refundable_remaining()) : $remaining;
    }

    /**
     * What's left of this line's charge, given its order (false outside a cart order) or the
     * order's line charges.
     *
     * @param  MeprOrder|false        $order        The line's cart order.
     * @param  array<int, float>|null $line_charges The order's line charges, if already looked up.
     * @return float
     */
    private function charged_remaining($order, ?array $line_charges = null): float
    {
        $currency = (string) $this->currency;
        if ($currency === '' && $order) {
            $currency = (string) $order->currency;
        }
        if ($currency === '') {
            $currency = MeprCurrencyService::get_primary_currency();
        }
        $charged = MeprCurrencyService::round_amount((float) $this->total, $currency);

        // In a 2-decimal currency the line's share of the charge is its total. Only a zero-decimal
        // charge, rounded once per PaymentIntent, needs the other lines to find this one's share.
        if (MeprCurrencyService::is_zero_decimal($currency) && ($line_charges !== null || $order)) {
            $line_charges = $line_charges ?? $order->get_line_charges();
            $charged      = $line_charges[(int) $this->id] ?? $charged;
        }

        return max(0.0, MeprCurrencyService::round_amount($charged - $this->get_amount_refunded(), $currency));
    }

    /**
     * Whether this cart line has no meaningful refundable balance left: nothing would be refunded
     * now (see get_refundable_now()).
     *
     * @return boolean
     */
    public function is_fully_refunded_amount(): bool
    {
        return $this->get_refundable_now() <= 0.0;
    }

    /**
     * Canonical per-line pricing for a cart transaction, snapshot-first.
     *
     * Prefers the price snapshot captured at order completion (_mepr_cart_price_snapshot) so order
     * detail, invoices and receipts reflect what was charged at purchase time — not the live product
     * price. Legacy rows without a snapshot fall back to live derivation (list price minus charged).
     *
     * @return array{unit_price: float, line_discount: float, qty: int, amount: float, currency: string, prorated: bool, source: string}
     */
    public function cart_line_pricing()
    {
        $qty  = max(1, (int) ($this->get_meta('_mepr_quantity', true) ?: 1));
        $snap = $this->get_meta('_mepr_cart_price_snapshot', true);

        if (is_array($snap) && isset($snap['unit_price'])) {
            $unit_price    = (float) $snap['unit_price'];
            $line_discount = (float) ($snap['line_discount'] ?? 0);
            $currency      = (string) (!empty($snap['currency']) ? $snap['currency'] : $this->currency);

            // Inclusive Approach A: same net as checkout Stripe block / complete_cart_order().
            // Frozen Stripe tax can differ from tax_amounts_for_rate() by 1p — do not
            // paint that remainder as the line price or a discount.
            $order     = $this->order();
            $inclusive = !empty($snap['tax_inclusive'])
                || ($order instanceof MeprOrder && $order->is_tax_inclusive());
            $rate      = (float) ($snap['tax_rate'] ?? $this->tax_rate);
            if ($inclusive && $rate > 0 && empty($snap['prorated'])) {
                $listed_gross  = $unit_price * $qty;
                $post_net      = (float) $this->amount;
                $disc_gross    = $line_discount;
                $listed_after  = $listed_gross - $disc_gross;
                $line_net_disc = 0.0;
                if ($disc_gross > 0.0 && $listed_after > 0.0) {
                    $line_net_disc = round($disc_gross * ($post_net / $listed_after), 2);
                }
                $pre_net       = $post_net + $line_net_disc;
                $unit_price    = $qty > 0 ? round($pre_net / $qty, 2) : $pre_net;
                $line_discount = $line_net_disc;
            }

            return [
                'unit_price'    => $unit_price,
                'line_discount' => $line_discount,
                'qty'           => $qty,
                'amount'        => (float) $this->amount,
                'currency'      => $currency,
                'prorated'      => !empty($snap['prorated']),
                'source'        => 'snapshot',
            ];
        }

        // Legacy fallback: no snapshot (pending / pre-snapshot order) — derive from the live
        // product using the shared basis (trial amount, or the price for a first-payment coupon).
        $line_coupon = (int) $this->coupon_id > 0 ? new MeprCoupon((int) $this->coupon_id) : null;
        $list        = MeprCartCheckoutService::line_unit_price($this->product(), (string) $this->currency, $line_coupon);

        return [
            'unit_price'    => $list,
            'line_discount' => max(0.0, ($list * $qty) - (float) $this->amount),
            'qty'           => $qty,
            'amount'        => (float) $this->amount,
            'currency'      => (string) $this->currency,
            'prorated'      => false,
            'source'        => 'derived',
        ];
    }

    /**
     * Price snapshot of a single-item payment with a coupon, captured once at completion.
     *
     * The single-item counterpart of cart_line_pricing(): what this payment charged and the coupon
     * terms that applied when it completed (_mepr_price_snapshot), so invoices and receipts don't
     * drift when a coupon or a price is edited later. Raw amounts only; display decisions stay
     * with the caller.
     *
     * `list_amount` and `discount_amount` are in the basis the coupon was applied to: the gross
     * (tax-inclusive) price when `tax_inclusive` is 1, the pre-tax amount otherwise. They are kept
     * only when the coupon terms applied to the list price reproduce the charge, and are null
     * otherwise (prorations, a list price that can't be established, a charge off the terms).
     * Callers then fall back for that split only, since the charged figures and the coupon terms
     * still hold. `tax_inclusive` is the tax setting when the payment completed.
     *
     * `discount_type` and `discount_value` are the coupon terms used for this payment (the
     * first-payment terms on a subscription's paid trial or a one-time payment, the standard terms
     * otherwise); a trial-override paid trial has no type and the trial amount as its value.
     * `trial_payment` is true when this payment is the subscription's paid trial, the payment
     * first-payment and trial-override coupons discount. A subscription payment uses the terms and
     * list price saved on the subscription when it was created (see
     * MeprSubscription::price_snapshot_terms()).
     *
     * Payments without a coupon, cart lines, payments that weren't complete when the
     * transaction-completed event fired, non-payment rows and transactions completed before
     * snapshots existed have none.
     *
     * @return array{amount: float, total: float, tax_amount: float, tax_rate: float, tax_desc: string, tax_class: string, tax_reversal_amount: float, tax_inclusive: int, currency: string, coupon_id: int, coupon_code: string, discount_mode: string, discount_type: string, discount_value: float, list_amount: float|null, discount_amount: float|null, trial_payment: bool, prorated: bool}|false
     */
    public function price_snapshot()
    {
        $snap = $this->get_meta('_mepr_price_snapshot', true);

        return is_array($snap) ? $snap : false;
    }

    /**
     * Save the price snapshot read by price_snapshot(), once.
     *
     * Runs when the transaction completes (transaction-completed). An existing snapshot is never
     * overwritten, so refunds, admin edits and repeated events keep the figures charged at
     * completion. Cart lines keep _mepr_cart_price_snapshot instead. A payment without a coupon
     * gets none: its charged amount already is its price.
     *
     * @return boolean Whether a snapshot was saved.
     */
    public function save_price_snapshot()
    {
        if (
            empty($this->id) ||
            $this->txn_type !== self::$payment_str ||
            $this->status !== self::$complete_str ||
            (int) $this->coupon_id <= 0 ||
            $this->is_cart_order() ||
            $this->price_snapshot() !== false
        ) {
            return false;
        }

        $mepr_options = MeprOptions::fetch();
        $inclusive    = $mepr_options->attr('tax_calc_type') === 'inclusive';
        $currency     = strtoupper((string) $this->currency) ?: MeprCurrencyService::get_primary_currency();

        // The coupon was applied to the gross price when tax is inclusive. VAT reversal books the
        // removed tax aside, so it's added back to reach that gross.
        $charged = $inclusive
            ? (float) $this->total + (float) $this->tax_reversal_amount
            : (float) $this->amount;

        $snap = array_merge(
            $this->amount_breakdown(),
            [
                'tax_inclusive'   => $inclusive ? 1 : 0,
                'currency'        => $currency,
                'coupon_id'       => (int) $this->coupon_id,
                'coupon_code'     => '',
                'discount_mode'   => '',
                'discount_type'   => '',
                'discount_value'  => 0.0,
                'list_amount'     => null,
                'discount_amount' => null,
                'trial_payment'   => false,
                'prorated'        => false,
            ]
        );

        // Without a readable coupon (stripped build or deleted) the terms and the split stay unknown.
        $coupon = $this->coupon();

        if ($coupon instanceof MeprCoupon) {
            $snap = array_merge($snap, $this->price_snapshot_discount($coupon, $charged, $currency));
        }

        return (bool) $this->add_meta('_mepr_price_snapshot', $snap, true);
    }

    /**
     * A coupon's terms and the list price it applies to, as the price snapshot reads them.
     *
     * The list price is the product price in the given currency, the same basis as
     * MeprProduct::adjusted_price().
     *
     * @param  MeprCoupon  $coupon   The coupon.
     * @param  MeprProduct $prd      The product the terms are resolved for.
     * @param  string      $currency The currency code.
     * @return array{coupon_code: string, discount_mode: string, discount_type: string, discount_value: float, first_payment_discount_type: string, first_payment_discount_value: float, trial_amount: float, list_amount: float}
     */
    public static function price_snapshot_coupon_terms(MeprCoupon $coupon, MeprProduct $prd, string $currency)
    {
        $list = strtoupper($currency) !== MeprCurrencyService::get_primary_currency()
            ? MeprCurrencyService::get_product_price((int) $prd->ID, $currency)
            : (float) $prd->price;

        return [
            'coupon_code'                  => (string) $coupon->post_title,
            'discount_mode'                => (string) $coupon->get_discount_mode($prd),
            'discount_type'                => (string) $coupon->get_discount_type($prd),
            'discount_value'               => (float) $coupon->get_discount_amount($prd),
            'first_payment_discount_type'  => (string) $coupon->get_first_payment_discount_type($prd),
            'first_payment_discount_value' => (float) $coupon->get_first_payment_discount_amount($prd),
            'trial_amount'                 => (float) $coupon->get_trial_amount($prd),
            'list_amount'                  => round((float) $list, 2),
        ];
    }

    /**
     * The coupon part of the price snapshot: the terms that applied to this payment and the
     * pre-discount amount.
     *
     * The terms are recorded even when the amounts can't be. The amounts are kept only when the
     * terms applied to the list price reproduce what was charged; otherwise they are null
     * (unknown) rather than guessed.
     *
     * @param  MeprCoupon $coupon   The transaction's coupon.
     * @param  float      $charged  The charged amount in the coupon's basis (see save_price_snapshot()).
     * @param  string     $currency The charge currency code.
     * @return array{coupon_code: string, discount_mode: string, discount_type: string, discount_value: float, list_amount: float|null, discount_amount: float|null, trial_payment: bool, prorated: bool}
     */
    private function price_snapshot_discount(MeprCoupon $coupon, float $charged, string $currency)
    {
        $prd    = $this->product();
        $sub    = $this->subscription();
        $is_sub = $sub instanceof MeprSubscription;

        // A paid trial is the subscription's first payment; first-payment and trial-override
        // coupons are applied through it.
        $trial_payment = $is_sub
            && $sub->trial && $sub->trial_days > 0 && (float) $sub->trial_amount > 0
            && (int) $this->subscription_payment_index() === 1;
        // Checkout applies the first-payment terms to one-time products only
        // (MeprCouponsCtrl::apply_code_discount()).
        $first    = $trial_payment || (!$is_sub && $prd->is_one_time_payment());
        $prorated = $trial_payment && (bool) $sub->prorated_trial;
        $terms    = $is_sub
            ? $sub->price_snapshot_terms()
            : self::price_snapshot_coupon_terms($coupon, $prd, $currency);

        $result = [
            'coupon_code'     => $terms ? $terms['coupon_code'] : (string) $coupon->post_title,
            'discount_mode'   => $terms ? $terms['discount_mode'] : '',
            'discount_type'   => '',
            'discount_value'  => 0.0,
            'list_amount'     => null,
            'discount_amount' => null,
            'trial_payment'   => $trial_payment,
            'prorated'        => $prorated,
        ];

        if ($terms === false) {
            return $result;
        }

        $override  = $trial_payment && $terms['discount_mode'] === 'trial-override';
        $use_first = $first && $terms['discount_mode'] === 'first-payment';
        // The product's own (unprorated) trial: the coupon discounts the later payments, not this one.
        $own_trial = $trial_payment && !$prorated && !$override && !$use_first;

        if ($override) {
            $result['discount_value'] = $terms['trial_amount'];
        } elseif ($use_first) {
            $result['discount_type']  = $terms['first_payment_discount_type'];
            $result['discount_value'] = $terms['first_payment_discount_value'];
        } elseif (!$own_trial) {
            $result['discount_type']  = $terms['discount_type'];
            $result['discount_value'] = $terms['discount_value'];
        }

        if ($prorated) {
            // A prorated paid trial can carry the coupon inside the proration, so no
            // pre-discount amount stands for it.
            return $result;
        }

        if ($own_trial || (!$override && $result['discount_value'] <= 0)) {
            // Nothing off this payment, e.g. a renewal after a first-payment discount.
            $result['list_amount']     = round($charged, 2);
            $result['discount_amount'] = 0.0;

            return $result;
        }

        $list = $terms['list_amount'];

        if ($list === null) {
            return $result;
        }

        if ($override) {
            $expected = (float) MeprUtils::maybe_round_to_minimum_amount($result['discount_value']);

            if ($expected >= $list) {
                // A trial above the price discounts nothing.
                $result['list_amount']     = round($charged, 2);
                $result['discount_amount'] = 0.0;

                return $result;
            }
        } else {
            $expected = (float) MeprUtils::maybe_round_to_minimum_amount(
                self::price_snapshot_apply_terms($result['discount_type'], $result['discount_value'], $list)
            );
        }

        // A one-time proration, or a charge that differs from the terms, means the list price
        // isn't what the coupon was applied to here.
        if (round(abs($expected - $charged), 2) > 0.01) {
            return $result;
        }

        $result['list_amount']     = round($list, 2);
        $result['discount_amount'] = round($list - $expected, 2);

        return $result;
    }

    /**
     * Apply coupon terms to a price, the same way as MeprCoupon::apply_discount().
     *
     * @param  string $type  The discount type (percent or dollar).
     * @param  float  $value The discount value.
     * @param  float  $price The pre-discount price.
     * @return float
     */
    public static function price_snapshot_apply_terms(string $type, float $value, float $price)
    {
        $discounted = $type === 'percent'
            ? (1 - ($value / 100)) * $price
            : $price - $value;

        return (float) MeprUtils::format_float(max($discounted, 0));
    }

    /**
     * Expire the transaction.
     *
     * @return void
     */
    public function expire()
    {
        $this->expires_at = MeprUtils::ts_to_mysql_date(Time::now() - MeprUtils::days(1));
        $this->store();
        MeprEvent::record('transaction-expired', $this, ['txn_type' => $this->txn_type]);
    }

    /**
     * Cancel the old subscription if applicable. Used by one-time payments.
     *
     * @param boolean $force_cancel_artificial Whether to force cancel artificial subscriptions.
     *
     * @return MeprTransaction|false The event transaction or false if none.
     */
    public function maybe_cancel_old_sub($force_cancel_artificial = false)
    {
        $mepr_options = MeprOptions::fetch();

        try {
            $evt_txn = false;
            if ($this->is_upgrade_or_downgrade() && $this->is_one_time_payment()) {
                $pm = $this->payment_method();
                if (!$force_cancel_artificial && $pm instanceof MeprArtificialGateway && $pm->settings->manually_complete && $pm->settings->no_cancel_up_down_grade) {
                    // If this is an artifical gateway and admin must manually approve and do not cancel when admin must manually approve
                    // then don't cancel.
                    return false;
                }

                $usr = $this->user();
                $grp = $this->group();

                $old_sub = $usr->subscription_in_group($grp->ID);
                if ($old_sub) {
                    // NOTE: This was added for one specific customer, it should only be used at customers own risk,
                    // we don not support any custom development or issues that arrise from using this hook
                    // to override the default group behavior.
                    $override_default_behavior = MeprHooks::apply_filters('mepr_override_group_default_behavior_sub', false, $old_sub);

                    if (!$override_default_behavior) {
                        $evt_txn = $old_sub->latest_txn();
                        $old_sub->expire_txns(); // Expire associated transactions for the old subscription.
                        $_REQUEST['silent'] = true; // Don't want to send cancellation notices.
                        unset($_REQUEST['expire'], $_REQUEST['limit_payment_cycles']); // An upgrade is a plain cancel.
                        // PT #157053195 skip cancelled subs.
                        if ($old_sub->status !== MeprSubscription::$cancelled_str) {
                            $old_sub->cancel();
                        }
                    }
                } else {
                    $old_lifetime_txn = $usr->lifetime_subscription_in_group($grp->ID);
                    if ($old_lifetime_txn && $old_lifetime_txn->id !== $this->id) {
                        // NOTE: This was added for one specific customer, it should only be used at customers own risk,
                        // we don not support any custom development or issues that arrise from using this hook
                        // to override the default group behavior.
                        $override_default_behavior = MeprHooks::apply_filters('mepr_override_group_default_behavior_lt', false, $old_lifetime_txn);

                        if (!$override_default_behavior) {
                            $old_lifetime_txn->expires_at = MeprUtils::ts_to_mysql_date(Time::now() - MeprUtils::days(1));
                            $old_lifetime_txn->store();
                            $evt_txn = $old_lifetime_txn;
                        }
                    }
                }
            }
        } catch (Exception $e) {
            MeprUtils::debug_log("Could not cancel the previous subscription for transaction $this->id: {$e->getMessage()}");
        }

        if (!empty($evt_txn)) {
            MeprHooks::do_action('mepr_changing_subscription', $this, $evt_txn);
        }

        return $evt_txn;
    }

    /**
     * Check if the transaction can perform a specific capability.
     * Convenience method to determine what we can do with the gateway associated with the transaction
     *
     * @param string $cap The capability to check.
     *
     * @return boolean True if the capability can be performed, false otherwise.
     */
    public function can($cap)
    {
        // If the status isn't complete then the refund can't happen.
        if ($cap === 'process-refunds' && $this->status !== MeprTransaction::$complete_str) {
            return false;
        }

        $pm = $this->payment_method();

        if (!($pm instanceof MeprBaseRealGateway)) {
            return false;
        }

        if ($cap === 'process-refunds' && $pm instanceof MeprAuthorizeGateway) {
            return ($pm->can($cap) &&
              ( ( $sub = $this->subscription() &&
                  !empty($sub->cc_last4) &&
                  !empty($sub->cc_exp_month) &&
                  !empty($sub->cc_exp_year) ) ||
                ( !empty($res->cc_last4) &&
                  !empty($res->cc_exp_month) &&
                  !empty($res->cc_exp_year) ) ) );
        }

        return $pm->can($cap);
    }

    /**
     * Get the number of days in the current period for the transaction.
     *
     * @return integer|string The number of days or 'lifetime' if applicable.
     */
    public function days_in_this_period()
    {
        $mepr_options = MeprOptions::fetch();

        if (is_null($this->expires_at) || $this->expires_at === MeprUtils::db_lifetime()) {
            return 'lifetime';
        }

        $time_in_this_period = (strtotime($this->expires_at) + MeprUtils::days($mepr_options->grace_expire_days)) - strtotime($this->created_at);

        return intval(round(($time_in_this_period / MeprUtils::days(1))));
    }

    /**
     * Get the number of days until the transaction expires.
     *
     * @return integer|string The number of days or 'lifetime' if applicable.
     */
    public function days_till_expiration()
    {
        $mepr_options = MeprOptions::fetch();
        $now          = Time::now();

        if (is_null($this->expires_at) || $this->expires_at === MeprUtils::db_lifetime()) {
            return 'lifetime';
        }

        $expires_at = strtotime($this->expires_at) + MeprUtils::days($mepr_options->grace_expire_days);

        if (
            $expires_at <= $now ||
            !in_array(
                $this->status,
                [
                    self::$complete_str,
                    self::$confirmed_str,
                ],
                true
            )
        ) {
            return 0;
        }

        // Round and provide an integer ... lest we screw everything up.
        return intval(round((($expires_at - $now) / MeprUtils::days(1))));
    }

    /**
     * Process a refund for the transaction.
     *
     * @return boolean True on success, false on failure.
     *
     * @throws MeprApiException With `conflict` while an earlier refund attempt is unresolved.
     */
    public function refund()
    {
        if ($this->can('process-refunds')) {
            MeprGatewayActionService::check_refund_marker($this);

            $pm = $this->payment_method();
            return $pm->process_refund($this);
        }

        return false;
    }

    /**
     * Check if a transaction exists by its transaction number.
     *
     * @param string $trans_num The transaction number.
     *
     * @return boolean True if the transaction exists, false otherwise.
     */
    public static function txn_exists($trans_num)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $txn_count = $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i AS tr WHERE tr.trans_num=%s', $wpdb->mepr_transactions, $trans_num)
        );

        return ((int) $txn_count > 0);
    }

    /**
     * Get expired transactions.
     *
     * @return array The expired transactions.
     */
    public static function get_expired_txns()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $wpdb->get_results(
            $wpdb->prepare(
                "
                SELECT tr.id, CASE WHEN tr.subscription_id = 0 THEN 'none' ELSE sub.status END AS sub_status
                    FROM %i AS tr
                LEFT JOIN %i sub
                    ON sub.id = tr.subscription_id
                LEFT JOIN %i ev
                    ON ev.evt_id = tr.id
                    AND ev.evt_id_type = 'transactions'
                    AND (ev.event = 'expired' OR ev.event = 'transaction-expired')
                WHERE tr.expires_at <> %s
                    AND tr.status IN (%s, %s)
                    AND DATE_ADD( tr.expires_at, INTERVAL 12 HOUR ) <= %s
                    AND DATE_ADD( DATE_ADD( tr.expires_at, INTERVAL 12 HOUR ), INTERVAL 2 DAY ) >= %s
                    AND ev.id IS NULL
                    AND tr.user_id > 0
                ORDER BY tr.expires_at
                ",
                $wpdb->mepr_transactions,
                $wpdb->mepr_subscriptions,
                $wpdb->mepr_events,
                MeprUtils::db_lifetime(),
                MeprTransaction::$confirmed_str,
                MeprTransaction::$complete_str,
                MeprUtils::db_now(),
                MeprUtils::db_now()
            )
        );
    }

    /**
     * This returns a count of all the transactions that are like this one
     */
    public function txn_count()
    {
        return self::get_count_by_user_and_product($this->user_id, $this->product_id, $this->status);
    }

    /**
     * Apply tax to the transaction based on the subtotal.
     *
     * @param float   $subtotal     The subtotal amount.
     * @param integer $num_decimals The number of decimal places.
     * @param float   $gross        The gross amount.
     *
     * @return void
     */
    public function apply_tax($subtotal, $num_decimals = 2, $gross = 0.00)
    {
        $usr             = $this->user();
        $prd             = $this->product();
        $calculate_taxes = get_option('mepr_calculate_taxes');

        // Now try to calculate tax info from the user info.
        if ($prd->tax_exempt) { // Don't do taxes here yo.
            list($this->amount, $this->total, $this->tax_rate, $this->tax_amount, $this->tax_desc, $this->tax_class, $this->tax_reversal_amount) = [$gross, $gross, 0.00, 0.00, '', 'standard', 0.00];
        } elseif ($calculate_taxes) {
            // A gross differing from the subtotal means the caller knows the
            // tax-inclusive amount (an advertised price or a recorded
            // charge); the gross-preserving math keeps the total equal to
            // it, never a recomposition from rounded parts.
            if ($gross > 0 && (float) $gross !== (float) $subtotal) {
                list($this->amount, $this->total, $this->tax_rate, $this->tax_amount, $this->tax_desc, $this->tax_class, $this->tax_reversal_amount) = $usr->calculate_tax_from_gross((float) $gross, (int) $num_decimals, (int) $prd->ID);
            } else {
                list($this->amount, $this->total, $this->tax_rate, $this->tax_amount, $this->tax_desc, $this->tax_class, $this->tax_reversal_amount) = $usr->calculate_tax($subtotal, $num_decimals, $prd->ID);
            }
        } else { // If all else fails, let's blank out the tax info.
            list($this->amount, $this->total, $this->tax_rate, $this->tax_amount, $this->tax_desc, $this->tax_class, $this->tax_reversal_amount) = [$subtotal, $subtotal, 0.00, 0.00, '', 'standard', 0.00];
        }

        MeprHooks::do_action('mepr_transaction_apply_tax', $this);
    }

    /**
     * Sets up the transaction total, subtotal and tax based on a subtotal value.
     * This method also checks for inclusive vs exclusive tax.
     *
     * @param float $subtotal The subtotal amount.
     *
     * @return void
     */
    public function set_subtotal($subtotal)
    {
        $mepr_options = MeprOptions::fetch();

        if ($mepr_options->attr('tax_calc_type') === 'inclusive') {
            // The inclusive price is the gross the customer sees; keep it as
            // the authoritative amount so the total stays exactly that.
            $gross    = $subtotal;
            $usr      = $this->user();
            $subtotal = $usr->calculate_subtotal($gross, null, 2, $this->product());

            $this->apply_tax($subtotal, 2, $gross);

            return;
        }

        $this->apply_tax($subtotal, 2, $subtotal);
    }

    /**
     * Load product vars.
     *
     * @param  MeprProduct $prd          The product.
     * @param  string      $cpn_code     The coupon code.
     * @param  boolean     $set_subtotal The set subtotal.
     * @return void
     */
    public function load_product_vars($prd, $cpn_code = null, $set_subtotal = false)
    {
        $mock_cpn = (object)[
            'post_title' => null,
            'ID'         => 0,
            'trial'      => 0,
        ];

        /*
         * The coupons module resolves and validates the code against the
         * product; with no listener (stripped builds) the mock coupon keeps
         * downstream pricing intact.
         */
        $cpn = empty($cpn_code)
            ? false
            : MeprHooks::apply_filters('mepr_coupon_from_code', false, $cpn_code, ['product_id' => $prd->ID]);

        if ($cpn === false) {
            $cpn = $mock_cpn;
        }

        $this->product_id = $prd->ID;
        $this->coupon_id  = $cpn->ID;

        if ($set_subtotal) {
            // The instanceof check never autoloads. mepr:coupon-surface.
            $coupon_code = $cpn instanceof MeprCoupon ? $cpn->post_title : null;
            $this->set_subtotal(MeprUtils::maybe_round_to_minimum_amount($prd->adjusted_price($coupon_code)));
        }

        MeprHooks::do_action('mepr_transaction_applied_product_vars', $this);
    }

    /**
     * Apply a pre-resolved breakdown of the charged total to the
     * transaction's amount and tax fields.
     *
     * Used when the charging gateway's own records (an invoice, a Checkout
     * session) already carry the authoritative split, so the fields copy
     * reality instead of deriving it from a rate lookup.
     *
     * @param  array{amount:float,total:float,tax_amount:float,tax_rate:float,tax_desc:string,tax_class:string,tax_reversal_amount:float} $amount_breakdown The breakdown of the charged total.
     * @return void
     */
    public function apply_amount_breakdown(array $amount_breakdown): void
    {
        $this->amount              = $amount_breakdown['amount'];
        $this->total               = $amount_breakdown['total'];
        $this->tax_amount          = $amount_breakdown['tax_amount'];
        $this->tax_rate            = $amount_breakdown['tax_rate'];
        $this->tax_desc            = $amount_breakdown['tax_desc'];
        $this->tax_class           = $amount_breakdown['tax_class'];
        $this->tax_reversal_amount = $amount_breakdown['tax_reversal_amount'];
    }

    /**
     * The transaction's charged breakdown as the array
     * {@see self::apply_amount_breakdown()} consumes.
     *
     * The inverse of that method: it reads the stored amount and tax
     * fields back out, so a row stamped at submission can seed another
     * row (the recorded payment) with the same figures without a rate
     * lookup or a gateway round trip.
     *
     * @return array{amount:float,total:float,tax_amount:float,tax_rate:float,tax_desc:string,tax_class:string,tax_reversal_amount:float}
     */
    public function amount_breakdown(): array
    {
        return [
            'amount'              => (float) $this->amount,
            'total'               => (float) $this->total,
            'tax_amount'          => (float) $this->tax_amount,
            'tax_rate'            => (float) $this->tax_rate,
            'tax_desc'            => (string) $this->tax_desc,
            'tax_class'           => (string) $this->tax_class,
            'tax_reversal_amount' => (float) $this->tax_reversal_amount,
        ];
    }

    /**
     * Sets up the transaction total, subtotal and tax based on a gross value.
     * This will never check for tax inclusion because since it's the gross
     * kit doesn't matter (since we already know the gross amount).
     *
     * @param float $gross The gross amount.
     *
     * @return void
     */
    public function set_gross($gross)
    {
        $usr      = $this->user();
        $prd      = $this->product();
        $tax_rate = $usr->tax_rate($prd->ID);
        // A reverse charge collects no tax, so the charged gross is the net,
        // and a VAT-removal reversal on it rounds a tie half up, as the tax
        // on any net does.
        $subtotal = $usr->calculate_subtotal($gross, $tax_rate->reverse_charge ? 0 : null, 2, $prd);

        $this->apply_tax($subtotal, 2, $gross);
    }

    /**
     * Get the checkout URL for the transaction.
     *
     * @param array $args Additional query arguments.
     *
     * @return string The checkout URL.
     */
    public function checkout_url($args = [])
    {
        $mepr_options = MeprOptions::fetch();
        $payment_url  = get_permalink($this->product_id);
        $delim        = MeprAppCtrl::get_param_delimiter_char($payment_url);
        $encoded_id   = urlencode(MeprUtils::base36_encode($this->id));
        $token        = urlencode($this->checkout_token());
        $payment_url  = "{$payment_url}{$delim}action=checkout&txn={$encoded_id}&mepr_checkout_token={$token}"; // Base64 encoding or something?

        $pm = $mepr_options->payment_method($this->gateway);
        if ($pm && $pm instanceof MeprBaseRealGateway && $pm->force_ssl()) {
            $payment_url = preg_replace('!^(https?:)?//!', 'https://', $payment_url);
        }

        if (count($args)) {
            $payment_url = add_query_arg($args, $payment_url);
        }

        return $payment_url;
    }

    /**
     * Get the token that authorizes the two-page checkout for this transaction,
     * generating and storing one if it doesn't exist yet.
     *
     * @return string The checkout token, or an empty string if the transaction isn't saved.
     */
    public function checkout_token()
    {
        if ((int) $this->id <= 0) {
            return '';
        }

        $token = $this->get_meta('_mepr_checkout_token', true);

        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $this->update_meta('_mepr_checkout_token', $token);
        }

        return $token;
    }

    /**
     * Verify a checkout token supplied with a request against the stored token.
     *
     * @param string $token The token supplied with the request.
     *
     * @return boolean True if the token matches the stored token.
     */
    public function verify_checkout_token($token)
    {
        if ((int) $this->id <= 0 || !is_string($token) || $token === '') {
            return false;
        }

        $stored = $this->get_meta('_mepr_checkout_token', true);

        return is_string($stored) && $stored !== '' && hash_equals($stored, $token);
    }

    /**
     * Generate a unique transaction number.
     *
     * @return string The generated transaction number.
     */
    public static function generate_trans_num()
    {
        return uniqid('mp-txn-');
    }

    /**
     * Check if the transaction is a sub-account transaction.
     *
     * @return boolean True if it is a sub-account transaction, false otherwise.
     */
    public function is_sub_account()
    {
        return ($this->txn_type === self::$sub_account_str);
    }

    /**
     * Check if the transaction is a confirmation transaction.
     *
     * @return boolean True if it is a confirmation transaction, false otherwise.
     */
    public function is_confirmation()
    {
        return ($this->txn_type === self::$subscription_confirmation_str);
    }

    /**
     * Whether this row should show its subscription's first period rather
     * than figures of its own.
     *
     * Two kinds of row describe a first period, and they answer for
     * different reasons.
     *
     * A trialing subscription's row before any payment exists is prepared
     * with the renewal price. That is money the trial will never have
     * charged, so whatever the row carries describes nothing that happened,
     * and the subscription's first period is the only truthful figure.
     *
     * A confirmation row instead carries the first period's own figures once
     * they are baked, so it shows them. Only one recorded without money, or
     * an unsaved row, has nothing of its own to show.
     *
     * The fill is idempotent where the first period is genuinely free: a
     * free trial's breakdown is 0.00, so such a row keeps showing 0.00.
     *
     * Callers apply the breakdown themselves and must not store the row
     * afterward: this describes a RENDER, and the stored figures stand.
     *
     * @param  MeprSubscription $sub The row's subscription.
     * @return boolean
     */
    public function needs_first_period_figures(MeprSubscription $sub): bool
    {
        if ($sub->trial && $sub->trial_days > 0 && $sub->txn_count < 1) {
            return true;
        }

        return $this->txn_type === self::$subscription_confirmation_str
            && (empty($this->id) || (float) $this->total === 0.00);
    }

    /**
     * Check if the transaction is a rebill transaction.
     *
     * @return boolean True if it is a rebill transaction, false otherwise.
     */
    public function is_rebill()
    {
        $payment_index = $this->subscription_payment_index();
        return ($payment_index !== false && is_numeric($payment_index) && (int)$payment_index > 1);
    }

    /**
     * If this transaction is complete and part of a subscription then this
     * returns the number of rebills up to this current rebill--otherwise it
     * returns false.
     *
     * @return integer|false The payment index or false if not applicable.
     */
    public function subscription_payment_index()
    {
        global $wpdb;

        $status_array = [self::$complete_str,self::$refunded_str];
        if (
            $this->txn_type === self::$payment_str &&
            in_array($this->status, $status_array, true) &&
            $this->subscription_id > 0
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            return (int) $wpdb->get_var(
                $wpdb->prepare(
                    '
                    SELECT COUNT(*)
                        FROM %i AS t
                    WHERE
                        (
                            (t.txn_type = %s AND t.status IN (%s, %s))
                            OR (t.status = %s AND (SELECT sub.prorated_trial
                            FROM %i AS sub
                            WHERE sub.id = t.subscription_id AND sub.trial_amount = 0.00 AND sub.trial = 1) = 1)
                        )
                        AND t.subscription_id=%d
                        AND t.created_at <= %s
                    ',
                    $wpdb->mepr_transactions,
                    self::$payment_str,
                    self::$complete_str,
                    self::$refunded_str,
                    self::$confirmed_str,
                    $wpdb->mepr_subscriptions,
                    $this->subscription_id,
                    $this->created_at
                )
            );
        }

        // If this is not a subscription payment then this value is irrelevant.
        return false;
    }

    /*****
     * MAGIC METHOD HANDLERS
     *****/

    /**
     * Get the tracking subtotal for the transaction.
     * Currently only used in mepr_ecommerce_tracking shortcodes
     *
     * @param string $mgm The magic method operation.
     * @param string $val The value to set (unused).
     *
     * @return float The tracking subtotal.
     */
    protected function mgm_tracking_subtotal($mgm, $val = '')
    {
        switch ($mgm) {
            case 'get':
                if ($this->rec->txn_type === MeprTransaction::$subscription_confirmation_str) {
                    // A confirmation row carrying the first period's charged
                    // figures reports them; the subscription derivation
                    // serves legacy zeroed rows.
                    if ((float) $this->rec->total > 0) {
                        return $this->rec->amount;
                    }

                    $sub = new MeprSubscription($this->rec->subscription_id);

                    if ($sub->trial) {
                        return $sub->trial_amount;
                    } else {
                        return $sub->price;
                    }
                } else {
                    return $this->rec->amount;
                }
        }
    }

    /**
     * Get the tracking total for the transaction.
     * Currently only used in mepr_ecommerce_tracking shortcodes
     *
     * @param string $mgm The magic method operation.
     * @param string $val The value to set (unused).
     *
     * @return float The tracking total.
     */
    protected function mgm_tracking_total($mgm, $val = '')
    {
        switch ($mgm) {
            case 'get':
                if ($this->rec->txn_type === MeprTransaction::$subscription_confirmation_str) {
                    // A confirmation row carrying the first period's charged
                    // figures reports them; the subscription derivation
                    // serves legacy zeroed rows.
                    if ((float) $this->rec->total > 0) {
                        return $this->rec->total;
                    }

                    $sub = new MeprSubscription($this->rec->subscription_id);

                    if ($sub->trial) {
                        return $sub->trial_total;
                    } else {
                        return $sub->total;
                    }
                } else {
                    return $this->rec->total;
                }
        }
    }

    /**
     * Get the tracking tax amount for the transaction.
     * Currently only used in mepr_ecommerce_tracking shortcodes
     *
     * @param string $mgm The magic method operation.
     * @param string $val The value to set (unused).
     *
     * @return float The tracking tax amount.
     */
    protected function mgm_tracking_tax_amount($mgm, $val = '')
    {
        switch ($mgm) {
            case 'get':
                if ($this->rec->txn_type === MeprTransaction::$subscription_confirmation_str) {
                    // A confirmation row carrying the first period's charged
                    // figures reports them; the subscription derivation
                    // serves legacy zeroed rows.
                    if ((float) $this->rec->total > 0) {
                        return $this->rec->tax_amount;
                    }

                    $sub = new MeprSubscription($this->rec->subscription_id);

                    if ($sub->trial) {
                        return $sub->trial_tax_amount;
                    } else {
                        return $sub->tax_amount;
                    }
                } else {
                    return $this->tax_amount;
                }
        }
    }

    /**
     * Get the tracking tax rate for the transaction.
     * Currently only used in mepr_ecommerce_tracking shortcodes
     *
     * @param string $mgm The magic method operation.
     * @param string $val The value to set (unused).
     *
     * @return float The tracking tax rate.
     */
    protected function mgm_tracking_tax_rate($mgm, $val = '')
    {
        switch ($mgm) {
            case 'get':
                if ($this->rec->txn_type === MeprTransaction::$subscription_confirmation_str) {
                    // A confirmation row carrying the first period's charged
                    // figures reports them; the subscription derivation
                    // serves legacy zeroed rows.
                    if ((float) $this->rec->total > 0) {
                        return $this->rec->tax_rate;
                    }

                    $sub = new MeprSubscription($this->rec->subscription_id);
                    return $sub->tax_rate;
                } else {
                    return $this->tax_rate;
                }
        }
    }

    /**
     * Get the first transaction ID for tracking purposes.
     *
     * @param string $mgm The magic method operation.
     * @param string $val The value to set (unused).
     *
     * @return integer The first transaction ID.
     */
    protected function mgm_first_txn_id($mgm, $val = '')
    {
        switch ($mgm) {
            case 'get':
                return $this->rec->id;
        }
    }

    /**
     * Get the latest transaction ID for tracking purposes.
     *
     * @param string $mgm The magic method operation.
     * @param string $val The value to set (unused).
     *
     * @return integer The latest transaction ID.
     */
    protected function mgm_latest_txn_id($mgm, $val = '')
    {
        switch ($mgm) {
            case 'get':
                return $this->rec->id;
        }
    }

    /**
     * Build SQL condition for date range filtering.
     *
     * @param  string $date_range_filter The date range filter value.
     * @param  string $date_field        The date field to filter on.
     * @param  array  $params            The parameters array containing date_start and date_end.
     * @return string Empty string if no filtering should be applied, otherwise the SQL condition.
     */
    private static function build_date_filter_query(string $date_range_filter, string $date_field, array $params): string
    {
        // Return empty string if date_range_filter is 'all' or required parameters are missing.
        if ($date_range_filter === 'all' || empty($params['date_start']) || empty($params['date_end'])) {
            return '';
        }

        global $wpdb;

        $date_field = in_array($date_field, (MeprTransactionsHelper::get_date_filter_fields(true)), true) ? $date_field : 'created_at';

        $start_date = sanitize_text_field($params['date_start']);
        $end_date   = $params['date_end'] > $start_date ? sanitize_text_field($params['date_end']) : $start_date;
        try {
            // Convert dates from site timezone to UTC for proper comparison.
            $site_timezone = MeprUtils::get_timezone();

            // Convert start date from site timezone to UTC (start of day).
            $start_datetime = new DateTime($start_date . ' 00:00:00', $site_timezone);
            $start_utc      = $start_datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

            // Convert end date from site timezone to UTC (end of day).
            $end_datetime = new DateTime($end_date . ' 23:59:59', $site_timezone);
            $end_utc      = $end_datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            MeprUtils::debug_log('Error converting dates for transaction date filter: ' . $e->getMessage());
            return '';
        }

        return $wpdb->prepare(
            "tr.{$date_field} BETWEEN %s AND %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $date_field is checked against the allowed fields above.
            $start_utc,
            $end_utc
        ) ?: '';
    }
}
