<?php

/*
Plugin Name: MemberPress Pro 30 (Legacy)
Plugin URI: https://memberpress.com/
Description: The membership plugin that makes it easy to accept payments for access to your content and digital products.
Version: 1.14.4
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
License: GPL v2+
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Author: Caseproof, LLC
Author URI: https://caseproof.com/
Text Domain: memberpress
Update URI: memberpress
*/

/**
 * * * * * * * * * * * * * * * * * * * * * * *
 *                                           *
 * Reporting a Security Vulnerability        *
 *                                           *
 * Please disclose any security issues or    *
 * vulnerabilities to security@caseproof.com *
 *                                           *
 * * * * * * * * * * * * * * * * * * * * * * *
 */

defined('ABSPATH') || exit;

use MemberPress\GroundLevel\Package\PluginConfig;

require_once __DIR__ . '/vendor-prefixed/autoload.php';
require_once __DIR__ . '/app/MeprBootstrap.php';

/**
 * Bootstraps the plugin and returns the plugin's instance.
 */
function memberpress(): MeprBootstrap
{
    return MeprBootstrap::instance() ?? new MeprBootstrap(new PluginConfig(__FILE__));
}

memberpress();
