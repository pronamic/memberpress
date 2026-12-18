<?php

defined('ABSPATH') || exit;

/**
 * Stores, validates and exposes the API operations that every surface calls.
 *
 * Operations come from a fixed list of core classes and from add-on classes
 * returned by the `mepr_api_operation_providers` filter. The registry builds
 * lazily on the first read after `ready()` and caches the result for the
 * request. Definitions that fail validation are skipped and reported through
 * `_doing_it_wrong()` and `errors()`.
 */
class MeprApiRegistry
{
    public const VERSION = 1;

    public const PROVENANCE_CORE  = 'core';
    public const PROVENANCE_ADDON = 'addon';

    public const SURFACES         = ['cli', 'mcp', 'rest', 'admin'];
    public const DEFAULT_SURFACES = ['cli', 'admin'];

    /**
     * Core operation classes, each implementing MeprApiOperationsInterface.
     */
    public const CORE_OPERATION_CLASSES = [
        'MeprMembersOperations',
        'MeprMembershipsOperations',
        'MeprCouponsOperations',
        'MeprGroupsOperations',
        'MeprRemindersOperations',
        'MeprRulesOperations',
        'MeprTransactionsOperations',
        'MeprSubscriptionsOperations',
        'MeprEventsOperations',
    ];

    /**
     * Strippable feature that each core operation class needs, by class name.
     *
     * A class listed here is skipped, without a notice, when its feature is inactive or its file is absent.
     */
    public const CORE_CLASS_FEATURES = [
        'MeprCouponsOperations' => 'coupons',
    ];

    /**
     * Allow-list of action tokens that make an operation destructive.
     */
    public const DESTRUCTIVE_ACTION_TOKENS = [
        'delete',
        'refund',
        'cancel',
        'suspend',
        'resume',
        'resync',
        'reset',
        'expire',
        'remove',
        'unenroll',
        'prune',
        'rotate',
    ];

    /**
     * Action tokens of gateway writes, which must declare `meta.reconcile`.
     */
    public const GATEWAY_WRITE_TOKENS = ['cancel', 'suspend', 'resume', 'refund'];

    /**
     * Input names reserved by WP-CLI itself.
     */
    public const CLI_GLOBAL_FLAGS = [
        'user',
        'url',
        'blog',
        'path',
        'quiet',
        'debug',
        'prompt',
        'skip-plugins',
        'skip-themes',
        'skip-packages',
        'require',
        'ssh',
        'http',
        'exec',
        'context',
        'allow-root',
        'color',
        'no-color',
        'config',
        'version',
        'help',
        'info',
    ];

    /**
     * Input names reserved by the generated CLI base class.
     */
    public const CLI_BASE_FLAGS = ['format', 'fields', 'field', 'yes', 'porcelain', 'all'];

    /**
     * Input names reserved by bridges on every surface.
     */
    public const BRIDGE_RESERVED_NAMES = ['dry_run', 'execute', 'confirmation_token'];

    /**
     * Keys a definition must carry.
     */
    private const REQUIRED_KEYS = [
        'name',
        'label',
        'description',
        'category',
        'resource',
        'action',
        'input_schema',
        'output_schema',
        'execute_callback',
        'permission',
        'meta',
        'supports_dry_run',
    ];

    private const NAME_PATTERN = '/^[a-z0-9-]+\/[a-z0-9-]+\z/';

    private const SLUG_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*\z/';

    /**
     * Keys the definition filter cannot change after the registry collected them.
     */
    private const LOCKED_KEYS = [
        'name',
        'resource',
        'action',
        'permission',
        'supports_dry_run',
        'preview_callback',
        'execute_callback',
        'permission_callback',
    ];

    /**
     * Keys of `meta` an export carries, besides `mcp.public`.
     */
    private const EXPORTED_META_KEYS = [
        'reconcile',
        'subject_field',
        'lookup_fields',
        'http',
        'secret_output',
        'annotations',
        'show_in_rest',
        'field_exceptions',
    ];

    /**
     * Keys of `meta` the definition filter cannot change.
     */
    private const LOCKED_META_KEYS = [
        'annotations',
        'reconcile',
        'field_exceptions',
        'secret_output',
    ];

    /**
     * Pattern of a valid CLI flag name, after underscores became hyphens.
     */
    private const FLAG_PATTERN = '/^[a-z0-9]+([-_][a-z0-9]+)*\z/';

    /**
     * Key paths of a definition that must hold an array when present.
     */
    private const CONTAINER_PATHS = [
        ['meta'],
        ['surfaces'],
        ['input_schema'],
        ['output_schema'],
        ['meta', 'annotations'],
        ['meta', 'cli'],
        ['meta', 'extra_permission_callbacks'],
        ['meta', 'field_exceptions'],
        ['meta', 'http'],
        ['meta', 'reconcile'],
    ];

    /**
     * Whether core's provider loader has finished.
     *
     * @var boolean
     */
    private static bool $ready = false;

    /**
     * Whether the registry has been built this request.
     *
     * @var boolean
     */
    private static bool $built = false;

    /**
     * Whether the registry is being built right now.
     *
     * @var boolean
     */
    private static bool $building = false;

    /**
     * Validated definitions keyed by name.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $operations = [];

    /**
     * Skipped definitions as key => message.
     *
     * @var array<string, string>
     */
    private static array $errors = [];

    /**
     * Replacement for CORE_OPERATION_CLASSES. For tests only.
     *
     * @var array<int, string>|null
     */
    private static ?array $core_classes_override = null;

    /**
     * Cached category map, set once the registry is ready.
     *
     * @var array<string, array{label: string, description: string}>|null
     */
    private static ?array $categories = null;

    /**
     * Gets one validated definition.
     *
     * @param string $name The operation name.
     *
     * @return array<string, mixed>|null The definition, or null when unknown or not ready.
     */
    public static function get(string $name): ?array
    {
        if (!self::guard_ready(__METHOD__)) {
            return null;
        }
        self::build();

        return self::$operations[$name] ?? null;
    }

    /**
     * Tells whether an operation registered successfully.
     *
     * @param string $name The operation name.
     *
     * @return boolean
     */
    public static function has(string $name): bool
    {
        if (!self::guard_ready(__METHOD__)) {
            return false;
        }
        self::build();

        return isset(self::$operations[$name]);
    }

    /**
     * Gets validated definitions ordered by name.
     *
     * @param array<string, string> $filters Optional `surface`, `resource` and `category` filters. Unknown keys are ignored.
     *
     * @return array<int, array<string, mixed>> The definitions.
     */
    public static function all(array $filters = []): array
    {
        if (!self::guard_ready(__METHOD__)) {
            return [];
        }
        self::build();

        $operations = self::$operations;
        ksort($operations);

        $result = [];
        foreach ($operations as $definition) {
            if (isset($filters['surface']) && !in_array($filters['surface'], $definition['surfaces'], true)) {
                continue;
            }
            if (isset($filters['resource']) && $definition['resource'] !== $filters['resource']) {
                continue;
            }
            if (isset($filters['category']) && $definition['category'] !== $filters['category']) {
                continue;
            }
            $result[] = $definition;
        }

        return $result;
    }

