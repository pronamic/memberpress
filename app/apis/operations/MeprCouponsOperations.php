<?php

defined('ABSPATH') || exit;

/**
 * API operations for coupons: list, get, create, update and delete.
 *
 * The callbacks hand the prepared input to MeprCouponsService, which holds the
 * rules. Core operations use the default surfaces, `cli` and `admin`.
 */
class MeprCouponsOperations implements MeprApiOperationsInterface
{
    private const DISCOUNT_TYPES = ['percent', 'dollar'];
    private const DISCOUNT_MODES = ['standard', 'first-payment', 'trial-override'];
    private const READ_FIELDS    = ['id', 'code', 'status', 'discount_type', 'discount_amount'];
    private const DELETE_FIELDS  = ['id', 'code', 'deleted', 'trashed'];

    /**
     * Gets the coupon operation definitions.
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
        return self::definition('memberpress/coupons-list', 'list', 'Lists coupons.', [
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
                'enum'    => ['id', 'code'],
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
                'description' => 'Only coupons with this status. Trashed coupons are listed only when asked for. '
                    . 'The pending, future and private statuses match coupons saved with them from the WordPress '
                    . 'editor, while this API writes only publish and draft.',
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
        ], [MeprCouponsService::class, 'list'], self::read_meta(), 'read');
    }

    /**
     * Builds the get definition.
     *
     * @return array<string, mixed>
     */
    private static function get_definition(): array
    {
        $definition = self::definition(
            'memberpress/coupons-get',
            'get',
            'Gets a coupon by id or code.',
            [
                'id'   => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
                'code' => ['type' => 'string'],
            ],
            self::record_schema(),
            [MeprCouponsService::class, 'get'],
            self::read_meta(['lookup_fields' => ['id', 'code']]),
            'read'
        );

        $definition['input_schema']['oneOf'] = [
            ['required' => ['id']],
            ['required' => ['code']],
        ];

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
            'code' => [
                'type'        => 'string',
                'description' => 'The coupon code. Spaces become dashes and other symbols are removed.',
            ],
        ] + self::writable_properties();

        $definition = self::definition(
            'memberpress/coupons-create',
            'create',
            'Creates a coupon. Without products it is saved as a draft unless status is publish, which is refused.',
            $properties,
            self::record_schema(),
            [MeprCouponsService::class, 'create'],
            self::write_meta(false, false, []),
            'write'
        );

