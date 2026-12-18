<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Generates the `wp memberpress <resource> <action>` commands from the API registry.
 *
 * The generator only describes commands: names, synopses, help and handlers. Running a command is the job
 * of MeprCliOperationCommand, which calls the operation through MeprApiRunner. Registration with WP-CLI
 * stays in MeprCli, so everything here can be exercised without a WP-CLI process.
 */
class MeprCliGenerator
{
    public const KIND_POSITIONAL = 'positional';
    public const KIND_SCALAR     = 'scalar';
    public const KIND_BOOLEAN    = 'boolean';
    public const KIND_LIST       = 'list';
    public const KIND_JSON       = 'json';

    /**
     * A value that is either a single word or a JSON document, for a union of scalar and structured types.
     */
    public const KIND_SCALAR_OR_JSON = 'scalar_or_json';

    /**
     * The JSON types a single command-line word cannot hold.
     */
    public const STRUCTURED_TYPES = ['array', 'object'];

    /**
     * The suffix of the flag that takes a JSON document.
     */
    public const JSON_SUFFIX = '-json';

    /**
     * Output formats of a list command.
     */
    public const LIST_FORMATS = ['table', 'json', 'csv', 'yaml', 'ids'];

    /**
     * Output formats of every other command.
     */
    public const RECORD_FORMATS = ['table', 'json', 'csv', 'yaml'];

    /**
     * Builds the commands to register, keyed by full command name.
     *
     * Resource groups come first so every command finds its parent. Each entry holds the callable and the
     * `WP_CLI::add_command()` arguments. An operation that cannot be built, such as one whose
     * `meta.cli.handler` cannot be resolved to a callable, whose `meta.cli.positional` names an input that
     * cannot be positional, or whose inputs would share a flag or produce a flag WP-CLI reads as a negation,
     * is passed to `$on_failure` and left out, so the other operations still build. A `$on_failure` that
     * throws is ignored.
     *
     * @param callable|null $on_failure Called with the operation definition and the throwable of a failure.
     *
     * @return array<string, array{callable: mixed, args: array<string, mixed>}>
     */
    public static function commands(?callable $on_failure = null): array
    {
        $groups = [];
        $leaves = [];

        foreach (MeprApiRegistry::all(['surface' => 'cli']) as $definition) {
            try {
                $leaf = self::leaf($definition);
            } catch (\Throwable $e) {
                self::report_failure($on_failure, $definition, $e);

                continue;
            }

            $group = MeprCli::ROOT . ' ' . self::resource_slug($definition);

            if (!isset($groups[$group])) {
                $groups[$group] = [
                    'callable' => 'MeprCliNamespace',
                    'args'     => ['shortdesc' => self::group_description($definition)],
                ];
            }

            $leaves[self::command_name($definition)] = $leaf;
        }

        ksort($groups);
        ksort($leaves);

        return array_merge($groups, $leaves);
    }

    /**
     * Passes a failed operation to the failure callback, ignoring anything the callback throws.
     *
     * @param callable|null        $on_failure The failure callback, if any.
     * @param array<string, mixed> $definition The operation definition that failed.
     * @param \Throwable           $failure    What made the operation fail.
     *
     * @return void
     */
    private static function report_failure(?callable $on_failure, array $definition, \Throwable $failure): void
    {
        if (null === $on_failure) {
            return;
        }

        try {
            $on_failure($definition, $failure);
        } catch (\Throwable $ignored) {
            // The operation stays skipped and the other commands still register.
            unset($ignored);
        }
    }

    /**
     * Builds the entry of one generated command.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return array{callable: mixed, args: array<string, mixed>}
     */
    private static function leaf(array $definition): array
    {
        $specs = self::flag_specs($definition);

        return [
            'callable' => self::callable_for($definition),
            'args'     => [
                'shortdesc' => self::first_line(self::description_of($definition)),
                'longdesc'  => self::longdesc($definition),
                'synopsis'  => self::synopsis($definition, $specs),
            ],
        ];
    }

    /**
     * Gets the full WP-CLI command name of an operation.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return string For example `memberpress member progress-get`.
     */
    public static function command_name(array $definition): string
    {
        $action = self::slug((string) $definition['action']);

        return MeprCli::ROOT . ' ' . self::resource_slug($definition) . ' ' . $action;
    }