    /**
     * Gets the definitions skipped by validation.
     *
     * Each skipped definition has its own key: its name, or the name followed by `#` and its position
     * when the name is registered or already reported, and `(unnamed)#` and its position when it has none.
     *
     * @return array<string, string> Key => message.
     */
    public static function errors(): array
    {
        if (!self::guard_ready(__METHOD__)) {
            return [];
        }
        self::build();

        return self::$errors;
    }

    /**
     * Gets the registered categories.
     *
     * Readable from `init` priority 5, before the registry is ready.
     *
     * @return array<string, array{label: string, description: string}> Slug => label and description.
     */
    public static function categories(): array
    {
        if (null !== self::$categories) {
            return self::$categories;
        }

        $core       = self::core_categories();
        $categories = $core;
        $extra      = self::safe_filter('mepr_api_categories', [], []);

        if (is_array($extra)) {
            foreach ($extra as $slug => $category) {
                if (is_string($slug) && isset($core[$slug])) {
                    self::doing_it_wrong(
                        __METHOD__,
                        sprintf('The mepr_api_categories filter cannot replace the core category %s.', $slug)
                    );
                } elseif (
                    is_string($slug)
                    && '' !== $slug
                    && is_array($category)
                    && isset($category['label'], $category['description'])
                    && is_string($category['label'])
                    && is_string($category['description'])
                ) {
                    $categories[$slug] = [
                        'label'       => $category['label'],
                        'description' => $category['description'],
                    ];
                } else {
                    self::doing_it_wrong(
                        __METHOD__,
                        'Ignored an invalid category returned by the mepr_api_categories filter.'
                    );
                }
            }
        }

        if (self::$ready) {
            self::$categories = $categories;
        }

        return $categories;
    }

    /**
     * Gets the schema of the `error` object, the same for every operation.
     *
     * @return array<string, mixed>
     */
    public static function error_schema(): array
    {
        return MeprApiSchema::error_schema();
    }

    /**
     * Gets a published schema of an operation for a surface.
     *
     * @param string $name    The operation name.
     * @param string $surface The surface.
     * @param string $kind    One of `input`, `output`, `dry_run` or `error`.
     *
     * @return array<string, mixed>|null Null for an unknown operation or kind, for an operation that is not on the
     *                                   surface, and for `dry_run` on a readonly operation.
     */
    public static function schema_for(string $name, string $surface, string $kind): ?array
    {
        return MeprApiSchema::schema_for($name, $surface, $kind);
    }

    /**
     * Exports the operations of a surface, or of every surface, in their published form.
     *
     * Each operation passes through the `mepr_api_export_operation` filter. The export itself never emits a
     * `cli` block.
     *
     * @param string|null $surface The surface, or null for every surface.
     *
     * @return array{operations: array<int, array<string, mixed>>, categories: array<string, array<string, string>>}
     */
    public static function export(?string $surface = null): array
    {
        $operations = [];
        $used       = [];

        foreach (self::all(null === $surface ? [] : ['surface' => $surface]) as $definition) {
            $used[$definition['category']] = true;

            $operation = [
                'name'             => $definition['name'],
                'label'            => $definition['label'],
                'description'      => $definition['description'],
                'category'         => $definition['category'],
                'resource'         => $definition['resource'],
                'action'           => $definition['action'],
                'input_schema'     => MeprApiSchema::published($definition, $surface, 'input'),
                'output_schema'    => MeprApiSchema::published($definition, $surface, 'output'),
                'surfaces'         => array_values($definition['surfaces']),
                'permission'       => $definition['permission'],
                'supports_dry_run' => (bool) $definition['supports_dry_run'],
                'meta'             => self::exported_meta((array) $definition['meta']),
            ];

            /**
             * Filters the published form of one operation in the export.
             *
             * The registry never adds a `cli` block itself. A layer that documents its own surface, such as
             * the command line, adds it here. A callback that does not return an array is ignored.
             *
             * @param array<string, mixed> $operation  The published operation.
             * @param array<string, mixed> $definition The raw definition of the operation.
             */
            $filtered     = self::safe_filter('mepr_api_export_operation', $operation, $operation, $definition);
            $operations[] = is_array($filtered) ? $filtered : $operation;
        }

        $categories = self::categories();

        return [
            'operations' => $operations,
            'categories' => null === $surface ? $categories : array_intersect_key($categories, $used),
        ];
    }

    /**
     * Keeps the `meta` keys an export carries, and never a callable or the `cli` block.
     *
     * @param array<string, mixed> $meta The `meta` of a definition.
     *
     * @return array<string, mixed>
     */
    private static function exported_meta(array $meta): array
    {
        $exported = array_intersect_key($meta, array_flip(self::EXPORTED_META_KEYS));

        if (is_array($meta['mcp'] ?? null) && isset($meta['mcp']['public'])) {
            $exported['mcp'] = ['public' => $meta['mcp']['public']];
        }

        return $exported;
    }

    /**
     * Gets the integer contract version, bumped on a breaking registry change.
     *
     * @return integer
     */
    public static function version(): int
    {
        return self::VERSION;
    }

    /**
     * Tells whether core's provider loader has finished.
     *
     * @return boolean
     */
    public static function ready(): bool
    {
        return self::$ready;
    }

    /**
     * Marks the registry ready and fires `mepr_api_ready` once.
     *
     * Called by the provider loader after it has finished.
     *
     * @return void
     */
    public static function mark_ready(): void
    {
        if (self::$ready) {
            return;
        }
        self::$ready = true;
        do_action('mepr_api_ready');
    }

    /**
     * Clears every cached and derived state. For tests only.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$ready      = false;
        self::$built      = false;
        self::$building   = false;
        self::$operations = [];
        self::$errors     = [];
        self::$categories = null;

        self::$core_classes_override = null;
    }

    /**
     * Replaces the fixed list of core operation classes. For tests only.
     *
     * @param array<int, string> $classes Class names implementing MeprApiOperationsInterface.
     *
     * @return void
     */
    public static function set_core_classes_for_tests(array $classes): void
    {
        self::$core_classes_override = $classes;
    }

    /**
     * Derives the `destructive` annotation from an action slug.
     *
     * @param string $action The hyphenated action slug.
     *
     * @return boolean
     */
    public static function is_destructive_action(string $action): bool
    {
        return [] !== array_intersect(explode('-', $action), self::DESTRUCTIVE_ACTION_TOKENS);
    }

