<?php

defined('ABSPATH') || exit;

use MemberPress\GroundLevel\Support\Time;

/**
 * Business rules of the transaction operations.
 *
 * Reads MeprTransaction records through a fixed field subset. Amounts are
 * strings formatted with the decimal places of the transaction currency and
 * timestamps are ISO 8601 UTC. The payment reference (`trans_num`) is Class P
 * and is never returned, and a transaction is looked up by id only so the
 * operation cannot be used to probe for payment ids.
 *
 * Writes store manual transactions through MeprTransaction::store() and fire
 * the same events and hooks as the admin transaction form. A write accepts the
 * payment reference and the subscription number, and never returns them. A
 * created transaction gets a generated payment reference when none is given.
 * An expire and a delete run the expiry events and the destroy hooks of the
 * cron and the admin delete action.
 */
class MeprTransactionsService
{
    public const STATUSES = ['pending', 'failed', 'complete', 'refunded', 'cancelled'];

    public const ORDERBY = [
        'id'         => 'tr.id',
        'created_at' => 'tr.created_at',
        'total'      => 'tr.total',
    ];

    public const WRITE_STATUSES = ['pending', 'failed', 'complete'];

    private const MONEY = '/^\d+(?:\.\d+)?$/';

    private const TOTAL_TOO_LARGE = 'Amount plus tax must be less than 100000000000000.';

    private const TAX_RATE_MAX = 999.999;

    private const GATEWAY_ID = '/^(pi|ch|sub|cus|ci)_/';

    private const DATE_ONLY = '/^\d{4}-\d{2}-\d{2}$/';

