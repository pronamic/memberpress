<?php

defined('ABSPATH') || exit;

/**
 * Business rules of the reminder operations.
 *
 * Reproduces the stored fields of the admin save (MeprRemindersCtrl::save_postdata)
 * for the documented field subset from an input array, without reading $_POST or a
 * nonce. Updates change only the provided keys, and the per reminder emails are
 * never touched. Reminders whose trigger event is not a core event belong to an
 * add-on that shares the post type, so they are neither read nor written here.
 */
class MeprRemindersService
{
    /*
     * Output key to type. Each key is also the MeprReminder attribute that holds it.
     */
    public const FIELDS = [
        'trigger_length'   => 'integer',
        'trigger_interval' => 'string',
        'trigger_timing'   => 'string',
        'trigger_event'    => 'string',
        'filter_products'  => 'boolean',
        'products'         => 'array',
    ];

    /*
     * An id no post has, so a new model never falls back to the global post.
     */
    public const NO_POST = -1;

    /**
     * Lists reminders.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     */
    public static function list(array $input): array
    {
        $query = new WP_Query([
            'post_type'      => MeprReminder::$cpt,
            'post_status'    => $input['status'] ?? 'publish',
            'posts_per_page' => (int) $input['per_page'],
            'paged'          => (int) $input['page'],
            'orderby'        => 'title' === ($input['orderby'] ?? 'id') ? 'title ID' : 'ID',
            'order'          => 'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC',
            'meta_query'     => [
                [
                    'key'     => MeprReminder::$trigger_event_str,
                    'value'   => self::core_events(),
                    'compare' => 'IN',
                ],
            ],
        ]);

        $items = [];
        foreach ($query->posts as $post) {
            $items[] = self::record(new MeprReminder((int) $post->ID));
        }

        return [
            'items'    => $items,
            'total'    => MeprApiSchema::list_total($query),
            'page'     => (int) $input['page'],
            'per_page' => (int) $input['per_page'],
        ];
    }

    /**
     * Gets one reminder by id.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The reminder record.
     *
     * @throws MeprApiException With `not_found` when the id is not a core reminder.
     */
    public static function get(array $input): array
    {
        return self::record(self::load((int) $input['id']));
    }

    /**
     * Creates a reminder.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The reminder record.
     *
     * @throws MeprApiException With `invalid_input` for a rejected value or `internal_error` when the reminder cannot be stored.
     */
    public static function create(array $input): array
    {
        $reminder             = new MeprReminder(self::NO_POST);
        $reminder->post_title = '';

        return self::persist($reminder, self::plan($reminder, $input));
    }

    /**
     * Updates a reminder, changing only the provided keys.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The reminder record.
     *
     * @throws MeprApiException With `not_found`, `invalid_input` or `internal_error`.
     */
    public static function update(array $input): array
    {
        $reminder = self::load((int) $input['id']);

        return self::persist($reminder, self::plan($reminder, $input));
    }

    /**
     * Trashes a reminder, or deletes it permanently with `force`.
     *
     * The controller unschedules the reminder cron on trash and delete only when
     * the global `$post_type` names the reminder post type, which an admin screen
     * sets, so it is set for the length of the call.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The outcome.
     *
     * @throws MeprApiException With `not_found`, `conflict` when trash is unavailable or the reminder is trashed, or `internal_error`.
     */
    public static function delete(array $input): array
    {
        global $post_type;

        $reminder = self::load((int) $input['id']);
        $force    = !empty($input['force']);
        $id       = (int) $reminder->ID;
        $title    = (string) $reminder->post_title;

        self::guard_delete($reminder, $force);

        $previous = $post_type;
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $post_type = MeprReminder::$cpt;

        try {
            $done = $force ? $reminder->destroy() : wp_trash_post($id);
        } catch (MeprCreateException $e) {
            $done = false;
        } finally {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            $post_type = $previous;

            // The cached reminder list must not hold the removed one. Dropping it cannot fail the way a refresh can.
            delete_transient('mepr_all_models_for_class_meprreminder');
        }

        if (!$done || is_wp_error($done)) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The reminder could not be deleted.', [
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
     * Previews a create.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The dry run result.
     */
    public static function preview_create(array $input): array
    {
        $reminder = new MeprReminder(self::NO_POST);
        $planned  = self::plan($reminder, $input);
        $changes  = [];
        foreach ($planned as $field => $new) {
            $changes[] = [
                'field' => $field,
                'old'   => null,
                'new'   => self::stringify($new),
            ];
        }

        $changes[] = [
            'field' => 'title',
            'old'   => null,
            'new'   => self::next_title($reminder, $planned),
        ];
        $changes[] = [
            'field' => 'status',
            'old'   => null,
            'new'   => 'publish',
        ];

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
        $reminder = self::load((int) $input['id']);
        $current  = self::current($reminder);

        $planned = self::plan($reminder, $input);
        $changes = [];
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

        $title = self::next_title($reminder, $planned);
        if ($title !== (string) $reminder->post_title) {
            $changes[] = [
                'field' => 'title',
                'old'   => (string) $reminder->post_title,
                'new'   => $title,
            ];
        }

        return [
            'dry_run'      => true,
            'id'           => (int) $reminder->ID,
            'title'        => (string) $reminder->post_title,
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
        $reminder = self::load((int) $input['id']);
        $force    = !empty($input['force']);

        self::guard_delete($reminder, $force);

        return [
            'dry_run'      => true,
            'id'           => (int) $reminder->ID,
            'title'        => (string) $reminder->post_title,
            'would_change' => [
                [
                    'field' => 'status',
                    'old'   => (string) $reminder->post_status,
                    'new'   => $force ? 'deleted' : 'trash',
                ],
            ],
            'checks'       => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'not_already_trashed',
                    'passed' => $force || 'trash' !== $reminder->post_status,
                ],
            ],
        ];
    }

