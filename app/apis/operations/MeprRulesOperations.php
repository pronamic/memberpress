<?php

defined('ABSPATH') || exit;

/**
 * API operations for content protection rules: list, get, create, update and delete.
 *
 * The callbacks hand the prepared input to MeprRulesService, which holds the
 * rules. Core operations use the default surfaces, `cli` and `admin`.
 */
class MeprRulesOperations implements MeprApiOperationsInterface
{
    private const READ_FIELDS   = ['id', 'title', 'status', 'rule_type', 'rule_content'];
    private const DELETE_FIELDS = ['id', 'title', 'deleted', 'trashed'];

    /**
     * Gets the rule operation definitions.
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
        return self::definition('memberpress/rules-list', 'list', 'Lists rules, by rule type or membership.', [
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
                'enum'    => ['id', 'title'],
                'default' => 'id',
            ],
            'order'         => [
                'type'    => 'string',
                'enum'    => ['asc', 'desc'],
                'default' => 'asc',
            ],
            'rule_type'     => ['type' => 'string'],
            'membership_id' => [
                'type'    => 'integer',
                'minimum' => 1,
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
        ], [MeprRulesService::class, 'list'], self::read_meta(), 'read');
    }

    /**
     * Builds the get definition.
     *
     * @return array<string, mixed>
     */
    private static function get_definition(): array
    {
        $definition = self::definition(
            'memberpress/rules-get',
            'get',
            'Gets a rule by id.',
            [
                'id' => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
            self::record_schema(),
            [MeprRulesService::class, 'get'],
            self::read_meta(['positional' => ['id']]),
            'read'
        );

        $definition['input_schema']['required'] = ['id'];

        return $definition;
    }

    /**
     * Builds the create definition.
     *
     * @return array<string, mixed>
     */
    private static function create_definition(): array
    {
        $properties = [
            'title' => [
                'type'      => 'string',
                'minLength' => 1,
            ],
        ] + self::writable_properties();

        $definition = self::definition(
            'memberpress/rules-create',
            'create',
            'Creates a rule. The rule type is required, so a rule never protects all content by default. A rule '
            . 'whose type needs content is saved as a draft while the content is empty, and asking for it to be '
            . 'published is refused. A custom rule protects the addresses that start with its content, or match it '
            . 'when it is a regular expression.',
            $properties,
            self::record_schema(),
            [MeprRulesService::class, 'create'],
            self::write_meta(false, false, []),
            'write'
        );

        $definition['input_schema']['required'] = ['title', 'rule_type'];
        $definition['preview_callback']         = [MeprRulesService::class, 'preview_create'];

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
                'type'      => 'string',
                'minLength' => 1,
            ],
        ] + self::writable_properties();

