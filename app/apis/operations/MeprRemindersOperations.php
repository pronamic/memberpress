<?php

defined('ABSPATH') || exit;

/**
 * API operations for reminders: list, get, create, update and delete.
 *
 * The callbacks hand the prepared input to MeprRemindersService, which holds the
 * rules and the documented field subset. Reminders owned by add-ons, such as the
 * Gifting reminders, share the post type and are never listed or changed here.
 * Core operations use the default surfaces, `cli` and `admin`.
 */
class MeprRemindersOperations implements MeprApiOperationsInterface
{
    private const READ_FIELDS = [
        'id',
        'title',
        'trigger_length',
        'trigger_interval',
        'trigger_timing',
        'trigger_event',
    ];

    /**
     * Gets the reminder operation definitions.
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
        return self::definition('list', 'Lists reminders.', 'read', [
            'page'     => [
                'type'    => 'integer',
                'minimum' => 1,
                'default' => 1,
            ],
            'per_page' => [
                'type'    => 'integer',
                'minimum' => 1,
                'maximum' => 100,
                'default' => 20,
            ],
            'orderby'  => [
                'type'    => 'string',
                'enum'    => ['id', 'title'],
                'default' => 'id',
            ],
            'order'    => [
                'type'    => 'string',
                'enum'    => ['asc', 'desc'],
                'default' => 'asc',
            ],
            'status'   => [
                'type'        => 'string',
                'enum'        => ['publish', 'draft', 'pending', 'future', 'private', 'trash'],
                'default'     => 'publish',
                'description' => 'Only reminders with this status. Defaults to publish; trash only when asked for.',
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
        ], [MeprRemindersService::class, 'list'], self::read_meta([]));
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
            'Gets a reminder by id.',
            'read',
            ['id' => self::id_property()],
            self::record_schema(),
            [MeprRemindersService::class, 'get'],
            self::read_meta(['positional' => ['id']])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['meta']['lookup_fields']    = ['id'];

        return $definition;
    }

    /**
     * Builds the create definition.
     *
     * @return array<string, mixed>
     */
    private static function create_definition(): array
    {
        $definition = self::definition(
            'create',
            'Creates a reminder. Omitted trigger settings take the admin defaults. The title is generated'
            . ' from the trigger and no emails are configured.',
            'write',
            self::writable_properties(),
            self::record_schema(),
            [MeprRemindersService::class, 'create'],
            self::write_meta(false, false, [])
        );

        $definition['preview_callback'] = [MeprRemindersService::class, 'preview_create'];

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
            'Updates a reminder. Only the keys you provide change, and its emails are untouched.'
            . ' A title that was set by hand is kept.',
            'write',
            ['id' => self::id_property()] + self::writable_properties(),
            self::record_schema(),
            [MeprRemindersService::class, 'update'],
            self::write_meta(false, true, ['positional' => ['id']])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['meta']['lookup_fields']    = ['id'];
        $definition['preview_callback']         = [MeprRemindersService::class, 'preview_update'];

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
            'Moves a reminder to the trash, or deletes it permanently with force.',
            'write',
            [
                'id'    => self::id_property(),
                'force' => [
                    'type'        => 'boolean',
                    'description' => 'Delete permanently instead of trashing.',
                ],
            ],
            [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['id', 'title', 'deleted', 'trashed'],
                'properties'           => [
                    'id'      => ['type' => 'integer'],
                    'title'   => ['type' => 'string'],
                    'deleted' => ['type' => 'boolean'],
                    'trashed' => ['type' => 'boolean'],
                ],
            ],
            [MeprRemindersService::class, 'delete'],
            self::write_meta(true, true, [
                'positional'      => ['id'],
                'confirm_message' => 'Delete this reminder?',
                'default_fields'  => ['id', 'title', 'deleted', 'trashed'],
            ])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['meta']['lookup_fields']    = ['id'];
        $definition['preview_callback']         = [MeprRemindersService::class, 'preview_delete'];

        return $definition;
    }

    /**
     * Builds the reminder id input property.
     *
     * @return array<string, mixed>
     */
    private static function id_property(): array
    {
        return [
            'type'    => 'integer',
            'minimum' => 1,
        ];
    }

    /**
     * Builds the input properties a create and an update share.
     *
     * The allowed values come from the model, so they follow its trigger lists.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function writable_properties(): array
    {
        $model = new MeprReminder(MeprRemindersService::NO_POST);

        return [
            'trigger_length'   => [
                'type'    => 'integer',
                'minimum' => 0,
            ],
            'trigger_interval' => [
                'type' => 'string',
                'enum' => $model->trigger_intervals,
            ],
            'trigger_timing'   => [
                'type' => 'string',
                'enum' => $model->trigger_timings,
            ],
            'trigger_event'    => [
                'type' => 'string',
                'enum' => $model->trigger_events,
            ],
            'filter_products'  => [
                'type'        => 'boolean',
                'description' => 'Send only for the memberships in products. Needs at least one.',
            ],
            'products'         => [
                'type'        => 'array',
                'format'      => 'json',
                'description' => 'Membership ids. Stored only while filter_products is true.',
                'items'       => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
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
     * @param boolean              $destructive Whether the action is on the destructive list.
     * @param boolean              $idempotent  Whether repeating it yields the same state.
     * @param array<string, mixed> $cli         The `meta.cli` keys. A `default_fields` entry replaces the read fields.
     *
     * @return array<string, mixed>
     */
    private static function write_meta(bool $destructive, bool $idempotent, array $cli): array
    {
        return [
            'annotations' => [
                'readonly'    => false,
                'destructive' => $destructive,
                'idempotent'  => $idempotent,
            ],
            'cli'         => $cli + ['default_fields' => self::READ_FIELDS],
        ];
    }

    /**
     * Builds a definition shared by every reminder operation.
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
            'name'             => 'memberpress/reminders-' . $action,
            'label'            => ucfirst($action) . ' reminder' . ('list' === $action ? 's' : ''),
            'description'      => $description,
            'category'         => 'reminders',
            'resource'         => 'reminder',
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
     * Builds the output schema of one reminder.
     *
     * @return array<string, mixed>
     */
    private static function record_schema(): array
    {
        $properties = [
            'id'     => ['type' => 'integer'],
            'title'  => ['type' => 'string'],
            'status' => ['type' => 'string'],
        ];

        foreach (MeprRemindersService::FIELDS as $key => $type) {
            $properties[$key] = 'array' === $type
                ? [
                    'type'  => 'array',
                    'items' => ['type' => 'integer'],
                ]
                : ['type' => $type];
        }

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => array_keys($properties),
            'properties'           => $properties,
        ];
    }
}
