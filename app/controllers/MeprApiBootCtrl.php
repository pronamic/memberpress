<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Readies the operation registry once per request.
 *
 * Until it runs, MeprApiRunner::run() fails with `internal_error`.
 */
class MeprApiBootCtrl extends MeprBaseCtrl
{
    /**
     * The `init` priority at which the registry becomes ready.
     *
     * Consumers read the registry on priority 6 or later, or on `mepr_api_ready`.
     */
    public const BOOT_PRIORITY = 5;

    /**
     * Load hooks.
     *
     * @return void
     */
    public function load_hooks()
    {
        add_action('init', [$this, 'boot'], self::BOOT_PRIORITY);
    }

    /**
     * Marks the registry ready, which fires `mepr_api_ready` once.
     *
     * @return void
     */
    public function boot(): void
    {
        MeprApiRegistry::mark_ready();
    }
}
