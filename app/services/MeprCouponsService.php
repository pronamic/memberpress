<?php

defined('ABSPATH') || exit;

/**
 * Business rules of the coupon operations.
 *
 * Reproduces the stored fields and the fired event of the admin save
 * (MeprCouponsCtrl::save_postdata) from an input array, without reading
 * $_POST or a nonce. Updates change only the provided keys. A duplicate code
 * is a conflict instead of an auto-suffixed code, and a coupon without
 * products is never left published.
 */
class MeprCouponsService
{
    public const STATUS_WRITABLE = ['publish', 'draft'];

    public const DISCOUNT_KEYS = [
        'discount_mode',
        'discount_type',
        'discount_amount',
        'first_payment_discount_type',
        'first_payment_discount_amount',
        'trial_days',
        'trial_amount',
    ];

    private const DISCOUNT_DEFAULTS = [
        'discount_mode'                 => 'standard',
        'discount_type'                 => 'percent',
        'discount_amount'               => 0.0,
        'first_payment_discount_type'   => 'percent',
        'first_payment_discount_amount' => 0.0,
        'trial_days'                    => 0,
        'trial_amount'                  => 0.0,
    ];

    /*
     * Money key => the key that holds its discount type, or null for an amount that is always a currency amount.
     */
    public const MONEY_KEYS = [
        'discount_amount'               => 'discount_type',
        'first_payment_discount_amount' => 'first_payment_discount_type',
        'trial_amount'                  => null,
    ];

    private const SPECIFIC_COUPON_MODES = ['anyof', 'noneof', 'noneoranyof'];

    private const UNPUBLISHED_PROTECTED = ['publish', 'pending', 'future'];

    /*
     * Post column => name reported in dry runs and failure diagnostics.
     */
    private const POST_FIELDS = [
        'post_title'  => 'code',
        'post_status' => 'status',
    ];

    /*
     * Attributes compared by numeric value. Every other attribute compares as an exact string.
     */
    private const NUMERIC_ATTRIBUTES = [
        'discount_amount',
        'first_payment_discount_amount',
        'trial_amount',
        'trial_days',
        'usage_amount',
        'usage_count',
        'usage_per_user_count',
        'limit_usage_to_x_items',
        'starts_on',
        'expires_on',
    ];

    /*
     * Attributes compared as booleans, because storage returns them as strings.
     */
    private const BOOLEAN_ATTRIBUTES = [
        'should_start',
        'should_expire',
        'use_on_ud_if_already_used',
        'is_membership_specific',
    ];

    /*
     * An id no post has, so a new model never falls back to the global post.
     */
    private const NO_POST = -1;

    private const CODE_LOCK_TTL = 30;

    /*
     * Schedule edge => input date key, input timezone key, enabled flag, timestamp attribute, timezone attribute.
     */
    private const SCHEDULES = [
        'start' => ['starts_on', 'starts_on_timezone', 'should_start', 'starts_on', 'start_on_timezone'],
        'end'   => ['expires_on', 'expires_on_timezone', 'should_expire', 'expires_on', 'expires_on_timezone'],
    ];

    /**
     * Lists coupons.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     */
    public static function list(array $input): array
    {
        $order_by = 'code' === ($input['orderby'] ?? 'id') ? 'title ID' : 'ID';

        $query = new WP_Query([
            'post_type'              => MeprCoupon::$cpt,
            'post_status'            => $input['status'] ?? 'any',
            'posts_per_page'         => (int) $input['per_page'],
            'paged'                  => (int) $input['page'],
            'orderby'                => $order_by,
            'order'                  => 'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC',
            'update_post_term_cache' => false,
        ]);

        /*
         * Full posts, so the query primes the post and meta caches the models read.
         */
        $items = [];
        foreach ($query->posts as $post) {
            $items[] = self::record(new MeprCoupon((int) $post->ID));
        }

        return [
            'items'    => $items,
            'total'    => MeprApiSchema::list_total($query),
            'page'     => (int) $input['page'],
            'per_page' => (int) $input['per_page'],
        ];
    }

    /**
     * Gets one coupon by id or code.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The coupon record.
     *
     * @throws MeprApiException With `not_found` when no coupon matches.
     */
    public static function get(array $input): array
    {
        if (isset($input['id'])) {
            return self::record(self::load((int) $input['id']));
        }

        MeprCoupon::reset_code_cache();
        $coupon = MeprCoupon::get_one_from_code((string) $input['code'], true);

        if (!$coupon instanceof MeprCoupon) {
            self::fail(MeprApiException::NOT_FOUND, 'Coupon not found.', [
                'resource' => 'coupon',
                'id'       => (string) $input['code'],
            ]);
        }

        return self::record($coupon);
    }

    /**
     * Creates a coupon.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The coupon record.
     *
     * @throws MeprApiException With `conflict` when another request holds the code, or `internal_error` on failure.
     */
    public static function create(array $input): array
    {
        return self::with_code_lock($input['code'] ?? null, static function () use ($input): array {
            $coupon = self::blank();
            $values = self::plan($coupon, $input, true);

            self::apply($coupon, $values);

            return self::persist($coupon, $values, true);
        });
    }

