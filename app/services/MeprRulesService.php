<?php

defined('ABSPATH') || exit;

/**
 * Business rules of the rule operations.
 *
 * Reproduces the stored fields and the access conditions of the admin save
 * (MeprRulesCtrl::save_postdata) from an input array, without reading $_POST
 * or a nonce. Updates change only the provided keys and replace the access
 * conditions of only the provided kinds. A rule that needs content is never
 * left published without it. Every write rebuilds the cached rule list that
 * content protection reads, because the admin refreshes it only inside
 * wp-admin.
 */
class MeprRulesService
{
    public const STATUS_WRITABLE = ['publish', 'draft'];

    /*
     * Input key => access condition type.
     */
    public const ACCESS_FIELDS = [
        'authorized_memberships'  => 'membership',
        'authorized_members'      => 'member',
        'authorized_roles'        => 'role',
        'authorized_capabilities' => 'capability',
    ];

    /*
     * Input key => attribute of the model, or the post column for the title.
     */
    private const FIELDS = [
        'title'                 => 'post_title',
        'rule_type'             => 'mepr_type',
        'rule_content'          => 'mepr_content',
        'is_rule_content_regex' => 'is_mepr_content_regexp',
        'drip_enabled'          => 'drip_enabled',
        'drip_amount'           => 'drip_amount',
        'drip_unit'             => 'drip_unit',
        'drip_after'            => 'drip_after',
        'drip_after_fixed'      => 'drip_after_fixed',
        'expires_enabled'       => 'expires_enabled',
        'expires_amount'        => 'expires_amount',
        'expires_unit'          => 'expires_unit',
        'expires_after'         => 'expires_after',
        'expires_after_fixed'   => 'expires_after_fixed',
        'unauth_excerpt_type'   => 'unauth_excerpt_type',
        'unauth_excerpt_size'   => 'unauth_excerpt_size',
        'unauth_message_type'   => 'unauth_message_type',
        'unauth_message'        => 'unauth_message',
        'unauth_login'          => 'unauth_login',
    ];

    private const BOOLEAN_ATTRIBUTES = ['is_mepr_content_regexp', 'drip_enabled', 'expires_enabled'];

    private const INTEGER_ATTRIBUTES = ['drip_amount', 'expires_amount', 'unauth_excerpt_size'];

    private const UNPUBLISHED_PROTECTED = ['publish', 'pending', 'future'];

    /*
     * Rule types whose content `get_matched_content()` can resolve.
     */
    private const COVERABLE_TYPES = '#^(all|category|tag)$|^(all|single|parent)_|^tax_.+\|\|cpt_#';

    /*
     * An id no post has, so a new model never falls back to the global post.
     */
    public const NO_POST = -1;

    /**
     * Lists rules.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The list envelope.
     */
    public static function list(array $input): array
    {
        $args = [
            'post_type'              => MeprRule::$cpt,
            'post_status'            => 'any',
            'posts_per_page'         => (int) $input['per_page'],
            'paged'                  => (int) $input['page'],
            'orderby'                => 'title' === ($input['orderby'] ?? 'id') ? 'title ID' : 'ID',
            'order'                  => 'desc' === ($input['order'] ?? 'asc') ? 'DESC' : 'ASC',
            'update_post_term_cache' => false,
        ];

        if (isset($input['rule_type'])) {
            $args['meta_query'] = [
                [
                    'key'   => MeprRule::$mepr_type_str,
                    'value' => $input['rule_type'],
                ],
            ];
        }

        if (isset($input['membership_id'])) {
            $args['post__in'] = self::rule_ids_of_membership((int) $input['membership_id']) ?: [0];
        }

        $query      = new WP_Query($args);
        $conditions = self::conditions_for(wp_list_pluck($query->posts, 'ID'));

        $items = [];
        foreach ($query->posts as $post) {
            $items[] = self::record(new MeprRule((int) $post->ID), $conditions[(int) $post->ID] ?? []);
        }

        return [
            'items'    => $items,
            'total'    => MeprApiSchema::list_total($query),
            'page'     => (int) $input['page'],
            'per_page' => (int) $input['per_page'],
        ];
    }

    /**
     * Gets one rule by id.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The rule record.
     *
     * @throws MeprApiException With `not_found` when the id is not a rule.
     */
    public static function get(array $input): array
    {
        return self::read((int) $input['id']);
    }

