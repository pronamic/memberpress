<?php

defined('ABSPATH') || exit;

/**
 * Guards static files that Custom URI rules protect.
 *
 * How a request for a protected file type flows:
 *
 * 1. The .htaccess block from rewrite_rules() sends the request to lock.php,
 *    unless it carries a pass for that exact file.
 * 2. lock.php calls handle_request(). If a rule locks the file for this
 *    visitor, they're sent to the login or unauthorized page.
 * 3. Otherwise they get a short-lived pass and are redirected back to the
 *    file, which the web server now serves directly.
 *
 * A pass is an empty marker file at "{pass dir}/{token}/{request path}", and
 * the cookie holds {token}. The web server checks that the marker exists for
 * the path it's about to serve, so a pass opens only the file it was issued
 * for, and only for 60 seconds.
 */
class MeprFileGuard
{
    /**
     * The cookie that carries the pass token.
     */
    public const COOKIE = 'mplk';

    /**
     * The seconds a pass marker lives.
     */
    private const PASS_TTL = 60;

    /**
     * The seconds the pass cookie lives. It only has to survive one redirect.
     */
    private const COOKIE_TTL = 5;

    /**
     * Builds the .htaccess block that routes protected file types to lock.php.
     *
     * @param string $rules The rules WordPress is writing, passed to the filters.
     *
     * @return string
     */
    public static function rewrite_rules(string $rules = ''): string
    {
        // Built without creating the folder: if it can't be created, the block must still route to lock.php.
        $pass_dir  = self::htaccess_escape(self::pass_dir_path());
        $site_root = str_replace(' ', '\\ ', preg_quote(wp_normalize_path(ABSPATH))); // A regex: preg_quote() already escapes parentheses.

        $lock_path       = self::url_path(MEPR_URL . '/lock.php');
        $no_protect_dirs = MeprHooks::apply_filters(
            'mepr_rewrite_rules_no_protect_dirs',
            ['wp-admin', 'wp-includes', 'wp-content/plugins', 'wp-content/themes'],
            $rules
        );
        $protect_types   = self::protect_types($rules);

        $block  = "\n# BEGIN MemberPress Rules\n";
        $block .= "<IfModule mod_rewrite.c>\n\n";

        // Serve the file if the cookie's token has a pass for this exact path.
        $block .= 'RewriteCond %{HTTP_COOKIE} (^|;\s*)' . self::COOKIE . "=([a-f0-9]{32})\n";
        $block .= "RewriteCond {$pass_dir}/%2%{REQUEST_URI} -f\n";
        $block .= "RewriteRule ^ - [L]\n\n";

        /*
         * Otherwise send protected file types to lock.php. These test the file on
         * disk, not the URI: LiteSpeed leaves REQUEST_URI raw, so "plugins/../" or
         * "%66" would slip past a URI pattern.
         */
        $block .= "RewriteCond %{REQUEST_FILENAME} !^{$site_root}(" . implode('|', $no_protect_dirs) . ")/\n";
        $block .= 'RewriteCond %{REQUEST_FILENAME} \.(' . implode('|', $protect_types) . ")$ [NC]\n";
        $block .= "RewriteRule . {$lock_path} [L]\n\n";

        $block .= "</IfModule>\n";
        $block .= "# END MemberPress Rules\n";

        return MeprHooks::apply_filters('mepr_rewrite_rules', $block, $rules);
    }

    /**
     * Gets the file types the .htaccess block routes to lock.php.
     *
     * @param string $rules The rules WordPress is writing, passed to the filter.
     *
     * @return string[] Lowercase extensions.
     */
    public static function protect_types(string $rules = ''): array
    {
        $types = MeprHooks::apply_filters(
            'mepr_rewrite_rules_protect_types',
            ['zip', 'gz', 'tar', 'rar', 'doc', 'docx', 'xls', 'xlsx', 'xlsm', 'pdf', 'mp4', 'm4v', 'mp3', 'ts', 'key', 'm3u8'],
            $rules
        );

        return array_map('strtolower', (array) $types);
    }