    /**
     * Tells whether an action slug contains the given hyphen separated token.
     *
     * @param string $action The hyphenated action slug.
     * @param string $token  The token to look for.
     *
     * @return boolean
     */
    public static function action_has_token(string $action, string $token): bool
    {
        return in_array($token, explode('-', $action), true);
    }

    /**
     * Gets the core category map.
     *
     * @return array<string, array{label: string, description: string}>
     */
    private static function core_categories(): array
    {
        return [
            'members'       => [
                'label'       => __('Members', 'memberpress'),
                'description' => __('Look up and manage members.', 'memberpress'),
            ],
            'memberships'   => [
                'label'       => __('Memberships', 'memberpress'),
                'description' => __('Look up and manage memberships.', 'memberpress'),
            ],
            'groups'        => [
                'label'       => __('Groups', 'memberpress'),
                'description' => __('Look up and manage groups.', 'memberpress'),
            ],
            'transactions'  => [
                'label'       => __('Transactions', 'memberpress'),
                'description' => __('Look up and manage transactions.', 'memberpress'),
            ],
            'subscriptions' => [
                'label'       => __('Subscriptions', 'memberpress'),
                'description' => __('Look up and manage subscriptions.', 'memberpress'),
            ],
            'coupons'       => [
                'label'       => __('Coupons', 'memberpress'),
                'description' => __('Look up and manage coupons.', 'memberpress'),
            ],
            'reminders'     => [
                'label'       => __('Reminders', 'memberpress'),
                'description' => __('Look up and manage reminders.', 'memberpress'),
            ],
            'rules'         => [
                'label'       => __('Rules', 'memberpress'),
                'description' => __('Look up and manage content protection rules.', 'memberpress'),
            ],
            'events'        => [
                'label'       => __('Events', 'memberpress'),
                'description' => __('Look up the event log.', 'memberpress'),
            ],
            'sync'          => [
                'label'       => __('Sync', 'memberpress'),
                'description' => __('Resynchronize data with external systems.', 'memberpress'),
            ],
            'tools'         => [
                'label'       => __('Tools', 'memberpress'),
                'description' => __('Utility and maintenance operations.', 'memberpress'),
            ],
        ];
    }

    /**
     * Checks that reads may proceed, reporting an early read.
     *
     * @param string $method The calling method, for the notice.
     *
     * @return boolean False when the registry is not ready or is being built, in which case nothing is cached.
     */
    private static function guard_ready(string $method): bool
    {
        if (self::$building) {
            self::doing_it_wrong(
                $method,
                'The operation registry was read while it was being built, for example from a filter callback. '
                . 'The result is empty.'
            );

            return false;
        }

        if (self::$ready) {
            return true;
        }

        self::doing_it_wrong(
            $method,
            'The operation registry was read before it was ready. Read it on init priority 6 or later, '
            . 'or on the mepr_api_ready action.'
        );

        return false;
    }

    /**
     * Builds the registry once per request.
     *
     * Collects every definition and applies the definition filter with its
     * guards. A first validation run decides which core writes may copy their
     * surfaces to a core reconcile read. The final validation run registers
     * the definitions and reports the ones it skips.
     *
     * @return void
     */
    private static function build(): void
    {
        if (self::$built) {
            return;
        }
        self::$built      = true;
        self::$building   = true;
        self::$operations = [];
        self::$errors     = [];

        try {
            self::register_entries();
        } finally {
            self::$building = false;
        }
    }

    /**
     * Collects, filters and validates every definition, then registers the accepted ones.
     *
     * @return void
     */
    private static function register_entries(): void
    {
        $entries = self::collect_entries();

        foreach ($entries as $index => $entry) {
            $entries[$index] = self::apply_definition_filter($entry);
        }

        $first   = self::validate_entries($entries);
        $entries = self::propagate_surfaces_to_reconcile_reads($entries, $first['valid']);
        $final   = self::validate_entries($entries);
        $kept    = self::drop_unreconcilable($final['valid']);

        foreach ($kept['valid'] as $name => $entry) {
            self::$operations[$name] = $entry['definition'];
        }

        self::publish_errors(array_merge($final['errors'], $kept['errors']));
    }

    /**
     * Validates every entry in order without reporting anything.
     *
     * @param array<int, array{definition: array<string, mixed>, provenance: string, origin: string, error?: string}> $entries The entries.
     *
     * @return array{valid: array<string, array<string, mixed>>, errors: array<int, array{name: string|null, index: int, message: string}>} Accepted entries by name, each with its `index`, and the rejections.
     */
    private static function validate_entries(array $entries): array
    {
        $valid  = [];
        $errors = [];

        foreach ($entries as $index => $entry) {
            $definition = $entry['definition'];
            $name       = self::usable_name($definition);
            $message    = $entry['error'] ?? self::validate_definition($definition, $valid);

            if (null !== $message) {
                $errors[] = [
                    'name'    => $name,
                    'index'   => $index,
                    'message' => $message,
                ];
                continue;
            }

            $valid[$name] = $entry + ['index' => $index];
        }

        return [
            'valid'  => $valid,
            'errors' => $errors,
        ];
    }

    /**
     * Skips every write whose reconcile read is missing, repeating until nothing more is removed.
     *
     * @param array<string, array<string, mixed>> $valid Accepted entries by name.
     *
     * @return array{valid: array<string, array<string, mixed>>, errors: array<int, array{name: string, index: int, message: string}>} The entries whose reconcile reads are registered, and the skipped ones.
     */
    private static function drop_unreconcilable(array $valid): array
    {
        $errors = [];

        do {
            $removed = false;

            foreach ($valid as $name => $entry) {
                $message = self::validate_reconcile($entry['definition'], $valid);
                if (null !== $message) {
                    $errors[] = [
                        'name'    => $name,
                        'index'   => $entry['index'],
                        'message' => $message,
                    ];
                    unset($valid[$name]);
                    $removed = true;
                }
            }
        } while ($removed);

        return [
            'valid'  => $valid,
            'errors' => $errors,
        ];
    }

    /**
     * Collects raw definitions from core classes and add-on providers.
     *
     * @return array<int, array{definition: array<string, mixed>, provenance: string, origin: string}>
     */
    private static function collect_entries(): array
    {
        $entries = [];

        foreach (self::$core_classes_override ?? self::CORE_OPERATION_CLASSES as $class) {
            if (null === self::$core_classes_override && !self::core_class_available($class)) {
                continue;
            }

            $entries = array_merge($entries, self::definitions_from($class, self::PROVENANCE_CORE));
        }

        $providers = self::safe_filter('mepr_api_operation_providers', [], []);
        if (!is_array($providers)) {
            self::doing_it_wrong(
                __METHOD__,
                'The mepr_api_operation_providers filter must return a list of class names.'
            );
            $providers = [];
        }

        $classes = [];
        foreach ($providers as $provider) {
            if (!is_string($provider)) {
                self::doing_it_wrong(
                    __METHOD__,
                    'Skipped a non-string entry from the mepr_api_operation_providers filter.'
                );
                continue;
            }
            if (!in_array($provider, $classes, true)) {
                $classes[] = $provider;
            }
        }

        foreach ($classes as $class) {
            $entries = array_merge($entries, self::definitions_from($class, self::PROVENANCE_ADDON));
        }

        return $entries;
    }

