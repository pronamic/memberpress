<?php

defined('ABSPATH') || exit;

/**
 * The Membership MCP install page, shown under the main menu only while the plugin is inactive.
 *
 * The slug is the plugin's own, because the base class registers it with the update service and the
 * install button passes it to wp.updates.installPlugin. It cannot collide with the plugin's own
 * page: this one is only registered while the plugin is inactive, and that one only while it is active.
 */
class MeprMembershipMcpCtrl extends MeprFeatureAddonCtrl
{
    /**
     * The plugin's own "Requires PHP", newer than core's 7.4 floor. The update service's plugin
     * information carries no requires_php for it, so without this check an older site would
     * install the plugin and then fail to activate it.
     *
     * @var string
     */
    public const MIN_PHP = '8.0';

    /**
     * The notice key of the page's "No thanks", stored as `mepr_dismiss_notice_{key}` by
     * dismiss_auto_install(). Once set, the page never starts the install on its own.
     *
     * @var string
     */
    public const DISMISS_NOTICE = 'membership_mcp_auto_install';

    /**
     * The AJAX action, and its nonce, for "No thanks". Its own, not mepr_dismiss_global_notice: that one also
     * dismisses notices any admin who can activate plugins sees, so it cannot require install_plugins.
     *
     * @var string
     */
    public const DISMISS_ACTION = 'mepr_dismiss_mcp_auto_install';

    /**
     * Remembers that Mothership could not serve the plugin, for UNAVAILABLE_TTL seconds.
     *
     * @var string
     */
    public const UNAVAILABLE_TRANSIENT = 'mepr_membership_mcp_unavailable';

    /**
     * How long a failed download check is remembered: long enough to spare an outage, short enough that a fixed
     * license shows the button working again within minutes.
     *
     * @var integer
     */
    public const UNAVAILABLE_TTL = 120;

    /**
     * The one brand this page ships in, by its plugin name (MEPR_PLUGIN_NAME after the build). MemberPress Lite may
     * not install a plugin without a click (WordPress.org rules), and Membership MCP boots only on MemberPress.
     * core-cli does not strip this controller from the Lite build, so the page checks at runtime.
     *
     * @var string
     */
    public const BRAND = 'memberpress';

    /**
     * Whether a PHP version can run the plugin.
     *
     * @param string $version A PHP version, such as PHP_VERSION.
     *
     * @return boolean
     */
    public static function supports_php(string $version): bool
    {
        return version_compare($version, self::MIN_PHP, '>=');
    }

    /**
     * Whether a build, by its plugin name, ships this page.
     *
     * @param string $plugin_name The build's MEPR_PLUGIN_NAME.
     *
     * @return boolean
     */
    public static function ships_in(string $plugin_name): bool
    {
        return $plugin_name === self::BRAND;
    }

    /**
     * Registers nothing at all (no update-service entry, menu, scripts or notice) outside the MemberPress brand.
     */
    public function setup(): void
    {
        if (!self::ships_in($this->brand())) {
            return;
        }

        // A license just activated may be what the failed download check was missing: ask again on the next load.
        add_action($this->brand() . '_license_activated', [$this, 'forget_unavailable']);
        add_action('wp_ajax_' . self::DISMISS_ACTION, [self::class, 'dismiss_auto_install']);

        parent::setup();
    }

    /**
     * "No thanks" via AJAX. The option is site-wide and stops the page installing a plugin on its own, so only a user
     * who may install plugins sets it, and a refusal is reported as one.
     *
     * @return void
     */
    public static function dismiss_auto_install(): void
    {
        if (!check_ajax_referer(self::DISMISS_ACTION, false, false) || !current_user_can('install_plugins')) {
            wp_send_json_error(null, 403);
        }

        update_option('mepr_dismiss_notice_' . self::DISMISS_NOTICE, true);

        wp_send_json_success();
    }

    /**
     * Forgets a failed download check, so the page asks Mothership again on its next load.
     *
     * @return void
     */
    public function forget_unavailable(): void
    {
        delete_transient(self::UNAVAILABLE_TRANSIENT);
    }

    /**
     * This build's plugin name.
     *
     * @return string
     */
    protected function brand(): string
    {
        return MEPR_PLUGIN_NAME;
    }

    /**
     * Configure the add-on.
     */
    protected function configure(): void
    {
        $this->slug                = 'membership-mcp';
        $this->main_file           = 'membership-mcp/membership-mcp.php';
        $this->page_title          = __('Membership MCP', 'memberpress');
        $this->menu_title          = __('MCP', 'memberpress') . MeprUtils::new_badge();
        $this->menu_position       = 13;
        $this->view_path           = '/admin/membership-mcp/ui';
        $this->post_activation_url = add_query_arg(
            [
                'page' => 'membership-mcp',
                'tab'  => 'connection',
            ],
            admin_url('admin.php')
        );
    }

    /**
     * Adds whether the page starts the install on its own, and whether Mothership can serve the plugin.
     *
     * It starts on its own only to install (never to re-activate a plugin an admin switched off), only until an
     * admin says "No thanks", and only when the plugin can be downloaded here.
     *
     * @param array $vars The base variables.
     *
     * @return array
     */
    protected function view_vars(array $vars): array
    {
        $installable = !$vars['is_installed'] && current_user_can('install_plugins') && self::supports_php(PHP_VERSION);
        $unavailable = $installable && !$this->downloadable();

        $vars['unavailable'] = $unavailable;
        $vars['auto']        = $installable && !$unavailable && !get_option('mepr_dismiss_notice_' . self::DISMISS_NOTICE);

        return $vars;
    }

    /**
     * Whether Mothership can serve the plugin here. On a failure the update service answers plugins_api with
     * only the slug, so a missing download link means it cannot. The MemberPress build always registers that
     * service; without it plugins_api asks WordPress.org, which has no such plugin, and the answer is the same.
     *
     * A failure is remembered for UNAVAILABLE_TTL, so a Mothership outage does not hold every page load on an
     * outbound request. Successes are not stored here: the update service caches those itself.
     *
     * @return boolean
     */
    protected function downloadable(): bool
    {
        if (get_transient(self::UNAVAILABLE_TRANSIENT)) {
            return false;
        }

        if (!function_exists('plugins_api')) {
            require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        }

        $info = plugins_api('plugin_information', [
            'slug'   => $this->slug,
            'fields' => ['sections' => false],
        ]);

        if (is_wp_error($info) || empty($info->download_link)) {
            set_transient(self::UNAVAILABLE_TRANSIENT, 1, self::UNAVAILABLE_TTL);

            return false;
        }

        return true;
    }
}
