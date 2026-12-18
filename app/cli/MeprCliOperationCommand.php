<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Runs one API operation from the command line.
 *
 * Maps arguments to operation input, calls the operation through MeprApiRunner with the `cli` surface,
 * and prints the result through the shared base class. One instance serves one operation definition.
 */
class MeprCliOperationCommand extends MeprCliCommand
{
    /**
     * The most pages `--all` fetches from one list before it stops with an error.
     */
    public const MAX_PAGES = 10000;

    /**
     * The operation definition.
     *
     * @var array<string, mixed>
     */
    private $definition;

    /**
     * The parameter specs of the operation.
     *
     * @var array<int, array<string, mixed>>
     */
    private $specs;

    /**
     * The active progress bar, if any.
     *
     * @var object|null
     */
    private $bar = null;

    /**
     * The message of the active progress bar.
     *
     * @var string
     */
    private $bar_message = '';

    /**
     * The tick count already reported to the active progress bar.
     *
     * @var integer
     */
    private $bar_done = 0;

    /**
     * Whether progress output is wanted for this run.
     *
     * @var boolean
     */
    private $show_progress = false;

    /**
     * Constructor.
     *
     * @param array<string, mixed> $definition The operation definition.
     */
    public function __construct(array $definition)
    {
        $this->definition = $definition;
        $this->specs      = MeprCliGenerator::flag_specs($definition);
    }

    /**
     * Runs the operation for one invocation.
     *
     * @param  array<int, string>   $args       The positional arguments.
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @return void
     */
    public function run(array $args, array $assoc_args)
    {
        $format  = (string) $this->flag($assoc_args, 'format', 'table');
        $allowed = MeprCliGenerator::is_list($this->definition)
            ? MeprCliGenerator::LIST_FORMATS
            : MeprCliGenerator::RECORD_FORMATS;

        if (!in_array($format, $allowed, true)) {
            $this->error(sprintf('Invalid --format "%s". Use one of: %s.', $format, implode(', ', $allowed)));
            return;
        }

        $unreadable = $this->unreadable_switch($assoc_args);

        if (null !== $unreadable) {
            $this->stop('invalid_input', sprintf('Invalid --%s value. Use true or false.', $unreadable), $format);
            return;
        }

        $dry_run = !MeprCliGenerator::is_readonly($this->definition) && $this->bool_flag($assoc_args, 'dry-run');

        try {
            $input = $this->build_input(array_values($args), $assoc_args);
            $this->check_paging_flags($input, $assoc_args);
        } catch (MeprApiException $e) {
            $this->fail(
                [
                    'type'    => $e->get_type(),
                    'message' => $e->getMessage(),
                    'details' => $e->get_details(),
                ],
                $format
            );
            return;
        }

        $destructive = MeprCliGenerator::is_destructive($this->definition);

        if ($destructive && !$dry_run && !$this->confirm_destructive($assoc_args)) {
            return;
        }

        $this->show_progress = 'table' === $format && !$this->is_porcelain($assoc_args);

        /*
         * The bar is closed before the result or the failure is printed, and progress is switched off so
         * a later run of the same instance starts clean.
         */
        try {
            $result = $this->execute($input, $assoc_args, $dry_run);
        } finally {
            $this->finish_progress();
            $this->show_progress = false;
        }

        if (empty($result['ok'])) {
            $this->fail((array) ($result['error'] ?? []), $format);
            return;
        }

        $this->render_result((array) $result['data'], $assoc_args, $format, $dry_run);
    }

