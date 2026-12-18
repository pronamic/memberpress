<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Thrown when a record is already in the state an action would put it in, before anything is changed.
 */
class MeprGatewayStateException extends MeprGatewayException
{
}
