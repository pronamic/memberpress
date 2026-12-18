<?php

defined('ABSPATH') || exit;

/**
 * A `meta.cli` setting the command generator cannot use.
 *
 * The message describes the operation's own configuration, so command reports always show it.
 */
class MeprCliGeneratorException extends InvalidArgumentException
{
}
