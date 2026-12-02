<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

// Skip the built-in copy while the standalone plugin is active.
if (!MeprUtils::standalone_addon_notice('memberpress-userroles/main.php', 'User Roles')) {
    require_once 'MeprUserRoles.php';
    new MeprUserRoles();
}
