<?php

defined('ABSPATH') || exit;

/**
 * Answers a request for a static file that a web server rewrite sent to the
 * plugin's lock.php.
 *
 * A handler hooked to mepr_answer_routed_file_request answers the request
 * and exits. With no handler attached, the file is served from here, byte
 * ranges included, so a rewrite left in place still gets visitors their
 * files. A handler that returns without answering gets a 403 instead, so a
 * guard that fails never opens a file. A path the web server and PHP could
 * read as different files is refused before any handler sees it.
 *
 * Its serving path depends on WordPress alone, so lock.php can load it while
 * the plugin is inactive, even beside another copy of the plugin that is
 * active.
 */
class MeprRoutedFile
{
    /**
     * The action a handler answers routed requests on.
     */
    private const ANSWER_HOOK = 'mepr_answer_routed_file_request';

    /**
     * The bytes streamed per read.
     */
    private const CHUNK_SIZE = 8192;

    /**
     * The file types a rewrite sends here unless a site's filter changes them.
     */
    private const DEFAULT_FILE_TYPES = [
        'zip',
        'gz',
        'tar',
        'rar',
        'doc',
        'docx',
        'xls',
        'xlsx',
        'xlsm',
        'pdf',
        'mp4',
        'm4v',
        'mp3',
        'ts',
        'key',
        'm3u8',
    ];

