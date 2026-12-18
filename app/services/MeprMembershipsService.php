<?php

defined('ABSPATH') || exit;

/**
 * Business rules of the membership operations.
 *
 * Reads MeprProduct records of the membership type through a fixed field
 * subset. The subset mirrors the terms, expiration, thank you page, tax and
 * pricing page text controls that MeprProductsCtrl::save_postdata stores from
 * the admin form, plus the per currency prices kept beside them. Every field
 * outside it (emails, payment methods, profile fields, login URLs, templates
 * and rules) keeps its model default when a membership is created and is left
 * untouched when one is updated.
 *
 * Writes reproduce the stored fields of the admin save
 * (MeprProductsCtrl::save_postdata) from an input array, without reading
 * $_POST or a nonce. Updates change only the provided keys. Values the admin
 * form would silently clamp are refused with `invalid_input` when they are
 * given explicitly, and the remaining derived rules (lifetime and free
 * memberships, renewal, address fields) run through the same normalization.
 * The admin save hooks fire after a write. On an update, any post meta the
 * hooks change outside the provided keys is put back, so a listener cannot
 * reset a setting the update did not send.
 */
class MeprMembershipsService
{
    public const STATUS_WRITABLE = ['publish', 'draft'];

    private const READ_ONLY_FIELDS = ['currency_prices'];