    /**
     * Creates a rule.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The rule record.
     *
     * @throws MeprApiException|Throwable With `invalid_input` for a value the admin form could not submit, or `internal_error` on failure.
     */
    public static function create(array $input): array
    {
        $rule = new MeprRule(self::NO_POST);
        $plan = self::plan($rule, $input, true);

        self::apply($rule, $plan['values']);

        // The title is explicit, so the admin script must never generate one over it.
        $rule->auto_gen_title = false;

        // Saved as a draft first, so the rule never protects content before its meta and access exist.
        $status            = (string) $rule->post_status;
        $rule->post_status = 'draft';

        $copy = self::slashed($rule);

        try {
            $id = (int) $copy->store();
        } catch (MeprCreateException $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The rule could not be saved.', ['committed' => false]);
        } catch (Throwable $e) {
            // A new post that already has an id is saved, and a retry would create a duplicate.
            if ((int) $copy->ID > 0) {
                self::fail(MeprApiException::INTERNAL_ERROR, 'The rule could not be saved.', [
                    'committed' => true,
                    'subject'   => (int) $copy->ID,
                ]);
            }

            throw $e;
        }

        $committed = true;

        self::guard_follow_up($id, $committed, function () use ($id, $plan, $status, &$committed): void {
            self::store_access($id, $plan['access'], $committed);

            if ('draft' !== $status) {
                self::publish($id);
            }
        });

        self::refresh_cache();

        return self::read_saved($id, true);
    }

    /**
     * Updates a rule, changing only the provided keys.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The rule record.
     *
     * @throws MeprApiException With `not_found`, `invalid_input` or `internal_error`.
     */
    public static function update(array $input): array
    {
        $rule = self::load((int) $input['id']);
        $plan = self::plan($rule, $input, false);
        $id   = (int) $rule->ID;

        $committed   = false;
        $post_fields = array_intersect_key($plan['values'], array_flip(['post_title', 'post_status']));

        // Publishing waits for the meta and access, so the rule never protects content without them.
        $publish = 'publish' === ($post_fields['post_status'] ?? null);
        if ($publish) {
            unset($post_fields['post_status']);
        }

        if ($post_fields) {
            $updated = wp_update_post(wp_slash(['ID' => $id] + $post_fields), true);

            if (empty($updated) || is_wp_error($updated)) {
                self::fail(MeprApiException::INTERNAL_ERROR, 'The rule could not be saved.', ['committed' => false]);
            }
            $committed = true;
        }

        $title_given = isset($plan['values']['post_title']);

        if ($title_given || array_diff_key($plan['values'], $post_fields)) {
            self::apply($rule, $plan['values']);

            // The title is explicit, so the admin script must never generate one over it.
            if ($title_given) {
                $rule->auto_gen_title = false;
            }

            $rule->store_meta();
            $committed = true;
        }

        self::guard_follow_up($id, $committed, function () use ($id, $plan, $publish, &$committed): void {
            self::store_access($id, $plan['access'], $committed);

            if ($publish) {
                self::publish($id);
            }
        });

        self::refresh_cache();

        return self::read_saved($id, $committed || $publish);
    }

    /**
     * Publishes a draft rule whose meta and access are stored.
     *
     * @param integer $id The rule id.
     *
     * @return void
     *
     * @throws MeprApiException With `internal_error` when the rule cannot be published.
     */
    private static function publish(int $id): void
    {
        $updated = wp_update_post(
            [
                'ID'          => $id,
                'post_status' => 'publish',
            ],
            true
        );

        if (empty($updated) || is_wp_error($updated)) {
            self::fail(
                MeprApiException::INTERNAL_ERROR,
                'The rule was saved as a draft but could not be published.',
                [
                    'committed' => true,
                    'subject'   => $id,
                ]
            );
        }
    }

