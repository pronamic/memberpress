<?php

defined('ABSPATH') || exit;

/**
 * API operations for subscriptions: list, get, create, update, delete, and the lifecycle actions cancel, suspend
 * and resume.
 *
 * The callbacks hand the prepared input to MeprSubscriptionsService. Core operations use the
 * default surfaces, `cli` and `admin`.
 */
class MeprSubscriptionsOperations implements MeprApiOperationsInterface
{
    private const STATUSES = ['pending', 'active', 'suspended', 'cancelled'];

    private const SUMMARY_FIELDS = ['id', 'user_id', 'membership_id', 'status', 'price'];

    private const ACTIONS = [
        'cancel'  => 'Cancels a subscription at its gateway.',
        'suspend' => 'Suspends an active subscription at its gateway.',
        'resume'  => 'Resumes a suspended subscription at its gateway. The customer may need to complete a payment.',
    ];

    /**
     * Gets the subscription operation definitions.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return array_merge(
            [
                self::list_definition(),
                self::get_definition(),
                self::create_definition(),
                self::update_definition(),
                self::delete_definition(),
            ],
            array_map([self::class, 'lifecycle_definition'], array_keys(self::ACTIONS))
        );
    }

    /**
     * Builds the output properties of a subscription summary.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function summary_properties(): array
    {
        return [
            'id'               => ['type' => 'integer'],
            'user_id'          => ['type' => 'integer'],
            'membership_id'    => ['type' => 'integer'],
            'status'           => ['type' => 'string'],
            'price'            => ['type' => 'string'],
            'period'           => ['type' => 'integer'],
            'period_type'      => ['type' => 'string'],
            'trial_days'       => ['type' => 'integer'],
            'limit_cycles'     => ['type' => 'boolean'],
            'cycles_completed' => ['type' => 'integer'],
            'gateway_label'    => ['type' => 'string'],
            'created_at'       => ['type' => ['string', 'null']],
            'next_billing_at'  => ['type' => ['string', 'null']],
        ];
    }

    /**
     * Builds the list definition.
     *
     * @return array<string, mixed>
     */
    private static function list_definition(): array
    {
        $properties = self::summary_properties();

        return [
            'name'             => 'memberpress/subscriptions-list',
            'label'            => 'List subscriptions',
            'description'      => 'Lists subscriptions, filtered by member, membership, status and gateway.',
            'category'         => 'subscriptions',
            'resource'         => 'subscription',
            'action'           => 'list',
            'input_schema'     => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'properties'           => [
                    'page'          => [
                        'type'    => 'integer',
                        'minimum' => 1,
                        'default' => 1,
                    ],
                    'per_page'      => [
                        'type'    => 'integer',
                        'minimum' => 1,
                        'maximum' => 100,
                        'default' => 20,
                    ],
                    'orderby'       => [
                        'type'    => 'string',
                        'enum'    => array_keys(MeprSubscriptionsService::ORDERBY),
                        'default' => 'id',
                    ],
                    'order'         => [
                        'type'    => 'string',
                        'enum'    => ['asc', 'desc'],
                        'default' => 'asc',
                    ],
                    'user_id'       => [
                        'type'    => 'integer',
                        'minimum' => 1,
                    ],
                    'membership_id' => [
                        'type'    => 'integer',
                        'minimum' => 1,
                    ],
                    'status'        => [
                        'type' => 'string',
                        'enum' => self::STATUSES,
                    ],
                    'gateway'       => [
                        'type'        => 'string',
                        'minLength'   => 1,
                        'description' => 'Only subscriptions of this gateway ID.',
                    ],
                ],
            ],
            'output_schema'    => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['items', 'total', 'page', 'per_page'],
                'properties'           => [
                    'items'    => [
                        'type'  => 'array',
                        'items' => [
                            'type'                 => 'object',
                            'additionalProperties' => false,
                            'required'             => array_keys($properties),
                            'properties'           => $properties,
                        ],
                    ],
                    'total'    => ['type' => 'integer'],
                    'page'     => ['type' => 'integer'],
                    'per_page' => ['type' => 'integer'],
                ],
            ],
            'execute_callback' => static function (array $input, array $context): array {
                return MeprSubscriptionsService::list($input);
            },
            'permission'       => 'read',
            'meta'             => [
                'annotations' => [
                    'readonly'    => true,
                    'destructive' => false,
                    'idempotent'  => true,
                ],
                'cli'         => ['default_fields' => self::SUMMARY_FIELDS],
            ],
            'supports_dry_run' => false,
        ];
    }

    /**
     * Builds the get definition, the target the lifecycle operations reconcile against.
     *
     * @return array<string, mixed>
     */
    private static function get_definition(): array
    {
        return [
            'name'             => 'memberpress/subscriptions-get',
            'label'            => 'Get subscription',
            'description'      => 'Gets a subscription by id. `status` is the field to compare after a lifecycle '
                . 'action whose outcome is unknown.',
            'category'         => 'subscriptions',
            'resource'         => 'subscription',
            'action'           => 'get',
            'input_schema'     => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['id'],
                'properties'           => [
                    'id' => [
                        'type'    => 'integer',
                        'minimum' => 1,
                    ],
                ],
            ],
            'output_schema'    => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => array_keys(self::summary_properties()),
                'properties'           => self::summary_properties(),
            ],
            'execute_callback' => static function (array $input, array $context): array {
                return MeprSubscriptionsService::get($input);
            },
            'permission'       => 'read',
            'meta'             => [
                'annotations'   => [
                    'readonly'    => true,
                    'destructive' => false,
                    'idempotent'  => true,
                ],
                'lookup_fields' => ['id'],
                'cli'           => [
                    'positional'     => ['id'],
                    'default_fields' => self::SUMMARY_FIELDS,
                ],
            ],
            'supports_dry_run' => false,
        ];
    }

    /**
     * Builds the create definition.
     *
     * @return array<string, mixed>
     */
    private static function create_definition(): array
    {
        $properties = [
            'user_id'       => [
                'type'    => 'integer',
                'minimum' => 1,
            ],
            'membership_id' => [
                'type'    => 'integer',
                'minimum' => 1,
            ],
        ] + self::write_properties();

        return self::write_definition(
            'create',
            'Records a manual subscription. The price, period and cycle limit settings left out default from '
                . 'the membership. It does not charge anyone or create a schedule at a gateway, so the gateway is '
                . 'always manual.',
            $properties,
            ['user_id', 'membership_id']
        );
    }

    /**
     * Builds the update definition.
     *
     * @return array<string, mixed>
     */
    private static function update_definition(): array
    {
        $properties = [
            'id' => [
                'type'    => 'integer',
                'minimum' => 1,
            ],
        ] + self::write_properties();

        return self::write_definition(
            'update',
            'Updates a subscription. Only the keys you provide change. A status change on a subscription '
                . 'managed by a payment gateway is a conflict with the reason `gateway_managed`.',
            $properties,
            ['id']
        );
    }

    /**
     * Builds the delete definition.
     *
     * @return array<string, mixed>
     */
    private static function delete_definition(): array
    {
        $properties = [
            'id'            => ['type' => 'integer'],
            'user_id'       => ['type' => 'integer'],
            'membership_id' => ['type' => 'integer'],
            'deleted'       => ['type' => 'boolean'],
        ];

        return [
            'name'             => 'memberpress/subscriptions-delete',
            'label'            => 'Delete subscription',
            'description'      => 'Deletes a subscription and its transactions permanently, without contacting a '
                . 'gateway. A subscription managed by a payment gateway that is not cancelled, or expired and '
                . 'inactive, is a conflict with the reason `gateway_managed`.',
            'category'         => 'subscriptions',
            'resource'         => 'subscription',
            'action'           => 'delete',
            'input_schema'     => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['id'],
                'properties'           => [
                    'id' => [
                        'type'    => 'integer',
                        'minimum' => 1,
                    ],
                ],
            ],
            'output_schema'    => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => array_keys($properties),
                'properties'           => $properties,
            ],
            'execute_callback' => static function (array $input, array $context): array {
                return MeprSubscriptionsService::delete($input);
            },
            'preview_callback' => [MeprSubscriptionsService::class, 'preview_delete'],
            'permission'       => 'write',
            'meta'             => [
                'annotations'   => [
                    'readonly'    => false,
                    'destructive' => true,
                    'idempotent'  => true,
                ],
                'lookup_fields' => ['id'],
                'cli'           => [
                    'positional'      => ['id'],
                    'confirm_message' => 'Delete this subscription? Its transactions are removed first.',
                    'default_fields'  => array_keys($properties),
                ],
            ],
            'supports_dry_run' => true,
        ];
    }

    /**
     * Builds the input properties that create and update share.
     *
     * The subscription number is Class P: accepted here and never returned or echoed.
     *
     * @return array<string, mixed>
     */
    private static function write_properties(): array
    {
        return [
            'subscr_id' => [
                'type'        => 'string',
                'pattern'     => '^[A-Za-z0-9_-]+$',
                'maxLength'   => 255,
                'description' => 'The gateway subscription number. It is never returned. A create generates one '
                    . 'when it is left out.',
            ],
            'status'    => [
                'type'        => 'string',
                'enum'        => self::STATUSES,
                'description' => 'The status to store, pending on a create when left out. No gateway is called, '
                    . 'so an update refuses it on a subscription managed by a payment gateway. Use the cancel, '
                    . 'suspend and resume operations there.',
            ],
            'price'     => [
                'type'        => ['string', 'number'],
                'description' => 'The price before tax. A create takes the price of the membership when it is left '
                    . 'out.',
            ],
        ];
    }

    /**
     * Builds a create or update definition.
     *
     * @param string               $action      The action, create or update.
     * @param string               $description The description.
     * @param array<string, mixed> $properties  The input properties.
     * @param array<int, string>   $required    The required input names.
     *
     * @return array<string, mixed>
     */
    private static function write_definition(
        string $action,
        string $description,
        array $properties,
        array $required
    ): array {
        $is_update = 'update' === $action;
        $output    = self::summary_properties();
        $meta      = [
            'annotations' => [
                'readonly'    => false,
                'destructive' => false,
                'idempotent'  => $is_update,
            ],
            'cli'         => [
                'positional'     => $is_update ? ['id'] : [],
                'default_fields' => self::SUMMARY_FIELDS,
            ],
        ];

        if ($is_update) {
            $meta['lookup_fields'] = ['id'];
        }

        return [
            'name'             => 'memberpress/subscriptions-' . $action,
            'label'            => ucfirst($action) . ' subscription',
            'description'      => $description,
            'category'         => 'subscriptions',
            'resource'         => 'subscription',
            'action'           => $action,
            'input_schema'     => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => $required,
                'properties'           => $properties,
            ],
            'output_schema'    => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => array_keys($output),
                'properties'           => $output,
            ],
            'execute_callback' => static function (array $input, array $context) use ($action): array {
                return call_user_func([MeprSubscriptionsService::class, $action], $input);
            },
            'preview_callback' => [MeprSubscriptionsService::class, 'preview_' . $action],
            'permission'       => 'write',
            'meta'             => $meta,
            'supports_dry_run' => true,
        ];
    }

    /**
     * Builds the definition of one lifecycle action.
     *
     * @param string $action The action: cancel, suspend or resume.
     *
     * @return array<string, mixed>
     */
    private static function lifecycle_definition(string $action): array
    {
        return [
            'name'             => 'memberpress/subscriptions-' . $action,
            'label'            => ucfirst($action) . ' subscription',
            'description'      => self::ACTIONS[$action],
            'category'         => 'subscriptions',
            'resource'         => 'subscription',
            'action'           => $action,
            'input_schema'     => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['subscription_id'],
                'properties'           => [
                    'subscription_id' => [
                        'type'    => 'integer',
                        'minimum' => 1,
                    ],
                    'notify'          => [
                        'type'        => 'boolean',
                        'default'     => true,
                        'description' => 'cancel' === $action
                            ? 'Whether the gateway may send notices. False is accepted for a cancel only.'
                            : 'Only true is accepted for this action.',
                    ],
                ],
            ],
            'output_schema'    => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['subscription_id', 'status'],
                'properties'           => [
                    'subscription_id' => ['type' => 'integer'],
                    'status'          => ['type' => 'string'],
                ],
            ],
            'execute_callback' => static function (array $input, array $context) use ($action): array {
                return MeprSubscriptionsService::run($action, $input);
            },
            'preview_callback' => static function (array $input) use ($action): array {
                return MeprSubscriptionsService::preview($action, $input);
            },
            'permission'       => 'write',
            'meta'             => [
                'annotations'   => [
                    'readonly'    => false,
                    'destructive' => true,
                    'idempotent'  => 'resume' !== $action,
                ],
                'lookup_fields' => ['subscription_id'],
                'subject_field' => 'subscription_id',
                'reconcile'     => [
                    'operation' => 'memberpress/subscriptions-get',
                    'field'     => 'status',
                ],
                'cli'           => [
                    'positional'      => ['subscription_id'],
                    'confirm_message' => ucfirst($action) . ' this subscription?',
                    'default_fields'  => ['subscription_id', 'status'],
                ],
            ],
            'supports_dry_run' => true,
        ];
    }
}
