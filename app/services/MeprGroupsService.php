<?php

defined('ABSPATH') || exit;

/**
 * Business rules of the group operations.
 *
 * Reproduces the stored fields of the admin save (MeprGroupsCtrl::save_postdata)
 * for the documented field subset from an input array, without reading $_POST or
 * a nonce. Updates change only the provided keys. Every other group setting keeps
 * its model default on create and is left untouched on update. Memberships join a
 * group through memberships-update. Saving an upgrade-path group disables simultaneous
 * subscriptions on its published linked memberships.
 * Trashing or deleting a group releases its memberships, as trashing it in the
 * admin does.
 */
class MeprGroupsService
{
    public const STATUS_WRITABLE = ['publish', 'draft'];

    /*
     * Output key to JSON type. Each key is also the MeprGroup attribute that holds it.
     */
    public const FIELDS = [
        'pricing_page_disabled'         => 'boolean',
        'is_upgrade_path'               => 'boolean',
        'group_theme'                   => 'string',
        'page_button_class'             => 'string',
        'page_button_highlighted_class' => 'string',
        'page_button_disabled_class'    => 'string',
        'alternate_group_url'           => 'string',
        'use_custom_template'           => 'boolean',
        'custom_template'               => 'string',
    ];

    /*
     * Output key to the post column that holds it.
     */
    private const POST_COLUMNS = [
        'title'   => 'post_title',
        'content' => 'post_content',
        'status'  => 'post_status',
    ];

    /*
     * An id no post has, so a new model never falls back to the global post.
     */
    private const NO_POST = -1;

    /**
     * Lists groups.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     */
    public static function list(array $input): array
    {
        $query = new WP_Query([
            'post_type'      => MeprGroup::$cpt,
            'post_status'    => $input['status'] ?? 'publish',
            'posts_per_page' => (int) $input['per_page'],
            'paged'          => (int) $input['page'],
            'orderby'        => 'title' === ($input['orderby'] ?? 'id') ? 'title ID' : 'ID',
            'order'          => 'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC',
        ]);

        $items = [];
        foreach ($query->posts as $post) {
            $items[] = self::record(new MeprGroup((int) $post->ID));
        }

        return [
            'items'    => $items,
            'total'    => MeprApiSchema::list_total($query),
            'page'     => (int) $input['page'],
            'per_page' => (int) $input['per_page'],
        ];
    }

    /**
     * Gets one group by id.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The group record.
     *
     * @throws MeprApiException With `not_found` when the id is not a group.
     */
    public static function get(array $input): array
    {
        return self::record(self::load((int) $input['id']));
    }

    /**
     * Creates a group.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The group record.
     *
     * @throws MeprApiException With `invalid_input` for a rejected value or `internal_error` when the group cannot be stored.
     */
    public static function create(array $input): array
    {
        $group = new MeprGroup(self::NO_POST);

        return self::persist($group, self::plan($group, $input, true));
    }

    /**
     * Updates a group, changing only the provided keys.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The group record.
     *
     * @throws MeprApiException With `not_found`, `invalid_input` or `internal_error`.
     */
    public static function update(array $input): array
    {
        $group = self::load((int) $input['id']);

        return self::persist($group, self::plan($group, $input, false));
    }

