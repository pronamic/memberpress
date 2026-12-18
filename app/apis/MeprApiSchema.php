<?php

defined('ABSPATH') || exit;

/**
 * Schema layer of the API operations.
 *
 * Wraps the JSON Schema subset understood by `rest_validate_value_from_schema()`
 * with input coercion, property by property validation reporting JSON Pointer
 * paths, post validation sanitizing, the derived dry run and error schemas, the
 * Class N and Class P field policy, audit redaction and the shared money and
 * timestamp formatters.
 *
 * Undeclared keys follow two defaults. Validation treats an omitted
 * `additionalProperties` as open, as JSON Schema does (see additional_properties()).
 * The audit walk is an allow list: it keeps undeclared scalars only when the
 * node sets `additionalProperties` to exactly true, so an omitted value drops
 * them (see keeps_undeclared()).
 */
class MeprApiSchema
{
    public const REDACTED = '[redacted]';

    /**
     * Property names that must never appear on any surface (Class N).
     */
    public const CLASS_N_NAMES = [
        'api_keys',
        'service_account_id',
        'churn_buster_uuid',
        'login_name',
        'transaction_key',
        'signature_key',
        'public_key',
        'api_username',
        'api_password',
        'signature',
        'paypal_email',
        'token',
        'cc_last4',
        'cc_exp_month',
        'cc_exp_year',
        'brand',
        'last4',
        'exp_month',
        'exp_year',
        'ip_address',
        'payment_method_id',
        'gateway_order_id',
        '_mepr_cart_payment_intent_id',
        '_mepr_cart_setup_intent_id',
        '_mepr_cart_save_card',
        '_mepr_paypal_token',
        '_mepr_paypal_pro_token',
        'client_id',
        'client_secret',
        'auth_code',
        'webhook_id',
        'merchant_id',
        'location_id',
        'access_token',
        'secret_key',
        'public_id',
        'webhook_url',
    ];

    /**
     * Name prefixes that mark a Class N property.
     */
    public const CLASS_N_PREFIXES = ['_mepr_'];

    /**
     * Name suffixes that mark a Class N property.
     *
     * These cover the environment prefixed gateway settings (PayPal Commerce
     * `live_` and `test_`, PayPal Vaulting and Square `sandbox_` and
     * `production_`, and Square `main_location_id`) and the `webhook_url` and
     * `service_webhook_url` values. Each suffix needs the underscore so that
     * an unrelated name that merely ends in the same letters does not match. A name
     * equal to a suffix matches it.
     */
    public const CLASS_N_SUFFIXES = [
        '_client_id',
        '_client_secret',
        '_auth_code',
        '_webhook_id',
        '_merchant_id',
        '_location_id',
        '_access_token',
        '_secret_key',
        '_public_id',
        '_webhook_url',
    ];

    /**
     * Property names withheld by default from output (Class P).
     */
    public const CLASS_P_NAMES = ['trans_num', 'subscr_id'];

    /**
     * Currencies with three decimal places.
     */
    public const THREE_DECIMAL_CURRENCIES = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /**
     * The absolute date formats `format_timestamp()` accepts.
     */
    public const TIMESTAMP_FORMATS = [
        'Y-m-d H:i:s',
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i:sP',
        'Y-m-d\TH:i:s.u',
        'Y-m-d\TH:i:s.uP',
        'Y-m-d',
    ];

    /**
     * The schema kinds `schema_for()` understands.
     */
    public const KINDS = ['input', 'output', 'dry_run', 'error'];

    /**
     * The `format` values a published schema keeps. Every other value is a CLI hint.
     */
    private const PUBLISHED_FORMATS = ['date-time', 'date', 'email', 'uri'];

    /**
     * The deepest level of a value the schema layer and the runner walk before failing closed.
     */
    public const MAX_DEPTH = 32;

    /**
     * Schema keywords that hold a map of names to schemas.
     */
    private const MAP_KEYWORDS = [
        'properties',
        '$defs',
        'definitions',
        'dependentSchemas',
        'dependencies',
    ];

    /**
     * Schema keywords whose value is data, never a schema, so a walk skips them.
     */
    private const LITERAL_KEYWORDS = ['enum', 'const', 'default', 'examples'];

    /**
     * Schema keywords whose value is a list or map that names properties.
     */
    private const NAME_LIST_KEYWORDS = ['required', 'dependentRequired'];

    /**
     * Schema keywords whose map keys name properties.
     */
    private const NAME_MAP_KEYWORDS = ['properties', 'dependencies', 'dependentSchemas'];

    /**
     * Schema keywords operation schemas cannot use.
     *
     * References hide properties from the registry and WordPress cannot validate them.
     * patternProperties can admit property names the registry cannot enumerate.
     * Composition keywords other than oneOf and anyOf, and conditionals, would
     * need support in every walker, and WordPress does not implement them: all
     * properties are declared at the top level of their node. dependentRequired
     * is not enforced by WordPress or by the input validator, so it is rejected
     * rather than silently skipped. A oneOf or anyOf
     * branch may hold `required` only.
     */
    public const UNSUPPORTED_KEYWORDS = [
        '$ref',
        '$dynamicRef',
        '$recursiveRef',
        'patternProperties',
        'allOf',
        'not',
        'if',
        'then',
        'else',
        'dependentSchemas',
        'dependencies',
        'dependentRequired',
    ];

    /**
     * Normalizes a property name for comparison: lowercase, hyphen as underscore.
     *
     * Every Class N, Class P, secret and field exception comparison goes through
     * this one normalizer. Only ASCII letters change case, so the result does not
     * depend on the process locale.
     *
     * @param integer|string $name The name.
     *
     * @return integer|string Integers are returned unchanged.
     */
    public static function normalize_name($name)
    {
        return is_string($name) ? self::ascii_lower(str_replace('-', '_', $name)) : $name;
    }

