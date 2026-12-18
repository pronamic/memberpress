<?php

defined('ABSPATH') || exit;

/**
 * API operations for groups: list, get, create, update and delete.
 *
 * The callbacks hand the prepared input to MeprGroupsService, which holds the
 * rules and the documented field subset. Core operations use the default
 * surfaces, `cli` and `admin`.
 */
class MeprGroupsOperations implements MeprApiOperationsInterface
{
    private const READ_FIELDS = ['id', 'title', 'status', 'is_upgrade_path'];

    /**
     * Gets the group operation definitions.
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
        return self::definition('list', 'Lists groups.', 'read', [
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
                'description' => 'Only groups with this status. Defaults to publish; trash only when asked for.',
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
        ], [MeprGroupsService::class, 'list'], self::read_meta([]));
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
            'Gets a group by id.',
            'read',
            ['id' => self::id_property()],
            self::record_schema(),
            [MeprGroupsService::class, 'get'],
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
            'Creates a group. It is published unless status is draft.',
            'write',
            ['title' => ['type' => 'string']] + self::writable_properties(),
            self::record_schema(),
            [MeprGroupsService::class, 'create'],
            self::write_meta(false, false, [])
        );

        $definition['input_schema']['required'] = ['title'];
        $definition['preview_callback']         = [MeprGroupsService::class, 'preview_create'];

        return $definition;
    }

    /**
     * Builds the update definition.
     *
     * @return array<string, mixed>
     */
    private static function update_definition(): array
    {
        $properties = [
            'id'    => self::id_property(),
            'title' => [
                'type'        => 'string',
                'description' => 'A new title for the group.',
            ],
        ] + self::writable_properties();

        $definition = self::definition(
            'update',
            'Updates a group. Only the keys you provide change.',
            'write',
            $properties,
            self::record_schema(),
            [MeprGroupsService::class, 'update'],
            self::write_meta(false, true, ['positional' => ['id']])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['meta']['lookup_fields']    = ['id'];
        $definition['preview_callback']         = [MeprGroupsService::class, 'preview_update'];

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
            'Moves a group to the trash, or deletes it permanently with force. Its memberships are released.',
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
            [MeprGroupsService::class, 'delete'],
            self::write_meta(true, true, [
                'positional'      => ['id'],
                'confirm_message' => 'Delete this group?',
                'default_fields'  => ['id', 'title', 'deleted', 'trashed'],
            ])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['meta']['lookup_fields']    = ['id'];
        $definition['preview_callback']         = [MeprGroupsService::class, 'preview_delete'];

        return $definition;
    }

    /**
     * Builds the group id input property.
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
     * @return array<string, array<string, mixed>>
     */
    private static function writable_properties(): array
    {
        $properties = [
            'status'  => [
                'type' => 'string',
                'enum' => MeprGroupsService::STATUS_WRITABLE,
            ],
            'content' => [
                'type'   => 'string',
                'format' => 'html',
            ],
        ];

        foreach (MeprGroupsService::FIELDS as $key => $type) {
            $properties[$key] = ['type' => $type];
        }

        return $properties;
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
     * Builds a definition shared by every group operation.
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
            'name'             => 'memberpress/groups-' . $action,
            'label'            => ucfirst($action) . ' group' . ('list' === $action ? 's' : ''),
            'description'      => $description,
            'category'         => 'groups',
            'resource'         => 'group',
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
     * Builds the output schema of one group.
     *
     * @return array<string, mixed>
     */
    private static function record_schema(): array
    {
        $properties = [
            'id'      => ['type' => 'integer'],
            'title'   => ['type' => 'string'],
            'content' => ['type' => 'string'],
            'status'  => ['type' => 'string'],
        ];

        foreach (MeprGroupsService::FIELDS as $key => $type) {
            $properties[$key] = ['type' => $type];
        }

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => array_keys($properties),
            'properties'           => $properties,
        ];
    }
}