    /**
     * Finds a switch given a value that is not a boolean, which would otherwise read as off.
     *
     * A mistyped `--dry-run` must not run the write, and a mistyped `--all` must not return one page.
     *
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @return string|null The name of the first such switch.
     */
    private function unreadable_switch(array $assoc_args)
    {
        foreach (['dry-run', 'all', 'yes', 'porcelain'] as $name) {
            if (array_key_exists($name, $assoc_args) && null === $this->parse_boolean($assoc_args[$name])) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Maps command-line arguments to the operation input.
     *
     * Only values the caller gave are returned, so schema defaults still apply in the runner. A required
     * secret the caller left out is prompted for when standard input is a terminal that can hide it. A
     * positional argument and a prompted value are read like a flag of the same input, see from_text().
     *
     * @param  array<int, string>   $args       The positional arguments.
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @return array<string, mixed>
     *
     * @throws MeprApiException An `invalid_input` error for malformed JSON or a value given both ways.
     */
    protected function build_input(array $args, array $assoc_args)
    {
        $input    = [];
        $position = 0;

        foreach ($this->specs as $spec) {
            $found = false;
            $value = null;

            $this->check_bare_flags($spec, $assoc_args);

            switch ($spec['kind']) {
                case MeprCliGenerator::KIND_POSITIONAL:
                    $found = array_key_exists($position, $args);
                    $value = $found ? $this->from_text($spec, $args[$position]) : null;
                    ++$position;
                    break;
                case MeprCliGenerator::KIND_BOOLEAN:
                    $found = array_key_exists($spec['flag'], $assoc_args);
                    $value = $found ? $this->to_boolean($assoc_args[$spec['flag']]) : null;
                    break;
                case MeprCliGenerator::KIND_LIST:
                case MeprCliGenerator::KIND_JSON:
                case MeprCliGenerator::KIND_SCALAR_OR_JSON:
                    list($found, $value) = $this->read_structured($spec, $assoc_args);
                    break;
                default:
                    $found = array_key_exists($spec['flag'], $assoc_args);
                    $value = $found ? $assoc_args[$spec['flag']] : null;
            }

            $prompts = $spec['required'] || 'password' === ($spec['schema']['format'] ?? '');

            if (!$found && $prompts && MeprCliGenerator::is_sensitive($spec) && $this->is_interactive()) {
                $typed = $this->prompt_sensitive($this->parameter_label($spec));
                $found = null !== $typed && '' !== $typed;
                $value = $found ? $this->from_text($spec, $typed) : null;
            }

            if ($found) {
                $input[$spec['name']] = $value;
            }
        }

        return $input;
    }

    /**
     * Rejects a flag that takes a value when it was given bare or negated with `--no-`.
     *
     * @param  array<string, mixed> $spec       The parameter spec.
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @return void
     *
     * @throws MeprApiException An `invalid_input` error for the input of the flag.
     */
    private function check_bare_flags(array $spec, array $assoc_args)
    {
        if (in_array($spec['kind'], [MeprCliGenerator::KIND_POSITIONAL, MeprCliGenerator::KIND_BOOLEAN], true)) {
            return;
        }

        foreach (MeprCliGenerator::flag_names($spec) as $flag) {
            if (!is_bool($assoc_args[$flag] ?? null)) {
                continue;
            }

            $list  = MeprCliGenerator::KIND_LIST === $spec['kind'] && $flag === $spec['flag'];
            $needs = $list ? 'a comma list' : 'a value';

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- validation error for the command output.
            throw $this->invalid_input($spec, sprintf('--%s needs %s.', $flag, $needs));
        }
    }

    /**
     * Reads a parameter that takes a JSON document, with or without a plain flag.
     *
     * The plain flag of a list is a comma list. The plain flag of a union of scalar and structured types is
     * passed as given, so the runner coerces it. A JSON document is passed decoded, as it is.
     *
     * @param  array<string, mixed> $spec       The parameter spec.
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @return array{0: boolean, 1: mixed} Whether it was given, and its value.
     *
     * @throws MeprApiException An `invalid_input` error for malformed JSON or a value given both ways.
     */
    private function read_structured(array $spec, array $assoc_args)
    {
        $json_flag = $spec['flag'] . MeprCliGenerator::JSON_SUFFIX;
        $has_json  = array_key_exists($json_flag, $assoc_args);
        $has_plain = MeprCliGenerator::has_plain_and_json($spec) && array_key_exists($spec['flag'], $assoc_args);

        if ($has_json && $has_plain) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- validation error for the command output.
            throw $this->invalid_input($spec, sprintf('Use either --%s or --%s, not both.', $spec['flag'], $json_flag));
        }

        if ($has_json) {
            return [true, $this->decode_json($spec, $assoc_args[$json_flag], '--' . $json_flag)];
        }

        if (!$has_plain) {
            return [false, null];
        }

        $raw = $assoc_args[$spec['flag']];

        return [true, MeprCliGenerator::KIND_LIST === $spec['kind'] ? $this->split_list($raw) : $raw];
    }

    /**
     * Converts text typed for an input, as a positional argument or at the hidden prompt, to its value.
     *
     * The text is read like a flag of the same input, by MeprCliGenerator::value_kind(): a boolean takes
     * the spellings parse_boolean() reads, a list is a comma list and a JSON document is decoded. A union
     * of scalar and structured types decodes text that starts as a JSON object or array unless `string`
     * is allowed, since there is no separate JSON flag to tell them apart. Anything else is passed as
     * typed, so the runner coerces and validates it.
     *
     * @param  array<string, mixed> $spec The parameter spec.
     * @param  mixed                $text The typed text.
     * @return mixed
     *
     * @throws MeprApiException An `invalid_input` error for malformed JSON.
     */
    private function from_text(array $spec, $text)
    {
        $schema = is_array($spec['schema'] ?? null) ? $spec['schema'] : [];

        switch (MeprCliGenerator::value_kind($schema)) {
            case MeprCliGenerator::KIND_BOOLEAN:
                return $this->to_boolean($text);
            case MeprCliGenerator::KIND_LIST:
                return $this->split_list($text);
            case MeprCliGenerator::KIND_JSON:
                return $this->decode_json($spec, $text, $this->parameter_label($spec));
            case MeprCliGenerator::KIND_SCALAR_OR_JSON:
                $structured = in_array(substr(ltrim((string) $text), 0, 1), ['{', '['], true);

                if (!$structured || in_array('string', MeprCliGenerator::types_of($schema), true)) {
                    return $text;
                }

                return $this->decode_json($spec, $text, $this->parameter_label($spec));
            default:
                return $text;
        }
    }

    /**
     * Decodes the JSON document given for an input.
     *
     * The error names where the document was given and why it cannot be decoded, never the document
     * itself, so a secret typed at the prompt is not repeated in the output.
     *
     * @param  array<string, mixed> $spec  The parameter spec.
     * @param  mixed                $text  The JSON document.
     * @param  string               $label Where the document was given, such as `--settings-json`.
     * @return mixed The decoded value.
     *
     * @throws MeprApiException An `invalid_input` error for malformed JSON.
     */
    private function decode_json(array $spec, $text, $label)
    {
        $decoded = json_decode((string) $text, true);

        if (JSON_ERROR_NONE !== json_last_error()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- validation error for the command output.
            throw $this->invalid_input($spec, sprintf('%s is not valid JSON: %s.', $label, json_last_error_msg()));
        }

        return $decoded;
    }

    /**
     * Splits a comma list into its trimmed items, leaving out blank ones.
     *
     * @param  mixed $text The comma list.
     * @return array<int, string>
     */
    private function split_list($text)
    {
        $items = array_map('trim', explode(',', (string) $text));

        return array_values(array_filter($items, static function ($item) {
            return '' !== $item;
        }));
    }

    /**
     * Rejects `--all` together with the page input of a list, since `--all` fetches every page itself.
     *
     * @param  array<string, mixed> $input      The operation input.
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @return void
     *
     * @throws MeprApiException An `invalid_input` error for the page input when both are given.
     */
    private function check_paging_flags(array $input, array $assoc_args)
    {
        $spec = $this->spec_named('page');

        if (null === $spec || !array_key_exists('page', $input) || !$this->collects_pages($assoc_args)) {
            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- validation error for the command output.
        throw $this->invalid_input($spec, sprintf('Use either --all or %s, not both.', $this->parameter_label($spec)));
    }

    /**
     * Gets the spec of the parameter for an input.
     *
     * @param  string $name The input name.
     * @return array<string, mixed>|null The spec, or null when the operation has no such input.
     */
    private function spec_named($name)
    {
        foreach ($this->specs as $spec) {
            if ($name === $spec['name']) {
                return $spec;
            }
        }

        return null;
    }

    /**
     * Gets how a parameter is written on the command line: `<flag>` for a positional one, `--flag-json`
     * for one that only takes a JSON document and `--flag` otherwise.
     *
     * @param  array<string, mixed> $spec The parameter spec.
     * @return string
     */
    private function parameter_label(array $spec)
    {
        switch ($spec['kind']) {
            case MeprCliGenerator::KIND_POSITIONAL:
                return '<' . $spec['flag'] . '>';
            case MeprCliGenerator::KIND_JSON:
                return '--' . $spec['flag'] . MeprCliGenerator::JSON_SUFFIX;
            default:
                return '--' . $spec['flag'];
        }
    }

    /**
     * Whether the invocation asks a list operation for every page.
     *
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @return boolean
     */
    private function collects_pages(array $assoc_args)
    {
        return MeprCliGenerator::is_list($this->definition) && $this->bool_flag($assoc_args, 'all');
    }

    /**
     * Builds the `invalid_input` error for a parameter the command line gave in a form it cannot read.
     *
     * The error has the shape of a runner validation failure, with the reason keyed by the input pointer.
     *
     * @param  array<string, mixed> $spec   The parameter spec.
     * @param  string               $reason Why the value cannot be read.
     * @return MeprApiException
     */
    private function invalid_input(array $spec, $reason)
    {
        $pointer = '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $spec['name']);

        return new MeprApiException(
            MeprApiException::INVALID_INPUT,
            'Invalid input.',
            ['fields' => [$pointer => $reason]]
        );
    }

    /**
     * Converts a boolean flag value, or typed boolean text, to a boolean.
     *
     * `--flag` is true, `--flag=false` is false and text takes the spellings parse_boolean() reads. Anything
     * else is returned as given so validation reports it.
     *
     * @param  mixed $value The raw value.
     * @return mixed
     */
    private function to_boolean($value)
    {
        $parsed = $this->parse_boolean($value);

        return null === $parsed ? $value : $parsed;
    }

    /**
     * Asks for confirmation before a destructive operation.
     *
     * Stops with an error when the answer cannot be read because input is closed, so a script without
     * `--yes` fails instead of passing silently. Any answer other than y or yes declines.
     *
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @return boolean Whether the operation may run.
     */
    protected function confirm_destructive(array $assoc_args)
    {
        if ($this->is_yes($assoc_args)) {
            return true;
        }

        $message = $this->definition['meta']['cli']['confirm_message'] ?? '';

        if (!is_string($message) || '' === $message) {
            $message = sprintf('This runs "%s" and cannot be undone. Continue?', $this->definition['name']);
        }

        $format = $this->flag($assoc_args, 'format', 'table');

        /*
         * A script that asks for JSON and has no terminal reads standard error as one error object, so the
         * prompt is left out there.
         */
        if ('json' !== $format || $this->is_interactive()) {
            $this->write_prompt($message . ' [y/n] ');
        }

        $stream = $this->input_stream();
        $answer = is_resource($stream) ? fgets($stream) : false;

        if (false === $answer) {
            $this->stop(
                'confirmation_required',
                'Confirmation is required and input is closed. Pass --yes to continue.',
                $format
            );
            return false;
        }

        if (!in_array(strtolower(trim($answer)), ['y', 'yes'], true)) {
            $this->stop('aborted', 'Aborted.', $format);
            return false;
        }

        return true;
    }

    /**
     * Runs the operation, paging through every result when asked to or when the operation resyncs.
     *
     * @param  array<string, mixed> $input      The operation input.
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @param  boolean              $dry_run    Whether this is a dry run.
     * @return array<string, mixed> The runner result.
     */
    protected function execute(array $input, array $assoc_args, $dry_run)
    {
        if ($this->collects_pages($assoc_args)) {
            return $this->collect_pages($input, $dry_run);
        }

        if (MeprCliGenerator::is_paged($this->definition) && !$dry_run) {
            return $this->resync_pages($input);
        }

        return $this->call($input, $dry_run);
    }

    /**
     * Calls the operation once through the runner.
     *
     * @param  array<string, mixed> $input   The operation input.
     * @param  boolean              $dry_run Whether this is a dry run.
     * @return array<string, mixed> The runner result.
     */
    protected function call(array $input, $dry_run)
    {
        $context = array_merge(
            $this->acting_user(),
            [
                'surface'  => 'cli',
                'dry_run'  => (bool) $dry_run,
                'progress' => [$this, 'report_progress'],
            ]
        );

        $result = MeprApiRunner::run((string) $this->definition['name'], $input, $context);

        if (empty($result['ok'])) {
            $result['error'] = $this->operation_error((array) $result['error'], $context);
        }

        return $result;
    }

    /**
     * Fetches every page of a list operation and merges the items.
     *
     * Only inputs the schema declares are sent, with the page size from with_page_size(). Without a `page`
     * input the operation cannot page, so it runs once, and a warning says so when the total it reports is
     * more than the items it returned. Paging starts at the first page, see first_page(). List operations
     * only read, so a failing page leaves nothing half written and its error is reported as it is.
     *
     * Paging stops with an `internal_error` when the list has not ended after MAX_PAGES pages. Pages with
     * equal items are valid, since rows need not be unique. A list that ends with fewer items than its
     * total, or with more, gets a warning.
     *
     * @param  array<string, mixed> $input   The operation input.
     * @param  boolean              $dry_run Whether this is a dry run.
     * @return array<string, mixed> The runner result with all items on one page.
     */
    private function collect_pages(array $input, $dry_run)
    {
        $properties = (array) ($this->definition['input_schema']['properties'] ?? []);
        $input      = $this->with_page_size($input);

        if (!isset($properties['page'])) {
            $result = $this->call($input, $dry_run);

            $this->warn_unpaged($result);

            return $result;
        }

        $first   = $this->first_page((array) $properties['page']);
        $page    = $first;
        $items   = [];
        $fetched = 0;

        do {
            $input['page'] = $page;
            $result        = $this->call($input, $dry_run);

            if (empty($result['ok'])) {
                return $result;
            }

            ++$fetched;
            $data  = (array) $result['data'];
            $batch = (array) ($data['items'] ?? []);
            $total = (int) ($data['total'] ?? 0);

            foreach ($batch as $item) {
                $items[] = $item;
            }

            $more = $batch && count($items) < $total;
            ++$page;

            if ($more && $fetched >= self::MAX_PAGES) {
                return $this->internal_failure(sprintf(
                    'Stopped after %d pages, the most --all fetches, with %d of %d items.',
                    $fetched,
                    count($items),
                    $total
                ));
            }
        } while ($more);

        if (count($items) < $total) {
            $this->warn(sprintf('Only %d of %d items were returned: a page came back empty.', count($items), $total));
        } elseif ($total > 0 && count($items) > $total) {
            $this->warn(sprintf('%d items for a total of %d: the list may ignore its page.', count($items), $total));
        }

        $result['data']['items']    = $items;
        $result['data']['page']     = $first;
        $result['data']['per_page'] = count($items);

        return $result;
    }

    /**
     * Builds a failed runner result for an `internal_error` the command itself found.
     *
     * @param  string               $message The error message.
     * @param  array<string, mixed> $details The error details.
     * @return array<string, mixed>
     */
    private function internal_failure($message, array $details = [])
    {
        return [
            'ok'    => false,
            'error' => [
                'type'    => MeprApiException::INTERNAL_ERROR,
                'message' => $message,
                'details' => $details,
            ],
        ];
    }

    /**
     * Adds the page size for fetching every item: the one the caller gave, otherwise the one
     * MeprCliGenerator::largest_page_size() finds, otherwise none, leaving it to the runner and the
     * declared default.
     *
     * @param  array<string, mixed> $input The operation input.
     * @return array<string, mixed> The input with its page size.
     */
    private function with_page_size(array $input)
    {
        if (array_key_exists('per_page', $input)) {
            return $input;
        }

        $per_page = MeprCliGenerator::largest_page_size($this->definition);

        if (null !== $per_page) {
            $input['per_page'] = $per_page;
        }

        return $input;
    }

    /**
     * Warns when a list without a `page` input returned fewer items than the total it reports, since the
     * rest cannot be fetched.
     *
     * @param  array<string, mixed> $result The runner result.
     * @return void
     */
    private function warn_unpaged(array $result)
    {
        if (empty($result['ok']) || !is_array($result['data'] ?? null)) {
            return;
        }

        $items = $result['data']['items'] ?? null;
        $total = $result['data']['total'] ?? null;

        if (!is_array($items) || !is_numeric($total) || (int) $total <= count($items)) {
            return;
        }

        $this->warn(
            sprintf(
                'Only %d of %d items were returned: this list has no page input.',
                count($items),
                (int) $total
            )
        );
    }

    /**
     * Gets the number of the first page of a list: the declared integer default, otherwise the declared
     * integer minimum, otherwise 1.
     *
     * @param  array<string, mixed> $schema The schema of the `page` input.
     * @return integer
     */
    private function first_page(array $schema)
    {
        foreach (['default', 'minimum'] as $keyword) {
            if (isset($schema[$keyword]) && is_int($schema[$keyword])) {
                return $schema[$keyword];
            }
        }

        return 1;
    }

    /**
     * Runs a resync page by page until the operation reports no next offset.
     *
     * Progress is reported by the operation itself through the context. The first page gets the input as
     * given, so the runner applies the declared offset default; later pages start at the reported next
     * offset. Stops at the first page that fails, and at a next offset that is negative or does not advance
     * past the offset of its page. Once a page has completed, the failure says how far the resync got, see
     * stopped_part_way(), and offers to resume at the failing page only when it wrote nothing, see
     * wrote_nothing().
     *
     * @param  array<string, mixed> $input The operation input.
     * @return array<string, mixed> The last page's result, with `processed` summed over every page when a
     *                              page reported it or the output schema declares it.
     */
    private function resync_pages(array $input)
    {
        $schema    = (array) ($this->definition['input_schema']['properties']['offset'] ?? []);
        $offset    = $input['offset'] ?? ($schema['default'] ?? null);
        $pages     = 0;
        $processed = 0;
        $reported  = false;

        do {
            $result = $this->call($input, false);

            if (empty($result['ok'])) {
                if (0 === $pages) {
                    return $result;
                }

                $failed = (int) $offset;
                $resume = $this->wrote_nothing($result) ? $failed : null;

                return $this->stopped_part_way($result, $pages, $processed, $failed, $resume);
            }

            $data       = (array) $result['data'];
            $reported   = $reported || array_key_exists('processed', $data);
            $processed += (int) ($data['processed'] ?? 0);
            $next       = isset($data['next_offset']) ? (int) $data['next_offset'] : null;
            ++$pages;

            // Without a given or default offset the first page starts wherever the operation does.
            if (null !== $next && ($next < 0 || (null !== $offset && $next <= (int) $offset))) {
                return $this->stopped_part_way(
                    $this->unusable_next_offset($next, $offset),
                    $pages,
                    $processed,
                    null,
                    null
                );
            }

            $offset          = $next;
            $input['offset'] = $next;
        } while (null !== $next);

        if ($reported || $this->declares_output('processed')) {
            $result['data']['processed'] = $processed;
        }

        $result['data']['next_offset'] = null;

        return $result;
    }

    /**
     * Whether the output schema declares a property.
     *
     * @param  string $name The property name.
     * @return boolean
     */
    private function declares_output($name)
    {
        return isset($this->definition['output_schema']['properties'][$name]);
    }

    /**
     * Builds the failure for a next offset a resync cannot continue from.
     *
     * The pages before it completed, so a write reports its changes as committed.
     *
     * @param  integer    $next   The reported next offset.
     * @param  mixed|null $offset The offset of the page that reported it, null when the first page had none.
     * @return array<string, mixed>
     */
    private function unusable_next_offset($next, $offset)
    {
        $page    = null === $offset ? 'the first page' : sprintf('the page at offset %d', (int) $offset);
        $message = 'The operation returned next_offset %d for %s, which does not advance.';

        return $this->internal_failure(
            sprintf($message, $next, $page),
            MeprCliGenerator::is_readonly($this->definition) ? [] : ['committed' => true]
        );
    }

    /**
     * Tells whether a failed page is known to have written nothing, so running it again repeats no change.
     *
     * A readonly operation never writes. A write proves it only with `committed` false in the error details;
     * true, null (unknown) or a missing flag may mean the page wrote part of its changes.
     *
     * @param  array<string, mixed> $result The failed runner result.
     * @return boolean
     */
    private function wrote_nothing(array $result)
    {
        if (MeprCliGenerator::is_readonly($this->definition)) {
            return true;
        }

        return false === ($result['error']['details']['committed'] ?? null);
    }

    /**
     * Adds to the failure of a resync how far it got, next to the error details of the page.
     *
     * `completed` holds the pages that completed, the records they processed, the offset of the page that
     * failed (null when the operation returned a next offset it cannot continue from) and the offset to run
     * again from (null when no offset is safe, because the failing page may have written changes or the
     * operation gave no usable offset).
     *
     * @param  array<string, mixed> $result        The failed runner result.
     * @param  integer              $pages         The pages that completed.
     * @param  integer              $processed     The records they processed.
     * @param  integer|null         $failed_offset The offset of the failing page.
     * @param  integer|null         $resume_offset The offset to run again from.
     * @return array<string, mixed>
     */
    private function stopped_part_way(array $result, $pages, $processed, $failed_offset, $resume_offset)
    {
        $result['error']['completed'] = [
            'pages'         => $pages,
            'processed'     => $processed,
            'failed_offset' => $failed_offset,
            'resume_offset' => $resume_offset,
        ];

        return $result;
    }

    /**
     * Reports progress of a long operation.
     *
     * With a known total it drives a progress bar, otherwise it logs a line. Does nothing when the output is
     * not meant for a person.
     *
     * @param  string  $message The activity.
     * @param  integer $done    The units done.
     * @param  integer $total   The units in all, 0 when unknown.
     * @return void
     */
    public function report_progress($message, $done, $total)
    {
        if (!$this->show_progress) {
            return;
        }

        $message = (string) $message;
        $done    = (int) $done;
        $total   = (int) $total;

        if ($total <= 0) {
            $this->log(sprintf('%s: %d', $message, $done));
            return;
        }

        if (null === $this->bar || $this->bar_message !== $message) {
            $this->finish_progress();
            $this->bar         = $this->make_progress_bar($message, $total);
            $this->bar_message = $message;
            $this->bar_done    = 0;
        }

        if ($done > $this->bar_done) {
            $this->bar->tick($done - $this->bar_done);
            $this->bar_done = $done;
        }

        if ($done >= $total) {
            $this->finish_progress();
        }
    }

    /**
     * Finishes the active progress bar.
     *
     * @return void
     */
    private function finish_progress()
    {
        if (null !== $this->bar) {
            $this->bar->finish();
        }

        $this->bar         = null;
        $this->bar_message = '';
        $this->bar_done    = 0;
    }

    /**
     * Creates a progress bar.
     *
     * @param  string  $message The label.
     * @param  integer $total   The units in all.
     * @return object An object with `tick( $increment )` and `finish()`.
     */
    protected function make_progress_bar($message, $total)
    {
        return WP_CLI\Utils\make_progress_bar($message, $total);
    }

    /**
     * Stops the command before it runs, as a JSON error object on standard error with `--format=json` and
     * as the plain message otherwise.
     *
     * @param  string $type    The error type.
     * @param  string $message The message.
     * @param  mixed  $format  The output format.
     * @return void
     */
    private function stop($type, $message, $format)
    {
        if ('json' === $format) {
            $this->fail(
                [
                    'type'    => $type,
                    'message' => $message,
                ],
                $format
            );
            return;
        }

        $this->error($message);
    }

    /**
     * Reports a failed operation and halts with exit code 1.
     *
     * Prints `Error: <type>: <message>`, then a line per invalid field and a line on how far a resync got.
     * With `--format=json` the error object goes to standard error instead, with `details` always an object.
     *
     * @param  array<string, mixed> $error  The runner error entry.
     * @param  string               $format The output format.
     * @return void
     */
    protected function fail(array $error, $format)
    {
        $error = array_merge(
            [
                'type'    => 'internal_error',
                'message' => '',
                'details' => [],
            ],
            $error
        );

        if ('json' === $format) {
            $error['details'] = (object) (array) $error['details'];

            $this->error_line((string) wp_json_encode($error));
            $this->halt(1);
            return;
        }

        $lines = [sprintf('%s: %s', $error['type'], $error['message'])];

        foreach ((array) ($error['details']['fields'] ?? []) as $pointer => $text) {
            $lines[] = sprintf('  %s: %s', $pointer, $text);
        }

        if (isset($error['completed']) && is_array($error['completed'])) {
            $lines[] = $this->completed_text($error['completed']);
        }

        $this->error(implode("\n", $lines));
    }

    /**
     * Describes how far a resync got before it stopped, see stopped_part_way().
     *
     * @param  array<string, mixed> $completed The `completed` entry of the error.
     * @return string
     */
    private function completed_text(array $completed)
    {
        $pages  = (int) ($completed['pages'] ?? 0);
        $failed = $completed['failed_offset'] ?? null;
        $resume = $completed['resume_offset'] ?? null;
        $spec   = $this->spec_named('offset');
        $text   = sprintf(
            'Completed %d %s (%d processed)',
            $pages,
            1 === $pages ? 'page' : 'pages',
            (int) ($completed['processed'] ?? 0)
        );

        $text .= null === $failed ? '.' : sprintf(' before the page at offset %d failed.', (int) $failed);

        if (null === $resume || null === $spec) {
            return MeprCliGenerator::is_readonly($this->definition)
                ? $text
                : $text . ' Check what was written before running it again.';
        }

        if (MeprCliGenerator::KIND_POSITIONAL === $spec['kind']) {
            return $text . sprintf(' Resume with %d as %s.', (int) $resume, $this->parameter_label($spec));
        }

        return $text . sprintf(' Resume with %s=%d.', $this->parameter_label($spec), (int) $resume);
    }

    /**
     * Prints a successful result.
     *
     * The invocation decides whether it is a preview: a real run whose data carries a `dry_run` key, which
     * an open output schema allows, still prints the written record.
     *
     * @param  array<string, mixed> $data       The result data.
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @param  string               $format     The output format.
     * @param  boolean              $dry_run    Whether the operation ran as a dry run.
     * @return void
     */
    protected function render_result(array $data, array $assoc_args, $format, $dry_run)
    {
        if ($dry_run) {
            $this->render_dry_run($data, $assoc_args, $format);
            return;
        }

        $plain = in_array($format, ['json', 'yaml'], true);

        if (MeprApiSchema::is_list_result($data, $this->definition)) {
            $rows = [];
            foreach ($data['items'] as $item) {
                $record = (is_array($item) || is_object($item)) ? (array) $item : ['value' => $item];
                $rows[] = $this->row($record, $plain);
            }
            $this->render_items($rows, $assoc_args, $this->default_fields($rows, true, $plain));
            return;
        }

        $assoc_args['format'] = $format;
        $record               = $this->row($data, $plain);
        $fields               = $this->default_fields([$record], false, $plain);

        if (MeprCliGenerator::is_readonly($this->definition)) {
            $this->render_item($record, $assoc_args, $fields);
            return;
        }

        $this->render_written($record, $assoc_args, $fields);
    }

    /**
     * Prints a dry run.
     *
     * --porcelain prints nothing, since nothing was written and there is no id. json and yaml print the
     * whole preview. table prints a notice, the changes it would make and its checks; csv prints only the
     * changes.
     *
     * @param  array<string, mixed> $data       The dry run data.
     * @param  array<string, mixed> $assoc_args The associative arguments.
     * @param  string               $format     The output format.
     * @return void
     */
    private function render_dry_run(array $data, array $assoc_args, $format)
    {
        if ($this->is_porcelain($assoc_args)) {
            return;
        }

        if ('json' === $format) {
            $this->line((string) wp_json_encode($data, JSON_PRETTY_PRINT));
            return;
        }

        if ('yaml' === $format) {
            $this->print_value($data, 'yaml');
            return;
        }

        $changes = [];
        foreach ((array) ($data['would_change'] ?? []) as $change) {
            $change    = (array) $change;
            $changes[] = [
                'field' => $this->stringify($change['field'] ?? ''),
                'old'   => $this->stringify($change['old'] ?? null),
                'new'   => $this->stringify($change['new'] ?? null),
            ];
        }

        if ('table' === $format) {
            $this->log('Dry run: nothing was saved.');
        }

        unset($assoc_args['field'], $assoc_args['fields']);
        $assoc_args['format'] = $format;
        $this->render_items($changes, $assoc_args, ['field', 'old', 'new']);

        if ('table' === $format && !empty($data['checks'])) {
            $checks = [];
            foreach ((array) $data['checks'] as $check) {
                $check    = (array) $check;
                $checks[] = [
                    'check'  => $this->stringify($check['name'] ?? ''),
                    'passed' => $this->stringify(!empty($check['passed'])),
                ];
            }
            $this->render_items($checks, ['format' => 'table'], ['check', 'passed']);
        }
    }

    /**
     * Prepares a record for output.
     *
     * Formats other than json and yaml cannot show nested values, so those become JSON text.
     *
     * @param  array<string, mixed> $record The record.
     * @param  boolean              $plain  Whether the format keeps nested values.
     * @return array<string, mixed>
     */
    private function row(array $record, $plain)
    {
        if ($plain) {
            return $record;
        }

        return array_map([$this, 'stringify'], $record);
    }

    /**
     * Gets the fields the output schema declares for a row, so one a row omits is still a valid field.
     *
     * @return array<int, string>
     */
    protected function declared_fields()
    {
        $properties = (array) ($this->definition['output_schema']['properties'] ?? []);

        if (MeprCliGenerator::is_list($this->definition)) {
            $properties = (array) ($properties['items']['items']['properties'] ?? []);
        }

        return array_map('strval', array_keys($properties));
    }

    /**
     * Gets the columns to show when `--fields` is absent.
     *
     * The json and yaml formats keep nested values, so they show every key of the rows. Other formats use
     * `meta.cli.default_fields`, then the output properties with no array or object type, then the keys of the rows.
     *
     * @param  array<int, array<string, mixed>> $rows  The rows to print.
     * @param  boolean                          $list  Whether the rows are list items.
     * @param  boolean                          $plain Whether the format keeps nested values.
     * @return array<int, string>
     */
    private function default_fields(array $rows, $list, $plain)
    {
        $keys = $this->row_keys($rows);

        if ($plain && $keys) {
            return $keys;
        }

        $configured = $this->definition['meta']['cli']['default_fields'] ?? null;

        if (is_array($configured) && $configured) {
            return array_values(array_map('strval', $configured));
        }

        $properties = (array) ($this->definition['output_schema']['properties'] ?? []);

        if ($list) {
            $properties = (array) ($properties['items']['items']['properties'] ?? []);
        }

        $fields = [];
        foreach ($properties as $name => $property) {
            $types = MeprCliGenerator::types_of(is_array($property) ? $property : []);

            if (MeprCliGenerator::scalar_types($types) === $types) {
                $fields[] = (string) $name;
            }
        }

        return $fields ? $fields : $keys;
    }

    /**
     * Gets the union of the keys of the rows, in the order they first appear.
     *
     * @param  array<int, array<string, mixed>> $rows The rows.
     * @return array<int, string>
     */
    private function row_keys(array $rows)
    {
        $keys = [];
        foreach ($rows as $row) {
            foreach (array_keys((array) $row) as $key) {
                $keys[(string) $key] = true;
            }
        }

        return array_map('strval', array_keys($keys));
    }

    /**
     * Gets the stream answers are read from.
     *
     * @return resource|null Standard input, or null when there is none.
     */
    protected function input_stream()
    {
        return defined('STDIN') ? STDIN : null;
    }

    /**
     * Writes a prompt to standard error, so machine output on standard output stays clean.
     *
     * @param  string $text The prompt.
     * @return void
     */
    protected function write_prompt($text)
    {
        $this->write_stderr($text);
    }

    /**
     * Whether standard input is a terminal.
     *
     * @return boolean
     */
    protected function is_interactive()
    {
        return defined('STDIN') && stream_isatty(STDIN);
    }

    /**
     * Reads a value from the terminal without echoing it.
     *
     * Fails closed: when the terminal state cannot be saved or echo cannot be turned off, nothing is read
     * and a warning says so, leaving the input missing for the runner to report. The terminal is restored
     * however reading ends.
     *
     * @param  string $label How the input is written on the command line, such as `--password`.
     * @return string|null The typed value, or null when none was read.
     */
    protected function prompt_sensitive($label)
    {
        $state    = $this->save_echo_state();
        $prompted = false;
        $line     = false;

        try {
            if (null === $state || !$this->disable_echo()) {
                $this->warn(sprintf('Hidden input is unavailable, so %s was not prompted for.', $label));
                return null;
            }

            $this->write_prompt(sprintf('%s: ', $label));
            $prompted = true;

            $stream = $this->input_stream();
            $line   = is_resource($stream) ? fgets($stream) : false;
        } finally {
            $this->restore_echo($state);

            if ($prompted) {
                $this->write_prompt("\n");
            }
        }

        return false === $line ? null : rtrim($line, "\r\n");
    }

    /**
     * Saves the terminal settings so they can be restored after a hidden prompt.
     *
     * @return string|null The settings as `stty -g` prints them, or null when they cannot be read.
     */
    protected function save_echo_state()
    {
        $state = $this->stty('-g');

        return null === $state || '' === trim($state) ? null : trim($state);
    }

    /**
     * Turns off terminal echo.
     *
     * @return boolean Whether echo was turned off.
     */
    protected function disable_echo()
    {
        return null !== $this->stty('-echo');
    }

    /**
     * Restores the terminal settings saved before a hidden prompt.
     *
     * Without saved settings echo is turned back on, so the terminal is never left silent.
     *
     * @param  string|null $state The saved settings, or null when none were saved.
     * @return void
     */
    protected function restore_echo($state)
    {
        $this->stty(null === $state ? 'echo' : escapeshellarg($state));
    }

    /**
     * Runs `stty` against the terminal on standard input.
     *
     * @param  string $arguments The arguments, already escaped for the shell.
     * @return string|null The output, or null when `stty` cannot run or fails.
     */
    private function stty($arguments)
    {
        if (!function_exists('exec')) {
            return null;
        }

        $output = [];
        $code   = 1;

        exec('stty ' . $arguments . ' 2>/dev/null', $output, $code); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- hides the typed secret and restores the terminal.

        return 0 === $code ? implode("\n", $output) : null;
    }
}