    /**
     * Maps the input properties of an operation to command-line parameters.
     *
     * Positional parameters come first, in the order `meta.cli.positional` lists them, and an optional one
     * may not come before a required one. Each entry carries the input name, its flag, its kind, whether the
     * runner requires it, whether `--all` fills it in, see filled_by_all(), and its schema.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return array<int, array{name: string, flag: string, kind: string, required: boolean, filled_by_all: boolean, schema: array<string, mixed>}>
     *
     * @throws MeprCliGeneratorException When `meta.cli.positional` is not a valid list of positional inputs or
     *                                   lists an optional input before a required one, or when two inputs
     *                                   share a flag or a flag that can be given bare starts with `no-`.
     */
    public static function flag_specs(array $definition): array
    {
        $schema     = (array) ($definition['input_schema'] ?? []);
        $properties = (array) ($schema['properties'] ?? []);
        $required   = (array) ($schema['required'] ?? []);
        $cli        = (array) ($definition['meta']['cli'] ?? []);
        $aliases    = isset($cli['aliases']) && is_array($cli['aliases']) ? $cli['aliases'] : [];
        $positional = self::positional_names($cli, $properties);

        $specs = [];

        foreach ($properties as $name => $property) {
            $name     = (string) $name;
            $property = is_array($property) ? $property : [];
            $alias    = isset($aliases[$name]) && is_string($aliases[$name]) ? $aliases[$name] : $name;

            $specs[$name] = [
                'name'          => $name,
                'flag'          => self::slug($alias),
                'kind'          => self::kind_of($name, $property, $positional),
                'required'      => in_array($name, $required, true) && !array_key_exists('default', $property),
                'filled_by_all' => self::filled_by_all($definition, $name),
                'schema'        => $property,
            ];
        }

        $ordered = [];

        foreach ($positional as $name) {
            if (isset($specs[$name])) {
                $ordered[] = $specs[$name];
                unset($specs[$name]);
            }
        }

        self::check_positional_order($ordered);
        self::check_flag_names(array_merge($ordered, array_values($specs)));

        return array_merge($ordered, array_values($specs));
    }

