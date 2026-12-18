<?php

defined('ABSPATH') || exit;

/**
 * Business rules of the subscription operations.
 *
 * The lifecycle actions hand the prepared input to MeprGatewayActionService,
 * which loads the subscription, takes its lock and calls the gateway. Every
 * failure reaches the runner as a typed MeprApiException.
 */
class MeprSubscriptionsService
{
    /**
     * The columns a list can be ordered by, by input value.
     */
    public const ORDERBY = [
        'id'         => 'sub.id',
        'created_at' => 'sub.created_at',
    ];

    /**
     * Lists subscriptions.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     */
    public static function list(array $input): array
    {
        global $wpdb;

        $mepr_db  = new MeprDb();
        $page     = (int) $input['page'];
        $per_page = (int) $input['per_page'];
        $order    = self::ORDERBY[$input['orderby'] ?? 'id'] ?? 'sub.id';
        $dir      = 'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC';
        $clauses  = ['1=1'];
        $columns  = [
            'user_id'       => 'user_id',
            'membership_id' => 'product_id',
        ];

        foreach ($columns as $key => $column) {
            if (isset($input[$key])) {
                $clauses[] = $wpdb->prepare("sub.{$column} = %d", (int) $input[$key]); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed column names.
            }
        }

        if (isset($input['status'])) {
            $clauses[] = $wpdb->prepare('sub.status = %s', (string) $input['status']);
        }

        if (isset($input['gateway'])) {
            $clauses[] = $wpdb->prepare('sub.gateway = %s', (string) $input['gateway']);
        }

        $where = implode(' AND ', $clauses);

        /*
         * The table name, the whitelisted column and direction, and the clauses prepared above are interpolated.
         */
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $total = $wpdb->get_var("SELECT COUNT(*) FROM {$mepr_db->subscriptions} AS sub WHERE {$where}");
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT sub.* FROM {$mepr_db->subscriptions} AS sub WHERE {$where}"
                . " ORDER BY {$order} {$dir}, sub.id {$dir} LIMIT %d OFFSET %d",
                $per_page,
                ($page - 1) * $per_page
            )
        );
        // phpcs:enable

        if (null === $total || !is_array($rows) || '' !== $wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'Subscriptions could not be read.');
        }

        return [
            'items'    => array_map(static function ($row): array {
                return self::summary(new MeprSubscription((array) $row));
            }, $rows),
            'total'    => (int) $total,
            'page'     => $page,
            'per_page' => $per_page,
        ];
    }

    /**
     * Gets one subscription.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The subscription record.
     *
     * @throws MeprApiException With `not_found` when the id is not a subscription.
     */
    public static function get(array $input): array
    {
        return self::summary(self::load((int) $input['id']));
    }

    /**
     * Deletes a subscription and its transactions.
     *
     * The delete never contacts a gateway, so a gateway managed subscription is a conflict until it is
     * cancelled, or expired and no longer active.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The id, the member and membership of the deleted subscription.
     *
     * @throws MeprApiException With `not_found` or `conflict` when it cannot be deleted, or `internal_error`
     *                          when the delete fails.
     */
    public static function delete(array $input): array
    {
        $id = (int) $input['id'];

        $subscription_locks = MeprGatewayActionService::subscription_locks($id);

        return MeprGatewayActionService::with_locks($subscription_locks, function () use ($id): array {
            self::load_deletable($id);
            $transactions = self::child_transactions($id);
            $locks        = self::delete_locks($transactions);

            return MeprGatewayActionService::with_locks($locks, function () use ($id, $locks): array {
                $sub          = self::load_deletable($id);
                $transactions = self::child_transactions($id);

                if (self::delete_locks($transactions) !== $locks) {
                    self::fail(MeprApiException::CONFLICT, 'The subscription transactions changed before they could be deleted.', [ // phpcs:ignore Generic.Files.LineLength.TooLong -- One message string.
                        'reason'    => 'invalid_state',
                        'retryable' => true,
                    ]);
                }

                $result = [
                    'id'            => (int) $sub->id,
                    'user_id'       => (int) $sub->user_id,
                    'membership_id' => (int) $sub->product_id,
                    'deleted'       => true,
                ];
                $ids    = array_map(static fn($txn): int => (int) $txn->id, $transactions);

                $committed = null;
                try {
                    $deleted = $sub->destroy_with_transactions($ids, $committed);
                } catch (Throwable $e) {
                    self::fail(MeprApiException::INTERNAL_ERROR, 'The subscription could not be deleted.', [
                        'committed' => $committed,
                        'subject'   => $result['id'],
                    ]);
                }
                if (!$deleted) {
                    self::fail(MeprApiException::INTERNAL_ERROR, 'The subscription could not be deleted.', [
                        'committed' => $committed,
                        'subject'   => $result['id'],
                    ]);
                }

                return $result;
            });
        });
    }

    /**
     * Reads child transactions and rejects a database error.
     *
     * @param integer $id The subscription id.
     *
     * @return array The child rows.
     */
    private static function child_transactions(int $id): array
    {
        global $wpdb;
        $rows = MeprTransaction::get_all_by_subscription_id($id);
        if (!is_array($rows) || $wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The subscription transactions could not be read.', [
                'committed' => false,
                'subject'   => $id,
            ]);
        }

        return $rows;
    }

    /**
     * Collects distinct child refund locks, with cart orders before transactions.
     *
     * @param array $transactions The child transaction rows.
     *
     * @return array<int, array{0: string, 1: int}> The lock names and TTLs in a deterministic order.
     */
    private static function delete_locks(array $transactions): array
    {
        $orders   = [];
        $children = [];

        foreach ($transactions as $row) {
            $locks               = MeprGatewayActionService::refund_locks(new MeprTransaction((array) $row));
            $child               = array_pop($locks);
            $children[$child[0]] = $child;

            foreach ($locks as $lock) {
                $orders[$lock[0]] = $lock;
            }
        }

        ksort($orders);
        ksort($children);

        return array_values($orders + $children);
    }

    /**
     * Previews a delete.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With `not_found` or `conflict` when the subscription cannot be deleted.
     */
    public static function preview_delete(array $input): array
    {
        $sub = self::load_deletable((int) $input['id']);

        $changes = [MeprTransactionsService::change('subscription', (string) $sub->status, 'deleted')];
        foreach (self::child_transactions((int) $sub->id) as $transaction) {
            $changes[] = MeprTransactionsService::change(
                'transactions.' . (int) $transaction->id,
                (string) $transaction->status,
                'deleted'
            );
        }

        return [
            'dry_run'      => true,
            'id'           => (int) $sub->id,
            'would_change' => $changes,
            'checks'       => self::checks('exists', 'not_gateway_managed'),
        ];
    }

    /**
     * Runs a lifecycle action at the subscription's gateway.
     *
     * @param string               $action The action: cancel, suspend or resume.
     * @param array<string, mixed> $input  The prepared input.
     *
     * @return array<string, mixed> The subscription id and status.
     *
     * @throws MeprApiException With the typed error of the gateway action service.
     */
    public static function run(string $action, array $input): array
    {
        return call_user_func(
            [MeprGatewayActionService::class, $action . '_subscription'],
            (int) $input['subscription_id'],
            $input
        );
    }

    /**
     * Previews a lifecycle action.
     *
     * @param string               $action The action: cancel, suspend or resume.
     * @param array<string, mixed> $input  The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With the typed error the action would answer.
     */
    public static function preview(string $action, array $input): array
    {
        return MeprGatewayActionService::preview_subscription_action($action, (int) $input['subscription_id'], $input);
    }

    /**
     * Creates a manual subscription.
     *
     * Fields that are left out default from the membership. The gateway is always manual, so a created
     * subscription has no schedule at a payment provider.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The subscription record.
     *
     * @throws MeprApiException With `invalid_input` or `conflict` when the input is refused, or `internal_error`
     *                          when the subscription cannot be stored.
     */
    public static function create(array $input): array
    {
        $sub = new MeprSubscription();

        self::assign($sub, self::plan_create($input));

        /*
         * The model fires its store hooks before the database result is known, so a failure
         * cannot promise that nothing was applied: committed is unknown unless the row exists.
         * A listener that throws while the insert is being filtered leaves the row saved and
         * the id unset, so the row is looked up by its subscription number.
         */
        try {
            $stored = $sub->store();
        } catch (Throwable $e) {
            $stored = false;
        }

        if (!$stored) {
            $id = (int) $sub->id;

            if ($id <= 0) {
                $found = MeprSubscription::get_one_by_subscr_id((string) $sub->subscr_id);
                $id    = $found ? (int) $found->id : 0;
            }

            $message = 'The subscription was unable to be saved.';
            $details = ['committed' => null];

            if ($id > 0) {
                $message = 'The subscription was saved but a store hook failed.';
                $details = [
                    'committed' => true,
                    'subject'   => $id,
                ];
            }

            self::fail(MeprApiException::INTERNAL_ERROR, $message, $details);
        }

        try {
            return self::summary(self::load((int) $sub->id));
        } catch (Throwable $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The subscription was saved but could not be read back.', [
                'committed' => true,
                'subject'   => (int) $sub->id,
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
     * @throws MeprApiException With `invalid_input` or `conflict` when the input is refused.
     */
    public static function preview_create(array $input): array
    {
        $values = self::plan_create($input);

        return [
            'dry_run'      => true,
            'would_change' => self::changes($values, null, MeprCurrencyService::get_primary_currency()),
            'checks'       => self::checks('valid_input', 'member_exists', 'membership_exists'),
        ];
    }

    /**
     * Updates a subscription. Only the keys that are given change.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The subscription record.
     *
     * @throws MeprApiException When the input is refused, the subscription is locked or it cannot be stored.
     */
    public static function update(array $input): array
    {
        $id = (int) $input['id'];

        /*
         * The lock keeps a gateway lifecycle action from changing the subscription between the
         * load and the store, which writes the whole model.
         */
        return MeprGatewayActionService::with_locks(
            MeprGatewayActionService::subscription_locks($id),
            function () use ($id, $input) {
                $sub    = self::load($id);
                $values = self::plan_update($sub, $input);

                if ($values) {
                    self::assign($sub, $values);

                    /*
                     * The model fires its store hooks before the database result is known, so a failure
                     * cannot promise that nothing was applied: committed is unknown.
                     */
                    if (!$sub->store()) {
                        self::fail(MeprApiException::INTERNAL_ERROR, 'The subscription was unable to be saved.', [
                            'committed' => null,
                            'subject'   => $id,
                        ]);
                    }
                }

                return self::summary(new MeprSubscription($id));
            }
        );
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
        $sub    = self::load((int) $input['id']);
        $values = self::plan_update($sub, $input);

        return [
            'dry_run'      => true,
            'id'           => (int) $sub->id,
            'would_change' => self::changes($values, $sub, self::currency_of($sub)),
            'checks'       => self::checks('exists', 'valid_input', 'status_not_gateway_managed'),
        ];
    }

    /**
     * Loads a subscription for a delete.
     *
     * @param integer $id The subscription id.
     *
     * @return MeprSubscription The subscription.
     *
     * @throws MeprApiException With `not_found`, or `conflict` and the reason `gateway_managed` while a gateway
     *                          managed subscription is neither cancelled nor expired and inactive.
     */
    private static function load_deletable(int $id): MeprSubscription
    {
        $sub = self::load($id);

        if (
            self::is_gateway_managed($sub)
            && MeprSubscription::$cancelled_str !== (string) $sub->status
            && (MeprSubscription::$active_str === (string) $sub->status || !$sub->is_expired())
        ) {
            self::fail(
                MeprApiException::CONFLICT,
                'A subscription managed by a payment gateway must be cancelled, or expired and inactive, '
                . 'before it is deleted.',
                ['reason' => 'gateway_managed']
            );
        }

        return $sub;
    }

    /**
     * Builds the record of one subscription that the reads and the writes return.
     *
     * The subscription number and the token are never returned.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return array<string, mixed> The record.
     */
    private static function summary(MeprSubscription $sub): array
    {
        return [
            'id'               => (int) $sub->id,
            'user_id'          => (int) $sub->user_id,
            'membership_id'    => (int) $sub->product_id,
            'status'           => (string) $sub->status,
            'price'            => MeprApiSchema::format_money((float) $sub->price, self::currency_of($sub)),
            'period'           => (int) $sub->period,
            'period_type'      => (string) $sub->period_type,
            'trial_days'       => (int) $sub->trial_days,
            'limit_cycles'     => (bool) $sub->limit_cycles,
            'cycles_completed' => (int) $sub->txn_count,
            'gateway_label'    => MeprTransactionsService::gateway_label($sub),
            'created_at'       => MeprApiSchema::format_timestamp($sub->created_at),
            'next_billing_at'  => MeprApiSchema::format_timestamp($sub->next_billing_at ?: null),
        ];
    }

    /**
     * Loads a subscription.
     *
     * @param integer $id The subscription id.
     *
     * @return MeprSubscription The subscription.
     *
     * @throws MeprApiException With `not_found` when the id is not a subscription.
     */
    private static function load(int $id): MeprSubscription
    {
        $sub = new MeprSubscription($id);

        if (empty($sub->id)) {
            self::fail(MeprApiException::NOT_FOUND, 'Subscription not found.', [
                'resource' => 'subscription',
                'id'       => $id,
            ]);
        }

        return $sub;
    }

    /**
     * Validates a create and resolves the values it would store.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The values by model property.
     *
     * @throws MeprApiException With `invalid_input` or `conflict` when a value is refused.
     */
    private static function plan_create(array $input): array
    {
        $fields        = [];
        $user_id       = (int) $input['user_id'];
        $membership_id = (int) $input['membership_id'];

        if (!get_userdata($user_id) || (is_multisite() && !is_user_member_of_blog($user_id))) {
            $fields['/user_id'] = 'The member was not found.';
        }

        if (!MeprTransactionsService::is_membership($membership_id)) {
            $fields['/membership_id'] = 'The membership was not found.';
        }

        $given = self::read_values($input, MeprCurrencyService::get_primary_currency(), $fields);

        if ($fields) {
            self::fail(MeprApiException::INVALID_INPUT, 'Invalid input.', ['fields' => $fields]);
        }

        $product = new MeprProduct($membership_id);
        $values  = $given + [
            'status'                     => MeprSubscription::$pending_str,
            'price'                      => (float) $product->price,
            'period'                     => max(1, (int) $product->period),
            'period_type'                => (string) $product->period_type,
            'limit_cycles'               => (bool) $product->limit_cycles,
            'limit_cycles_num'           => max(1, (int) $product->limit_cycles_num),
            'limit_cycles_action'        => $product->limit_cycles_action ?: null,
            'limit_cycles_expires_after' => max(1, (int) $product->limit_cycles_expires_after),
            'limit_cycles_expires_type'  => (string) $product->limit_cycles_expires_type,
        ];

        if (isset($values['subscr_id'])) {
            self::check_unique_subscr_id((string) $values['subscr_id'], 0);
        }

        $values['user_id']    = $user_id;
        $values['product_id'] = $membership_id;
        $values['gateway']    = MeprTransaction::$manual_gateway_str;
        $values['total']      = $values['price'];

        return $values;
    }

    /**
     * Validates an update and resolves the values it would change.
     *
     * A value equal to the stored one is not a change.
     *
     * @param MeprSubscription     $sub   The subscription.
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The changed values by model property.
     *
     * @throws MeprApiException With `invalid_input` or `conflict` when the input is refused.
     */
    private static function plan_update(MeprSubscription $sub, array $input): array
    {
        $fields = [];
        $values = self::read_values($input, self::currency_of($sub), $fields);

        if (isset($values['price']) && !MeprUtils::money_fits($values['price'], (float) $sub->tax_amount)) {
            $fields['/price'] = 'Price plus tax must be less than 100000000000000.';
        }

        if ($fields) {
            self::fail(MeprApiException::INVALID_INPUT, 'Invalid input.', ['fields' => $fields]);
        }

        foreach ($values as $key => $value) {
            $same = 'price' === $key
                ? abs($value - (float) $sub->price) < 0.005
                : (string) $value === (string) $sub->$key;

            if ($same) {
                unset($values[$key]);
            }
        }

        if (isset($values['status']) && self::is_gateway_managed($sub)) {
            self::fail(
                MeprApiException::CONFLICT,
                'The status of a subscription managed by a payment gateway changes through the gateway.',
                ['reason' => 'gateway_managed']
            );
        }

        if (isset($values['subscr_id'])) {
            self::check_unique_subscr_id((string) $values['subscr_id'], (int) $sub->id);
        }

        if (isset($values['price'])) {
            $values['total'] = round($values['price'] + (float) $sub->tax_amount, 2);
        }

        return $values;
    }

    /**
     * Reads the given write inputs as the values the model stores.
     *
     * Only keys that were given are returned. The schema has already checked types and enums.
     *
     * @param array<string, mixed>  $input    The prepared input.
     * @param string                $currency The subscription currency.
     * @param array<string, string> $fields   Collects the invalid fields by JSON Pointer.
     *
     * @return array<string, mixed> The values by model property.
     */
    private static function read_values(array $input, string $currency, array &$fields): array
    {
        $values = array_intersect_key($input, array_flip(['subscr_id', 'status']));

        if (array_key_exists('price', $input)) {
            $values['price'] = MeprTransactionsService::money($input['price'], '/price', $fields, $currency);
        }

        return $values;
    }

    /**
     * Refuses a subscription number another subscription already holds.
     *
     * The message never repeats the number, which is Class P.
     *
     * @param string  $subscr_id The subscription number.
     * @param integer $own_id    The id of the subscription being updated, 0 for a create.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` and the reason `duplicate`.
     */
    private static function check_unique_subscr_id(string $subscr_id, int $own_id): void
    {
        $other = MeprSubscription::get_one_by_subscr_id($subscr_id);

        if ($other && (int) $other->id !== $own_id) {
            self::fail(
                MeprApiException::CONFLICT,
                'Another subscription already uses this subscription number.',
                ['reason' => 'duplicate']
            );
        }
    }

    /**
     * Tells whether a payment gateway manages a subscription.
     *
     * A subscription on the manual or free gateway has nothing at a provider, so its status is a local value.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return boolean
     */
    private static function is_gateway_managed(MeprSubscription $sub): bool
    {
        $local = [MeprTransaction::$manual_gateway_str, MeprTransaction::$free_gateway_str];

        return !in_array((string) $sub->gateway, $local, true);
    }

    /**
     * Copies planned values onto a subscription model.
     *
     * @param MeprSubscription     $sub    The subscription.
     * @param array<string, mixed> $values The values by model property.
     *
     * @return void
     */
    private static function assign(MeprSubscription $sub, array $values): void
    {
        foreach ($values as $key => $value) {
            $sub->$key = $value;
        }
    }

    /**
     * Builds the `would_change` entries of planned values.
     *
     * The values are the stored ones, and the runner withholds the Class P subscription number from the result.
     *
     * @param array<string, mixed>  $values   The values by model property.
     * @param MeprSubscription|null $sub      The subscription being updated, null for a create.
     * @param string                $currency The subscription currency.
     *
     * @return array<int, array<string, string|null>>
     */
    private static function changes(array $values, ?MeprSubscription $sub, string $currency): array
    {
        $changes = [];

        foreach ($values as $key => $value) {
            $old       = $sub ? $sub->$key : null;
            $changes[] = MeprTransactionsService::change(
                'product_id' === $key ? 'membership_id' : $key,
                null === $old ? null : self::text($key, $old, $currency),
                self::text($key, $value, $currency)
            );
        }

        return $changes;
    }

    /**
     * Formats a value for a `would_change` entry. Money uses the format of the returned record.
     *
     * @param string $key      The model property.
     * @param mixed  $value    The value.
     * @param string $currency The subscription currency.
     *
     * @return string|null
     */
    private static function text(string $key, $value, string $currency): ?string
    {
        if (null === $value) {
            return null;
        }

        if (in_array($key, ['price', 'total'], true)) {
            return MeprApiSchema::format_money((float) $value, $currency);
        }

        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /**
     * Builds the passed checks of a dry run.
     *
     * @param string ...$names The check names.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function checks(string ...$names): array
    {
        return array_map(static function (string $name): array {
            return [
                'name'   => $name,
                'passed' => true,
            ];
        }, $names);
    }

    /**
     * Resolves the currency of a subscription, the primary currency when it stores none.
     *
     * @param MeprSubscription $sub The subscription.
     *
     * @return string The ISO 4217 currency code.
     */
    private static function currency_of(MeprSubscription $sub): string
    {
        return !empty($sub->currency)
            ? strtoupper((string) $sub->currency)
            : MeprCurrencyService::get_primary_currency();
    }

    /**
     * Throws a typed error.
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