    /**
     * The v1 field subset: output key to its JSON type and MeprProduct property.
     *
     * Types are `string`, `money`, `integer`, `boolean` and `array`. A `money`
     * field is read as a string in the site currency and written as a decimal
     * string or a number. An entry without a property is built by a dedicated
     * reader, and an entry with a `schema` key publishes that schema in place
     * of its bare type.
     */
    public const FIELDS = [
        'price'                      => [
            'type'     => 'money',
            'property' => 'price',
        ],
        'currency_prices'            => [
            'type'     => 'array',
            'property' => null,
            'schema'   => [
                'type'  => 'array',
                'items' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'required'             => [
                        'currency',
                        'price',
                        'price_source',
                        'trial_amount',
                        'trial_amount_source',
                    ],
                    'properties'           => [
                        'currency'            => ['type' => 'string'],
                        'price'               => ['type' => ['string', 'null']],
                        'price_source'        => [
                            'type' => 'string',
                            'enum' => ['manual', 'auto'],
                        ],
                        'trial_amount'        => ['type' => ['string', 'null']],
                        'trial_amount_source' => [
                            'type' => 'string',
                            'enum' => ['manual', 'auto'],
                        ],
                    ],
                ],
            ],
        ],
        'period'                     => [
            'type'     => 'integer',
            'property' => 'period',
        ],
        'period_type'                => [
            'type'     => 'string',
            'property' => 'period_type',
        ],
        'limit_cycles'               => [
            'type'     => 'boolean',
            'property' => 'limit_cycles',
        ],
        'limit_cycles_num'           => [
            'type'     => 'integer',
            'property' => 'limit_cycles_num',
        ],
        'limit_cycles_action'        => [
            'type'     => 'string',
            'property' => 'limit_cycles_action',
        ],
        'limit_cycles_expires_after' => [
            'type'     => 'integer',
            'property' => 'limit_cycles_expires_after',
        ],
        'limit_cycles_expires_type'  => [
            'type'     => 'string',
            'property' => 'limit_cycles_expires_type',
        ],
        'trial'                      => [
            'type'     => 'boolean',
            'property' => 'trial',
        ],
        'trial_days'                 => [
            'type'     => 'integer',
            'property' => 'trial_days',
        ],
        'trial_amount'               => [
            'type'     => 'money',
            'property' => 'trial_amount',
        ],
        'trial_once'                 => [
            'type'     => 'boolean',
            'property' => 'trial_once',
        ],
        'signup_button_text'         => [
            'type'     => 'string',
            'property' => 'signup_button_text',
        ],
        'plan_code'                  => [
            'type'     => 'string',
            'property' => 'plan_code',
        ],
        'group_id'                   => [
            'type'     => 'integer',
            'property' => 'group_id',
        ],
        'expire_type'                => [
            'type'     => 'string',
            'property' => 'expire_type',
        ],
        'expire_after'               => [
            'type'     => 'integer',
            'property' => 'expire_after',
        ],
        'expire_unit'                => [
            'type'     => 'string',
            'property' => 'expire_unit',
        ],
        'expire_fixed'               => [
            'type'     => 'string',
            'property' => 'expire_fixed',
        ],
        'allow_renewal'              => [
            'type'     => 'boolean',
            'property' => 'allow_renewal',
        ],
        'access_url'                 => [
            'type'     => 'string',
            'property' => 'access_url',
        ],
        'simultaneous_subscriptions' => [
            'type'     => 'boolean',
            'property' => 'simultaneous_subscriptions',
        ],
        'thank_you_page_enabled'     => [
            'type'     => 'boolean',
            'property' => 'thank_you_page_enabled',
        ],
        'thank_you_page_type'        => [
            'type'     => 'string',
            'property' => 'thank_you_page_type',
        ],
        'thank_you_page_id'          => [
            'type'     => 'integer',
            'property' => 'thank_you_page_id',
        ],
        'thank_you_message'          => [
            'type'     => 'string',
            'property' => 'thank_you_message',
        ],
        'tax_exempt'                 => [
            'type'     => 'boolean',
            'property' => 'tax_exempt',
        ],
        'tax_class'                  => [
            'type'     => 'string',
            'property' => 'tax_class',
        ],
        'disable_address_fields'     => [
            'type'     => 'boolean',
            'property' => 'disable_address_fields',
        ],
        'pricing_title'              => [
            'type'     => 'string',
            'property' => 'pricing_title',
        ],
        'pricing_display'            => [
            'type'     => 'string',
            'property' => 'pricing_display',
        ],
        'pricing_heading_txt'        => [
            'type'     => 'string',
            'property' => 'pricing_heading_txt',
        ],
        'pricing_footer_txt'         => [
            'type'     => 'string',
            'property' => 'pricing_footer_txt',
        ],
        'pricing_button_txt'         => [
            'type'     => 'string',
            'property' => 'pricing_button_txt',
        ],
        'pricing_badge_txt'          => [
            'type'     => 'string',
            'property' => 'pricing_badge_txt',
        ],
        'pricing_button_position'    => [
            'type'     => 'string',
            'property' => 'pricing_button_position',
        ],
    ];

    /**
     * Lists memberships.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     */
    public static function list(array $input): array
    {
        $meta_query = [self::type_clause()];

        if (isset($input['group_id'])) {
            $group_clause = [
                'key'   => MeprProduct::$group_id_str,
                'value' => (int) $input['group_id'],
                'type'  => 'NUMERIC',
            ];
            $meta_query[] = 0 === (int) $input['group_id'] ? self::with_missing_meta($group_clause) : $group_clause;
        }

        if (isset($input['period_type'])) {
            $period_clause = [
                'key'   => MeprProduct::$period_type_str,
                'value' => (string) $input['period_type'],
            ];
            $meta_query[]  = 'lifetime' === $input['period_type']
                ? self::with_missing_meta($period_clause)
                : $period_clause;
        }

        $args = [
            'post_type'      => MeprProduct::$cpt,
            'post_status'    => $input['status'] ?? 'publish',
            'posts_per_page' => (int) $input['per_page'],
            'paged'          => (int) $input['page'],
            'orderby'        => 'title' === ($input['orderby'] ?? 'id') ? 'title ID' : 'ID',
            'order'          => 'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC',
            'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded by pagination.
        ];

        if (isset($input['search']) && '' !== $input['search']) {
            $args['s'] = (string) $input['search'];
        }

        $query      = new WP_Query($args);
        $currencies = self::extra_currencies();
        $items      = [];

        foreach ($query->posts as $post) {
            $items[] = self::record(new MeprProduct((int) $post->ID), $currencies);
        }

        return [
            'items'    => $items,
            'total'    => MeprApiSchema::list_total($query),
            'page'     => (int) $input['page'],
            'per_page' => (int) $input['per_page'],
        ];
    }

    /**
     * Gets one membership by id.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The membership record.
     *
     * @throws MeprApiException With `not_found` when the id is not a membership.
     */
    public static function get(array $input): array
    {
        return self::record(self::load((int) $input['id']));
    }

    /**
     * Creates a membership.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The membership record.
     */
    public static function create(array $input): array
    {
        $product = new MeprProduct();

        $values = self::plan($product, $input, true);
        self::build($product, $values);

        return self::persist($product, true, $values);
    }

    /**
     * Updates a membership, changing only the provided keys.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The membership record.
     */
    public static function update(array $input): array
    {
        $product = self::load((int) $input['id']);

        $values = self::plan($product, $input, false);
        self::build($product, $values);

        return self::persist($product, false, $values);
    }

    /**
     * Trashes a membership, or deletes it permanently with `force`.
     *
     * A membership with an active subscription or an unexpired payment is
     * refused, because deleting it would orphan the member records.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The outcome.
     *
     * @throws MeprApiException With `conflict` when the membership is trashed, in use, or `internal_error` on failure.
     */
    public static function delete(array $input): array
    {
        $product = self::load((int) $input['id']);
        $force   = !empty($input['force']);
        $id      = (int) $product->ID;
        $title   = (string) $product->post_title;

        self::guard_delete($product, $force);

        try {
            $done = $force ? self::destroy($product) : wp_trash_post($id);
        } catch (MeprCreateException $e) {
            $done = false;
        } finally {
            // The cached membership list must not hold the removed one. Dropping it cannot fail the way a refresh can.
            delete_transient('mepr_all_models_for_class_meprproduct');
        }

        if (!$done || is_wp_error($done)) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The membership could not be deleted.', [
                'committed' => null,
                'subject'   => $id,
            ]);
        }

        return [
            'id'      => $id,
            'title'   => $title,
            'deleted' => $force,
            'trashed' => !$force,
        ];
    }

    /**
     * Deletes a membership permanently.
     *
     * The record cleanup on `before_delete_post` reads the global `$post_type`,
     * which only an admin screen sets, so it is set for the length of the delete.
     *
     * @param MeprProduct $product The membership.
     *
     * @return mixed The result of the delete.
     *
     * @throws MeprCreateException When the membership cannot be deleted.
     */
    private static function destroy(MeprProduct $product)
    {
        global $post_type;

        $previous = $post_type;
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $post_type = MeprProduct::$cpt;

        try {
            return $product->destroy();
        } finally {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            $post_type = $previous;
        }
    }

    /**
     * Applies the cart rule the save hooks enforce to a planned membership: without a registration page a thank you page becomes a message.
     *
     * @param MeprProduct $product  The planned membership.
     * @param boolean     $creating Whether the membership is new.
     *
     * @return void
     */
    private static function apply_cart_thank_you(MeprProduct $product, bool $creating): void
    {
        if (
            MeprOptions::cart_enabled()
            && 'page' === $product->thank_you_page_type
            && ($creating || !$product->get_enable_registration_page())
        ) {
            $product->thank_you_page_type = 'message';
        }
    }

    /**
     * Previews a create.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     */
    public static function preview_create(array $input): array
    {
        $product = new MeprProduct();

        self::build($product, self::plan($product, $input, true));
        self::apply_cart_thank_you($product, true);

        $changes = [];
        foreach (self::snapshot($product) as $field => $new) {
            $changes[] = [
                'field' => $field,
                'old'   => null,
                'new'   => self::stringify($new),
            ];
        }

        return [
            'dry_run'      => true,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'valid_input',
                    'passed' => true,
                ],
            ],
        ];
    }

    /**
     * Previews an update.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     */
    public static function preview_update(array $input): array
    {
        $current = self::load((int) $input['id']);
        $product = self::load((int) $input['id']);
        $before  = self::snapshot($current);

        self::build($product, self::plan($product, $input, false));

        if (array_key_exists('thank_you_page_type', $input)) {
            self::apply_cart_thank_you($product, false);
        }

        $changes = [];
        foreach (self::snapshot($product) as $field => $new) {
            if ($before[$field] === $new) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'old'   => self::stringify($before[$field]),
                'new'   => self::stringify($new),
            ];
        }

        return [
            'dry_run'      => true,
            'id'           => (int) $product->ID,
            'title'        => (string) $product->post_title,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'valid_input',
                    'passed' => true,
                ],
            ],
        ];
    }

    /**
     * Previews a delete.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     */
    public static function preview_delete(array $input): array
    {
        $product = self::load((int) $input['id']);
        $force   = !empty($input['force']);

        self::guard_delete($product, $force);
        $changes = [
            [
                'field' => 'status',
                'old'   => (string) $product->post_status,
                'new'   => $force ? 'deleted' : 'trash',
            ],
        ];
        if ($force) {
            global $wpdb;
            foreach (
                [
                    'transactions'  => $wpdb->mepr_transactions,
                    'subscriptions' => $wpdb->mepr_subscriptions,
                ] as $type => $table
            ) {
                $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE product_id = %d', $table, $product->ID));
                if ($wpdb->last_error) {
                    self::fail(MeprApiException::INTERNAL_ERROR, 'The membership relationships could not be read.');
                }
                foreach ($ids as $id) {
                    $changes[] = [
                        'field' => $type . '.' . (int) $id . '.membership_id',
                        'old'   => (string) $product->ID,
                        'new'   => '0',
                    ];
                }
            }
        }

        return [
            'dry_run'      => true,
            'id'           => (int) $product->ID,
            'title'        => (string) $product->post_title,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'not_already_trashed',
                    'passed' => $force || 'trash' !== $product->post_status,
                ],
                [
                    'name'   => 'no_active_subscriptions',
                    'passed' => 0 === self::count_active_subscriptions((int) $product->ID),
                ],
                [
                    'name'   => 'no_live_transactions',
                    'passed' => 0 === self::count_live_transactions((int) $product->ID),
                ],
            ],
        ];
    }

    /**
     * Builds the output record of a membership.
     *
     * @param MeprProduct             $product    The membership.
     * @param array<int, string>|null $currencies The currency codes to list prices for, or null to resolve them.
     *
     * @return array<string, mixed>
     */
    public static function record(MeprProduct $product, ?array $currencies = null): array
    {
        $currencies = $currencies ?? self::extra_currencies();

        $record = [
            'id'     => (int) $product->ID,
            'title'  => (string) $product->post_title,
            'status' => (string) $product->post_status,
        ];

        foreach (self::FIELDS as $key => $field) {
            $record[$key] = null === $field['property']
                ? self::currency_prices((int) $product->ID, $currencies)
                : self::field_value($product, $field);
        }

        return $record;
    }

    /**
     * Reads one property backed field of a membership with its JSON type.
     *
     * @param MeprProduct          $product The membership.
     * @param array<string, mixed> $field   The FIELDS entry.
     *
     * @return integer|string|boolean An amount is a string in the site currency.
     */
    private static function field_value(MeprProduct $product, array $field)
    {
        $value = self::cast($product->{$field['property']}, $field['type']);

        return 'money' === $field['type']
            ? MeprApiSchema::format_money($value, MeprCurrencyService::get_primary_currency())
            : $value;
    }

    /**
     * Lists the currencies that get a stored price entry.
     *
     * Only the enabled currencies other than the primary one are listed, and
     * only when the cart is enabled. Resolve it once and reuse it for every row.
     *
     * @return array<int, string> The upper case currency codes.
     */
    private static function extra_currencies(): array
    {
        if (!MeprOptions::cart_enabled()) {
            return [];
        }

        $primary = strtoupper((string) MeprCurrencyService::get_primary_currency());
        $codes   = [];

        foreach (MeprCurrencyService::get_enabled_currencies() as $code) {
            $code = strtoupper((string) $code);

            if ($code !== $primary) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Reads the stored per currency prices of a membership.
     *
     * An amount is the stored numeric override as a string in the currency of its
     * entry, or null when none is stored, in which case checkout converts the
     * primary amount. The source is read on its own, so a null amount can still
     * carry `manual`, for example after an admin clears a manual override. No
     * exchange rate lookup runs while reading.
     *
     * @param integer            $id         The membership id.
     * @param array<int, string> $currencies The currency codes to list.
     *
     * @return array<int, array<string, mixed>> One entry per currency.
     */
    private static function currency_prices(int $id, array $currencies): array
    {
        $prices = [];

        foreach ($currencies as $code) {
            $price_key = MeprProduct::$price_str . '_' . $code;
            $trial_key = MeprProduct::$trial_amount_str . '_' . $code;

            $prices[] = [
                'currency'            => $code,
                'price'               => self::stored_amount($id, $price_key, $code),
                'price_source'        => self::stored_source($id, $price_key),
                'trial_amount'        => self::stored_amount($id, $trial_key, $code),
                'trial_amount_source' => self::stored_source($id, $trial_key),
            ];
        }

        return $prices;
    }

    /**
     * Reads a stored currency amount.
     *
     * @param integer $id       The membership id.
     * @param string  $key      The meta key.
     * @param string  $currency The currency of the amount.
     *
     * @return string|null The formatted amount, or null when none or a non-numeric value is stored.
     */
    private static function stored_amount(int $id, string $key, string $currency): ?string
    {
        $value = get_post_meta($id, $key, true);

        return is_numeric($value) ? MeprApiSchema::format_money((float) $value, $currency) : null;
    }

    /**
     * Reads whether a currency amount is set by hand or converted automatically.
     *
     * @param integer $id  The membership id.
     * @param string  $key The meta key of the amount.
     *
     * @return string `manual` or `auto`.
     */
    private static function stored_source(int $id, string $key): string
    {
        return 'manual' === get_post_meta($id, $key . '_source', true) ? 'manual' : 'auto';
    }

    /**
     * Includes absent metadata when filtering for a model default.
     *
     * @param array<string, mixed> $clause The explicit value clause.
     *
     * @return array<string|integer, mixed>
     */
    private static function with_missing_meta(array $clause): array
    {
        return [
            'relation' => 'OR',
            [
                'key'     => $clause['key'],
                'compare' => 'NOT EXISTS',
            ],
            $clause,
        ];
    }

    /**
     * Builds the meta clause that keeps memberships and drops other product types.
     *
     * A blank or missing type is a membership, the same rule as
     * MeprProduct::stored_type_for, which load() uses for a single product.
     *
     * @return array<string, mixed>
     */
    private static function type_clause(): array
    {
        return [
            'relation' => 'OR',
            [
                'key'     => MeprProduct::$type_str,
                'compare' => 'NOT EXISTS',
            ],
            [
                'key'     => MeprProduct::$type_str,
                'value'   => ['', MeprProduct::TYPE_MEMBERSHIP],
                'compare' => 'IN',
            ],
        ];
    }

    /**
     * Loads a membership by id.
     *
     * @param integer $id The membership id.
     *
     * @return MeprProduct
     *
     * @throws MeprApiException With `not_found` when the id is not a membership.
     */
    private static function load(int $id): MeprProduct
    {
        $post = get_post($id);

        if (
            !$post
            || MeprProduct::$cpt !== $post->post_type
            || MeprProduct::TYPE_MEMBERSHIP !== MeprProduct::stored_type_for($id)
        ) {
            self::fail(MeprApiException::NOT_FOUND, 'Membership not found.', [
                'resource' => 'membership',
                'id'       => $id,
            ]);
        }

        return new MeprProduct($id);
    }

    /**
     * Refuses a delete of a membership that is trashed or still in use.
     *
     * @param MeprProduct $product The membership.
     * @param boolean     $force   Whether the delete is permanent.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict`, reason `already_in_state`, `active_subscription` or `invalid_state`.
     */
    private static function guard_delete(MeprProduct $product, bool $force): void
    {
        $id = (int) $product->ID;

        if (!$force && !EMPTY_TRASH_DAYS) {
            self::fail(MeprApiException::CONFLICT, 'Trash is disabled. Use force to delete the membership for good.', [
                'reason'  => 'invalid_state',
                'subject' => $id,
            ]);
        }

        if (!$force && 'trash' === $product->post_status) {
            self::fail(MeprApiException::CONFLICT, 'The membership is already in the trash.', [
                'reason'  => 'already_in_state',
                'subject' => $id,
            ]);
        }

        if (self::count_active_subscriptions($id) > 0) {
            self::fail(MeprApiException::CONFLICT, 'The membership has active subscriptions.', [
                'reason'  => 'active_subscription',
                'subject' => $id,
            ]);
        }

        if (self::count_live_transactions($id) > 0) {
            self::fail(MeprApiException::CONFLICT, 'The membership has unexpired payments.', [
                'reason'  => 'invalid_state',
                'subject' => $id,
            ]);
        }
    }

    /**
     * Counts the active or suspended subscriptions of a membership.
     *
     * @param integer $id The membership id.
     *
     * @return integer
     *
     * @throws MeprApiException With `internal_error` when the count cannot be read.
     */
    private static function count_active_subscriptions(int $id): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return self::checked_count($wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->mepr_subscriptions} WHERE product_id = %d AND status IN (%s, %s)",
            $id,
            MeprSubscription::$active_str,
            MeprSubscription::$suspended_str
        )));
    }

    /**
     * Counts the completed payments of a membership that have not expired.
     *
     * A payment without an expiration date never expires.
     *
     * @param integer $id The membership id.
     *
     * @return integer
     *
     * @throws MeprApiException With `internal_error` when the count cannot be read.
     */
    private static function count_live_transactions(int $id): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return self::checked_count($wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->mepr_transactions}
              WHERE product_id = %d AND status IN (%s, %s)
                AND (expires_at IS NULL OR expires_at = %s OR expires_at > %s)",
            $id,
            MeprTransaction::$complete_str,
            MeprTransaction::$confirmed_str,
            MeprUtils::db_lifetime(),
            MeprUtils::db_now()
        )));
    }

    /**
     * Casts the result of a count query that guards a delete, refusing a failed query.
     *
     * A failed count must not read as zero, or the guard lets a delete through.
     *
     * @param string|null $count The `get_var()` result of the query that just ran.
     *
     * @return integer
     *
     * @throws MeprApiException With `internal_error` when the query failed.
     */
    private static function checked_count($count): int
    {
        global $wpdb;

        if (null === $count || '' !== $wpdb->last_error) {
            self::fail(
                MeprApiException::INTERNAL_ERROR,
                'The membership could not be checked.',
                ['committed' => false]
            );
        }

        return (int) $count;
    }

    /**
     * Stores a membership and returns the stored record.
     *
     * Mirrors the tail of the admin save: the page template reset, the
     * secondary currency auto fill and the save hooks, in the admin order. A
     * new membership also gets the type and quantity the cart metabox stores.
     *
     * @param MeprProduct          $product  The membership.
     * @param boolean              $creating Whether the membership is new.
     * @param array<string, mixed> $values   The planned attribute values.
     *
     * @return array<string, mixed>
     *
     * @throws MeprApiException|Throwable With `internal_error` when the post cannot be stored.
     */
    private static function persist(MeprProduct $product, bool $creating, array $values): array
    {
        $stored = clone $product;
        // WordPress unslashes both post fields and nested metadata during storage.
        $stored->rec = (object) wp_slash((array) $stored->rec);

        try {
            $id = (int) $stored->store();
        } catch (MeprCreateException $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The membership could not be saved.', ['committed' => false]);
        } catch (Throwable $e) {
            // A new post that already has an id is saved, and a retry would create a duplicate.
            if ($creating && (int) $stored->ID > 0) {
                self::fail(MeprApiException::INTERNAL_ERROR, 'The membership could not be saved.', [
                    'committed' => true,
                    'subject'   => (int) $stored->ID,
                ]);
            }

            throw $e;
        }

        $product->ID = $id;

        try {
            if ($creating) {
                update_post_meta($id, MeprProduct::$type_str, MeprProduct::TYPE_MEMBERSHIP);
                update_post_meta($id, MeprProduct::$max_quantity_str, 1);
            }

            if (MeprOptions::cart_enabled()) {
                MeprOptionsCtrl::auto_fill_product_price($id);
            }

            if (!$product->use_custom_template || empty($product->custom_template)) {
                if (apply_filters('mepr_cpt_allow_resetting_to_default_template', true, $product)) {
                    update_post_meta($id, '_wp_page_template', '');
                }
            }

            self::fire_save_hooks(new MeprProduct($id), $creating, self::sent_meta_keys($values));

            return self::record(new MeprProduct($id));
        } catch (Throwable $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The membership could not be saved.', [
                'committed' => true,
                'subject'   => $id,
            ]);
        } finally {
            /*
             * Runs on a failed save too, so the rest of the request never reads a stale list.
             * A failed refresh must not replace the outcome of the save, and the stale list is dropped
             * so the next read rebuilds it.
             */
            try {
                MeprCptModel::all('MeprProduct', true);
            } catch (Throwable $e) {
                delete_transient('mepr_all_models_for_class_meprproduct');
            }
        }
    }

    /**
     * Fires the save hooks the admin save fires, with the form it would have posted.
     *
     * The listeners read the posted form, and a key that is absent resets the
     * stored value. A minimal form is rebuilt from the stored membership for the
     * length of the hooks. On an update, a listener can still reset a setting
     * whose form key the rebuilt form lacks, so every post meta value the hooks
     * change outside the sent fields is put back afterwards. Terms and the
     * other post fields are not put back. The request form and the post meta
     * are restored even when a listener throws.
     *
     * @param MeprProduct   $product   The stored membership.
     * @param boolean       $creating  Whether the membership is new.
     * @param array<string> $sent_keys The meta keys of the fields the write sent.
     *
     * @return void
     */
    private static function fire_save_hooks(MeprProduct $product, bool $creating, array $sent_keys): void
    {
        $id     = (int) $product->ID;
        $posted = $_POST;
        $stored = $creating ? null : self::raw_meta($id);

        try {
            $_POST = self::stored_form($product, $creating);

            MeprHooks::do_action('mepr_product_save_meta', $product); // DEPRECATED.
            MeprHooks::do_action('mepr_membership_save_meta', $product);
        } finally {
            $_POST = $posted;

            if (null !== $stored) {
                self::restore_meta($id, $stored, $sent_keys);
            }
        }
    }

    /**
     * Gets the meta keys of the attributes a write sent.
     *
     * @param array<string, mixed> $values The planned attribute values.
     *
     * @return array<string>
     */
    private static function sent_meta_keys(array $values): array
    {
        $keys = [];

        foreach (array_keys($values) as $property) {
            $static = $property . '_str';

            if (isset(MeprProduct::$$static)) {
                $keys[] = (string) MeprProduct::$$static;
            }
        }

        return $keys;
    }

    /**
     * Reads every post meta value of a post as stored.
     *
     * @param integer $id The post.
     *
     * @return array<string, array<int, string>> Meta key to its stored values.
     */
    public static function raw_meta(int $id): array
    {
        $meta = get_post_meta($id);

        return is_array($meta) ? $meta : [];
    }

    /**
     * Puts back the post meta values that changed since a read, except for the given keys.
     *
     * Every row of a changed key is deleted and re-added in its stored order.
     * Only post meta is put back. Terms and the other post fields are not.
     *
     * @param integer                           $id     The post.
     * @param array<string, array<int, string>> $stored The values read before.
     * @param array<string>                     $keep   The meta keys whose new values stay.
     *
     * @return void
     */
    public static function restore_meta(int $id, array $stored, array $keep): void
    {
        $current = self::raw_meta($id);

        foreach (array_keys($stored + $current) as $key) {
            $key    = (string) $key;
            $values = $stored[$key] ?? [];

            if (in_array($key, $keep, true) || ($current[$key] ?? []) === $values) {
                continue;
            }

            /*
             * The meta functions unslash keys and values, so both paths slash
             * the key and the unserialized value to store them as read.
             */
            $slashed = wp_slash($key);

            delete_post_meta($id, $slashed);

            foreach ($values as $value) {
                add_post_meta($id, $slashed, wp_slash(maybe_unserialize($value)));
            }
        }
    }

    /**
     * Rebuilds the form fields the save listeners derive other values from.
     *
     * The type and the period type are always present, so a listener does not
     * reset them. The product nonce is present because the listeners verify it.
     * The registration page checkbox follows the admin form: off
     * for a new membership, and as the model reads it for a stored one, which
     * keeps it on for a membership saved before the setting existed. The other
     * settings the listeners rewrite are put back by restore_meta().
     *
     * @param MeprProduct $product  The stored membership.
     * @param boolean     $creating Whether the membership is new.
     *
     * @return array<string, mixed>
     */
    private static function stored_form(MeprProduct $product, bool $creating): array
    {
        $form = [
            MeprProduct::$type_str        => MeprProduct::TYPE_MEMBERSHIP,
            MeprProduct::$period_type_str => (string) $product->period_type,
            MeprProduct::$nonce_str       => wp_create_nonce(MeprProduct::$nonce_str . wp_salt()),
        ];

        if (!$creating && $product->get_enable_registration_page()) {
            $form[MeprProduct::$enable_registration_page_str] = '1';
        }

        return $form;
    }

    /**
     * Sets planned values on a membership and applies the admin normalization.
     *
     * @param MeprProduct          $product The membership.
     * @param array<string, mixed> $values  Attribute to value.
     *
     * @return void
     */
    private static function build(MeprProduct $product, array $values): void
    {
        foreach ($values as $key => $value) {
            $product->$key = $value;
        }

        if ($product->trial_days <= 0) {
            $product->trial_days = 1;
        }

        $product = MeprProductsCtrl::validate_product($product);

        $free_or_lifetime = 'lifetime' === $product->period_type || 0.0 === (float) $product->price;
        $renewable        = in_array($product->expire_type, ['delay', 'fixed'], true);

        $product->allow_renewal = (bool) $product->allow_renewal && $free_or_lifetime && $renewable;

        if ((float) $product->price > 0.0) {
            $product->disable_address_fields = false;
        }
    }

    /**
     * Reads the attributes a write can change, keyed by their output name.
     *
     * @param MeprProduct $product The membership.
     *
     * @return array<string, mixed>
     */
    private static function snapshot(MeprProduct $product): array
    {
        $snapshot = [
            'title'  => (string) $product->post_title,
            'status' => (string) $product->post_status,
        ];

        foreach (self::writable_fields() as $key => $field) {
            $snapshot[$key] = self::field_value($product, $field);
        }

        return $snapshot;
    }

    /**
     * Gets the documented fields a write can set.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function writable_fields(): array
    {
        return array_diff_key(self::FIELDS, array_flip(self::READ_ONLY_FIELDS));
    }

    /**
     * Works out the attribute values an input would store.
     *
     * Runs every rule and check, so a preview refuses what an execution refuses.
     *
     * @param MeprProduct          $product  The current membership, or a new one.
     * @param array<string, mixed> $input    The prepared input.
     * @param boolean              $creating Whether the membership is new.
     *
     * @return array<string, mixed> Attribute to new value.
     */
    private static function plan(MeprProduct $product, array $input, bool $creating): array
    {
        $errors = [];
        $values = [];

        if (array_key_exists('title', $input)) {
            $title = sanitize_text_field((string) $input['title']);

            if ('' === $title) {
                $errors['/title'] = 'The title cannot be empty.';
            }

            $values['post_title'] = $title;
        }

        foreach (self::writable_fields() as $key => $field) {
            if (!array_key_exists($key, $input)) {
                continue;
            }

            $values[$field['property']] = 'money' === $field['type']
                ? MeprTransactionsService::money(
                    $input[$key],
                    '/' . $key,
                    $errors,
                    MeprCurrencyService::get_primary_currency()
                )
                : self::sanitize($key, $input[$key], $field['type']);
        }

        $errors += self::plan_gates($input);
        $errors += self::plan_rules($product, $input, $values, $creating);

        if ($errors) {
            self::invalid($errors);
        }

        $status = $input['status'] ?? ($creating ? 'publish' : null);

        if (null !== $status && ($creating || $status !== $product->post_status)) {
            $values['post_status'] = (string) $status;
        }

        return $values;
    }

    /**
     * Refuses fields whose admin control is not shown under the current settings.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, string> JSON Pointer to message.
     */
    private static function plan_gates(array $input): array
    {
        $errors  = [];
        $options = MeprOptions::fetch();

        if (!get_option('mepr_calculate_taxes')) {
            foreach (['tax_exempt', 'tax_class'] as $key) {
                if (array_key_exists($key, $input)) {
                    $errors['/' . $key] = 'Tax calculation is not enabled.';
                }
            }
        } elseif (get_option('mepr_tax_stripe_enabled') && array_key_exists('tax_class', $input)) {
            $errors['/tax_class'] = 'Stripe Tax manages the tax class.';
        }

        if (
            array_key_exists('disable_address_fields', $input)
            && !($options->show_address_fields && $options->require_address_fields)
        ) {
            $errors['/disable_address_fields'] = 'Address fields are not required, so they cannot be disabled.';
        }

        return $errors;
    }

    /**
     * Checks the rules that depend on more than one field.
     *
     * A create checks every rule. An update checks a rule only when the input
     * provides one of the fields that drive it, so stored values the admin form
     * accepted never block an unrelated change. The other operands of a rule
     * still come from the stored membership.
     *
     * @param MeprProduct          $product  The current membership, or a new one.
     * @param array<string, mixed> $input    The prepared input.
     * @param array<string, mixed> $values   The planned attribute values.
     * @param boolean              $creating Whether the membership is new.
     *
     * @return array<string, string> JSON Pointer to message.
     */
    private static function plan_rules(MeprProduct $product, array $input, array $values, bool $creating): array
    {
        $errors = [];
        $read   = static function (string $key) use ($product, $values) {
            return array_key_exists($key, $values) ? $values[$key] : $product->$key;
        };
        $sent   = static function (string ...$keys) use ($input, $creating): bool {
            return $creating || [] !== array_intersect_key($input, array_flip($keys));
        };

        $period_type = (string) $read('period_type');
        $period      = (int) $read('period');

        if (
            $sent('period', 'period_type')
            && (('weeks' === $period_type && $period > 52) || ('months' === $period_type && $period > 12))
        ) {
            $errors['/period'] = 'The period is too long for the period type.';
        }

        if ($sent('signup_button_text') && '' === trim((string) $read('signup_button_text'))) {
            $errors['/signup_button_text'] = 'The sign up button text cannot be empty.';
        }

        $expire_type = (string) $read('expire_type');
        $fixed       = (string) $read('expire_fixed');

        if ($sent('expire_type', 'expire_fixed') && 'fixed' === $expire_type && !self::is_date($fixed)) {
            $errors['/expire_fixed'] = 'A fixed expiration needs a valid Y-m-d date.';
        }

        $url = (string) $read('access_url');

        if ($sent('access_url') && '' !== $url && !MeprUtils::is_url($url)) {
            $errors['/access_url'] = 'The access URL must be a valid URL.';
        }

        $group = (int) $read('group_id');

        if ($sent('group_id') && $group > 0 && MeprGroup::$cpt !== get_post_type($group)) {
            $errors['/group_id'] = 'The group does not exist.';
        }

        $page = (int) $read('thank_you_page_id');

        if ($sent('thank_you_page_id') && $page > 0 && 'page' !== get_post_type($page)) {
            $errors['/thank_you_page_id'] = 'The thank you page does not exist.';
        }

        if (!empty($input['allow_renewal'])) {
            $eligible = 'lifetime' === $period_type || 0.0 === (float) $read('price');

            if (!$eligible || !in_array($expire_type, ['delay', 'fixed'], true)) {
                $errors['/allow_renewal'] = 'Renewal needs a free or lifetime membership with an expiration.';
            }
        }

        return $errors;
    }

    /**
     * Tells whether a string is a valid Y-m-d date.
     *
     * @param string $date The date.
     *
     * @return boolean
     */
    private static function is_date(string $date): bool
    {
        if (1 !== preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $bits)) {
            return false;
        }

        return checkdate((int) $bits[2], (int) $bits[3], (int) $bits[1]);
    }

    /**
     * Sanitizes an input value the way the admin save does.
     *
     * @param string $key   The field.
     * @param mixed  $value The raw value.
     * @param string $type  The field type.
     *
     * @return float|integer|string|boolean
     */
    private static function sanitize(string $key, $value, string $type)
    {
        switch ($key) {
            case 'signup_button_text':
            case 'pricing_title':
            case 'pricing_button_txt':
                return wp_kses_post(trim((string) $value));
            case 'pricing_heading_txt':
            case 'pricing_footer_txt':
            case 'thank_you_message':
                return wp_kses_post((string) $value);
            case 'plan_code':
                return sanitize_user((string) $value, true);
            case 'pricing_badge_txt':
            case 'access_url':
                return sanitize_text_field(trim((string) $value));
        }

        return 'string' === $type ? sanitize_text_field((string) $value) : self::cast($value, $type);
    }

    /**
     * Converts a value to the string a dry run reports.
     *
     * @param mixed $value The value.
     *
     * @return string
     */
    private static function stringify($value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /**
     * Casts a stored value to the JSON type of its field.
     *
     * @param mixed  $value The stored value.
     * @param string $type  The field type.
     *
     * @return float|integer|string|boolean
     */
    private static function cast($value, string $type)
    {
        switch ($type) {
            case 'money':
                return (float) $value;
            case 'integer':
                return (int) $value;
            case 'boolean':
                return (bool) $value;
            default:
                return (string) $value;
        }
    }

    /**
     * Throws a typed API exception.
     *
     * @param string               $type    The error type.
     * @param string               $message The message.
     * @param array<string, mixed> $details The details.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function fail(string $type, string $message, array $details = []): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed messages and ids.
        throw new MeprApiException($type, $message, $details);
    }

    /**
     * Throws an `invalid_input` exception.
     *
     * @param array<string, string> $fields JSON Pointer path to message.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function invalid(array $fields): void
    {
        self::fail(MeprApiException::INVALID_INPUT, 'Invalid input.', ['fields' => $fields]);
    }
}
