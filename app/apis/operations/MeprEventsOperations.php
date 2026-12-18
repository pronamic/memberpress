<?php

defined('ABSPATH') || exit;

/**
 * API operations for events: list and get.
 *
 * The event log is append-only, so there are no write operations. The callbacks hand the prepared input to
 * MeprEventsService. Core operations use the default surfaces, `cli` and `admin`.
 */
class MeprEventsOperations implements MeprApiOperationsInterface
{
    private const SUMMARY_FIELDS = ['id', 'event', 'evt_id', 'evt_id_type', 'created_at'];

    /**
     * Gets the event operation definitions.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            self::list_definition(),
            self::get_definition(),
        ];
    }

    /**
     * Builds the list definition.
     *
     * @return array<string, mixed>
     */
    private static function list_definition(): array
    {
        return self::definition(
            'list',
            'Lists events, filtered by event name and by the record they belong to.',
            [
                'page'        => [
                    'type'    => 'integer',
                    'minimum' => 1,
                    'default' => 1,
                ],
                'per_page'    => [
                    'type'    => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                    'default' => 20,
                ],
                'orderby'     => [
                    'type'    => 'string',
                    'enum'    => array_keys(MeprEventsService::ORDERBY),
                    'default' => 'id',
                ],
                'order'       => [
                    'type'    => 'string',
                    'enum'    => ['asc', 'desc'],
                    'default' => 'asc',
                ],
                'event'       => [
                    'type'        => 'string',
                    'minLength'   => 1,
                    'description' => 'Only events with this name, for example `transaction-completed`.',
                ],
                'evt_id'      => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Only events of the record with this id. Combine it with `evt_id_type`.',
                ],
                'evt_id_type' => [
                    'type'        => 'string',
                    'enum'        => MeprEventsService::ID_TYPES,
                    'description' => 'Only events of this type of record.',
                ],
            ],
            [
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
            ],
            [MeprEventsService::class, 'list'],
            []
        );
    }

    /**
     * Builds the get definition.
     *
     * @return array<string, mixed>
     */
    private static function get_definition(): array
    {
        $definition = self::definition(
            'get',
            'Gets an event by id.',
            [
                'id' => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
            self::record_schema(),
            [MeprEventsService::class, 'get'],
            ['positional' => ['id']]
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['meta']['lookup_fields']    = ['id'];

        return $definition;
    }

    /**
     * Builds a definition shared by the event operations.
     *
     * @param string               $action      The action.
     * @param string               $description The description.
     * @param array<string, mixed> $input       Input properties.
     * @param array<string, mixed> $output      The output schema.
     * @param callable             $callback    The execute callback.
     * @param array<string, mixed> $cli         The `meta.cli` keys.
     *
     * @return array<string, mixed>
     */
    private static function definition(
        string $action,
        string $description,
        array $input,
        array $output,
        callable $callback,
        array $cli
    ): array {
        return [
            'name'             => 'memberpress/events-' . $action,
            'label'            => ucfirst($action) . ' event' . ('list' === $action ? 's' : ''),
            'description'      => $description,
            'category'         => 'events',
            'resource'         => 'event',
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
            'permission'       => 'read',
            'meta'             => [
                'annotations' => [
                    'readonly'    => true,
                    'destructive' => false,
                    'idempotent'  => true,
                ],
                'cli'         => $cli + ['default_fields' => self::SUMMARY_FIELDS],
            ],
            'supports_dry_run' => false,
        ];
    }

    /**
     * Builds the output schema of one event.
     *
     * `member`, `transaction` and `subscription` hold the record the event points to, in the shape of the
     * matching resource, and are null for the others. The event arguments are not part of the record.
     *
     * @return array<string, mixed>
     */
    private static function record_schema(): array
    {
        $subscription = MeprSubscriptionsOperations::summary_properties();
        $properties   = [
            'id'           => ['type' => 'integer'],
            'event'        => ['type' => 'string'],
            'evt_id'       => [
                'type'        => 'integer',
                'description' => 'The id of the record the event belongs to.',
            ],
            'evt_id_type'  => [
                'type'        => 'string',
                'description' => 'The type of that record: users, transactions, subscriptions or drm.',
            ],
            'created_at'   => ['type' => ['string', 'null']],
            'member'       => [
                'type'        => ['object', 'null'],
                'description' => 'The member, for an event of a user. Null when the member no longer exists.',
            ] + MeprMembersOperations::record_schema(),
            'transaction'  => [
                'type'        => ['object', 'null'],
                'description' => 'The transaction, for an event of a transaction. Null when it no longer exists.',
            ] + MeprTransactionsOperations::record_schema(),
            'subscription' => [
                'type'                 => ['object', 'null'],
                'description'          => 'The subscription, for an event of a subscription. Null when it no longer '
                    . 'exists.',
                'additionalProperties' => false,
                'required'             => array_keys($subscription),
                'properties'           => $subscription,
            ],
        ];

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => array_keys($properties),
            'properties'           => $properties,
        ];
    }
}