    /**
     * Trashes a rule, or deletes it permanently with `force`.
     *
     * @param array<string, mixed> $input The prepared input.
     *
     * @return array<string, mixed> The outcome.
     *
     * @throws MeprApiException With `not_found`, `conflict` when trash is unavailable, or `internal_error` on failure.
     */
    public static function delete(array $input): array
    {
        $rule  = self::load((int) $input['id']);
        $force = !empty($input['force']);
        $id    = (int) $rule->ID;
        $title = (string) $rule->post_title;

        self::guard_delete($rule, $force);

        try {
            if ($force) {
                try {
                    $done = $rule->destroy();
                } catch (MeprCreateException $e) {
                    $done = false;
                }
            } else {
                $done = wp_trash_post($id);
            }
        } finally {
            // A listener that throws must not leave the cached rule list holding the deleted rule.
            self::refresh_cache();
        }

        if (!$done || is_wp_error($done)) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The rule could not be deleted.', [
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
        $rule = new MeprRule(self::NO_POST);

        return self::preview_plan($rule, self::plan($rule, $input, true), true);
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
        $rule = self::load((int) $input['id']);

        return self::preview_plan($rule, self::plan($rule, $input, false), false);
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
        $rule  = self::load((int) $input['id']);
        $force = !empty($input['force']);

        self::guard_delete($rule, $force);

        return [
            'dry_run'         => true,
            'id'              => (int) $rule->ID,
            'title'           => (string) $rule->post_title,
            'would_change'    => [
                [
                    'field' => 'status',
                    'old'   => (string) $rule->post_status,
                    'new'   => $force ? null : 'trash',
                ],
            ],
            'checks'          => [
                [
                    'name'   => 'exists',
                    'passed' => true,
                ],
                [
                    'name'   => 'not_already_trashed',
                    'passed' => $force || 'trash' !== $rule->post_status,
                ],
            ],
            'matched_content' => self::matched_content($rule),
        ];
    }

    /**
     * Builds the output record of a rule.
     *
     * @param MeprRule                         $rule       The rule.
     * @param array<string, array<int, mixed>> $conditions The access condition values by type.
     *
     * @return array<string, mixed>
     */
    public static function record(MeprRule $rule, array $conditions): array
    {
        $other = [];

        $other_conditions = array_diff_key(
            $conditions,
            array_flip(array_merge(self::ACCESS_FIELDS, ['login_state']))
        );

        foreach ($other_conditions as $type => $values) {
            foreach ($values as $condition) {
                $other[] = [
                    'type'      => (string) $type,
                    'condition' => (string) $condition,
                ];
            }
        }

        $record = [
            'id'                      => (int) $rule->ID,
            'title'                   => (string) $rule->post_title,
            'status'                  => (string) $rule->post_status,
            'rule_type'               => (string) $rule->mepr_type,
            'rule_content'            => (string) $rule->mepr_content,
            'is_rule_content_regex'   => (bool) $rule->is_mepr_content_regexp,
            'authorized_memberships'  => array_map('intval', $conditions['membership'] ?? []),
            'authorized_members'      => array_map('strval', $conditions['member'] ?? []),
            'authorized_roles'        => array_map('strval', $conditions['role'] ?? []),
            'authorized_capabilities' => array_map('strval', $conditions['capability'] ?? []),
            'authorized_login_state'  => array_map('strval', $conditions['login_state'] ?? []),
            'other_conditions'        => $other,
        ];

        foreach (self::FIELDS as $key => $attribute) {
            if (!isset($record[$key])) {
                $value        = $rule->$attribute;
                $record[$key] = in_array($attribute, self::BOOLEAN_ATTRIBUTES, true)
                    ? (bool) $value
                    : (in_array($attribute, self::INTEGER_ATTRIBUTES, true) ? (int) $value : (string) $value);
            }
        }

        return $record;
    }

    /**
     * Reads a stored rule as an output record.
     *
     * @param integer $id The rule id.
     *
     * @return array<string, mixed>
     *
     * @throws MeprApiException With `not_found` when the id is not a rule.
     */
    private static function read(int $id): array
    {
        $conditions = self::conditions_for([$id]);

        return self::record(self::load($id), $conditions[$id] ?? []);
    }

