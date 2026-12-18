<?php

/**
 * Per-membership payment methods: a membership's checkout offers only the payment methods chosen for it.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/MeprPerMembershipPaymentMethodsCtrl.php';

new MeprPerMembershipPaymentMethodsCtrl();
