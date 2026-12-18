<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprHttpException extends Exception
{
    /**
     * Whether the failed request changes remote state. A throw site that cannot tell leaves this true.
     *
     * @var boolean
     */
    public bool $is_write = true;
}
