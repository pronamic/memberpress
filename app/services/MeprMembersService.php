<?php

defined('ABSPATH') || exit;

/**
 * Business rules of the member operations.
 *
 * Reads WordPress users as MeprUser members through a fixed field subset.
 * Lists reuse the query behind the admin members list (MeprUser::list_table),
 * so filters and the derived member status match the admin screen.
 *
 * Writes create a user only and change only the keys they are given. Deletes
 * need an explicit choice for the content the member owns and refuse a member
 * with an active gateway subscription. Target rank rules run here, in both the
 * execute and the preview path, because the runner checks only the capability
 * of the acting user.
 *
 * Field policy: only the fields below leave the service. Passwords, activation
 * keys, user meta and gateway customer ids never do. `custom_fields` carries
 * only the keys of registered custom profile fields.
 */
class MeprMembersService
{
    public const STATUSES = ['active', 'expired', 'none'];

    /*
     * Maps an API status to the list_table filter that selects the same
     * members the derived status reports. The `expired` filter of list_table
     * also matches members with a current membership, so `inactive` is used.
     */
    private const FILTER_STATUS = ['expired' => 'inactive'];

    /*
     * Custom field types that hold a list of selected options.
     */
    private const OPTION_LIST_TYPES = ['checkboxes', 'multiselect'];

    public const ORDERBY = [
        'id'            => 'ID',
        'login'         => 'username',
        'email'         => 'email',
        'registered_at' => 'registered',
    ];

