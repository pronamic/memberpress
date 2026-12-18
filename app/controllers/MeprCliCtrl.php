<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Loads the MemberPress WP-CLI command system.
 *
 * Auto-instantiated by MeprCtrlFactory::all() on every request. It does nothing outside WP-CLI,
 * or when the cli directory is absent from the build.
 */
class MeprCliCtrl extends MeprBaseCtrl
{
    /**
     * Load the hooks.
     *
     * @return void
     */
    public function load_hooks()
    {
        if (!MeprApiRunner::is_cli()) {
            return;
        }

        $loader = MEPR_PATH . '/app/cli/MeprCli.php';

        if (!file_exists($loader)) {
            return;
        }

        require_once $loader;

        add_action('init', ['MeprCli', 'register'], MeprCli::REGISTER_PRIORITY);
    }
}
