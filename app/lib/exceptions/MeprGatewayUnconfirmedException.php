<?php

defined('ABSPATH') || exit;

/**
 * A gateway request whose outcome could not be confirmed: the payment may have
 * been taken or the subscription created. The message is safe to show the buyer.
 */
class MeprGatewayUnconfirmedException extends MeprGatewayException
{
}
