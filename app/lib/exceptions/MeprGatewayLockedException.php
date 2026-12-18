<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Thrown when a record is locked by another request, so the action did not start and is safe to retry.
 */
class MeprGatewayLockedException extends MeprGatewayException
{
}
