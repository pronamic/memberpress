<?php

defined('ABSPATH') || exit;

/**
 * Thrown when a JWT is requested while the site holds no secret token.
 */
class MeprMissingSecretTokenException extends MeprException
{
}