    /**
     * Checks that the command-line names of the parameters are each given once and WP-CLI passes them on.
     *
     * The `-json` name an input adds can meet the plain flag of another input. WP-CLI reads
     * a bare `--no-name` as `name=false`, so a flag that starts with `no-` and can be given bare, a boolean,
     * is refused. A flag that takes a value, as in `--no-name=<value>`, is kept.
     *
     * @param array<int, array<string, mixed>> $specs The parameter specs.
     *
     * @return void
     *
     * @throws MeprCliGeneratorException When two inputs share a name or a bare flag starts with `no-`.
     */
    private static function check_flag_names(array $specs): void
    {
        $owners = [];

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- configuration error for the command log, not rendered output.
        foreach ($specs as $spec) {
            if (self::KIND_POSITIONAL === $spec['kind']) {
                continue;
            }

            foreach (self::flag_names($spec) as $flag) {
                if (0 === strpos($flag, 'no-') && self::can_be_bare($spec, $flag)) {
                    throw self::invalid_meta(sprintf(
                        'The input "%s" produces the flag --%s, which WP-CLI reads as a negation. '
                        . 'Rename it through meta.cli.aliases',
                        $spec['name'],
                        $flag
                    ));
                }

                if (isset($owners[$flag]) && $owners[$flag] !== $spec['name']) {
                    throw self::invalid_meta(sprintf(
                        'The inputs "%s" and "%s" both produce the flag --%s. Rename one through meta.cli.aliases',
                        $owners[$flag],
                        $spec['name'],
                        $flag
                    ));
                }

                $owners[$flag] = $spec['name'];
            }
        }
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * Whether a flag of a parameter can be given without a value.
     *
     * Only a boolean flag is given bare, every other flag takes `--name=<value>`.
     *
     * @param array<string, mixed> $spec The parameter spec.
     * @param string               $flag The flag name, without the leading dashes.
     *
     * @return boolean
     */
    private static function can_be_bare(array $spec, string $flag): bool
    {
        return self::KIND_BOOLEAN === $spec['kind'] && $flag === $spec['flag'];
    }

    /**
     * Checks that no optional positional parameter comes before a required one.
     *
     * WP-CLI fills positionals by position, so a required one after an optional one could never be reached
     * without the optional one. Required and optional follow the synopsis, see synopsis_required().
     *
     * @param array<int, array<string, mixed>> $positionals The positional parameter specs, in order.
     *
     * @return void
     *
     * @throws MeprCliGeneratorException When an optional positional comes before a required one.
     */
    private static function check_positional_order(array $positionals): void
    {
        $optional = null;

        foreach ($positionals as $spec) {
            if (!self::synopsis_required($spec)) {
                $optional = $optional ?? $spec['name'];

                continue;
            }

            if (null !== $optional) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- configuration error for the command log, not rendered output.
                throw self::invalid_meta(sprintf(
                    'meta.cli.positional lists the optional "%s" input before the required "%s" input',
                    $optional,
                    $spec['name']
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
        }
    }

    /**
     * Gets the input names `meta.cli.positional` lists, after checking each can be positional.
     *
     * A positional argument is a single word, so an input qualifies when at least one of its types is not
     * structured, see STRUCTURED_TYPES. An input that can only be a list or an object would need decoding
     * the command line does not offer for positionals.
     *
     * @param array<string, mixed> $cli        The `meta.cli` block of the operation.
     * @param array<string, mixed> $properties The input properties of the operation.
     *
     * @return array<int, string>
     *
     * @throws MeprCliGeneratorException When the list or one of its entries is not valid.
     */
    private static function positional_names(array $cli, array $properties): array
    {
        $configured = $cli['positional'] ?? [];

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- configuration error for the command log, not rendered output.
        if (!is_array($configured)) {
            throw self::invalid_meta('meta.cli.positional must be a list of input names');
        }

        $names = [];

        foreach ($configured as $name) {
            if (!is_string($name) || !isset($properties[$name])) {
                throw self::invalid_meta(sprintf(
                    'meta.cli.positional lists %s, which is not an input of the operation',
                    self::describe_value($name)
                ));
            }

            if (in_array($name, $names, true)) {
                throw self::invalid_meta(sprintf('meta.cli.positional lists the "%s" input twice', $name));
            }

            $types = self::types_of(is_array($properties[$name]) ? $properties[$name] : []);

            if (!self::scalar_types($types)) {
                throw self::invalid_meta(sprintf(
                    'meta.cli.positional lists the "%s" input, but an input of type %s cannot be positional',
                    $name,
                    implode(' or ', $types)
                ));
            }

            $names[] = $name;
        }
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

        return $names;
    }

    /**
     * Whether a parameter holds a secret, flagged `sensitive` or of the `password` format.
     *
     * Matches the schema, so the command treats as secret exactly what the runner redacts.
     *
     * @param array<string, mixed> $spec The parameter spec.
     *
     * @return boolean
     */
    public static function is_sensitive(array $spec): bool
    {
        return MeprApiSchema::is_sensitive_node(is_array($spec['schema'] ?? null) ? $spec['schema'] : []);
    }

    /**
     * Builds the array synopsis WP-CLI accepts for a command.
     *
     * Each item carries its help text, so `WP_CLI::add_command()` builds the OPTIONS section of `wp help`.
     *
     * @param array<string, mixed>             $definition The operation definition.
     * @param array<int, array<string, mixed>> $specs      The parameter specs.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function synopsis(array $definition, array $specs): array
    {
        $items = [];

        foreach ($specs as $spec) {
            foreach (self::synopsis_items($spec) as $item) {
                $items[] = $item;
            }
        }

        $texts    = self::help_texts($specs);
        $synopsis = [];

        foreach (array_merge($items, self::base_items($definition)) as $item) {
            if (!empty($texts[$item['name']])) {
                $item['description'] = $texts[$item['name']];
            }

            $synopsis[] = $item;
        }

        return $synopsis;
    }

    /**
     * Adds the `cli` block of an operation to its published form in the registry export.
     *
     * The block holds the command name, its synopsis and its flags, built from the items the generated command
     * registers. An operation that is not on the cli surface, or that cannot be built, is left as it is.
     *
     * @param array<string, mixed> $operation  The published operation.
     * @param array<string, mixed> $definition The raw operation definition.
     *
     * @return array<string, mixed> The operation, with a `cli` block when it has a generated command.
     */
    public static function export_operation(array $operation, array $definition): array
    {
        if (!in_array('cli', (array) ($definition['surfaces'] ?? []), true)) {
            return $operation;
        }

        try {
            $items = self::synopsis($definition, self::flag_specs($definition));
        } catch (MeprCliGeneratorException $e) {
            return $operation;
        }

        $operation['cli'] = [
            'command'  => self::command_name($definition),
            'synopsis' => \WP_CLI\SynopsisParser::render($items),
            'flags'    => array_values(array_filter($items, static function (array $item): bool {
                return 'positional' !== $item['type'];
            })),
        ];

        return $operation;
    }

    /**
     * Builds the long description shown by `wp help` after the options.
     *
     * The first line of the description is the short description, so only the lines after it remain.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return string
     */
    public static function longdesc(array $definition): string
    {
        return trim(implode("\n", array_slice(self::lines(self::description_of($definition)), 1)));
    }

    /**
     * Gets the description of an operation, empty when it is missing or not a string.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return string
     */
    private static function description_of(array $definition): string
    {
        $description = $definition['description'] ?? '';

        return is_string($description) ? $description : '';
    }

    /**
     * Whether an operation returns a list envelope.
     *
     * Matches the runner, which reads a result as a list when a hyphen separated token of the action is `list`.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return boolean
     */
    public static function is_list(array $definition): bool
    {
        $properties = (array) ($definition['output_schema']['properties'] ?? []);

        return MeprApiRegistry::action_has_token((string) ($definition['action'] ?? ''), 'list')
            && isset($properties['items'], $properties['total'], $properties['page'], $properties['per_page']);
    }

    /**
     * Whether `--all` fills in an input of an operation, so the input is optional on the command line.
     *
     * `--all` sends the page number of a list itself, and its page size when largest_page_size() finds one.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param string               $name       The input name.
     *
     * @return boolean
     */
    public static function filled_by_all(array $definition, string $name): bool
    {
        if (!self::is_list($definition)) {
            return false;
        }

        return 'page' === $name || ('per_page' === $name && null !== self::largest_page_size($definition));
    }

    /**
     * Gets the declared `maximum` of the `per_page` input of an operation when its schema accepts that value.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return integer|float|null The page size, or null when there is none to send.
     */
    public static function largest_page_size(array $definition)
    {
        $schema  = $definition['input_schema']['properties']['per_page'] ?? null;
        $maximum = is_array($schema) ? ($schema['maximum'] ?? null) : null;

        if (!is_int($maximum) && !is_float($maximum)) {
            return null;
        }

        $errors = MeprApiSchema::validate(
            [
                'type'       => 'object',
                'properties' => ['per_page' => $schema],
            ],
            ['per_page' => $maximum]
        );

        return $errors ? null : $maximum;
    }

    /**
     * Whether an operation follows the paging contract of resyncs.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return boolean
     */
    public static function is_paged(array $definition): bool
    {
        $input  = (array) ($definition['input_schema']['properties'] ?? []);
        $output = (array) ($definition['output_schema']['properties'] ?? []);

        return isset($input['offset'], $input['limit'], $output['next_offset']);
    }

    /**
     * Whether an operation only reads.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return boolean
     */
    public static function is_readonly(array $definition): bool
    {
        return MeprApiRegistry::is_readonly($definition);
    }

    /**
     * Whether an operation is destructive.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return boolean
     */
    public static function is_destructive(array $definition): bool
    {
        return !empty($definition['meta']['annotations']['destructive']);
    }

    /**
     * Gets the types of a schema node other than `null`, without duplicates.
     *
     * Callers treat the result as a set, so the order the schema lists its types never matters.
     *
     * @param array<string, mixed> $schema The schema node.
     *
     * @return array<int, string> The types, `string` alone when none is declared.
     */
    public static function types_of(array $schema): array
    {
        $types = array_diff(array_filter((array) ($schema['type'] ?? []), 'is_string'), ['null']);

        return $types ? array_values(array_unique($types)) : ['string'];
    }

    /**
     * Gets the types of a list that a single command-line word can hold.
     *
     * @param array<int, string> $types The types, as types_of() returns them.
     *
     * @return array<int, string>
     */
    public static function scalar_types(array $types): array
    {
        return array_values(array_diff($types, self::STRUCTURED_TYPES));
    }

    /**
     * Converts a name to its command-line form.
     *
     * @param string $name The name.
     *
     * @return string
     */
    public static function slug(string $name): string
    {
        return str_replace('_', '-', $name);
    }

    /**
     * Gets the command-line names a parameter answers to.
     *
     * @param array<string, mixed> $spec The parameter spec.
     *
     * @return array<int, string>
     */
    public static function flag_names(array $spec): array
    {
        switch ($spec['kind']) {
            case self::KIND_LIST:
            case self::KIND_SCALAR_OR_JSON:
                return [$spec['flag'], $spec['flag'] . self::JSON_SUFFIX];
            case self::KIND_JSON:
                return [$spec['flag'] . self::JSON_SUFFIX];
            default:
                return [$spec['flag']];
        }
    }

    /**
     * Whether a parameter answers to both a plain flag and a `-json` flag.
     *
     * @param array<string, mixed> $spec The parameter spec.
     *
     * @return boolean
     */
    public static function has_plain_and_json(array $spec): bool
    {
        return in_array($spec['kind'], [self::KIND_LIST, self::KIND_SCALAR_OR_JSON], true);
    }

    /**
     * Picks how a parameter is given on the command line, KIND_POSITIONAL for a positional input and
     * value_kind() otherwise.
     *
     * @param string               $name       The input name.
     * @param array<string, mixed> $property   The input schema.
     * @param array<int, string>   $positional The positional input names.
     *
     * @return string One of the KIND_ constants.
     */
    private static function kind_of(string $name, array $property, array $positional): string
    {
        return in_array($name, $positional, true) ? self::KIND_POSITIONAL : self::value_kind($property);
    }

    /**
     * Picks how the value of an input is written, whether it is given as a flag, a positional argument or
     * at a prompt.
     *
     * The whole union of non-null types decides, whatever order the schema lists them in:
     *
     * - Only `boolean` is a boolean. A union of scalar types, booleans included, is a plain value, so the
     *   runner coerces the raw word and keeps it a string when `string` is allowed.
     * - Scalar and structured types together take a plain value or a JSON document.
     * - Structured types with `object` among them take a JSON document.
     * - An `array` is a comma list or a JSON document when its items allow a scalar type, and a JSON
     *   document otherwise.
     *
     * @param array<string, mixed> $property The input schema.
     *
     * @return string One of the KIND_ constants other than KIND_POSITIONAL.
     */
    public static function value_kind(array $property): string
    {
        $types  = self::types_of($property);
        $scalar = self::scalar_types($types);

        if (count($scalar) === count($types)) {
            return ['boolean'] === $scalar ? self::KIND_BOOLEAN : self::KIND_SCALAR;
        }

        if ($scalar) {
            return self::KIND_SCALAR_OR_JSON;
        }

        if (in_array('object', $types, true)) {
            return self::KIND_JSON;
        }

        $items = isset($property['items']) && is_array($property['items']) ? $property['items'] : [];

        return self::scalar_types(self::types_of($items)) ? self::KIND_LIST : self::KIND_JSON;
    }

    /**
     * Builds the synopsis items of one parameter.
     *
     * Required and optional follow synopsis_required(). Enum values become the accepted options only when
     * every one of them is a word the command line can type, see enum_options().
     *
     * @param array<string, mixed> $spec The parameter spec.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function synopsis_items(array $spec): array
    {
        $flag     = $spec['flag'];
        $required = self::synopsis_required($spec);
        $options  = self::enum_options($spec);

        switch ($spec['kind']) {
            case self::KIND_POSITIONAL:
                return [
                    [
                        'type'      => 'positional',
                        'name'      => $flag,
                        'optional'  => !$required,
                        'repeating' => false,
                    ],
                ];
            case self::KIND_BOOLEAN:
                return [
                    [
                        'type'     => 'assoc',
                        'name'     => $flag,
                        'optional' => true,
                        'value'    => [
                            'optional' => true,
                            'name'     => 'bool',
                        ],
                    ],
                ];
            case self::KIND_LIST:
            case self::KIND_SCALAR_OR_JSON:
                return [
                    self::assoc($flag, true, $flag, [], true),
                    self::assoc($flag . self::JSON_SUFFIX, true, 'json', [], true),
                ];
            case self::KIND_JSON:
                return [self::assoc($flag . self::JSON_SUFFIX, !$required, 'json', [], !$required)];
            default:
                return [self::assoc($flag, !$required, $flag, $options, !$required)];
        }
    }

    /**
     * Whether a parameter is required in the synopsis.
     *
     * WP-CLI rejects a missing required parameter before the command runs, so a parameter the command can
     * still supply is never required here: a sensitive one, see is_sensitive(), which it prompts for, one
     * `--all` fills in, see filled_by_all(). The runner still requires the input.
     *
     * @param array<string, mixed> $spec The parameter spec.
     *
     * @return boolean
     */
    private static function synopsis_required(array $spec): bool
    {
        return $spec['required']
            && !self::is_sensitive($spec)
            && empty($spec['filled_by_all']);
    }

    /**
     * Gets the enum values of a parameter as the options WP-CLI checks.
     *
     * WP-CLI compares the typed word with each option, so an enum with a value that is not a string or a
     * number, such as `null`, `true` or an object, gives no options and the runner validates it instead.
     *
     * @param array<string, mixed> $spec The parameter spec.
     *
     * @return array<int, string>
     */
    private static function enum_options(array $spec): array
    {
        $enum = $spec['schema']['enum'] ?? null;

        if (!is_array($enum) || !$enum) {
            return [];
        }

        foreach ($enum as $value) {
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                return [];
            }
        }

        return array_values(array_map('strval', $enum));
    }

    /**
     * Builds an `--name=<value>` synopsis item.
     *
     * @param string             $name     The flag name.
     * @param boolean            $optional Whether it may be omitted.
     * @param string             $value    The placeholder name.
     * @param array<int, string> $options  The accepted values.
     * @param boolean            $bare     Whether WP-CLI hands a bare flag to the command instead of dropping it
     *                                     with a warning, so the command can refuse it.
     *
     * @return array<string, mixed>
     */
    private static function assoc(
        string $name,
        bool $optional,
        string $value,
        array $options,
        bool $bare = false
    ): array {
        $item = [
            'type'     => 'assoc',
            'name'     => $name,
            'optional' => $optional,
            'value'    => [
                'optional' => $bare,
                'name'     => $value,
            ],
        ];

        if ($options) {
            $item['options'] = $options;
        }

        return $item;
    }

    /**
     * Builds the synopsis items every command of this shape shares.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function base_items(array $definition): array
    {
        $list     = self::is_list($definition);
        $readonly = self::is_readonly($definition);
        $formats  = $list ? self::LIST_FORMATS : self::RECORD_FORMATS;
        $items    = [self::assoc('format', true, 'format', $formats)];

        if ($list || $readonly) {
            $items[] = self::assoc('fields', true, 'fields', []);
        }

        if (!$list && $readonly) {
            $items[] = self::assoc('field', true, 'field', []);
        }

        if ($list) {
            $items[] = self::flag_item('all');
        }

        if (!$readonly) {
            $items[] = self::flag_item('porcelain');
            $items[] = self::flag_item('dry-run');
        }

        if (self::is_destructive($definition)) {
            $items[] = self::flag_item('yes');
        }

        return $items;
    }

    /**
     * Builds a `[--name]` synopsis item.
     *
     * @param string $name The flag name.
     *
     * @return array<string, mixed>
     */
    private static function flag_item(string $name): array
    {
        return [
            'type'     => 'flag',
            'name'     => $name,
            'optional' => true,
        ];
    }

    /**
     * Gets the help text of every command-line name.
     *
     * @param array<int, array<string, mixed>> $specs The parameter specs.
     *
     * @return array<string, string>
     */
    private static function help_texts(array $specs): array
    {
        $texts = [
            'format'    => 'Output format.',
            'fields'    => 'Comma separated fields to show.',
            'field'     => 'Print one field of the record.',
            'all'       => 'Fetch every page of the list.',
            'porcelain' => 'Print only the id of the written record.',
            'dry-run'   => 'Preview the change without saving it.',
            'yes'       => 'Skip the confirmation prompt.',
        ];

        foreach ($specs as $spec) {
            $description = $spec['schema']['description'] ?? '';
            $description = is_string($description) ? $description : '';

            $warning = self::is_sensitive($spec)
                ? ' Passing it on the command line is discouraged: it can end up in shell history and process lists.'
                : '';

            foreach (self::flag_names($spec) as $flag) {
                $is_json = self::has_plain_and_json($spec) && $flag !== $spec['flag'];
                $suffix  = $is_json ? ' Accepts a JSON document.' : '';

                $texts[$flag] = trim($description . $suffix . $warning);
            }
        }

        return $texts;
    }

    /**
     * Gets the callable WP-CLI runs for an operation.
     *
     * With `meta.cli.handler` the handler replaces the generated callback and receives the generated one as
     * its third argument, so it can extend rather than replace. A handler left out or set to null keeps the
     * generated callback.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return callable
     *
     * @throws MeprCliGeneratorException When `meta.cli.handler` is set but cannot be resolved to a callable.
     */
    private static function callable_for(array $definition)
    {
        $configured = $definition['meta']['cli']['handler'] ?? null;
        $handler    = null === $configured ? null : self::resolve_handler($configured);
        $command    = new MeprCliOperationCommand($definition);
        $generated  = static function ($args, $assoc_args) use ($command) {
            $command->run((array) $args, (array) $assoc_args);
        };

        if (null === $handler) {
            return $generated;
        }

        return static function ($args, $assoc_args) use ($handler, $generated) {
            return call_user_func($handler, $args, $assoc_args, $generated);
        };
    }

    /**
     * Resolves `meta.cli.handler`, a callable or the name of a class with `__invoke`.
     *
     * @param mixed $handler The configured handler, never null.
     *
     * @return callable
     *
     * @throws MeprCliGeneratorException When the handler is neither a callable nor an invokable class.
     */
    private static function resolve_handler($handler)
    {
        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- configuration error for the command log, not rendered output.
        if (is_string($handler) && !is_callable($handler) && class_exists($handler)) {
            if (!method_exists($handler, '__invoke')) {
                throw self::invalid_meta(sprintf(
                    'meta.cli.handler names the class "%s", which has no __invoke method',
                    $handler
                ));
            }

            $handler = new $handler();
        }

        if (!is_callable($handler)) {
            throw self::invalid_meta(sprintf(
                'meta.cli.handler is %s, which is neither a callable nor an invokable class',
                self::describe_value($handler)
            ));
        }
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

        return $handler;
    }

    /**
     * Builds the exception for a `meta.cli` setting the generator cannot use.
     *
     * @param string $message What is wrong with the setting.
     *
     * @return MeprCliGeneratorException
     */
    private static function invalid_meta(string $message): MeprCliGeneratorException
    {
        return new MeprCliGeneratorException($message);
    }

    /**
     * Describes a configured value for an error message, quoting a string and naming the type otherwise.
     *
     * @param mixed $value The value.
     *
     * @return string
     */
    private static function describe_value($value): string
    {
        return is_string($value) ? sprintf('"%s"', $value) : sprintf('a value of type %s', gettype($value));
    }

    /**
     * Gets the resource part of a command name.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return string
     */
    public static function resource_slug(array $definition): string
    {
        return self::slug((string) $definition['resource']);
    }

    /**
     * Gets the short description of a resource group.
     *
     * @param array<string, mixed> $definition An operation definition of the resource.
     *
     * @return string
     */
    private static function group_description(array $definition): string
    {
        return sprintf('Manage the MemberPress %s resource.', str_replace('-', ' ', self::resource_slug($definition)));
    }

    /**
     * Gets the first line of a text.
     *
     * @param string $text The text.
     *
     * @return string
     */
    private static function first_line(string $text): string
    {
        return (string) (self::lines($text)[0] ?? '');
    }

    /**
     * Splits a text into its lines.
     *
     * @param string $text The text.
     *
     * @return array<int, string>
     */
    private static function lines(string $text): array
    {
        return (array) preg_split('/\R/', trim($text));
    }
}
