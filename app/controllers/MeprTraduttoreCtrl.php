<?php

use function MemberPress\Traduttore_Registry\add_project;

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Registers the plugin with the Traduttore translation registry.
 *
 * Builds that ship no Traduttore registry strip this controller along with
 * i18n/namespace.php, so the registration never loads in them.
 */
class MeprTraduttoreCtrl extends MeprBaseCtrl
{
    /**
     * Loads the hooks.
     *
     * @return void
     */
    public function load_hooks()
    {
        add_action('init', [$this, 'register']);
    }

    /**
     * Registers the plugin's translation project.
     *
     * @return void
     */
    public function register(): void
    {
        if (MeprHooks::apply_filters('mepr_remove_traduttore', false)) {
            return;
        }

        require_once MEPR_I18N_PATH . '/namespace.php';

        add_project('plugin', 'memberpress', MeprUtils::get_link_url('translations'));
    }
}