    /**
     * Tells whether a core operation class can register in this build.
     *
     * @param string $class The core operation class name.
     *
     * @return boolean
     */
    private static function core_class_available(string $class): bool
    {
        $feature = self::CORE_CLASS_FEATURES[$class] ?? null;

        return null === $feature || (MeprFeatures::active($feature) && class_exists($class));
    }

    /**
     * Reads the definitions from one provider class.
     *
     * @param string $class      The provider class name.
     * @param string $provenance Where the class came from.
     *
     * @return array<int, array{definition: array<string, mixed>, provenance: string, origin: string}>
     */
    private static function definitions_from(string $class, string $provenance): array
    {
        if (!class_exists($class) || !is_subclass_of($class, 'MeprApiOperationsInterface')) {
            self::doing_it_wrong(
                __METHOD__,
                sprintf(
                    'Skipped provider %s because it is not a class implementing MeprApiOperationsInterface.',
                    $class
                )
            );

            return [];
        }

        try {
            $definitions = $class::definitions();
        } catch (Throwable $e) {
            self::doing_it_wrong(
                __METHOD__,
                sprintf('Skipped provider %s because definitions() threw: %s', $class, $e->getMessage())
            );

            return [];
        }

        if (!is_array($definitions)) {
            self::doing_it_wrong(
                __METHOD__,
                sprintf('Skipped provider %s because definitions() did not return an array.', $class)
            );

            return [];
        }

        $entries = [];
        foreach ($definitions as $definition) {
            if (!is_array($definition)) {
                self::doing_it_wrong(
                    __METHOD__,
                    sprintf('Skipped a definition from %s because it is not an array.', $class)
                );
                continue;
            }
            if (!array_key_exists('surfaces', $definition)) {
                $definition['surfaces'] = self::DEFAULT_SURFACES;
            }
            $entries[] = [
                'definition' => $definition,
                'provenance' => $provenance,
                'origin'     => self::PROVENANCE_CORE === $provenance ? self::PROVENANCE_CORE : $class,
            ];
        }

        return $entries;
    }

    /**
     * Applies the definition filter and undoes changes it may not make.
     *
     * The filter receives the definition and its origin, which is `core` or the
     * provider class name. It may change `label`, `description`, `category`,
     * `input_schema`, `output_schema`, `meta.http`, `meta.cli`, `meta.lookup_fields`
     * and `meta.subject_field`, add surfaces to a core operation, and add entries
     * to `meta.extra_permission_callbacks`. Only these changes are undone, each
     * with a notice: changes to `name`, `resource`, `action`, `permission`,
     * `permission_callback`, `execute_callback`, `preview_callback`,
     * `supports_dry_run`, `meta.annotations`, `meta.reconcile`,
     * `meta.field_exceptions` and `meta.secret_output`,
     * changes to the surfaces of an add-on operation, surfaces removed from a core operation and extra
     * permission callbacks that were removed or replaced. Every other change is
     * kept and validated like any other definition. A filter
     * that throws, returns a non-array or returns a malformed container fails
     * closed: the operation is skipped and reported through `errors()`.
     *
     * @param array{definition: array<string, mixed>, provenance: string, origin: string} $entry The collected entry.
     *
     * @return array{definition: array<string, mixed>, provenance: string, origin: string, error?: string} The entry to validate.
     */
    private static function apply_definition_filter(array $entry): array
    {
        $before = $entry['definition'];
        $label  = isset($before['name']) && is_string($before['name']) ? $before['name'] : '(unnamed)';

        if (null !== self::container_error($before)) {
            return $entry;
        }

        $after = self::safe_filter('mepr_api_operation_definition', $before, null, $entry['origin']);

        if (!is_array($after)) {
            $entry['error'] = 'The mepr_api_operation_definition filter threw or did not return an array.';

            return $entry;
        }

        $problem = self::container_error($after);
        if (null !== $problem) {
            $entry['error'] = sprintf('The definition filter returned a malformed definition. %s', $problem);

            return $entry;
        }

        $after = self::restore_locked_keys($before, $after, $label);
        $after = self::restore_surfaces($before, $after, $entry['provenance'], $label);
        $after = self::restore_extra_permission_callbacks($before, $after, $label);

        $entry['definition'] = $after;

        return $entry;
    }

    /**
     * Restores the keys and `meta` entries a filter was not allowed to change.
     *
     * @param array<string, mixed> $before The definition before the filter.
     * @param array<string, mixed> $after  The definition after the filter.
     * @param string               $label  The operation name, for notices.
     *
     * @return array<string, mixed> The corrected definition.
     */
    private static function restore_locked_keys(array $before, array $after, string $label): array
    {
        foreach (self::LOCKED_KEYS as $key) {
            $had = array_key_exists($key, $before);
            if ($had === array_key_exists($key, $after) && (!$had || $before[$key] === $after[$key])) {
                continue;
            }

            self::doing_it_wrong(
                __METHOD__,
                sprintf('The mepr_api_operation_definition filter changed %s of %s. It was restored.', $key, $label)
            );
            if ($had) {
                $after[$key] = $before[$key];
            } else {
                unset($after[$key]);
            }
        }

        foreach (self::LOCKED_META_KEYS as $key) {
            $original = is_array($before['meta'] ?? null) ? ($before['meta'][$key] ?? null) : null;
            $current  = is_array($after['meta'] ?? null) ? ($after['meta'][$key] ?? null) : null;

            if ($original === $current) {
                continue;
            }

            self::doing_it_wrong(
                __METHOD__,
                sprintf('The mepr_api_operation_definition filter changed meta.%s of %s. Restored.', $key, $label)
            );
            $after = self::ensure_meta_array($after);
            if (null === $original) {
                unset($after['meta'][$key]);
            } else {
                $after['meta'][$key] = $original;
            }
        }

        return $after;
    }

    /**
     * Makes sure a definition has an array `meta` to write into.
     *
     * @param array<string, mixed> $definition The definition.
     *
     * @return array<string, mixed> The definition with an array `meta`.
     */
    private static function ensure_meta_array(array $definition): array
    {
        if (!is_array($definition['meta'] ?? null)) {
            $definition['meta'] = [];
        }

        return $definition;
    }

