<?php

/**
 * Custom URI rules: a rule protects every URL that starts with a given path
 * or matches a regular expression and, while rewrite rules are on, the
 * static files under those URLs.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/MeprFileGuard.php';
require_once __DIR__ . '/MeprCustomUriCtrl.php';

new MeprCustomUriCtrl();