    /**
     * Updates a coupon, changing only the provided keys.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The coupon record.
     *
     * @throws MeprApiException With `conflict` when another request holds the new code, or `internal_error` on failure.
     */
    public static function update(array $input): array
    {
        return self::with_code_lock($input['code'] ?? null, static function () use ($input): array {
            $coupon = self::load((int) $input['id']);

            return self::persist($coupon, self::plan($coupon, $input, false), false);
        });
    }

    /**
     * Trashes a coupon, or deletes it permanently with `force`.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The outcome.
     *
     * @throws MeprApiException With `conflict` when trash is unavailable, or `internal_error` on failure.
     */
    public static function delete(array $input): array
    {
        $coupon = self::load((int) $input['id']);
        $force  = !empty($input['force']);
        $id     = (int) $coupon->ID;
        $code   = (string) $coupon->post_title;

        self::guard_delete($coupon, $force);

        if ($force) {
            try {
                $done = $coupon->destroy();
            } catch (MeprCreateException $e) {
                $done = false;
            }
        } else {
            $done = wp_trash_post($id);
        }

        MeprCoupon::reset_code_cache();

        if (!$done || is_wp_error($done)) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The coupon could not be deleted.', [
                'committed' => null,
                'subject'   => $id,
            ]);
        }

        return [
            'id'      => $id,
            'code'    => $code,
            'deleted' => $force,
            'trashed' => !$force,
        ];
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
        $coupon = self::blank();

        return self::preview_values($coupon, self::plan($coupon, $input, true), true);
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
        $coupon = self::load((int) $input['id']);

        return self::preview_values($coupon, self::plan($coupon, $input, false), false);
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
        $coupon = self::load((int) $input['id']);
        $force  = !empty($input['force']);

        self::guard_delete($coupon, $force);

        return [
            'dry_run'      => true,
            'id'           => (int) $coupon->ID,
            'code'         => (string) $coupon->post_title,
            'would_change' => [
                [
                    'field' => 'status',
                    'old'   => (string) $coupon->post_status,
                    'new'   => $force ? null : 'trash',
                ],
            ],
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'not_already_trashed',
                    'passed' => $force || 'trash' !== $coupon->post_status,
                ],
            ],
        ];
    }

    /**
     * Builds the output record of a coupon.
     *
     * @param MeprCoupon $coupon The coupon.
     *
     * @return array<string, mixed>
     */
    public static function record(MeprCoupon $coupon): array
    {
        $schedule = [];
        foreach (self::SCHEDULES as [$date_key, $zone_key, $flag, $ts_attr, $zone_attr]) {
            $schedule[$date_key] = self::format_date($coupon->$flag, $coupon->$ts_attr);
            $schedule[$zone_key] = (string) ($coupon->$zone_attr ?: '');
        }

        $record = self::format_group(self::coupon_discount($coupon)) + [
            'id'                             => (int) $coupon->ID,
            'code'                           => (string) $coupon->post_title,
            'status'                         => (string) $coupon->post_status,
            'is_membership_specific'         => (bool) $coupon->is_membership_specific,
            'membership_specific'            => self::specific_record($coupon->membership_specific),
            'valid_products'                 => self::ints($coupon->valid_products),
            'usage_amount'                   => (int) $coupon->usage_amount,
            'usage_count'                    => (int) $coupon->usage_count,
            'usage_per_user_count'           => (int) $coupon->usage_per_user_count,
            'usage_per_user_count_timeframe' => (string) $coupon->usage_per_user_count_timeframe,
            'limit_usage_to_x_items'         => (int) $coupon->limit_usage_to_x_items,
            'multi_item_discount_order'      => (string) $coupon->multi_item_discount_order,
        ];

        return $record + $schedule + [
            'use_on_upgrades_downgrades' => (string) $coupon->use_on_upgrades_downgrades,
            'use_on_ud_if_already_used'  => (bool) $coupon->use_on_ud_if_already_used,
            'use_if_other_coupon_used'   => (string) $coupon->use_if_other_coupon_used,
            'use_if_specific_coupons'    => self::ints($coupon->use_if_specific_coupons),
        ];
    }

    /**
     * Loads a coupon by id.
     *
     * @param integer $id The coupon id.
     *
     * @return MeprCoupon
     *
     * @throws MeprApiException With `not_found` when the id is not a coupon.
     */
    private static function load(int $id): MeprCoupon
    {
        $post = get_post($id);

        if (!$post || MeprCoupon::$cpt !== $post->post_type) {
            self::fail(MeprApiException::NOT_FOUND, 'Coupon not found.', [
                'resource' => 'coupon',
                'id'       => $id,
            ]);
        }

        return new MeprCoupon($id);
    }

    /**
     * Refuses a soft delete when the coupon cannot be moved to the trash.
     *
     * @param MeprCoupon $coupon The coupon.
     * @param boolean    $force  Whether the delete is permanent.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` when trash is disabled or the coupon is already trashed.
     */
    private static function guard_delete(MeprCoupon $coupon, bool $force): void
    {
        if (!$force && !EMPTY_TRASH_DAYS) {
            self::fail(MeprApiException::CONFLICT, 'Trash is disabled. Use force to permanently delete the coupon.', [
                'reason'  => 'invalid_state',
                'subject' => (int) $coupon->ID,
            ]);
        }

        if (!$force && 'trash' === $coupon->post_status) {
            self::fail(MeprApiException::CONFLICT, 'The coupon is already in the trash.', [
                'reason'  => 'already_in_state',
                'subject' => (int) $coupon->ID,
            ]);
        }
    }

    /**
     * Gets the name of the lock that serializes writes of one code.
     *
     * The name ignores case, as the code lookup does.
     *
     * @param string $code The code.
     *
     * @return string|null The lock name, or null when the code has no usable characters.
     */
    public static function code_lock_name(string $code): ?string
    {
        $clean = self::clean_code($code);

        return empty($clean) ? null : 'coupon_code_' . md5(strtolower($clean));
    }

    /**
     * Runs a write while holding the lock of the code it stores.
     *
     * A write without a code, or with one that cannot be stored, runs unlocked.
     *
     * @param mixed    $code     The requested code, or null when the write leaves it alone.
     * @param callable $callback The write.
     *
     * @return array<string, mixed> What the write returns.
     *
     * @throws MeprApiException With `conflict` when another request holds the code.
     */
    private static function with_code_lock($code, callable $callback): array
    {
        $name = null === $code ? null : self::code_lock_name((string) $code);

        if (null === $name) {
            return $callback();
        }

        $token = MeprLock::acquire($name, self::CODE_LOCK_TTL);

        if (null === $token) {
            self::fail(MeprApiException::CONFLICT, 'Another request is changing a coupon with this code.', [
                'reason'    => 'locked',
                'retryable' => true,
            ]);
        }

        try {
            return $callback();
        } finally {
            MeprLock::release($name, $token);
        }
    }

    /**
     * Builds a coupon that is not stored yet.
     *
     * An id no post has keeps the model from resolving the global post.
     *
     * @return MeprCoupon
     */
    private static function blank(): MeprCoupon
    {
        return new MeprCoupon(self::NO_POST);
    }

    /**
     * Stores planned values, fires the save event and returns the stored record.
     *
     * A new coupon is stored whole. An existing one gets only the planned values, so a field the
     * request did not plan, such as the usage count, keeps what checkout wrote meanwhile.
     *
     * @param MeprCoupon           $coupon   The coupon, loaded or blank.
     * @param array<string, mixed> $values   Attribute to planned value.
     * @param boolean              $creating Whether the coupon is new.
     *
     * @return array<string, mixed>
     *
     * @throws MeprApiException With `internal_error` when storage or post-save processing fails.
     */
    private static function persist(MeprCoupon $coupon, array $values, bool $creating): array
    {
        $id = $creating ? self::store_new($coupon) : self::store_changes($coupon, $values);

        try {
            MeprCoupon::reset_code_cache();
            $saved   = new MeprCoupon($id);
            $unsaved = self::unsaved_fields($saved, $values);

            if (!$unsaved) {
                self::fire_save_hook($saved, $creating ? null : array_keys(array_diff_key($values, self::POST_FIELDS)));

                return self::record($saved);
            }
        } catch (Throwable $e) {
            self::report_failure($id, 'post_save', get_class($e));
            self::fail(MeprApiException::INTERNAL_ERROR, 'The coupon could not be saved.', [
                'committed' => true,
                'subject'   => $id,
            ]);
        }

        self::report_failure($id, 'unsaved_fields', implode(',', $unsaved));
        self::fail(MeprApiException::INTERNAL_ERROR, 'The coupon could not be saved.', [
            'committed' => true,
            'subject'   => $id,
        ]);
    }

    /**
     * Fires the coupon save event.
     *
     * Listeners that read the posted form reset a setting whose form key is absent. On an update,
     * every post meta value the listeners change outside the sent attributes is put back afterwards,
     * also when a listener throws. A create keeps what the listeners store.
     *
     * @param MeprCoupon         $coupon     The stored coupon.
     * @param array<string>|null $sent_attrs The attributes the update sent, or null for a create.
     *
     * @return void
     */
    private static function fire_save_hook(MeprCoupon $coupon, ?array $sent_attrs): void
    {
        $id     = (int) $coupon->ID;
        $stored = null === $sent_attrs ? null : MeprMembershipsService::raw_meta($id);

        try {
            MeprHooks::do_action('mepr_coupon_save_meta', $coupon);
        } finally {
            if (null !== $stored) {
                MeprMembershipsService::restore_meta($id, $stored, array_map(
                    static fn(string $attribute): string => (string) MeprCoupon::${$attribute . '_str'},
                    $sent_attrs
                ));
            }
        }
    }

    /**
     * Stores a new coupon, post and meta.
     *
     * @param MeprCoupon $coupon The new coupon with its values applied.
     *
     * @return integer The coupon id.
     *
     * @throws MeprApiException|Throwable With `internal_error` when the post cannot be stored.
     */
    private static function store_new(MeprCoupon $coupon): int
    {
        try {
            return (int) $coupon->store();
        } catch (MeprCreateException $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The coupon could not be saved.', ['committed' => false]);
        } catch (Throwable $e) {
            // A new post that already has an id is saved, and a retry would create a duplicate.
            if ((int) $coupon->ID > 0) {
                self::report_failure((int) $coupon->ID, 'store', get_class($e));
                self::fail(MeprApiException::INTERNAL_ERROR, 'The coupon could not be saved.', [
                    'committed' => true,
                    'subject'   => (int) $coupon->ID,
                ]);
            }

            throw $e;
        }
    }

    /**
     * Stores only the planned values of an existing coupon.
     *
     * @param MeprCoupon           $coupon The loaded coupon.
     * @param array<string, mixed> $values Attribute to planned value.
     *
     * @return integer The coupon id.
     *
     * @throws MeprApiException With `internal_error` when the post cannot be stored.
     */
    private static function store_changes(MeprCoupon $coupon, array $values): int
    {
        $id     = (int) $coupon->ID;
        $fields = array_intersect_key($values, self::POST_FIELDS);

        if ($fields) {
            $updated = wp_update_post(['ID' => $id] + $fields, true);

            if (empty($updated) || is_wp_error($updated)) {
                self::fail(MeprApiException::INTERNAL_ERROR, 'The coupon could not be saved.', ['committed' => false]);
            }
        }

        foreach (array_diff_key($values, self::POST_FIELDS) as $attribute => $value) {
            update_post_meta($id, MeprCoupon::${$attribute . '_str'}, $value);
        }

        return $id;
    }

    /**
     * Lists the planned values a stored coupon does not hold.
     *
     * Metadata writes do not report failure, so a stored coupon is read back and compared.
     *
     * @param MeprCoupon           $saved  The coupon read back.
     * @param array<string, mixed> $values Attribute to planned value.
     *
     * @return array<int, string> The names of the values that were not stored.
     */
    private static function unsaved_fields(MeprCoupon $saved, array $values): array
    {
        $unsaved = [];

        foreach ($values as $attribute => $planned) {
            if (!self::same($attribute, $saved->$attribute, $planned)) {
                $unsaved[] = self::POST_FIELDS[$attribute] ?? $attribute;
            }
        }

        return $unsaved;
    }

    /**
     * Reports a failure after a coupon was stored, without the exception message or any value.
     *
     * @param integer $id     The coupon id.
     * @param string  $stage  The stage that failed.
     * @param string  $detail An exception class or the names of the fields that were not stored.
     *
     * @return void
     */
    private static function report_failure(int $id, string $stage, string $detail): void
    {
        try {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a failure after a commit must reach an always-on channel.
            error_log(sprintf('MemberPress coupon operation %s failed for coupon %d: %s', $stage, $id, $detail));
        } catch (Throwable $unused) {
            unset($unused);
        }
    }

    /**
     * Sets planned values on a coupon.
     *
     * @param MeprCoupon           $coupon The coupon.
     * @param array<string, mixed> $values Attribute to value.
     *
     * @return void
     */
    private static function apply(MeprCoupon $coupon, array $values): void
    {
        foreach ($values as $key => $value) {
            $coupon->$key = $value;
        }
    }

    /**
     * Works out the attribute values an input would store.
     *
     * Runs every rule and check, so a preview refuses what an execution refuses.
     *
     * @param MeprCoupon           $coupon   The current coupon, or a new one.
     * @param array<string, mixed> $input    The prepared input.
     * @param boolean              $creating Whether the coupon is new.
     *
     * @return array<string, mixed> Attribute to new value.
     */
    private static function plan(MeprCoupon $coupon, array $input, bool $creating): array
    {
        $values = [];

        if (array_key_exists('code', $input)) {
            $values['post_title'] = self::plan_code($coupon, (string) $input['code']);
        }

        $values += self::plan_discounts($coupon, $input);
        $values += self::plan_usage($coupon, $input);
        $values += self::plan_dates($coupon, $input, $creating);
        $values += self::plan_upgrades($coupon, $input);

        if (array_key_exists('valid_products', $input)) {
            $values['valid_products'] = array_map('strval', array_values((array) $input['valid_products']));
        }

        $values += self::plan_status($coupon, $input, $values, $creating);

        return $values;
    }

    /**
     * Sanitizes a code the way the admin save does.
     *
     * @param string $code The requested code.
     *
     * @return string The code with spaces turned into dashes and other symbols removed.
     */
    private static function clean_code(string $code): string
    {
        return (string) preg_replace(['/ +/', '/[^A-Za-z0-9_-]/'], ['-', ''], $code);
    }

    /**
     * Sanitizes a code and checks that no other coupon uses it.
     *
     * @param MeprCoupon $coupon The current coupon, or a new one.
     * @param string     $code   The requested code.
     *
     * @return string The code to store.
     *
     * @throws MeprApiException With `invalid_input` for an empty code or `conflict` for a duplicate.
     */
    private static function plan_code(MeprCoupon $coupon, string $code): string
    {
        global $wpdb;

        $clean = self::clean_code($code);

        if (empty($clean)) {
            self::invalid(['/code' => 'The code has no usable characters.']);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $taken = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT ID, post_status FROM {$wpdb->posts}
                WHERE post_title = %s AND post_type = %s AND ID <> %d LIMIT 1",
                $clean,
                MeprCoupon::$cpt,
                (int) $coupon->ID
            )
        );

        if ($taken && 'trash' === $taken->post_status) {
            self::fail(
                MeprApiException::CONFLICT,
                'The code belongs to a coupon in the trash. Delete that coupon permanently to reuse the code.',
                ['reason' => 'duplicate']
            );
        }

        if ($taken) {
            self::fail(MeprApiException::CONFLICT, 'The code is already in use.', ['reason' => 'duplicate']);
        }

        return $clean;
    }

    /**
     * Plans the general and per-membership discount settings.
     *
     * A membership specific coupon resets its general settings to the defaults and any other coupon resets
     * its membership settings, as the admin save does.
     *
     * @param MeprCoupon           $coupon The current coupon, or a new one.
     * @param array<string, mixed> $input  The prepared input.
     *
     * @return array<string, mixed>
     *
     * @throws MeprApiException With `invalid_input` for membership settings that are not keyed by membership id.
     */
    private static function plan_discounts(MeprCoupon $coupon, array $input): array
    {
        $values      = [];
        $general     = array_intersect_key($input, array_flip(self::DISCOUNT_KEYS));
        $flag_given  = array_key_exists('is_membership_specific', $input);
        $specific_on = $flag_given ? (bool) $input['is_membership_specific'] : (bool) $coupon->is_membership_specific;

        if ($flag_given) {
            $values['is_membership_specific'] = $specific_on;
        }

        if ($specific_on) {
            if ($flag_given || $general) {
                // Amounts that are about to be reset are still validated.
                self::check_amounts($general, '', self::coupon_discount($coupon));
                $values += self::DISCOUNT_DEFAULTS;
            }
            if (array_key_exists('membership_specific', $input)) {
                $values['membership_specific'] = self::plan_membership_settings((array) $input['membership_specific']);
            }

            return $values;
        }

        if ($flag_given || array_key_exists('membership_specific', $input)) {
            if (array_key_exists('membership_specific', $input)) {
                self::plan_membership_settings((array) $input['membership_specific']);
            }
            $values['membership_specific'] = [];
        }
        if ($general) {
            self::check_amounts($general, '', self::coupon_discount($coupon));
            $values += self::normalize_discount($general + self::coupon_discount($coupon));
        }

        return $values;
    }

    /**
     * Normalizes the settings of each membership.
     *
     * @param array<mixed> $settings Membership id to settings.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws MeprApiException With `invalid_input` for a key that is not a membership id.
     */
    private static function plan_membership_settings(array $settings): array
    {
        $plan = [];

        foreach ($settings as $membership_id => $group) {
            if (!ctype_digit((string) $membership_id)) {
                self::invalid(['/membership_specific' => 'Keys must be membership ids.']);
            }

            self::check_amounts((array) $group, '/membership_specific/' . $membership_id, self::DISCOUNT_DEFAULTS);
            $plan[(string) $membership_id] = self::normalize_discount((array) $group);
        }

        return $plan;
    }

    /**
     * Refuses amounts that are not non negative decimals at the precision their discount type allows.
     *
     * A percent amount allows 2 decimals. Any other amount uses the precision of the site currency.
     *
     * @param array<mixed>         $group    The given discount settings.
     * @param string               $pointer  The JSON Pointer of the settings.
     * @param array<string, mixed> $fallback The settings that apply to a discount type that is not given.
     *
     * @return void
     *
     * @throws MeprApiException With `invalid_input` listing every bad amount.
     */
    private static function check_amounts(array $group, string $pointer, array $fallback): void
    {
        $fields   = [];
        $currency = MeprCurrencyService::get_primary_currency();

        foreach (array_intersect_key($group, self::MONEY_KEYS) as $key => $value) {
            $type_key = self::MONEY_KEYS[$key];
            $type     = $type_key ? (string) ($group[$type_key] ?? $fallback[$type_key]) : null;
            $places   = 'percent' === $type ? 2 : null;

            MeprTransactionsService::money($value, $pointer . '/' . $key, $fields, $currency, $places);
        }

        if ($fields) {
            self::invalid($fields);
        }
    }

    /**
     * Formats the amounts of a discount group as the record shows them.
     *
     * A percent amount has 2 decimals. Any other amount uses the decimals of the site currency.
     *
     * @param array<string, mixed> $group The discount settings as read by discount_group.
     *
     * @return array<string, mixed>
     */
    private static function format_group(array $group): array
    {
        foreach (self::MONEY_KEYS as $key => $type_key) {
            $group[$key] = self::format_amount((float) $group[$key], null === $type_key ? null : $group[$type_key]);
        }

        return $group;
    }

    /**
     * Formats one amount.
     *
     * @param float       $amount The amount.
     * @param string|null $type   The paired discount type, `percent` or `dollar`, or null for a currency amount.
     *
     * @return string
     */
    private static function format_amount(float $amount, ?string $type): string
    {
        return 'percent' === $type
            ? number_format($amount, 2, '.', '')
            : MeprApiSchema::format_money($amount, MeprCurrencyService::get_primary_currency());
    }

    /**
     * Builds the record of the per membership settings.
     *
     * @param mixed $settings The stored or planned settings by membership id.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function specific_record($settings): array
    {
        $specific = [];
        foreach ((array) $settings as $membership_id => $group) {
            $specific[(string) $membership_id] = self::format_group(self::discount_group((array) $group));
        }

        return $specific;
    }

    /**
     * Fills discount defaults, caps percents and resets settings the mode does not read.
     *
     * @param array<string, mixed> $group The discount settings.
     *
     * @return array<string, mixed>
     */
    private static function normalize_discount(array $group): array
    {
        $group = self::discount_group($group);

        if ('percent' === $group['discount_type']) {
            $group['discount_amount'] = min(100.0, $group['discount_amount']);
        }

        if ('first-payment' === $group['discount_mode']) {
            if ('percent' === $group['first_payment_discount_type']) {
                $group['first_payment_discount_amount'] = min(100.0, $group['first_payment_discount_amount']);
            }
            $group['trial_days']   = self::DISCOUNT_DEFAULTS['trial_days'];
            $group['trial_amount'] = self::DISCOUNT_DEFAULTS['trial_amount'];
        } elseif ('trial-override' === $group['discount_mode']) {
            $group['first_payment_discount_type']   = self::DISCOUNT_DEFAULTS['first_payment_discount_type'];
            $group['first_payment_discount_amount'] = self::DISCOUNT_DEFAULTS['first_payment_discount_amount'];
        } else {
            $kept  = array_flip(['discount_mode', 'discount_type', 'discount_amount']);
            $reset = array_diff_key(self::DISCOUNT_DEFAULTS, $kept);
            $group = array_merge($group, $reset);
        }

        return $group;
    }

    /**
     * Reads the discount settings out of an array or object cast, with typed defaults.
     *
     * @param array<mixed> $source The source.
     *
     * @return array<string, mixed>
     */
    private static function discount_group(array $source): array
    {
        $group = array_merge(self::DISCOUNT_DEFAULTS, array_intersect_key($source, self::DISCOUNT_DEFAULTS));

        foreach (['discount_mode', 'discount_type', 'first_payment_discount_type'] as $key) {
            $group[$key] = (string) $group[$key];
        }
        foreach (['discount_amount', 'first_payment_discount_amount', 'trial_amount'] as $key) {
            $group[$key] = (float) $group[$key];
        }
        $group['trial_days'] = (int) $group['trial_days'];

        return $group;
    }

    /**
     * Plans the usage limits.
     *
     * @param MeprCoupon           $coupon The current coupon, or a new one.
     * @param array<string, mixed> $input  The prepared input.
     *
     * @return array<string, mixed>
     *
     * @throws MeprApiException With `invalid_input` for an unknown timeframe.
     */
    private static function plan_usage(MeprCoupon $coupon, array $input): array
    {
        $values = [];

        foreach (['usage_amount', 'limit_usage_to_x_items'] as $key) {
            if (array_key_exists($key, $input)) {
                $values[$key] = (int) $input[$key];
            }
        }

        if (array_key_exists('multi_item_discount_order', $input)) {
            $values['multi_item_discount_order'] = (string) $input['multi_item_discount_order'];
        }

        if (array_key_exists('usage_per_user_count_timeframe', $input)) {
            $timeframe = (string) $input['usage_per_user_count_timeframe'];
            if (!array_key_exists($timeframe, MeprCouponsHelper::get_available_time_frame())) {
                self::invalid(['/usage_per_user_count_timeframe' => 'Unknown timeframe.']);
            }
            $values['usage_per_user_count_timeframe'] = $timeframe;
        }

        if (self::any_given($input, 'usage_amount', 'usage_per_user_count')) {
            $amount = $values['usage_amount'] ?? (int) $coupon->usage_amount;
            $count  = (int) self::given($input, 'usage_per_user_count', $coupon->usage_per_user_count);

            $values['usage_per_user_count'] = $amount <= 0 || $count <= $amount ? $count : $amount;
        }

        return $values;
    }

    /**
     * Plans the start and expiry dates through the admin date rules.
     *
     * @param MeprCoupon           $coupon   The current coupon, or a new one.
     * @param array<string, mixed> $input    The prepared input.
     * @param boolean              $creating Whether the coupon is new, which stores both schedules like the admin save.
     *
     * @return array<string, mixed>
     */
    private static function plan_dates(MeprCoupon $coupon, array $input, bool $creating): array
    {
        $values = [];

        foreach (self::SCHEDULES as $edge => [$date_key, $zone_key, $flag, $ts_attr, $zone_attr]) {
            if (array_key_exists($zone_key, $input) && !self::is_timezone((string) $input[$zone_key])) {
                self::invalid([
                    '/' . $zone_key => 'Use a timezone name such as America/New_York or an offset such as UTC+5.5.',
                ]);
            }

            if (!$creating && !self::any_given($input, $date_key, $zone_key)) {
                continue;
            }

            $date = self::given($input, $date_key, self::format_date($coupon->$flag, $coupon->$ts_attr));
            $zone = self::given($input, $zone_key, $coupon->$zone_attr);

            $plan = self::plan_date($edge, $date, $zone);

            $values[$flag]      = $plan['enabled'];
            $values[$ts_attr]   = $plan['timestamp'];
            $values[$zone_attr] = $plan['timezone'];
        }

        return $values;
    }

    /**
     * Tells whether a timezone is one the admin timezone dropdown offers.
     *
     * That is empty (UTC), a timezone name, or `UTC` with a manual offset from -12 to +14 in steps of a quarter hour.
     *
     * @param string $zone The timezone.
     *
     * @return boolean
     */
    private static function is_timezone(string $zone): bool
    {
        if ('' === $zone || in_array($zone, timezone_identifiers_list(), true)) {
            return true;
        }

        if (!preg_match('/^UTC([+-])(\d{1,2})(\.(?:25|5|75))?$/', $zone, $m)) {
            return false;
        }

        return (float) ($m[2] . ($m[3] ?? '')) <= ('+' === $m[1] ? 14 : 12);
    }

    /**
     * Turns one date and timezone into the stored values.
     *
     * @param string       $edge The edge, `start` or `end`.
     * @param string|null  $date A `Y-m-d` or `Y-m-d H:i` date, or null to disable.
     * @param string|mixed $zone The timezone.
     *
     * @return array{enabled: bool, timestamp: integer, timezone: mixed}
     *
     * @throws MeprApiException With `invalid_input` for a date that does not exist.
     */
    private static function plan_date(string $edge, $date, $zone): array
    {
        if (null === $date || '' === $date) {
            return [
                'enabled'   => false,
                'timestamp' => 0,
                'timezone'  => 0,
            ];
        }

        $pointer = 'start' === $edge ? '/starts_on' : '/expires_on';

        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?$/', (string) $date, $m)) {
            self::invalid([$pointer => 'Use Y-m-d or Y-m-d H:i.']);
        }

        $hour   = (int) ($m[4] ?? ('start' === $edge ? 0 : 23));
        $minute = (int) ($m[5] ?? ('start' === $edge ? 0 : 59));

        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $hour > 23 || $minute > 59) {
            self::invalid([$pointer => 'The date does not exist.']);
        }

        $data = array_combine(self::date_field_names($edge), [1, $m[2], $m[3], $m[1], $hour, $minute, $zone ?: 0]);

        $result = MeprCouponsHelper::process_date_fields($data);

        if ('start' === $edge) {
            return [
                'enabled'   => (bool) $result['should_start'],
                'timestamp' => (int) $result['start_date_ts'],
                'timezone'  => $result['start_timezone'],
            ];
        }

        return [
            'enabled'   => (bool) $result['should_end'],
            'timestamp' => (int) $result['end_date_ts'],
            'timezone'  => $result['end_timezone'],
        ];
    }

    /**
     * Plans the upgrade and downgrade rules.
     *
     * Unknown rule values fall back to their defaults, as in the admin save.
     *
     * @param MeprCoupon           $coupon The current coupon, or a new one.
     * @param array<string, mixed> $input  The prepared input.
     *
     * @return array<string, mixed>
     */
    private static function plan_upgrades(MeprCoupon $coupon, array $input): array
    {
        $values = [];

        if (array_key_exists('use_on_upgrades_downgrades', $input)) {
            $type = (string) $input['use_on_upgrades_downgrades'];

            $known = MeprCouponsHelper::get_usage_on_upgrades_downgrades_types();

            $values['use_on_upgrades_downgrades'] = array_key_exists($type, $known) ? $type : 'none';
        }

        if (array_key_exists('use_on_ud_if_already_used', $input)) {
            $values['use_on_ud_if_already_used'] = (bool) $input['use_on_ud_if_already_used'];
        }

        if (array_key_exists('use_if_other_coupon_used', $input)) {
            $type = (string) $input['use_if_other_coupon_used'];

            $known = MeprCouponsHelper::get_usage_if_other_coupon_used_types();

            $values['use_if_other_coupon_used'] = array_key_exists($type, $known) ? $type : 'unset';
        }

        if (self::any_given($input, 'use_if_other_coupon_used', 'use_if_specific_coupons')) {
            $mode = $values['use_if_other_coupon_used'] ?? (string) $coupon->use_if_other_coupon_used;
            $list = self::given($input, 'use_if_specific_coupons', $coupon->use_if_specific_coupons);
            $keep = in_array($mode, self::SPECIFIC_COUPON_MODES, true);

            $values['use_if_specific_coupons'] = $keep ? array_map('absint', self::ints($list)) : [];
        }

        return $values;
    }

    /**
     * Plans the post status, keeping a coupon without products out of publication.
     *
     * @param MeprCoupon           $coupon   The current coupon, or a new one.
     * @param array<string, mixed> $input    The prepared input.
     * @param array<string, mixed> $values   The values planned so far.
     * @param boolean              $creating Whether the coupon is new.
     *
     * @return array<string, mixed>
     *
     * @throws MeprApiException With `invalid_input` when `publish` is requested without products.
     */
    private static function plan_status(MeprCoupon $coupon, array $input, array $values, bool $creating): array
    {
        $requested = $input['status'] ?? null;
        $target    = $requested ?? ($creating ? 'publish' : (string) $coupon->post_status);
        $products  = $values['valid_products'] ?? (array) $coupon->valid_products;

        if (!$products && in_array($target, self::UNPUBLISHED_PROTECTED, true)) {
            if ('publish' === $requested) {
                self::invalid(['/status' => 'A published coupon needs at least one product.']);
            }

            $target = 'draft';
        }

        return ($creating || $target !== $coupon->post_status) ? ['post_status' => $target] : [];
    }

    /**
     * Builds the dry run result of planned values.
     *
     * @param MeprCoupon           $coupon   The current coupon, or a new one.
     * @param array<string, mixed> $values   The planned values.
     * @param boolean              $creating Whether the coupon is new.
     *
     * @return array<string, mixed>
     */
    private static function preview_values(MeprCoupon $coupon, array $values, bool $creating): array
    {
        $changes = [];

        foreach ($values as $key => $new) {
            $old = $creating ? null : $coupon->$key;

            if (!$creating && self::same($key, $old, $new)) {
                continue;
            }

            $type_key = self::MONEY_KEYS[$key] ?? null;
            $old_type = $type_key ? $coupon->$type_key : null;
            $new_type = $type_key ? ($values[$type_key] ?? $old_type) : null;

            $changes[] = [
                'field' => self::POST_FIELDS[$key] ?? $key,
                'old'   => $creating ? null : self::preview_text($key, $old, $old_type),
                'new'   => self::preview_text($key, $new, $new_type),
            ];
        }

        $preview = [
            'dry_run'      => true,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'code_available',
                    'passed' => true,
                ],
                [
                    'name'   => 'has_products',
                    'passed' => (bool) ($values['valid_products'] ?? (array) $coupon->valid_products),
                ],
            ],
        ];

        if (!$creating) {
            $preview['id']   = (int) $coupon->ID;
            $preview['code'] = (string) ($values['post_title'] ?? $coupon->post_title);
        }

        return $preview;
    }

    /**
     * Converts a value to the string a dry run reports, with amounts in the form of the record.
     *
     * @param string      $key   The attribute.
     * @param mixed       $value The value.
     * @param string|null $type  The discount type paired with an amount attribute.
     *
     * @return string
     */
    private static function preview_text(string $key, $value, ?string $type): string
    {
        if (array_key_exists($key, self::MONEY_KEYS)) {
            return self::format_amount((float) $value, $type);
        }

        return self::stringify('membership_specific' === $key ? self::specific_record($value) : $value);
    }

    /**
     * Tells whether a stored value equals a planned one.
     *
     * Numeric and boolean attributes compare by value, because storage returns them as strings.
     * Everything else compares as an exact string, so a code of `00123` differs from `123`.
     *
     * @param string $attribute The attribute, or the post column.
     * @param mixed  $old       The stored value.
     * @param mixed  $new       The planned value.
     *
     * @return boolean
     */
    private static function same(string $attribute, $old, $new): bool
    {
        if (in_array($attribute, self::NUMERIC_ATTRIBUTES, true)) {
            return (float) $old === (float) $new;
        }

        if (in_array($attribute, self::BOOLEAN_ATTRIBUTES, true)) {
            return (bool) $old === (bool) $new;
        }

        return self::stringify($old) === self::stringify($new);
    }

    /**
     * Reads the discount settings of a coupon.
     *
     * @param MeprCoupon $coupon The coupon.
     *
     * @return array<string, mixed>
     */
    private static function coupon_discount(MeprCoupon $coupon): array
    {
        $source = [];
        foreach (self::DISCOUNT_KEYS as $key) {
            $source[$key] = $coupon->$key;
        }

        return self::discount_group($source);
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
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return (string) wp_json_encode($value);
        }

        return (string) $value;
    }

    /**
     * Formats a stored schedule timestamp.
     *
     * @param mixed $enabled   Whether the schedule is on.
     * @param mixed $timestamp The stored timestamp.
     *
     * @return string|null `Y-m-d H:i` or null when the schedule is off.
     */
    private static function format_date($enabled, $timestamp): ?string
    {
        return $enabled && $timestamp ? gmdate('Y-m-d H:i', (int) $timestamp) : null;
    }

    /**
     * Gets a provided input value, or a fallback when the key is absent.
     *
     * @param array<string, mixed> $input    The prepared input.
     * @param string               $key      The key.
     * @param mixed                $fallback The fallback.
     *
     * @return mixed
     */
    private static function given(array $input, string $key, $fallback)
    {
        return array_key_exists($key, $input) ? $input[$key] : $fallback;
    }

    /**
     * Tells whether any of the keys was provided.
     *
     * @param array<string, mixed> $input   The prepared input.
     * @param string               ...$keys The keys.
     *
     * @return boolean
     */
    private static function any_given(array $input, string ...$keys): bool
    {
        return [] !== array_intersect_key($input, array_flip($keys));
    }

    /**
     * Casts a list to a list of integers.
     *
     * @param mixed $list The list.
     *
     * @return array<int, int>
     */
    private static function ints($list): array
    {
        return array_map('intval', array_values((array) $list));
    }

    /**
     * Lists the input names the admin date helper reads for one end of a schedule.
     *
     * @param string $edge The edge, `start` or `end`.
     *
     * @return array<int, string> The flag, month, day, year, hour, minute and timezone names.
     */
    private static function date_field_names(string $edge): array
    {
        $start  = 'start' === $edge;
        $prefix = $start ? 'starts_on' : 'expires_on';
        $names  = [
            $start ? 'should_start_str' : 'should_expire_str',
            $prefix . '_month_str',
            $prefix . '_day_str',
            $prefix . '_year_str',
            $prefix . '_hour_str',
            $prefix . '_minute_str',
            $start ? 'start_on_timezone_str' : 'expires_on_timezone_str',
        ];

        return array_map(static function (string $name): string {
            return MeprCoupon::${$name};
        }, $names);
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