    /**
     * Restores surfaces a filter was not allowed to change.
     *
     * @param array<string, mixed> $before     The definition before the filter.
     * @param array<string, mixed> $after      The definition after the filter.
     * @param string               $provenance Where the definition came from.
     * @param string               $label      The operation name, for notices.
     *
     * @return array<string, mixed> The corrected definition.
     */
    private static function restore_surfaces(array $before, array $after, string $provenance, string $label): array
    {
        $original = $before['surfaces'];
        $current  = $after['surfaces'] ?? null;

        if (self::PROVENANCE_ADDON === $provenance) {
            if ($current !== $original) {
                self::doing_it_wrong(
                    __METHOD__,
                    sprintf('The definition filter changed the surfaces of the add-on operation %s. Restored.', $label)
                );
                $after['surfaces'] = $original;
            }

            return $after;
        }

        if (!self::is_surface_list($original)) {
            $after['surfaces'] = $original;

            return $after;
        }

        if (!self::is_surface_list($current)) {
            self::doing_it_wrong(
                __METHOD__,
                sprintf('The mepr_api_operation_definition filter set invalid surfaces on %s. Restored.', $label)
            );
            $after['surfaces'] = $original;

            return $after;
        }

        $missing = array_values(array_diff($original, $current));
        if ([] !== $missing) {
            self::doing_it_wrong(
                __METHOD__,
                sprintf(
                    'The mepr_api_operation_definition filter removed surfaces from %s. They were restored.',
                    $label
                )
            );
            $after['surfaces'] = array_values(array_unique(array_merge($current, $missing)));
        }

        return $after;
    }

    /**
     * Restores the extra permission callbacks a filter removed or replaced.
     *
     * @param array<string, mixed> $before The definition before the filter.
     * @param array<string, mixed> $after  The definition after the filter.
     * @param string               $label  The operation name, for notices.
     *
     * @return array<string, mixed> The corrected definition.
     */
    private static function restore_extra_permission_callbacks(array $before, array $after, string $label): array
    {
        $extras_before = $before['meta']['extra_permission_callbacks'] ?? [];
        $extras_after  = $after['meta']['extra_permission_callbacks'] ?? [];

        $restored = $extras_after;
        foreach ($extras_before as $id => $callback) {
            if (!array_key_exists($id, $extras_after) || $extras_after[$id] !== $callback) {
                self::doing_it_wrong(
                    __METHOD__,
                    sprintf(
                        'The mepr_api_operation_definition filter changed extra permission callback "%s" of %s. '
                        . 'It was restored.',
                        (string) $id,
                        $label
                    )
                );
                $restored[$id] = $callback;
            }
        }

        if ([] !== $restored || isset($after['meta']['extra_permission_callbacks'])) {
            $after                                       = self::ensure_meta_array($after);
            $after['meta']['extra_permission_callbacks'] = $restored;
        }

        return $after;
    }

    /**
     * Copies the surfaces of each accepted core write to its accepted core reconcile read.
     *
     * Add-on writes, add-on targets, targets that are not readonly and rejected
     * definitions never change a target.
     *
     * @param array<int, array{definition: array<string, mixed>, provenance: string, origin: string}> $entries  The entries after the filter.
     * @param array<string, array<string, mixed>>                                                     $accepted Entries that passed validation by name, each with its `index`.
     *
     * @return array<int, array{definition: array<string, mixed>, provenance: string, origin: string}> The entries with surfaces propagated.
     */
    private static function propagate_surfaces_to_reconcile_reads(array $entries, array $accepted): array
    {
        foreach ($accepted as $source) {
            if (self::PROVENANCE_CORE !== $source['provenance']) {
                continue;
            }

            $target = $source['definition']['meta']['reconcile']['operation'] ?? null;
            if (!is_string($target) || !isset($accepted[$target])) {
                continue;
            }

            $read     = $accepted[$target];
            $readonly = $read['definition']['meta']['annotations']['readonly'];
            if (self::PROVENANCE_CORE !== $read['provenance'] || true !== $readonly) {
                continue;
            }

            $position = $read['index'];
            $merged   = array_merge($entries[$position]['definition']['surfaces'], $source['definition']['surfaces']);

            $entries[$position]['definition']['surfaces'] = array_values(array_unique($merged));
        }

        return $entries;
    }

    /**
     * Validates one definition on its own and against those already accepted.
     *
     * @param array<string, mixed>                                                       $definition The definition.
     * @param array<string, array{definition: array<string, mixed>, provenance: string}> $accepted   Accepted entries by name.
     *
     * @return string|null The rejection message, or null when valid.
     */
    private static function validate_definition(array $definition, array $accepted): ?string
    {
        foreach (self::REQUIRED_KEYS as $key) {
            if (!array_key_exists($key, $definition)) {
                return sprintf('Missing required key "%s".', $key);
            }
        }

        $checks = [
            'container_error',
            'validate_scalars',
            'validate_surfaces',
            'validate_identity',
            'validate_annotations',
            'validate_meta',
            'validate_schemas',
            'validate_input_names',
        ];

        foreach ($checks as $check) {
            $message = self::$check($definition);
            if (null !== $message) {
                return $message;
            }
        }

        return self::validate_uniqueness($definition, $accepted);
    }

    /**
     * Validates required scalar and callable keys.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null
     */
    private static function validate_scalars(array $d): ?string
    {
        foreach (['name', 'label', 'description', 'category', 'resource', 'action'] as $key) {
            if (!is_string($d[$key]) || '' === trim($d[$key])) {
                return sprintf('"%s" must be a non-empty string.', $key);
            }
        }

        if (1 !== preg_match(self::NAME_PATTERN, $d['name'])) {
            return 'The name must be two lowercase hyphenated slugs separated by one slash, such as '
                . '"memberpress/my-addon-widgets-list".';
        }

        foreach (['resource', 'action'] as $key) {
            if (1 !== preg_match(self::SLUG_PATTERN, $d[$key])) {
                return sprintf('"%s" must be a lowercase hyphenated slug such as "member-sync".', $key);
            }
        }

        if (!is_array($d['input_schema']) || !is_array($d['output_schema'])) {
            return '"input_schema" and "output_schema" must be arrays.';
        }

        if (!is_callable($d['execute_callback'])) {
            return '"execute_callback" must be callable.';
        }

        if (isset($d['permission_callback']) && !is_callable($d['permission_callback'])) {
            return '"permission_callback" must be callable.';
        }

        if (!in_array($d['permission'], ['read', 'write'], true)) {
            return '"permission" must be "read" or "write".';
        }

        if (!is_bool($d['supports_dry_run'])) {
            return '"supports_dry_run" must be a boolean.';
        }

        if (!is_array($d['meta'])) {
            return '"meta" must be an array.';
        }

        if (!array_key_exists($d['category'], self::categories())) {
            return sprintf('The category "%s" is not registered.', $d['category']);
        }

        return null;
    }

