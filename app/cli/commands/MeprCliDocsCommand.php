<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Renders the API operation registry as documentation input.
 */
class MeprCliDocsCommand extends MeprCliCommand
{
    /**
     * The flags every JSON export is encoded with.
     */
    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * Exports every operation on the cli surface as JSON or Markdown.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: json
     * options:
     *   - json
     *   - markdown
     * ---
     *
     * ## EXAMPLES
     *
     *     $ wp memberpress docs export > operations.json
     *
     *     $ wp memberpress docs export --format=markdown
     *
     * @param array<int, string>   $args       The positional arguments, unused.
     * @param array<string, mixed> $assoc_args The associative arguments.
     *
     * @return void
     */
    public function export($args, $assoc_args)
    {
        $document = self::build_document();

        $this->line(
            'markdown' === $this->flag($assoc_args, 'format', 'json')
                ? self::render_markdown($document)
                : (string) wp_json_encode($document, self::JSON_FLAGS)
        );
    }

    /**
     * Builds the export document from the published `cli` export of the registry.
     *
     * @return array<string, mixed> The operations, and the definitions the registry skipped with their reasons.
     */
    public static function build_document(): array
    {
        $operations = [];

        foreach (MeprApiRegistry::export('cli')['operations'] as $operation) {
            $entry = [
                'name'          => $operation['name'],
                'label'         => $operation['label'],
                'description'   => $operation['description'],
                'surfaces'      => $operation['surfaces'],
                'annotations'   => (array) ($operation['meta']['annotations'] ?? []),
                'input_schema'  => $operation['input_schema'],
                'output_schema' => $operation['output_schema'],
            ];

            if (isset($operation['cli'])) {
                $entry['cli'] = $operation['cli'];
            }

            $operations[] = $entry;
        }

        return [
            'operations' => $operations,
            'skipped'    => MeprApiRegistry::errors(),
        ];
    }

    /**
     * Renders the export document as Markdown, one section per operation.
     *
     * @param array<string, mixed> $document The export document.
     *
     * @return string
     */
    public static function render_markdown(array $document): string
    {
        $lines = ['# MemberPress operations', ''];

        foreach ($document['operations'] as $operation) {
            $annotations = array_keys(array_filter($operation['annotations']));

            $lines[] = '## ' . $operation['label'] . ' (`' . $operation['name'] . '`)';
            $lines[] = '';
            $lines[] = trim((string) $operation['description']);
            $lines[] = '';
            $lines[] = '- Surfaces: ' . implode(', ', $operation['surfaces']);
            $lines[] = '- Annotations: ' . ([] === $annotations ? 'none' : implode(', ', $annotations));
            $lines[] = '';

            if (isset($operation['cli'])) {
                array_push($lines, ...self::render_cli($operation['cli']));
            }

            $schemas = [
                'Input'  => 'input_schema',
                'Output' => 'output_schema',
            ];

            foreach ($schemas as $title => $key) {
                $lines[] = '### ' . $title;
                $lines[] = '';
                $lines[] = '```json';
                $lines[] = (string) wp_json_encode($operation[$key], self::JSON_FLAGS);
                $lines[] = '```';
                $lines[] = '';
            }
        }

        if ([] !== $document['skipped']) {
            $lines[] = '## Skipped definitions';
            $lines[] = '';

            foreach ($document['skipped'] as $name => $reason) {
                $lines[] = '- `' . $name . '`: ' . $reason;
            }
        }

        return rtrim(implode("\n", $lines));
    }

    /**
     * Renders the `cli` block of an operation as Markdown lines.
     *
     * @param array<string, mixed> $cli The command, synopsis and flags of the generated command.
     *
     * @return array<int, string>
     */
    private static function render_cli(array $cli): array
    {
        $lines = [
            '### Command',
            '',
            '`wp ' . $cli['command'] . ' ' . $cli['synopsis'] . '`',
            '',
        ];

        foreach ($cli['flags'] as $flag) {
            $options = empty($flag['options']) ? '' : ' Options: ' . implode(', ', $flag['options']) . '.';
            $text    = trim(($flag['description'] ?? '') . $options);
            $item    = [$flag];

            $lines[] = '- `' . \WP_CLI\SynopsisParser::render($item) . '`' . ('' === $text ? '' : ': ' . $text);
        }

        $lines[] = '';

        return $lines;
    }
}
