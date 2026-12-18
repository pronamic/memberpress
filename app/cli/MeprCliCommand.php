<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Abstract base for every MemberPress WP-CLI command.
 *
 * Provides the cross-cutting behaviour that makes the command system reliable
 * for both humans and agents:
 *
 *  - Structured output: every list/get respects --format, --fields=<a,b,c> and
 *    --field=<x>, plus --porcelain for bare IDs, which wins over everything else
 *    on a written record. --fields wins over --field, which wins over the default
 *    fields, and --field wins over --format=ids. Each flag is read once per call
 *    and a blank value of any of them is an error. A field that is asked for with
 *    --fields or --field must exist in every row, otherwise the command errors
 *    with "Unknown field" before it prints anything, except a field that
 *    declared_fields() lists. That one may be absent from a row and prints empty
 *    in table, csv, ids and the plain `--field` formats and null in json and yaml. A
 *    default field that a row lacks never errors: it prints empty in table and
 *    csv and null in json and yaml.
 *    A single record accepts table, json, yaml, csv and ids, and rejects anything
 *    else, count included. A list accepts those too and forwards any other format,
 *    count included, to format_items(), except with --field, which accepts only the
 *    single record formats. --format is lowercase only.
 *    A single field (--field) is printed as WP-CLI core prints it: json as the
 *    JSON-encoded value, or for a list one JSON array of the values, and yaml as a
 *    YAML dump of each value. The other formats print one value per line, where
 *    booleans read true or false, null reads empty and arrays and objects are
 *    JSON-encoded.
 *  - Consistent success/error/warn/log helpers.
 *  - Confirmation guards for destructive actions that honour --yes.
 *
 * Commands MUST run writes through MeprApiRunner::run() so MemberPress's hard
 * limitations are enforced in one place rather than reimplemented here. They
 * never call an operation callback directly.
 */
abstract class MeprCliCommand
{
    /**
     * The formats a single record can be rendered in.
     */
    public const ITEM_FORMATS = ['table', 'json', 'yaml', 'csv', 'ids'];

    /**
     * Output a collection of associative rows, honouring output flags.
     *
     * Every row is padded with null for the fields shown, so a declared field a row omits never errors. A
     * table with no fields to show prints nothing.
     *
     * @param  array<int, array<string, mixed>> $items          Rows to render.
     * @param  array<string, mixed>             $assoc_args     The command's associative args.
     * @param  array<int, string>               $default_fields Columns to show when --fields is absent.
     * @return void
     */
    protected function render_items(array $items, array $assoc_args, array $default_fields)
    {
        $flags  = $this->read_output_flags($assoc_args, $default_fields);
        $format = $flags['format'];
        $fields = $flags['fields'];

        if (null !== $flags['field']) {
            $this->render_single_field($items, $flags['field'], $format);
            return;
        }

        if (null !== $flags['explicit'] && !$this->fields_exist($flags['explicit'], $items)) {
            return;
        }

        if ($format === 'ids') {
            if (empty($items)) {
                return;
            }

            $ids = array_map(
                function ($item) use ($fields) {
                    return $this->record_id((array) $item, $fields);
                },
                $items
            );
            WP_CLI::line(implode(' ', $ids));
            return;
        }

        if ('table' === $format && empty($fields)) {
            return;
        }

        $items = array_map(
            function ($item) use ($fields) {
                return $this->pad_row((array) $item, $fields);
            },
            $items
        );

        WP_CLI\Utils\format_items($format, $items, $fields);
    }

    /**
     * Fill in the fields a row lacks with null, so a missing default or declared field never raises an error.
     *
     * @param  array<string, mixed> $row    The row.
     * @param  array<int, string>   $fields The fields to guarantee.
     * @return array<string, mixed>
     */
    private function pad_row(array $row, array $fields)
    {
        return $row + array_fill_keys($fields, null);
    }

    /**
     * Output one field of every row, the way WP-CLI prints --field for a list.
     *
     * The format must be one a single record accepts and every row must have the field, which is
     * checked before anything is printed. An empty list prints nothing. json prints one array of
     * the values and every other format prints each value like a single record does.
     *
     * @param  array<int, array<string, mixed>> $items  Rows to render.
     * @param  string                           $field  The field to print.
     * @param  string                           $format The requested format.
     * @return void
     */
    private function render_single_field(array $items, $field, $format)
    {
        if (!$this->format_is_valid($format) || !$this->fields_exist([$field], $items)) {
            return;
        }

        $values = array_values(array_map(
            static function ($item) use ($field) {
                return ((array) $item)[$field] ?? null;
            },
            $items
        ));

        if ('json' === $format) {
            if (!empty($values)) {
                $this->print_value($values, 'json');
            }
            return;
        }

        foreach ($values as $value) {
            $this->print_field_value($value, $format);
        }
    }