    /**
     * Lists members.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     *
     * @throws MeprApiException With `internal_error` when the members cannot be read.
     */
    public static function list(array $input): array
    {
        $params = [];

        if (isset($input['status'])) {
            $params['status'] = self::FILTER_STATUS[(string) $input['status']] ?? (string) $input['status'];
        }

        if (isset($input['membership_id'])) {
            $params['membership'] = (int) $input['membership_id'];
        }

        $page     = (int) $input['page'];
        $per_page = (int) $input['per_page'];
        $table    = MeprUser::list_table(
            self::ORDERBY[$input['orderby'] ?? 'id'] ?? 'ID',
            'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC',
            $page,
            trim((string) ($input['search'] ?? '')),
            'any',
            $per_page,
            $params
        );

        /*
         * An empty page is a failed read when the count says the page should hold members, because
         * the list query returns an empty array for a failed results query.
         */
        if (
            !is_array($table['results'] ?? null)
            || null === ($table['count'] ?? null)
            || (!$table['results'] && (int) $table['count'] > ($page - 1) * $per_page)
        ) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'Members could not be read.');
        }

        $rows = $table['results'];
        $ids  = array_map('intval', array_column($rows, 'ID'));

        /*
         * Loads the users and their meta in bulk so the per member reads
         * below are served from the object cache.
         */
        cache_users($ids);

        $items = [];

        foreach ($rows as $row) {
            $user = get_userdata((int) $row->ID);

            if ($user instanceof WP_User) {
                $items[] = self::record($user, $row);
            }
        }

        return [
            'items'    => $items,
            'total'    => (int) $table['count'],
            'page'     => $page,
            'per_page' => $per_page,
        ];
    }

    /**
     * Gets one member by id, login or email.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The member record.
     *
     * @throws MeprApiException With `not_found` when no member matches.
     */
    public static function get(array $input): array
    {
        $user = false;

        if (isset($input['id'])) {
            $user = get_userdata((int) $input['id']);
        } elseif (isset($input['login'])) {
            $user = MeprUtils::get_user_by('login', (string) $input['login']);
        } elseif (isset($input['email'])) {
            $user = MeprUtils::get_user_by('email', (string) $input['email']);
        }

        $user = self::require_member($user, $input['id'] ?? $input['login'] ?? $input['email']);

        return self::record($user, self::stats((int) $user->ID));
    }

    /**
     * Creates a member, which is a user only.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The member record.
     *
     * @throws MeprApiException With `invalid_input` or `conflict` when the input is refused, or `internal_error`
     *                          when a step after the save fails.
     * @throws MeprCreateException When the user cannot be saved.
     *
     * phpcs:ignore Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
     */
    public static function create(array $input): array
    {
        $plan   = self::plan_create($input);
        $member = new MeprUser();

        $member->user_login = $plan['login'];
        $member->user_email = $plan['email'];
        // WordPress unslashes user fields during storage.
        $id = wp_insert_user(wp_slash([
            'user_login' => $member->user_login,
            'user_email' => $member->user_email,
            'user_pass'  => $plan['password'] ?? wp_generate_password(24, true, true),
        ]));

        if (is_wp_error($id)) {
            self::fail_on_user_error($id);
        }

        if (!$id) {
            throw new MeprCreateException('The user was unable to be saved.');
        }

        $member->ID = $id;

        $unsent = (bool) $plan['notify'];

        try {
            $member->store_meta();

            MeprHooks::do_action('mepr_signup_user_loaded', $member);

            if ($unsent) {
                $unsent = false;

                $member->send_password_notification('new', true);
            }
        } catch (Throwable $e) {
            self::fail(
                MeprApiException::INTERNAL_ERROR,
                $unsent
                    ? 'The member was saved, but a follow-up step failed and the password notification was not sent.'
                    : 'The member was saved but a follow-up step failed.',
                [
                    'committed' => true,
                    'subject'   => (int) $id,
                ]
            );
        }

        return self::get(['id' => (int) $member->ID]);
    }

    /**
     * Previews a create.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With `invalid_input` or `conflict` when the input is refused.
     */
    public static function preview_create(array $input): array
    {
        $plan    = self::plan_create($input);
        $changes = [
            self::change('user_login', null, $plan['login']),
            self::change('user_email', null, $plan['email']),
        ];

        if (null !== $plan['password']) {
            $changes[] = self::change('password', null, MeprApiSchema::REDACTED);
        }

        return [
            'dry_run'      => true,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'valid_input',
                    'passed' => true,
                ],
                [
                    'name'   => 'login_available',
                    'passed' => true,
                ],
                [
                    'name'   => 'email_available',
                    'passed' => true,
                ],
            ],
        ];
    }

    /**
     * Updates a member. Only the keys that are given change.
     *
     * @param array<string, mixed> $input The prepared input.
     * @param integer              $actor The acting user id.
     *
     * @return array<string, mixed> The member record.
     *
     * @throws MeprApiException With `not_found`, `permission_denied`, `invalid_input` or `conflict`.
     * @throws MeprCreateException When the user cannot be saved.
     */
    public static function update(array $input, int $actor): array
    {
        $user = self::load_target((int) $input['id'], $actor);
        $plan = self::plan_update($user, $input);

        if ($plan['changes']) {
            self::apply($user, $plan);
        }

        return self::get(['id' => (int) $user->ID]);
    }

    /**
     * Previews an update.
     *
     * @param array<string, mixed> $input The prepared input.
     * @param integer              $actor The acting user id.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With `not_found`, `permission_denied`, `invalid_input` or `conflict`.
     */
    public static function preview_update(array $input, int $actor): array
    {
        $user = self::load_target((int) $input['id'], $actor);
        $plan = self::plan_update($user, $input);

        return [
            'dry_run'      => true,
            'id'           => (int) $user->ID,
            'login'        => (string) $user->user_login,
            'would_change' => $plan['changes'],
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'target_allowed',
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
     * Deletes a member after the safety checks.
     *
     * The posts and links of the member are reassigned to another user or deleted, and the
     * caller must choose one. A member with an active gateway subscription is refused.
     *
     * @param array<string, mixed> $input The prepared input.
     * @param integer              $actor The acting user id.
     *
     * @return array<string, mixed> The deleted member.
     *
     * @throws MeprApiException With `not_found`, `permission_denied`, `invalid_input`, `conflict` or `internal_error`.
     */
    public static function delete(array $input, int $actor): array
    {
        $user = self::load_target((int) $input['id'], $actor, 'delete_user');
        $plan = self::plan_delete($user, $input);

        /*
         * Once the delete_user action has fired, callbacks or core may already have removed data, so the
         * outcome is unknown. Only a failure before that point is known to have changed nothing.
         */
        $fired = did_action('delete_user');

        try {
            $member = new MeprUser((int) $user->ID);

            $member->destroy($plan['reassign']);
        } catch (MeprCreateException $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The member could not be deleted.', [
                'committed' => did_action('delete_user') > $fired ? null : false,
                'subject'   => (int) $user->ID,
            ], $e);
        }

        if (!self::is_member_gone((int) $user->ID)) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The member could not be deleted.', [
                'committed' => null,
                'subject'   => (int) $user->ID,
            ]);
        }

        return [
            'id'            => (int) $user->ID,
            'login'         => (string) $user->user_login,
            'deleted'       => true,
            'reassigned_to' => $plan['reassign'],
        ];
    }

    /**
     * Whether a deleted member is really gone: the user row on a single site, the blog membership on multisite.
     *
     * WordPress reports a delete as done even when the final user row delete failed.
     *
     * @param integer $user_id The user id.
     *
     * @return boolean
     */
    private static function is_member_gone(int $user_id): bool
    {
        global $wpdb;

        if (is_multisite()) {
            clean_user_cache($user_id);

            $found = is_user_member_of_blog($user_id) ? $user_id : null;
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $found = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $user_id));
        }

        // A failed read proves nothing, so only a successful empty read counts.
        return '' === $wpdb->last_error && null === $found;
    }

    /**
     * Previews a delete.
     *
     * @param array<string, mixed> $input The prepared input.
     * @param integer              $actor The acting user id.
     *
     * @return array<string, mixed> The dry run result.
     *
     * @throws MeprApiException With `not_found`, `permission_denied`, `invalid_input`, `conflict` or `internal_error`.
     */
    public static function preview_delete(array $input, int $actor): array
    {
        $user    = self::load_target((int) $input['id'], $actor, 'delete_user');
        $plan    = self::plan_delete($user, $input);
        $content = null === $plan['reassign'] ? 'deleted' : 'reassigned to ' . $plan['reassign'];
        $posts   = null === $plan['reassign']
            ? self::count_deleted_posts((int) $user->ID)
            : self::count_by_owner('posts', 'post_author', (int) $user->ID);

        return [
            'dry_run'      => true,
            'id'           => (int) $user->ID,
            'login'        => (string) $user->user_login,
            'would_change' => [
                self::change('user', (string) $user->user_login, 'deleted'),
                self::change('posts', (string) $posts, $content),
                self::change('links', (string) self::count_by_owner('links', 'link_owner', (int) $user->ID), $content),
            ],
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'target_allowed',
                    'passed' => true,
                ],
                [
                    'name'   => 'content_choice',
                    'passed' => true,
                ],
                [
                    'name'   => 'no_active_subscription',
                    'passed' => true,
                ],
            ],
        ];
    }

    /**
     * Builds the record of one member.
     *
     * @param WP_User     $user  The user.
     * @param object|null $stats A row with the transaction counts and the active memberships.
     *
     * @return array<string, mixed> The member record.
     */
    private static function record(WP_User $user, ?object $stats): array
    {
        return [
            'id'                    => (int) $user->ID,
            'login'                 => (string) $user->user_login,
            'email'                 => (string) $user->user_email,
            'first_name'            => (string) $user->first_name,
            'last_name'             => (string) $user->last_name,
            'display_name'          => (string) $user->display_name,
            'registered_at'         => MeprApiSchema::format_timestamp($user->user_registered),
            'active_membership_ids' => self::membership_ids($stats->memberships ?? ''),
            'status'                => self::status($stats),
            'custom_fields'         => self::custom_fields((int) $user->ID),
        ];
    }

    /**
     * Gets the stored member row, or computes it when the member has none yet.
     *
     * @param integer $id The user id.
     *
     * @return object|null The row, or null when it cannot be built.
     */
    private static function stats(int $id): ?object
    {
        $mepr_db = MeprDb::fetch();
        $row     = $mepr_db->table_exists($mepr_db->members) ? MeprUser::members_list_row($id) : null;

        if (empty($row)) {
            $row = MeprUser::member_data($id);
        }

        return is_object($row) ? $row : null;
    }

    /**
     * Derives the member status the way the admin members list does.
     *
     * @param object|null $stats A row with the Members list status, or with the transaction counts.
     *
     * @return string `active`, `expired` or `none`.
     */
    private static function status(?object $stats): string
    {
        if ($stats && in_array($stats->status ?? null, self::STATUSES, true)) {
            return $stats->status;
        }

        if ($stats && ((int) ($stats->active_txn_count ?? 0) > 0 || (int) ($stats->trial_txn_count ?? 0) > 0)) {
            return 'active';
        }

        return $stats && (int) ($stats->expired_txn_count ?? 0) > 0 ? 'expired' : 'none';
    }

    /**
     * Parses the stored list of active membership ids.
     *
     * @param mixed $list A comma or pipe separated list of ids.
     *
     * @return array<int, int> The ids.
     */
    private static function membership_ids($list): array
    {
        $ids = preg_split('/[,|]/', (string) $list, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_map('intval', $ids ?: [])));
    }

    /**
     * Reads the values of the registered custom profile fields.
     *
     * Checkboxes and multiselect fields are lists of the selected option values.
     * Checkboxes are stored as `option => on`, so their keys are the selection.
     *
     * @param integer $id The user id.
     *
     * @return array<string, mixed>|object Field key to value, or an empty object when there are none.
     */
    private static function custom_fields(int $id)
    {
        $fields = [];

        foreach ((new MeprUser($id))->custom_profile_fields(true) as $field) {
            $fields[(string) $field->field_key] = self::field_value(
                (string) $field->field_type,
                get_user_meta($id, $field->field_key, true)
            );
        }

        return $fields ?: (object) [];
    }

    /**
     * Reads a stored custom field value as the API returns it.
     *
     * @param string $type  The field type.
     * @param mixed  $value The stored value.
     *
     * @return string|array<int, string> The value, or the selected option values of a list field.
     */
    private static function field_value(string $type, $value)
    {
        if (in_array($type, self::OPTION_LIST_TYPES, true)) {
            return self::selected_options($type, $value);
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Lists the selected option values of a checkboxes or multiselect field.
     *
     * @param string $type  The field type.
     * @param mixed  $value The stored value.
     *
     * @return array<int, string> The selected option values.
     */
    private static function selected_options(string $type, $value): array
    {
        $value    = is_array($value) ? $value : [];
        $selected = 'checkboxes' === $type ? array_keys(array_filter($value)) : $value;

        return array_values(array_map('strval', array_filter($selected, 'is_scalar')));
    }

    /**
     * Requires a user to exist as a member of the current site.
     *
     * @param mixed          $user The user, or false when none was found.
     * @param integer|string $id   The id, login or email that was looked up.
     *
     * @return WP_User The member.
     *
     * @throws MeprApiException With `not_found` when the user is missing or not a member of this site.
     */
    private static function require_member($user, $id): WP_User
    {
        if (!$user instanceof WP_User || (is_multisite() && !is_user_member_of_blog($user->ID))) {
            self::fail(MeprApiException::NOT_FOUND, 'Member not found.', [
                'resource' => 'member',
                'id'       => $id,
            ]);
        }

        return $user;
    }

    /**
     * Loads the member a write acts on and applies the target rank rules.
     *
     * @param integer $id    The member id.
     * @param integer $actor The acting user id.
     * @param string  $cap   The meta capability the actor needs for the member.
     *
     * @return WP_User The member.
     *
     * @throws MeprApiException With `not_found`, `invalid_input` or `permission_denied` (`reason=target`).
     */
    private static function load_target(int $id, int $actor, string $cap = 'edit_user'): WP_User
    {
        $user = self::require_member(get_userdata($id), $id);

        $deleting = 'delete_user' === $cap;

        if ($deleting && (int) $user->ID === $actor) {
            self::invalid(['/id' => 'The acting user cannot delete their own account.']);
        }

        $outranks = (is_super_admin($user->ID) && !is_super_admin($actor))
            || (user_can($user, 'manage_options') && !user_can($actor, 'manage_options'));

        $protected_delete = $deleting && (
            (is_multisite() && is_super_admin($user->ID))
            || (in_array('administrator', $user->roles, true) && count(get_users([
                'role'   => 'administrator',
                'fields' => 'ID',
                'number' => 2,
            ])) < 2)
        );

        if ($outranks || $protected_delete || !user_can($actor, $cap, $user->ID)) {
            self::fail(
                MeprApiException::PERMISSION_DENIED,
                'The acting user may not change this member.',
                ['reason' => 'target']
            );
        }

        return $user;
    }

    /**
     * Validates a delete and resolves who takes over the content of the member.
     *
     * @param WP_User              $user  The member.
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array{reassign: int|null} The plan, with a null `reassign` when the content is deleted.
     *
     * @throws MeprApiException With `invalid_input` or `conflict`.
     */
    private static function plan_delete(WP_User $user, array $input): array
    {
        $reassign = isset($input['reassign']) ? (int) $input['reassign'] : null;
        $delete   = !empty($input['delete_content']);

        if (null === $reassign && !$delete) {
            self::invalid(['/' => 'Provide reassign or delete_content.']);
        }

        if (null !== $reassign && $delete) {
            self::invalid(['/' => 'Provide reassign or delete_content, not both.']);
        }

        if (null !== $reassign && ($reassign === (int) $user->ID || !get_userdata($reassign))) {
            self::invalid(['/reassign' => 'Reassign to another existing user.']);
        }

        /*
         * The admin delete screen offers only the users of the current site. On a single site every user is a member.
         */
        if (null !== $reassign && !is_user_member_of_blog($reassign)) {
            self::invalid(['/reassign' => 'Reassign to a user of this site.']);
        }

        if (self::count_active_gateway_subscriptions((int) $user->ID) > 0) {
            self::fail(
                MeprApiException::CONFLICT,
                'The member has an active gateway subscription. Cancel it first with subscriptions-cancel.',
                [
                    'reason'  => 'active_subscription',
                    'subject' => (int) $user->ID,
                ]
            );
        }

        return ['reassign' => $reassign];
    }

    /**
     * Counts the active or suspended subscriptions of a member that a gateway issued a schedule for.
     *
     * @param integer $id The member id.
     *
     * @return integer
     *
     * @throws MeprApiException With `internal_error` when the count cannot be read.
     */
    private static function count_active_gateway_subscriptions(int $id): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->mepr_subscriptions}
              WHERE user_id = %d AND status IN (%s, %s) AND subscr_id <> '' AND subscr_id NOT LIKE %s",
            $id,
            MeprSubscription::$active_str,
            MeprSubscription::$suspended_str,
            $wpdb->esc_like(MeprSubscription::$local_subscr_id_prefix) . '%'
        ));

        // A failed count must not read as zero, or the guard lets the delete through.
        if (null === $count || '' !== $wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The member could not be checked.', ['committed' => false]);
        }

        return (int) $count;
    }

    /**
     * Counts the posts or links a user owns, which the user deletion reassigns or removes.
     *
     * @param string  $table  The core table name key, `posts` or `links`.
     * @param string  $column The owner column of that table.
     * @param integer $id     The user id.
     *
     * @return integer
     */
    private static function count_by_owner(string $table, string $column, int $id): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->$table} WHERE {$column} = %d", $id));
    }

    /**
     * Counts the posts a user deletion removes when the content is not reassigned.
     *
     * Post types that `wp_delete_user()` keeps are not counted.
     *
     * @param integer $id The user id.
     *
     * @return integer
     */
    private static function count_deleted_posts(int $id): int
    {
        global $wpdb;

        $types = [];

        foreach (get_post_types([], 'objects') as $type) {
            $removes = $type->delete_with_user
                || (null === $type->delete_with_user && post_type_supports($type->name, 'author'));

            if ($removes) {
                $types[] = $type->name;
            }
        }

        $types = array_values((array) apply_filters('post_types_to_delete_with_user', $types, $id));

        if (!$types) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($types), '%s'));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author = %d AND post_type IN ({$placeholders})",
            array_merge([$id], $types)
        ));
        // phpcs:enable
    }

    /**
     * Validates a create and resolves the values it would store.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array{login: string, email: string, password: string|null, notify: bool} The plan.
     *
     * @throws MeprApiException With `invalid_input` or `conflict`.
     */
    private static function plan_create(array $input): array
    {
        $login    = (string) ($input['user_login'] ?? '');
        $email    = (string) ($input['user_email'] ?? '');
        $password = isset($input['password']) ? (string) $input['password'] : null;
        $notify   = (bool) ($input['notify'] ?? true);
        $fields   = [];

        if ('' === $login || sanitize_user($login, true) !== $login || !validate_username($login)) {
            $fields['/user_login'] = 'The login is not valid.';
        }

        if (sanitize_email($email) !== $email || !is_email($email)) {
            $fields['/user_email'] = 'A valid email is required.';
        }

        if (null !== $password && !MeprUser::validate_password_length($password)) {
            $fields['/password'] = 'The password is too long.';
        }

        if (null === $password && !$notify) {
            $fields['/password'] = 'A password is required when notify is false.';
        }

        if ($fields) {
            self::invalid($fields);
        }

        if (username_exists($login)) {
            self::duplicate('login');
        }

        if (email_exists($email)) {
            self::duplicate('email');
        }

        return [
            'login'    => $login,
            'email'    => $email,
            'password' => $password,
            'notify'   => $notify,
        ];
    }

    /**
     * Validates an update and resolves what it would change.
     *
     * Only the given keys are looked at, and a value equal to the stored one is not a change.
     *
     * @param WP_User              $user  The member.
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array{user: array<string, string>, meta: array<string, mixed>, changes: array<int, array<string, string|null>>} The plan.
     *
     * @throws MeprApiException With `invalid_input` or `conflict`.
     */
    private static function plan_update(WP_User $user, array $input): array
    {
        $plan   = [
            'user'    => [],
            'meta'    => [],
            'changes' => [],
        ];
        $fields = [];

        foreach (['user_email', 'first_name', 'last_name', 'display_name'] as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }

            $new = (string) $input[$key];
            $old = (string) $user->$key;

            if ('user_email' === $key && (sanitize_email($new) !== $new || !is_email($new))) {
                $fields['/user_email'] = 'A valid email is required.';
            }

            if ('display_name' === $key && '' === trim($new)) {
                $fields['/display_name'] = 'A display name is required.';
            }

            if ($old !== $new) {
                $plan['user'][$key] = $new;
                $plan['changes'][]  = self::change($key, $old, $new);
            }
        }

        if (isset($input['custom_fields'])) {
            $plan = self::plan_custom_fields($user, (array) $input['custom_fields'], $plan, $fields);
        }

        if ($fields) {
            self::invalid($fields);
        }

        if (isset($plan['user']['user_email'])) {
            $owner = email_exists($plan['user']['user_email']);

            if ($owner && (int) $owner !== (int) $user->ID) {
                self::duplicate('email');
            }
        }

        return $plan;
    }

    /**
     * Resolves the custom field changes of an update into the plan.
     *
     * Only registered custom fields of the member are accepted. File fields
     * cannot be set, list fields take a list of strings, and a value must be
     * one the profile form could submit for the field type.
     *
     * @param WP_User               $user   The member.
     * @param array<string, mixed>  $values Field key to the new value.
     * @param array<string, mixed>  $plan   The plan so far.
     * @param array<string, string> $errors Collects the invalid fields by JSON Pointer.
     *
     * @return array<string, mixed> The plan with the custom field changes.
     */
    private static function plan_custom_fields(WP_User $user, array $values, array $plan, array &$errors): array
    {
        $registered = [];

        foreach ((new MeprUser((int) $user->ID))->custom_profile_fields(true) as $field) {
            $registered[(string) $field->field_key] = $field;
        }

        foreach ($values as $key => $value) {
            $key     = (string) $key;
            $pointer = MeprApiSchema::pointer('/custom_fields', $key);
            $field   = $registered[$key] ?? null;

            if (null === $field) {
                $errors[$pointer] = 'Not a registered custom field.';
                continue;
            }

            $is_list = in_array($field->field_type, self::OPTION_LIST_TYPES, true);

            if ('file' === $field->field_type) {
                $errors[$pointer] = 'File fields cannot be set.';
                continue;
            }

            if ($is_list !== is_array($value)) {
                $errors[$pointer] = $is_list ? 'A list of strings is required.' : 'A string is required.';
                continue;
            }

            $type  = (string) $field->field_type;
            $error = self::custom_value_error($field, $value);

            if (null !== $error) {
                $errors[$pointer] = $error;
                continue;
            }

            $normalized = MeprUsersCtrl::normalize_custom_field_value(
                'checkboxes' === $type ? self::checkbox_selection($value) : $value,
                $type
            );
            $new        = self::field_value($type, $normalized);
            $old        = self::field_value($type, get_user_meta($user->ID, $key, true));

            if (self::same_value($old, $new)) {
                continue;
            }

            $plan['meta'][$key] = [
                'value' => $normalized,
            ];
            $plan['changes'][]  = self::change(
                'custom_fields.' . $key,
                is_array($old) ? implode(', ', $old) : $old,
                is_array($new) ? implode(', ', $new) : $new
            );
        }

        return $plan;
    }

    /**
     * Finds why a custom field value could not be stored, as the profile form could not submit it.
     *
     * An empty value clears the field and is always valid.
     *
     * @param object                   $field The registered custom field.
     * @param string|array<int, mixed> $value The submitted value.
     *
     * @return string|null The error message, or null when the value is valid.
     */
    private static function custom_value_error(object $field, $value): ?string
    {
        $type    = (string) $field->field_type;
        $options = array_map(
            static fn($option): string => (string) ((object) $option)->option_value,
            (array) ($field->options ?? [])
        );

        if (is_array($value)) {
            foreach ($value as $item) {
                if (!is_scalar($item)) {
                    return 'A list of strings is required.';
                }

                if ('' !== (string) $item && !in_array((string) $item, $options, true)) {
                    return 'Every item must be one of the field options.';
                }
            }

            return null;
        }

        $value = (string) $value;

        if ('' === $value) {
            return null;
        }

        switch ($type) {
            case 'checkbox':
                return 'on' === $value ? null : 'A checkbox takes "on" or an empty string.';
            case 'date':
                return MeprUtils::is_date(sanitize_text_field($value)) ? null : 'A valid date is required.';
            case 'email':
                return is_email($value) ? null : 'A valid email is required.';
            case 'url':
                return MeprUsersCtrl::is_valid_custom_field_url($value) ? null : 'A valid URL is required.';
            case 'dropdown':
            case 'radios':
                return in_array($value, $options, true) ? null : 'The value must be one of the field options.';
        }

        return null;
    }

    /**
     * Converts a list of selected options to the `option => on` shape the profile form submits for checkboxes.
     *
     * @param array<int, string> $selected The selected option values.
     *
     * @return array<string, string> Option value to `on`.
     */
    private static function checkbox_selection(array $selected): array
    {
        $options = array_filter(array_map('sanitize_text_field', array_map('strval', $selected)), 'strlen');

        return array_fill_keys($options, 'on');
    }

    /**
     * Stores an update plan and fires the events and hooks of an account save.
     *
     * A change to a billing detail flags the member for the once-per-request
     * gateway billing sync, as an account save does.
     *
     * @param WP_User              $user The member.
     * @param array<string, mixed> $plan The plan.
     *
     * @return void
     *
     * @throws MeprApiException With `internal_error` when a step after the save fails.
     * @throws MeprCreateException When the user cannot be saved.
     */
    private static function apply(WP_User $user, array $plan): void
    {
        $id = (int) $user->ID;

        if ($plan['user']) {
            $result = wp_update_user(['ID' => $id] + wp_slash($plan['user']));

            if (is_wp_error($result)) {
                self::fail_on_user_error($result);
            }
        }

        foreach ($plan['meta'] as $key => $field) {
            update_user_meta($id, $key, wp_slash($field['value']));
        }

        // The member is already changed, so a throw from here on is a saved member, not an unknown outcome.
        try {
            $member  = new MeprUser($id);
            $changed = array_merge(array_keys($plan['user']), array_keys($plan['meta']));

            if (array_intersect($changed, MeprUsersCtrl::billing_detail_meta_keys(MeprOptions::fetch()))) {
                MeprUsersCtrl::mark_billing_sync_needed($id);
            }

            MeprEvent::record('member-account-updated', $member);

            MeprHooks::do_action('mepr_user_account_saved', $member);
        } catch (Throwable $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The member was saved but a follow-up step failed.', [
                'committed' => true,
                'subject'   => $id,
            ]);
        }
    }

    /**
     * Throws the exception for a user write that WordPress refused.
     *
     * A login or email that was taken after the plan was made is the `conflict`
     * of a duplicate, as in the plan. Any other error is a create exception.
     *
     * @param WP_Error $error The error from wp_insert_user() or wp_update_user().
     *
     * @return void
     *
     * @throws MeprCreateException For an error other than a taken login or email, which is a `conflict` MeprApiException.
     */
    private static function fail_on_user_error(WP_Error $error): void
    {
        if (in_array($error->get_error_code(), ['existing_user_login', 'existing_user_email'], true)) {
            self::duplicate('existing_user_login' === $error->get_error_code() ? 'login' : 'email');
        }

        throw new MeprCreateException(esc_html($error->get_error_message()));
    }

    /**
     * Tells whether two field values are the same, comparing the selection of a list field regardless of order.
     *
     * @param string|array<int, string> $old The stored value.
     * @param string|array<int, string> $new The new value.
     *
     * @return boolean
     */
    private static function same_value($old, $new): bool
    {
        if (is_array($old) && is_array($new)) {
            $old = array_unique($old);
            $new = array_unique($new);

            sort($old, SORT_STRING);
            sort($new, SORT_STRING);
        }

        return $old === $new;
    }

    /**
     * Builds one `would_change` entry of a dry run.
     *
     * @param string      $field The field name.
     * @param string|null $old   The stored value, null when there is none.
     * @param string|null $new   The value after the change.
     *
     * @return array<string, string|null>
     */
    private static function change(string $field, ?string $old, ?string $new): array
    {
        return [
            'field' => $field,
            'old'   => $old,
            'new'   => $new,
        ];
    }

    /**
     * Throws a typed exception.
     *
     * @param string               $type     The error type.
     * @param string               $message  The message.
     * @param array<string, mixed> $details  The details.
     * @param Throwable|null       $previous The original cause, if any.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function fail(string $type, string $message, array $details = [], ?Throwable $previous = null): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed messages.
        throw new MeprApiException($type, $message, $details, $previous);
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

    /**
     * Throws the `conflict` exception of a login or email that is taken.
     *
     * @param string $what The taken value, `login` or `email`.
     *
     * @return void
     *
     * @throws MeprApiException Always.
     */
    private static function duplicate(string $what): void
    {
        self::fail(
            MeprApiException::CONFLICT,
            sprintf('A member with this %s already exists.', $what),
            ['reason' => 'duplicate']
        );
    }
}