    /**
     * Reads a rule after a write, reporting the write when the read fails.
     *
     * @param integer $id        The rule id.
     * @param boolean $committed Whether a write succeeded.
     *
     * @return array<string, mixed> The rule record.
     *
     * @throws MeprApiException With `internal_error` when the rule cannot be read back.
     */
    private static function read_saved(int $id, bool $committed): array
    {
        try {
            return self::read($id);
        } catch (Throwable $e) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'The rule was saved but could not be read.', [
                'committed' => $committed,
                'subject'   => $id,
            ]);
        }
    }

    /**
     * Loads a rule by id.
     *
     * @param integer $id The rule id.
     *
     * @return MeprRule
     *
     * @throws MeprApiException With `not_found` when the id is not a rule.
     */
    private static function load(int $id): MeprRule
    {
        $post = get_post($id);

        if (!$post || MeprRule::$cpt !== $post->post_type) {
            self::fail(MeprApiException::NOT_FOUND, 'Rule not found.', [
                'resource' => 'rule',
                'id'       => $id,
            ]);
        }

        return new MeprRule($id);
    }

    /**
     * Refuses a soft delete when the rule cannot be moved to the trash.
     *
     * @param MeprRule $rule  The rule.
     * @param boolean  $force Whether the delete is permanent.
     *
     * @return void
     *
     * @throws MeprApiException With `conflict` when trash is disabled or the rule is already trashed.
     */
    private static function guard_delete(MeprRule $rule, bool $force): void
    {
        if (!$force && !EMPTY_TRASH_DAYS) {
            self::fail(MeprApiException::CONFLICT, 'Trash is disabled. Use force to permanently delete the rule.', [
                'reason'  => 'invalid_state',
                'subject' => (int) $rule->ID,
            ]);
        }

        if (!$force && 'trash' === $rule->post_status) {
            self::fail(MeprApiException::CONFLICT, 'The rule is already in the trash.', [
                'reason'  => 'already_in_state',
                'subject' => (int) $rule->ID,
            ]);
        }
    }

    /**
     * Works out the values and access conditions an input would store.
     *
     * Runs every rule and check, so a preview refuses what an execution refuses.
     *
     * @param MeprRule             $rule     The current rule, or a new one.
     * @param array<string, mixed> $input    The prepared input.
     * @param boolean              $creating Whether the rule is new.
     *
     * @return array{values: array<string, mixed>, access: array<string, array<int, string>>}
     *
     * @throws MeprApiException With `invalid_input` listing every field that fails.
     */
    private static function plan(MeprRule $rule, array $input, bool $creating): array
    {
        $values = [];
        foreach (self::FIELDS as $key => $attribute) {
            if (array_key_exists($key, $input)) {
                $values[$attribute] = 'unauth_message' === $attribute ? wp_kses_post($input[$key]) : $input[$key];
            }
        }

        $errors = self::plan_content($rule, $values, $input);

        $typeless = !$creating && !metadata_exists('post', $rule->ID, MeprRule::$mepr_type_str);

        if ($typeless && !array_key_exists('rule_type', $input)) {
            $errors['/rule_type'] = 'The rule has no type yet. Send the rule type.';
        }

        $values = array_merge($values, self::partial_content($rule, $values));

        foreach (['drip', 'expires'] as $prefix) {
            $errors += self::check_schedule($rule, $values, $prefix);
        }

        $access = [];
        foreach (self::ACCESS_FIELDS as $key => $type) {
            if (array_key_exists($key, $input)) {
                $access[$type] = array_values(array_unique(array_map('strval', $input[$key])));
                $errors       += self::check_access($key, $type, $access[$type]);
            }
        }

        $status  = self::plan_status($rule, $values, $input, $creating);
        $errors += $status['errors'];

        if ($errors) {
            self::invalid($errors);
        }

        return [
            'values' => $values + $status['values'],
            'access' => $access,
        ];
    }

    /**
     * Checks the title, the type and the content of a rule.
     *
     * Content that the query behind the covered content count would read unsafely is refused, and so is a
     * regular expression that does not compile, since a rule whose pattern never matches protects nothing.
     * Changing the type of a rule that has content needs new content, since the new type reads it differently.
     *
     * @param MeprRule             $rule   The current rule, or a new one.
     * @param array<string, mixed> $values The planned values.
     * @param array<string, mixed> $input  The prepared input.
     *
     * @return array<string, string> JSON Pointer path to message.
     */
    private static function plan_content(MeprRule $rule, array $values, array $input): array
    {
        $errors  = [];
        $type    = (string) self::planned($rule, $values, 'mepr_type');
        $content = (string) self::planned($rule, $values, 'mepr_content');
        $regex   = (bool) self::planned($rule, $values, 'is_mepr_content_regexp');

        if (isset($values['post_title']) && '' === $values['post_title']) {
            $errors['/title'] = 'The title cannot be empty.';
        }

        if (array_key_exists('rule_type', $input) && !array_key_exists($type, MeprRule::get_types())) {
            $errors['/rule_type'] = 'Unknown rule type.';
        }

        if ([] === array_intersect_key($input, array_flip(['rule_type', 'rule_content', 'is_rule_content_regex']))) {
            return $errors;
        }

        if (
            '' !== (string) $rule->mepr_content && $type !== $rule->mepr_type && 'partial' !== $type
            && !array_key_exists('rule_content', $input)
        ) {
            $errors['/rule_content'] = 'Send the content too when the rule type changes.';
        } elseif (self::lists_exclusions($type) && !self::exclusions_valid($content)) {
            $errors['/rule_content'] = 'Content must be a comma separated list of post ids.';
        } elseif ('custom' === $type && $regex && !self::is_regex($content)) {
            $errors['/rule_content'] = 'Content is not a valid regular expression.';
        } elseif ('' !== $content && !self::content_exists($type, $content)) {
            $errors['/rule_content'] = 'Content must be an existing post or term of the rule type.';
        }

        return $errors;
    }

    /**
     * Clears the content of a partial rule, as the admin save does.
     *
     * @param MeprRule             $rule   The current rule, or a new one.
     * @param array<string, mixed> $values The planned values.
     *
     * @return array<string, string>
     */
    private static function partial_content(MeprRule $rule, array $values): array
    {
        $clear = 'partial' === self::planned($rule, $values, 'mepr_type')
            && '' !== (string) self::planned($rule, $values, 'mepr_content');

        return $clear ? ['mepr_content' => ''] : [];
    }

    /**
     * Checks the base and the fixed date of a drip or an expiration.
     *
     * @param MeprRule             $rule   The current rule, or a new one.
     * @param array<string, mixed> $values The planned values.
     * @param string               $prefix Either `drip` or `expires`.
     *
     * @return array<string, string> JSON Pointer path to message.
     */
    private static function check_schedule(MeprRule $rule, array $values, string $prefix): array
    {
        $errors = [];
        $after  = (string) self::planned($rule, $values, $prefix . '_after');
        $fixed  = (string) self::planned($rule, $values, $prefix . '_after_fixed');

        if (array_key_exists($prefix . '_after', $values) && !in_array($after, $rule->drip_expire_afters, true)) {
            $is_membership = ctype_digit($after) && (int) $after > 0 && MeprProduct::$cpt === get_post_type(
                (int) $after
            );

            if (!$is_membership) {
                $errors['/' . $prefix . '_after'] = 'Use registers, fixed, rule-products or the id of a membership.';
            }
        }

        $touched = array_intersect_key($values, array_flip([
            $prefix . '_enabled',
            $prefix . '_after',
            $prefix . '_after_fixed',
        ]));

        $enabled = (bool) self::planned($rule, $values, $prefix . '_enabled');

        if ($touched && 'fixed' === $after && $enabled && !self::is_date($fixed)) {
            $errors['/' . $prefix . '_after_fixed'] = 'A fixed date is required as Y-m-d.';
        }

        return $errors;
    }

    /**
     * Checks that every value of an access condition list exists.
     *
     * @param string             $key    The input key.
     * @param string             $type   The access condition type.
     * @param array<int, string> $values The values.
     *
     * @return array<string, string> JSON Pointer path to message.
     */
    private static function check_access(string $key, string $type, array $values): array
    {
        $errors = [];

        foreach ($values as $index => $value) {
            if ('membership' === $type) {
                $exists = ctype_digit($value) && (int) $value > 0 && MeprProduct::$cpt === get_post_type((int) $value);
            } elseif ('member' === $type) {
                $exists = false !== get_user_by('login', $value);
            } elseif ('role' === $type) {
                $exists = null !== get_role($value);
            } else {
                $exists = true;
            }

            if (!$exists) {
                $errors['/' . $key . '/' . $index] = 'Unknown ' . $type . '.';
            }
        }

        return $errors;
    }

    /**
     * Works out the status a rule gets.
     *
     * A rule that needs content and has none is saved as a draft, as the admin save does, and asking
     * for it to be published is refused.
     *
     * @param MeprRule             $rule     The current rule, or a new one.
     * @param array<string, mixed> $values   The planned values.
     * @param array<string, mixed> $input    The prepared input.
     * @param boolean              $creating Whether the rule is new.
     *
     * @return array{values: array<string, string>, errors: array<string, string>}
     */
    private static function plan_status(MeprRule $rule, array $values, array $input, bool $creating): array
    {
        $requested = $input['status'] ?? null;
        $target    = $requested ?? ($creating ? 'publish' : (string) $rule->post_status);
        $type      = (string) self::planned($rule, $values, 'mepr_type');
        $content   = (string) self::planned($rule, $values, 'mepr_content');
        $errors    = [];
        $held      = in_array($target, self::UNPUBLISHED_PROTECTED, true);

        if ($held && self::needs_content($type) && empty(trim($content))) {
            if ('publish' === $requested) {
                $errors['/status'] = 'A published rule of this type needs content.';
            }

            $target = 'draft';
        }

        return [
            'values' => ($creating || $target !== $rule->post_status) ? ['post_status' => $target] : [],
            'errors' => $errors,
        ];
    }

    /**
     * Tells whether a rule type is saved as a draft while its content is empty.
     *
     * @param string $type The rule type.
     *
     * @return boolean
     */
    private static function needs_content(string $type): bool
    {
        return 'partial' !== $type && !self::lists_exclusions($type);
    }

    /**
     * Tells whether the content of a rule type is a list of excluded post ids.
     *
     * @param string $type The rule type.
     *
     * @return boolean
     */
    private static function lists_exclusions(string $type): bool
    {
        return 'all' === $type || (0 === strpos($type, 'all_') && 0 !== strpos($type, 'all_tax_'));
    }

    /**
     * Tells whether content names the post or term that the rule type matches.
     *
     * Types matched by a post id need an existing post of their post type. Types matched by a term
     * need an existing term id, slug or name of their taxonomy. Other types take any content.
     *
     * @param string $type    The rule type.
     * @param string $content The non-empty content.
     *
     * @return boolean
     */
    private static function content_exists(string $type, string $content): bool
    {
        if (preg_match('#^(?:single|parent)_(.+)$#', $type, $matches)) {
            return ctype_digit($content) && (int) $content > 0 && $matches[1] === get_post_type((int) $content);
        }

        if ('category' === $type) {
            $taxonomy = 'category';
        } elseif ('tag' === $type) {
            $taxonomy = 'post_tag';
        } elseif (
            preg_match('#^all_tax_(.+)$#', $type, $matches)
            || preg_match('#^tax_(.+?)\|\|cpt_#', $type, $matches)
        ) {
            $taxonomy = $matches[1];
        } else {
            return true;
        }

        return [] !== MeprRule::content_term_ids($content, $taxonomy);
    }

    /**
     * Tells whether exclusion content is empty or a comma separated list of ids.
     *
     * @param string $content The content.
     *
     * @return boolean
     */
    private static function exclusions_valid(string $content): bool
    {
        return '' === $content || 1 === preg_match('/^\d+(\s*,\s*\d+)*$/', $content);
    }

    /**
     * Tells whether a pattern compiles the way the rule matcher uses it.
     *
     * @param string $pattern The pattern.
     *
     * @return boolean
     */
    private static function is_regex(string $pattern): bool
    {
        set_error_handler('__return_true'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- keeps a bad pattern from raising a warning.
        $compiled = preg_match('~' . $pattern . '~i', '');
        restore_error_handler();

        return false !== $compiled;
    }

    /**
     * Tells whether a value is a real Y-m-d date.
     *
     * @param string $value The value.
     *
     * @return boolean
     */
    private static function is_date(string $value): bool
    {
        $date = DateTime::createFromFormat('Y-m-d', $value);

        return $date instanceof DateTime && $date->format('Y-m-d') === $value;
    }

    /**
     * Gets a planned value, else the one the rule holds.
     *
     * @param MeprRule             $rule      The current rule, or a new one.
     * @param array<string, mixed> $values    The planned values.
     * @param string               $attribute The attribute.
     *
     * @return mixed
     */
    private static function planned(MeprRule $rule, array $values, string $attribute)
    {
        return array_key_exists($attribute, $values) ? $values[$attribute] : $rule->$attribute;
    }

    /**
     * Sets planned values on a rule.
     *
     * @param MeprRule             $rule   The rule.
     * @param array<string, mixed> $values Attribute to value.
     *
     * @return void
     */
    private static function apply(MeprRule $rule, array $values): void
    {
        foreach ($values as $attribute => $value) {
            $rule->$attribute = $value;
        }
    }

    /**
     * Gets a copy of a rule whose post fields are slashed for storage.
     *
     * WordPress unslashes post fields during storage. Metadata is left as it
     * is, because MeprRule::store_meta() slashes it.
     *
     * @param MeprRule $rule The rule.
     *
     * @return MeprRule The slashed copy.
     */
    private static function slashed(MeprRule $rule): MeprRule
    {
        $copy  = clone $rule;
        $rec   = (array) $copy->rec;
        $attrs = $copy->get_attrs();
        $meta  = MeprUtils::is_associative_array($attrs) ? array_keys($attrs) : $attrs;

        $copy->rec = (object) array_merge($rec, wp_slash(array_diff_key($rec, array_flip($meta))));

        return $copy;
    }

    /**
     * Replaces the access conditions of the planned types.
     *
     * Missing values are added before the ones no longer wanted are removed, so a replace never leaves the
     * rule without a condition it keeps. Condition types that were not planned are left alone.
     *
     * @param integer                           $rule_id   The rule id.
     * @param array<string, array<int, string>> $access    Access condition type to wanted values.
     * @param boolean                           $committed Whether an earlier write succeeded.
     *
     * @return void
     *
     * @throws Throwable The failure of a listener that ran after an access row was written or deleted.
     */
    private static function store_access(int $rule_id, array $access, bool &$committed): void
    {
        global $wpdb;

        $stored = (new MeprRule($rule_id))->access_conditions();

        // A failed read must not look like a rule with no access, or the wanted values are added twice.
        if (!is_array($stored) || '' !== $wpdb->last_error) {
            self::refresh_cache();
            self::fail(MeprApiException::INTERNAL_ERROR, 'The rule access could not be read.', [
                'committed' => $committed,
                'subject'   => $rule_id,
            ]);
        }

        $drops = [];
        foreach ($access as $type => $wanted) {
            $kept = [];
            $drop = [];

            foreach ($stored as $row) {
                if ($type !== $row->access_type) {
                    continue;
                }

                $value = (string) $row->access_condition;

                if (in_array($value, $wanted, true) && !in_array($value, $kept, true)) {
                    $kept[] = $value;
                } else {
                    $drop[] = (int) $row->id;
                }
            }

            foreach (array_diff($wanted, $kept) as $value) {
                $condition                   = new MeprRuleAccessCondition();
                $condition->rule_id          = $rule_id;
                $condition->access_type      = $type;
                $condition->access_operator  = 'is';
                $condition->access_condition = $value;
                try {
                    $saved = $condition->store();
                } catch (Throwable $e) {
                    $committed = $committed || (int) $condition->id > 0;

                    throw $e;
                }

                if (!$saved) {
                    self::refresh_cache();
                    self::fail(MeprApiException::INTERNAL_ERROR, 'The rule access could not be saved.', [
                        'committed' => $committed ? true : null,
                        'subject'   => $rule_id,
                    ]);
                }
                $committed = true;
            }

            $drops = array_merge($drops, $drop);
        }

        foreach ($drops as $condition_id) {
            try {
                $destroyed = (new MeprRuleAccessCondition($condition_id))->destroy();
            } catch (Throwable $e) {
                // A listener that threw after the delete leaves the row gone, which only a successful read proves.
                $row = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $wpdb->prepare("SELECT id FROM {$wpdb->mepr_rule_access_conditions} WHERE id = %d", $condition_id)
                );
                $committed = $committed || ('' === $wpdb->last_error && null === $row);

                throw $e;
            }

            if (false === $destroyed) {
                self::refresh_cache();
                self::fail(MeprApiException::INTERNAL_ERROR, 'The rule access could not be saved.', [
                    'committed' => $committed ? true : null,
                    'subject'   => $rule_id,
                ]);
            }
            $committed = true;
        }
    }

    /**
     * Rebuilds the cached rule list that content protection reads.
     *
     * @return void
     */
    private static function refresh_cache(): void
    {
        MeprRule::$all_rules = null;

        try {
            MeprCptModel::all('MeprRule', true);
        } catch (Throwable $e) {
            /*
             * A failed rebuild must not hide the write that already happened. The stale list is dropped so
             * the next read rebuilds it.
             */
            MeprRule::$all_rules = null;
            delete_transient('mepr_all_models_for_class_meprrule');
        }
    }

    /**
     * Runs the steps that follow a saved rule write and reports a throwing listener as a saved rule.
     *
     * Typed errors pass through. Anything else leaves the rule saved, so a retry would duplicate or repeat it.
     *
     * @param integer  $id        The rule id.
     * @param boolean  $committed Whether an earlier write succeeded.
     * @param callable $steps     The steps to run.
     *
     * @return void
     *
     * @throws MeprApiException With `internal_error` and the rule subject when a step throws.
     */
    private static function guard_follow_up(int $id, bool &$committed, callable $steps): void
    {
        try {
            $steps();
        } catch (MeprApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            self::refresh_cache();
            self::fail(MeprApiException::INTERNAL_ERROR, 'The rule was saved but a follow-up step failed.', [
                'committed' => $committed ? true : null,
                'subject'   => $id,
            ]);
        }
    }

    /**
     * Gets the access condition values of rules, grouped by rule and type.
     *
     * @param array<int, mixed> $ids The rule ids.
     *
     * @return array<int, array<string, array<int, string>>>
     *
     * @throws MeprApiException With `internal_error` when the conditions cannot be read.
     */
    private static function conditions_for(array $ids): array
    {
        global $wpdb;

        $ids = array_map('intval', $ids);
        if (!$ids) {
            return [];
        }

        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
                "SELECT rule_id, access_type, access_condition FROM {$wpdb->mepr_rule_access_conditions}"
                . ' WHERE rule_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ') ORDER BY id ASC',
                $ids
            )
        );

        if (!is_array($rows) || '' !== $wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'Rules could not be read.');
        }

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->rule_id][$row->access_type][] = $row->access_condition;
        }

        return $grouped;
    }

    /**
     * Gets the ids of the rules that grant access to a membership.
     *
     * @param integer $membership_id The membership id.
     *
     * @return array<int, int>
     *
     * @throws MeprApiException With `internal_error` when the conditions cannot be read.
     */
    private static function rule_ids_of_membership(int $membership_id): array
    {
        global $wpdb;

        $db  = MeprDb::fetch();
        $ids = $db->get_col($db->rule_access_conditions, 'rule_id', [
            'access_type'      => 'membership',
            'access_operator'  => 'is',
            'access_condition' => (string) $membership_id,
        ]);

        if (!is_array($ids) || '' !== $wpdb->last_error) {
            self::fail(MeprApiException::INTERNAL_ERROR, 'Rules could not be read.');
        }

        return array_map('intval', $ids);
    }

    /**
     * Builds the dry run result of a plan.
     *
     * @param MeprRule                                                                       $rule     The current rule, or a new one.
     * @param array{values: array<string, mixed>, access: array<string, array<int, string>>} $plan     The plan.
     * @param boolean                                                                        $creating Whether the rule is new.
     *
     * @return array<string, mixed>
     */
    private static function preview_plan(MeprRule $rule, array $plan, bool $creating): array
    {
        $changes    = [];
        $names      = array_flip(self::FIELDS) + ['post_status' => 'status'];
        $conditions = $creating ? [] : (self::conditions_for([(int) $rule->ID])[(int) $rule->ID] ?? []);

        foreach ($plan['values'] as $attribute => $new) {
            if (!$creating && self::same($attribute, $rule->$attribute, $new)) {
                continue;
            }

            $changes[] = [
                'field' => $names[$attribute],
                'old'   => $creating ? null : self::stringify($rule->$attribute),
                'new'   => self::stringify($new),
            ];
        }

        foreach ($plan['access'] as $type => $wanted) {
            $stored = array_map('strval', $conditions[$type] ?? []);

            if (!$creating && !array_diff($stored, $wanted) && !array_diff($wanted, $stored)) {
                continue;
            }

            $changes[] = [
                'field' => (string) array_search($type, self::ACCESS_FIELDS, true),
                'old'   => $creating ? null : implode(',', $stored),
                'new'   => implode(',', $wanted),
            ];
        }

        self::apply($rule, $plan['values']);

        $type    = (string) $rule->mepr_type;
        $preview = [
            'dry_run'         => true,
            'would_change'    => $changes,
            'checks'          => [
                [
                    'name'   => 'has_content',
                    'passed' => !self::needs_content($type) || !empty(trim((string) $rule->mepr_content)),
                ],
            ],
            'matched_content' => self::matched_content($rule),
        ];

        if (!$creating) {
            $preview['id']    = (int) $rule->ID;
            $preview['title'] = (string) $rule->post_title;
        }

        return $preview;
    }

    /**
     * Counts the published and scheduled posts a rule covers.
     *
     * @param MeprRule $rule The rule with its values applied.
     *
     * @return integer|null Null for a rule that matches addresses or nothing, and for content the count cannot read safely.
     */
    private static function matched_content(MeprRule $rule): ?int
    {
        $type = (string) $rule->mepr_type;

        if (!preg_match(self::COVERABLE_TYPES, $type)) {
            return null;
        }

        if (self::lists_exclusions($type) && !self::exclusions_valid((string) $rule->mepr_content)) {
            return null;
        }

        return (int) $rule->get_matched_content(true);
    }

    /**
     * Tells whether a stored value equals a planned one.
     *
     * @param string $attribute The attribute, or the post column.
     * @param mixed  $old       The stored value.
     * @param mixed  $new       The planned value.
     *
     * @return boolean
     */
    private static function same(string $attribute, $old, $new): bool
    {
        if (in_array($attribute, self::BOOLEAN_ATTRIBUTES, true)) {
            return (bool) $old === (bool) $new;
        }

        if (in_array($attribute, self::INTEGER_ATTRIBUTES, true)) {
            return (int) $old === (int) $new;
        }

        return self::stringify($old) === self::stringify($new);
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

        return (string) $value;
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
