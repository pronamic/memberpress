<?php

/**
 * Rule drip and expiration: a rule starts granting access a set time after a
 * member registers or buys a membership, or after a fixed date, and can stop
 * a set time after one of them.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/MeprRuleDripExpirationSection.php';
require_once __DIR__ . '/MeprRuleDripExpirationCtrl.php';

new MeprRuleDripExpirationCtrl();
