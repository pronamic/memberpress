<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprReports
{
    /**
     * Valid date bound to a disabled date filter, since strict SQL modes reject ''.
     */
    private const NO_DATE = '1000-01-01';

    /**
     * SQL basis for primary-currency report aggregates: amount_primary when set, else the
     * charged amount (unbackfilled/legacy rows). Static SQL — safe inside prepared queries.
     *
     * @param  string $alias Optional table alias.
     * @return string
     */
    public static function primary_amount_sql($alias = '')
    {
        $p = $alias !== '' ? $alias . '.' : '';

        return "CASE WHEN {$p}amount_primary > 0 THEN {$p}amount_primary ELSE {$p}amount END";
    }

    /**
     * SQL for the tax amount in the primary currency, derived per row at the transaction's own
     * conversion ratio (divide-by-zero guarded). Static SQL — safe inside prepared queries.
     *
     * @param  string $alias Optional table alias.
     * @return string
     */
    public static function primary_tax_sql($alias = '')
    {
        $p = $alias !== '' ? $alias . '.' : '';

        return "CASE WHEN {$p}amount > 0 THEN {$p}tax_amount * (" . self::primary_amount_sql($alias) . ") / {$p}amount ELSE {$p}tax_amount END";
    }

    /**
     * SQL for the gross total in the primary currency, derived per row at the transaction's own
     * conversion ratio (no total_primary column exists). Static SQL — safe inside prepared queries.
     *
     * @param  string $alias Optional table alias.
     * @return string
     */
    public static function primary_total_sql($alias = '')
    {
        $p = $alias !== '' ? $alias . '.' : '';

        return "CASE WHEN {$p}amount > 0 THEN {$p}total * (" . self::primary_amount_sql($alias) . ") / {$p}amount ELSE {$p}total END";
    }

    /**
     * Query the primary-currency totals of payment transactions.
     *
     * Every filter is optional: a missing, empty or zero value switches it off. Rows are grouped by
     * day, month or status when asked to; otherwise one row covers every match, and no row comes
     * back when nothing matches.
     *
     * @param array $args The filters and the grouping. Keys: statuses (array of statuses to include),
     *                    year, month, day, product (ID, or null or 'all' for every product), start and
     *                    end (inclusive Y-m-d bounds, used together), recurring (only payments of
     *                    subscriptions with more than one complete or refunded payment) and group
     *                    ('day', 'month' or 'status').
     *
     * @return array Rows holding mepr_period (day or month), mepr_status, cnt, amount, tax and total.
     */
    private static function transaction_totals(array $args)
    {
        global $wpdb;

        $statuses = $args['statuses'];

        if (!$statuses) {
            return [];
        }

        $year      = (int) ($args['year'] ?? 0);
        $month     = (int) ($args['month'] ?? 0);
        $day       = (int) ($args['day'] ?? 0);
        $product   = $args['product'] ?? null;
        $product   = ($product === null || $product === 'all') ? 0 : (int) $product;
        $has_range = (int) isset($args['start'], $args['end']);
        $recurring = (int) !empty($args['recurring']);
        $group     = (int) array_search($args['group'] ?? '', ['', 'day', 'month', 'status'], true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT y.mepr_period, y.mepr_status, COUNT(*) AS cnt,
                    SUM(y.amt) AS amount, SUM(y.tax) AS tax, SUM(y.amt) + SUM(y.tax) AS total
                FROM (
                    SELECT x.mepr_period, x.mepr_status, x.amt,
                        CASE WHEN x.amount > 0 THEN x.tax_amount * x.amt / x.amount ELSE x.tax_amount END AS tax
                    FROM (
                        SELECT CASE %d
                                WHEN 1 THEN DAY(t.created_at)
                                WHEN 2 THEN MONTH(t.created_at)
                                ELSE 0
                            END AS mepr_period,
                            CASE %d WHEN 3 THEN t.status ELSE \'\' END AS mepr_status,
                            t.amount, t.tax_amount,
                            CASE WHEN t.amount_primary > 0 THEN t.amount_primary ELSE t.amount END AS amt
                        FROM %i AS t
                        WHERE t.txn_type = %s
                        AND t.status IN (' . implode(',', array_fill(0, count($statuses), '%s')) . ')
                        AND (%d = 0 OR YEAR(t.created_at) = %d)
                        AND (%d = 0 OR MONTH(t.created_at) = %d)
                        AND (%d = 0 OR DAY(t.created_at) = %d)
                        AND (%d = 0 OR t.product_id = %d)
                        AND (%d = 0 OR (DATE(t.created_at) >= %s AND DATE(t.created_at) <= %s))
                        AND (%d = 0 OR t.subscription_id IN (
                            SELECT r.subscription_id
                            FROM %i AS r
                            WHERE r.subscription_id > 0
                            AND (r.status = %s OR r.status = %s)
                            AND r.txn_type = %s
                            GROUP BY r.subscription_id
                            HAVING COUNT(*) > 1
                        ))
                    ) AS x
                ) AS y
                GROUP BY y.mepr_period, y.mepr_status',
                array_merge(
                    [$group, $group, $wpdb->mepr_transactions, MeprTransaction::$payment_str],
                    $statuses,
                    [
                        $year,
                        $year,
                        $month,
                        $month,
                        $day,
                        $day,
                        $product,
                        $product,
                        $has_range,
                        $args['start'] ?? self::NO_DATE,
                        $args['end'] ?? self::NO_DATE,
                        $recurring,
                        $wpdb->mepr_transactions,
                        MeprTransaction::$complete_str,
                        MeprTransaction::$refunded_str,
                        MeprTransaction::$payment_str,
                    ]
                )
            )
        );
    }

    /**
     * Build one row of the per-day, per-month and widget reports.
     *
     * The p, f, c and r columns hold the pending, failed, complete and refunded figures: amounts
     * (null when empty) or counts ('0' when empty). Amount rows can also carry x, the tax of the
     * complete rows, and t, the amount plus tax of the complete and refunded rows.
     *
     * @param array   $row            The leading columns of the row, such as the period.
     * @param string  $type           The type of data ('amounts' or 'counts').
     * @param boolean $with_tax_total Whether amount rows get the x and t columns.
     * @param array   $filters        The filters passed to transaction_totals().
     *
     * @return object The row.
     */
    private static function period_row(array $row, $type, $with_tax_total, array $filters)
    {
        $by_status = [];
        $statuses  = [
            'p' => MeprTransaction::$pending_str,
            'f' => MeprTransaction::$failed_str,
            'c' => MeprTransaction::$complete_str,
            'r' => MeprTransaction::$refunded_str,
        ];

        $rows = self::transaction_totals($filters + [
            'statuses' => array_values($statuses),
            'group'    => 'status',
        ]);

        foreach ($rows as $totals) {
            $by_status[$totals->mepr_status] = $totals;
        }

        $amounts = ($type === 'amounts');
        $figure  = $amounts ? 'amount' : 'cnt';

        foreach ($statuses as $key => $status) {
            $row[$key] = isset($by_status[$status]) ? $by_status[$status]->$figure : ($amounts ? null : '0');
        }

        if ($amounts && $with_tax_total) {
            $complete = $by_status[MeprTransaction::$complete_str] ?? null;
            $refunded = $by_status[MeprTransaction::$refunded_str] ?? null;

            $row['x'] = $complete->tax ?? null;

            /*
             * The total is null unless a tax figure exists, and rows without tax still add their amount.
             */
            $taxes    = array_filter([$complete->tax ?? null, $refunded->tax ?? null], static fn($tax) => $tax !== null);
            $row['t'] = $taxes
                ? (string) (array_sum($taxes) + (float) ($complete->amount ?? 0) + (float) ($refunded->amount ?? 0))
                : null;
        }

        return (object) $row;
    }

    /**
     * Get the count of transactions based on status and optional date and product filters.
     *
     * @param string  $status  The transaction status.
     * @param boolean $day     The day filter.
     * @param boolean $month   The month filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return integer The count of transactions.
     */
    public static function get_transactions_count($status, $day = false, $month = false, $year = false, $product = null)
    {
        return (int) (self::transaction_totals([
            'statuses' => [$status],
            'year'     => $year,
            'month'    => $month,
            'day'      => $day,
            'product'  => $product,
        ])[0]->cnt ?? 0);
    }

    /**
     * Get the total revenue based on optional date and product filters.
     *
     * @param boolean $month   The month filter.
     * @param boolean $day     The day filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return float The total revenue.
     */
    public static function get_revenue($month = false, $day = false, $year = false, $product = null)
    {
        return self::transaction_totals([
            'statuses' => [MeprTransaction::$complete_str],
            'year'     => $year,
            'month'    => $month,
            'day'      => $day,
            'product'  => $product,
        ])[0]->amount ?? null;
    }

    /**
     * Get the total collected amount including tax based on optional date and product filters.
     *
     * @param boolean $month   The month filter.
     * @param boolean $day     The day filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return float The total collected amount.
     */
    public static function get_collected($month = false, $day = false, $year = false, $product = null)
    {
        return self::transaction_totals([
            'statuses' => [MeprTransaction::$complete_str, MeprTransaction::$refunded_str],
            'year'     => $year,
            'month'    => $month,
            'day'      => $day,
            'product'  => $product,
        ])[0]->total ?? null;
    }

    /**
     * Get the total refunds including tax based on optional date and product filters.
     *
     * @param boolean $month   The month filter.
     * @param boolean $day     The day filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return float The total refunds.
     */
    public static function get_refunds($month = false, $day = false, $year = false, $product = null)
    {
        return (float) (self::transaction_totals([
            'statuses' => [MeprTransaction::$refunded_str],
            'year'     => $year,
            'month'    => $month,
            'day'      => $day,
            'product'  => $product,
        ])[0]->total ?? 0);
    }

    /**
     * Get the total taxes based on optional date and product filters.
     *
     * @param boolean $month   The month filter.
     * @param boolean $day     The day filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return float The total taxes.
     */
    public static function get_taxes($month = false, $day = false, $year = false, $product = null)
    {
        return self::transaction_totals([
            'statuses' => [MeprTransaction::$complete_str],
            'year'     => $year,
            'month'    => $month,
            'day'      => $day,
            'product'  => $product,
        ])[0]->tax ?? null;
    }

    /**
     * Get widget data for transactions based on type.
     *
     * @param string $type The type of data to retrieve ('amounts' or 'counts').
     *
     * @return array The widget data.
     */
    public static function get_widget_data($type = 'amounts')
    {
        $results = [];
        $time    = time();

        for ($i = 6; $i >= 0; $i--) {
            $ts = $time - MeprUtils::days($i);

            $results[$i] = self::period_row(
                ['date' => gmdate('M j', $ts)],
                $type,
                false,
                [
                    'year'  => gmdate('Y', $ts),
                    'month' => gmdate('n', $ts),
                    'day'   => gmdate('j', $ts),
                ]
            );
        }

        return $results;
    }

    /**
     * Get pie chart data for transactions based on year and month.
     *
     * @param boolean $year  The year filter.
     * @param boolean $month The month filter.
     *
     * @return array The pie chart data.
     */
    public static function get_pie_data($year = false, $month = false)
    {
        global $wpdb;

        $year  = (int) $year;
        $month = (int) $month;

        // A zero year or month disables that filter.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT p.post_title AS product, COUNT(t.id) AS transactions
                FROM %i AS t
                LEFT JOIN %i AS p
                ON t.product_id = p.ID
                WHERE t.status = %s
                AND t.txn_type = %s
                AND (%d = 0 OR YEAR(t.created_at) = %d)
                AND (%d = 0 OR MONTH(t.created_at) = %d)
                GROUP BY t.product_id',
                $wpdb->mepr_transactions,
                $wpdb->posts,
                MeprTransaction::$complete_str,
                MeprTransaction::$payment_str,
                $year,
                $year,
                $month,
                $month
            )
        );
    }

    /**
     * Get monthly data for transactions based on type, month, year, and product.
     *
     * @param string  $type    The type of data to retrieve ('amounts' or 'counts').
     * @param integer $month   The month filter.
     * @param integer $year    The year filter.
     * @param mixed   $product The product filter.
     * @param array   $q       Unused. Kept for backward compatibility.
     *
     * @return array The monthly data.
     */
    public static function get_monthly_data($type, $month, $year, $product, $q = [])
    {
        $results       = [];
        $days_in_month = gmdate('t', mktime(0, 0, 0, $month, 1, $year));

        for ($i = 1; $i <= $days_in_month; $i++) {
            $results[$i] = self::period_row(
                ['day' => (string) $i],
                $type,
                true,
                [
                    'year'    => $year,
                    'month'   => $month,
                    'day'     => $i,
                    'product' => $product,
                ]
            );
        }

        return $results;
    }

    /**
     * Get yearly data for transactions based on type, year, and product.
     *
     * @param string  $type    The type of data to retrieve ('amounts' or 'counts').
     * @param integer $year    The year filter.
     * @param mixed   $product The product filter.
     * @param array   $q       Unused. Kept for backward compatibility.
     *
     * @return array The yearly data.
     */
    public static function get_yearly_data($type, $year, $product, $q = [])
    {
        $results = [];

        for ($i = 1; $i <= 12; $i++) {
            $results[$i] = self::period_row(
                ['month' => (string) $i],
                $type,
                true,
                [
                    'year'    => $year,
                    'month'   => $i,
                    'product' => $product,
                ]
            );
        }

        return $results;
    }

    /**
     * Get the first year of transactions.
     *
     * @return integer The first year of transactions.
     */
    public static function get_first_year()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $year = $wpdb->get_var($wpdb->prepare(
            'SELECT YEAR(created_at) ' .
            'FROM %i ' .
            'WHERE txn_type = %s ' .
            'ORDER BY created_at ' .
            'LIMIT 1',
            $wpdb->mepr_transactions,
            MeprTransaction::$payment_str
        ));

        if ($year) {
            return (int) $year;
        }

        return (int) gmdate('Y');
    }

    /**
     * Get the last year of transactions.
     *
     * @return integer The last year of transactions.
     */
    public static function get_last_year()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $year = $wpdb->get_var($wpdb->prepare(
            'SELECT YEAR(created_at) ' .
            'FROM %i ' .
            'WHERE txn_type = %s ' .
            'ORDER BY created_at DESC ' .
            'LIMIT 1',
            $wpdb->mepr_transactions,
            MeprTransaction::$payment_str
        ));

        if ($year) {
            return (int) $year;
        }

        return (int) gmdate('Y');
    }

    /**
     * Get the total count of members with transactions.
     *
     * @return integer The total count of members.
     */
    public static function get_total_members_count()
    {
        global $wpdb;

        $sql = 'SELECT COUNT(u.ID)
                FROM %i AS u
                WHERE 0 < (SELECT COUNT(tr.user_id) FROM %i AS tr WHERE tr.user_id=u.ID' .
                self::membership_txn_sql('tr') . ')';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                $sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- membership_txn_sql() returns prepared SQL.
                $wpdb->users,
                $wpdb->mepr_transactions
            )
        );
    }

    /**
     * Get the total count of WordPress users.
     *
     * @return integer The total count of WordPress users.
     */
    public static function get_total_wp_users_count()
    {
        $result = count_users();
        return $result['total_users'];
    }

    /**
     * Get the count of active members based on transaction status.
     *
     * @return integer The count of active members.
     */
    public static function get_active_members_count()
    {
        global $wpdb;

        $sql = '
                SELECT COUNT(DISTINCT u.ID)
                FROM %i AS tr
                INNER JOIN %i AS u
                ON u.ID=tr.user_id
                WHERE (tr.expires_at >= %s OR tr.expires_at IS NULL OR tr.expires_at = %s) AND tr.status IN (%s, %s)
                ' . self::membership_txn_sql('tr');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return $wpdb->get_var(
            $wpdb->prepare(
                $sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- membership_txn_sql() returns prepared SQL.
                $wpdb->mepr_transactions,
                $wpdb->users,
                MeprUtils::db_now(),
                MeprUtils::db_lifetime(),
                MeprTransaction::$complete_str,
                MeprTransaction::$confirmed_str
            )
        );
    }

    /**
     * SQL condition that keeps Membership transactions, untyped and deleted products included. Empty while the cart is off.
     *
     * @param  string $alias The transactions table alias.
     * @return string
     */
    public static function membership_txn_sql(string $alias): string
    {
        global $wpdb;

        if (!MeprOptions::cart_enabled()) {
            return '';
        }

        $types = MeprProduct::non_membership_types();

        return $wpdb->prepare(
            ' AND NOT EXISTS (SELECT 1 FROM %i AS pm WHERE pm.post_id = %i.product_id AND pm.meta_key = %s' .
            ' AND pm.meta_value IN (' . implode(',', array_fill(0, count($types), '%s')) . '))',
            array_merge([$wpdb->postmeta, $alias, MeprProduct::$type_str], $types)
        );
    }

    /**
     * Get the count of inactive members based on transaction status.
     *
     * @return integer The count of inactive members.
     */
    public static function get_inactive_members_count()
    {
        global $wpdb;

        $sql = '
                SELECT COUNT(u.ID)
                FROM %i AS u
                WHERE u.ID NOT IN (
                    SELECT tr.user_id
                    FROM %i AS tr
                    WHERE (tr.expires_at >= %s OR tr.expires_at IS NULL OR tr.expires_at = %s)
                    AND tr.status IN (%s, %s)' . self::membership_txn_sql('tr') . '
                )
                AND 0 < (
                    SELECT COUNT(tr2.user_id)
                    FROM %i AS tr2
                    WHERE tr2.user_id=u.ID' . self::membership_txn_sql('tr2') . '
                )
                ';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return $wpdb->get_var(
            $wpdb->prepare(
                $sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- membership_txn_sql() returns prepared SQL.
                $wpdb->users,
                $wpdb->mepr_transactions,
                MeprUtils::db_now(),
                MeprUtils::db_lifetime(),
                MeprTransaction::$complete_str,
                MeprTransaction::$confirmed_str,
                $wpdb->mepr_transactions
            )
        );
    }

    /**
     * Get the count of free active members.
     *
     * @return integer The count of free active members.
     */
    public static function get_free_active_members_count()
    {
        return self::get_free_or_paid_active_members_count();
    }

    /**
     * Get the count of paid active members.
     *
     * @return integer The count of paid active members.
     */
    public static function get_paid_active_members_count()
    {
        return self::get_free_or_paid_active_members_count(true);
    }

    /**
     * Get the count of free or paid active members.
     *
     * @param boolean $paid Whether to count paid members.
     *
     * @return integer The count of free or paid active members.
     */
    private static function get_free_or_paid_active_members_count($paid = false)
    {
        global $wpdb;

        $paid = (int) (bool) $paid;

        // A subscription's first period is booked on both a payment row
        // (complete) and a confirmation row (confirmed, never complete).
        // Summing the total of complete rows only avoids double-counting
        // it, while the status filter still counts a confirmation-only
        // member (a free trial) as an active member.
        $sql = 'SELECT COUNT(*) AS famc
                FROM ( SELECT t.user_id AS user_id,
                    SUM(CASE WHEN t.status = %s THEN (
                        CASE WHEN t.amount > 0
                            THEN t.total
                               * (CASE WHEN t.amount_primary > 0 THEN t.amount_primary ELSE t.amount END)
                               / t.amount
                            ELSE t.total
                        END
                    ) ELSE 0 END) AS lv
                    FROM %i AS t
                    WHERE t.status IN (%s,%s)
                    AND ( t.expires_at = %s OR t.expires_at >= %s )
                    AND t.user_id > 0' . self::membership_txn_sql('t') . '
                    GROUP BY t.user_id ) as lvsums
                WHERE (%d = 1 AND lvsums.lv > 0) OR (%d = 0 AND lvsums.lv <= 0)';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                $sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- membership_txn_sql() returns prepared SQL.
                MeprTransaction::$complete_str,
                $wpdb->mepr_transactions,
                MeprTransaction::$complete_str,
                MeprTransaction::$confirmed_str,
                MeprUtils::db_lifetime(),
                MeprUtils::db_now(),
                $paid,
                $paid
            )
        );
    }

    /**
     * Get the average lifetime value of members.
     *
     * @return float The average lifetime value.
     */
    public static function get_average_lifetime_value()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return $wpdb->get_var($wpdb->prepare(
            'SELECT ROUND(AVG(lv), 2) AS alv
            FROM ( SELECT SUM(CASE WHEN t.amount_primary > 0 THEN t.amount_primary ELSE t.amount END) AS lv
            FROM %i AS t
            WHERE t.txn_type = %s
            AND t.status = %s
            GROUP BY t.user_id ) as lvsums',
            $wpdb->mepr_transactions,
            MeprTransaction::$payment_str,
            MeprTransaction::$complete_str
        ));
    }

    /**
     * Get the average number of payments per member.
     *
     * @return float The average number of payments per member.
     */
    public static function get_average_payments_per_member()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return $wpdb->get_var($wpdb->prepare(
            'SELECT AVG(p.num) AS appm
            FROM ( SELECT COUNT(*) AS num
            FROM %i AS t
            WHERE t.status=%s
            AND t.txn_type=%s
            GROUP BY t.user_id ) as p',
            $wpdb->mepr_transactions,
            MeprTransaction::$complete_str,
            MeprTransaction::$payment_str
        ));
    }

    /**
     * Get the percentage of members who rebill.
     *
     * @return float The percentage of members who rebill.
     */
    public static function get_percentage_members_who_rebill()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $res = $wpdb->get_col(
            $wpdb->prepare(
                '
                SELECT COUNT(*) AS num
                FROM %i AS t
                WHERE t.status = %s
                AND t.txn_type = %s
                AND ( SELECT tr.id
                    FROM %i AS tr
                    WHERE tr.status=%s
                    AND tr.txn_type=%s
                    AND tr.user_id=t.user_id
                    AND tr.expires_at <> \'0000-00-00 00:00:00\'
                    AND tr.expires_at < %s
                    ORDER BY tr.id ASC
                    LIMIT 1 ) IS NOT NULL
                GROUP BY t.user_id
                ',
                $wpdb->mepr_transactions,
                MeprTransaction::$complete_str,
                MeprTransaction::$payment_str,
                $wpdb->mepr_transactions,
                MeprTransaction::$complete_str,
                MeprTransaction::$payment_str,
                gmdate('Y-m-d H:i:s')
            )
        );

        if (empty($res)) {
            return 0;
        }

        $gt_two = 0;
        foreach ($res as $num) {
            if ($num > 1) {
                ++$gt_two;
            }
        }

        return (($gt_two / count($res)) * 100);
    }

    /**
     * Format a date based on month, day, and year parameters.
     *
     * @param integer $month  The month value.
     * @param integer $day    The day value.
     * @param integer $year   The year value.
     * @param string  $format The date format string.
     *
     * @return string The formatted date.
     */
    public static function make_table_date($month, $day, $year, $format = 'm/d/Y')
    {
        $ts = mktime(0, 0, 1, $month, $day, $year);
        return MeprUtils::get_date_from_ts($ts, $format);
    }

    /**
     * Get subscription statistics based on creation date.
     *
     * @param boolean $created_since The creation date filter.
     *
     * @return object The subscription statistics.
     */
    public static function subscription_stats($created_since = false)
    {
        global $wpdb;

        // A zero flag disables the created-since filter.
        $since     = (int) !empty($created_since);
        $since_val = $since ? $created_since : self::NO_DATE;

        /*
         * Grouped by currency so mixed-currency stores can be combined in the primary currency.
         * A subscription's currency is stored at creation; empty = assume primary.
         */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $currency_rows = $wpdb->get_results(
            $wpdb->prepare(
                '
        SELECT currency,
               COUNT(*) AS row_count,
               IFNULL(SUM(CASE WHEN status=%s THEN 1 ELSE 0 END), 0) AS pending,
               IFNULL(SUM(CASE WHEN status=%s THEN 1 ELSE 0 END), 0) AS enabled,
               IFNULL(SUM(CASE WHEN status=%s THEN 1 ELSE 0 END), 0) AS suspended,
               IFNULL(SUM(CASE WHEN status=%s THEN 1 ELSE 0 END), 0) AS cancelled,
               IFNULL(SUM(CASE WHEN status=%s THEN total ELSE 0 END), 0.00) AS pending_sum_total,
               IFNULL(SUM(CASE WHEN status=%s THEN total ELSE 0 END), 0.00) AS enabled_sum_total,
               IFNULL(SUM(CASE WHEN status=%s THEN total ELSE 0 END), 0.00) AS suspended_sum_total,
               IFNULL(SUM(CASE WHEN status=%s THEN total ELSE 0 END), 0.00) AS cancelled_sum_total
          FROM %i
         WHERE (%d = 0 OR created_at >= %s)
         GROUP BY currency
      ',
                MeprSubscription::$pending_str,
                MeprSubscription::$active_str,
                MeprSubscription::$suspended_str,
                MeprSubscription::$cancelled_str,
                MeprSubscription::$pending_str,
                MeprSubscription::$active_str,
                MeprSubscription::$suspended_str,
                MeprSubscription::$cancelled_str,
                $wpdb->mepr_subscriptions,
                $since,
                $since_val
            ),
            ARRAY_A
        );

        // Combine buckets: recurring totals convert at CURRENT rates (a subscription's primary
        // value floats with FX, unlike a historical charge). Averages keep the original
        // semantics: status sum divided by the count of ALL subscriptions.
        $primary  = strtoupper(MeprOptions::fetch()->currency_code ?: 'USD');
        $statuses = ['pending', 'enabled', 'suspended', 'cancelled'];
        $stats    = [
            'pending' => 0,
            'enabled' => 0,
            'suspended' => 0,
            'cancelled' => 0,
        ];
        $sums     = array_fill_keys($statuses, 0.0);
        $all_rows = 0;

        foreach ((array) $currency_rows as $row) {
            $bucket_currency = strtoupper((string) ($row['currency'] ?? '')) ?: $primary;
            $all_rows       += (int) $row['row_count'];

            foreach ($statuses as $status) {
                $stats[$status] += (int) $row[$status];

                $sum = (float) $row[$status . '_sum_total'];
                if ($sum !== 0.0 && $bucket_currency !== $primary) {
                    $sum = MeprExchangeRateService::convert($sum, $bucket_currency, $primary);
                }
                $sums[$status] += $sum;
            }
        }

        foreach ($statuses as $status) {
            $stats[$status . '_sum_total']     = round($sums[$status], 2);
            $stats[$status . '_average_total'] = $all_rows > 0 ? round($sums[$status] / $all_rows, 2) : 0.00;
        }

        $wpdb->query('SET SQL_BIG_SELECTS=1'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Session setting, no WP API.

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $active = $wpdb->get_row(
            $wpdb->prepare(
                '
      SELECT COUNT(*) AS active,
             IFNULL(SUM(CASE WHEN s.status=%s THEN 1 ELSE 0 END), 0) AS active_and_enabled
        FROM %i AS s
        JOIN %i AS t
          ON t.subscription_id=s.id
         AND t.status IN (%s,%s)
         AND ( t.expires_at = %s
             OR ( t.expires_at <> %s
                AND t.expires_at=(
                  SELECT MAX(t2.expires_at)
                    FROM %i as t2
                   WHERE t2.subscription_id=s.id
                     AND t2.status IN (%s,%s)
                )
             )
         )
       WHERE (%d = 0 OR s.created_at >= %s)
      ',
                MeprSubscription::$active_str,
                $wpdb->mepr_subscriptions,
                $wpdb->mepr_transactions,
                MeprTransaction::$confirmed_str,
                MeprTransaction::$complete_str,
                MeprUtils::db_lifetime(),
                MeprUtils::db_lifetime(),
                $wpdb->mepr_transactions,
                MeprTransaction::$confirmed_str,
                MeprTransaction::$complete_str,
                $since,
                $since_val
            ),
            ARRAY_A
        );

        // Because we're dealing with sums & counts $stats should always be an array.
        $stats = array_merge($stats, $active);

        return (object)$stats;
    }

    /**
     * Get transaction statistics based on creation date.
     *
     * @param boolean $created_since The creation date filter.
     *
     * @return object The transaction statistics.
     */
    public static function transaction_stats($created_since = false)
    {
        global $wpdb;

        // A zero flag disables the created-since filter.
        $since = (int) !empty($created_since);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        return $wpdb->get_row(
            $wpdb->prepare(
                '
        SELECT IFNULL(SUM(CASE WHEN x.txn_type=%s AND x.status=%s THEN 1 ELSE 0 END), 0) AS pending,
               IFNULL(SUM(CASE WHEN x.txn_type=%s AND x.status=%s THEN 1 ELSE 0 END), 0) AS failed,
               IFNULL(SUM(CASE WHEN x.txn_type=%s AND x.status=%s THEN 1 ELSE 0 END), 0) AS complete,
               IFNULL(SUM(CASE WHEN x.txn_type=%s AND x.status=%s THEN 1 ELSE 0 END), 0) AS refunded,
               IFNULL(ROUND(AVG(CASE WHEN x.txn_type=%s AND x.status=%s THEN x.ptotal ELSE 0 END),2), 0.00) AS pending_average_total,
               IFNULL(ROUND(AVG(CASE WHEN x.txn_type=%s AND x.status=%s THEN x.ptotal ELSE 0 END),2), 0.00) AS failed_average_total,
               IFNULL(ROUND(AVG(CASE WHEN x.txn_type=%s AND x.status=%s THEN x.ptotal ELSE 0 END),2), 0.00) AS complete_average_total,
               IFNULL(ROUND(AVG(CASE WHEN x.txn_type=%s AND x.status=%s THEN x.ptotal ELSE 0 END),2), 0.00) AS refunded_average_total,
               IFNULL(ROUND(SUM(CASE WHEN x.txn_type=%s AND x.status=%s THEN x.ptotal ELSE 0 END),2), 0.00) AS pending_sum_total,
               IFNULL(ROUND(SUM(CASE WHEN x.txn_type=%s AND x.status=%s THEN x.ptotal ELSE 0 END),2), 0.00) AS failed_sum_total,
               IFNULL(ROUND(SUM(CASE WHEN x.txn_type=%s AND x.status=%s THEN x.ptotal ELSE 0 END),2), 0.00) AS complete_sum_total,
               IFNULL(ROUND(SUM(CASE WHEN x.txn_type=%s AND x.status=%s THEN x.ptotal ELSE 0 END),2), 0.00) AS refunded_sum_total
          FROM (
            SELECT t.txn_type, t.status,
                   CASE WHEN t.amount > 0
                        THEN t.total
                           * (CASE WHEN t.amount_primary > 0 THEN t.amount_primary ELSE t.amount END)
                           / t.amount
                        ELSE t.total
                   END AS ptotal
              FROM %i AS t
             WHERE (%d = 0 OR t.created_at >= %s)
          ) AS x
      ',
                MeprTransaction::$payment_str,
                MeprTransaction::$pending_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$failed_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$complete_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$refunded_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$pending_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$failed_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$complete_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$refunded_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$pending_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$failed_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$complete_str,
                MeprTransaction::$payment_str,
                MeprTransaction::$refunded_str,
                $wpdb->mepr_transactions,
                $since,
                $since ? $created_since : self::NO_DATE
            )
        );
    }

    /**
     * Get refund event statistics based on creation date.
     *
     * @param boolean $created_since The creation date filter.
     *
     * @return object The refund event statistics.
     */
    public static function refund_event_stats($created_since = false)
    {
        return self::event_stats('transaction-refunded', 'transactions', $created_since);
    }

    /**
     * Get cancel event statistics based on creation date.
     *
     * @param boolean $created_since The creation date filter.
     *
     * @return object The cancel event statistics.
     */
    public static function cancel_event_stats($created_since = false)
    {
        return self::event_stats('subscription-stopped', 'subscriptions', $created_since);
    }

    /**
     * Get upgrade event statistics based on creation date.
     *
     * @param boolean $created_since The creation date filter.
     *
     * @return object The upgrade event statistics.
     */
    public static function upgrade_event_stats($created_since = false)
    {
        return self::event_stats('subscription-upgraded', 'subscriptions', $created_since);
    }

    // Cancellation events.
    /**
     * Get event statistics based on event type and creation date.
     *
     * @param string  $event         The event type.
     * @param string  $event_type    The event type identifier.
     * @param boolean $created_since The creation date filter.
     *
     * @return object The event statistics.
     */
    public static function event_stats($event, $event_type, $created_since = false)
    {
        global $wpdb;

        if (!in_array($event_type, [MeprEvent::$transactions_str, MeprEvent::$subscriptions_str], true)) {
            return false;
        }

        $tablename = MeprEvent::get_tablename($event_type);

        // A zero flag disables the created-since filter.
        $since     = (int) !empty($created_since);
        $since_val = $since ? $created_since : self::NO_DATE;

        // Transactions: primary-currency gross per row (charge-time rate).
        if ($event_type === MeprEvent::$transactions_str) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
            return $wpdb->get_row(
                $wpdb->prepare(
                    '
        SELECT COUNT(*) AS obj_count,
               IFNULL(SUM(CASE WHEN o.amount > 0
                               THEN o.total
                                  * (CASE WHEN o.amount_primary > 0 THEN o.amount_primary ELSE o.amount END)
                                  / o.amount
                               ELSE o.total
                          END), 0.00) AS obj_total
          FROM %i AS o
          JOIN %i AS e
            ON e.evt_id=o.id
         WHERE e.evt_id_type=%s
           AND e.event=%s
           AND (%d = 0 OR e.created_at >= %s)
      ',
                    $tablename,
                    $wpdb->mepr_events,
                    $event_type,
                    $event,
                    $since,
                    $since_val
                )
            );
        }

        // Subscriptions: group by the sub's stored currency (empty = primary) and convert at current rates below.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                '
        SELECT o.currency, COUNT(*) AS obj_count, IFNULL(SUM(o.total), 0.00) AS obj_total
          FROM %i AS o
          JOIN %i AS e
            ON e.evt_id=o.id
         WHERE e.evt_id_type=%s
           AND e.event=%s
           AND (%d = 0 OR e.created_at >= %s)
         GROUP BY o.currency
      ',
                $tablename,
                $wpdb->mepr_events,
                $event_type,
                $event,
                $since,
                $since_val
            ),
            ARRAY_A
        );

        $primary   = strtoupper(MeprOptions::fetch()->currency_code ?: 'USD');
        $obj_count = 0;
        $obj_total = 0.0;

        foreach ((array) $rows as $row) {
            $bucket_currency = strtoupper((string) ($row['currency'] ?? '')) ?: $primary;
            $obj_count      += (int) $row['obj_count'];

            $total = (float) $row['obj_total'];
            if ($total !== 0.0 && $bucket_currency !== $primary) {
                $total = MeprExchangeRateService::convert($total, $bucket_currency, $primary);
            }
            $obj_total += $total;
        }

        return (object) [
            'obj_count' => $obj_count,
            'obj_total' => round($obj_total, 2),
        ];
    }

    /**
     * Get revenue statistics for a specific payment gateway.
     *
     * @param integer $payment_method_id The payment method ID.
     *
     * @return object The revenue statistics.
     */
    public static function gateway_revenue_stats($payment_method_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $rev_stats = $wpdb->get_row(
            $wpdb->prepare(
                '
                SELECT IFNULL(ROUND(SUM(CASE WHEN x.created_at > DATE_SUB(NOW(), INTERVAL 7 DAY) THEN x.ptotal ELSE 0 END),2), 0.00) AS week_revenue,
                       IFNULL(ROUND(SUM(CASE WHEN x.created_at > DATE_SUB(NOW(), INTERVAL 30 DAY) THEN x.ptotal ELSE 0 END),2), 0.00) AS month_revenue,
                       IFNULL(ROUND(SUM(CASE WHEN x.created_at > DATE_SUB(NOW(), INTERVAL 365 DAY) THEN x.ptotal ELSE 0 END),2), 0.00) AS year_revenue,
                       IFNULL(ROUND(SUM(x.ptotal),2), 0.00) AS lifetime_revenue
                  FROM (
                    SELECT t.created_at,
                           CASE WHEN t.amount > 0
                                THEN t.total
                                   * (CASE WHEN t.amount_primary > 0 THEN t.amount_primary ELSE t.amount END)
                                   / t.amount
                                ELSE t.total
                           END AS ptotal
                      FROM %i AS t
                     WHERE t.txn_type=%s AND t.status IN (%s,%s) AND t.gateway=%s
                  ) AS x
                ',
                $wpdb->mepr_transactions,
                MeprTransaction::$payment_str,
                MeprTransaction::$complete_str,
                MeprTransaction::$refunded_str,
                $payment_method_id
            ),
            ARRAY_A
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, no WP API.
        $ref_stats = $wpdb->get_row(
            $wpdb->prepare(
                '
                SELECT IFNULL(ROUND(SUM(CASE WHEN x.created_at > DATE_SUB(NOW(), INTERVAL 7 DAY) THEN x.ptotal ELSE 0 END),2), 0.00) AS week_refunds_total,
                IFNULL(ROUND(SUM(CASE WHEN x.created_at > DATE_SUB(NOW(), INTERVAL 30 DAY) THEN x.ptotal ELSE 0 END),2), 0.00) AS month_refunds_total,
                IFNULL(ROUND(SUM(CASE WHEN x.created_at > DATE_SUB(NOW(), INTERVAL 365 DAY) THEN x.ptotal ELSE 0 END),2), 0.00) AS year_refunds_total,
                IFNULL(ROUND(SUM(x.ptotal),2), 0.00) AS lifetime_refunds_total
                FROM (
                    SELECT e.created_at,
                           CASE WHEN t.amount > 0
                                THEN t.total
                                   * (CASE WHEN t.amount_primary > 0 THEN t.amount_primary ELSE t.amount END)
                                   / t.amount
                                ELSE t.total
                           END AS ptotal
                      FROM %i AS t
                      JOIN %i AS e
                        ON e.evt_id=t.id
                     WHERE e.evt_id_type=\'transactions\'
                       AND e.event=\'transaction-refunded\'
                       AND t.gateway=%s
                ) AS x
                ',
                $wpdb->mepr_transactions,
                $wpdb->mepr_events,
                $payment_method_id
            ),
            ARRAY_A
        );

        return (object)array_merge($rev_stats, $ref_stats);
    }

    /**
     * Get recurring revenue based on optional date and product filters.
     *
     * @param boolean $month   The month filter.
     * @param boolean $day     The day filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return float The recurring revenue.
     */
    public static function get_recurring_revenue($month = false, $day = false, $year = false, $product = null)
    {
        return self::transaction_totals([
            'statuses'  => [MeprTransaction::$complete_str],
            'year'      => $year,
            'month'     => $month,
            'day'       => $day,
            'product'   => $product,
            'recurring' => true,
        ])[0]->amount ?? null;
    }

    /**
     * Get transaction counts for a date range based on status collection and product.
     *
     * @param array              $status_collection The collection of statuses.
     * @param \DateTimeImmutable $start_date        The start date.
     * @param \DateTimeImmutable $end_date          The end date.
     * @param mixed              $product           The product filter.
     *
     * @return array The transaction counts.
     */
    public static function get_date_range_transactions_counts(array $status_collection, \DateTimeImmutable $start_date, \DateTimeImmutable $end_date, $product = null)
    {
        $results = self::transaction_totals([
            'statuses' => $status_collection,
            'start'    => $start_date->format('Y-m-d'),
            'end'      => $end_date->format('Y-m-d'),
            'product'  => $product,
            'group'    => 'status',
        ]);

        $data = [];
        foreach ($status_collection as $status) {
            $data[$status] = 0;
        }

        foreach ($results as $row) {
            $data[$row->mepr_status] = $row->cnt;
        }

        return $data;
    }

    /**
     * Get revenue for a date range based on product.
     *
     * @param \DateTimeImmutable $start_date The start date.
     * @param \DateTimeImmutable $end_date   The end date.
     * @param mixed              $product    The product filter.
     *
     * @return float The revenue for the date range.
     */
    public static function get_date_range_revenue(\DateTimeImmutable $start_date, \DateTimeImmutable $end_date, $product = null)
    {
        return self::transaction_totals([
            'statuses' => [MeprTransaction::$complete_str],
            'start'    => $start_date->format('Y-m-d'),
            'end'      => $end_date->format('Y-m-d'),
            'product'  => $product,
        ])[0]->amount ?? null;
    }

    /**
     * Get refunds for a date range based on product.
     *
     * @param \DateTimeImmutable $start_date The start date.
     * @param \DateTimeImmutable $end_date   The end date.
     * @param mixed              $product    The product filter.
     *
     * @return float The refunds for the date range.
     */
    public static function get_date_range_refunds(\DateTimeImmutable $start_date, \DateTimeImmutable $end_date, $product = null)
    {
        return self::transaction_totals([
            'statuses' => [MeprTransaction::$refunded_str],
            'start'    => $start_date->format('Y-m-d'),
            'end'      => $end_date->format('Y-m-d'),
            'product'  => $product,
        ])[0]->total ?? null;
    }

    /**
     * Get the dataset of every status column (p, f, c, r and, for amounts, x and t) per day or month.
     *
     * @param string  $type    The type of data to retrieve ('amounts' or 'counts').
     * @param array   $filters The filters passed to transaction_totals().
     * @param string  $group   Group by 'day' or 'month'.
     * @param integer $periods The number of days or months.
     *
     * @return array The dataset.
     */
    private static function period_dataset($type, array $filters, $group, $periods)
    {
        $results  = [];
        $amounts  = ($type === 'amounts');
        $figure   = $amounts ? 'amount' : 'cnt';
        $complete = [MeprTransaction::$complete_str];

        // Column => statuses to include and the figure to report.
        $columns = [
            'p' => [[MeprTransaction::$pending_str], $figure],
            'f' => [[MeprTransaction::$failed_str], $figure],
            'c' => [$complete, $figure],
            'r' => [[MeprTransaction::$refunded_str], $figure],
        ];

        if ($amounts) {
            $columns['x'] = [$complete, 'tax'];
            $columns['t'] = [[MeprTransaction::$complete_str, MeprTransaction::$refunded_str], 'total'];
        }

        foreach ($columns as $key => [$statuses, $column]) {
            for ($i = 1; $i <= $periods; $i++) {
                if (! isset($results[$i])) {
                    $results[$i]         = new stdClass();
                    $results[$i]->$group = $i;
                }

                $results[$i]->$key = 0;
            }

            $resultset = self::transaction_totals($filters + [
                'statuses' => $statuses,
                'group'    => $group,
            ]);

            foreach ($resultset as $row) {
                $results[$row->mepr_period]->$key = $row->$column;
            }
        }

        return $results;
    }

    /**
     * Get monthly dataset for transactions based on type, month, year, and product.
     *
     * @param string  $type    The type of data to retrieve ('amounts' or 'counts').
     * @param integer $month   The month filter.
     * @param integer $year    The year filter.
     * @param mixed   $product The product filter.
     * @param array   $q       Unused. Kept for backward compatibility.
     *
     * @return array The monthly dataset.
     */
    public static function get_monthly_dataset($type, $month, $year, $product, $q = [])
    {
        return self::period_dataset(
            $type,
            [
                'year'    => $year,
                'month'   => $month,
                'product' => $product,
            ],
            'day',
            gmdate('t', mktime(0, 0, 0, $month, 1, $year))
        );
    }

    /**
     * Format the dataset for Mepr transactions.
     *
     * @param array  $results The results to format.
     * @param string $column  The figure to report (amount, tax or total).
     *
     * @return array The formatted dataset.
     */
    protected static function format_mepr_dataset($results, $column)
    {
        $ds = [];
        foreach ($results as $row) {
            if (isset($row->mepr_period) && isset($row->$column)) {
                $ds[$row->mepr_period] = $row->$column;
            }
        }

        return $ds;
    }

    /**
     * Get revenue dataset for a specific month and year based on product.
     *
     * @param integer $month   The month filter.
     * @param integer $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return array The revenue dataset.
     */
    public static function get_revenue_dataset($month, $year, $product = null)
    {
        return self::format_mepr_dataset(
            self::transaction_totals([
                'statuses' => [MeprTransaction::$complete_str],
                'year'     => $year,
                'month'    => $month,
                'product'  => $product,
                'group'    => !empty($month) ? 'day' : 'month',
            ]),
            'amount'
        );
    }

    /**
     * Get taxes dataset for a specific month and year based on product.
     *
     * @param boolean $month   The month filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return array The taxes dataset.
     */
    public static function get_taxes_dataset($month = false, $year = false, $product = null)
    {
        return self::format_mepr_dataset(
            self::transaction_totals([
                'statuses' => [MeprTransaction::$complete_str],
                'year'     => $year,
                'month'    => $month,
                'product'  => $product,
                'group'    => !empty($month) ? 'day' : 'month',
            ]),
            'tax'
        );
    }

    /**
     * Get refunds dataset for a specific month and year based on product.
     *
     * @param boolean $month   The month filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return array The refunds dataset.
     */
    public static function get_refunds_dataset($month = false, $year = false, $product = null)
    {
        return self::format_mepr_dataset(
            self::transaction_totals([
                'statuses' => [MeprTransaction::$refunded_str],
                'year'     => $year,
                'month'    => $month,
                'product'  => $product,
                'group'    => !empty($month) ? 'day' : 'month',
            ]),
            'total'
        );
    }

    /**
     * Get collected dataset for a specific month and year based on product.
     *
     * @param boolean $month   The month filter.
     * @param boolean $year    The year filter.
     * @param mixed   $product The product filter.
     *
     * @return array The collected dataset.
     */
    public static function get_collected_dataset($month = false, $year = false, $product = null)
    {
        return self::format_mepr_dataset(
            self::transaction_totals([
                'statuses' => [MeprTransaction::$complete_str, MeprTransaction::$refunded_str],
                'year'     => $year,
                'month'    => $month,
                'product'  => $product,
                'group'    => !empty($month) ? 'day' : 'month',
            ]),
            'total'
        );
    }

    /**
     * Get yearly dataset for transactions based on type, year, and product.
     *
     * @param string  $type    The type of data to retrieve ('amounts' or 'counts').
     * @param integer $year    The year filter.
     * @param mixed   $product The product filter.
     * @param array   $q       Unused. Kept for backward compatibility.
     *
     * @return array The yearly dataset.
     */
    public static function get_yearly_dataset($type, $year, $product, $q = [])
    {
        return self::period_dataset(
            $type,
            [
                'year'    => $year,
                'product' => $product,
            ],
            'month',
            12
        );
    }
}