        $definition['input_schema']['required'] = ['code'];
        $definition['preview_callback']         = [MeprCouponsService::class, 'preview_create'];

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
            'id'   => [
                'type'    => 'integer',
                'minimum' => 1,
            ],
            'code' => [
                'type'        => 'string',
                'description' => 'A new code for the coupon.',
            ],
        ] + self::writable_properties();

        $definition = self::definition(
            'memberpress/coupons-update',
            'update',
            'Updates a coupon. Only the keys you provide change. Giving any general discount key re-applies the '
            . 'discount rules to all general discount settings, and giving is_membership_specific resets the '
            . 'settings of the other mode. Giving only a timezone keeps the stored date and time of that schedule '
            . 'and reads them in the new timezone, as the admin form does, so the moment it points to changes.',
            $properties,
            self::record_schema(),
            [MeprCouponsService::class, 'update'],
            self::write_meta(false, true, ['positional' => ['id']]),
            'write'
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprCouponsService::class, 'preview_update'];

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
            'memberpress/coupons-delete',
            'delete',
            'Moves a coupon to the trash, or deletes it permanently with force.',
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
                'required'             => ['id', 'code', 'deleted', 'trashed'],
                'properties'           => [
                    'id'      => ['type' => 'integer'],
                    'code'    => ['type' => 'string'],
                    'deleted' => ['type' => 'boolean'],
                    'trashed' => ['type' => 'boolean'],
                ],
            ],
            [MeprCouponsService::class, 'delete'],
            self::write_meta(true, true, [
                'positional'      => ['id'],
                'confirm_message' => 'Delete this coupon?',
                'default_fields'  => self::DELETE_FIELDS,
            ]),
            'write'
        );

        $definition['input_schema']['required'] = ['id'];
        $definition['preview_callback']         = [MeprCouponsService::class, 'preview_delete'];

        return $definition;
    }

    /**
     * Builds a definition shared by every coupon operation.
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
            'label'            => ucfirst($action) . ' coupon' . ('list' === $action ? 's' : ''),
            'description'      => $description,
            'category'         => 'coupons',
            'resource'         => 'coupon',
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
     * @param array<string, mixed> $extra Extra meta keys.
     *
     * @return array<string, mixed>
     */
    private static function read_meta(array $extra = []): array
    {
        return $extra + [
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
     * Builds the discount settings properties, shared by a coupon and each membership.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function discount_properties(): array
    {
        return [
            'discount_mode'                 => [
                'type' => 'string',
                'enum' => self::DISCOUNT_MODES,
            ],
            'discount_type'                 => [
                'type' => 'string',
                'enum' => self::DISCOUNT_TYPES,
            ],
            'discount_amount'               => [
                'type'    => ['string', 'number'],
                'minimum' => 0,
            ],
            'first_payment_discount_type'   => [
                'type' => 'string',
                'enum' => self::DISCOUNT_TYPES,
            ],
            'first_payment_discount_amount' => [
                'type'    => ['string', 'number'],
                'minimum' => 0,
            ],
            'trial_days'                    => [
                'type'    => 'integer',
                'minimum' => 0,
            ],
            'trial_amount'                  => [
                'type'    => ['string', 'number'],
                'minimum' => 0,
            ],
        ];
    }

    /**
     * Builds the input properties a create and an update share.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function writable_properties(): array
    {
        $date = [
            'type'        => ['string', 'null'],
            'pattern'     => '^(\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2})?)?$',
            'description' => 'Y-m-d or Y-m-d H:i. Null or an empty string turns the schedule off.',
        ];

        $zone = [
            'type'        => 'string',
            'description' => 'A timezone name such as America/New_York, or an offset from UTC-12 to UTC+14 such as '
                . 'UTC+5.5. Empty means UTC.',
        ];

        return self::discount_properties() + [
            'status'                         => [
                'type' => 'string',
                'enum' => MeprCouponsService::STATUS_WRITABLE,
            ],
            'valid_products'                 => [
                'type'   => 'array',
                'format' => 'json',
                'items'  => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
            'is_membership_specific'         => ['type' => 'boolean'],
            'membership_specific'            => [
                'type'                 => 'object',
                'format'               => 'json',
                'additionalProperties' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => self::discount_properties(),
                ],
                'description'          => 'Discount settings by membership id.',
            ],
            'usage_amount'                   => [
                'type'    => 'integer',
                'minimum' => 0,
            ],
            'usage_per_user_count'           => [
                'type'    => 'integer',
                'minimum' => 0,
            ],
            'usage_per_user_count_timeframe' => ['type' => 'string'],
            'limit_usage_to_x_items'         => [
                'type'    => 'integer',
                'minimum' => 0,
            ],
            'multi_item_discount_order'      => [
                'type' => 'string',
                'enum' => ['lowest', 'highest'],
            ],
            'starts_on'                      => $date,
            'starts_on_timezone'             => $zone,
            'expires_on'                     => $date,
            'expires_on_timezone'            => $zone,
            'use_on_upgrades_downgrades'     => ['type' => 'string'],
            'use_on_ud_if_already_used'      => ['type' => 'boolean'],
            'use_if_other_coupon_used'       => ['type' => 'string'],
            'use_if_specific_coupons'        => [
                'type'   => 'array',
                'format' => 'json',
                'items'  => [
                    'type'    => 'integer',
                    'minimum' => 1,
                ],
            ],
        ];
    }

    /**
     * Builds the output schema of one coupon.
     *
     * @return array<string, mixed>
     */
    private static function record_schema(): array
    {
        $discount   = array_merge(
            self::discount_properties(),
            array_fill_keys(array_keys(MeprCouponsService::MONEY_KEYS), ['type' => 'string'])
        );
        $settings   = [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => array_keys($discount),
            'properties'           => $discount,
        ];
        $properties = $discount + [
            'id'                             => ['type' => 'integer'],
            'code'                           => ['type' => 'string'],
            'status'                         => ['type' => 'string'],
            'is_membership_specific'         => ['type' => 'boolean'],
            'membership_specific'            => [
                'type'                 => 'object',
                'additionalProperties' => $settings,
            ],
            'valid_products'                 => [
                'type'  => 'array',
                'items' => ['type' => 'integer'],
            ],
            'usage_amount'                   => ['type' => 'integer'],
            'usage_count'                    => ['type' => 'integer'],
            'usage_per_user_count'           => ['type' => 'integer'],
            'usage_per_user_count_timeframe' => ['type' => 'string'],
            'limit_usage_to_x_items'         => ['type' => 'integer'],
            'multi_item_discount_order'      => ['type' => 'string'],
            'starts_on'                      => ['type' => ['string', 'null']],
            'starts_on_timezone'             => ['type' => 'string'],
            'expires_on'                     => ['type' => ['string', 'null']],
            'expires_on_timezone'            => ['type' => 'string'],
            'use_on_upgrades_downgrades'     => ['type' => 'string'],
            'use_on_ud_if_already_used'      => ['type' => 'boolean'],
            'use_if_other_coupon_used'       => ['type' => 'string'],
            'use_if_specific_coupons'        => [
                'type'  => 'array',
                'items' => ['type' => 'integer'],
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
