<?php

defined('ABSPATH') || exit;

/**
 * Contract for a class that supplies API operation definitions to the
 * MeprApiRegistry.
 *
 * Core registers its own implementations from a fixed list. Add-ons return
 * their fully qualified class names from the `mepr_api_operation_providers`
 * filter and load those classes themselves.
 *
 * Definition shape
 * ----------------
 * Required keys:
 * - name             (string)   `vendor/slug`, lowercase letters, digits and hyphens.
 * - label            (string)   Short human readable title.
 * - description      (string)   One sentence describing the operation.
 * - category         (string)   A slug returned by MeprApiRegistry::categories().
 * - resource         (string)   Lowercase hyphenated noun, for example `member-sync`.
 * - action           (string)   Lowercase hyphenated verb, for example `cancel`.
 * - input_schema     (array)    JSON Schema object describing the input.
 * - output_schema    (array)    JSON Schema object describing the output.
 * - execute_callback (callable) function (array $input, array $context): array. Runs the operation.
 * - permission       (string)   `read` or `write`. Must be `write` unless the operation is readonly.
 * - supports_dry_run (boolean)  Must be true unless the operation is readonly.
 * - meta             (array)    See below.
 *
 * Optional keys:
 * - surfaces            (array)    Subset of `cli`, `mcp`, `rest`, `admin`. Defaults to `['cli', 'admin']`.
 * - preview_callback    (callable) function (array $input, array $context): array. Required when `supports_dry_run` is true.
 *                                  The result carries `dry_run` true, `would_change` (list of `{ field, old, new }` where
 *                                  field is a string and old and new are strings holding the stringified value, or null),
 *                                  `checks` (list of `{ name, passed }` with a string name and a boolean) and, for gateway
 *                                  actions, `would_call_gateway`, `gateway` and `checks_not_run`. Every output key is
 *                                  optional. The result must match the dry run schema derived from `output_schema`. The old and new
 *                                  values of a `would_change` entry are masked when its field is sensitive, secret or withheld.
 * - permission_callback (callable) function (array $input, array $context): boolean. Extra check of the operation itself.
 *
 * Keys of `meta`:
 * - annotations                (array)  Required. Booleans `readonly`, `destructive` and `idempotent`.
 *                                       `destructive` must match the action: true when the action contains a token such as
 *                                       delete, refund, cancel, suspend, resume, resync, reset, expire, remove, unenroll,
 *                                       prune or rotate, otherwise false. A readonly operation has `read` permission, no
 *                                       dry run, `destructive` false and `idempotent` true, whatever its action name.
 * - reconcile                  (array)  `{ operation, field }`. Required for gateway writes (cancel, suspend, resume,
 *                                       refund). `operation` names a registered readonly operation exposed on every
 *                                       surface of the write.
 * - cli                         (array)  CLI hints such as `aliases`, a map of input property name to CLI flag used to
 *                                       avoid reserved or duplicate flags.
 * - secret_output              (array)  Output properties shown only on the CLI. Valid only when `surfaces` is exactly
 *                                       `['cli']`.
 * - extra_permission_callbacks (array)  Map of id to callable with the permission callback signature. Filters add
 *                                       entries; every callable must pass in addition to the capability check.
 * - http                       (array)  `{ method, path }` strings for REST.
 * - lookup_fields              (array)  List of input properties that identify the subject.
 * - field_exceptions           (array)  Map of output field to the surfaces it is allowed on. Names compare through
 *                                       normalize_name(), ignoring case and treating a hyphen like an underscore. A
 *                                       surface that is not listed is denied, and a denial outweighs an allowance. An
 *                                       allowance exposes the field at the root of the result only, so a nested Class P
 *                                       field stays withheld, including in `would_change` paths. A Class N name is
 *                                       rejected, and so are two keys that normalize to the same name. An
 *                                       allowance for a Class P name must name a declared top level output property.
 * - subject_field              (string) Input or output property that names the subject. It cannot name a Class N, Class P,
 *                                       secret or sensitive property, and a property of the `password` format counts
 *                                       as sensitive without the flag.
 *
 * Properties are declared at the top level of their node. `surfaces` and every surface list are unique lists of valid
 * surfaces, and every `meta` container is an array.
 *
 * Schemas cannot use `$ref`, `$dynamicRef`, `$recursiveRef`, `patternProperties`, `allOf`, `not`, `if`, `then`,
 * `else`, `dependentSchemas`, `dependentRequired` or `dependencies`: WordPress cannot validate them, and they can hide
 * properties from the registry. Inline the schema and declare each property. A `oneOf` or `anyOf` branch may hold `required` only.
 * `items` is a single schema; the list form (tuples) is not supported.
 * Names listed in `required` count as declared names. `surfaces` is a non-empty list.
 *
 * Audit and dry run: the `mepr_api_operation_executed` payload keeps the undeclared scalar keys of an object only when
 * its `additionalProperties` is exactly true, although validation treats an omitted keyword as open. Only a list
 * action whose result carries the `items`, `total`, `page` and `per_page` envelope is audited as `{ count }`; any other
 * result is audited in full through redaction. A `would_change` old or new string is masked only when its field, or a
 * segment of its path, names a protected field.
 *
 * Audit failure: when building the `mepr_api_operation_executed` payload or dispatching it throws, the runner writes
 * the operation name, the stage and the exception class to the PHP error log. The exception message is never
 * written. A listener that throws is contained.
 *
 * Rules enforced at registration: property names that carry credentials or card data may not appear anywhere in a
 * schema, input names may not collide with WP-CLI flags or with the bridge names `dry_run`, `execute` and
 * `confirmation_token`, and a non readonly resync operation on `rest` or `mcp` declares the `offset` and `limit`
 * inputs and the `processed` and `next_offset` outputs. A definition that breaks a rule is skipped and reported
 * through `MeprApiRegistry::errors()`. Each skipped definition has its own key: its name, or the name followed by `#`
 * and its position when the name is registered or already reported, and `(unnamed)#` and its position when it has
 * none.
 *
 * Filters
 * -------
 * `mepr_api_operation_definition( array $definition, string $origin )` runs once per definition. `$origin` is `core`
 * or the provider class name. A filter may change `label`, `description`, `category`, `input_schema`,
 * `output_schema`, `meta.http`, `meta.cli`, `meta.lookup_fields` and `meta.subject_field`, add surfaces to a core
 * operation, and add entries to `meta.extra_permission_callbacks`. Only these changes are undone, each with a
 * notice: changes to `name`, `resource`, `action`, `permission`, the callbacks, `supports_dry_run`,
 * `meta.annotations`, `meta.reconcile`, `meta.field_exceptions`, `meta.secret_output`, changes to the surfaces of an add-on operation, surfaces removed from a core operation and extra permission callbacks that were removed or
 * replaced. Every other change is kept and validated like any definition.
 * The filter fails closed: when it throws, returns a non-array or returns a malformed container, the operation is
 * skipped and reported, never registered unfiltered, and the other operations are unaffected.
 *
 * `mepr_api_export_operation( array $operation, array $definition )` runs once per operation of
 * `MeprApiRegistry::export()` with the published operation and its raw definition. `export()` never adds a `cli`
 * block itself; the command line adds it here. A callback that throws or returns a non-array is ignored.
 *
 * Every callback receives the input array and the context array. The context carries the calling surface and the
 * acting user id. Permission callbacks receive the raw input and tolerate missing keys. `execute_callback` and
 * `preview_callback` receive the prepared input: defaults applied, strings coerced, validated, then sanitized. Keys
 * that match a Class N name or start with `_mepr_` are removed from open objects at every depth without an error.
 *
 * Minimal example:
 *
 *     [
 *         'name'             => 'my-addon/widgets-list',
 *         'label'            => 'List widgets',
 *         'description'      => 'Lists widgets.',
 *         'category'         => 'tools',
 *         'resource'         => 'widget',
 *         'action'           => 'list',
 *         'input_schema'     => ['type' => 'object', 'properties' => ['page' => ['type' => 'integer']]],
 *         'output_schema'    => ['type' => 'object', 'properties' => ['total' => ['type' => 'integer']]],
 *         'execute_callback' => [My_Addon_Widgets::class, 'list_widgets'],
 *         'permission'       => 'read',
 *         'supports_dry_run' => false,
 *         'meta'             => [
 *             'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
 *         ],
 *     ]
 */
interface MeprApiOperationsInterface
{
    /**
     * Gets the operation definitions this class provides.
     *
     * @return array<int, array<string, mixed>> A list of operation definitions, each shaped as described above.
     */
    public static function definitions(): array;
}
