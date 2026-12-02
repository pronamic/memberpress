<?php

defined('ABSPATH') || exit;

return [
    // The unlicensed application-fee percentage disclosed in DRM flows.
    // Display-only: the fee actually charged is decided server-side; this value
    // only controls the number shown in the disclosure copy and must be kept in
    // sync with it. Brand-level opt-in: omit the key (or set 0) to show no
    // fee disclosure at all.
    'drm_fee_disclosure_percent'            => 4.9,

    // KB article URLs for proactive support emails.
    'proactive_support_kb_test_transaction' => 'https://memberpress.com/docs/how-to-test-in-memberpress/',
];
