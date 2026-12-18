<?php

defined('ABSPATH') || exit;

/**
 * API operations for transactions: list, get, create, update, expire, refund and delete.
 *
 * The callbacks hand the prepared input to MeprTransactionsService, which
 * holds the query, the write rules and the field subset. Core operations use the default
 * surfaces, `cli` and `admin`.
 */
class MeprTransactionsOperations implements MeprApiOperationsInterface
{
    private const READ_FIELDS = [
        'id',
        'user_id',
        'membership_id',
        'status',
        'total',
        'currency',
        'created_at',
        'amount_refunded',
    ];

    /**
     * Gets the transaction operation definitions.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            self::list_definition(),
            self::get_definition(),
            self::create_definition(),
            self::update_definition(),
            self::expire_definition(),
            self::refund_definition(),
            self::delete_definition(),
        ];
    }

    /**
     * Builds the list definition.
     *
     * @return array<string, mixed>
     */
    private static function list_definition(): array
    {
        $description = 'Lists transactions. Subscription confirmations are left out, as in the admin list.';

        return self::definition('list', $description, 'read', [
            'page'            => [
                'type'    => 'integer',
                'minimum' => 1,
                'default' => 1,
            ],
            'per_page'        => [
                'type'    => 'integer',
                'minimum' => 1,
                'maximum' => 100,
                'default' => 20,
            ],
            'orderby'         => [
                'type'        => 'string',
                'enum'        => array_keys(MeprTransactionsService::ORDERBY),
                'default'     => 'id',
                'description' => 'Sorting by total compares the stored figures as numbers and does not convert '
                    . 'currencies.',
            ],
            'order'           => [
                'type'    => 'string',
                'enum'    => ['asc', 'desc'],
                'default' => 'asc',
            ],
            'user_id'         => [
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Only transactions of this member.',
            ],
            'membership_id'   => [
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Only transactions for this product ID, including memberships, digital and '
                    . 'physical products.',
            ],
            'subscription_id' => [
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Only transactions of this subscription.',
            ],
            'status'          => [
                'type'        => 'string',
                'enum'        => MeprTransactionsService::STATUSES,
                'description' => 'Only transactions with this status.',
            ],
            'created_from'    => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Only transactions created at or after this UTC date (YYYY-MM-DD) '
                    . 'or ISO 8601 date and time.',
            ],
            'created_to'      => [
                'type'        => 'string',
                'minLength'   => 1,
                'description' => 'Only transactions created at or before this UTC date '
                    . '(YYYY-MM-DD, through the end of that day) or ISO 8601 date and time.',
            ],
        ], [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['items', 'total', 'page', 'per_page'],
            'properties'           => [
                'items'    => [
                    'type'  => 'array',
                    'items' => self::record_schema(),
                ],
                'total'    => ['type' => 'integer'],
                'page'     => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ],
        ], [MeprTransactionsService::class, 'list'], self::read_meta([]));
    }

    /**
     * Builds the get definition.
     *
     * Lookup is by id only. Looking up by transaction number would reveal whether a payment id exists.
     *
     * @return array<string, mixed>
     */
    private static function get_definition(): array
    {
        $definition = self::definition(
            'get',
            'Gets a transaction by id. `amount_refunded` reconciles per-line refunds only. '
                . 'Unallocated order partial refunds must be reconciled at order level.',
            'read',
            [
                'id' => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
            self::record_schema(),
            [MeprTransactionsService::class, 'get'],
            self::read_meta(['positional' => ['id']])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['meta']['lookup_fields']    = ['id'];

        return $definition;
    }

    /**
     * Builds the create definition.
     *
     * Only the manual gateway is accepted. The payment reference and the subscription number are Class P inputs.
     *
     * @return array<string, mixed>
     */
    private static function create_definition(): array
    {
        $definition = self::definition(
            'create',
            'Records a manual transaction and fires the events of the admin create form. '
                . 'It does not charge anyone and the gateway is always manual.',
            'write',
            [
                'user_id'         => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'The member. Give one of `user_id`, `user_login` or `user_email`.',
                ],
                'user_login'      => [
                    'type'      => 'string',
                    'minLength' => 1,
                ],
                'user_email'      => [
                    'type'      => 'string',
                    'minLength' => 1,
                ],
                'membership_id'   => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
                'amount'          => self::money_schema('The amount before tax.'),
                'tax_amount'      => self::money_schema('The tax amount.', '0'),
                'tax_rate'        => [
                    'type'        => 'number',
                    'minimum'     => 0,
                    'maximum'     => 999.999,
                    'default'     => 0,
                    'description' => 'The tax rate in percent.',
                ],
                'status'          => [
                    'type'        => 'string',
                    'enum'        => MeprTransactionsService::WRITE_STATUSES,
                    'default'     => 'complete',
                    'description' => 'A refund is not a status to set. It goes through the refund path of the gateway.',
                ],
                'gateway'         => [
                    'type'        => 'string',
                    'enum'        => [MeprTransaction::$manual_gateway_str],
                    'default'     => MeprTransaction::$manual_gateway_str,
                    'description' => 'Only the manual gateway can be recorded here.',
                ],
                'subscription_id' => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'The subscription of the same member and membership this payment belongs to.',
                ],
                'subscr_id'       => self::subscr_id_schema(),
                'trans_num'       => self::trans_num_schema('A generated one when left out.'),
                'created_at'      => self::date_schema('The creation time, now by default.'),
                'expires_at'      => self::date_schema(
                    'The end of access, 23:59:59 UTC of its day, from the membership when left out.'
                ),
            ],
            self::record_schema(),
            [MeprTransactionsService::class, 'create'],
            self::write_meta(false, false, [])
        );

        $definition['input_schema']['required'] = ['membership_id', 'amount'];
        $definition['input_schema']['oneOf']    = [
            ['required' => ['user_id']],
            ['required' => ['user_login']],
            ['required' => ['user_email']],
        ];
        $definition['preview_callback']         = [MeprTransactionsService::class, 'preview_create'];

        return $definition;
    }

    /**
     * Builds the update definition.
     *
     * @return array<string, mixed>
     */
    private static function update_definition(): array
    {
        $definition = self::definition(
            'update',
            'Updates a transaction. Only the keys you provide change. A status of refunded cannot be set.',
            'write',
            [
                'id'            => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
                'user_id'       => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'The member. Give at most one of `user_id`, `user_login` or `user_email`.',
                ],
                'user_login'    => [
                    'type'      => 'string',
                    'minLength' => 1,
                ],
                'user_email'    => [
                    'type'      => 'string',
                    'minLength' => 1,
                ],
                'membership_id' => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
                'status'        => [
                    'type'        => 'string',
                    'enum'        => MeprTransactionsService::WRITE_STATUSES,
                    'description' => 'A refund is not a status to set. It goes through the refund path of the gateway.',
                ],
                'gateway'       => [
                    'type'        => 'string',
                    'enum'        => [MeprTransaction::$manual_gateway_str],
                    'description' => 'Only the manual gateway can be set here.',
                ],
                'amount'        => self::money_schema('The amount before tax.'),
                'tax_amount'    => self::money_schema('The tax amount.'),
                'tax_rate'      => [
                    'type'        => 'number',
                    'minimum'     => 0,
                    'maximum'     => 999.999,
                    'description' => 'The tax rate in percent.',
                ],
                'subscr_id'     => self::subscr_id_schema(),
                'trans_num'     => self::trans_num_schema(),
                'created_at'    => self::date_schema('The creation time.'),
                // Reject values that text sanitization could turn into a lifetime value.
                'expires_at'    => self::date_schema(
                    'The end of access, 23:59:59 UTC of its day. Null, an empty string or the string null makes '
                    . 'it a lifetime transaction.',
                    true
                ) + ['pattern' => '^\s*(?:null\s*|[0-9][0-9TtZz:.+\s-]*)?$'],
            ],
            self::record_schema(),
            [MeprTransactionsService::class, 'update'],
            self::write_meta(false, true, ['positional' => ['id']], ['id'])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprTransactionsService::class, 'preview_update'];

        return $definition;
    }

    /**
     * Builds the expire definition.
     *
     * @return array<string, mixed>
     */
    private static function expire_definition(): array
    {
        $definition = self::definition(
            'expire',
            'Ends the access of a complete transaction now and fires its expiry events. '
                . 'A transaction that has already expired is returned unchanged.',
            'write',
            [
                'id' => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
            self::record_schema(),
            [MeprTransactionsService::class, 'expire'],
            self::write_meta(
                true,
                true,
                [
                    'positional'      => ['id'],
                    'confirm_message' => 'Expire this transaction?',
                ],
                ['id']
            )
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprTransactionsService::class, 'preview_expire'];

        return $definition;
    }

    /**
     * Builds the refund definition.
     *
     * The refund takes the legacy transaction path or the cart order path of the gateway action
     * service. `clear_marker` and `idempotency_key` are for operators and are marked so a bridge
     * does not offer them to agents by default.
     *
     * @return array<string, mixed>
     */
    private static function refund_definition(): array
    {
        $definition = self::definition(
            'refund',
            'Refunds a complete transaction at its gateway. A legacy transaction is refunded in full, '
                . 'a cart order line can be refunded in part. The result is `outcome_unknown` when the gateway '
                . 'may have refunded without a local record, and `details.reconcile` names the read to compare.',
            'write',
            [
                'transaction_id'      => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
                'amount'              => self::money_schema(
                    'The amount to refund, the whole refundable balance when left out.'
                ),
                'reason'              => [
                    'type'        => 'string',
                    'description' => 'Why the refund is made. Required with `clear_marker`.',
                ],
                'notify'              => [
                    'type'        => 'boolean',
                    'default'     => true,
                    'description' => 'Refund notices are always sent, so only true is accepted.',
                ],
                'cancel_subscription' => [
                    'type'        => 'boolean',
                    'default'     => false,
                    'description' => 'Cancel the subscription after a full refund.',
                ],
                'idempotency_key'     => [
                    'type'            => 'string',
                    'pattern'         => '^[A-Za-z0-9_-]{1,64}$',
                    'sensitive'       => true,
                    'x-mepr-operator' => true,
                    'description'     => 'A key that makes a repeated call return the first result.',
                ],
                'clear_marker'        => [
                    'type'            => 'boolean',
                    'default'         => false,
                    'x-mepr-operator' => true,
                    'description'     => 'Clears an unresolved refund marker, for gateways that cannot replay a key.',
                ],
            ],
            [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['transaction_id', 'status', 'amount_refunded', 'refund_type'],
                'properties'           => [
                    'transaction_id'  => ['type' => 'integer'],
                    'status'          => ['type' => 'string'],
                    'amount_refunded' => ['type' => 'string'],
                    'refund_type'     => [
                        'type' => 'string',
                        'enum' => ['full', 'partial'],
                    ],
                    'order_status'    => ['type' => 'string'],
                ],
            ],
            [MeprTransactionsService::class, 'refund'],
            self::write_meta(
                true,
                false,
                [
                    'positional'      => ['transaction_id'],
                    'confirm_message' => 'Refund this transaction?',
                    'default_fields'  => ['transaction_id', 'status', 'amount_refunded', 'refund_type'],
                ],
                ['transaction_id']
            ) + [
                'subject_field' => 'transaction_id',
                'reconcile'     => [
                    'operation' => 'memberpress/transactions-get',
                    'field'     => 'amount_refunded',
                ],
            ]
        );

        $definition['input_schema']['required'] = ['transaction_id'];
        $definition['preview_callback']         = [MeprTransactionsService::class, 'preview_refund'];

        return $definition;
    }

    /**
     * Builds the delete definition.
     *
     * @return array<string, mixed>
     */
    private static function delete_definition(): array
    {
        $definition = self::definition(
            'delete',
            'Deletes a transaction permanently. The member can lose access to protected content.',
            'write',
            [
                'id' => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
            [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['id', 'user_id', 'membership_id', 'deleted'],
                'properties'           => [
                    'id'            => ['type' => 'integer'],
                    'user_id'       => ['type' => 'integer'],
                    'membership_id' => ['type' => 'integer'],
                    'deleted'       => ['type' => 'boolean'],
                ],
            ],
            [MeprTransactionsService::class, 'delete'],
            self::write_meta(
                true,
                true,
                [
                    'positional'      => ['id'],
                    'confirm_message' => 'Delete this transaction?',
                    'default_fields'  => ['id', 'user_id', 'membership_id', 'deleted'],
                ],
                ['id']
            )
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprTransactionsService::class, 'preview_delete'];

        return $definition;
    }

    /**
     * Builds the schema of a money input, a number or a numeric string.
     *
     * @param string      $description The description.
     * @param string|null $default     The default, none when null.
     *
     * @return array<string, mixed>
     */
    private static function money_schema(string $description, ?string $default = null): array
    {
        $schema = [
            'type'        => ['string', 'number'],
            'description' => $description,
        ];

        if (null !== $default) {
            $schema['default'] = $default;
        }

        return $schema;
    }

    /**
     * Builds the schema of the payment reference input, a Class P field that is never returned.
     *
     * @param string $note Text added to the description.
     *
     * @return array<string, mixed>
     */
    private static function trans_num_schema(string $note = ''): array
    {
        return [
            'type'        => 'string',
            'pattern'     => '^[A-Za-z0-9_-]+$',
            'maxLength'   => 255,
            'description' => trim('The payment reference. It is never returned. A value shaped like a gateway id, '
                . 'such as `pi_` or `ch_`, is refused, and so is one another transaction uses. ' . $note),
        ];
    }

    /**
     * Builds the schema of the subscription number input, a Class P field that is never returned.
     *
     * @return array<string, mixed>
     */
    private static function subscr_id_schema(): array
    {
        return [
            'type'        => 'string',
            'pattern'     => '^[A-Za-z0-9_-]+$',
            'maxLength'   => 255,
            'description' => 'The gateway subscription number of the subscription this payment belongs to. '
                . 'It is never returned.',
        ];
    }

    /**
     * Builds the schema of a date input.
     *
     * @param string  $description The description.
     * @param boolean $nullable    Whether null and an empty string are accepted.
     *
     * @return array<string, mixed>
     */
    private static function date_schema(string $description, bool $nullable = false): array
    {
        return [
            'type'        => $nullable ? ['string', 'null'] : 'string',
            'minLength'   => $nullable ? 0 : 1,
            'description' => $description . ' A UTC date (YYYY-MM-DD) or an ISO 8601 date and time.',
        ];
    }

    /**
     * Builds the meta of a readonly operation.
     *
     * @param array<string, mixed> $cli The `meta.cli` keys.
     *
     * @return array<string, mixed>
     */
    private static function read_meta(array $cli): array
    {
        return [
            'annotations' => [
                'readonly'    => true,
                'destructive' => false,
                'idempotent'  => true,
            ],
            'cli'         => $cli + ['default_fields' => self::READ_FIELDS],
        ];
    }

    /**
     * Builds the meta of a write operation.
     *
     * Only a write on an existing transaction names `lookup_fields`, since a create has no input that identifies a
     * record.
     *
     * @param boolean              $destructive Whether the action is on the destructive list.
     * @param boolean              $idempotent  Whether repeating it yields the same state.
     * @param array<string, mixed> $cli         The `meta.cli` keys.
     * @param array<int, string>   $lookup      The input properties that identify the transaction, empty for none.
     *
     * @return array<string, mixed>
     */
    private static function write_meta(bool $destructive, bool $idempotent, array $cli, array $lookup = []): array
    {
        $meta = [
            'annotations' => [
                'readonly'    => false,
                'destructive' => $destructive,
                'idempotent'  => $idempotent,
            ],
            'cli'         => $cli + ['default_fields' => self::READ_FIELDS],
        ];

        if ($lookup) {
            $meta['lookup_fields'] = $lookup;
        }

        return $meta;
    }

    /**
     * Builds a definition shared by every transaction operation.
     *
     * @param string               $action      The action.
     * @param string               $description The description.
     * @param string               $permission  The permission, `read` or `write`.
     * @param array<string, mixed> $input       Input properties.
     * @param array<string, mixed> $output      The output schema.
     * @param callable             $callback    The execute callback.
     * @param array<string, mixed> $meta        The meta.
     *
     * @return array<string, mixed>
     */
    private static function definition(
        string $action,
        string $description,
        string $permission,
        array $input,
        array $output,
        callable $callback,
        array $meta
    ): array {
        return [
            'name'             => 'memberpress/transactions-' . $action,
            'label'            => ucfirst($action) . ' transaction' . ('list' === $action ? 's' : ''),
            'description'      => $description,
            'category'         => 'transactions',
            'resource'         => 'transaction',
            'action'           => $action,
            'input_schema'     => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'properties'           => $input,
            ],
            'output_schema'    => $output,
            'execute_callback' => static function (array $input, array $context) use ($callback): array {
                return call_user_func($callback, $input);
            },
            'permission'       => $permission,
            'meta'             => $meta,
            'supports_dry_run' => 'write' === $permission,
        ];
    }

    /**
     * Builds the output schema of one transaction.
     *
     * Money fields are strings at the currency's decimal places and timestamps are ISO 8601 UTC.
     *
     * @return array<string, mixed>
     */
    public static function record_schema(): array
    {
        $properties = [
            'id'              => ['type' => 'integer'],
            'user_id'         => ['type' => 'integer'],
            'membership_id'   => [
                'type'        => 'integer',
                'description' => 'The product ID, including memberships, digital and physical products.',
            ],
            'product_type'    => [
                'type'        => 'string',
                'description' => 'The product type stored on the transaction.',
            ],
            'subscription_id' => ['type' => ['integer', 'null']],
            'order_id'        => ['type' => ['integer', 'null']],
            'status'          => ['type' => 'string'],
            'txn_type'        => [
                'type'        => 'string',
                'description' => 'The row type. `payment` is a payment, other types are records such as '
                    . 'subscription confirmations.',
            ],
            'currency'        => ['type' => 'string'],
            'amount'          => ['type' => 'string'],
            'tax_amount'      => ['type' => 'string'],
            'tax_rate'        => ['type' => 'number'],
            'total'           => ['type' => 'string'],
            'gateway_label'   => ['type' => 'string'],
            'created_at'      => ['type' => ['string', 'null']],
            'expires_at'      => ['type' => ['string', 'null']],
            'refunded_at'     => ['type' => ['string', 'null']],
            'amount_refunded' => ['type' => 'string'],
        ];

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => array_keys($properties),
            'properties'           => $properties,
        ];
    }
}
