<?php

defined('ABSPATH') || exit;

/**
 * API operations for members: list, get, create, update and delete.
 *
 * The callbacks hand the prepared input to MeprMembersService, which holds the
 * rules, the target rank checks and the field subset. Core operations use the
 * default surfaces, `cli` and `admin`.
 */
class MeprMembersOperations implements MeprApiOperationsInterface
{
    private const READ_FIELDS = ['id', 'login', 'email', 'display_name', 'status'];

    /**
     * Gets the member operation definitions.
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
        return self::definition('list', 'Lists members.', 'read', [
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
                'enum'    => array_keys(MeprMembersService::ORDERBY),
                'default' => 'id',
            ],
            'order'         => [
                'type'    => 'string',
                'enum'    => ['asc', 'desc'],
                'default' => 'asc',
            ],
            'search'        => [
                'type'        => 'string',
                'description' => 'Only members whose login, email, name or status matches this text.',
            ],
            'membership_id' => [
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Only members of this membership. With a status, only access of that status counts.',
            ],
            'status'        => [
                'type'        => 'string',
                'enum'        => MeprMembersService::STATUSES,
                'description' => 'Only members with this status, as the admin members list filters.',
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
        ], [MeprMembersService::class, 'list'], self::read_meta());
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
            'Gets a member by id, login or email.',
            'read',
            [
                'id'    => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
                'login' => [
                    'type'      => 'string',
                    'minLength' => 1,
                ],
                'email' => [
                    'type'      => 'string',
                    'minLength' => 1,
                ],
            ],
            self::record_schema(),
            [MeprMembersService::class, 'get'],
            self::read_meta()
        );

        $definition['input_schema']['oneOf'] = [
            ['required' => ['id']],
            ['required' => ['login']],
            ['required' => ['email']],
        ];
        $definition['meta']['lookup_fields'] = ['id', 'login', 'email'];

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
            'Creates a member, which is a user only. Granting access is transactions-create.',
            'write',
            [
                'user_login' => [
                    'type'      => 'string',
                    'minLength' => 1,
                    'maxLength' => 60,
                ],
                'user_email' => self::email_schema(),
                'password'   => [
                    'type'        => 'string',
                    'format'      => 'password',
                    'sensitive'   => true,
                    'minLength'   => 1,
                    'maxLength'   => MeprUser::MAX_PASSWORD_LENGTH,
                    'description' => 'Without a password the account gets a generated one that is never returned.',
                ],
                'notify'     => [
                    'type'        => 'boolean',
                    'default'     => true,
                    'description' => 'Email the new member a link to set a password. Must be true without a password.',
                ],
            ],
            self::record_schema(),
            [MeprMembersService::class, 'create'],
            self::write_meta(false, false, [])
        );

        $definition['input_schema']['required'] = ['user_login', 'user_email'];
        $definition['preview_callback']         = [MeprMembersService::class, 'preview_create'];

        return $definition;
    }

    /**
     * Builds the update definition.
     *
     * The callbacks receive the acting user id so the service can apply the target rank rules.
     *
     * @return array<string, mixed>
     */
    private static function update_definition(): array
    {
        $definition = self::definition(
            'update',
            'Updates a member. Only the keys you provide change.',
            'write',
            [
                'id'            => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
                'user_email'    => self::email_schema(),
                'first_name'    => ['type' => 'string'],
                'last_name'     => ['type' => 'string'],
                'display_name'  => [
                    'type'      => 'string',
                    'minLength' => 1,
                    'maxLength' => 250,
                ],
                'custom_fields' => [
                    'type'                 => 'object',
                    'format'               => 'json',
                    'additionalProperties' => [
                        'type'   => ['string', 'array'],
                        'format' => 'custom-field',
                        'items'  => ['type' => 'string'],
                    ],
                    'description'          => 'Registered custom field values by key. List fields take a list. '
                        . 'Keys that match a Class N name or start with _mepr_ are ignored, as they are on read.',
                ],
            ],
            self::record_schema(),
            [MeprMembersService::class, 'update'],
            self::write_meta(false, true, ['positional' => ['id']], ['id'])
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['execute_callback']         = static function (array $input, array $context): array {
            return MeprMembersService::update($input, (int) $context['user_id']);
        };
        $definition['preview_callback']         = static function (array $input, array $context): array {
            return MeprMembersService::preview_update($input, (int) $context['user_id']);
        };

        return $definition;
    }

    /**
     * Builds the delete definition.
     *
     * The callbacks receive the acting user id so the service can apply the target rank rules.
     *
     * @return array<string, mixed>
     */
    private static function delete_definition(): array
    {
        $definition = self::definition(
            'delete',
            'Deletes a member. Choose reassign or delete_content for the posts and links the member owns. '
                . 'A member with an active gateway subscription is refused.',
            'write',
            [
                'id'             => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
                'reassign'       => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'The id of the user that takes over the posts and links of the deleted member.',
                ],
                'delete_content' => [
                    'type'        => 'boolean',
                    'description' => 'Delete the posts and links of the member instead of reassigning them.',
                ],
            ],
            [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['id', 'login', 'deleted', 'reassigned_to'],
                'properties'           => [
                    'id'            => ['type' => 'integer'],
                    'login'         => ['type' => 'string'],
                    'deleted'       => ['type' => 'boolean'],
                    'reassigned_to' => ['type' => ['integer', 'null']],
                ],
            ],
            [MeprMembersService::class, 'delete'],
            self::write_meta(
                true,
                true,
                [
                    'positional'      => ['id'],
                    'confirm_message' => 'Delete this member?',
                    'default_fields'  => ['id', 'login', 'deleted', 'reassigned_to'],
                ],
                ['id']
            )
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['execute_callback']         = static function (array $input, array $context): array {
            return MeprMembersService::delete($input, (int) $context['user_id']);
        };
        $definition['preview_callback']         = static function (array $input, array $context): array {
            return MeprMembersService::preview_delete($input, (int) $context['user_id']);
        };

        return $definition;
    }

    /**
     * Builds the schema of a user email input, limited to the length of its users table column.
     *
     * @return array<string, mixed>
     */
    private static function email_schema(): array
    {
        return [
            'type'      => 'string',
            'format'    => 'email',
            'minLength' => 1,
            'maxLength' => 100,
        ];
    }

    /**
     * Builds the meta of a readonly operation.
     *
     * @return array<string, mixed>
     */
    private static function read_meta(): array
    {
        return [
            'annotations' => [
                'readonly'    => true,
                'destructive' => false,
                'idempotent'  => true,
            ],
            'cli'         => ['default_fields' => self::READ_FIELDS],
        ];
    }

    /**
     * Builds the meta of a write operation.
     *
     * Only a write on an existing member names `lookup_fields`, since a create has no input that identifies a record.
     *
     * @param boolean              $destructive Whether the action is on the destructive list.
     * @param boolean              $idempotent  Whether repeating it yields the same state.
     * @param array<string, mixed> $cli         The `meta.cli` keys.
     * @param array<int, string>   $lookup      The input properties that identify the member, empty for none.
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
     * Builds a definition shared by every member operation.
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
            'name'             => 'memberpress/members-' . $action,
            'label'            => ucfirst($action) . ' member' . ('list' === $action ? 's' : ''),
            'description'      => $description,
            'category'         => 'members',
            'resource'         => 'member',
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
     * Builds the output schema of one member.
     *
     * `custom_fields` is an open object keyed by registered custom field keys.
     *
     * @return array<string, mixed>
     */
    public static function record_schema(): array
    {
        $properties = [
            'id'                    => ['type' => 'integer'],
            'login'                 => ['type' => 'string'],
            'email'                 => ['type' => 'string'],
            'first_name'            => ['type' => 'string'],
            'last_name'             => ['type' => 'string'],
            'display_name'          => ['type' => 'string'],
            'registered_at'         => ['type' => ['string', 'null']],
            'active_membership_ids' => [
                'type'  => 'array',
                'items' => ['type' => 'integer'],
            ],
            'status'                => [
                'type' => 'string',
                'enum' => ['active', 'expired', 'none'],
            ],
            'custom_fields'         => [
                'type'                 => 'object',
                'additionalProperties' => [
                    'type'  => ['string', 'array'],
                    'items' => ['type' => 'string'],
                ],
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