    /**
     * Builds the output record of a reminder.
     *
     * @param MeprReminder $reminder The reminder.
     *
     * @return array<string, mixed>
     */
    public static function record(MeprReminder $reminder): array
    {
        return [
            'id'     => (int) $reminder->ID,
            'title'  => (string) $reminder->post_title,
            'status' => (string) $reminder->post_status,
        ] + self::current($reminder);
    }

    /**
     * Reads the documented values of a reminder, typed as the output schema declares them.
     *
     * @param MeprReminder $reminder The reminder.
     *
     * @return array<string, mixed> Output key to value.
     */
    private static function current(MeprReminder $reminder): array
    {
        $values = [];

        foreach (self::FIELDS as $key => $type) {
            if ('array' === $type) {
                $values[$key] = self::ints($reminder->$key);
            } elseif ('integer' === $type) {
                $values[$key] = (int) $reminder->$key;
            } elseif ('boolean' === $type) {
                $values[$key] = (bool) $reminder->$key;
            } else {
                $values[$key] = (string) $reminder->$key;
            }
        }

        return $values;
    }

    /**
     * Gets the trigger events core owns.
     *
     * @return array<int, string>
     */
    private static function core_events(): array
    {
        return (new MeprReminder(self::NO_POST))->trigger_events;
    }

    /**
     * Loads a core reminder by id.
     *
     * @param integer $id The reminder id.
     *
     * @return MeprReminder
     *
     * @throws MeprApiException With `not_found` when the id is not a reminder core owns.
     */
    private static function load(int $id): MeprReminder
    {
        $post = get_post($id);

        if (
            !$post
            || MeprReminder::$cpt !== $post->post_type
            || !in_array(get_post_meta($id, MeprReminder::$trigger_event_str, true), self::core_events(), true)
        ) {
            self::fail(MeprApiException::NOT_FOUND, 'Reminder not found.', [
                'resource' => 'reminder',
                'id'       => $id,
            ]);
        }

        return new MeprReminder($id);
    }

    /**
     * Refuses a soft delete when the reminder cannot be moved to the trash.
     *
     * @param MeprReminder $reminder The reminder.
     * @param boolean      $force    Whether the delete is permanent.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` when trash is disabled or the reminder is already trashed.
     */
    private static function guard_delete(MeprReminder $reminder, bool $force): void
    {
        if (!$force && !EMPTY_TRASH_DAYS) {
            self::fail(MeprApiException::CONFLICT, 'Trash is disabled. Use force to permanently delete the reminder.', [
                'reason'  => 'invalid_state',
                'subject' => (int) $reminder->ID,
            ]);
        }

        if (!$force && 'trash' === $reminder->post_status) {
            self::fail(MeprApiException::CONFLICT, 'The reminder is already in the trash.', [
                'reason'  => 'already_in_state',
                'subject' => (int) $reminder->ID,
            ]);
        }
    }