    /**
     * Print one field value the way WP-CLI prints a single field.
     *
     * The json and yaml formats encode the value. The other formats print it on its own line, with booleans
     * as true or false, null as empty and arrays and objects as JSON.
     *
     * @param  mixed  $value  The value.
     * @param  string $format The format, one of ITEM_FORMATS.
     * @return void
     */
    private function print_field_value($value, $format)
    {
        if ('json' === $format || 'yaml' === $format) {
            $this->print_value($value, $format);
            return;
        }

        WP_CLI::line($this->stringify($value));
    }

    /**
     * Print a value encoded as WP-CLI encodes it: JSON for json, a YAML document for yaml.
     *
     * @param  mixed  $value  The value.
     * @param  string $format The format, json or yaml.
     * @return void
     */
    protected function print_value($value, $format)
    {
        WP_CLI::print_value($value, ['format' => $format]);
    }

    /**
     * Whether a format is one a single record accepts, with an error when it is not.
     *
     * @param  string $format The requested format.
     * @return boolean
     */
    private function format_is_valid($format)
    {
        if (in_array($format, self::ITEM_FORMATS, true)) {
            return true;
        }

        $allowed = implode(', ', self::ITEM_FORMATS);
        $this->error(sprintf('Invalid format: %s. Expected one of: %s.', $format, $allowed));

        return false;
    }

    /**
     * Gets the fields a row may omit and still be valid, such as optional properties of an output schema.
     *
     * @return array<int, string>
     */
    protected function declared_fields()
    {
        return [];
    }