    /**
     * Validates that every container of the definition is an array when present.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null The problem, or null when every container is an array or absent.
     */
    private static function container_error(array $d): ?string
    {
        foreach (self::CONTAINER_PATHS as $path) {
            $node = $d;
            foreach ($path as $key) {
                if (!is_array($node) || !isset($node[$key])) {
                    continue 2;
                }
                $node = $node[$key];
            }

            if (!is_array($node)) {
                return sprintf('"%s" must be an array.', implode('.', $path));
            }
        }

        return null;
    }

    /**
     * Validates the surfaces list.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null
     */
    private static function validate_surfaces(array $d): ?string
    {
        if (!self::is_surface_list($d['surfaces'] ?? null) || [] === $d['surfaces']) {
            return '"surfaces" must be a non-empty list of unique values from cli, mcp, rest and admin.';
        }

        return null;
    }

    /**
     * Validates identity related rules.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null
     */
    private static function validate_identity(array $d): ?string
    {
        if (
            !self::is_readonly($d)
            && self::action_has_token($d['action'], 'resync')
            && array_intersect(['rest', 'mcp'], $d['surfaces'])
        ) {
            $input  = self::schema_properties($d, 'input_schema');
            $output = self::schema_properties($d, 'output_schema');
            foreach (['offset', 'limit'] as $key) {
                if (!array_key_exists($key, $input)) {
                    return sprintf('A resync operation on rest or mcp must declare the input property "%s".', $key);
                }
            }
            foreach (['processed', 'next_offset'] as $key) {
                if (!array_key_exists($key, $output)) {
                    return sprintf('A resync operation on rest or mcp must declare the output property "%s".', $key);
                }
            }
        }

        return null;
    }

    /**
     * Validates annotations and the rules that tie them to permission and dry run.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null
     */
    private static function validate_annotations(array $d): ?string
    {
        $annotations = $d['meta']['annotations'] ?? null;
        if (!is_array($annotations)) {
            return '"meta.annotations" is required.';
        }

        foreach (['readonly', 'destructive', 'idempotent'] as $key) {
            if (!isset($annotations[$key]) || !is_bool($annotations[$key])) {
                return sprintf('"meta.annotations.%s" must be a boolean.', $key);
            }
        }

        if ($annotations['readonly']) {
            if ('write' === $d['permission']) {
                return 'A readonly operation cannot have write permission.';
            }
            if ($d['supports_dry_run']) {
                return 'A readonly operation cannot support dry run.';
            }
            if (false !== $annotations['destructive'] || true !== $annotations['idempotent']) {
                return 'A readonly operation must be idempotent and not destructive.';
            }
        } elseif ('read' === $d['permission']) {
            return 'An operation that is not readonly cannot have read permission.';
        } elseif (!$d['supports_dry_run']) {
            return 'An operation that is not readonly must support dry run.';
        }

        if ($d['supports_dry_run'] && !is_callable($d['preview_callback'] ?? null)) {
            return 'An operation that supports dry run needs a callable "preview_callback".';
        }

        $destructive = self::is_destructive_action($d['action']);
        if (!$annotations['readonly'] && $destructive !== $annotations['destructive']) {
            return sprintf(
                '"meta.annotations.destructive" must be %s for the action "%s".',
                $destructive ? 'true' : 'false',
                $d['action']
            );
        }

        return null;
    }

    /**
     * Validates the `meta` keys the registry owns.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null
     */
    private static function validate_meta(array $d): ?string
    {
        $meta     = $d['meta'];
        $surfaces = $d['surfaces'];

        if (array_key_exists('public', $meta)) {
            return '"meta.public" is not allowed. Exposure is declared through "surfaces".';
        }

        if (isset($meta['extra_permission_callbacks'])) {
            if (!is_array($meta['extra_permission_callbacks'])) {
                return '"meta.extra_permission_callbacks" must be a map of id to callable.';
            }
            foreach ($meta['extra_permission_callbacks'] as $callback) {
                if (!is_callable($callback)) {
                    return '"meta.extra_permission_callbacks" entries must be callable.';
                }
            }
        }

        if (isset($meta['secret_output'])) {
            if (!MeprApiSchema::is_string_list($meta['secret_output'])) {
                return '"meta.secret_output" must be a list of strings.';
            }
            if (['cli'] !== $surfaces) {
                return '"meta.secret_output" is only valid when surfaces is exactly cli.';
            }
            $unknown = array_diff($meta['secret_output'], self::property_keys($d, 'output_schema'));
            if ([] !== $unknown) {
                return sprintf('"meta.secret_output" names "%s", which is not an output property.', reset($unknown));
            }
        }

        if (isset($meta['http'])) {
            if (
                !is_array($meta['http'])
                || !isset($meta['http']['method'], $meta['http']['path'])
                || !is_string($meta['http']['method'])
                || !is_string($meta['http']['path'])
            ) {
                return '"meta.http" must be { method, path } strings.';
            }
        }

        if (isset($meta['lookup_fields'])) {
            if (!MeprApiSchema::is_string_list($meta['lookup_fields'])) {
                return '"meta.lookup_fields" must be a list of strings.';
            }
            $unknown = array_diff($meta['lookup_fields'], self::property_keys($d, 'input_schema'));
            if ([] !== $unknown) {
                return sprintf('"meta.lookup_fields" names "%s", which is not an input property.', reset($unknown));
            }
        }

        if (isset($meta['field_exceptions'])) {
            $message = self::validate_field_exceptions($meta['field_exceptions'], $d);
            if (null !== $message) {
                return $message;
            }
        }

        if (isset($meta['subject_field'])) {
            $message = self::validate_subject_field($d);
            if (null !== $message) {
                return $message;
            }
        }

        if (self::requires_reconcile($d) && !isset($meta['reconcile'])) {
            return 'A gateway write (cancel, suspend, resume or refund) needs "meta.reconcile".';
        }

        if (isset($meta['reconcile'])) {
            $reconcile = $meta['reconcile'];
            if (
                !is_array($reconcile)
                || !isset($reconcile['operation'], $reconcile['field'])
                || !is_string($reconcile['operation'])
                || !is_string($reconcile['field'])
            ) {
                return '"meta.reconcile" must be { operation, field } strings.';
            }
        }

        return null;
    }