    /**
     * Stores planned values and returns the stored record.
     *
     * The model stores the metadata and generates the title from the trigger, as the admin save does.
     * A title that was customised is kept.
     *
     * @param MeprReminder         $reminder The reminder, loaded or new.
     * @param array<string, mixed> $values   Attribute to planned value.
     *
     * @return array<string, mixed>
     *
     * @throws MeprApiException|Throwable With `internal_error` when the reminder cannot be stored.
     */
    private static function persist(MeprReminder $reminder, array $values): array
    {
        $custom_title = self::custom_title($reminder);

        foreach ($values as $key => $value) {
            $reminder->$key = 'products' === $key ? array_map('strval', $value) : $value;
        }

        // WordPress unslashes post fields and metadata during storage.
        $reminder->rec = (object) wp_slash((array) $reminder->rec);

        /*
         * The model keeps the stored title when the request carries one. The request
         * is restored once the reminder is stored.
         */
        $requested = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ('' !== $custom_title) {
            $_REQUEST['post_title'] = $custom_title;
        } else {
            unset($_REQUEST['post_title']);
        }

        $creating = empty($reminder->ID);

        try {
            $id = (int) $reminder->store();
        } catch (MeprCreateException $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The reminder could not be saved.', ['committed' => false]);
        } catch (Throwable $e) {
            // A new post that already has an id is saved, and a retry would create a duplicate.
            if ($creating && (int) $reminder->ID > 0) {
                self::fail(MeprApiException::INTERNAL_ERROR, 'The reminder could not be saved.', [
                    'committed' => true,
                    'subject'   => (int) $reminder->ID,
                ]);
            }

            throw $e;
        } finally {
            $_REQUEST = $requested;
        }

        try {
            // The model sets the generated title with direct SQL, so the cached post is stale.
            clean_post_cache($id);
            MeprCptModel::all('MeprReminder', true);
            $saved = new MeprReminder($id);
            MeprHooks::do_action('mepr_reminder_save_meta', $saved);

            return self::record($saved);
        } catch (Throwable $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The reminder could not be saved.', [
                'committed' => true,
                'subject'   => $id,
            ]);
        }
    }

    /**
     * Gets the stored title of a reminder when it is not the one its trigger generates.
     *
     * @param MeprReminder $reminder The reminder, before any change.
     *
     * @return string The title, or an empty string for a new reminder or a generated title.
     */
    private static function custom_title(MeprReminder $reminder): string
    {
        $title = (string) $reminder->post_title;

        if (!$reminder->ID) {
            return '';
        }

        if (metadata_exists('post', (int) $reminder->ID, '_mepr_reminder_title_generated')) {
            $generated = get_post_meta((int) $reminder->ID, '_mepr_reminder_title_generated', true);
            return '' !== $generated && $generated === $title ? '' : $title;
        }

        // Legacy records have no provenance. Compare installed translations before preserving the title.
        if ($reminder->generated_title() === $title) {
            return '';
        }
        foreach (array_unique(array_merge(['en_US'], get_available_languages())) as $locale) {
            if (!switch_to_locale($locale)) {
                continue;
            }
            try {
                $generated = $reminder->generated_title();
            } finally {
                restore_previous_locale();
            }
            if ($generated === $title) {
                return '';
            }
        }

        return $title;
    }

    /**
     * Works out the title a reminder has after planned values are stored.
     *
     * @param MeprReminder         $reminder The reminder, before any change.
     * @param array<string, mixed> $values   Attribute to planned value.
     *
     * @return string
     */
    private static function next_title(MeprReminder $reminder, array $values): string
    {
        $title = self::custom_title($reminder);
        if ('' !== $title) {
            return $title;
        }

        $next = new MeprReminder($reminder->ID ? (int) $reminder->ID : self::NO_POST);
        foreach (['trigger_length', 'trigger_interval', 'trigger_timing', 'trigger_event'] as $key) {
            if (isset($values[$key])) {
                $next->$key = $values[$key];
            }
        }

        return $next->generated_title();
    }

    /**
     * Works out the values an input would store.
     *
     * Runs every rule, so a preview refuses what an execution refuses. The products are stored
     * only while the filter is on, as the admin save does.
     *
     * @param MeprReminder         $reminder The current reminder, or a new one.
     * @param array<string, mixed> $input    The prepared input.
     *
     * @return array<string, mixed> Attribute to new value.
     *
     * @throws MeprApiException With `invalid_input` for a rejected value.
     */
    private static function plan(MeprReminder $reminder, array $input): array
    {
        $errors = [];
        $values = [];

        foreach (self::FIELDS as $key => $type) {
            if (!array_key_exists($key, $input)) {
                continue;
            }

            if ('array' === $type) {
                $values[$key] = array_values(array_unique(self::ints($input[$key])));
            } elseif ('integer' === $type) {
                $values[$key] = (int) $input[$key];
            } elseif ('boolean' === $type) {
                $values[$key] = (bool) $input[$key];
            } else {
                $values[$key] = (string) $input[$key];
            }
        }

        foreach ($values['products'] ?? [] as $product_id) {
            if (MeprProduct::$cpt !== get_post_type($product_id)) {
                $errors['/products'] = 'Every product must be the id of a membership.';
                break;
            }
        }

        if ((int) $reminder->ID <= 0 || isset($values['trigger_timing']) || isset($values['trigger_event'])) {
            $timing = $values['trigger_timing'] ?? $reminder->trigger_timing;
            $event  = $values['trigger_event'] ?? $reminder->trigger_event;
            $pair   = "{$timing}_{$event}";

            if (!array_key_exists($pair, MeprReminder::trigger_options())) {
                $errors['/trigger_event'] = 'This trigger event is not offered with this trigger timing.';
            }
        }

        $filter   = $values['filter_products'] ?? (bool) $reminder->filter_products;
        $products = $values['products'] ?? self::ints($reminder->products);

        if ($filter && !$products) {
            $errors['/filter_products'] = 'Filtering by membership needs at least one product.';
        }

        if ($errors) {
            self::invalid($errors);
        }

        if (!$filter && $products) {
            $values['products'] = [];
        }

        return $values;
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
     * Converts a value to the string a dry run reports.
     *
     * @param mixed $value The value.
     *
     * @return string
     */
    private static function stringify($value): string
    {
        if (is_array($value)) {
            return implode(',', $value);
        }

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