    /**
     * Answers the current request, then exits.
     *
     * @return void
     */
    public static function handle_request(): void
    {
        $request_uri = (string) wp_unslash($_SERVER['REQUEST_URI'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalize_path() validates it.
        $status      = self::answer($request_uri);

        if ($status !== 200) {
            status_header($status);
            exit;
        }

        // Nothing answers routed requests, so the rewrite that sent this one is out of date.
        // Only an active copy of the plugin loads the class; with none active, the file is left alone.
        if (class_exists('MeprHtaccess')) {
            MeprHtaccess::rewrite();
        }

        self::serve(self::resolve_file((string) self::normalize_path($request_uri)));
    }

    /**
     * Lets a handler answer a routed request, and decides what happens when
     * none does.
     *
     * A handler that answers exits, so this returns only when none did.
     *
     * @param string $request_uri The raw REQUEST_URI.
     *
     * @return integer 404 for a path that cannot be served, 403 when a handler is attached but did not answer, or 200 to serve the file from here.
     */
    public static function answer(string $request_uri): int
    {
        if (self::is_unsafe_path($request_uri)) {
            return 404;
        }

        $path = self::normalize_path($request_uri);

        if ($path === null) {
            return 404;
        }

        $query = (string) wp_parse_url($request_uri, PHP_URL_QUERY);

        do_action(self::ANSWER_HOOK, $path, $query, $request_uri);

        return self::has_handler() ? 403 : 200;
    }

    /**
     * Checks whether a handler is attached to answer routed requests.
     *
     * @return boolean
     */
    public static function has_handler(): bool
    {
        return has_action(self::ANSWER_HOOK) !== false;
    }

    /**
     * Gets the URL path of the entry point a rewrite sends requests to.
     *
     * @return string
     */
    public static function entry_url_path(): string
    {
        return (string) wp_parse_url(MEPR_URL . '/lock.php', PHP_URL_PATH);
    }

    /**
     * Gets the file types a rewrite sends to the entry point, which are also
     * the only types ever served from here.
     *
     * @param string $rules The rules WordPress is writing, passed to the filter.
     *
     * @return string[] Lowercase extensions.
     */
    public static function file_types(string $rules = ''): array
    {
        $types = apply_filters('mepr_rewrite_rules_protect_types', self::DEFAULT_FILE_TYPES, $rules);

        return array_map('strtolower', (array) $types);
    }

    /**
     * Checks whether a request URI's path could mean one file to the web
     * server and another here.
     *
     * A path naming lock.php is the entry point itself, or a path after it
     * that the server ran it for. An encoded slash or backslash is a byte a
     * server may keep while normalize_path() decodes it. Either way the
     * request is not for a file the server meant to serve.
     *
     * @param string $request_uri The raw REQUEST_URI.
     *
     * @return boolean
     */
    public static function is_unsafe_path(string $request_uri): bool
    {
        $path = self::raw_path($request_uri);

        if (preg_match('/%(2f|5c)/i', $path)) {
            return true;
        }

        foreach (explode('/', rawurldecode($path)) as $segment) {
            if (strcasecmp($segment, 'lock.php') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turns a raw request URI into the path the web server will serve.
     *
     * Drops the query string, decodes percent-escapes once, merges repeated
     * slashes and resolves "." and ".." segments, the way Apache does before
     * it maps a URL onto the disk.
     *
     * @param string $request_uri The raw REQUEST_URI.
     *
     * @return string|null The clean path starting with "/", or null if it climbs above the root or holds bad bytes.
     */
    public static function normalize_path(string $request_uri): ?string
    {
        $path = rawurldecode(self::raw_path($request_uri));

        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1f\x7f\\\\]/', $path)) {
            return null;
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if (array_pop($segments) === null) {
                    return null;
                }
                continue;
            }

            $segments[] = $segment;
        }

        $clean = '/' . implode('/', $segments);

        // Keep a trailing slash so directory requests stay directory requests.
        if ($segments && substr($path, -1) === '/') {
            $clean .= '/';
        }

        return $clean;
    }

    /**
     * Gets the path of a request URI as it was sent: without the scheme,
     * host, query string or fragment, and not yet decoded.
     *
     * @param string $request_uri The raw REQUEST_URI.
     *
     * @return string
     */
    private static function raw_path(string $request_uri): string
    {
        $path = (string) preg_replace('~^https?://[^/?#]*~i', '', $request_uri);

        return substr($path, 0, strcspn($path, '?#'));
    }

    /**
     * Maps a clean URL path onto the disk.
     *
     * The routed path is the one the web server was about to serve, so it
     * maps the same way the server maps it: under the document root, or,
     * where the document root does not hold it (an aliased install or a
     * misreported document root), under the WordPress root for URLs below
     * site_url(). The clean path has no ".." segments, so it cannot climb
     * out of either.
     *
     * @param string $path The clean path.
     *
     * @return string|null The file or directory, or null if it doesn't exist.
     */
    public static function resolve_file(string $path): ?string
    {
        $doc_root = untrailingslashit((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- set by the web server, not the visitor.
        if ($doc_root !== '' && file_exists($doc_root . $path)) {
            return $doc_root . $path;
        }

        $site_path = rtrim((string) wp_parse_url(site_url(), PHP_URL_PATH), '/');
        if ($site_path !== '' && strpos($path, $site_path . '/') !== 0) {
            return null;
        }

        $file = ABSPATH . ltrim(substr($path, strlen($site_path)), '/');

        return file_exists($file) ? $file : null;
    }

    /**
     * Checks whether a file may be served from here: a readable regular file
     * of a routed type. The routed types come from the
     * mepr_rewrite_rules_protect_types filter, so a type a site adds there is
     * served from here too.
     *
     * @param string|null $file The file on disk.
     *
     * @return boolean
     */
    public static function is_servable(?string $file): bool
    {
        if ($file === null || !is_file($file) || !is_readable($file)) {
            return false;
        }

        return in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::file_types(), true);
    }

    /**
     * Reads the byte range a Range header asks for.
     *
     * Only a single range is honored. A header with several ranges, another
     * unit or a malformed range gets the whole file, as HTTP allows.
     *
     * @param string  $header The Range header.
     * @param integer $size   The file's size in bytes.
     *
     * @return array|null The first and last byte, an empty array when the range lies wholly past the end, or null to send the whole file.
     */
    public static function parse_range(string $header, int $size): ?array
    {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/i', trim($header), $matches) || $matches[1] . $matches[2] === '') {
            return null;
        }

        // A suffix range: the last N bytes.
        if ($matches[1] === '') {
            $length = (int) $matches[2];

            return ($length === 0 || $size === 0) ? [] : [max(0, $size - $length), $size - 1];
        }

        $start = (int) $matches[1];

        if ($matches[2] !== '' && (int) $matches[2] < $start) {
            return null;
        }

        if ($start >= $size) {
            return [];
        }

        return [$start, $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1)];
    }

    /**
     * Decides the byte range to send for a request's Range and If-Range headers.
     *
     * The file is sent without an ETag or Last-Modified, so an If-Range
     * condition came from another response and cannot be confirmed; such a
     * request gets the whole file, as HTTP requires.
     *
     * @param string  $range    The Range header.
     * @param string  $if_range The If-Range header.
     * @param integer $size     The file's size in bytes.
     *
     * @return array|null As parse_range() returns it.
     */
    public static function range_to_send(string $range, string $if_range, int $size): ?array
    {
        return $if_range === '' ? self::parse_range($range, $size) : null;
    }

    /**
     * Streams a file, or the byte range the request asks for, then exits.
     *
     * Anything other than a servable file gets a 404.
     *
     * @param string|null $file The file on disk.
     *
     * @return void
     */
    public static function serve(?string $file): void
    {
        if (!self::is_servable($file)) {
            status_header(404);
            exit;
        }

        $size  = (int) filesize($file);
        $range = self::range_to_send(
            sanitize_text_field(wp_unslash($_SERVER['HTTP_RANGE'] ?? '')),
            sanitize_text_field(wp_unslash($_SERVER['HTTP_IF_RANGE'] ?? '')),
            $size
        );
        $type  = wp_check_filetype($file)['type'];

        // Stream straight out instead of holding the whole file in an output buffer.
        while (ob_get_level() > 0) {
            $flags = ob_get_status()['flags'];

            // A buffer that cannot be removed stays, emptied where it allows; removing it would print a notice into it.
            if (!($flags & PHP_OUTPUT_HANDLER_REMOVABLE)) {
                if ($flags & PHP_OUTPUT_HANDLER_CLEANABLE) {
                    ob_clean();
                }

                break;
            }

            if (!ob_end_clean()) {
                break;
            }
        }

        nocache_headers();
        header('Content-Type: ' . ($type ?: 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');

        if ($range === []) {
            status_header(416);
            header("Content-Range: bytes */$size");
            exit;
        }

        if ($range === null) {
            header('Content-Length: ' . $size);
            readfile($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a file the server would have served.
            exit;
        }

        [$start, $end] = $range;

        status_header(206);
        header("Content-Range: bytes $start-$end/$size");
        header('Content-Length: ' . ($end - $start + 1));
        self::stream($file, $start, $end - $start + 1);
        exit;
    }

    /**
     * Echoes part of a file in chunks.
     *
     * @param string  $file   The file on disk.
     * @param integer $start  The first byte.
     * @param integer $length How many bytes.
     *
     * @return void
     */
    public static function stream(string $file, int $start, int $length): void
    {
        $handle = fopen($file, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams part of a file the server would have served.

        if ($handle === false) {
            return;
        }

        fseek($handle, $start);

        while ($length > 0 && !feof($handle)) {
            $chunk = fread($handle, min(self::CHUNK_SIZE, $length)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streams part of a file the server would have served.

            if ($chunk === false || $chunk === '') {
                break;
            }

            echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file bytes, not HTML.
            flush();
            $length -= strlen($chunk);
        }

        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the handle opened above.
    }
}