    /**
     * Trashes a group, or deletes it permanently with `force`.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The outcome.
     *
     * @throws MeprApiException With `not_found`, `conflict` when trash is unavailable or the group is trashed, or `internal_error`.
     */
    public static function delete(array $input): array
    {
        global $wpdb;

        $group = self::load((int) $input['id']);
        $force = !empty($input['force']);
        $id    = (int) $group->ID;
        $title = (string) $group->post_title;

        self::guard_delete($group, $force);

        try {
            $done = $force ? $group->destroy() : wp_trash_post($id);
        } catch (MeprCreateException $e) {
            $done = false;
        } catch (Throwable $e) {
            /*
             * A listener can throw after the group changed, before its post cache is cleared.
             * The memberships are released before the failure is reported.
             */
            clean_post_cache($id);

            $status = get_post_status($id);

            // A failed read proves nothing, so the group counts as removed only after a successful read.
            if ('' === $wpdb->last_error && ($force ? false === $status : 'trash' === $status)) {
                $released = self::release_memberships($id);
                delete_transient('mepr_all_models_for_class_meprgroup');

                $message = $released
                    ? 'The group was removed, but a follow-up step failed.'
                    : 'The group memberships could not be released.';

                self::fail(MeprApiException::INTERNAL_ERROR, $message, [
                    'committed' => true,
                    'subject'   => $id,
                ]);
            }

            $done = false;
        }

        $deleted  = $done && !is_wp_error($done);
        $released = $deleted && self::release_memberships($id);
        delete_transient('mepr_all_models_for_class_meprgroup');

        if (!$deleted) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The group could not be deleted.', [
                'committed' => null,
                'subject'   => $id,
            ]);
        }

        if (!$released) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The group memberships could not be released.', [
                'committed' => true,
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
     * Previews a create.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     */
    public static function preview_create(array $input): array
    {
        $group = new MeprGroup(self::NO_POST);

        $changes = [];
        foreach (self::plan($group, $input, true) as $field => $new) {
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
        $group   = self::load((int) $input['id']);
        $current = self::current($group);

        $changes = [];
        $planned = self::plan($group, $input, false);
        foreach ($planned as $field => $new) {
            if ($current[$field] === $new) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'old'   => self::stringify($current[$field]),
                'new'   => self::stringify($new),
            ];
        }

        if ($planned['is_upgrade_path'] ?? $current['is_upgrade_path']) {
            foreach ($group->products() as $product) {
                if ((bool) $product->simultaneous_subscriptions) {
                    $changes[] = [
                        'field' => 'memberships.' . (int) $product->ID . '.simultaneous_subscriptions',
                        'old'   => 'true',
                        'new'   => 'false',
                    ];
                }
            }
        }

        return [
            'dry_run'      => true,
            'id'           => (int) $group->ID,
            'title'        => (string) $group->post_title,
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
        $group = self::load((int) $input['id']);
        $force = !empty($input['force']);

        self::guard_delete($group, $force);
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %d",
            MeprProduct::$group_id_str,
            $group->ID
        ));
        if ($wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The group memberships could not be read.');
        }
        $changes = [
            [
                'field' => 'status',
                'old'   => (string) $group->post_status,
                'new'   => $force ? 'deleted' : 'trash',
            ],
        ];
        foreach ($ids as $id) {
            $changes[] = [
                'field' => 'memberships.' . (int) $id . '.group_id',
                'old'   => (string) $group->ID,
                'new'   => null,
            ];
        }

        return [
            'dry_run'      => true,
            'id'           => (int) $group->ID,
            'title'        => (string) $group->post_title,
            'would_change' => $changes,
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'not_already_trashed',
                    'passed' => $force || 'trash' !== $group->post_status,
                ],
            ],
        ];
    }

    /**
     * Builds the output record of a group.
     *
     * @param MeprGroup $group The group.
     *
     * @return array<string, mixed>
     */
    public static function record(MeprGroup $group): array
    {
        return ['id' => (int) $group->ID] + self::current($group);
    }

    /**
     * Reads the documented values of a group, typed as the output schema declares them.
     *
     * @param MeprGroup $group The group.
     *
     * @return array<string, mixed> Output key to value.
     */
    private static function current(MeprGroup $group): array
    {
        $values = [];

        foreach (self::POST_COLUMNS as $key => $column) {
            $values[$key] = (string) $group->$column;
        }

        foreach (self::FIELDS as $key => $type) {
            $values[$key] = 'boolean' === $type ? (bool) $group->$key : (string) $group->$key;
        }

        return $values;
    }

    /**
     * Loads a group by id.
     *
     * @param integer $id The group id.
     *
     * @return MeprGroup
     *
     * @throws MeprApiException With `not_found` when the id is not a group.
     */
    private static function load(int $id): MeprGroup
    {
        $post = get_post($id);

        if (!$post || MeprGroup::$cpt !== $post->post_type) {
            self::fail(MeprApiException::NOT_FOUND, 'Group not found.', [
                'resource' => 'group',
                'id'       => $id,
            ]);
        }

        return new MeprGroup($id);
    }

    /**
     * Refuses a soft delete when the group cannot be moved to the trash.
     *
     * @param MeprGroup $group The group.
     * @param boolean   $force Whether the delete is permanent.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` when trash is disabled or the group is already trashed.
     */
    private static function guard_delete(MeprGroup $group, bool $force): void
    {
        if (!$force && !EMPTY_TRASH_DAYS) {
            self::fail(MeprApiException::CONFLICT, 'Trash is disabled. Use force to permanently delete the group.', [
                'reason'  => 'invalid_state',
                'subject' => (int) $group->ID,
            ]);
        }

        if (!$force && 'trash' === $group->post_status) {
            self::fail(MeprApiException::CONFLICT, 'The group is already in the trash.', [
                'reason'  => 'already_in_state',
                'subject' => (int) $group->ID,
            ]);
        }
    }

    /**
     * Releases the memberships of a group the way trashing it in the admin does.
     *
     * The admin handler reads the global `$post_type`, which only an admin screen sets, so it is set
     * for the length of the call.
     *
     * @param integer $id The group id.
     *
     * @return boolean Whether the cleanup query succeeded.
     */
    private static function release_memberships(int $id): bool
    {
        global $post_type;

        $previous = $post_type;
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $post_type = MeprGroup::$cpt;

        try {
            return false !== MeprGroupsCtrl::trash_group_remove_memberships($id);
        } finally {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            $post_type = $previous;
        }
    }

    /**
     * Stores planned values and returns the stored record.
     *
     * Mirrors the tail of the admin save: the page template meta follows the custom template setting.
     *
     * @param MeprGroup            $group  The group, loaded or new.
     * @param array<string, mixed> $values Output key to planned value.
     *
     * @return array<string, mixed>
     *
     * @throws MeprApiException|Throwable With `internal_error` when the group cannot be stored.
     */
    private static function persist(MeprGroup $group, array $values): array
    {
        foreach ($values as $key => $value) {
            $group->{self::POST_COLUMNS[$key] ?? $key} = $value;
        }

        // WordPress unslashes both post fields and metadata during storage.
        $group->rec = (object) wp_slash((array) $group->rec);

        $creating = empty($group->ID);

        try {
            $id = (int) $group->store();
        } catch (MeprCreateException $e) {
            /*
             * Once the post has an id, the post and some of its meta or linked memberships may be written.
             */
            $known = (int) $group->ID;

            self::fail(
                MeprApiException::INTERNAL_ERROR,
                'The group could not be saved.',
                $known > 0
                    ? [
                        'committed' => null,
                        'subject'   => $known,
                    ]
                    : ['committed' => false]
            );
        } catch (Throwable $e) {
            // A new post that already has an id is saved, and a retry would create a duplicate.
            if ($creating && (int) $group->ID > 0) {
                self::fail(MeprApiException::INTERNAL_ERROR, 'The group could not be saved.', [
                    'committed' => true,
                    'subject'   => (int) $group->ID,
                ]);
            }

            throw $e;
        }

        try {
            $saved = new MeprGroup($id);

            if ($saved->use_custom_template && !empty($saved->custom_template)) {
                update_post_meta($id, '_wp_page_template', $saved->custom_template);
            } elseif (apply_filters('mepr_cpt_allow_resetting_to_default_template', true, $saved)) {
                update_post_meta($id, '_wp_page_template', '');
            }

            return self::record($saved);
        } catch (Throwable $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The group could not be saved.', [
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
                MeprCptModel::all('MeprGroup', true);
            } catch (Throwable $e) {
                delete_transient('mepr_all_models_for_class_meprgroup');
            }
        }
    }

    /**
     * Works out the values an input would store.
     *
     * Runs every rule, so a preview refuses what an execution refuses.
     *
     * @param MeprGroup            $group    The current group, or a new one.
     * @param array<string, mixed> $input    The prepared input.
     * @param boolean              $creating Whether the group is new.
     *
     * @return array<string, mixed> Output key to new value.
     *
     * @throws MeprApiException With `invalid_input` for a rejected value.
     */
    private static function plan(MeprGroup $group, array $input, bool $creating): array
    {
        $errors = [];
        $values = [];

        if (array_key_exists('title', $input)) {
            $values['title'] = (string) $input['title'];

            if ('' === $values['title']) {
                $errors['/title'] = 'The title cannot be empty.';
            }
        }

        if (array_key_exists('content', $input)) {
            $values['content'] = wp_kses_post((string) $input['content']);
        }

        foreach (self::FIELDS as $key => $type) {
            if (array_key_exists($key, $input)) {
                $values[$key] = 'boolean' === $type ? (bool) $input[$key] : (string) $input[$key];
            }
        }

        $themes = MeprGroup::group_themes(false, true);

        if (isset($values['group_theme']) && !in_array($values['group_theme'], $themes, true)) {
            $errors['/group_theme'] = 'Unknown group theme.';
        }

        if (!empty($values['alternate_group_url']) && !MeprUtils::is_url($values['alternate_group_url'])) {
            $errors['/alternate_group_url'] = 'The alternate group URL must be a URL.';
        }

        $custom = $values['use_custom_template'] ?? (bool) $group->use_custom_template;
        $name   = $values['custom_template'] ?? (string) $group->custom_template;
        $asked  = isset($values['use_custom_template']) || isset($values['custom_template']);

        if ($asked && $custom && '' === $name) {
            $errors['/custom_template'] = 'A custom template needs a template name.';
        }

        if ($errors) {
            self::invalid($errors);
        }

        $status = $input['status'] ?? ($creating ? 'publish' : null);

        if (null !== $status && ($creating || $status !== $group->post_status)) {
            $values['status'] = (string) $status;
        }

        return $values;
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
