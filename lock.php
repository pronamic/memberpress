<?php

/**
 * File: lock.php
 * Description: Checks requests for protected static files. The .htaccess
 *              block from MeprFileGuard::rewrite_rules() routes them here.
 * Author: Caseproof, LLC
 * Copyright: 2004-2013, Caseproof, LLC
 */

// The path the server ran us from, so a symlinked plugin folder still finds WordPress.
$mepr_script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
$mepr_root   = basename($mepr_script) === 'lock.php' ? dirname($mepr_script, 4) : dirname(__DIR__, 3);
if (file_exists($mepr_root . '/wp-load.php')) {
    require_once $mepr_root . '/wp-load.php';
} else {
    require_once $mepr_root . '/wp-config.php';
}

defined('ABSPATH') || exit;

MeprFileGuard::handle_request();
