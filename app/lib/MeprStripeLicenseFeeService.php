<?php

defined('ABSPATH') || exit;

/**
 * Asks the Stripe Connect service whether an active license would lower the
 * fee a connected payment method will be charged on each transaction.
 *
 * The license warnings quote this answer, so it is read only while a warning
 * is being built: a JWT-authed GET to the service's license-fee route for the
 * payment method. The server decides everything, including excluded markets
 * and the licensed grace window, and the plugin only reads the answer
 * (see MeprLicenseFee).
 *
 * Each payment method's answer is cached in its own transient, failures
 * included, so every warning built in a request shares one lookup: an answer
 * for a day; a 4xx, which needs a fix on one side or the other, for 15
 * minutes; any other failure for an hour, since the service keeps working
 * after a timed-out request and retrying sooner would add load exactly when
 * it is slow.
 */
class MeprStripeLicenseFeeService
{
    /**
     * Transient key prefix for a payment method's cached answer; the gateway id is appended.
     *
     * @var string
     */
    private const CACHE_KEY_PREFIX = 'mepr_stripe_license_fee_';

    /**
     * Reads whether an active license would lower the payment method's fee.
     *
     * @param string $gateway_id The plugin-side gateway integration ID (site_payment_method_id on the server's Connection row).
     *
     * @return MeprLicenseFee The answer, unknown when the lookup failed or the answer is malformed.
     */
    public static function fetch(string $gateway_id): MeprLicenseFee
    {
        $site_uuid = (string) get_option('mepr_authenticator_site_uuid');

        // The service identifies the site by its UUID. Without one the answer
        // is unknown and nothing is cached, so the first warning built after
        // the site is identified asks the service.
        if ($site_uuid === '' || $gateway_id === '') {
            return MeprLicenseFee::unknown();
        }

        $key    = self::CACHE_KEY_PREFIX . $gateway_id;
        $cached = MeprLicenseFee::from_cache(get_transient($key));

        if ($cached !== null) {
            return $cached;
        }

        try {
            $jwt = MeprAuthenticatorCtrl::generate_jwt(['site_uuid' => $site_uuid]);
        } catch (MeprMissingSecretTokenException $e) {
            MeprUtils::debug_log('mepr_stripe_license_fee: ' . $e->getMessage());
            return self::cache($key, MeprLicenseFee::unknown(), HOUR_IN_SECONDS);
        }

        $response = wp_remote_get(
            MEPR_STRIPE_SERVICE_URL . '/api/memberpress/license-fee/' . rawurlencode($gateway_id)
                . '?site_domain=' . rawurlencode(MeprUtils::site_domain()),
            [
                'timeout' => 5,
                'headers' => MeprUtils::jwt_header($jwt, MEPR_STRIPE_SERVICE_DOMAIN),
            ]
        );

        if (is_wp_error($response)) {
            MeprUtils::debug_log('mepr_stripe_license_fee: HTTP transport error: ' . $response->get_error_message());
            return self::cache($key, MeprLicenseFee::unknown(), HOUR_IN_SECONDS);
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code !== 200) {
            MeprUtils::debug_log('mepr_stripe_license_fee: non-200 response (' . $code . ').');
            return self::cache(
                $key,
                MeprLicenseFee::unknown(),
                ($code >= 400 && $code < 500) ? 15 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS
            );
        }

        $fee = MeprLicenseFee::from_response(json_decode(wp_remote_retrieve_body($response), true));

        if ($fee->is_unknown()) {
            MeprUtils::debug_log('mepr_stripe_license_fee: malformed response body.');
            return self::cache($key, $fee, HOUR_IN_SECONDS);
        }

        return self::cache($key, $fee, DAY_IN_SECONDS);
    }

    /**
     * Deletes every Stripe payment method's cached answer.
     *
     * The server answers from the license, so a license change makes every
     * cached answer stale.
     *
     * @return void
     */
    public static function clear_cache(): void
    {
        foreach ((array) MeprOptions::fetch()->integrations as $gateway_id => $integration) {
            if (($integration['gateway'] ?? '') === 'MeprStripeGateway') {
                delete_transient(self::CACHE_KEY_PREFIX . $gateway_id);
            }
        }
    }

    /**
     * Caches an answer and returns it.
     *
     * @param string         $key The transient key.
     * @param MeprLicenseFee $fee The answer.
     * @param integer        $ttl The time to live in seconds.
     *
     * @return MeprLicenseFee The answer.
     */
    private static function cache(string $key, MeprLicenseFee $fee, int $ttl): MeprLicenseFee
    {
        set_transient($key, $fee->to_cache(), $ttl);

        return $fee;
    }
}
