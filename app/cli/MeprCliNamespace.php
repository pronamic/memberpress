<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Manage MemberPress from the command line.
 *
 * Registered as a command namespace, so every `wp memberpress <resource> <action>` command can attach to it.
 *
 * Commands run as the user given with `--user`, otherwise as the lowest-ID administrator of the site, who still
 * needs the MemberPress capability.
 */
class MeprCliNamespace extends WP_CLI\Dispatcher\CommandNamespace
{
}