    /**
     * Lowercases ASCII letters only, whatever the process locale.
     *
     * @param string $value The value.
     *
     * @return string
     */
    public static function ascii_lower(string $value): string
    {
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /**
     * Uppercases ASCII letters only, whatever the process locale.
     *
     * @param string $value The value.
     *
     * @return string
     */
    public static function ascii_upper(string $value): string
    {
        return strtr($value, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    }

    /**
     * Normalizes a list of property names.
     *
     * @param array<int|string, mixed> $names The names.
     *
     * @return array<int, string>
     */
    public static function normalize_names(array $names): array
    {
        return array_values(array_map([self::class, 'normalize_name'], array_map('strval', $names)));
    }

    /**
     * Tells whether a property name is Class N (never on any surface).
     *
     * A name is Class N when it is listed, starts with a listed prefix or
     * ends with a listed suffix. The checks are byte safe, so a name of any
     * length or with a NUL byte cannot slip past them. Matching ignores case and treats a hyphen like
     * an underscore.
     *
     * @param string $name The property name.
     *
     * @return boolean
     */
    public static function is_class_n_name(string $name): bool
    {
        $name = self::normalize_name($name);

        if (in_array($name, self::CLASS_N_NAMES, true)) {
            return true;
        }

        foreach (self::CLASS_N_PREFIXES as $prefix) {
            if (0 === strpos($name, $prefix)) {
                return true;
            }
        }

        foreach (self::CLASS_N_SUFFIXES as $suffix) {
            if (strlen($name) >= strlen($suffix) && substr($name, -strlen($suffix)) === $suffix) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether a property name is Class P (withheld by default).
     *
     * Matching ignores case and treats a hyphen like an underscore.
     *
     * @param string $name The property name.
     *
     * @return boolean
     */
    public static function is_class_p_name(string $name): bool
    {
        return in_array(self::normalize_name($name), self::CLASS_P_NAMES, true);
    }

    /**
     * Tells whether the audit payload withholds a property name.
     *
     * A name is withheld when it is Class P and not allowed on the surface, or
     * when `$secret` lists it. Names compare through normalize_name().
     *
     * @param string             $name    The property name.
     * @param array<int, string> $allowed The Class P names allowed on the surface.
     * @param array<int, string> $secret  Extra property names always withheld.
     *
     * @return boolean
     */
    public static function is_audit_withheld(string $name, array $allowed = [], array $secret = []): bool
    {
        $allowed = self::normalize_names($allowed);
        $secret  = self::normalize_names($secret);

        return self::is_withheld_normalized((string) self::normalize_name($name), $allowed, $secret);
    }

    /**
     * Tells whether the audit payload withholds an already normalized property name.
     *
     * @param string             $name    The normalized property name.
     * @param array<int, string> $allowed The normalized Class P names allowed on the surface.
     * @param array<int, string> $secret  The normalized extra names always withheld.
     *
     * @return boolean
     */
    private static function is_withheld_normalized(string $name, array $allowed, array $secret): bool
    {
        if (in_array($name, $secret, true)) {
            return true;
        }

        return in_array($name, self::CLASS_P_NAMES, true) && !in_array($name, $allowed, true);
    }

    /**
     * Lists every property name a schema declares, at any depth.
     *
     * @param mixed $schema A schema node.
     *
     * @return array<int, string>
     */
    public static function property_names($schema): array
    {
        return self::scan($schema)['names'];
    }

    /**
     * Scans a schema for the names it declares and the first unsupported keyword it uses.
     *
     * Names come from `properties` keys, `required` entries, `dependentRequired`
     * and `dependencies` keys and entries, at any depth.
     *
     * @param mixed $schema A schema node.
     *
     * @return array{names: array<int, string>, unsupported: string|null}
     */
    public static function scan($schema): array
    {
        $found = [
            'names'       => [],
            'unsupported' => null,
        ];

        self::walk($schema, $found);

        return $found;
    }

    /**
     * Tells whether a oneOf or anyOf list has a branch that holds more than `required`.
     *
     * @param array<string|int, mixed> $branches The branches.
     *
     * @return boolean
     */
    private static function has_declaring_branch(array $branches): bool
    {
        foreach ($branches as $branch) {
            $node = self::node($branch);

            if (null === $node || [] !== array_diff(array_keys($node), ['required'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether a node has a oneOf or anyOf whose branches may declare types of their own.
     *
     * Branches that hold only `required` add no alternative type, so the node
     * is still typed by its own `type`.
     *
     * @param array<string, mixed> $schema The schema node.
     *
     * @return boolean
     */
    private static function has_type_branches(array $schema): bool
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!isset($schema[$keyword])) {
                continue;
            }

            $branches = self::node($schema[$keyword]);
            if (null === $branches || self::has_declaring_branch($branches)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walks a schema node, collecting what scan() reports.
     *
     * Visits every array or object value of every keyword except the ones that
     * hold literal data, so subschemas under keywords unknown to the registry
     * are inspected too.
     *
     * @param mixed                $schema A schema node.
     * @param array<string, mixed> $found  The findings, extended in place.
     *
     * @return void
     */
    private static function walk($schema, array &$found): void
    {
        $node = self::node($schema);
        if (null === $node) {
            return;
        }

        foreach ($node as $keyword => $value) {
            if (in_array($keyword, self::LITERAL_KEYWORDS, true)) {
                continue;
            }
            if (in_array($keyword, self::UNSUPPORTED_KEYWORDS, true)) {
                $found['unsupported'] ??= (string) $keyword;

                // The names a dependentRequired entry lists still count as declared, so a Class N name in it is caught.
                if (!in_array($keyword, self::NAME_LIST_KEYWORDS, true)) {
                    continue;
                }
            }

            $children = self::node($value);
            if (null === $children) {
                continue;
            }

            if (in_array($keyword, ['oneOf', 'anyOf'], true) && self::has_declaring_branch($children)) {
                $found['unsupported'] ??= $keyword . ' branch with keywords other than required';
            }

            if ('items' === $keyword && [] !== $children && $children === array_values($children)) {
                $found['unsupported'] ??= 'items (list of schemas)';
                continue;
            }

            if (in_array($keyword, self::NAME_LIST_KEYWORDS, true)) {
                $found['names'] = array_merge($found['names'], self::declared_names($children));
                continue;
            }

            if (in_array($keyword, self::NAME_MAP_KEYWORDS, true)) {
                $found['names'] = array_merge($found['names'], array_map('strval', array_keys($children)));
            }

            if (!in_array($keyword, self::MAP_KEYWORDS, true)) {
                self::walk($children, $found);
                continue;
            }

            foreach ($children as $child) {
                if ('dependencies' === $keyword && self::is_string_list($child)) {
                    $found['names'] = array_merge($found['names'], $child);
                    continue;
                }
                self::walk($child, $found);
            }
        }
    }

    /**
     * Gets the names in a `required` list or a `dependentRequired` map.
     *
     * @param array<string|int, mixed> $value The list or map.
     *
     * @return array<int, string>
     */
    private static function declared_names(array $value): array
    {
        $names = [];

        foreach ($value as $key => $entry) {
            if (is_string($key)) {
                $names[] = $key;
            }
            if (is_string($entry)) {
                $names[] = $entry;
            }
            if (is_array($entry)) {
                $names = array_merge($names, array_filter($entry, 'is_string'));
            }
        }

        return $names;
    }

    /**
     * Normalizes a schema node to an array, converting objects.
     *
     * @param mixed $node The value.
     *
     * @return array<string|int, mixed>|null The array, or null when the value is not an array or object.
     */
    public static function node($node): ?array
    {
        if (is_object($node)) {
            return get_object_vars($node);
        }

        return is_array($node) ? $node : null;
    }

    /**
     * Tells whether a value is a list of strings.
     *
     * @param mixed $value The value.
     *
     * @return boolean
     */
    public static function is_string_list($value): bool
    {
        return is_array($value) && $value === array_values($value) && array_filter($value, 'is_string') === $value;
    }

    /**
     * Lists the Class N names a schema declares.
     *
     * @param mixed $schema A schema node.
     *
     * @return array<int, string>
     */
    public static function class_n_names_in($schema): array
    {
        $names = array_filter(self::property_names($schema), [self::class, 'is_class_n_name']);

        return array_values(array_unique($names));
    }

    /**
     * Gets a published schema of an operation for a surface.
     *
     * @param string $name    The operation name.
     * @param string $surface The surface the schema is published on.
     * @param string $kind    One of `input`, `output`, `dry_run` or `error`.
     *
     * @return array<string, mixed>|null Null for an unknown operation or kind, for an operation that is not on the
     *                                   surface, and for `dry_run` on a readonly operation.
     */
    public static function schema_for(string $name, string $surface, string $kind): ?array
    {
        $definition = MeprApiRegistry::get($name);

        if (null === $definition || !in_array($surface, $definition['surfaces'], true)) {
            return null;
        }

        return self::published($definition, $surface, $kind);
    }

    /**
     * Builds the published form of a schema of an operation.
     *
     * The published form leaves out the top level properties `meta.field_exceptions` does not allow on the
     * surface, and the properties flagged `x-mepr-operator` unless the surface is `cli`. It drops the
     * `sensitive` and `x-mepr-operator` keywords and every `format` value but the standard ones, and moves a
     * top level `oneOf` into the description. A null surface stands for every surface of the operation: a
     * field is left out only when no surface may receive it, and operator properties are left out.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param string|null          $surface    The surface, or null for every surface.
     * @param string               $kind       One of `input`, `output`, `dry_run` or `error`.
     *
     * @return array<string, mixed>|null Null for an unknown kind, and for `dry_run` on a readonly operation.
     */
    public static function published(array $definition, ?string $surface, string $kind): ?array
    {
        if (!in_array($kind, self::KINDS, true)) {
            return null;
        }

        if ('error' === $kind) {
            return self::error_schema();
        }

        if ('input' === $kind) {
            $schema = $definition['input_schema'];
        } elseif ('output' === $kind) {
            $schema = $definition['output_schema'];
        } elseif (MeprApiRegistry::is_readonly($definition)) {
            return null;
        } else {
            $schema = self::dry_run_schema($definition);
        }

        $omitted = 'input' === $kind ? [] : self::denied_fields($definition, $surface);

        $removed = [];

        foreach (self::properties($schema) as $field => $property) {
            if (
                in_array((string) self::normalize_name((string) $field), $omitted, true)
                || ('cli' !== $surface && !empty($property['x-mepr-operator']))
            ) {
                unset($schema['properties'][$field]);
                $removed[] = $field;
            }
        }

        if (isset($schema['required'])) {
            $schema['required'] = array_values(array_diff((array) $schema['required'], $removed));
        }

        return self::flatten_one_of(self::publish_node($schema));
    }

    /**
     * Lists the normalized names `meta.field_exceptions` denies on a surface.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param string|null          $surface    The surface, or null for a name denied on every surface of the operation.
     *
     * @return array<int, string>
     */
    private static function denied_fields(array $definition, ?string $surface): array
    {
        $denied = null;

        foreach (null === $surface ? (array) $definition['surfaces'] : [$surface] as $each) {
            $names  = MeprApiRunner::field_policy($definition, $each)['denied'];
            $denied = null === $denied ? $names : array_values(array_intersect($denied, $names));
        }

        return $denied ?? [];
    }

    /**
     * Drops the keywords a published schema does not carry from a node and its children.
     *
     * @param mixed $node A schema node.
     *
     * @return mixed The node.
     */
    private static function publish_node($node)
    {
        if (!is_array($node)) {
            return $node;
        }

        unset($node['sensitive'], $node['x-mepr-operator']);

        if (isset($node['format']) && !in_array($node['format'], self::PUBLISHED_FORMATS, true)) {
            unset($node['format']);
        }

        foreach (['properties', 'oneOf', 'anyOf'] as $key) {
            if (is_array($node[$key] ?? null)) {
                $node[$key] = array_map([self::class, 'publish_node'], $node[$key]);
            }
        }

        foreach (['items', 'additionalProperties'] as $key) {
            if (is_array($node[$key] ?? null)) {
                $node[$key] = self::publish_node($node[$key]);
            }
        }

        return $node;
    }

    /**
     * Moves a top level `oneOf` of `required` branches into the description.
     *
     * @param array<string, mixed> $schema The schema.
     *
     * @return array<string, mixed>
     */
    private static function flatten_one_of(array $schema): array
    {
        if (!isset($schema['oneOf'])) {
            return $schema;
        }

        $branches = [];

        foreach ((array) $schema['oneOf'] as $branch) {
            $required = is_array($branch) ? (array) ($branch['required'] ?? []) : [];

            if ($required) {
                $branches[] = implode(' and ', $required);
            }
        }

        unset($schema['oneOf']);

        if ($branches) {
            $rule                  = 'Exactly one of these is required: ' . implode(', ', $branches) . '.';
            $schema['description'] = trim(((string) ($schema['description'] ?? '')) . ' ' . $rule);
        }

        return $schema;
    }

    /**
     * Derives the dry run schema from the output schema.
     *
     * Every output key becomes optional. `dry_run`, `would_change` and `checks`
     * are required, plus `would_call_gateway`, `gateway` and `checks_not_run`
     * for gateway actions.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return array<string, mixed>
     */
    public static function dry_run_schema(array $definition): array
    {
        $output     = $definition['output_schema'];
        $properties = self::properties($output);
        $required   = ['dry_run', 'would_change', 'checks'];

        $properties['dry_run']      = [
            'type' => 'boolean',
            'enum' => [true],
        ];
        $properties['would_change'] = [
            'type'  => 'array',
            'items' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['field', 'old', 'new'],
                'properties'           => [
                    'field' => ['type' => 'string'],
                    'old'   => ['type' => ['string', 'null']],
                    'new'   => ['type' => ['string', 'null']],
                ],
            ],
        ];
        $properties['checks']       = [
            'type'  => 'array',
            'items' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['name', 'passed'],
                'properties'           => [
                    'name'   => ['type' => 'string'],
                    'passed' => ['type' => 'boolean'],
                ],
            ],
        ];

        if (self::is_gateway_action($definition)) {
            $required[]                       = 'would_call_gateway';
            $required[]                       = 'gateway';
            $required[]                       = 'checks_not_run';
            $properties['would_call_gateway'] = ['type' => 'boolean'];
            $properties['gateway']            = ['type' => 'string'];
        }

        $properties['checks_not_run'] = [
            'type'  => 'array',
            'items' => ['type' => 'string'],
        ];

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => $required,
            'properties'           => $properties,
        ];
    }

    /**
     * Gets the schema of the `error` entry, the same for every operation.
     *
     * `properties` lists every detail key any type can carry. `oneOf` narrows
     * the entry per type to the keys `MeprApiException::DETAIL_KEYS` allows for it.
     *
     * @return array<string, mixed>
     */
    public static function error_schema(): array
    {
        $reasons = [];
        foreach (MeprApiException::REASONS as $list) {
            $reasons = array_merge($reasons, $list);
        }

        $id      = ['type' => ['string', 'integer']];
        $details = [
            'committed'       => ['type' => ['boolean', 'null']],
            'subject'         => $id,
            'reconcile'       => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'properties'           => [
                    'operation' => ['type' => 'string'],
                    'id'        => $id,
                    'field'     => ['type' => 'string'],
                ],
            ],
            'reason'          => [
                'type' => 'string',
                'enum' => array_values(array_unique($reasons)),
            ],
            'fields'          => [
                'type'                 => 'object',
                'additionalProperties' => ['type' => 'string'],
            ],
            'gateway'         => ['type' => 'string'],
            'action'          => ['type' => 'string'],
            'gateway_code'    => ['type' => 'string'],
            'refund_done'     => ['type' => 'boolean'],
            'resource'        => ['type' => 'string'],
            'id'              => $id,
            'next_action'     => [
                'type' => 'string',
                'enum' => MeprApiException::NEXT_ACTIONS,
            ],
            'partial'         => ['type' => 'boolean'],
            'amount_refunded' => ['type' => ['string', 'number']],
            'retryable'       => ['type' => 'boolean'],
        ];

        $per_type = [];
        foreach (MeprApiException::DETAIL_KEYS as $type => $keys) {
            $type_details = [
                'type'                 => 'object',
                'additionalProperties' => false,
            ];
            if ($keys) {
                $type_details['properties'] = array_intersect_key($details, array_flip($keys));
            }

            $per_type[] = [
                'type'       => 'object',
                'properties' => [
                    'type'    => [
                        'type' => 'string',
                        'enum' => [$type],
                    ],
                    'details' => $type_details,
                ],
            ];
        }

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['type', 'message', 'details'],
            'properties'           => [
                'type'    => [
                    'type' => 'string',
                    'enum' => MeprApiException::TYPES,
                ],
                'message' => ['type' => 'string'],
                'details' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => $details,
                ],
            ],
            'oneOf'                => $per_type,
        ];
    }

    /**
     * Applies schema defaults and coerces the string values of the top level entries.
     *
     * Declared properties follow their own schema. Undeclared keys follow
     * `additionalProperties` when it is a schema.
     *
     * @param array<string, mixed> $schema The input schema.
     * @param array<string, mixed> $input  The input.
     *
     * @return array<string, mixed>
     */
    public static function prepare_input(array $schema, array $input): array
    {
        $properties = (array) ($schema['properties'] ?? []);

        foreach ($properties as $key => $property_schema) {
            $has_default = is_array($property_schema) && array_key_exists('default', $property_schema);
            if ($has_default && !array_key_exists($key, $input)) {
                $input[$key] = self::to_plain($property_schema['default'], false);
            }
        }

        foreach ($input as $key => $value) {
            $child_schema = self::child_schema($schema, $key);
            if (null !== $child_schema) {
                $input[$key] = self::coerce($value, $child_schema);
            }
        }

        return $input;
    }

    /**
     * Coerces a string value to the type its schema declares.
     *
     * Only strings are touched, and arrays and objects are walked so nested
     * strings follow their own schema. A failed coercion leaves the value
     * unchanged so validation reports it. A schema that declares `string` among
     * its types keeps strings as they are, since a string is already valid.
     * Otherwise each non null type is tried in order and the first conversion wins, and an empty
     * string or the literal `null` becomes null.
     *
     * @param mixed                $value  The value.
     * @param array<string, mixed> $schema The schema node.
     *
     * @return mixed
     */
    public static function coerce($value, array $schema)
    {
        if (is_array($value)) {
            return self::coerce_children($value, $schema);
        }

        if (!is_string($value) || self::has_type_branches($schema)) {
            return $value;
        }

        $types    = array_values(array_filter((array) ($schema['type'] ?? []), 'is_string'));
        $nullable = in_array('null', $types, true);
        $types    = array_values(array_diff($types, ['null']));

        if (in_array('string', $types, true)) {
            return $value;
        }

        if ($nullable && ('' === $value || 'null' === $value)) {
            return null;
        }

        foreach ($types as $type) {
            $converted = self::coerce_string($value, $type, $schema);

            if (null !== $converted) {
                return $converted[0];
            }
        }

        return $value;
    }

    /**
     * Converts a string to one declared type.
     *
     * @param string               $value  The string.
     * @param string               $type   The JSON type name.
     * @param array<string, mixed> $schema The schema node.
     *
     * @return array{0: mixed}|null The converted value in a list, or null when the string does not convert.
     */
    private static function coerce_string(string $value, string $type, array $schema): ?array
    {
        switch ($type) {
            case 'integer':
                $integer = self::parse_int_string($value);

                return null === $integer ? null : [$integer];
            case 'number':
                return self::is_representable_number($value) ? [$value + 0] : null;
            case 'boolean':
                $boolean = self::parse_bool_string($value);

                return null === $boolean ? null : [$boolean];
            case 'array':
            case 'object':
                if ('json' !== ($schema['format'] ?? '')) {
                    return null;
                }
                $decoded = json_decode($value, true);

                return is_array($decoded) ? [self::coerce_children($decoded, $schema)] : null;
            default:
                return null;
        }
    }

    /**
     * Coerces the children of an array value by their own schema nodes.
     *
     * @param array<mixed>         $value  The value.
     * @param array<string, mixed> $schema The schema node of the value.
     *
     * @return array<mixed>
     */
    private static function coerce_children(array $value, array $schema): array
    {
        foreach ($value as $key => $child) {
            $child_schema = self::child_schema($schema, $key);
            if (null !== $child_schema) {
                $value[$key] = self::coerce($child, $child_schema);
            }
        }

        return $value;
    }

    /**
     * Finds the schema node that describes a child of an array value.
     *
     * @param array<string, mixed> $schema The schema node of the parent.
     * @param integer|string       $key    The child key.
     *
     * @return array<string, mixed>|null
     */
    private static function child_schema(array $schema, $key): ?array
    {
        $properties = self::properties($schema);
        $child      = null;

        if (isset($properties[$key]) && is_array($properties[$key])) {
            $child = $properties[$key];
        } elseif (isset($schema['items']) && is_array($schema['items']) && is_int($key)) {
            $child = $schema['items'];
        } elseif (isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
            $child = $schema['additionalProperties'];
        }

        return $child;
    }

    /**
     * Gets the properties a schema node declares.
     *
     * @param mixed $schema A schema node.
     *
     * @return array<string|int, mixed> Property name => schema.
     */
    public static function properties($schema): array
    {
        $schema = self::node($schema);

        return null === $schema ? [] : (self::node($schema['properties'] ?? null) ?? []);
    }

    /**
     * Lists the names of the properties flagged `sensitive` at any depth of a schema.
     *
     * A property whose `items` or `additionalProperties` node is sensitive is
     * listed too, since every child of it is protected.
     *
     * @param mixed   $schema A schema node.
     * @param integer $depth  The current depth.
     *
     * @return array<int, string> The names, as declared.
     */
    public static function sensitive_names($schema, int $depth = 0): array
    {
        $schema = self::node($schema);
        if (null === $schema || $depth > self::MAX_DEPTH) {
            return [];
        }

        $names = [];

        foreach (self::properties($schema) as $name => $property) {
            $property = self::node($property) ?? [];
            $names    = array_merge($names, self::sensitive_names($property, $depth + 1));

            if (self::is_sensitive_node($property) || self::has_sensitive_children($property)) {
                $names[] = (string) $name;
            }
        }

        foreach (['items', 'additionalProperties'] as $keyword) {
            $names = array_merge($names, self::sensitive_names($schema[$keyword] ?? null, $depth + 1));
        }

        return array_values(array_unique($names));
    }

    /**
     * Tells whether a top level input or output property of an operation is sensitive.
     *
     * Names compare through normalize_name(), so the spelling of the field does not matter.
     *
     * @param array<string, mixed>|null $definition The operation definition, when resolved.
     * @param string                    $field      The property name, in any spelling.
     *
     * @return boolean
     */
    public static function is_sensitive_property(?array $definition, string $field): bool
    {
        $field = (string) self::normalize_name($field);

        foreach (['input_schema', 'output_schema'] as $key) {
            foreach (self::properties($definition[$key] ?? null) as $name => $property) {
                if (self::normalize_name((string) $name) !== $field || !is_array($property)) {
                    continue;
                }

                if (self::is_sensitive_node($property)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Tells whether a schema node holds a secret: flagged `sensitive` or of the `password` format.
     *
     * @param array<string|int, mixed> $schema The schema node.
     *
     * @return boolean
     */
    public static function is_sensitive_node(array $schema): bool
    {
        return !empty($schema['sensitive']) || 'password' === ($schema['format'] ?? '');
    }

    /**
     * Tells whether the `items` or `additionalProperties` node of a schema is flagged `sensitive`.
     *
     * @param array<string|int, mixed> $schema The schema node.
     *
     * @return boolean
     */
    private static function has_sensitive_children(array $schema): bool
    {
        foreach (['items', 'additionalProperties'] as $keyword) {
            $child = self::node($schema[$keyword] ?? null);

            if (null !== $child && self::is_sensitive_node($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validates a value property by property so each failure is reported.
     *
     * Messages are the validator's fixed texts. Submitted values are never echoed.
     * A list is never an object. When no property fails, the keywords of the
     * root itself (type, size limits, `oneOf`, `anyOf` and the like) are checked
     * the way validate_node() checks them for a child, and a failure is reported
     * at the root path `/`.
     *
     * @param array<string, mixed> $schema The input schema.
     * @param array<string, mixed> $input  The input after coercion.
     *
     * @return array<string, string> JSON Pointer path to message.
     */
    public static function validate(array $schema, array $input): array
    {
        if ([] !== $input && self::is_list($input)) {
            return ['/' => 'input is not of type object.'];
        }

        $fields = [];

        self::validate_object($input, $schema, '', $fields);

        if (!$fields) {
            $own   = self::own_schema($schema);
            $names = self::one_of_required($schema);

            if (null !== $names) {
                unset($own['oneOf']);
            }

            $valid = rest_validate_value_from_schema($input, $own + ['type' => 'object'], 'input');
            if (is_wp_error($valid)) {
                $fields['/'] = self::message($valid);
            } elseif (null !== $names && !self::matches_one_branch($names, $input)) {
                $fields['/'] = self::one_of_message($names);
            }
        }

        return $fields;
    }

    /**
     * Gets the keys each branch of a top level `oneOf` requires.
     *
     * @param array<string, mixed> $schema The input schema.
     *
     * @return array<int, array<int, string>>|null One list of keys per branch, or null when there is no
     *                                             `oneOf` or a branch holds more than `required`.
     */
    private static function one_of_required(array $schema): ?array
    {
        $branches = $schema['oneOf'] ?? null;
        $names    = [];

        if (!is_array($branches) || [] === $branches) {
            return null;
        }

        foreach ($branches as $branch) {
            $required = is_array($branch) && array_keys($branch) === ['required'] ? $branch['required'] : null;

            if (!is_array($required) || !$required || array_filter($required, 'is_string') !== $required) {
                return null;
            }

            $names[] = array_values($required);
        }

        return $names;
    }

    /**
     * Tells whether an input has the keys of exactly one branch of a top level `oneOf`.
     *
     * @param array<int, array<int, string>> $names The keys each branch requires.
     * @param array<string, mixed>           $input The input.
     *
     * @return boolean
     */
    private static function matches_one_branch(array $names, array $input): bool
    {
        $matching = array_filter($names, static function (array $keys) use ($input): bool {
            return [] === array_diff($keys, array_keys($input));
        });

        return 1 === count($matching);
    }

    /**
     * Builds the message of a failed top level `oneOf`.
     *
     * @param array<int, array<int, string>> $names The keys each branch requires.
     *
     * @return string
     */
    private static function one_of_message(array $names): string
    {
        $labels = array_map(static function (array $keys): string {
            return implode(' and ', $keys);
        }, $names);
        $last   = array_pop($labels);

        return sprintf('Provide exactly one of %s.', $labels ? implode(', ', $labels) . ' or ' . $last : $last);
    }

    /**
     * Strips the keywords that describe children from a schema node.
     *
     * @param array<string, mixed> $schema The schema node.
     *
     * @return array<string, mixed> The keywords that describe the value itself.
     */
    private static function own_schema(array $schema): array
    {
        return array_diff_key($schema, [
            'properties'           => 1,
            'required'             => 1,
            'additionalProperties' => 1,
            'items'                => 1,
        ]);
    }

    /**
     * Whether an array is a list: keys 0 to n - 1 in order. An empty array is a list.
     *
     * @param array<mixed> $data The array.
     *
     * @return boolean
     */
    public static function is_list(array $data): bool
    {
        return array_keys($data) === array_keys(array_keys($data));
    }

    /**
     * Validates the properties of an object value.
     *
     * @param array<mixed>         $value   The value.
     * @param array<string, mixed> $schema  The schema node.
     * @param string               $pointer The JSON Pointer of the value.
     * @param array<string,string> $fields  The failures, by reference.
     *
     * @return void
     */
    private static function validate_object(array $value, array $schema, string $pointer, array &$fields): void
    {
        foreach ((array) ($schema['required'] ?? []) as $required) {
            if (is_string($required) && !array_key_exists($required, $value)) {
                $fields[self::pointer($pointer, $required)] = 'This field is required.';
            }
        }

        $properties = self::properties($schema);

        foreach ($value as $key => $child) {
            $path         = self::pointer($pointer, (string) $key);
            $child_schema = null;
            if (isset($properties[$key]) && is_array($properties[$key])) {
                $child_schema = $properties[$key];
            }

            /*
             * The root walk covers every descendant at its real depth, so only the root
             * children are checked. Children of the input root sit at depth 1, the same
             * boundary to_plain() normalizes to.
             */
            $flaw = '' === $pointer ? self::input_flaw($child, 1) : null;
            if (null !== $flaw) {
                $fields[$path] = self::flaw_message($flaw, $path, $child_schema ?? []);
                continue;
            }

            if (null === $child_schema) {
                $additional = self::additional_properties($schema);
                if (false === $additional) {
                    $fields[$path] = 'Unknown property.';
                } elseif (is_array($additional)) {
                    self::validate_node($child, $additional, $path, $fields);
                }
                continue;
            }

            self::validate_node($child, $child_schema, $path, $fields);
        }
    }

    /**
     * Gets the `additionalProperties` of a schema node for validation, open when omitted.
     *
     * @param array<string, mixed> $schema The schema node.
     *
     * @return boolean|array<string, mixed> False for a closed object, true or a schema for an open one.
     */
    private static function additional_properties(array $schema)
    {
        $additional = $schema['additionalProperties'] ?? true;

        return is_array($additional) || is_bool($additional) ? $additional : true;
    }

    /**
     * Tells whether the audit walk keeps the undeclared scalar keys of a node.
     *
     * Unlike validation, which treats an omitted `additionalProperties` as open,
     * the audit keeps them only when the node sets it to exactly true.
     *
     * @param array<string, mixed> $schema The schema node.
     *
     * @return boolean
     */
    private static function keeps_undeclared(array $schema): bool
    {
        return true === ($schema['additionalProperties'] ?? false);
    }

    /**
     * Validates one value, descending into objects and lists that declare children.
     *
     * @param mixed                $value   The value.
     * @param array<string, mixed> $schema  The schema node.
     * @param string               $pointer The JSON Pointer of the value.
     * @param array<string,string> $fields  The failures, by reference.
     *
     * @return void
     */
    private static function validate_node($value, array $schema, string $pointer, array &$fields): void
    {
        if (is_array($value) && [] !== $value && self::is_list($value) && self::is_object_only($schema)) {
            $fields[$pointer] = sprintf('%s is not of type object.', $pointer);

            return;
        }

        $has_children = isset($schema['properties'])
            || isset($schema['items'])
            || isset($schema['additionalProperties']);
        $descends     = is_array($value) && $has_children;

        if (!$descends) {
            $lenient = self::lenient_type($value, $schema);
            if (null !== $lenient) {
                $fields[$pointer] = sprintf('%s is not of type %s.', $pointer, $lenient);

                return;
            }

            $valid = rest_validate_value_from_schema($value, $schema, $pointer);
            if (is_wp_error($valid)) {
                $fields[$pointer] = self::message($valid);
            }

            return;
        }

        $walks_object = isset($schema['properties']) || isset($schema['additionalProperties']);
        $own          = self::own_schema($schema);
        if (!$walks_object && isset($schema['required'])) {
            $own['required'] = $schema['required'];
        }

        $valid = rest_validate_value_from_schema($value, $own, $pointer);
        if (is_wp_error($valid)) {
            $fields[$pointer] = self::message($valid);

            return;
        }

        if ($walks_object) {
            self::validate_object($value, $schema, $pointer, $fields);
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            foreach ($value as $index => $child) {
                self::validate_node($child, $schema['items'], self::pointer($pointer, (string) $index), $fields);
            }
        }
    }

    /**
     * Opens a container the way a JSON encoder reads it.
     *
     * `JsonSerializable` goes through `jsonSerialize()` until the result is not
     * `JsonSerializable`, array containers through their contents and any other
     * object through its public properties. Other values are returned unchanged.
     *
     * @param mixed        $value      The value.
     * @param boolean|null $was_object Set to true when an object was opened into an array.
     *
     * @return mixed An array for a container, otherwise the value.
     *
     * @throws UnexpectedValueException When `jsonSerialize()` results chain past MAX_DEPTH.
     */
    public static function open_container($value, ?bool &$was_object = null)
    {
        $was_object = false;

        for ($hops = 0; $value instanceof JsonSerializable; $hops++) {
            if ($hops > self::MAX_DEPTH) {
                throw new UnexpectedValueException('The value is nested too deeply.');
            }

            $value = $value->jsonSerialize();
        }

        if ($value instanceof ArrayObject || $value instanceof ArrayIterator) {
            $was_object = true;

            return $value->getArrayCopy();
        }

        if (is_object($value)) {
            $was_object = true;

            return get_object_vars($value);
        }

        return $value;
    }

    /**
     * Turns a value into plain data by opening every container at every depth.
     *
     * Containers are opened once, so what is validated is what is delivered. In
     * strict mode (output) a depth overflow, a non finite number or a leaf that
     * cannot be encoded throws, and a map that was an object stays a stdClass so
     * an empty one still encodes as `{}`. Otherwise (input) containers become
     * arrays, and anything unexpected is left for input_flaw() to report.
     *
     * @param mixed   $value  The value.
     * @param boolean $strict Whether to throw on values that cannot be encoded.
     * @param integer $depth  The current depth.
     *
     * @return mixed
     *
     * @throws UnexpectedValueException In strict mode, when the value cannot be turned into plain data.
     */
    public static function to_plain($value, bool $strict, int $depth = 0)
    {
        $was_object = false;

        try {
            if ($depth > self::MAX_DEPTH) {
                throw new UnexpectedValueException('The value is nested too deeply.');
            }

            $opened = self::open_container($value, $was_object);
        } catch (UnexpectedValueException $e) {
            if ($strict) {
                throw $e;
            }

            return $value;
        }

        if (!is_array($opened)) {
            if ($strict && ((is_float($opened) && !is_finite($opened)) || (null !== $opened && !is_scalar($opened)))) {
                throw new UnexpectedValueException('The value cannot be encoded.');
            }

            return $opened;
        }

        $plain = [];
        foreach ($opened as $key => $child) {
            $plain[$key] = self::to_plain($child, $strict, $depth + 1);
        }

        return $strict && $was_object ? (object) $plain : $plain;
    }

    /**
     * Tells whether a node accepts objects only, so a list never conforms.
     *
     * @param array<string, mixed> $schema The schema node.
     *
     * @return boolean
     */
    private static function is_object_only(array $schema): bool
    {
        return isset($schema['type']) && ['object'] === array_values(array_diff((array) $schema['type'], ['null']));
    }

    /**
     * Parses an optionally signed string of digits into an integer.
     *
     * Leading zeros are ignored. A value outside the integer range is not
     * representable, so it is never saturated.
     *
     * @param string $value The string.
     *
     * @return integer|null Null when the string is not digits or does not fit an integer.
     */
    public static function parse_int_string(string $value): ?int
    {
        if (!preg_match('/^-?\d+\z/', $value)) {
            return null;
        }

        $integer = filter_var((string) preg_replace('/^(-?)0+(?=\d)/', '$1', $value), FILTER_VALIDATE_INT);

        return false === $integer ? null : $integer;
    }

    /**
     * Parses a boolean string, ignoring case: true or 1, false or 0.
     *
     * @param string $value The string.
     *
     * @return boolean|null Null when the string is not a boolean spelling.
     */
    public static function parse_bool_string(string $value): ?bool
    {
        $value = strtolower($value);

        if (in_array($value, ['true', '1'], true)) {
            return true;
        }

        return in_array($value, ['false', '0'], true) ? false : null;
    }

    /**
     * Whether a numeric string converts to a finite number without losing its magnitude.
     *
     * Infinite results and underflow to zero of a non zero mantissa are failures.
     *
     * @param string $value The string.
     *
     * @return boolean
     */
    private static function is_representable_number(string $value): bool
    {
        if (!is_numeric($value)) {
            return false;
        }

        $float = (float) $value;

        if (!is_finite($float)) {
            return false;
        }

        return 0.0 !== $float || 1 !== preg_match('/[1-9]/', (string) preg_replace('/[eE].*$/', '', $value));
    }

    /**
     * Finds what makes a value unrepresentable as input, at any depth.
     *
     * A float that is infinite or not a number cannot be encoded as JSON, so it
     * is never valid input. Walks arrays and objects, opening containers the way
     * the runner does: `JsonSerializable` through `jsonSerialize()` and array
     * containers through their contents. Nesting deeper than MAX_DEPTH and
     * a leaf that is neither null nor scalar, such as a resource, are flaws of
     * their own.
     *
     * @param mixed   $value The value.
     * @param integer $depth The depth of the value counted from the input root, as to_plain() counts it.
     *
     * @return string|null `non_finite`, `too_deep`, `unencodable`, or null when the value is fine.
     */
    private static function input_flaw($value, int $depth): ?string
    {
        if (is_float($value)) {
            return is_finite($value) ? null : 'non_finite';
        }

        if (!(is_array($value) || is_object($value))) {
            return null === $value || is_scalar($value) ? null : 'unencodable';
        }

        if ($depth > self::MAX_DEPTH) {
            return 'too_deep';
        }

        try {
            $opened = self::open_container($value);
        } catch (UnexpectedValueException $e) {
            return 'too_deep';
        }

        if (!is_array($opened)) {
            return self::input_flaw($opened, $depth + 1);
        }

        foreach ($opened as $child) {
            $flaw = self::input_flaw($child, $depth + 1);
            if (null !== $flaw) {
                return $flaw;
            }
        }

        return null;
    }

    /**
     * Words the failure of a value that is not representable as input.
     *
     * @param string               $flaw    The flaw input_flaw() found.
     * @param string               $pointer The JSON Pointer of the value.
     * @param array<string, mixed> $schema  The schema node of the value, empty when undeclared.
     *
     * @return string
     */
    private static function flaw_message(string $flaw, string $pointer, array $schema): string
    {
        $messages = [
            'too_deep'    => sprintf('%s is nested too deeply.', $pointer),
            'unencodable' => sprintf('%s holds a value that cannot be encoded.', $pointer),
        ];

        return $messages[$flaw] ?? sprintf('%s is not of type %s.', $pointer, self::number_type($schema));
    }

    /**
     * Names the numeric type a property declares for an error message: `integer` or `number`.
     *
     * @param array<string, mixed> $schema The property schema.
     *
     * @return string
     */
    private static function number_type(array $schema): string
    {
        $types = array_filter((array) ($schema['type'] ?? []), 'is_string');

        return in_array('integer', $types, true) && !in_array('number', $types, true) ? 'integer' : 'number';
    }

    /**
     * Finds the type a value must be reported as when it passes the validator only by WordPress leniency.
     *
     * WordPress accepts the integers 0 and 1 as booleans, numeric strings as
     * numbers, a string as an array and an empty string as an object. Typed
     * values are never coerced, so the callback would receive the wrong type: an
     * integer in a boolean only property, a string coercion could not convert,
     * such as an out of range integer or an infinite number, or a string in a
     * property that declares an array or an object and not a string.
     *
     * @param mixed                $value  The value after coercion.
     * @param array<string, mixed> $schema The schema node.
     *
     * @return string|null The type to report (`boolean`, `integer`, `number`, `array` or `object`), else null.
     */
    private static function lenient_type($value, array $schema): ?string
    {
        if (self::has_type_branches($schema)) {
            return null;
        }

        $types = array_filter((array) ($schema['type'] ?? []), 'is_string');

        if (is_int($value)) {
            $others = array_intersect($types, ['integer', 'number', 'string']);

            return in_array('boolean', $types, true) && !$others ? 'boolean' : null;
        }

        if (!is_string($value) || in_array('string', $types, true)) {
            return null;
        }

        /*
         * A numeric string is reported as a number type first. Any other string
         * is reported as an array or an object: WordPress takes a comma list for
         * an array and an empty string for an object, but only format json
         * strings decode, and coercion has done that already.
         */
        $candidates = is_numeric($value) ? ['integer', 'number', 'array', 'object'] : ['array', 'object'];

        foreach ($candidates as $type) {
            if (in_array($type, $types, true)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Builds a child JSON Pointer, escaping the key per RFC 6901.
     *
     * @param string $parent The parent pointer.
     * @param string $key    The key.
     *
     * @return string
     */
    public static function pointer(string $parent, string $key): string
    {
        return $parent . '/' . str_replace(['~', '/'], ['~0', '~1'], $key);
    }

    /**
     * Reads a validator error as plain text.
     *
     * @param WP_Error $error The error.
     *
     * @return string
     */
    private static function message(WP_Error $error): string
    {
        return wp_strip_all_tags($error->get_error_message());
    }

    /**
     * Sanitizes string values after validation.
     *
     * Strings use `sanitize_text_field`. A sensitive node (flagged `sensitive` or of the
     * `password` format) is returned as it is, so a secret is never altered, and
     * `textarea` uses `sanitize_textarea_field`. Custom field values and `html` strings are left
     * for the service to normalize.
     *
     * @param mixed                $value  The value.
     * @param array<string, mixed> $schema The schema node for the value.
     *
     * @return mixed
     */
    public static function sanitize($value, array $schema)
    {
        if (self::is_sensitive_node($schema) || in_array($schema['format'] ?? '', ['custom-field', 'html'], true)) {
            return $value;
        }

        if (is_string($value)) {
            switch ($schema['format'] ?? '') {
                case 'textarea':
                    return sanitize_textarea_field($value);
                default:
                    return sanitize_text_field($value);
            }
        }

        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $child) {
            $child_schema = self::child_schema($schema, $key);
            $value[$key]  = self::sanitize($child, $child_schema ?? []);
        }

        return $value;
    }

    /**
     * Redacts a value for the audit payload by walking its schema.
     *
     * Properties flagged `sensitive` or of the `password` format become `[redacted]`, and so do Class P
     * properties unless `$allowed` lists them at the top level. Keys the schema does not declare
     * are dropped, except scalar values of open objects (Class N keys never stay, declared or not,
     * and Class P or secret names inside open objects are redacted like declared
     * ones). Names compare through normalize_name(). A map that redaction leaves
     * empty is returned as an empty PHP array, so the audit copy encodes as `[]`
     * and not `{}`.
     *
     * @param mixed                $value   The value.
     * @param array<string, mixed> $schema  The schema node for the value.
     * @param array<int, string>   $allowed The Class P names allowed on the surface.
     * @param array<int, string>   $secret  Extra property names always redacted.
     *
     * @return mixed
     */
    public static function redact($value, array $schema, array $allowed = [], array $secret = [])
    {
        return self::redact_node($value, $schema, self::normalize_names($allowed), self::normalize_names($secret));
    }

    /**
     * Redacts one node for redact(), with the name lists already normalized.
     *
     * @param mixed                $value   The value.
     * @param array<string, mixed> $schema  The schema node for the value.
     * @param array<int, string>   $allowed The normalized Class P names allowed on the surface.
     * @param array<int, string>   $secret  The normalized extra names always redacted.
     *
     * @return mixed
     */
    private static function redact_node($value, array $schema, array $allowed, array $secret)
    {
        if (self::is_sensitive_node($schema)) {
            return self::REDACTED;
        }

        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        if (!is_array($value)) {
            return $value;
        }

        $out = [];

        foreach ($value as $key => $child) {
            $name = is_string($key) ? self::normalize_name($key) : null;

            if (null !== $name && self::is_class_n_name($name)) {
                continue;
            }

            $child_schema = self::child_schema($schema, $key);
            $withheld     = null !== $name && self::is_withheld_normalized($name, $allowed, $secret);

            if (null === $child_schema) {
                if (self::keeps_undeclared($schema) && (is_scalar($child) || null === $child)) {
                    $out[$key] = $withheld ? self::REDACTED : $child;
                }
                continue;
            }

            $out[$key] = $withheld ? self::REDACTED : self::redact_node($child, $child_schema, [], $secret);
        }

        return $out;
    }

    /**
     * Tells whether a result is the envelope of a list operation.
     *
     * Only an operation whose action is `list` can return one.
     *
     * @param array<string, mixed> $data       The result data.
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return boolean
     */
    public static function is_list_result(array $data, array $definition): bool
    {
        if (!MeprApiRegistry::action_has_token((string) ($definition['action'] ?? ''), 'list')) {
            return false;
        }

        $envelope = ['total', 'page', 'per_page'];

        foreach ($envelope as $key) {
            if (!array_key_exists($key, $data)) {
                return false;
            }
        }

        return isset($data['items']) && is_array($data['items']) && self::is_list($data['items']);
    }

    /**
     * Gets the list total of a post query.
     *
     * WP_Query skips the count when the requested page is empty, so a page past
     * the end counts the same filters on the first page instead.
     *
     * @param WP_Query $query The list query.
     *
     * @return integer
     */
    public static function list_total(WP_Query $query): int
    {
        if ($query->posts || (int) $query->get('paged') <= 1) {
            return (int) $query->found_posts;
        }

        $count = new WP_Query(array_merge($query->query, [
            'paged'          => 1,
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]));

        return (int) $count->found_posts;
    }

    /**
     * Formats a money amount with the decimal places of its currency.
     *
     * @param float|integer|string $amount   The amount.
     * @param string               $currency The ISO 4217 currency code.
     *
     * @return string For example `12.50`, `1200` for a zero decimal currency or `1.234` for a three decimal one.
     *
     * @throws InvalidArgumentException When the amount is not numeric or not finite.
     */
    public static function format_money($amount, string $currency): string
    {
        if (!is_numeric($amount) || !is_finite((float) $amount)) {
            throw new InvalidArgumentException('The amount must be a finite number.');
        }

        $formatted = number_format((float) $amount, self::currency_decimals($currency), '.', '');

        return 1 === preg_match('/^-0(\.0+)?\z/', $formatted) ? substr($formatted, 1) : $formatted;
    }

    /**
     * Gets the number of decimal places of a currency.
     *
     * @param string $currency The ISO 4217 currency code.
     *
     * @return integer 0, 2 or 3.
     */
    private static function currency_decimals(string $currency): int
    {
        $code = self::ascii_upper($currency);

        if (MeprCurrencyService::is_zero_decimal($code)) {
            return 0;
        }

        return in_array($code, self::THREE_DECIMAL_CURRENCIES, true) ? 3 : 2;
    }

    /**
     * Formats a timestamp as ISO 8601 UTC.
     *
     * Accepts an integer Unix timestamp, a string of 9 to 11 digits as a Unix
     * timestamp, or an absolute date string in one of TIMESTAMP_FORMATS. Relative
     * phrases, other digit strings and dates that do not exist are unparsable.
     *
     * @param integer|string|null $value A Unix timestamp or a date string. Strings without a zone are read as UTC.
     *
     * @return string|null Null for an empty, zero or unparsable value.
     */
    public static function format_timestamp($value): ?string
    {
        if (null === $value || '' === $value || 0 === $value || '0' === $value) {
            return null;
        }

        if (is_string($value) && 0 === strpos($value, '0000-00-00')) {
            return null;
        }

        $date = self::parse_timestamp($value);

        return null === $date ? null : $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Parses a timestamp value into a date.
     *
     * @param integer|string $value A Unix timestamp or an absolute date string.
     *
     * @return DateTimeImmutable|null Null when the value is not an accepted spelling.
     */
    private static function parse_timestamp($value): ?DateTimeImmutable
    {
        if (is_int($value) || (is_string($value) && 1 === preg_match('/^\d{9,11}\z/', $value))) {
            return new DateTimeImmutable('@' . $value);
        }

        if (!is_string($value)) {
            return null;
        }

        $utc = new DateTimeZone('UTC');

        foreach (self::TIMESTAMP_FORMATS as $format) {
            $date   = DateTimeImmutable::createFromFormat('!' . $format, $value, $utc);
            $errors = DateTimeImmutable::getLastErrors();

            $clean = !is_array($errors) || (0 === $errors['warning_count'] && 0 === $errors['error_count']);

            if (false !== $date && $clean) {
                return $date;
            }
        }

        return null;
    }

    /**
     * Whether the operation is a gateway action.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return boolean
     */
    private static function is_gateway_action(array $definition): bool
    {
        return isset($definition['meta']['reconcile'])
            || MeprApiRegistry::has_gateway_write_token((string) $definition['action']);
    }
}
