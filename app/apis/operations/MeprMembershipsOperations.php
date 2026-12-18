<?php

defined('ABSPATH') || exit;

/**
 * API operations for memberships: list, get, create, update and delete.
 *
 * The callbacks hand the prepared input to MeprMembershipsService, which holds
 * the rules and the documented field subset. Core operations use the default
 * surfaces, `cli` and `admin`.
 */
class MeprMembershipsOperations implements MeprApiOperationsInterface
{
    private const READ_FIELDS = ['id', 'title', 'status', 'price', 'period', 'period_type'];

    private const HTML_FORMAT = ['format' => 'html'];

    private const CONSTRAINTS = [
        'price'                      => ['minimum' => 0],
        'period'                     => ['minimum' => 1],
        'period_type'                => ['enum' => ['weeks', 'months', 'years', 'lifetime']],
        'limit_cycles_num'           => ['minimum' => 1],
        'limit_cycles_action'        => ['enum' => ['expire', 'lifetime', 'expires_after']],
        'limit_cycles_expires_after' => ['minimum' => 1],
        'limit_cycles_expires_type'  => ['enum' => ['days', 'weeks', 'months', 'years']],
        'trial_days'                 => [
            'minimum' => 1,
            'maximum' => 365,
        ],
        'trial_amount'               => ['minimum' => 0],
        'group_id'                   => ['minimum' => 0],
        'expire_type'                => ['enum' => ['none', 'delay', 'fixed']],
        'expire_after'               => ['minimum' => 1],
        'expire_unit'                => ['enum' => ['days', 'weeks', 'months', 'years']],
        'expire_fixed'               => [
            'pattern'     => '^(\\d{4}-\\d{2}-\\d{2})?$',
            'description' => 'Y-m-d, used when expire_type is fixed.',
        ],
        'thank_you_page_type'        => ['enum' => ['', 'message', 'page']],
        'thank_you_page_id'          => ['minimum' => 0],
        'pricing_display'            => ['enum' => ['auto', 'custom', 'none']],
        'pricing_button_position'    => ['enum' => ['header', 'footer', 'both']],
        'signup_button_text'         => self::HTML_FORMAT,
        'pricing_title'              => self::HTML_FORMAT,
        'pricing_button_txt'         => self::HTML_FORMAT,
        'pricing_heading_txt'        => self::HTML_FORMAT,
        'pricing_footer_txt'         => self::HTML_FORMAT,
        'thank_you_message'          => self::HTML_FORMAT,
    ];

    /**
     * Gets the membership operation definitions.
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
        return self::definition('list', 'Lists memberships.', 'read', [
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
                'enum'    => ['id', 'title'],
                'default' => 'id',
            ],
            'order'       => [
                'type'    => 'string',
                'enum'    => ['asc', 'desc'],
                'default' => 'asc',
            ],
            'status'      => [
                'type'        => 'string',
                'enum'        => ['publish', 'draft', 'pending', 'future', 'private', 'trash'],
                'default'     => 'publish',
                'description' => 'Only memberships with this status. Defaults to publish; trash only when asked for.',
            ],
            'group_id'    => [
                'type'        => 'integer',
                'minimum'     => 0,
                'description' => 'Only memberships in this group. Use 0 for memberships that are not in a group.',
            ],
            'period_type' => [
                'type'        => 'string',
                'enum'        => ['weeks', 'months', 'years', 'lifetime'],
                'description' => 'Only memberships with this billing period type.',
            ],
            'search'      => [
                'type'        => 'string',
                'description' => 'Only memberships whose title, content or excerpt matches this text.',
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
        ], [MeprMembershipsService::class, 'list'], self::read_meta([]));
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
            'Gets a membership by id.',
            'read',
            [
                'id' => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
            self::record_schema(),
            [MeprMembershipsService::class, 'get'],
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
            'Creates a membership. It is published unless status is draft.',
            'write',
            ['title' => ['type' => 'string']] + self::writable_properties(),
            self::record_schema(),
            [MeprMembershipsService::class, 'create'],
            self::write_meta(false, false, [], [])
        );

        $definition['input_schema']['required'] = ['title'];
        $definition['preview_callback']         = [MeprMembershipsService::class, 'preview_create'];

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
            'id'    => [
                'type'    => 'integer',
                'minimum' => 1,
            ],
            'title' => [
                'type'        => 'string',
                'description' => 'A new title for the membership.',
            ],
        ] + self::writable_properties();

        $definition = self::definition(
            'update',
            'Updates a membership. Only the keys you provide change.',
            'write',
            $properties,
            self::record_schema(),
            [MeprMembershipsService::class, 'update'],
            self::write_meta(false, true, ['positional' => ['id']])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprMembershipsService::class, 'preview_update'];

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
            'Moves a membership to the trash, or deletes it permanently with force. A membership in use is refused.',
            'write',
            [
                'id'    => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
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
            [MeprMembershipsService::class, 'delete'],
            self::write_meta(true, true, [
                'positional'      => ['id'],
                'confirm_message' => 'Delete this membership?',
                'default_fields'  => ['id', 'title', 'deleted', 'trashed'],
            ])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprMembershipsService::class, 'preview_delete'];

        return $definition;
    }

    /**
     * Builds the input properties a create and an update share.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function writable_properties(): array
    {
        $properties = [
            'status' => [
                'type' => 'string',
                'enum' => MeprMembershipsService::STATUS_WRITABLE,
            ],
        ];

        foreach (MeprMembershipsService::writable_fields() as $key => $field) {
            $type             = 'money' === $field['type'] ? ['string', 'number'] : $field['type'];
            $properties[$key] = ['type' => $type] + (self::CONSTRAINTS[$key] ?? []);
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
     * @param array<string, mixed> $cli         The `meta.cli` keys.
     * @param array<int, string>   $lookup      Input fields that identify a membership.
     *
     * @return array<string, mixed>
     */
    private static function write_meta(bool $destructive, bool $idempotent, array $cli, array $lookup = ['id']): array
    {
        $meta = [
            'annotations' => [
                'readonly'    => false,
                'destructive' => $destructive,
                'idempotent'  => $idempotent,
            ],
            'cli'         => $cli + ['default_fields' => self::READ_FIELDS],
        ];

        if (!empty($lookup)) {
            $meta['lookup_fields'] = $lookup;
        }

        return $meta;
    }

    /**
     * Builds a definition shared by every membership operation.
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
            'name'             => 'memberpress/memberships-' . $action,
            'label'            => ucfirst($action) . ' membership' . ('list' === $action ? 's' : ''),
            'description'      => $description,
            'category'         => 'memberships',
            'resource'         => 'membership',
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
     * Builds the output schema of one membership from the documented field subset.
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

        foreach (MeprMembershipsService::FIELDS as $key => $field) {
            $properties[$key] = $field['schema'] ?? ['type' => 'money' === $field['type'] ? 'string' : $field['type']];
        }

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => array_keys($properties),
            'properties'           => $properties,
        ];
    }
}