        $definition = self::definition(
            'memberpress/rules-update',
            'update',
            'Updates a rule. Only the keys you provide change. Giving a list of memberships, members, roles or '
            . 'capabilities replaces that kind of access condition and leaves the other kinds alone. A rule whose '
            . 'type needs content is saved as a draft when its content ends up empty.',
            $properties,
            self::record_schema(),
            [MeprRulesService::class, 'update'],
            self::write_meta(false, true, ['positional' => ['id']]),
            'write'
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprRulesService::class, 'preview_update'];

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
            'memberpress/rules-delete',
            'delete',
            'Moves a rule to the trash, or deletes it permanently with force. The content it protected is open '
            . 'again once the rule is gone.',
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
                    'id'              => ['type' => 'integer'],
                    'title'           => ['type' => 'string'],
                    'deleted'         => ['type' => 'boolean'],
                    'trashed'         => ['type' => 'boolean'],
                    'matched_content' => self::matched_content_schema(),
                ],
            ],
            [MeprRulesService::class, 'delete'],
            self::write_meta(true, true, [
                'positional'      => ['id'],
                'confirm_message' => 'Delete this rule?',
                'default_fields'  => self::DELETE_FIELDS,
            ]),
            'write'
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprRulesService::class, 'preview_delete'];

        return $definition;
    }

    /**
     * Builds a definition shared by every rule operation.
     *
     * @param string               $name        The operation name.
     * @param string               $action      The action.
     * @param string               $description The description.
     * @param array<string, mixed> $input       Input properties.
     * @param array<string, mixed> $output      The output schema.
     * @param callable             $callback    The execute callback.
     * @param array<string, mixed> $meta        The meta.
     * @param string               $permission  The permission, `read` or `write`.
     *
     * @return array<string, mixed>
     */
    private static function definition(
        string $name,
        string $action,
        string $description,
        array $input,
        array $output,
        callable $callback,
        array $meta,
        string $permission
    ): array {
        return [
            'name'             => $name,
            'label'            => ucfirst($action) . ' rule' . ('list' === $action ? 's' : ''),
            'description'      => $description,
            'category'         => 'rules',
            'resource'         => 'rule',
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
     * Builds the meta of a readonly operation.
     *
     * @param array<string, mixed> $cli The `meta.cli` keys.
     *
     * @return array<string, mixed>
     */
    private static function read_meta(array $cli = []): array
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
     * Builds the schema of the covered content count a dry run reports.
     *
     * @return array<string, mixed>
     */
    private static function matched_content_schema(): array
    {
        return [
            'type'        => ['integer', 'null'],
            'description' => 'Only in a dry run: how many published or scheduled posts the rule covers, or null when '
                . 'the rule type has no countable content.',
        ];
    }

    /**
     * Builds the input properties a create and an update share.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function writable_properties(): array
    {
        $model = new MeprRule(MeprRulesService::NO_POST);
        $date  = [
            'type'        => 'string',
            'pattern'     => '^(\d{4}-\d{2}-\d{2})?$',
            'description' => 'Y-m-d. Needed when the base is fixed.',
        ];

        $properties = [
            'rule_type'               => [
                'type'        => 'string',
                'description' => 'The rule type, for example all, all_posts, single_page, parent_page, category, '
                    . 'tag, partial or custom.',
            ],
            'rule_content'            => [
                'type'        => 'string',
                'description' => 'What the type protects: a post id, a term id, slug or exact name, an address, '
                    . 'or for the all types a comma separated list of post ids to leave out. '
                    . 'A partial rule has no content.',
            ],
            'is_rule_content_regex'   => [
                'type'        => 'boolean',
                'description' => 'Match a custom rule address as a regular expression.',
            ],
            'status'                  => [
                'type' => 'string',
                'enum' => MeprRulesService::STATUS_WRITABLE,
            ],
            'authorized_memberships'  => self::list_property(
                'Ids of the memberships whose active members get access.',
                [
                    'type'    => 'integer',
                    'minimum' => 1,
                ]
            ),
            'authorized_members'      => self::list_property(
                'Logins of the members who get access.',
                [
                    'type'      => 'string',
                    'minLength' => 1,
                ]
            ),
            'authorized_roles'        => self::list_property(
                'Slugs of the roles that get access.',
                [
                    'type'      => 'string',
                    'minLength' => 1,
                ]
            ),
            'authorized_capabilities' => self::list_property(
                'Capabilities that give access.',
                [
                    'type'      => 'string',
                    'minLength' => 1,
                ]
            ),
            'drip_enabled'            => ['type' => 'boolean'],
            'drip_amount'             => [
                'type'    => 'integer',
                'minimum' => 0,
            ],
            'drip_unit'               => [
                'type' => 'string',
                'enum' => $model->drip_expire_units,
            ],
            'drip_after'              => [
                'type'        => 'string',
                'description' => 'registers, fixed, rule-products or the id of a membership.',
            ],
            'drip_after_fixed'        => $date,
            'expires_enabled'         => ['type' => 'boolean'],
            'expires_amount'          => [
                'type'    => 'integer',
                'minimum' => 0,
            ],
            'expires_unit'            => [
                'type' => 'string',
                'enum' => $model->drip_expire_units,
            ],
            'expires_after'           => [
                'type'        => 'string',
                'description' => 'registers, fixed, rule-products or the id of a membership.',
            ],
            'expires_after_fixed'     => $date,
            'unauth_excerpt_type'     => [
                'type' => 'string',
                'enum' => $model->unauth_excerpt_types,
            ],
            'unauth_excerpt_size'     => [
                'type'    => 'integer',
                'minimum' => 0,
            ],
            'unauth_message_type'     => [
                'type' => 'string',
                'enum' => $model->unauth_message_types,
            ],
            'unauth_message'          => [
                'type'   => 'string',
                'format' => 'html',
            ],
            'unauth_login'            => [
                'type' => 'string',
                'enum' => $model->unauth_login_types,
            ],
        ];

        if (!MeprFeatures::class_usable('MeprRuleDripExpirationCtrl')) {
            $properties = array_filter(
                $properties,
                static fn(string $key): bool => 0 !== strpos($key, 'drip_') && 0 !== strpos($key, 'expires_'),
                ARRAY_FILTER_USE_KEY
            );
        }

        if (!MeprFeatures::class_usable('MeprCustomUriCtrl')) {
            unset($properties['is_rule_content_regex']);
        }

        return $properties;
    }

    /**
     * Builds the input property of an access condition list.
     *
     * @param string               $description What the list grants.
     * @param array<string, mixed> $items       The schema of one item.
     *
     * @return array<string, mixed>
     */
    private static function list_property(string $description, array $items): array
    {
        return [
            'type'        => 'array',
            'format'      => 'json',
            'items'       => $items,
            'description' => $description . ' Replaces the stored list.',
        ];
    }

    /**
     * Builds the output schema of one rule.
     *
     * @return array<string, mixed>
     */
    private static function record_schema(): array
    {
        $strings = ['type' => 'string'];
        $flag    = ['type' => 'boolean'];
        $integer = ['type' => 'integer'];
        $list    = static function (array $items): array {
            return [
                'type'  => 'array',
                'items' => $items,
            ];
        };

        $properties = [
            'id'                      => $integer,
            'title'                   => $strings,
            'status'                  => $strings,
            'rule_type'               => $strings,
            'rule_content'            => $strings,
            'is_rule_content_regex'   => $flag,
            'authorized_memberships'  => $list($integer),
            'authorized_members'      => $list($strings),
            'authorized_roles'        => $list($strings),
            'authorized_capabilities' => $list($strings),
            'authorized_login_state'  => $list($strings),
            'other_conditions'        => $list([
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['type', 'condition'],
                'properties'           => [
                    'type'      => $strings,
                    'condition' => $strings,
                ],
            ]),
            'drip_enabled'            => $flag,
            'drip_amount'             => $integer,
            'drip_unit'               => $strings,
            'drip_after'              => $strings,
            'drip_after_fixed'        => $strings,
            'expires_enabled'         => $flag,
            'expires_amount'          => $integer,
            'expires_unit'            => $strings,
            'expires_after'           => $strings,
            'expires_after_fixed'     => $strings,
            'unauth_excerpt_type'     => $strings,
            'unauth_excerpt_size'     => $integer,
            'unauth_message_type'     => $strings,
            'unauth_message'          => $strings,
            'unauth_login'            => $strings,
        ];

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => array_keys($properties),
            'properties'           => $properties + ['matched_content' => self::matched_content_schema()],
        ];
    }
}
