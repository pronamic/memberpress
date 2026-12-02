<?php

defined('ABSPATH') || exit;

class MeprAiRetiredAddonsBrandCtrl extends MeprBaseCtrl
{
    /**
     * Option that holds the basenames of the retired AI add-ons we deactivated.
     */
    public const DEACTIVATED_OPTION = 'mepr_ai_retired_addons_deactivated';

    /**
     * Notice key, used with the shared global dismiss handler (MeprAppCtrl::dismiss_global_notice).
     */
    public const NOTICE_KEY = 'ai_retired_addons';

    /**
     * Option the shared dismiss handler writes when the notice is dismissed.
     */
    public const DISMISSED_OPTION = 'mepr_dismiss_notice_' . self::NOTICE_KEY;

    /**
     * Loads the hooks.
     */
    public function load_hooks(): void
    {
        add_action('admin_init', [$this, 'maybe_deactivate']);
        add_action('admin_notices', [$this, 'admin_notice']);
    }

    /**
     * The retired AI add-ons, keyed by plugin basename.
     *
     * Course Generator comes first because it depends on AI Foundation.
     *
     * @return array<string, string> Plugin basename => plugin name.
     */
    public static function retired_addons(): array
    {
        return [
            'memberpress-ai-course-generator/ai-course-generator.php' => 'MemberPress AI Course Generator',
            'memberpress-ai-foundation/memberpress-ai-foundation.php' => 'MemberPress AI Foundation',
        ];
    }

    /**
     * Deactivate any retired AI add-ons that are active.
     */
    public function maybe_deactivate(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $deactivated = [];

        foreach (array_keys(self::retired_addons()) as $plugin) {
            if (is_plugin_active($plugin)) {
                deactivate_plugins($plugin, false, is_multisite() && is_plugin_active_for_network($plugin));
                $deactivated[] = $plugin;
            }
        }

        if (empty($deactivated)) {
            return;
        }

        $previous = get_option(self::DEACTIVATED_OPTION, []);
        $previous = is_array($previous) ? $previous : [];

        $deactivated = array_values(array_unique(array_merge($previous, $deactivated)));

        update_option(self::DEACTIVATED_OPTION, $deactivated, false);
        delete_option(self::DISMISSED_OPTION); // Show the notice again if one was re-activated.
    }

    /**
     * Show a dismissible notice after we've deactivated retired AI add-ons.
     */
    public function admin_notice(): void
    {
        $deactivated = get_option(self::DEACTIVATED_OPTION);

        if (empty($deactivated) || !is_array($deactivated) || !current_user_can('activate_plugins')) {
            return;
        }

        // Only nag about add-ons that are still installed.
        $installed = array_values(array_filter($deactivated, function ($plugin) {
            return is_string($plugin) && file_exists(WP_PLUGIN_DIR . '/' . $plugin);
        }));

        if (empty($installed)) {
            delete_option(self::DEACTIVATED_OPTION);
            delete_option(self::DISMISSED_OPTION);
            return;
        }

        if ($installed !== $deactivated) {
            update_option(self::DEACTIVATED_OPTION, $installed, false);
        }

        if (get_option(self::DISMISSED_OPTION)) {
            return;
        }

        $addons = self::retired_addons();
        $names  = array_map(function ($plugin) use ($addons) {
            return $addons[$plugin] ?? $plugin;
        }, $installed);

        ?>
        <div class="notice notice-warning is-dismissible mepr-global-notice-dismiss-permanently"
             data-notice="<?php echo esc_attr(self::NOTICE_KEY); ?>">
          <p>
            <?php
            printf(
                // Translators: %1$s: list of plugin names, e.g. "A and B".
                esc_html(_n(
                    '%1$s has been retired, so MemberPress has deactivated it for you.',
                    '%1$s have been retired, so MemberPress has deactivated them for you.',
                    count($names),
                    'memberpress'
                )),
                '<b>' . esc_html(wp_sprintf('%l', $names)) . '</b>'
            );
            echo ' ';
            printf(
                // Translators: %1$s: open plugins page link, %2$s: close link.
                esc_html(_n(
                    'Please delete it from your %1$sPlugins page%2$s.',
                    'Please delete them from your %1$sPlugins page%2$s.',
                    count($names),
                    'memberpress'
                )),
                '<a href="' . esc_url(admin_url('plugins.php')) . '">',
                '</a>'
            );
            ?>
          </p>
        </div>
        <?php
    }
}