    /**
     * Whether every row has every requested field or declares it, with an error naming the first one that is neither.
     *
     * @param  array<int, string>               $fields The requested fields.
     * @param  array<int, array<string, mixed>> $rows   The rows to check.
     * @return boolean
     */
    private function fields_exist(array $fields, array $rows)
    {
        $declared = $this->declared_fields();

        foreach ($fields as $field) {
            foreach ($rows as $row) {
                if (!array_key_exists($field, (array) $row) && !in_array($field, $declared, true)) {
                    $this->error(sprintf('Unknown field: %s.', $field));
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Output a single record, honouring output flags.
     *
     * For --format=table (default) the record is shown as a two-column
     * field/value table. json and yaml print a one-element list of the
     * selected fields, for example [{"name":"Gold"}], not a bare object, and
     * csv prints a header row plus one row. --format=ids prints the record id
     * the way a list does, and --field=<key> prints just that value in the
     * requested format (handy for scripting). Any other format is an error.
     *
     * @param  array<string, mixed> $data           The record as an associative array.
     * @param  array<string, mixed> $assoc_args     The command's associative args.
     * @param  array<int, string>   $default_fields Fields to show when --fields is absent.
     * @return void
     */
    protected function render_item(array $data, array $assoc_args, array $default_fields)
    {
        $flags  = $this->read_output_flags($assoc_args, $default_fields);
        $format = $flags['format'];
        $fields = $flags['fields'];

        if (!$this->format_is_valid($format)) {
            return;
        }

        if (null !== $flags['field']) {
            if ($this->fields_exist([$flags['field']], [$data])) {
                $this->print_field_value($data[$flags['field']] ?? null, $format);
            }
            return;
        }

        if (null !== $flags['explicit'] && !$this->fields_exist($flags['explicit'], [$data])) {
            return;
        }

        if ('ids' === $format) {
            WP_CLI::line($this->record_id($data, $fields));
            return;
        }

        if ('table' !== $format) {
            WP_CLI\Utils\format_items($format, [$this->pad_row($data, $fields)], $fields);
            return;
        }

        // Default human view: a field/value table.
        $rows = [];
        foreach ($fields as $field) {
            $rows[] = [
                'Field' => $field,
                'Value' => isset($data[$field]) ? $this->stringify($data[$field]) : '',
            ];
        }
        WP_CLI\Utils\format_items('table', $rows, ['Field', 'Value']);
    }

    /**
     * Read the output flags once.
     *
     * Each of --format, --fields and --field is read a single time, so a bad value is reported a
     * single time. The fields to show are --fields, then --field, then the defaults. `field` is set
     * only when --field applies, which is when --fields is absent. `explicit` holds the fields the
     * caller asked for, or null when the defaults are used.
     *
     * @param  array<string, mixed> $assoc_args     The associative args.
     * @param  array<int, string>   $default_fields The default field list.
     * @return array<string, mixed> The `format`, `fields`, `field` and `explicit` values.
     */
    private function read_output_flags(array $assoc_args, array $default_fields)
    {
        $format = $this->string_flag($assoc_args, 'format', 'table');
        $fields = $this->string_flag($assoc_args, 'fields', null);
        $field  = $this->string_flag($assoc_args, 'field', null);

        $explicit = null;
        if (null !== $fields) {
            $explicit = array_values(array_unique(array_filter(array_map('trim', explode(',', $fields)), 'strlen')));

            if (empty($explicit)) {
                $this->error('--fields must name at least one field.');
                $explicit = null;
            }
        } elseif (null !== $field) {
            $explicit = [$field];
        }

        return [
            'format'   => $format,
            'fields'   => $explicit ?? $default_fields,
            'field'    => null === $fields ? $field : null,
            'explicit' => $explicit,
        ];
    }

    /**
     * Resolve which fields to display from --fields / --field, falling back to
     * the command's defaults.
     *
     * A --fields value that names no field is an error.
     *
     * @param  array<string, mixed> $assoc_args     The associative args.
     * @param  array<int, string>   $default_fields The default field list.
     * @return array<int, string>
     */
    protected function resolve_fields(array $assoc_args, array $default_fields)
    {
        return $this->read_output_flags($assoc_args, $default_fields)['fields'];
    }

    /**
     * Resolve the id of a record: its ID, then its id, then its first field.
     *
     * Shared by --format=ids and --porcelain so both print the same id for a record.
     *
     * @param  array<string, mixed> $record The record as an associative array.
     * @param  array<int, string>   $fields The resolved display fields.
     * @return string
     */
    protected function record_id(array $record, array $fields)
    {
        foreach (['ID', 'id'] as $key) {
            if (array_key_exists($key, $record)) {
                return $this->stringify($record[$key]);
            }
        }

        $first = reset($fields);

        return false !== $first && array_key_exists($first, $record) ? $this->stringify($record[$first]) : '';
    }

    /**
     * Read an associative flag with a default.
     *
     * @param  array<string, mixed> $assoc_args The associative args.
     * @param  string               $key        The flag name.
     * @param  mixed                $default    Value when the flag is absent.
     * @return mixed
     */
    protected function flag(array $assoc_args, $key, $default = null)
    {
        return WP_CLI\Utils\get_flag_value($assoc_args, $key, $default);
    }

    /**
     * Read an associative flag that must be a non-empty string.
     *
     * An absent flag gives the default. A bare flag, an empty or blank value or a non-string value
     * such as an array is an error, since it cannot name what the caller asked for. The value is
     * returned trimmed.
     *
     * @param  array<string, mixed> $assoc_args The associative args.
     * @param  string               $key        The flag name.
     * @param  string|null          $default    Value when the flag is absent.
     * @return string|null
     */
    protected function string_flag(array $assoc_args, $key, $default = null)
    {
        $value = $this->flag($assoc_args, $key, null);

        if (null === $value) {
            return $default;
        }

        $trimmed = is_string($value) ? trim($value) : '';

        if ('' === $trimmed) {
            $this->error(sprintf('--%s needs a non-empty value, for example --%s=<value>.', $key, $key));
            return $default;
        }

        return $trimmed;
    }

    /**
     * Read an associative flag as a boolean.
     *
     * A bare flag is true. The strings true, false, 1, 0, yes, no, on and off are read the way
     * they read, in any case and ignoring surrounding whitespace. Anything else, including an
     * empty, blank or non-scalar value, gives the default.
     *
     * @param  array<string, mixed> $assoc_args The associative args.
     * @param  string               $key        The flag name.
     * @param  boolean              $default    Value when the flag is absent or unreadable.
     * @return boolean
     */
    protected function bool_flag(array $assoc_args, $key, $default = false)
    {
        $parsed = $this->parse_boolean($this->flag($assoc_args, $key, null));

        return null === $parsed ? (bool) $default : $parsed;
    }

    /**
     * Read a raw flag value as a boolean.
     *
     * The strings true, false, 1, 0, yes, no, on and off are read the way they read, in any case and
     * ignoring surrounding whitespace.
     *
     * @param  mixed $value The raw value.
     * @return boolean|null The boolean, or null when the value is empty, blank, non-scalar or not a boolean spelling.
     */
    protected function parse_boolean($value)
    {
        if (is_bool($value)) {
            return $value;
        }

        if (!is_scalar($value)) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);
        }

        if ('' === $value) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /**
     * Whether --porcelain was passed.
     *
     * @param  array<string, mixed> $assoc_args The associative args.
     * @return boolean
     */
    protected function is_porcelain(array $assoc_args)
    {
        return $this->bool_flag($assoc_args, 'porcelain');
    }

    /**
     * Whether --yes was passed.
     *
     * @param  array<string, mixed> $assoc_args The associative args.
     * @return boolean
     */
    protected function is_yes(array $assoc_args)
    {
        return $this->bool_flag($assoc_args, 'yes');
    }

    /**
     * Output a written record: only its id with --porcelain, otherwise the record.
     *
     * --porcelain wins over every other output flag. The porcelain id is resolved by record_id().
     *
     * @param  array<string, mixed> $data           The record as an associative array.
     * @param  array<string, mixed> $assoc_args     The command's associative args.
     * @param  array<int, string>   $default_fields Fields to show when --fields is absent.
     * @return void
     */
    protected function render_written(array $data, array $assoc_args, array $default_fields)
    {
        if ($this->is_porcelain($assoc_args)) {
            $this->line($this->record_id($data, $this->resolve_fields($assoc_args, $default_fields)));
            return;
        }

        $this->render_item($data, $assoc_args, $default_fields);
    }

    /**
     * Resolve the acting user for the runner context.
     *
     * @return array{user_id: int, user_source: string}
     */
    protected function acting_user()
    {
        return MeprCli::ensure_cli_user();
    }

    /**
     * Adds user-selection guidance to fallback permission failures.
     *
     * @param array<string, mixed> $error   The runner error.
     * @param array<string, mixed> $context The acting-user context.
     *
     * @return array<string, mixed>
     */
    protected function operation_error(array $error, array $context)
    {
        $reason = $error['details']['reason'] ?? '';

        $source       = $context['user_source'] ?? '';
        $needs_user   = 'no_acting_user' === $reason || ('capability' === $reason && 'fallback' === $source);
        $user_message = ' Pass --user=<id|login> to select an authorized user.';

        if ('permission_denied' === ($error['type'] ?? '') && $needs_user) {
            $error['message'] = rtrim((string) ($error['message'] ?? '')) . $user_message;
        }

        return $error;
    }

    /**
     * Emit a success message. It does not halt, so callers return afterwards.
     *
     * @param  string $message The message.
     * @return void
     */
    protected function success($message)
    {
        WP_CLI::success($message);
    }

    /**
     * Emit an error and halt the command.
     *
     * @param  string $message The message.
     * @return void
     */
    protected function error($message)
    {
        WP_CLI::error($message);
    }

    /**
     * Emit a warning (does not halt).
     *
     * @param  string $message The message.
     * @return void
     */
    protected function warn($message)
    {
        WP_CLI::warning($message);
    }

    /**
     * Print a line to standard output.
     *
     * @param  string $text The text.
     * @return void
     */
    protected function line($text)
    {
        WP_CLI::line($text);
    }

    /**
     * Print a line to standard error.
     *
     * @param  string $text The text.
     * @return void
     */
    protected function error_line($text)
    {
        $this->write_stderr($text . "\n");
    }

    /**
     * Writes text to standard error, dropping it when there is no standard error stream.
     *
     * @param  string $text The text.
     * @return void
     */
    protected function write_stderr($text)
    {
        $stream = $this->stderr_stream();

        if (is_resource($stream)) {
            fwrite($stream, $text); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- standard error stream.
        }
    }

    /**
     * Gets the standard error stream: the `STDERR` constant, which only the CLI SAPI defines.
     *
     * @return resource|null The stream, or null when there is none.
     */
    protected function stderr_stream()
    {
        return defined('STDERR') ? STDERR : null;
    }

    /**
     * Stop the command with an exit code.
     *
     * @param  integer $code The exit code.
     * @return void
     */
    protected function halt($code)
    {
        WP_CLI::halt($code);
    }

    /**
     * Emit an informational log line.
     *
     * @param  string $message The message.
     * @return void
     */
    protected function log($message)
    {
        WP_CLI::log($message);
    }

    /**
     * Coerce any value to a scalar string suitable for display/comparison.
     *
     * @param  mixed $value The value.
     * @return string
     */
    protected function stringify($value)
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_null($value)) {
            return '';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return (string) wp_json_encode($value);
    }
}
