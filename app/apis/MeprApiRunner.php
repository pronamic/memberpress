<?php

defined('ABSPATH') || exit;

/**
 * Runs API operations in a fixed order for every surface.
 *
 * Surfaces never call an operation callback directly. `run()` resolves the
 * operation, checks surface and permission, prepares and validates input,
 * executes (or previews) it, validates the output and returns a normalized
 * result. Exceptions never cross this boundary: every failure is returned as
 * a typed `error` entry.
 */
class MeprApiRunner
{
    public const DEFAULT_CONNECTIONS = [
        'cli'   => 'wp-cli',
        'admin' => 'admin',
        'rest'  => 'rest',
        'mcp'   => 'mcp',
    ];

    public const META_MAX_KEYS    = 10;
    public const MAX_STRING_SIZE  = 100;
    public const MAX_PATH_SIZE    = 255;
    public const GATEWAY_CODE_MAX = 64;

    /**
     * The deepest level of output the runner scrubs before it fails closed.
     */
    private const MAX_OUTPUT_DEPTH = MeprApiSchema::MAX_DEPTH;

    /**
     * Runs an operation.
     *
     * @param string               $name    The operation name.
     * @param array<string, mixed> $input   The raw input.
     * @param array<string, mixed> $context The caller context (surface, user_id, user_source and the optional fields).
     *
     * @return array<string, mixed> `{ ok, request_id, data }` or `{ ok, request_id, error: { type, message, details } }`.
     */
    public static function run(string $name, array $input, array $context): array
    {
        $request_id = wp_generate_uuid4();

        if (!MeprApiRegistry::ready()) {
            $not_ready = new MeprApiException(MeprApiException::INTERNAL_ERROR, 'registry not ready');

            return self::safe_failure($request_id, $not_ready, null, self::surface_policy(null, $context), []);
        }

        $previous_user = get_current_user_id();
        $definition    = null;
        $policy        = self::surface_policy(null, $context);
        $prepared      = [];
        $committed     = false;
        $raw           = null;
        $normalized    = false;

        try {
            $definition = self::resolve($name);
            $policy     = self::surface_policy($definition, $context);
            self::guard_schemas($definition);
            $context    = self::prepare_context($definition, $context, $request_id);
            $normalized = true;

            self::check_surface($definition, $context);

            wp_set_current_user($context['user_id']);
            self::check_permission($definition, $input, $context);

            $prepared = self::prepare_input($definition, $input, $context);

            if ($context['dry_run']) {
                $data = self::preview($definition, $prepared, $context);
            } else {
                $committed = null;
                $raw       = self::execute($definition, $prepared, $context);
                $committed = true;
                $data      = self::finish_output($definition, $raw, $context);
            }

            $result = [
                'ok'         => true,
                'request_id' => $request_id,
                'data'       => $data,
            ];
        } catch (MeprApiException $e) {
            $result = self::safe_failure($request_id, $e, $definition, $policy, $prepared, $committed, $raw);
        } catch (MeprCreateException $e) {
            $mapped = self::map_model_exception($e, $committed);
            $result = self::safe_failure($request_id, $mapped, $definition, $policy, $prepared, $committed, $raw);
        } catch (Throwable $e) {
            $internal = self::internal_error($e, $committed);
            $result   = self::safe_failure($request_id, $internal, $definition, $policy, $prepared, $committed, $raw);
        }

        try {
            wp_set_current_user($previous_user);
        } catch (Throwable $e) {
            if ($result['ok']) {
                $internal = self::internal_error($e, $committed);
                $result   = self::safe_failure(
                    $request_id,
                    $internal,
                    $definition,
                    $policy,
                    $prepared,
                    $committed,
                    $raw
                );
            }
        }

        self::audit($name, $definition, $prepared, $context, $result, $normalized);

        return self::withhold_protected_details($result, $definition, $policy, self::surface_name($context));
    }

    /**
     * Tells whether a user may call an operation, without running it.
     *
     * Runs steps 1 to 3 only: the operation input and output filters and the
     * preview and execute callbacks never run. Permission checks, WordPress user
     * and capability filters and the lazy registry build still run. Returns
     * false instead of throwing for every refusal, including a failure while
     * the previous user is restored.
     *
     * @param string               $name    The operation name.
     * @param array<string, mixed> $context The caller context.
     * @param array<string, mixed> $input   The raw input handed to permission callbacks. Empty means list mode.
     *
     * @return boolean
     */
    public static function can(string $name, array $context, array $input = []): bool
    {
        if (!MeprApiRegistry::ready()) {
            return false;
        }

        $previous_user = get_current_user_id();
        $allowed       = false;

        try {
            $definition = self::resolve($name);
            $context    = self::prepare_context($definition, $context, '');

            self::check_surface($definition, $context);

            wp_set_current_user($context['user_id']);
            self::check_permission($definition, $input, $context);

            $allowed = true;
        } catch (Throwable $e) {
            $allowed = false;
        }

        try {
            wp_set_current_user($previous_user);
        } catch (Throwable $e) {
            return false;
        }

        return $allowed;
    }

    /**
     * Whether the process is running under WP-CLI.
     *
     * Tests can override the answer through the `mepr_api_is_cli` filter, which
     * is ignored outside the test run.
     *
     * @return boolean
     */
    public static function is_cli(): bool
    {
        $is_cli = defined('WP_CLI') && WP_CLI;

        if (defined('TESTS_RUNNING')) {
            $is_cli = (bool) apply_filters('mepr_api_is_cli', $is_cli);
        }

        return $is_cli;
    }

