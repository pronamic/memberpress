<?php

defined('ABSPATH') || exit;

/**
 * The plugin's section of the rules WordPress writes to .htaccess.
 *
 * Whatever adds the section adds it through WordPress's mod_rewrite_rules
 * filter, between this class's markers. Admin page loads compare the
 * section in the file with the one the filter would write now and rewrite
 * the file when they differ, so a section left behind is removed and a lost
 * one is restored. Deactivation leaves the section out.
 */
class MeprHtaccess
{
    /**
     * The name in the section's BEGIN and END marker lines.
     */
    public const MARKER = 'MemberPress Rules';

    /**
     * The transient holding a hash of the section last found current.
     */
    private const CHECKED = 'mepr_htaccess_checked';

    /**
     * The transient set for an hour after a visitor's request rewrites the file.
     */
    private const REWRITTEN = 'mepr_htaccess_rewritten';

    /**
     * Checks the file on an admin page load and rewrites it if its section is
     * not the one the plugin would write now.
     *
     * Runs only where WordPress itself manages .htaccess, and only for the
     * plugin's administrators.
     *
     * @return void
     */
    public static function reconcile_on_admin_load(): void
    {
        global $wp_rewrite;

        if (
            wp_doing_ajax()
            || wp_doing_cron()
            || is_multisite()
            || !MeprUtils::is_mepr_admin()
            || !function_exists('got_mod_rewrite')
            || !got_mod_rewrite()
        ) {
            return;
        }

        self::reconcile(get_home_path() . '.htaccess', $wp_rewrite->mod_rewrite_rules());
    }

    /**
     * Rewrites .htaccess when its section differs from the one in the rules
     * WordPress would write.
     *
     * Only WordPress's own section of the file is read, since that is all
     * WordPress rewrites. Each check is remembered for an hour, whatever it
     * found, so the file is read and rewritten at most once an hour for the
     * same rules.
     *
     * @param string $htaccess_file  The .htaccess file to compare.
     * @param string $expected_rules The rules WordPress would write between its markers.
     *
     * @return void
     */
    public static function reconcile(string $htaccess_file, string $expected_rules): void
    {
        $expected_lines = explode("\n", $expected_rules);
        $hash           = md5(implode("\n", self::section_lines($expected_lines)));

        if (get_transient(self::CHECKED) === $hash) {
            return;
        }

        set_transient(self::CHECKED, $hash, HOUR_IN_SECONDS);

        $file_lines = is_readable($htaccess_file) ? (array) file($htaccess_file, FILE_IGNORE_NEW_LINES) : [];

        if (self::needs_rewrite(self::section_lines($file_lines, 'WordPress'), $expected_lines)) {
            self::write();
        }
    }

    /**
     * Checks whether the plugin's section differs between two sets of rules.
     *
     * @param string[] $file_lines     The lines in the file.
     * @param string[] $expected_lines The lines WordPress would write.
     *
     * @return boolean
     */
    public static function needs_rewrite(array $file_lines, array $expected_lines): bool
    {
        return self::section_lines($file_lines) !== self::section_lines($expected_lines);
    }

    /**
     * Gets the trimmed, non-blank lines between a section's markers.
     *
     * @param string[] $lines  The rules, one line each.
     * @param string   $marker The name in the section's marker lines.
     *
     * @return string[]
     */
    public static function section_lines(array $lines, string $marker = self::MARKER): array
    {
        $section = [];
        $inside  = false;

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === "# BEGIN $marker") {
                $inside = true;
            } elseif ($line === "# END $marker") {
                $inside = false;
            } elseif ($inside && $line !== '') {
                $section[] = $line;
            }
        }

        return $section;
    }

    /**
     * Leaves the plugin's section out of the rules the next flush writes, and
     * forgets the last check, so the first admin page load after the plugin
     * is next active checks the file again.
     *
     * @return void
     */
    public static function leave_out_section(): void
    {
        add_filter('mod_rewrite_rules', [self::class, 'strip_section'], PHP_INT_MAX);
        delete_transient(self::CHECKED);
    }

    /**
     * Removes the plugin's section from the rules WordPress is writing.
     *
     * @param string $rules The rules.
     *
     * @return string
     */
    public static function strip_section(string $rules): string
    {
        $marker = preg_quote(self::MARKER, '/');

        return (string) preg_replace("/\\n?# BEGIN $marker\\n.*?# END $marker\\n?/s", '', $rules);
    }

    /**
     * Rewrites .htaccess through WordPress for a visitor's request, at most
     * once an hour.
     *
     * @return void
     */
    public static function rewrite(): void
    {
        if (get_transient(self::REWRITTEN)) {
            return;
        }

        set_transient(self::REWRITTEN, 1, HOUR_IN_SECONDS);

        self::write();

        // The file may have changed, so the next admin page load checks it again.
        delete_transient(self::CHECKED);
    }

    /**
     * Writes the rules WordPress would write now to .htaccess, where
     * WordPress manages the file and nothing stops it writing.
     *
     * @return void
     */
    private static function write(): void
    {
        // Plugins that keep WordPress from writing .htaccess do it through this filter.
        if (!apply_filters('flush_rewrite_rules_hard', true)) {
            return;
        }

        self::load_admin_helpers();
        save_mod_rewrite_rules();
    }

    /**
     * Loads the admin helpers WordPress needs to read and write .htaccess,
     * which only admin requests load on their own.
     *
     * @return void
     */
    private static function load_admin_helpers(): void
    {
        if (!function_exists('get_home_path')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        if (!function_exists('save_mod_rewrite_rules')) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
    }
}