    private const DATE_TIME = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})'
        . '(?::(\d{2})(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/i';

    private const REFUND_META = '_mepr_amount_refunded';

    private const COLUMNS = [
        'id',
        'user_id',
        'product_id',
        'product_type',
        'subscription_id',
        'order_id',
        'status',
        'txn_type',
        'currency',
        'amount',
        'tax_amount',
        'tax_rate',
        'total',
        'gateway',
        'flow_type',
        'created_at',
        'expires_at',
        'refunded_at',
    ];

    /**
     * Lists transactions.
     *
     * Like the admin transactions list, subscription confirmations and other
     * non payment rows are left out.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     *
     * @throws MeprApiException With `invalid_input` when a date is unreadable or the range is reversed.
     * @throws MeprApiException With `internal_error` when the database read fails.
     */
    public static function list(array $input): array
    {
        global $wpdb;

        $mepr_db  = new MeprDb();
        $page     = (int) $input['page'];
        $per_page = (int) $input['per_page'];
        $order    = self::ORDERBY[$input['orderby'] ?? 'id'] ?? 'tr.id';
        $dir      = 'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC';
        $offset   = ($page - 1) * $per_page;
        $columns  = 'tr.' . implode(', tr.', self::COLUMNS);

        [$where, $args] = self::where($input);

        /*
         * The table name, the whitelisted columns and order, and the clauses built from placeholders are
         * interpolated. Every value is bound by one prepare call.
         */
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $total = $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$mepr_db->transactions} AS tr WHERE {$where}", $args)
        );

        self::check_query(null === $total);

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT {$columns} FROM {$mepr_db->transactions} AS tr WHERE {$where}"
                . " ORDER BY {$order} {$dir}, tr.id {$dir} LIMIT %d OFFSET %d",
                array_merge($args, [$per_page, $offset])
            )
        );
        // phpcs:enable

        self::check_query(null === $rows);

        $rows       = (array) $rows;
        $refunds    = self::recorded_refunds(array_map('intval', array_column($rows, 'id')));
        $currencies = [];
        $items      = [];

        foreach ($rows as $row) {
            $items[] = self::record(
                new MeprTransaction((array) $row),
                $refunds[(int) $row->id] ?? 0.0,
                $currencies
            );
        }

        return [
            'items'    => $items,
            'total'    => (int) $total,
            'page'     => $page,
            'per_page' => $per_page,
        ];
    }

    /**
     * Gets one transaction by id.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The transaction record.
     *
     * @throws MeprApiException With `not_found` when the id is not a transaction.
     * @throws MeprApiException With `internal_error` when the database read fails.
     */
    public static function get(array $input): array
    {
        $id  = (int) $input['id'];
        $row = MeprTransaction::get_one($id);

        self::check_query();

        if (!$row) {
            self::fail(MeprApiException::NOT_FOUND, 'Transaction not found.', [
                'resource' => 'transaction',
                'id'       => $id,
            ]);
        }

        return self::record(new MeprTransaction((array) $row));
    }

    /**
     * Creates a manual transaction and fires the events of the admin create form.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The transaction record.
     *
     * @throws MeprApiException An `invalid_input` or `conflict` error when the input is refused,
     *                          an `internal_error` when the transaction cannot be stored.
     */
    public static function create(array $input): array
    {
        $plan = self::plan_create($input);
        $txn  = new MeprTransaction();

        $txn->trans_num       = $plan['trans_num'];
        $txn->user_id         = $plan['user_id'];
        $txn->product_id      = $plan['membership_id'];
        $txn->subscription_id = $plan['subscription_id'];
        $txn->amount          = $plan['amount'];
        $txn->tax_amount      = $plan['tax_amount'];
        $txn->total           = round($plan['amount'] + $plan['tax_amount'], 2);
        $txn->tax_rate        = $plan['tax_rate'];
        $txn->status          = $plan['status'];
        $txn->gateway         = MeprTransaction::$manual_gateway_str;
        $txn->created_at      = $plan['created_at'];
        $txn->expires_at      = $plan['expires_at'];

        if ($plan['subscription_id'] > 0) {
            (new MeprSubscription($plan['subscription_id']))->store();
        }

        /*
         * The store hooks fire after the insert, so a throw once the row exists is a saved transaction
         * and a retry would duplicate the payment. A listener that throws while the insert is being
         * filtered leaves the id unset, so the row is looked up by its transaction number.
         */
        try {
            $stored = $txn->store();
        } catch (Throwable $e) {
            $stored = false;
        }

        if (!$stored) {
            $id = (int) $txn->id;

            if ($id <= 0) {
                $found = MeprTransaction::get_one_by_trans_num((string) $txn->trans_num);
                $id    = $found ? (int) $found->id : 0;
            }

            $message = 'The transaction was unable to be saved.';
            $details = ['committed' => null];

            if ($id > 0) {
                $message = 'The transaction was saved but a store hook failed.';
                $details = [
                    'committed' => true,
                    'subject'   => $id,
                ];
            }

            self::fail(MeprApiException::INTERNAL_ERROR, $message, $details);
        }

        try {
            MeprTransactionsCtrl::fire_created_events($txn);

            return self::get(['id' => (int) $txn->id]);
        } catch (Throwable $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The transaction was saved but a follow-up step failed.', [
                'committed' => true,
                'subject'   => (int) $txn->id,
            ]);
        }
    }

    /**
     * Previews a create.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With `invalid_input` when the input is refused.
     */
    public static function preview_create(array $input): array
    {
        $plan     = self::plan_create($input);
        $currency = self::currency_of($plan['subscription_id']);
        $changes  = [
            self::change('user_id', null, (string) $plan['user_id']),
            self::change('membership_id', null, (string) $plan['membership_id']),
            self::change('amount', null, MeprApiSchema::format_money($plan['amount'], $currency)),
            self::change('tax_amount', null, MeprApiSchema::format_money($plan['tax_amount'], $currency)),
            self::change(
                'total',
                null,
                MeprApiSchema::format_money(round($plan['amount'] + $plan['tax_amount'], 2), $currency)
            ),
            self::change('tax_rate', null, (string) $plan['tax_rate']),
            self::change('created_at', null, MeprApiSchema::format_timestamp($plan['created_at'])),
            self::change('expires_at', null, MeprApiSchema::format_timestamp($plan['expires_at'])),
            self::change('status', null, $plan['status']),
            self::change('gateway', null, MeprTransaction::$manual_gateway_str),
        ];

        if ($plan['subscription_id'] > 0) {
            $changes[] = self::change('subscription_id', null, (string) $plan['subscription_id']);
        }

        foreach (['trans_num', 'subscr_id'] as $key) {
            if (isset($input[$key])) {
                $changes[] = self::change($key, null, (string) $input[$key]);
            }
        }

        $changes = array_merge($changes, self::confirmation_expiry_changes($plan['subscription_id'], $plan['status']));

        return [
            'dry_run'      => true,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'valid_input',
                    'passed' => true,
                ],
                [
                    'name'   => 'member_exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'membership_exists',
                    'passed' => true,
                ],
            ],
        ];
    }

    /**
     * Updates a transaction. Only the keys that are given change.
     *
     * The change is stored with MeprTransaction::store(), as the admin edit form does.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The transaction record.
     *
     * @throws MeprApiException With a typed input, state or persistence error.
     */
    public static function update(array $input): array
    {
        $id  = (int) $input['id'];
        $txn = self::load_payment($id);

        $refund_locks = MeprGatewayActionService::refund_locks($txn);

        return MeprGatewayActionService::with_locks($refund_locks, function () use ($id, $input): array {
            $txn  = self::load_payment($id);
            $plan = self::plan_update($txn, $input);

            if ($plan['changes']) {
                foreach ($plan['values'] as $key => $value) {
                    $txn->$key = $value;
                }

                if (isset($plan['values']['subscription_id'])) {
                    (new MeprSubscription($plan['values']['subscription_id']))->store();
                }

                if (!$txn->store(!array_key_exists('expires_at', $input))) {
                    self::fail(MeprApiException::INTERNAL_ERROR, 'The transaction was unable to be saved.', [
                        'committed' => null,
                        'subject'   => $id,
                    ]);
                }
            }

            return self::get(['id' => $id]);
        });
    }

    /**
     * Previews an update.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With `not_found`, `invalid_input` or `conflict` when the input is refused.
     */
    public static function preview_update(array $input): array
    {
        $txn     = self::load_payment((int) $input['id']);
        $plan    = self::plan_update($txn, $input);
        $changes = $plan['changes'];

        if ($changes) {
            $changes = array_merge($changes, self::confirmation_expiry_changes(
                (int) ($plan['values']['subscription_id'] ?? $txn->subscription_id),
                (string) ($plan['values']['status'] ?? $txn->status)
            ));
        }

        return [
            'dry_run'      => true,
            'id'           => (int) $txn->id,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'valid_input',
                    'passed' => true,
                ],
                [
                    'name'   => 'not_refunded',
                    'passed' => true,
                ],
            ],
        ];
    }

    /**
     * Expires a transaction now and fires its expiry events.
     *
     * A transaction that has already expired is returned unchanged and fires nothing.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The transaction record.
     *
     * @throws MeprApiException With `not_found`, `conflict` or `internal_error` when expiry fails.
     */
    public static function expire(array $input): array
    {
        $id  = (int) $input['id'];
        $txn = self::load_expirable($id);

        $refund_locks = MeprGatewayActionService::refund_locks($txn);

        return MeprGatewayActionService::with_locks($refund_locks, function () use ($id): array {
            global $wpdb;

            $txn = self::load_expirable($id);

            if (!$txn->is_expired()) {
                $expires_at = self::expiry_now();
                $mepr_db    = new MeprDb();

                /*
                 * Only the request that changes the original expiry may dispatch its events.
                 */
                $updated = $wpdb->update($mepr_db->transactions, ['expires_at' => $expires_at], [
                    'id'         => (int) $txn->id,
                    'expires_at' => $txn->expires_at,
                    'status'     => $txn->status,
                    'txn_type'   => $txn->txn_type,
                    'user_id'    => (int) $txn->user_id,
                ]);

                if (false === $updated) {
                    self::fail(MeprApiException::INTERNAL_ERROR, 'The transaction could not be expired.', [
                        'committed' => false,
                        'subject'   => (int) $txn->id,
                    ]);
                }

                if (0 === $updated) {
                    $txn = self::load_expirable($id);

                    if (!$txn->is_expired()) {
                        self::invalid_state('The transaction changed before it could be expired.');
                    }
                } else {
                    try {
                        $txn->expires_at = $expires_at;
                        $sub             = $txn->subscription();
                        $sub_status      = (int) $txn->subscription_id === 0
                            ? 'none'
                            : ($sub ? (string) $sub->status : null);

                        MeprTransactionsCtrl::fire_expired_events($txn, $sub_status);
                    } catch (Throwable $e) {
                        $details = [
                            'committed' => true,
                            'subject'   => (int) $txn->id,
                        ];
                        throw new MeprApiException(MeprApiException::INTERNAL_ERROR, 'The transaction was expired, but subsequent processing failed.', $details, $e); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,Generic.Files.LineLength.TooLong -- Fixed message and typed details.
                    }
                }
            }

            return self::get(['id' => (int) $txn->id]);
        });
    }

    /**
     * Previews an expire.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With `not_found` or `conflict` when the transaction cannot be expired.
     */
    public static function preview_expire(array $input): array
    {
        $txn     = self::load_expirable((int) $input['id']);
        $changes = [];

        if (!$txn->is_expired()) {
            $changes[] = self::change(
                'expires_at',
                MeprApiSchema::format_timestamp($txn->expires_at),
                MeprApiSchema::format_timestamp(self::expiry_now())
            );
        }

        return [
            'dry_run'      => true,
            'id'           => (int) $txn->id,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'is_complete',
                    'passed' => true,
                ],
            ],
        ];
    }

    /**
     * Refunds a transaction at its gateway.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The transaction id, status, refunded amount and refund type,
     *                              plus `order_status` for a cart order.
     *
     * @throws MeprApiException With the typed error of the gateway action service.
     */
    public static function refund(array $input): array
    {
        return MeprGatewayActionService::refund_transaction((int) $input['transaction_id'], $input);
    }

    /**
     * Previews a refund.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With the typed error the refund would answer.
     */
    public static function preview_refund(array $input): array
    {
        return MeprGatewayActionService::preview_refund((int) $input['transaction_id'], $input);
    }

    /**
     * Deletes a transaction as the admin delete action does.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The id, the member and membership of the deleted transaction.
     *
     * @throws MeprApiException With `not_found` or `conflict` when the transaction cannot be deleted, or
     *                          `internal_error` when the delete fails.
     */
    public static function delete(array $input): array
    {
        $id  = (int) $input['id'];
        $txn = self::load_payment($id, 'deleted', false);

        $refund_locks = MeprGatewayActionService::refund_locks($txn);

        return MeprGatewayActionService::with_locks($refund_locks, function () use ($id): array {
            $txn    = self::load_payment($id, 'deleted', false);
            $result = [
                'id'            => (int) $txn->id,
                'user_id'       => (int) $txn->user_id,
                'membership_id' => (int) $txn->product_id,
                'deleted'       => true,
            ];

            if (!$txn->destroy()) {
                self::fail(MeprApiException::INTERNAL_ERROR, 'The transaction could not be deleted.', [
                    'committed' => null,
                    'subject'   => $result['id'],
                ]);
            }

            return $result;
        });
    }

    /**
     * Previews a delete.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With `not_found` or `conflict` when the transaction cannot be deleted.
     */
    public static function preview_delete(array $input): array
    {
        $txn = self::load_payment((int) $input['id'], 'deleted', false);

        return [
            'dry_run'      => true,
            'id'           => (int) $txn->id,
            'would_change' => [
                self::change('transaction', (string) $txn->status, 'deleted'),
            ],
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
            ],
        ];
    }

    /**
     * Gets the expiry time an expire stores, the previous second.
     *
     * The model treats a transaction as expired only once its expiry is before the current second, so a repeated
     * expire is a no-op right away.
     *
     * @return string The UTC date and time.
     */
    private static function expiry_now(): string
    {
        return gmdate('Y-m-d H:i:s', Time::now() - 1);
    }

    /**
     * Loads a payment transaction that an expire can act on.
     *
     * @param integer $id The transaction id.
     *
     * @return MeprTransaction The transaction.
     *
     * @throws MeprApiException With `not_found`, or `conflict` for a row that is not a complete payment of a member.
     */
    private static function load_expirable(int $id): MeprTransaction
    {
        $txn = self::load_payment($id, 'expired');

        if (MeprTransaction::$complete_str !== $txn->status) {
            self::invalid_state('Only complete transactions can be expired.');
        }

        return $txn;
    }

    /**
     * Loads a payment transaction for a write.
     *
     * The model never stores a transaction without a member, so a write that stores the row needs one. A delete
     * does not store the row and can remove a transaction whose member is gone.
     *
     * @param integer $id           The transaction id.
     * @param string  $verb         The past participle of the operation, for the refusal message.
     * @param boolean $needs_member Whether a row without a member is refused.
     *
     * @return MeprTransaction The transaction.
     *
     * @throws MeprApiException With `not_found` for an unknown id and `conflict` for a row that is not a payment
     *                          or, when a member is needed, has none.
     */
    private static function load_payment(int $id, string $verb = 'updated', bool $needs_member = true): MeprTransaction
    {
        $row = MeprTransaction::get_one($id);

        if (!$row) {
            self::fail(MeprApiException::NOT_FOUND, 'Transaction not found.', [
                'resource' => 'transaction',
                'id'       => $id,
            ]);
        }

        $txn = new MeprTransaction((array) $row);

        if ($needs_member && (int) $txn->user_id <= 0) {
            self::invalid_state('A transaction without a member cannot be ' . $verb . '.');
        }

        if (MeprTransaction::$payment_str !== $txn->txn_type) {
            self::invalid_state('Only payment transactions can be ' . $verb . '.');
        }

        return $txn;
    }

    /**
     * Validates a create and resolves the values it would store.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array{user_id: int, membership_id: int, subscription_id: int, trans_num: string, amount: float, tax_amount: float, tax_rate: float, status: string, created_at: string, expires_at: string} The plan.
     *
     * @throws MeprApiException With `invalid_input` when a value is refused, or `conflict` for a payment reference
     *                          another transaction uses.
     */
    private static function plan_create(array $input): array
    {
        $fields        = [];
        $user_id       = self::resolve_user($input, $fields);
        $membership_id = (int) ($input['membership_id'] ?? 0);
        $sub_id        = self::resolve_subscription($input, $fields);
        $currency      = self::currency_of($sub_id);
        $amount        = self::money($input['amount'] ?? null, '/amount', $fields, $currency);
        $tax_amount    = self::money($input['tax_amount'] ?? 0, '/tax_amount', $fields, $currency);
        $tax_rate      = self::tax_rate($input['tax_rate'] ?? 0, $fields);
        $dates         = self::write_dates($input, $fields);

        if (!MeprUtils::money_fits($amount, $tax_amount)) {
            $fields['/tax_amount'] = self::TOTAL_TOO_LARGE;
        }

        if (!self::is_membership($membership_id)) {
            $fields['/membership_id'] = 'The membership was not found.';
        }

        if ($sub_id > 0 && !isset($fields['/subscr_id'])) {
            $fields += self::subscription_errors(
                $sub_id,
                $user_id,
                $membership_id,
                isset($input['subscription_id']) ? '/subscription_id' : '/subscr_id'
            );
        }

        self::check_trans_num_shape($input, $fields);

        if ($fields) {
            self::invalid($fields);
        }

        if (isset($input['trans_num'])) {
            self::check_unique_trans_num((string) $input['trans_num'], 0);
        }

        $created_at = $dates['created_at'] ?? MeprUtils::db_now();
        $expires_at = $dates['expires_at'] ?? null;

        if (null === $expires_at) {
            $created_ts = strtotime($created_at);

            /*
             * A product must not read the acting user's own renewal state, as the admin
             * default does not.
             */
            $expiration = $sub_id > 0
                ? (new MeprSubscription($sub_id))->get_expires_at($created_ts)
                : (new MeprProduct($membership_id))->get_expires_at($created_ts, false);
            $expires_at = empty($expiration)
                ? MeprUtils::db_lifetime()
                : MeprUtils::ts_to_mysql_date($expiration, 'Y-m-d 23:59:59');
        }

        return [
            'user_id'         => $user_id,
            'membership_id'   => $membership_id,
            'subscription_id' => $sub_id,
            'trans_num'       => (string) ($input['trans_num'] ?? uniqid()),
            'amount'          => $amount,
            'tax_amount'      => $tax_amount,
            'tax_rate'        => $tax_rate,
            'status'          => (string) ($input['status'] ?? MeprTransaction::$complete_str),
            'created_at'      => $created_at,
            'expires_at'      => $expires_at,
        ];
    }

    /**
     * Validates an update and resolves what it would change.
     *
     * Only the given keys are looked at, and a value equal to the stored one is not a change. An empty or
     * `null` string in `expires_at` means a lifetime transaction, as null does.
     *
     * @param MeprTransaction      $txn   The transaction.
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array{values: array<string, mixed>, changes: array<int, array<string, string|null>>} The plan.
     *
     * @throws MeprApiException With `invalid_input` or `conflict` when the input is refused.
     */
    private static function plan_update(MeprTransaction $txn, array $input): array
    {
        $fields   = [];
        $values   = [];
        $changes  = [];
        $currency = $txn->resolve_currency();
        $money    = [];

        foreach (['amount', 'tax_amount'] as $key) {
            if (array_key_exists($key, $input)) {
                $money[$key] = self::money($input[$key], '/' . $key, $fields, $currency);
            }
        }

        if (
            $money
            && !MeprUtils::money_fits(
                $money['amount'] ?? (float) $txn->amount,
                $money['tax_amount'] ?? (float) $txn->tax_amount
            )
        ) {
            $fields['/' . array_key_last($money)] = self::TOTAL_TOO_LARGE;
        }

        if (in_array($input['expires_at'] ?? null, ['', 'null'], true)) {
            $input['expires_at'] = null;
        }

        $dates         = self::write_dates($input, $fields);
        $tax_rate      = isset($input['tax_rate']) ? self::tax_rate($input['tax_rate'], $fields) : null;
        $sub_id        = self::resolve_subscription($input, $fields);
        $user_keys     = array_keys(array_intersect_key($input, array_flip(['user_id', 'user_login', 'user_email'])));
        $user_id       = (int) $txn->user_id;
        $membership_id = (int) ($input['membership_id'] ?? $txn->product_id);

        if (count($user_keys) > 1) {
            $fields['/' . $user_keys[0]] = 'Give only one of user_id, user_login or user_email.';
        } elseif ($user_keys) {
            $user_id = self::resolve_user($input, $fields);
        }

        if (isset($input['membership_id']) && !self::is_membership($membership_id)) {
            $fields['/membership_id'] = 'The membership was not found.';
        }

        /*
         * A new member or membership must still match the subscription of the transaction,
         * and a new subscription must match the member and membership the transaction ends up with.
         */
        $linked_sub_id = $sub_id > 0 ? $sub_id : (int) $txn->subscription_id;

        if (
            $linked_sub_id > 0
            && !isset($fields['/subscr_id'])
            && ($sub_id > 0 || $user_keys || isset($input['membership_id']))
        ) {
            $fields += self::subscription_errors(
                $linked_sub_id,
                $user_id,
                $membership_id,
                $sub_id > 0 ? '/subscr_id' : ($user_keys ? '/' . $user_keys[0] : '/membership_id'),
                $sub_id > 0 || !isset($input['membership_id']) ? '' : '/membership_id'
            );
        }

        self::check_trans_num_shape($input, $fields);

        if ($fields) {
            self::invalid($fields);
        }

        if ($user_id !== (int) $txn->user_id) {
            $values['user_id'] = $user_id;
            $changes[]         = self::change('user_id', (string) $txn->user_id, (string) $user_id);
        }

        if ($membership_id !== (int) $txn->product_id) {
            $values['product_id'] = $membership_id;
            $changes[]            = self::change('membership_id', (string) $txn->product_id, (string) $membership_id);
        }

        if (isset($input['trans_num'])) {
            self::check_unique_trans_num((string) $input['trans_num'], (int) $txn->id);

            if ($input['trans_num'] !== (string) $txn->trans_num) {
                $values['trans_num'] = (string) $input['trans_num'];
                $changes[]           = self::change('trans_num', (string) $txn->trans_num, $values['trans_num']);
            }
        }

        if ($sub_id > 0 && $sub_id !== (int) $txn->subscription_id) {
            $values['subscription_id'] = $sub_id;
            $changes[]                 = self::change(
                'subscription_id',
                $txn->subscription_id ? (string) $txn->subscription_id : null,
                (string) $sub_id
            );
        }

        if (isset($input['status']) && $input['status'] !== $txn->status) {
            if (MeprTransaction::$refunded_str === $txn->status) {
                self::invalid_state('A refunded transaction cannot change status.');
            }

            $values['status'] = (string) $input['status'];
            $changes[]        = self::change('status', (string) $txn->status, $values['status']);
        }

        if (isset($input['gateway']) && $input['gateway'] !== (string) $txn->gateway) {
            $values['gateway'] = (string) $input['gateway'];
            $changes[]         = self::change('gateway', (string) $txn->gateway, $values['gateway']);
        }

        foreach ($money as $key => $new) {
            if (abs($new - (float) $txn->$key) >= 0.005) {
                $values[$key] = $new;
                $changes[]    = self::change(
                    $key,
                    MeprApiSchema::format_money((float) $txn->$key, $currency),
                    MeprApiSchema::format_money($new, $currency)
                );
            }
        }

        if (isset($values['amount']) || isset($values['tax_amount'])) {
            $amount          = $values['amount'] ?? (float) $txn->amount;
            $tax             = $values['tax_amount'] ?? (float) $txn->tax_amount;
            $total           = round($amount + $tax, 2);
            $values['total'] = $total;
            $changes[]       = self::change(
                'total',
                MeprApiSchema::format_money((float) $txn->total, $currency),
                MeprApiSchema::format_money($total, $currency)
            );
        }

        if (null !== $tax_rate && $tax_rate !== round((float) $txn->tax_rate, 3)) {
            $values['tax_rate'] = $tax_rate;
            $changes[]          = self::change(
                'tax_rate',
                (string) (float) $txn->tax_rate,
                (string) $values['tax_rate']
            );
        }

        foreach ($dates as $key => $new) {
            if ((string) $txn->$key !== $new) {
                $values[$key] = $new;
                $changes[]    = self::change(
                    $key,
                    MeprApiSchema::format_timestamp($txn->$key),
                    MeprApiSchema::format_timestamp($new)
                );
            }
        }

        return [
            'values'  => $values,
            'changes' => $changes,
        ];
    }

    /**
     * Reads the created_at and expires_at inputs of a write as UTC database dates.
     *
     * A null `expires_at` means a lifetime transaction. A date without a time means the start of that day
     * for `created_at`, and fractional seconds are dropped since the column keeps whole seconds. Any other
     * `expires_at` resolves to 23:59:59 of its UTC day, the time MeprTransaction::store() keeps, so a dry
     * run and the no change check see the stored value.
     *
     * @param array<string, mixed>  $input  The prepared input.
     * @param array<string, string> $fields Collects the invalid fields by JSON Pointer.
     *
     * @return array<string, string> The resolved dates by column, only for the keys that were given.
     */
    private static function write_dates(array $input, array &$fields): array
    {
        $dates = [];

        foreach (['created_at', 'expires_at'] as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }

            if (null === $input[$key] && 'expires_at' === $key) {
                $dates[$key] = MeprUtils::db_lifetime();
                continue;
            }

            $date = self::parse_date((string) $input[$key], false);

            if (null === $date) {
                $fields['/' . $key] = 'Must be a date (YYYY-MM-DD) or an ISO 8601 date and time.';
                continue;
            }

            $dates[$key] = 'expires_at' === $key ? substr($date, 0, 10) . ' 23:59:59' : substr($date, 0, 19);
        }

        return $dates;
    }

    /**
     * Reads a tax rate input as a percentage that fits the tax rate column.
     *
     * @param mixed                 $value  The submitted value.
     * @param array<string, string> $fields Collects the invalid fields by JSON Pointer.
     *
     * @return float The rate at the stored precision, zero when it is invalid.
     */
    private static function tax_rate($value, array &$fields): float
    {
        $rate = is_numeric($value) && is_finite((float) $value) ? (float) $value : -1.0;

        if ($rate < 0 || $rate > self::TAX_RATE_MAX) {
            $fields['/tax_rate'] = 'Must be a percentage from 0 to ' . self::TAX_RATE_MAX . '.';

            return 0.0;
        }

        return round($rate, 3);
    }

    /**
     * Reads a money input as a non negative number at the precision of the currency.
     *
     * @param mixed                 $value    The submitted value, a number or a numeric string.
     * @param string                $pointer  The JSON Pointer of the field.
     * @param array<string, string> $fields   Collects the invalid fields by JSON Pointer.
     * @param string                $currency The currency of the amount.
     * @param integer|null          $places   The decimal places to allow, or null for the currency precision.
     *
     * @return float The amount at currency precision, zero when it is invalid.
     */
    public static function money(
        $value,
        string $pointer,
        array &$fields,
        string $currency,
        ?int $places = null
    ): float {
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            $fields[$pointer] = 'A non negative amount is required.';

            return 0.0;
        }

        $text = is_string($value) ? trim($value) : (string) wp_json_encode($value, JSON_PRESERVE_ZERO_FRACTION);

        if (!preg_match(self::MONEY, $text)) {
            $fields[$pointer] = 'A non negative amount is required.';

            return 0.0;
        }

        $parts    = explode('.', $text);
        $whole    = ltrim($parts[0], '0') ?: '0';
        $fraction = rtrim($parts[1] ?? '', '0');
        $allowed  = $places ?? (MeprCurrencyService::is_zero_decimal(strtoupper($currency)) ? 0 : 2);

        if (strlen($fraction) > $allowed) {
            $fields[$pointer] = null === $places
                ? 'Must use the decimal precision of the currency.'
                : 'Must have at most ' . $places . ' decimal places.';

            return 0.0;
        }

        $stored = (float) ($whole . '.' . str_pad($fraction, 2, '0'));

        if (!MeprUtils::money_fits($stored)) {
            $fields[$pointer] = 'Must be less than 100000000000000.';

            return 0.0;
        }

        return $stored;
    }

    /**
     * Tells whether an id is a membership.
     *
     * @param integer $id The product id.
     *
     * @return boolean
     */
    public static function is_membership(int $id): bool
    {
        $post = $id > 0 ? get_post($id) : null;

        return $post
            && MeprProduct::$cpt === $post->post_type
            && MeprProduct::TYPE_MEMBERSHIP === MeprProduct::stored_type_for($id);
    }

    /**
     * Checks that a subscription exists and belongs to the member and the membership.
     *
     * @param integer $sub_id             The subscription id.
     * @param integer $user_id            The member id.
     * @param integer $membership_id      The membership id.
     * @param string  $pointer            The JSON Pointer of the input that named the subscription.
     * @param string  $membership_pointer The JSON Pointer for a membership mismatch, $pointer when empty.
     *
     * @return array<string, string> The invalid fields by JSON Pointer.
     */
    private static function subscription_errors(
        int $sub_id,
        int $user_id,
        int $membership_id,
        string $pointer = '/subscription_id',
        string $membership_pointer = ''
    ): array {
        $sub = new MeprSubscription($sub_id);

        if (!$sub->id) {
            return [$pointer => 'The subscription was not found.'];
        }

        $errors = [];

        if ((int) $sub->user_id !== $user_id) {
            $errors[$pointer] = 'The subscription belongs to another member.';
        } elseif ((int) $sub->product_id !== $membership_id) {
            $errors[$membership_pointer ?: $pointer] = 'The subscription is for another membership.';
        }

        return $errors;
    }

    /**
     * Resolves the member of a write from the user id, login or email that was given.
     *
     * @param array<string, mixed>  $input  The prepared input.
     * @param array<string, string> $fields Collects the invalid fields by JSON Pointer.
     *
     * @return integer The member id, 0 when the member was not found.
     */
    private static function resolve_user(array $input, array &$fields): int
    {
        if (isset($input['user_login'])) {
            $pointer = '/user_login';
            $user    = MeprUtils::get_user_by('login', (string) $input['user_login']);
        } elseif (isset($input['user_email'])) {
            $pointer = '/user_email';
            $user    = MeprUtils::get_user_by('email', (string) $input['user_email']);
        } else {
            $pointer = '/user_id';
            $user    = get_userdata((int) ($input['user_id'] ?? 0));
        }

        if (!$user || (is_multisite() && !is_user_member_of_blog($user->ID))) {
            $fields[$pointer] = 'The member was not found.';

            return 0;
        }

        return (int) $user->ID;
    }

    /**
     * Resolves the subscription a write names by `subscription_id` or by its subscription number.
     *
     * The messages never repeat the number, which is Class P.
     *
     * @param array<string, mixed>  $input  The prepared input.
     * @param array<string, string> $fields Collects the invalid fields by JSON Pointer.
     *
     * @return integer The subscription id, 0 for none.
     */
    private static function resolve_subscription(array $input, array &$fields): int
    {
        $sub_id = (int) ($input['subscription_id'] ?? 0);

        if (!isset($input['subscr_id'])) {
            return $sub_id;
        }

        $sub = MeprSubscription::get_one_by_subscr_id((string) $input['subscr_id']);

        if (!$sub) {
            $fields['/subscr_id'] = 'The subscription was not found.';
        } elseif ($sub_id > 0 && (int) $sub->id !== $sub_id) {
            $fields['/subscr_id'] = 'The subscription number belongs to another subscription than subscription_id.';
        } else {
            $sub_id = (int) $sub->id;
        }

        return $sub_id;
    }

    /**
     * Refuses a payment reference shaped like a gateway id, so a manual record cannot point at a real charge.
     *
     * The message never repeats the value, which is Class P.
     *
     * @param array<string, mixed>  $input  The prepared input.
     * @param array<string, string> $fields Collects the invalid fields by JSON Pointer.
     *
     * @return void
     */
    private static function check_trans_num_shape(array $input, array &$fields): void
    {
        if (isset($input['trans_num']) && preg_match(self::GATEWAY_ID, (string) $input['trans_num'])) {
            $fields['/trans_num'] = 'The transaction number cannot look like a gateway id.';
        }
    }

    /**
     * Refuses a payment reference another transaction already holds.
     *
     * @param string  $trans_num The payment reference.
     * @param integer $own_id    The id of the transaction being updated, 0 for a create.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` and the reason `duplicate`.
     */
    private static function check_unique_trans_num(string $trans_num, int $own_id): void
    {
        $other = MeprTransaction::get_one_by_trans_num($trans_num);

        if ($other && (int) $other->id !== $own_id) {
            self::fail(
                MeprApiException::CONFLICT,
                'Another transaction already uses this transaction number.',
                ['reason' => 'duplicate']
            );
        }
    }

    /**
     * Resolves the currency a new transaction would carry.
     *
     * @param integer $subscription_id The subscription id, 0 for none.
     *
     * @return string The currency code.
     */
    private static function currency_of(int $subscription_id): string
    {
        $txn                  = new MeprTransaction();
        $txn->subscription_id = $subscription_id;

        return $txn->resolve_currency();
    }

    /**
     * Builds one `would_change` entry of a dry run.
     *
     * @param string      $field The field name.
     * @param string|null $old   The stored value, null when there is none.
     * @param string|null $new   The value after the change.
     *
     * @return array<string, string|null>
     */
    public static function change(string $field, ?string $old, ?string $new): array
    {
        return [
            'field' => $field,
            'old'   => $old,
            'new'   => $new,
        ];
    }

    /**
     * Lists the confirmation rows that storing a failed or refunded payment of a subscription expires.
     *
     * The rows are read with the predicate of MeprSubscription::expire_confirmation_txn().
     *
     * @param integer $subscription_id The linked subscription id, or 0 for none.
     * @param string  $status          The status the payment ends with.
     *
     * @return array<int, array<string, string|null>> One change per row that would expire.
     *
     * @throws MeprApiException With `internal_error` when the rows cannot be read.
     */
    public static function confirmation_expiry_changes(int $subscription_id, string $status): array
    {
        global $wpdb;

        $statuses = [MeprTransaction::$failed_str, MeprTransaction::$refunded_str];

        if ($subscription_id <= 0 || !in_array($status, $statuses, true)) {
            return [];
        }

        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT id, created_at, expires_at FROM {$wpdb->mepr_transactions} " .
                'WHERE subscription_id = %d AND txn_type = %s AND expires_at >= %s ORDER BY id',
                $subscription_id,
                MeprTransaction::$subscription_confirmation_str,
                MeprUtils::db_now()
            )
        );

        self::check_query(!is_array($rows));

        $changes = [];

        foreach ($rows as $row) {
            $changes[] = self::change(
                'transactions.' . (int) $row->id . '.expires_at',
                MeprApiSchema::format_timestamp($row->expires_at),
                MeprApiSchema::format_timestamp($row->created_at)
            );
        }

        return $changes;
    }

    /**
     * Throws an `invalid_input` exception.
     *
     * @param array<string, string> $fields JSON Pointer path to message.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function invalid(array $fields): void
    {
        self::fail(MeprApiException::INVALID_INPUT, 'Invalid input.', ['fields' => $fields]);
    }

    /**
     * Rejects failed reads without exposing database diagnostics.
     *
     * @param boolean $failed Whether the query returned an invalid result.
     *
     * @return void
     *
     * @throws MeprApiException When the database read failed.
     */
    private static function check_query(bool $failed = false): void
    {
        global $wpdb;

        if ($failed || '' !== $wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'Transactions could not be read.');
        }
    }

    /**
     * Builds the WHERE clause of a list call and the values its placeholders bind.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array{0: string, 1: array<int, int|string>} The conditions joined with AND and their values.
     *
     * @throws MeprApiException With `invalid_input` when a date is unreadable or the range is reversed.
     */
    private static function where(array $input): array
    {
        $clauses = [
            'tr.txn_type = %s',
            'tr.status <> %s',
        ];
        $args    = [
            MeprTransaction::$payment_str,
            MeprTransaction::$confirmed_str,
        ];

        $columns = [
            'user_id'         => 'tr.user_id',
            'membership_id'   => 'tr.product_id',
            'subscription_id' => 'tr.subscription_id',
        ];

        foreach ($columns as $key => $column) {
            if (isset($input[$key])) {
                $clauses[] = "{$column} = %d";
                $args[]    = (int) $input[$key];
            }
        }

        if (isset($input['status'])) {
            $clauses[] = 'tr.status = %s';
            $args[]    = (string) $input['status'];
        }

        $range = self::date_range($input);

        if (null !== $range['from']) {
            $clauses[] = 'tr.created_at >= %s';
            $args[]    = $range['from'];
        }

        if (null !== $range['to']) {
            $clauses[] = 'tr.created_at <= %s';
            $args[]    = $range['to'];
        }

        return [implode(' AND ', $clauses), $args];
    }

    /**
     * Reads the created date range of a list call as UTC database dates.
     *
     * A date without a time starts at 00:00:00 for `created_from` and ends at 23:59:59 for `created_to`.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array{from: string|null, to: string|null} The bounds, null when not given.
     *
     * @throws MeprApiException With `invalid_input` when a date is unreadable or the range is reversed.
     */
    private static function date_range(array $input): array
    {
        $range  = [
            'from' => null,
            'to'   => null,
        ];
        $fields = [];

        foreach (
            [
                'from' => 'created_from',
                'to'   => 'created_to',
            ] as $bound => $key
        ) {
            if (!isset($input[$key])) {
                continue;
            }

            $date = self::parse_date((string) $input[$key], 'to' === $bound);

            if (null === $date) {
                $fields['/' . $key] = 'Must be a date (YYYY-MM-DD) or an ISO 8601 date and time.';
                continue;
            }

            $range[$bound] = $date;
        }

        if (!$fields && null !== $range['from'] && null !== $range['to'] && $range['from'] > $range['to']) {
            $fields['/created_to'] = 'Must not be before created_from.';
        }

        if ($fields) {
            self::invalid($fields);
        }

        /*
         * Round inward to the stored whole-second precision after validating the original range.
         */
        foreach ($range as $bound => $date) {
            if (null === $date || false === strpos($date, '.')) {
                continue;
            }

            $second        = explode('.', $date)[0];
            $range[$bound] = 'from' === $bound
                ? (new DateTimeImmutable($second, new DateTimeZone('UTC')))->modify('+1 second')->format('Y-m-d H:i:s')
                : $second;
        }

        return $range;
    }

    /**
     * Converts a date or ISO 8601 date and time to a UTC database date.
     *
     * Only the `YYYY-MM-DD` date and the ISO 8601 date and time shapes are read, so relative or partial
     * values and out of range parts such as a 30th of February are rejected instead of being shifted.
     *
     * @param string  $value      The submitted value. A value without a zone is read as UTC.
     * @param boolean $end_of_day Whether a date without a time means the end of that day.
     *
     * @return string|null Null when the value cannot be read.
     */
    private static function parse_date(string $value, bool $end_of_day): ?string
    {
        $value = trim($value);
        $utc   = new DateTimeZone('UTC');

        if (preg_match(self::DATE_ONLY, $value)) {
            $time = $end_of_day ? ' 23:59:59' : ' 00:00:00';
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value . $time, $utc);
        } elseif (preg_match(self::DATE_TIME, $value, $parts) && self::valid_parts($parts)) {
            try {
                $date = new DateTimeImmutable($value, $utc);
            } catch (Exception $e) {
                return null;
            }
        } else {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();

        if (!$date || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        $fraction = preg_match('/\.(\d+)/', $value, $matches) ? rtrim($matches[1], '0') : '';

        return $date->setTimezone($utc)->format('Y-m-d H:i:s') . ('' !== $fraction ? '.' . $fraction : '');
    }

    /**
     * Checks the calendar date and clock parts of a matched ISO 8601 date and time.
     *
     * @param array<int, string> $parts The `DATE_TIME` captures: year, month, day, hour, minute, optional second.
     *
     * @return boolean Whether the date exists and the time is within range.
     */
    private static function valid_parts(array $parts): bool
    {
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[4] <= 23
            && (int) $parts[5] <= 59
            && (int) ($parts[6] ?? 0) <= 59;
    }

    /**
     * Reads the recorded line refund amounts of many transactions with one query.
     *
     * @param array<int, int> $ids The transaction ids.
     *
     * @return array<int, float> The amount by transaction id, absent when none is recorded.
     *
     * @throws MeprApiException With `internal_error` when the database read fails.
     */
    private static function recorded_refunds(array $ids): array
    {
        global $wpdb;

        if (!$ids) {
            return [];
        }

        $mepr_db      = new MeprDb();
        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT transaction_id, meta_value FROM {$mepr_db->transaction_meta}"
                . " WHERE meta_key = %s AND transaction_id IN ({$placeholders}) ORDER BY id ASC",
                array_merge([self::REFUND_META], $ids)
            )
        );
        // phpcs:enable

        self::check_query(null === $rows);

        $refunds = [];

        foreach ((array) $rows as $row) {
            $id = (int) $row->transaction_id;

            if (!isset($refunds[$id])) {
                $refunds[$id] = (float) (maybe_unserialize($row->meta_value) ?: 0);
            }
        }

        return $refunds;
    }

    /**
     * Resolves the currency of a transaction, looking up each subscription once.
     *
     * @param MeprTransaction    $txn    The transaction.
     * @param array<int, string> &$cache The currencies resolved through a subscription, by subscription id.
     *
     * @return string The ISO 4217 code.
     */
    private static function currency(MeprTransaction $txn, array &$cache): string
    {
        $subscription_id = (int) $txn->subscription_id;

        if (!empty($txn->currency) || $subscription_id <= 0) {
            return $txn->resolve_currency();
        }

        if (!isset($cache[$subscription_id])) {
            $cache[$subscription_id] = $txn->resolve_currency();
        }

        return $cache[$subscription_id];
    }

    /**
     * Builds the record of one transaction from the field subset.
     *
     * @param MeprTransaction    $txn         The transaction.
     * @param float|null         $recorded    The recorded line refund amount when already read, null to read it.
     * @param array<int, string> &$currencies The currencies resolved through a subscription, by subscription id.
     *
     * @return array<string, mixed> The record.
     */
    private static function record(MeprTransaction $txn, ?float $recorded = null, array &$currencies = []): array
    {
        $currency = self::currency($txn, $currencies);

        return [
            'id'              => (int) $txn->id,
            'user_id'         => (int) $txn->user_id,
            'membership_id'   => (int) $txn->product_id,
            'product_type'    => (string) $txn->product_type,
            'subscription_id' => (int) $txn->subscription_id > 0 ? (int) $txn->subscription_id : null,
            'order_id'        => (int) $txn->order_id > 0 ? (int) $txn->order_id : null,
            'status'          => (string) $txn->status,
            'txn_type'        => (string) $txn->txn_type,
            'currency'        => $currency,
            'amount'          => MeprApiSchema::format_money((float) $txn->amount, $currency),
            'tax_amount'      => MeprApiSchema::format_money((float) $txn->tax_amount, $currency),
            'tax_rate'        => (float) $txn->tax_rate,
            'total'           => MeprApiSchema::format_money((float) $txn->total, $currency),
            'gateway_label'   => self::gateway_label($txn),
            'created_at'      => MeprApiSchema::format_timestamp($txn->created_at),
            'expires_at'      => MeprApiSchema::format_timestamp($txn->expires_at),
            'refunded_at'     => MeprApiSchema::format_timestamp($txn->refunded_at),
            'amount_refunded' => MeprApiSchema::format_money(self::amount_refunded($txn, $recorded), $currency),
        ];
    }

    /**
     * Gets the amount refunded against a transaction.
     *
     * Cart line meta excludes unallocated order partial refunds. Refunded legacy transactions fall back to their total.
     *
     * @param MeprTransaction $txn      The transaction.
     * @param float|null      $recorded The recorded line refund amount when already read, null to read it.
     *
     * @return float The refunded amount.
     */
    private static function amount_refunded(MeprTransaction $txn, ?float $recorded): float
    {
        $refunded = $recorded ?? $txn->get_amount_refunded();

        if (
            $refunded <= 0.0
            && MeprTransaction::$flow_type_legacy_str === $txn->flow_type
            && MeprTransaction::$refunded_str === $txn->status
        ) {
            return (float) $txn->total;
        }

        return $refunded;
    }

    /**
     * Gets the display name of the gateway of a transaction or a subscription.
     *
     * Names are locale-dependent display text, with a translated `Unknown` fallback.
     *
     * @param MeprTransaction|MeprSubscription $record The transaction or the subscription.
     *
     * @return string The gateway name.
     */
    public static function gateway_label($record): string
    {
        $method = $record->payment_method();

        return $method && !empty($method->name)
            ? (string) $method->name
            : __('Unknown', 'memberpress');
    }

    /**
     * Throws the `conflict` exception of a transaction that is in the wrong state.
     *
     * @param string $message The fixed message.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function invalid_state(string $message): void
    {
        self::fail(MeprApiException::CONFLICT, $message, ['reason' => 'invalid_state']);
    }

    /**
     * Throws a typed API exception.
     *
     * @param string               $type    The error type.
     * @param string               $message The fixed message.
     * @param array<string, mixed> $details The error details.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function fail(string $type, string $message, array $details = []): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed messages, field names and ids.
        throw new MeprApiException($type, $message, $details);
    }
}