    /**
     * Step 1. Resolves the operation.
     *
     * @param string $name The operation name.
     *
     * @return array<string, mixed> The definition.
     *
     * @throws MeprApiException When the operation is unknown.
     */
    private static function resolve(string $name): array
    {
        $definition = MeprApiRegistry::get($name);

        if (null === $definition) {
            throw new MeprApiException(MeprApiException::UNKNOWN_OPERATION, 'Unknown operation.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant message, not rendered output.
        }

        return $definition;
    }

    /**
     * Step 1. Validates and normalizes the caller context.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $context    The caller context.
     * @param string               $request_id The request id generated by the runner.
     *
     * @return array<string, mixed> The context handed to callbacks and listeners.
     *
     * @throws MeprApiException When `meta` has more than the allowed number of keys.
     */
    private static function prepare_context(array $definition, array $context, string $request_id): array
    {
        $surface     = isset($context['surface']) && is_string($context['surface']) ? $context['surface'] : '';
        $user_id     = self::clean_user_id($context['user_id'] ?? 0);
        $user_source = array_key_exists('user_source', $context) ? $context['user_source'] : 'explicit';
        $connection  = self::clean_string($context['connection'] ?? '');

        if (isset($context['meta']) && is_array($context['meta']) && count($context['meta']) > self::META_MAX_KEYS) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant message and formatted limit, not rendered output.
            throw new MeprApiException(
                MeprApiException::INVALID_INPUT,
                'Invalid input.',
                ['fields' => ['/' => sprintf('"meta" accepts at most %d keys.', self::META_MAX_KEYS)]]
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $parent_request_id = self::clean_string($context['parent_request_id'] ?? '');

        return [
            'surface'           => $surface,
            'user_id'           => $user_id,
            'user_source'       => is_string($user_source) ? $user_source : '',
            'request_id'        => $request_id,
            'parent_request_id' => '' === $parent_request_id ? null : $parent_request_id,
            'connection'        => '' === $connection ? (self::DEFAULT_CONNECTIONS[$surface] ?? '') : $connection,
            'meta'              => self::clean_meta($context['meta'] ?? []),
            'progress'          => isset($context['progress']) && is_callable($context['progress'])
                ? $context['progress']
                : null,
            'dry_run'           => self::is_true($context['dry_run'] ?? false)
                && !MeprApiRegistry::is_readonly($definition),
        ];
    }

    /**
     * Step 2. Checks that the operation is exposed on the context surface.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return void
     *
     * @throws MeprApiException When the surface is missing, unknown or not listed.
     */
    private static function check_surface(array $definition, array $context): void
    {
        $surfaces = $definition['surfaces'] ?? MeprApiRegistry::DEFAULT_SURFACES;

        if (
            '' === $context['surface']
            || !in_array($context['surface'], MeprApiRegistry::SURFACES, true)
            || !in_array($context['surface'], $surfaces, true)
        ) {
            throw new MeprApiException(MeprApiException::SURFACE_NOT_ALLOWED, 'This operation is not available here.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant message, not rendered output.
        }
    }

    /**
     * Step 3. Checks permission: acting user, user source, then capability.
     *
     * Permission callbacks receive the raw, unvalidated input, which is not
     * checked again against the prepared input. A callback that returns anything
     * but true always reports `capability`. The `target` reason is only reported
     * when a callback throws a `permission_denied` exception with it.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $input      The raw input.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return void
     *
     * @throws MeprApiException With `permission_denied` and the matching `details.reason`.
     */
    private static function check_permission(array $definition, array $input, array $context): void
    {
        if (0 === $context['user_id']) {
            throw self::denied('no_acting_user');
        }

        if (!self::user_source_allowed($context)) {
            throw self::denied('user_source');
        }

        if (!self::has_capability($definition, $input, $context)) {
            throw self::denied('capability');
        }
    }

    /**
     * Builds a `permission_denied` exception.
     *
     * @param string $reason One of MeprApiException::REASONS for `permission_denied`.
     *
     * @return MeprApiException
     */
    private static function denied(string $reason): MeprApiException
    {
        return new MeprApiException(MeprApiException::PERMISSION_DENIED, 'Permission denied.', ['reason' => $reason]);
    }

    /**
     * Checks the user source against the surface it is allowed on.
     *
     * @param array<string, mixed> $context The normalized context.
     *
     * @return boolean
     */
    private static function user_source_allowed(array $context): bool
    {
        switch ($context['user_source']) {
            case 'explicit':
                return true;
            case 'fallback':
                return 'cli' === $context['surface'] && self::is_cli();
            case 'api_key':
                return 'rest' === $context['surface'];
            default:
                return false;
        }
    }

    /**
     * Checks the capability and every permission callback. A callback can only tighten.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $input      The raw input.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return boolean
     */
    private static function has_capability(array $definition, array $input, array $context): bool
    {
        $class      = 'write' === $definition['permission'] ? 'write' : 'read';
        $capability = apply_filters("mepr_api_{$class}_capability", MeprUtils::get_mepr_admin_capability());

        if (!is_string($capability) || '' === $capability || !user_can($context['user_id'], $capability)) {
            return false;
        }

        $callbacks = [];
        if (isset($definition['permission_callback'])) {
            $callbacks[] = $definition['permission_callback'];
        }
        foreach ((array) ($definition['meta']['extra_permission_callbacks'] ?? []) as $callback) {
            $callbacks[] = $callback;
        }

        foreach ($callbacks as $callback) {
            if (!is_callable($callback) || true !== call_user_func($callback, $input, $context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Step 4. Filters, completes, coerces, validates and sanitizes the input.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $input      The raw input.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return array<string, mixed> The prepared input.
     *
     * @throws MeprApiException With `invalid_input` when validation fails.
     * @throws UnexpectedValueException When the input filter does not return an array.
     */
    private static function prepare_input(array $definition, array $input, array $context): array
    {
        $filtered = apply_filters('mepr_api_operation_input', $input, $definition['name'], $context);

        if (!is_array($filtered)) {
            throw new UnexpectedValueException('The input filter must return an array.');
        }

        $schema   = $definition['input_schema'];
        $prepared = MeprApiSchema::prepare_input($schema, MeprApiSchema::to_plain($filtered, false));

        $fields = MeprApiSchema::validate($schema, $prepared);
        if ($fields) {
            throw new MeprApiException(MeprApiException::INVALID_INPUT, 'Invalid input.', ['fields' => $fields]); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant message and validator fields, not rendered output.
        }

        return self::drop_class_n_keys(MeprApiSchema::sanitize($prepared, $schema));
    }

    /**
     * Removes the Class N keys of the open objects of a prepared input, at every depth.
     *
     * The keys the schema declares can never be Class N, so only keys that
     * open objects accepted are affected. Uses the same key test as scrub().
     * The input was already turned into plain arrays by MeprApiSchema::to_plain(),
     * so only arrays are walked.
     *
     * @param array<mixed> $value The value.
     *
     * @return array<mixed>
     */
    private static function drop_class_n_keys(array $value): array
    {
        foreach ($value as $key => $child) {
            if (self::is_withheld_key($key, [])) {
                unset($value[$key]);
                continue;
            }

            if (is_array($child)) {
                $value[$key] = self::drop_class_n_keys($child);
            }
        }

        return $value;
    }

    /**
     * Step 5. Runs the preview callback and checks it is a dry run result.
     *
     * Nothing is committed, so a failure never reports a committed write. The
     * output filter does not run for previews.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $input      The prepared input.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return array<string, mixed> The preview data.
     *
     * @throws UnexpectedValueException When the preview result is not a dry run result.
     * @throws MeprApiException When the preview result does not match the dry run schema.
     */
    private static function preview(array $definition, array $input, array $context): array
    {
        $preview = call_user_func($definition['preview_callback'], $input, $context);

        if (is_array($preview)) {
            $preview = MeprApiSchema::to_plain($preview, true);
        }

        if (!is_array($preview) || true !== ($preview['dry_run'] ?? null)) {
            throw new UnexpectedValueException('The preview result is not a dry run result.');
        }

        $valid = rest_validate_value_from_schema($preview, MeprApiSchema::dry_run_schema($definition), 'result');
        if (is_wp_error($valid)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant message and internal details, not rendered output.
            throw new MeprApiException(
                MeprApiException::INTERNAL_ERROR,
                'The operation returned an unexpected result.',
                ['committed' => false]
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $preview = self::mask_would_change($definition, $preview, $context);

        return self::strip_withheld_fields($definition, $preview, $context);
    }

    /**
     * Masks the old and new values of the `would_change` entries whose field is protected.
     *
     * A field that is sensitive, Class N or listed in `meta.secret_output` gets
     * `[redacted]`. A Class P field the surface may not see, or a field that
     * `meta.field_exceptions` denies on the surface, gets `[withheld]`.
     * The field is matched by name, and by each segment of a dotted or bracketed path.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $preview    The validated preview data.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return array<string, mixed>
     */
    private static function mask_would_change(array $definition, array $preview, array $context): array
    {
        $sensitive = array_merge(
            MeprApiSchema::sensitive_names($definition['input_schema']),
            MeprApiSchema::sensitive_names($definition['output_schema'])
        );

        $sensitive = MeprApiSchema::normalize_names($sensitive);
        $secret    = MeprApiSchema::normalize_names((array) ($definition['meta']['secret_output'] ?? []));
        $policy    = self::field_policy($definition, (string) $context['surface']);
        $allowed   = $policy['allowed'];
        $denied    = $policy['denied'];

        foreach ((array) ($preview['would_change'] ?? []) as $index => $change) {
            $change   = (array) MeprApiSchema::open_container($change);
            $field    = (string) $change['field'];
            $segments = array_filter((array) preg_split('/[.\/\[\]"\']+/', $field), 'strlen');
            $names    = MeprApiSchema::normalize_names(array_merge([$field], $segments));
            $excepted = 1 === count($segments) ? $allowed : [];

            $mask = null;
            foreach ($names as $name) {
                $protected = MeprApiSchema::is_class_n_name($name)
                    || in_array($name, $sensitive, true)
                    || in_array($name, $secret, true);
                if ($protected) {
                    $mask = MeprApiSchema::REDACTED;
                    break;
                }
                $withheld = in_array($name, $denied, true)
                    || (MeprApiSchema::is_class_p_name($name) && !in_array($name, $excepted, true));
                if ($withheld) {
                    $mask = '[withheld]';
                }
            }

            if (null === $mask) {
                continue;
            }

            foreach (['old', 'new'] as $side) {
                if (null !== $change[$side]) {
                    $change[$side] = $mask;
                }
            }

            $preview['would_change'][$index] = $change;
        }

        return $preview;
    }

    /**
     * Step 6. Runs the execute callback.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $input      The prepared input.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return array<string, mixed> The raw result.
     *
     * @throws UnexpectedValueException When the callback does not return an array.
     */
    private static function execute(array $definition, array $input, array $context): array
    {
        $result = call_user_func($definition['execute_callback'], $input, $context);

        if (!is_array($result)) {
            throw new UnexpectedValueException('The operation did not return an array.');
        }

        return $result;
    }

    /**
     * Step 7. Filters and validates the output, then removes withheld fields.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $raw        The raw callback result.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return array<string, mixed> The data returned to the caller.
     *
     * @throws MeprApiException With `internal_error` when the output does not match its schema.
     */
    private static function finish_output(array $definition, array $raw, array $context): array
    {
        $output = apply_filters('mepr_api_operation_output', $raw, $definition['name'], $context);
        if (is_array($output)) {
            $output = MeprApiSchema::to_plain($output, true);
        }

        $valid = is_array($output)
            ? rest_validate_value_from_schema($output, $definition['output_schema'], 'result')
            : new WP_Error(
                'invalid_output',
                'The output filter must return an array.'
            );
        if (is_wp_error($valid)) {
            $details = ['committed' => true];
            $subject = self::subject($definition, self::field_policy($definition, (string) $context['surface']), $raw);
            if (null !== $subject) {
                $details['subject'] = $subject;
            }

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant message and internal details, not rendered output.
            throw new MeprApiException(
                MeprApiException::INTERNAL_ERROR,
                'The operation returned an unexpected result.',
                $details
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return self::strip_withheld_fields($definition, $output, $context);
    }

    /**
     * Removes Class N keys, Class P keys and fields `meta.field_exceptions` does not allow.
     *
     * Class P names are withheld unless the surface allows the top-level field.
     * Class N names and `_mepr_` prefixed keys are never returned. Names are
     * compared ignoring case and treating a hyphen like an underscore. When
     * several entries normalize to the same name, the surface must be listed by
     * every one of them to allow the field, whatever their order.
     *
     * @param array<string, mixed> $definition The operation definition.
     * @param array<string, mixed> $data       The data.
     * @param array<string, mixed> $context    The normalized context.
     *
     * @return array<string, mixed>
     *
     * @throws UnexpectedValueException When the data is nested too deeply to scrub.
     */
    private static function strip_withheld_fields(array $definition, array $data, array $context): array
    {
        $policy   = self::field_policy($definition, (string) $context['surface']);
        $withheld = array_fill_keys(MeprApiSchema::CLASS_P_NAMES, true) + array_fill_keys($policy['denied'], true);
        $allowed  = array_fill_keys($policy['allowed'], true);

        return self::scrub($data, $withheld, 0, $allowed);
    }

    /**
     * Turns a value into plain data without the withheld keys, at every depth.
     *
     * Objects are reduced to what a JSON encoder would emit: `JsonSerializable`
     * through `jsonSerialize()`, array containers through their contents and any
     * other object through its public properties. A nested map that redaction
     * leaves empty or packed like a list stays an object, so it keeps encoding as
     * `{}`. The top level always stays a PHP array so `$data['id']` keeps working;
     * a top level non-list map that redaction leaves empty or packed therefore
     * encodes as a JSON array. Leaves must be null, boolean, integer, string or a
     * finite float. Nothing is changed in place.
     *
     * @param mixed              $value        The value.
     * @param array<string,true> $keys         The normalized listed keys to remove.
     * @param integer            $depth        The current depth.
     * @param array<string,true> $root_allowed The normalized keys allowed at the root.
     *
     * @return mixed
     *
     * @throws UnexpectedValueException When the value has a non finite number, a leaf that cannot be encoded
     *                                  (such as a resource) or nests past MAX_OUTPUT_DEPTH.
     */
    private static function scrub($value, array $keys, int $depth = 0, array $root_allowed = [])
    {
        if ($depth > self::MAX_OUTPUT_DEPTH) {
            throw new UnexpectedValueException('The result is nested too deeply.');
        }

        if (is_float($value) && !is_finite($value)) {
            throw new UnexpectedValueException('The result holds a non finite number.');
        }

        $is_object = false;
        $value     = MeprApiSchema::open_container($value, $is_object);

        if (is_float($value) && !is_finite($value)) {
            throw new UnexpectedValueException('The result holds a non finite number.');
        }

        if (!is_array($value)) {
            if (null !== $value && !is_scalar($value)) {
                throw new UnexpectedValueException('The result holds a value that cannot be encoded.');
            }

            return $value;
        }

        $clean    = [];
        $withheld = 0 === $depth ? array_diff_key($keys, $root_allowed) : $keys;
        foreach ($value as $key => $child) {
            if (!self::is_withheld_key($key, $withheld)) {
                $clean[$key] = self::scrub($child, $keys, $depth + 1);
            }
        }

        $was_map = !MeprApiSchema::is_list($value);
        if ($depth > 0 && $was_map && count($clean) < count($value) && MeprApiSchema::is_list($clean)) {
            $is_object = true;
        }

        return $is_object ? (object) $clean : $clean;
    }

    /**
     * Tells whether a key is withheld: listed, or Class N.
     *
     * @param integer|string     $key  The key.
     * @param array<string,true> $keys The normalized listed keys.
     *
     * @return boolean
     */
    private static function is_withheld_key($key, array $keys): bool
    {
        if (isset($keys[MeprApiSchema::normalize_name($key)])) {
            return true;
        }

        return is_string($key) && MeprApiSchema::is_class_n_name($key);
    }

    /**
     * Refuses to run an operation whose schemas declare a Class N property.
     *
     * Registration rejects these already. The check repeats at runtime so a
     * definition changed after registration cannot expose one.
     *
     * @param array<string, mixed> $definition The operation definition.
     *
     * @return void
     *
     * @throws MeprApiException With `internal_error` when a schema declares a Class N property.
     */
    private static function guard_schemas(array $definition): void
    {
        $declared = array_merge(
            MeprApiSchema::class_n_names_in($definition['input_schema']),
            MeprApiSchema::class_n_names_in($definition['output_schema'])
        );

        if ($declared) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant message, not rendered output.
            throw new MeprApiException(
                MeprApiException::INTERNAL_ERROR,
                'An internal error occurred.',
                ['committed' => false]
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * Step 8. Fires the audit hook once with a redacted payload.
     *
     * Runs on every outcome after the acting user has been restored, except
     * registry not ready, which fires no audit event. Building
     * the payload and every listener run inside a catch, so the audit layer can
     * never change the outcome. A failure is reported with the exception class only
     * through report_audit_failure(), since the message can carry submitted values or secrets. A listener that
     * throws ends the hook, so listeners that run later on
     * `mepr_api_operation_executed` do not receive that payload.
     *
     * @param string                    $name       The operation name as called.
     * @param array<string, mixed>|null $definition The operation definition, when resolved.
     * @param array<string, mixed>      $prepared   The prepared input, empty when step 4 did not complete.
     * @param array<string, mixed>      $context    The normalized context, or the raw one when it failed to normalize.
     * @param array<string, mixed>      $result     The normalized result.
     * @param boolean                   $normalized Whether the context went through prepare_context().
     *
     * @return void
     */
    private static function audit(
        string $name,
        ?array $definition,
        array $prepared,
        array $context,
        array $result,
        bool $normalized
    ): void {
        try {
            $audit_context = self::audit_context($context, (string) $result['request_id'], $normalized);
            $policy        = self::field_policy($definition, $audit_context['surface']);
            $allowed       = $policy['allowed'];
            $names         = self::audit_redacted_names($definition, $policy['denied']);
            $failed        = empty($result['ok']);
            $invalid       = $failed && MeprApiException::INVALID_INPUT === ($result['error']['type'] ?? '');

            $audit_context['meta'] = self::audit_meta($audit_context['meta'], $allowed, $names);

            $input = [];
            if (null !== $definition && !$invalid) {
                $input = MeprApiSchema::redact(
                    $prepared,
                    $definition['input_schema'],
                    $allowed,
                    $names
                );
            }

            $payload = [
                'operation' => self::clean_string($name),
                'actor'     => [
                    'user_id' => $audit_context['user_id'],
                    'source'  => $audit_context['user_source'],
                ],
                'input'     => $input,
                'context'   => array_diff_key($audit_context, [
                    'user_id'     => 1,
                    'user_source' => 1,
                ]),
                'result'    => self::audit_result($name, $definition, $result, $audit_context, $policy, $names),
                'subject'   => self::audit_subject($definition, $prepared, $result, $policy),
            ];
        } catch (Throwable $e) {
            self::report_audit_failure($name, 'payload', $e);

            return;
        }

        try {
            MeprHooks::do_action('mepr_api_operation_executed', $payload);
        } catch (Throwable $e) {
            self::report_audit_failure($name, 'dispatch', $e);
        }
    }

    /**
     * Reports a failed audit without ever throwing.
     *
     * Writes the operation name, the failed stage and the exception class to the
     * PHP error log. A failing logger cannot reach the caller. The exception
     * message is never reported, since it can carry submitted values or secrets.
     *
     * @param string    $name  The operation name as called.
     * @param string    $stage The stage that failed: `payload` or `dispatch`.
     * @param Throwable $error The failure.
     *
     * @return void
     */
    private static function report_audit_failure(string $name, string $stage, Throwable $error): void
    {
        $class = get_class($error);

        /*
         * No filterable sanitizer here: the failure being reported may be one of them.
         */
        $name = substr((string) preg_replace('/[^A-Za-z0-9_\/.-]/', '', $name), 0, 100);

        try {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the audit failure must reach an always-on channel.
            error_log(sprintf('MemberPress API audit %s failed for "%s": %s', $stage, $name, $class));
        } catch (Throwable $unused) {
            unset($unused);
        }
    }

    /**
     * Applies the field policy to the audit `meta` map.
     *
     * Class N keys are dropped. Class P keys keep their key and lose their value
     * unless the surface may return them. Keys named in `$names` lose their value too.
     *
     * @param array<string, bool|integer|float|string> $meta    The cleaned meta.
     * @param array<int, string>                       $allowed The Class P names allowed on the surface.
     * @param array<int, string>                       $names   Extra names always redacted.
     *
     * @return array<string, bool|integer|float|string>
     */
    private static function audit_meta(array $meta, array $allowed, array $names = []): array
    {
        $out = [];

        foreach ($meta as $key => $value) {
            $key = (string) $key;

            if (MeprApiSchema::is_class_n_name($key)) {
                continue;
            }

            $out[$key] = MeprApiSchema::is_audit_withheld($key, $allowed, $names) ? MeprApiSchema::REDACTED : $value;
        }

        return $out;
    }

    /**
     * Builds the sanitized audit context from a normalized or raw context.
     *
     * @param array<string, mixed> $context    The normalized context, or the raw one.
     * @param string               $request_id The request id of the run.
     * @param boolean              $normalized Whether the context went through prepare_context(). A raw context never reports `dry_run`.
     *
     * @return array<string, mixed> Surface, request ids, connection, dry_run and meta, plus the actor fields.
     */
    private static function audit_context(array $context, string $request_id, bool $normalized): array
    {
        $meta = [];
        if (isset($context['meta']) && is_array($context['meta'])) {
            $meta = array_slice($context['meta'], 0, self::META_MAX_KEYS, true);
        }
        $source     = $context['user_source'] ?? 'explicit';
        $parent     = self::clean_string($context['parent_request_id'] ?? '');
        $surface    = self::clean_string($context['surface'] ?? '');
        $connection = self::clean_string($context['connection'] ?? '');

        return [
            'user_id'           => self::clean_user_id($context['user_id'] ?? 0),
            'user_source'       => self::clean_string($source),
            'surface'           => $surface,
            'request_id'        => self::clean_string($request_id),
            'parent_request_id' => '' === $parent ? null : $parent,
            'connection'        => '' === $connection ? (self::DEFAULT_CONNECTIONS[$surface] ?? '') : $connection,
            'dry_run'           => $normalized && !empty($context['dry_run']),
            'meta'              => self::clean_meta($meta),
        ];
    }

    /**
     * Resolves `meta.field_exceptions` into normalized allowed and denied names for a surface.
     *
     * A name is denied when any entry normalizing to it omits the surface, and
     * a denial outweighs an allowance. This is the one rule every consumer uses.
     *
     * @param array<string, mixed>|null $definition The operation definition, when resolved.
     * @param string                    $surface    The surface.
     *
     * @return array{allowed: array<int, string>, denied: array<int, string>}
     */
    public static function field_policy(?array $definition, string $surface): array
    {
        $allowed = [];
        $denied  = [];

        foreach ((array) ($definition['meta']['field_exceptions'] ?? []) as $field => $surfaces) {
            $name = (string) MeprApiSchema::normalize_name((string) $field);

            if (in_array($surface, (array) $surfaces, true)) {
                $allowed[$name] = true;
            } else {
                $denied[$name] = true;
            }
        }

        return [
            'allowed' => array_keys(array_diff_key($allowed, $denied)),
            'denied'  => array_keys($denied),
        ];
    }

    /**
     * Builds the audit copy of the normalized result.
     *
     * Data is redacted through the schema it was validated against. A list
     * result is reduced to its item count. Errors use fixed text,
     * with the reconcile id, the record id and the subject redacted when the
     * field they carry is sensitive, secret, Class P or Class N, and the
     * reconcile id redacted when no field accompanies it.
     *
     * @param string                                                         $name          The operation name as called.
     * @param array<string, mixed>|null                                      $definition    The operation definition, when resolved.
     * @param array<string, mixed>                                           $result        The normalized result.
     * @param array<string, mixed>                                           $audit_context The sanitized audit context.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy        The field policy of the surface.
     * @param array<int, string>                                             $names         The names always redacted.
     *
     * @return array<string, mixed>
     */
    private static function audit_result(
        string $name,
        ?array $definition,
        array $result,
        array $audit_context,
        array $policy,
        array $names
    ): array {
        $copy = [
            'ok'         => !empty($result['ok']),
            'request_id' => $audit_context['request_id'],
        ];

        if (!$copy['ok']) {
            $error   = (array) $result['error'];
            $details = (array) ($error['details'] ?? []);

            $surface = $audit_context['surface'];

            if (isset($details['reconcile']['id'])) {
                if (self::is_protected_reconcile($definition, $details['reconcile'], $policy, $surface)) {
                    $details['reconcile']['id'] = MeprApiSchema::REDACTED;
                }
            }

            foreach (['id', 'subject'] as $key) {
                if (isset($details[$key]) && self::is_protected_subject_key($definition, $key, $policy)) {
                    $details[$key] = MeprApiSchema::REDACTED;
                }
            }

            if (isset($details['fields'])) {
                $details['fields'] = array_fill_keys(array_keys($details['fields']), 'The value is invalid.');
            }
            $error['message'] = 'The operation failed.';
            $error['details'] = $details;
            $copy['error']    = $error;

            return $copy;
        }

        $data = (array) $result['data'];

        if (null === $definition) {
            $copy['data'] = MeprApiSchema::REDACTED;
        } elseif (MeprApiSchema::is_list_result($data, $definition)) {
            $copy['data'] = ['count' => count($data['items'])];
        } else {
            $schema = $definition['output_schema'];
            if (!empty($audit_context['dry_run'])) {
                $schema = MeprApiSchema::dry_run_schema($definition);
            }

            $copy['data'] = MeprApiSchema::redact($data, $schema, $policy['allowed'], $names);
        }

        return $copy;
    }

    /**
     * Resolves the id of the record the run acted on.
     *
     * Order: the success result, the subject carried by a failure (a failed
     * write or an output mismatch), then the same key in the prepared input.
     *
     * @param array<string, mixed>|null                                      $definition The operation definition, when resolved.
     * @param array<string, mixed>                                           $prepared   The prepared input.
     * @param array<string, mixed>                                           $result     The normalized result.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     *
     * @return string|integer|null
     */
    private static function audit_subject(
        ?array $definition,
        array $prepared,
        array $result,
        array $policy
    ) {
        if (null === $definition || self::protected_subject($definition, $policy)) {
            return null;
        }

        if (!empty($result['ok'])) {
            $subject = self::subject($definition, $policy, (array) $result['data']);
        } else {
            $subject = $result['error']['details']['subject'] ?? null;
        }

        if (null === $subject || (!is_string($subject) && !is_int($subject))) {
            $subject = self::subject($definition, $policy, $prepared);
        }

        return $subject;
    }

    /**
     * Builds a failure result and never throws.
     *
     * Building the details runs filterable WordPress sanitizers. When one throws,
     * the result falls back to a static `internal_error` that carries only the
     * phase value as `committed` on a non-readonly operation. So run() always
     * returns a result and restores the user.
     *
     * @param string                                                         $request_id The request id.
     * @param MeprApiException                                               $e          The exception.
     * @param array<string, mixed>|null                                      $definition The operation definition, when resolved.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param array<string, mixed>                                           $input      The prepared input.
     * @param boolean|null                                                   $committed  The phase value.
     * @param array<string, mixed>|null                                      $raw        The raw execute result, when execute returned.
     *
     * @return array<string, mixed>
     */
    private static function safe_failure(
        string $request_id,
        MeprApiException $e,
        ?array $definition,
        array $policy,
        array $input,
        ?bool $committed = false,
        ?array $raw = null
    ): array {
        try {
            return self::failure($request_id, $e, $definition, $policy, $input, $committed, $raw);
        } catch (Throwable $unused) {
            $readonly = null === $definition || MeprApiRegistry::is_readonly($definition);

            return [
                'ok'         => false,
                'request_id' => $request_id,
                'error'      => [
                    'type'    => MeprApiException::INTERNAL_ERROR,
                    'message' => 'An internal error occurred.',
                    'details' => $readonly ? [] : ['committed' => $committed],
                ],
            ];
        }
    }

    /**
     * Builds a failure result from a typed exception.
     *
     * Only the `details` keys the error type lists survive. `committed` exists
     * on non-readonly operations only, and the runner fills `retryable` and
     * `reconcile`.
     *
     * An unknown type becomes `internal_error`. On a non-readonly operation, a
     * type that cannot carry `committed` and `subject` becomes `internal_error` too once
     * execute returned, because the write is committed by then.
     *
     * @param string                                                         $request_id The request id.
     * @param MeprApiException                                               $e          The exception.
     * @param array<string, mixed>|null                                      $definition The operation definition, when resolved.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param array<string, mixed>                                           $input      The prepared input, used to resolve the subject.
     * @param boolean|null                                                   $committed  Whether the write is committed: true after execute, null during it, false before.
     * @param array<string, mixed>|null                                      $raw        The raw execute result, when execute returned.
     *
     * @return array<string, mixed>
     */
    private static function failure(
        string $request_id,
        MeprApiException $e,
        ?array $definition,
        array $policy,
        array $input,
        ?bool $committed = false,
        ?array $raw = null
    ): array {
        $type    = $e->get_type();
        $message = $e->getMessage();
        $details = $e->get_details();

        if (!MeprApiException::is_valid_type($type)) {
            $details['committed'] = $committed ?? self::clean_committed($details['committed'] ?? null);
            $type                 = MeprApiException::INTERNAL_ERROR;
            $message              = 'An internal error occurred.';
        }

        $message = wp_strip_all_tags($message);

        if ('' === $message) {
            $message = 'An error occurred.';
        }

        $readonly = null === $definition || MeprApiRegistry::is_readonly($definition);

        if (!$readonly) {
            if (
                true === $committed
                && (
                    !in_array('committed', MeprApiException::DETAIL_KEYS[$type], true)
                    || !in_array('subject', MeprApiException::DETAIL_KEYS[$type], true)
                )
            ) {
                $type    = MeprApiException::INTERNAL_ERROR;
                $message = 'An internal error occurred.';
            }

            $details = self::apply_phase($type, $details, $definition, $policy, $input, $committed, $raw);
        }

        $details = self::normalize_details($type, $details, $definition, $policy, $input, $readonly);

        return [
            'ok'         => false,
            'request_id' => $request_id,
            'error'      => [
                'type'    => $type,
                'message' => $message,
                'details' => $details,
            ],
        ];
    }

    /**
     * Applies what the runner knows about the phase to the details of a write failure.
     *
     * After execute returned the write is committed, so `committed` is true and a
     * missing `subject` is read from the raw result, then from the input. Before
     * execute nothing is committed, so a `committed` the exception carries is
     * false, and `outcome_unknown` reports false. While execute runs the
     * callback's own value stands. An error type that cannot carry `committed` and `subject`
     * is replaced by `internal_error` before this runs.
     *
     * @param string                                                         $type       The error type.
     * @param array<string, mixed>                                           $details    The details as thrown.
     * @param array<string, mixed>|null                                      $definition The operation definition.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param array<string, mixed>                                           $input      The prepared input.
     * @param boolean|null                                                   $committed  The phase value.
     * @param array<string, mixed>|null                                      $raw        The raw execute result, when execute returned.
     *
     * @return array<string, mixed>
     */
    private static function apply_phase(
        string $type,
        array $details,
        ?array $definition,
        array $policy,
        array $input,
        ?bool $committed,
        ?array $raw
    ): array {
        if (true === $committed) {
            $details['committed'] = true;

            if (null !== $definition && null === self::clean_id($details['subject'] ?? null)) {
                $subject = self::subject($definition, $policy, $raw ?? [])
                    ?? self::subject($definition, $policy, $input);
                if (null !== $subject) {
                    $details['subject'] = $subject;
                }
            }
        } elseif (false === $committed) {
            if (MeprApiException::OUTCOME_UNKNOWN === $type || array_key_exists('committed', $details)) {
                $details['committed'] = false;
            }
        }

        return $details;
    }

    /**
     * Keeps the details an error type lists and fixes their shape.
     *
     * @param string                                                         $type       The error type.
     * @param array<string, mixed>                                           $details    The details as thrown.
     * @param array<string, mixed>|null                                      $definition The operation definition, when resolved.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param array<string, mixed>                                           $input      The prepared input.
     * @param boolean                                                        $readonly   Whether the operation is readonly or unresolved.
     *
     * @return array<string, mixed>
     */
    private static function normalize_details(
        string $type,
        array $details,
        ?array $definition,
        array $policy,
        array $input,
        bool $readonly
    ): array {
        $details = array_intersect_key($details, array_flip(MeprApiException::DETAIL_KEYS[$type]));

        foreach ($details as $key => $value) {
            if (null === $value && 'committed' !== $key) {
                unset($details[$key]);
            }
        }

        if (isset($details['reason']) && !in_array($details['reason'], MeprApiException::REASONS[$type] ?? [], true)) {
            unset($details['reason']);
        }
        if (
            isset($details['next_action'])
            && !in_array($details['next_action'], MeprApiException::NEXT_ACTIONS, true)
        ) {
            unset($details['next_action']);
        }
        if (isset($details['gateway_code'])) {
            $details['gateway_code'] = self::gateway_code($details['gateway_code']);
        }
        if (isset($details['fields'])) {
            $details['fields'] = self::clean_fields($details['fields']);
        }
        foreach (['subject', 'id'] as $key) {
            if (isset($details[$key])) {
                $details[$key] = self::clean_id($details[$key]);
            }
            if (null === ($details[$key] ?? null)) {
                unset($details[$key]);
            }
        }
        foreach (['resource', 'gateway', 'action'] as $key) {
            if (isset($details[$key])) {
                $details[$key] = self::clean_string($details[$key]);
            }
        }
        if (isset($details['amount_refunded'])) {
            $details['amount_refunded'] = self::clean_amount($details['amount_refunded']);
        }
        if (null === ($details['amount_refunded'] ?? null)) {
            unset($details['amount_refunded']);
        }
        foreach (['partial', 'refund_done'] as $key) {
            if (isset($details[$key]) && !is_bool($details[$key])) {
                unset($details[$key]);
            }
        }

        $details = self::apply_retryable($type, $details);
        $details = self::clean_reconcile($type, $details);

        if ($readonly) {
            unset(
                $details['committed'],
                $details['subject'],
                $details['partial'],
                $details['refund_done'],
                $details['amount_refunded']
            );
        } elseif (array_key_exists('committed', $details)) {
            $details['committed'] = self::clean_committed($details['committed']);
        } elseif (MeprApiException::OUTCOME_UNKNOWN === $type) {
            $details['committed'] = null;
        }

        if (null !== $definition) {
            if (self::protected_subject($definition, $policy)) {
                unset($details['subject']);
            }
            $details = self::fill_reconcile($type, $details, $definition, $policy, $input);
        }

        return $details;
    }

    /**
     * Sets `retryable` where the runner owns it and removes it elsewhere.
     *
     * @param string               $type    The error type.
     * @param array<string, mixed> $details The details.
     *
     * @return array<string, mixed>
     */
    private static function apply_retryable(string $type, array $details): array
    {
        $locked = MeprApiException::CONFLICT === $type && 'locked' === ($details['reason'] ?? '');

        if ($locked || MeprApiException::GATEWAY_UNAVAILABLE === $type) {
            $details['retryable'] = true;
        } elseif (MeprApiException::GATEWAY_ERROR !== $type || !is_bool($details['retryable'] ?? null)) {
            unset($details['retryable']);
        }

        return $details;
    }

    /**
     * Tells whether an error calls for `details.reconcile`.
     *
     * @param string               $type    The error type.
     * @param array<string, mixed> $details The details.
     *
     * @return boolean
     */
    private static function needs_reconcile(string $type, array $details): bool
    {
        return MeprApiException::OUTCOME_UNKNOWN === $type
            || (MeprApiException::CONFLICT === $type && 'reconcile_required' === ($details['reason'] ?? ''));
    }

    /**
     * Keeps a well formed `details.reconcile` and removes anything else.
     *
     * Only `operation` and `field` as non-empty strings and `id` as a non-empty
     * string or an integer survive. The key is dropped when the error does not
     * call for it or nothing valid is left.
     *
     * @param string               $type    The error type.
     * @param array<string, mixed> $details The details.
     *
     * @return array<string, mixed>
     */
    private static function clean_reconcile(string $type, array $details): array
    {
        $thrown = isset($details['reconcile']) && is_array($details['reconcile']) ? $details['reconcile'] : [];
        $own    = [];

        unset($details['reconcile']);

        if (!self::needs_reconcile($type, $details)) {
            return $details;
        }

        foreach (['operation', 'field'] as $key) {
            $value = is_string($thrown[$key] ?? null) ? self::clean_string($thrown[$key]) : '';
            if ('' !== $value) {
                $own[$key] = $value;
            }
        }
        $id = self::clean_id($thrown['id'] ?? null);
        if (null !== $id) {
            $own['id'] = $id;
        }

        if ($own) {
            $details['reconcile'] = $own;
        }

        return $details;
    }

    /**
     * Fills `details.reconcile` from `meta.reconcile` and the subject.
     *
     * The callback's own well formed `reconcile` keys, already cleaned, win.
     *
     * @param string                                                         $type       The error type.
     * @param array<string, mixed>                                           $details    The details.
     * @param array<string, mixed>                                           $definition The operation definition.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param array<string, mixed>                                           $input      The prepared input.
     *
     * @return array<string, mixed>
     */
    private static function fill_reconcile(
        string $type,
        array $details,
        array $definition,
        array $policy,
        array $input
    ): array {
        if (!self::needs_reconcile($type, $details) || empty($definition['meta']['reconcile'])) {
            return $details;
        }

        $static  = $definition['meta']['reconcile'];
        $base    = [
            'operation' => $static['operation'],
            'field'     => $static['field'],
        ];
        $subject = $details['subject'] ?? self::subject($definition, $policy, $input);
        if (null !== $subject) {
            $base['id'] = $subject;
        }

        $details['reconcile'] = array_merge($base, $details['reconcile'] ?? []);

        return $details;
    }

    /**
     * Reads the record id of a result or input through `meta.subject_field`.
     *
     * @param array<string, mixed>                                           $definition The operation definition.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param array<string, mixed>                                           $source     The result or input to read from.
     *
     * @return string|integer|null The id when it is a scalar id, else null.
     */
    private static function subject(array $definition, array $policy, array $source)
    {
        if (self::protected_subject($definition, $policy)) {
            return null;
        }

        $field = $definition['meta']['subject_field'] ?? 'id';
        $id    = $source[$field] ?? null;

        return self::clean_id($id);
    }

    /**
     * Tells whether the effective subject field carries protected data.
     *
     * @param array<string, mixed>                                           $definition The operation definition.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     *
     * @return boolean
     */
    private static function protected_subject(array $definition, array $policy): bool
    {
        $field = $definition['meta']['subject_field'] ?? 'id';

        return self::is_protected_field($definition, $field, [], $policy['denied']);
    }

    /**
     * Tells whether a field carries protected data under the shared policy.
     *
     * A field is protected when it is sensitive in the schemas, Class N,
     * listed in `meta.secret_output`, denied on the surface by `meta.field_exceptions`,
     * or Class P and not allowed on the surface.
     *
     * @param array<string, mixed>|null $definition The operation definition, when resolved.
     * @param string                    $field      The field name.
     * @param array<int, string>        $allowed    The Class P names allowed on the surface.
     * @param array<int, string>        $denied     The names `meta.field_exceptions` denies on the surface.
     *
     * @return boolean
     */
    private static function is_protected_field(
        ?array $definition,
        string $field,
        array $allowed,
        array $denied
    ): bool {
        return MeprApiSchema::is_sensitive_property($definition, $field)
            || self::is_withheld_field($field, $allowed, array_merge(self::secret_output($definition), $denied));
    }

    /**
     * Lists the names the audit copy always redacts, wherever they appear.
     *
     * These are the names listed in `meta.secret_output`, the names the schemas
     * flag sensitive at any depth and the names `meta.field_exceptions` denies on
     * the surface. They match by normalized name, so an undeclared alias of one
     * inside an open object is redacted too.
     *
     * @param array<string, mixed>|null $definition The operation definition, when resolved.
     * @param array<int, string>        $denied     The names `meta.field_exceptions` denies on the surface.
     *
     * @return array<int, string>
     */
    private static function audit_redacted_names(?array $definition, array $denied): array
    {
        return array_values(array_unique(MeprApiSchema::normalize_names(array_merge(
            self::secret_output($definition),
            MeprApiSchema::sensitive_names($definition['input_schema'] ?? null),
            MeprApiSchema::sensitive_names($definition['output_schema'] ?? null),
            $denied
        ))));
    }

    /**
     * Returns the names an operation lists in `meta.secret_output`.
     *
     * @param array<string, mixed>|null $definition The operation definition, when resolved.
     *
     * @return array<int, string>
     */
    private static function secret_output(?array $definition): array
    {
        return (array) ($definition['meta']['secret_output'] ?? []);
    }

    /**
     * Tells whether a field is withheld from a caller: Class N, or Class P and not allowed on the surface.
     *
     * Sensitive and secret fields are not withheld from the caller who may see
     * them. Passing `$secret` also withholds the names it lists.
     *
     * @param string             $field   The field name.
     * @param array<int, string> $allowed The Class P names allowed on the surface.
     * @param array<int, string> $secret  Extra names always withheld.
     *
     * @return boolean
     */
    private static function is_withheld_field(string $field, array $allowed, array $secret = []): bool
    {
        return MeprApiSchema::is_class_n_name($field)
            || MeprApiSchema::is_audit_withheld($field, $allowed, $secret);
    }

    /**
     * Tells whether the id of a `details.reconcile` is withheld from the caller.
     *
     * It is withheld when no usable field accompanies it, when the operation
     * `reconcile.operation` names cannot be resolved, or when the field is Class N,
     * denied on the surface by the write operation or by that operation, or Class P
     * and not allowed on the surface. Sensitive and secret fields stay visible to
     * the caller. The caller result and the audit copy both start from this rule.
     *
     * @param array<string, mixed>|null                                      $definition The operation definition, when resolved.
     * @param array<string, mixed>                                           $reconcile  The cleaned `details.reconcile`.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param string                                                         $surface    The surface.
     *
     * @return boolean
     */
    private static function is_withheld_reconcile(
        ?array $definition,
        array $reconcile,
        array $policy,
        string $surface
    ): bool {
        $field = $reconcile['field'] ?? null;

        if (!is_string($field) || '' === $field) {
            return true;
        }

        $denied = $policy['denied'];

        if (isset($reconcile['operation'])) {
            $target = MeprApiRegistry::get((string) $reconcile['operation']);

            if (null === $target) {
                return true;
            }

            $denied = array_merge($denied, self::field_policy($target, $surface)['denied']);
        }

        return self::is_withheld_field($field, $policy['allowed'], $denied);
    }

    /**
     * Tells whether the id of a `details.reconcile` is protected in the audit copy.
     *
     * Everything withheld from the caller is protected here too. Sensitive and
     * secret fields of the operation that ran and of the operation
     * `reconcile.operation` names are protected as well.
     *
     * @param array<string, mixed>|null                                      $definition The operation definition, when resolved.
     * @param array<string, mixed>                                           $reconcile  The cleaned `details.reconcile`.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param string                                                         $surface    The surface.
     *
     * @return boolean
     */
    private static function is_protected_reconcile(
        ?array $definition,
        array $reconcile,
        array $policy,
        string $surface
    ): bool {
        if (self::is_withheld_reconcile($definition, $reconcile, $policy, $surface)) {
            return true;
        }

        $field = (string) $reconcile['field'];

        if (self::is_protected_field($definition, $field, $policy['allowed'], $policy['denied'])) {
            return true;
        }

        if (!isset($reconcile['operation'])) {
            return false;
        }

        $target = MeprApiRegistry::get((string) $reconcile['operation']);
        $denied = array_merge($policy['denied'], self::field_policy($target, $surface)['denied']);

        return self::is_protected_field($target, $field, $policy['allowed'], $denied);
    }

    /**
     * Removes the record ids a failure carries when the surface may not see them.
     *
     * `details.subject` goes when the subject field is protected. `details.id`
     * goes when it, or the subject field, is Class N, denied on the surface or
     * Class P and not allowed on it. `details.reconcile.id` goes when
     * is_withheld_reconcile() says so. Sensitive and secret reconcile fields stay
     * visible to the caller.
     *
     * @param array<string, mixed>                                           $result     The normalized result.
     * @param array<string, mixed>|null                                      $definition The operation definition, when resolved.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     * @param string                                                         $surface    The surface.
     *
     * @return array<string, mixed>
     */
    private static function withhold_protected_details(
        array $result,
        ?array $definition,
        array $policy,
        string $surface
    ): array {
        if (!empty($result['ok']) || !isset($result['error']['details']) || !is_array($result['error']['details'])) {
            return $result;
        }

        $details = $result['error']['details'];

        $subject_field = (string) ($definition['meta']['subject_field'] ?? 'id');

        if (isset($details['subject']) && self::is_protected_subject_key($definition, 'subject', $policy)) {
            unset($details['subject']);
        }

        if (isset($details['id'])) {
            $hidden = self::is_withheld_field('id', $policy['allowed'], $policy['denied'])
                || self::is_withheld_field($subject_field, $policy['allowed'], $policy['denied']);

            if ($hidden) {
                unset($details['id']);
            }
        }

        if (isset($details['reconcile']['id'])) {
            if (self::is_withheld_reconcile($definition, $details['reconcile'], $policy, $surface)) {
                unset($details['reconcile']['id']);
            }
        }

        $result['error']['details'] = $details;

        return $result;
    }

    /**
     * Resolves the field policy of the surface a context names.
     *
     * A context without a string surface resolves against an empty surface, so
     * every name `meta.field_exceptions` lists is denied.
     *
     * @param array<string, mixed>|null $definition The operation definition, when resolved.
     * @param array<string, mixed>      $context    The raw or normalized context.
     *
     * @return array{allowed: array<int, string>, denied: array<int, string>}
     */
    private static function surface_policy(?array $definition, array $context): array
    {
        return self::field_policy($definition, self::surface_name($context));
    }

    /**
     * Reads the surface a context names, or an empty string when it is not a string.
     *
     * @param array<string, mixed> $context The raw or normalized context.
     *
     * @return string
     */
    private static function surface_name(array $context): string
    {
        return is_string($context['surface'] ?? null) ? $context['surface'] : '';
    }

    /**
     * Tells whether the record id kept under an error details key is protected.
     *
     * The key is the literal `id` or `subject` name, and the record it names is
     * the one `meta.subject_field` points at, so either field protects it.
     *
     * @param array<string, mixed>|null                                      $definition The operation definition, when resolved.
     * @param string                                                         $key        The details key.
     * @param array{allowed: array<int, string>, denied: array<int, string>} $policy     The field policy of the surface.
     *
     * @return boolean
     */
    private static function is_protected_subject_key(?array $definition, string $key, array $policy): bool
    {
        $subject_field = (string) ($definition['meta']['subject_field'] ?? 'id');

        return self::is_protected_field($definition, $key, $policy['allowed'], $policy['denied'])
            || self::is_protected_field($definition, $subject_field, $policy['allowed'], $policy['denied']);
    }

    /**
     * Cleans a scalar record id: an integer as is, a string sanitized and capped.
     *
     * @param mixed $value The value.
     *
     * @return string|integer|null Null when the value is not an id or nothing is left of it.
     */
    private static function clean_id($value)
    {
        if (is_int($value)) {
            return $value;
        }

        $id = is_string($value) ? self::clean_string($value) : '';

        return '' === $id ? null : $id;
    }

    /**
     * Cleans the `committed` flag an exception carries while its phase is unknown.
     *
     * Only a real boolean or null is trusted. Anything else means unknown.
     *
     * @param mixed $value The value as thrown.
     *
     * @return boolean|null
     */
    private static function clean_committed($value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    /**
     * Maps a model exception that signals invalid data.
     *
     * The message is the model's admin string and is returned to the caller.
     * While execute runs, an earlier write may have been committed, so the
     * details carry `committed` null.
     *
     * @param MeprCreateException $e         The exception.
     * @param boolean|null        $committed The phase value.
     *
     * @return MeprApiException
     */
    private static function map_model_exception(MeprCreateException $e, ?bool $committed): MeprApiException
    {
        $message = '' === $e->getMessage() ? 'Invalid input.' : $e->getMessage();
        $details = ['fields' => ['/' => $message]];

        if (null === $committed) {
            $details['committed'] = null;
        }

        return new MeprApiException(MeprApiException::INVALID_INPUT, $message, $details, $e);
    }

    /**
     * Maps any other throwable to `internal_error` with a generic message.
     *
     * @param Throwable    $e         The throwable.
     * @param boolean|null $committed Whether the write may be committed (null when unknown).
     *
     * @return MeprApiException
     */
    private static function internal_error(Throwable $e, ?bool $committed): MeprApiException
    {
        return new MeprApiException(
            MeprApiException::INTERNAL_ERROR,
            'An internal error occurred.',
            ['committed' => $committed],
            $e
        );
    }

    /**
     * Sanitizes a string and truncates it to the audit and context limit.
     *
     * @param mixed $value The value.
     *
     * @return string An empty string when the value is not a string or number.
     */
    private static function clean_string($value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        return mb_substr(sanitize_text_field((string) $value), 0, self::MAX_STRING_SIZE);
    }

    /**
     * Keeps a finite number as is, cleans a string and drops anything else.
     *
     * @param mixed $value The value.
     *
     * @return integer|float|string|null Null when the value is not usable.
     */
    private static function clean_amount($value)
    {
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }

        return is_string($value) ? self::clean_string($value) : null;
    }

    /**
     * Normalizes the acting user id, failing closed on anything ambiguous.
     *
     * Only a positive integer or a string made of digits only that fits an
     * integer is accepted. Booleans, floats, negative numbers, mixed strings and
     * oversized strings return 0 so the permission check denies the call with
     * no_acting_user.
     *
     * @param mixed $value The raw user id from the caller context.
     *
     * @return integer The user id, or 0 when the value is not a valid id.
     */
    private static function clean_user_id($value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value) && ctype_digit($value)) {
            return max(0, MeprApiSchema::parse_int_string($value) ?? 0);
        }

        return 0;
    }

    /**
     * Whether a flag value means true: true, 1, or a string that spells true. Everything else is false.
     *
     * @param mixed $value The value.
     *
     * @return boolean
     */
    private static function is_true($value): bool
    {
        if (true === $value || 1 === $value) {
            return true;
        }

        return is_string($value) && true === MeprApiSchema::parse_bool_string($value);
    }

    /**
     * Reduces a gateway code to safe characters and a fixed length.
     *
     * @param mixed $code The remote code.
     *
     * @return string `unknown` when nothing is left.
     */
    private static function gateway_code($code): string
    {
        $code = is_string($code)
            ? substr((string) preg_replace('/[^A-Za-z0-9_.:-]/', '', $code), 0, self::GATEWAY_CODE_MAX)
            : '';

        return '' === $code ? 'unknown' : $code;
    }

    /**
     * Keeps string messages keyed by string paths, with markup removed.
     *
     * @param mixed $fields The `details.fields` value.
     *
     * @return array<string, string>
     */
    private static function clean_fields($fields): array
    {
        $clean = [];

        foreach ((array) $fields as $path => $message) {
            $path = mb_substr(wp_strip_all_tags((string) $path), 0, self::MAX_PATH_SIZE);

            if (is_string($message) && '' !== $path) {
                $clean[$path] = wp_strip_all_tags($message);
            }
        }

        return $clean;
    }

    /**
     * Keeps the audit-only `meta` map: scalar values with finite numbers, string values truncated.
     *
     * @param mixed $meta The caller's meta.
     *
     * @return array<string, bool|int|float|string>
     */
    private static function clean_meta($meta): array
    {
        $clean = [];

        foreach (is_array($meta) ? $meta : [] as $key => $value) {
            $key = sanitize_key((string) $key);

            if ('' === $key || !is_scalar($value) || (is_float($value) && !is_finite($value))) {
                continue;
            }

            $clean[$key] = is_string($value) ? mb_substr($value, 0, self::MAX_STRING_SIZE) : $value;
        }

        return $clean;
    }
}