    /**
     * Handles a request that the .htaccess block sent to lock.php.
     *
     * @return void
     */
    public static function handle_request(): void
    {
        $request_uri = wp_unslash($_SERVER['REQUEST_URI'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalize_path() validates it.
        $path        = self::normalize_path((string) $request_uri);

        // Unusable paths, and lock.php itself, which would redirect to itself forever.
        if ($path === null || strcasecmp(rtrim($path, '/'), self::url_path(MEPR_URL . '/lock.php')) === 0) {
            status_header(404);
            exit;
        }

        $query = (string) wp_parse_url((string) $request_uri, PHP_URL_QUERY);
        $url   = self::home_origin() . self::encode_path($path) . ($query === '' ? '' : '?' . $query);

        // Passes are host-bound cookies, so first move the visitor onto the site's own host.
        if (!self::is_home_host()) {
            MeprUtils::wp_redirect($url);
        }

        self::clean_expired_passes();

        if (self::is_locked($path, $query, (string) $request_uri)) {
            MeprUtils::wp_redirect(self::unauthorized_url($url));
        }

        $file = self::resolve_file($path);

        /*
         * A pass for this file came back here, so the server didn't honor it: its
         * .htaccess block is out of date or ignored. Serve the file from PHP so
         * the visitor isn't caught in a redirect loop, and rewrite the block.
         */
        if (self::has_pass($path)) {
            self::refresh_rewrite_rules();
            self::serve_file($file);
        }

        if ($file !== null && is_dir($file)) {
            self::serve_directory($path, $file);
        }

        // Without a pass the redirect would come straight back here, forever.
        if (self::grant_pass($path) === '') {
            status_header(500);
            exit;
        }

        MeprUtils::wp_redirect($url);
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
        $path = (string) preg_replace('#^https?://[^/]*#i', '', $request_uri);
        $path = rawurldecode((string) strtok($path, '?#'));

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
     * Checks whether any rule locks the requested file for the current visitor.
     *
     * Rules are checked against the clean path the server serves, with and
     * without the query string, and against the raw URI, so a rule written for
     * any of them still locks.
     *
     * @param string $path        The clean path.
     * @param string $query       The query string, without "?".
     * @param string $request_uri The raw REQUEST_URI.
     *
     * @return boolean
     */
    public static function is_locked(string $path, string $query, string $request_uri): bool
    {
        $uri = $path . ($query === '' ? '' : '?' . $query);

        // The bare path matters too: "?x=1" would slip past a regex rule ending in "\.pdf$".
        return MeprRule::is_uri_locked($path)
            || ($uri !== $path && MeprRule::is_uri_locked($uri))
            || ($request_uri !== $uri && MeprRule::is_uri_locked($request_uri));
    }

    /**
     * Gives the current visitor a pass for one path and sets the cookie for it.
     *
     * @param string $path The clean path.
     *
     * @return string The pass token, or an empty string if the marker couldn't be written.
     */
    public static function grant_pass(string $path): string
    {
        $pass_dir = self::pass_dir();

        // The site root is a directory, never a file pass.
        if ($pass_dir === '' || trim($path, '/') === '') {
            return '';
        }

        self::write_guard_files($pass_dir);

        $token  = self::visitor_token();
        $marker = self::marker_path($pass_dir, $token, $path);

        // Try twice: other requests can change the folders between the steps.
        for ($try = 0; $try < 2; $try++) {
            /*
             * A pass for a made-up path like "/a.pdf/x.pdf" leaves a folder where the
             * marker for "/a.pdf" goes. Nothing real can live under a file, so clear it.
             */
            if (is_dir($marker)) {
                self::remove_dir($marker);
            }

            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled below.
            if (wp_mkdir_p(dirname($marker)) && @touch($marker)) {
                break;
            }
        }

        if (!is_file($marker)) {
            MeprUtils::debug_log("Could not write file pass: {$marker}");
            return '';
        }

        if (!headers_sent()) {
            setcookie(self::COOKIE, $token, [
                'expires'  => time() + self::COOKIE_TTL,
                'path'     => '/',
                'secure'   => MeprUtils::is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        return $token;
    }

    /**
     * Checks whether the request carries a live pass for a path.
     *
     * @param string $path The clean path.
     *
     * @return boolean
     */
    public static function has_pass(string $path): bool
    {
        $token    = sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE] ?? ''));
        $pass_dir = self::pass_dir();

        return $pass_dir !== '' && preg_match('/^[a-f0-9]{32}$/', $token) && is_file(self::marker_path($pass_dir, $token, $path));
    }

    /**
     * Gets the visitor's pass token.
     *
     * It stays the same for the whole login session, so parallel downloads
     * (like video segments) all share one cookie instead of overwriting it.
     *
     * @return string 32 hex characters.
     */
    private static function visitor_token(): string
    {
        $user_id = get_current_user_id();
        $session = $user_id > 0 ? $user_id . '|' . wp_get_session_token() : 'guest';

        return md5($session . '|' . wp_salt('auth'));
    }

    /**
     * Deletes a folder of pass markers and everything in it.
     *
     * @param string $dir The folder.
     *
     * @return void
     */
    private static function remove_dir(string $dir): void
    {
        try {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($entries as $entry) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- may already be gone.
                $entry->isDir() ? @rmdir($entry->getPathname()) : wp_delete_file($entry->getPathname());
            }
        } catch (Exception $e) {
            // Another request removed it first.
            return;
        }

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- may already be gone.
        @rmdir($dir);
    }

    /**
     * Gets the marker file that stands for a pass.
     *
     * @param string $pass_dir The pass folder.
     * @param string $token    The pass token.
     * @param string $path     The clean path.
     *
     * @return string
     */
    private static function marker_path(string $pass_dir, string $token, string $path): string
    {
        return $pass_dir . '/' . $token . rtrim($path, '/');
    }

    /**
     * Deletes passes older than PASS_TTL, then folders that have been empty that long.
     *
     * Runs at most every 15 seconds, and never fails the request: other
     * requests may be granting or cleaning passes at the same time.
     *
     * @return void
     */
    public static function clean_expired_passes(): void
    {
        $pass_dir = self::pass_dir();
        $stamp    = $pass_dir . '/.last-clean';

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing stamp means "never cleaned".
        if ($pass_dir === '' || (time() - (int) @filemtime($stamp)) < 15) {
            return;
        }

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
        @touch($stamp);

        try {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($pass_dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($entries as $entry) {
                $file = $entry->getPathname();

                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- it may already be gone.
                $mtime = @filemtime($file);
                $is_guard_file = wp_normalize_path(dirname($file)) === wp_normalize_path($pass_dir) && in_array(basename($file), ['.htaccess', 'index.php', '.last-clean'], true);

                if ($is_guard_file || $mtime === false || (time() - $mtime) <= self::PASS_TTL) {
                    continue;
                }

                if ($entry->isDir()) {
                    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only removes empty folders.
                    @rmdir($file);
                } else {
                    wp_delete_file($file);
                }
            }
        } catch (Exception $e) {
            // A folder vanished mid-scan. The next cleanup picks up the rest.
            return;
        }
    }

    /**
     * Gets the folder that holds the passes, creating it if needed.
     *
     * @return string The folder, or an empty string if it can't be created.
     */
    public static function pass_dir(): string
    {
        return MeprRule::rewrite_rule_file_dir();
    }

    /**
     * Gets where the pass folder lives, without creating it.
     *
     * @return string
     */
    private static function pass_dir_path(): string
    {
        return str_replace('\\', '/', wp_upload_dir(null, false)['basedir']) . '/mepr/rules';
    }

    /**
     * Escapes the characters that would split or break an .htaccess argument.
     *
     * @param string $value A path or pattern.
     *
     * @return string
     */
    private static function htaccess_escape(string $value): string
    {
        return str_replace([' ', '(', ')'], ['\ ', '\(', '\)'], $value);
    }

    /**
     * Stops the web server from listing live pass tokens.
     *
     * @param string $pass_dir The pass folder.
     *
     * @return void
     */
    private static function write_guard_files(string $pass_dir): void
    {
        $files = [
            '.htaccess' => "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" .
                "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'index.php' => "<?php\n// Silence is golden.\n",
        ];

        foreach ($files as $name => $contents) {
            if (!file_exists("{$pass_dir}/{$name}")) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- best effort, no WP_Filesystem on the front end.
                @file_put_contents("{$pass_dir}/{$name}", $contents);
            }
        }
    }

    /**
     * Sends a directory request on to its index file.
     *
     * Only reachable when the rewrite block is filtered to route directories here.
     *
     * @param string $path The clean path of the directory.
     * @param string $dir  The directory on disk.
     *
     * @return void
     */
    private static function serve_directory(string $path, string $dir): void
    {
        foreach (['index.php', 'index.phtml'] as $index) {
            if (file_exists("{$dir}/{$index}")) {
                $index_path = rtrim($path, '/') . '/' . $index;
                if (self::grant_pass($index_path) === '') {
                    status_header(500);
                    exit;
                }

                MeprUtils::wp_redirect(self::home_origin() . self::encode_path($index_path));
            }
        }

        foreach (['index.htm', 'index.html'] as $index) {
            if (file_exists("{$dir}/{$index}")) {
                header('Content-Type: text/html');
                readfile("{$dir}/{$index}"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
                exit;
            }
        }

        status_header(404);
        exit;
    }

    /**
     * Streams a file the visitor has access to, then exits.
     *
     * @param string|null $file The file on disk.
     *
     * @return void
     */
    private static function serve_file(?string $file): void
    {
        // Only file types the rewrite block protects, never scripts or config files.
        $extension = strtolower(pathinfo((string) $file, PATHINFO_EXTENSION));
        if ($file === null || !is_file($file) || !in_array($extension, self::protect_types(), true)) {
            status_header(404);
            exit;
        }

        $type = wp_check_filetype($file)['type'];

        // Stream straight out instead of holding the whole file in an output buffer.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        nocache_headers();
        header('Content-Type: ' . ($type ? $type : 'application/octet-stream'));
        header('Content-Length: ' . filesize($file));
        readfile($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        exit;
    }

    /**
     * Rewrites .htaccess at most once an hour, so a stale MemberPress block gets replaced.
     *
     * @return void
     */
    private static function refresh_rewrite_rules(): void
    {
        if (get_transient('mepr_file_guard_rules_refreshed')) {
            return;
        }

        set_transient('mepr_file_guard_rules_refreshed', 1, HOUR_IN_SECONDS);

        // WordPress's flush_rewrite_rules() only writes .htaccess when these admin helpers are loaded.
        if (!function_exists('get_home_path')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (!function_exists('save_mod_rewrite_rules')) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
        MeprUtils::flush_rewrite_rules();
    }

    /**
     * Maps a clean URL path onto the disk.
     *
     * @param string $path The clean path.
     *
     * @return string|null The file or directory, or null if it doesn't exist.
     */
    private static function resolve_file(string $path): ?string
    {
        // The clean path has no ".." segments, so joining it to a root can't climb out of it.
        $doc_root = untrailingslashit((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- set by the web server, not the visitor.
        if ($doc_root !== '' && file_exists($doc_root . $path)) {
            return $doc_root . $path;
        }

        // Fall back to the WordPress root: URLs under site_url() map onto ABSPATH.
        $site_path = rtrim(self::url_path(site_url()), '/');
        if ($site_path !== '' && strpos($path, $site_path . '/') !== 0) {
            return null;
        }

        $file = ABSPATH . ltrim(substr($path, strlen($site_path)), '/');

        return file_exists($file) ? $file : null;
    }

    /**
     * Builds the login or unauthorized URL for a locked file.
     *
     * @param string $url The file's URL.
     *
     * @return string
     */
    private static function unauthorized_url(string $url): string
    {
        $options = MeprOptions::fetch();
        $args    = 'action=mepr_unauthorized&redirect_to=' . urlencode($url);

        if ($options->redirect_on_unauthorized) {
            $redirect = $options->unauthorized_redirect_url . MeprAppCtrl::get_param_delimiter_char($options->unauthorized_redirect_url) . $args;
        } else {
            $redirect = $options->login_page_url($args);
        }

        return MeprUtils::is_ssl() ? str_replace('http:', 'https:', $redirect) : $redirect;
    }

    /**
     * Percent-encodes each segment of a clean path, so the server decodes it back to the same path.
     *
     * @param string $path The clean path.
     *
     * @return string
     */
    private static function encode_path(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Gets the path part of a URL.
     *
     * @param string $url The URL.
     *
     * @return string
     */
    private static function url_path(string $url): string
    {
        return (string) wp_parse_url($url, PHP_URL_PATH);
    }

    /**
     * Gets the scheme, host and port of the home URL.
     *
     * @return string
     */
    private static function home_origin(): string
    {
        return (string) preg_replace('#^(https?://[^/]*).*$#', '$1', home_url());
    }

    /**
     * Checks whether the request came in on the home URL's host, which the pass cookie is bound to.
     *
     * @return boolean
     */
    private static function is_home_host(): bool
    {
        $home_host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $home_port = wp_parse_url(home_url(), PHP_URL_PORT);
        $home_host = $home_host . ($home_port ? ':' . $home_port : '');

        // HTTP_HOST carries the port whenever the URL did.
        $host = sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'] ?? ''));

        return strtolower($host) === strtolower($home_host);
    }
}