    /**
     * Validates `meta.field_exceptions`.
     *
     * An allowance for a Class P name only takes effect at the root of the result,
     * so the name has to be a declared top level output property.
     *
     * @param mixed                $exceptions The value.
     * @param array<string, mixed> $d          The definition.
     *
     * @return string|null
     */
    private static function validate_field_exceptions($exceptions, array $d): ?string
    {
        if (!is_array($exceptions)) {
            return '"meta.field_exceptions" must be a map of field name to surfaces.';
        }

        $seen     = [];
        $declared = array_keys(MeprApiSchema::properties($d['output_schema'] ?? null));
        $root     = array_fill_keys(MeprApiSchema::normalize_names($declared), true);

        foreach ($exceptions as $field => $surfaces) {
            if (!is_string($field)) {
                return '"meta.field_exceptions" must be keyed by field name.';
            }
            $normalized = (string) MeprApiSchema::normalize_name($field);
            if (isset($seen[$normalized])) {
                return sprintf(
                    '"meta.field_exceptions" names "%s" more than once under different spellings.',
                    $normalized
                );
            }
            $seen[$normalized] = true;
            if (MeprApiSchema::is_class_n_name($field)) {
                return '"meta.field_exceptions" cannot name a Class N field.';
            }
            if (!self::is_surface_list($surfaces)) {
                return '"meta.field_exceptions" surfaces must be a list of unique, valid surfaces.';
            }
        }

        foreach ($exceptions as $field => $surfaces) {
            $normalized = (string) MeprApiSchema::normalize_name($field);

            if ([] !== $surfaces && MeprApiSchema::is_class_p_name($field) && !isset($root[$normalized])) {
                return sprintf(
                    '"meta.field_exceptions" allows "%s", which is not a top level output property.',
                    $normalized
                );
            }
        }

        return null;
    }

    /**
     * Validates an explicit `meta.subject_field`.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null
     */
    private static function validate_subject_field(array $d): ?string
    {
        $field = $d['meta']['subject_field'];

        if (!is_string($field) || '' === $field) {
            return '"meta.subject_field" must be a non-empty string.';
        }

        $input  = self::schema_properties($d, 'input_schema');
        $output = self::schema_properties($d, 'output_schema');

        if (!array_key_exists($field, $input) && !array_key_exists($field, $output)) {
            return sprintf('"meta.subject_field" names "%s", which is not an input or output property.', $field);
        }

        if (MeprApiSchema::is_class_n_name($field) || MeprApiSchema::is_class_p_name($field)) {
            return '"meta.subject_field" cannot name a Class P or Class N property.';
        }

        if (MeprApiSchema::is_sensitive_property($d, $field)) {
            return '"meta.subject_field" cannot name a sensitive property.';
        }

        $secret = MeprApiSchema::normalize_names((array) ($d['meta']['secret_output'] ?? []));
        if (in_array((string) MeprApiSchema::normalize_name($field), $secret, true)) {
            return '"meta.subject_field" cannot name a secret output property.';
        }

        return null;
    }

    /**
     * Tells whether the definition is annotated as readonly.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return boolean
     */
    public static function is_readonly(array $d): bool
    {
        return true === ($d['meta']['annotations']['readonly'] ?? null);
    }

    /**
     * Tells whether the operation is a gateway write, never a readonly one, that must declare a reconcile read.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return boolean
     */
    private static function requires_reconcile(array $d): bool
    {
        if (self::is_readonly($d)) {
            return false;
        }

        return self::has_gateway_write_token($d['action']);
    }

    /**
     * Tells whether an action name carries one of the gateway write tokens.
     *
     * @param string $action The action name.
     *
     * @return boolean
     */
    public static function has_gateway_write_token(string $action): bool
    {
        foreach (self::GATEWAY_WRITE_TOKENS as $token) {
            if (self::action_has_token($action, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validates the schemas for forbidden property names.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null
     */
    private static function validate_schemas(array $d): ?string
    {
        foreach (['input_schema', 'output_schema'] as $key) {
            $scan = MeprApiSchema::scan($d[$key]);

            foreach ($scan['names'] as $name) {
                if (MeprApiSchema::is_class_n_name($name)) {
                    return sprintf('"%s" declares the Class N property "%s".', $key, $name);
                }
            }

            if (null !== $scan['unsupported']) {
                return sprintf('"%s" uses the unsupported keyword "%s".', $key, $scan['unsupported']);
            }
        }

        if (array_key_exists('dry_run', self::schema_properties($d, 'output_schema'))) {
            return 'An output schema cannot declare a "dry_run" property.';
        }

        return null;
    }

    /**
     * Validates top level input property names against reserved names.
     *
     * @param array<string, mixed> $d The definition.
     *
     * @return string|null
     */
    private static function validate_input_names(array $d): ?string
    {
        $names = self::property_keys($d, 'input_schema');

        foreach ($names as $name) {
            if (self::is_bridge_reserved($name)) {
                return sprintf('The input property "%s" is reserved for bridges.', $name);
            }
        }

        if (!in_array('cli', $d['surfaces'], true)) {
            return null;
        }

        $aliases = $d['meta']['cli']['aliases'] ?? [];

        return self::validate_cli_aliases($names, $aliases) ?? self::validate_cli_flags($names, $aliases);
    }

    /**
     * Validates `meta.cli.aliases`.
     *
     * @param array<int, string> $names   The top level input property names.
     * @param mixed              $aliases The `meta.cli.aliases` value.
     *
     * @return string|null
     */
    private static function validate_cli_aliases(array $names, $aliases): ?string
    {
        if (!is_array($aliases)) {
            return '"meta.cli.aliases" must be a map of input property name to CLI flag.';
        }

        foreach ($aliases as $name => $alias) {
            if (!in_array((string) $name, $names, true)) {
                return sprintf('"meta.cli.aliases" names "%s", which is not an input property.', $name);
            }
            if (!is_string($alias) || 1 !== preg_match(self::FLAG_PATTERN, $alias)) {
                return sprintf('"meta.cli.aliases" must map "%s" to a lowercase CLI flag such as "user-id".', $name);
            }
        }

        return null;
    }

    /**
     * Validates the CLI flags that the input properties produce once aliases apply.
     *
     * @param array<int, string>    $names   The top level input property names.
     * @param array<string, string> $aliases The validated `meta.cli.aliases` map of property name to flag.
     *
     * @return string|null
     */
    private static function validate_cli_flags(array $names, array $aliases): ?string
    {
        $reserved = array_merge(self::CLI_GLOBAL_FLAGS, self::CLI_BASE_FLAGS);
        $flags    = [];

        foreach ($names as $name) {
            $alias = isset($aliases[$name]) && is_string($aliases[$name]) ? $aliases[$name] : $name;
            $flag  = self::normalize_flag($alias);

            if (1 !== preg_match(self::FLAG_PATTERN, $flag)) {
                return sprintf(
                    'The input property "%s" produces the invalid CLI flag "%s". Rename it through "meta.cli.aliases".',
                    $name,
                    $flag
                );
            }
            if (self::is_bridge_reserved($flag)) {
                return sprintf('The CLI flag "%s" of the input property "%s" is reserved for bridges.', $flag, $name);
            }
            if (in_array($flag, $reserved, true)) {
                return sprintf(
                    'The input property "%s" collides with a WP-CLI flag. Rename it through "meta.cli.aliases".',
                    $name
                );
            }
            if (isset($flags[$flag])) {
                return sprintf(
                    'The input properties "%s" and "%s" both produce the CLI flag "%s".',
                    $flags[$flag],
                    $name,
                    $flag
                );
            }

            $flags[$flag] = $name;
        }

        foreach ($flags as $flag => $name) {
            if (isset($flags[$flag . '-json'])) {
                return sprintf(
                    'The input property "%s" collides with the "%s-json" flag of "%s".',
                    $name,
                    $flag,
                    $flags[$flag . '-json']
                );
            }
        }

        return null;
    }

    /**
     * Tells whether a name, ignoring case and underscore or hyphen spelling, is reserved for bridges.
     *
     * @param string $name The input name or CLI flag.
     *
     * @return boolean
     */
    private static function is_bridge_reserved(string $name): bool
    {
        $reserved = array_map([self::class, 'normalize_flag'], self::BRIDGE_RESERVED_NAMES);

        return in_array(strtolower(self::normalize_flag($name)), $reserved, true);
    }

    /**
     * Gets the CLI flag spelling of a name.
     *
     * @param string $name The input name or alias.
     *
     * @return string
     */
    private static function normalize_flag(string $name): string
    {
        return str_replace('_', '-', $name);
    }

    /**
     * Validates that the name and (resource, action) pair are unused.
     *
     * @param array<string, mixed>                                                       $d        The definition.
     * @param array<string, array{definition: array<string, mixed>, provenance: string}> $accepted Accepted entries by name.
     *
     * @return string|null
     */
    private static function validate_uniqueness(array $d, array $accepted): ?string
    {
        if (isset($accepted[$d['name']])) {
            return sprintf('Duplicate operation name "%s".', $d['name']);
        }

        foreach ($accepted as $entry) {
            $other = $entry['definition'];
            if ($other['resource'] === $d['resource'] && $other['action'] === $d['action']) {
                return sprintf(
                    'Duplicate (resource, action) pair "%s", "%s", already used by %s.',
                    $d['resource'],
                    $d['action'],
                    $other['name']
                );
            }
        }

        return null;
    }

    /**
     * Validates that a reconcile read exists, is readonly and covers every surface of the write.
     *
     * @param array<string, mixed>                                                       $d     The write definition.
     * @param array<string, array{definition: array<string, mixed>, provenance: string}> $valid Accepted entries by name.
     *
     * @return string|null
     */
    private static function validate_reconcile(array $d, array $valid): ?string
    {
        $target = $d['meta']['reconcile']['operation'] ?? null;
        if (null === $target) {
            return null;
        }

        if (!isset($valid[$target])) {
            return sprintf('"meta.reconcile.operation" names "%s", which is not a registered operation.', $target);
        }

        $read = $valid[$target]['definition'];
        if (true !== $read['meta']['annotations']['readonly']) {
            return sprintf('"meta.reconcile.operation" "%s" must be readonly.', $target);
        }

        $missing = array_diff($d['surfaces'], $read['surfaces']);
        if ([] !== $missing) {
            return sprintf(
                '"meta.reconcile.operation" "%s" is missing the surfaces: %s.',
                $target,
                implode(', ', $missing)
            );
        }

        return null;
    }

    /**
     * Gets the effective top level properties of an input or output schema.
     *
     * @param array<string, mixed> $d   The definition.
     * @param string               $key The schema key, input_schema or output_schema.
     *
     * @return array<string|int, mixed> Property name => schema, as the schema declares them at the top level.
     */
    private static function schema_properties(array $d, string $key): array
    {
        return MeprApiSchema::properties($d[$key] ?? null);
    }

    /**
     * Gets the names of the effective top level properties of an input or output schema.
     *
     * @param array<string, mixed> $d   The definition.
     * @param string               $key The schema key, input_schema or output_schema.
     *
     * @return array<int, string>
     */
    private static function property_keys(array $d, string $key): array
    {
        return array_map('strval', array_keys(self::schema_properties($d, $key)));
    }

    /**
     * Tells whether a value is a list of unique, valid surfaces.
     *
     * @param mixed $value The value.
     *
     * @return boolean
     */
    private static function is_surface_list($value): bool
    {
        return MeprApiSchema::is_string_list($value)
            && count($value) === count(array_unique($value))
            && [] === array_diff($value, self::SURFACES);
    }

    /**
     * Applies a filter, keeping the fallback when a callback throws.
     *
     * @param string $hook     The filter name.
     * @param mixed  $value    The value to filter.
     * @param mixed  $fallback The value to use when the filter throws.
     * @param mixed  ...$args  Extra filter arguments.
     *
     * @return mixed The filtered value, or the fallback.
     */
    private static function safe_filter(string $hook, $value, $fallback, ...$args)
    {
        try {
            return apply_filters($hook, $value, ...$args);
        } catch (Throwable $e) {
            self::doing_it_wrong(
                __METHOD__,
                sprintf('The %s filter threw and was ignored: %s', $hook, $e->getMessage())
            );

            return $fallback;
        }
    }

    /**
     * Gets the name of a definition when it is a usable string.
     *
     * @param array<string, mixed> $definition The definition.
     *
     * @return string|null The name, or null when it is missing, not a string or blank.
     */
    private static function usable_name(array $definition): ?string
    {
        $name = $definition['name'] ?? null;

        return is_string($name) && '' !== trim($name) ? $name : null;
    }

    /**
     * Records and reports the skipped definitions.
     *
     * Each skipped definition has its own key. A plain name is the key unless
     * it is registered or already reported; then, and for a missing name, the
     * entry position is appended, as in `memberpress/members-list#2`.
     *
     * @param array<int, array{name: string|null, index: int, message: string}> $errors The skipped definitions.
     *
     * @return void
     */
    private static function publish_errors(array $errors): void
    {
        foreach ($errors as $error) {
            $name = $error['name'];
            $key  = $name ?? '(unnamed)';

            if (null === $name || isset(self::$operations[$name]) || isset(self::$errors[$name])) {
                $key .= '#' . $error['index'];
            }

            self::$errors[$key] = $error['message'];
            self::doing_it_wrong(
                __CLASS__ . '::build',
                sprintf('Skipped operation %s. %s', $key, $error['message'])
            );
        }
    }

    /**
     * Reports incorrect usage with the plugin version.
     *
     * @param string $function_name The function or method.
     * @param string $message       The message.
     *
     * @return void
     */
    private static function doing_it_wrong(string $function_name, string $message): void
    {
        _doing_it_wrong(
            esc_html($function_name),
            esc_html($message),
            esc_html(defined('MEPR_VERSION') ? MEPR_VERSION : '1.0.0')
        );
    }
}
