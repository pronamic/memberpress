<?php

use MemberPress\GroundLevel\Container\Concerns\InjectsDependencies;
use MemberPress\GroundLevel\Mothership\Credentials;
use MemberPress\GroundLevel\Mothership\Manager\LicenseManager;

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Authenticator controller.
 *
 * @property MemberPress\GroundLevel\Mothership\Credentials            $credentials
 * @property MemberPress\GroundLevel\Mothership\Manager\LicenseManager $license_manager
 */
class MeprAuthenticatorCtrl extends MeprBaseCtrl
{
    use InjectsDependencies;

    /**
     * Defines the dependencies to be injected.
     */
    protected function inject(): array
    {
        return [
            'credentials'     => Credentials::class,
            'license_manager' => LicenseManager::class,
        ];
    }

    /**
     * Load the hooks.
     *
     * @return void
     */
    public function load_hooks()
    {
        if (!defined('MEPR_AUTH_SERVICE_DOMAIN')) {
            define('MEPR_AUTH_SERVICE_DOMAIN', 'auth.caseproof.com');
        }
        define('MEPR_AUTH_SERVICE_URL', 'https://' . MEPR_AUTH_SERVICE_DOMAIN);

        add_action('admin_init', [$this, 'clear_connection_data']);
        add_action('init', [$this, 'process_connect']);
        add_action('init', [$this, 'process_disconnect']);
        add_action('admin_notices', [$this, 'connect_error_notice']);
    }

    /**
     * Clear the connection data.
     *
     * @return void
     */
    public function clear_connection_data()
    {
        if (!isset($_GET['mp-clear-connection-data'])) {
            return;
        }

        // Admins only.
        if (!current_user_can('manage_options')) {
            return;
        }

        // If nonce is present and valid, perform the action.
        if (isset($_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'mp-clear-connection-data')) {
            delete_option('mepr_authenticator_site_uuid');
            delete_option('mepr_authenticator_account_email');
            delete_option('mepr_authenticator_secret_token');
            delete_option('mepr_authenticator_user_uuid');
            MeprStripeFeeService::clear_all_caches();
            wp_safe_redirect(admin_url());
            exit;
        }

        // Show confirmation page.
        $nonce_url = wp_nonce_url(admin_url('?mp-clear-connection-data=1'), 'mp-clear-connection-data');
        wp_die(
            '<h1>' . esc_html__('Clear Connection Data', 'memberpress') . '</h1>' .
            '<p>' . esc_html__('Are you sure you want to clear your MemberPress connection data? This will remove your site UUID, user UUID, account email, and secret token.', 'memberpress') . '</p>' .
            '<p><a class="button button-primary" href="' . esc_url($nonce_url) . '">' . esc_html__('Yes, Clear Connection Data', 'memberpress') . '</a> ' .
            '<a class="button" href="' . esc_url(admin_url()) . '">' . esc_html__('Cancel', 'memberpress') . '</a></p>',
            esc_html__('Confirm Action', 'memberpress'),
            ['back_link' => false]
        );
    }

    // phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing
    /**
     * Process a Connect
     *
     * @return void
     */
    public function process_connect()
    {
        // Make sure we've entered our Authenticator process.
        if (! isset($_GET['mepr-connect']) || 'true' !== $_GET['mepr-connect']) {
            return;
        }

        // Validate the nonce on the WP side of things.
        if (! isset($_GET['nonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['nonce'])), 'mepr-connect')) {
            return;
        }

        // Make sure the user is authorized.
        if (! MeprUtils::is_mepr_admin()) {
            return;
        }

        $site_uuid = sanitize_text_field(wp_unslash($_GET['site_uuid'] ?? ''));
        $auth_code = sanitize_text_field(wp_unslash($_GET['auth_code'] ?? ''));

        // GET request to obtain token.
        $response = wp_remote_get(MEPR_AUTH_SERVICE_URL . "/api/tokens/{$site_uuid}", [
            'headers' => [
                'accept' => 'application/json',
            ],
            'body'    => [
                'auth_code' => $auth_code,
            ],
        ]);

        $body = json_decode(wp_remote_retrieve_body($response), true);

        $connect_args = ['mepr-connect', 'nonce', 'site_uuid', 'user_uuid', 'auth_code', 'license_key'];

        // A site UUID saved without its matching secret signs every later JWT with a stale key.
        if (empty($site_uuid) || empty($body['secret_token'])) {
            wp_safe_redirect(add_query_arg('mepr-connect-status', 'error', remove_query_arg($connect_args)));
            exit;
        }

        if (isset($body['account_email']) && ! empty($body['account_email'])) {
            $email_saved = update_option('mepr_authenticator_account_email', sanitize_text_field($body['account_email']));
        }

        $token_saved = update_option('mepr_authenticator_secret_token', sanitize_text_field($body['secret_token']));

        if (isset($body['user_uuid']) && ! empty($body['user_uuid'])) {
            $user_uuid_saved = update_option('mepr_authenticator_user_uuid', sanitize_text_field($body['user_uuid']));
        }

        update_option('mepr_authenticator_site_uuid', $site_uuid);
        MeprStripeFeeService::clear_all_caches();

        if (isset($_GET['stripe_connect']) && 'true' === $_GET['stripe_connect'] && isset($_GET['method_id']) && ! empty($_GET['method_id'])) {
            wp_redirect(MeprStripeGateway::get_stripe_connect_url(sanitize_text_field(wp_unslash($_GET['method_id'])))); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
            exit;
        }

        if (isset($_GET['square_connect']) && 'true' === $_GET['square_connect']) {
            $options           = MeprOptions::fetch();
            $payment_method_id = sanitize_text_field(wp_unslash($_GET['square_payment_method_id'] ?? ''));
            $environment       = sanitize_text_field(wp_unslash($_GET['square_environment'] ?? ''));
            $environment       = $environment === 'sandbox' ? 'sandbox' : 'production';
            $pm                = $options->payment_method($payment_method_id);

            try {
                if (!$pm instanceof MeprSquarePaymentsGateway) {
                    throw new Exception(__('Sorry, this only works with Square.', 'memberpress'));
                }

                wp_redirect($pm->connect_url($environment)); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
                exit;
            } catch (Exception $e) {
                $args = [
                    'page'                       => 'memberpress-options',
                    'mepr-square-connect-status' => 'error',
                    'error'                      => $e->getMessage(),
                ];

                wp_safe_redirect(add_query_arg(array_map('rawurlencode', $args), admin_url('admin.php')));
                exit;
            }
        }

        if (isset($_GET['paypal_vaulting_connect']) && 'true' === $_GET['paypal_vaulting_connect']) {
            $options           = MeprOptions::fetch();
            $payment_method_id = sanitize_text_field(wp_unslash($_GET['paypal_payment_method_id'] ?? ''));
            $environment       = sanitize_text_field(wp_unslash($_GET['paypal_environment'] ?? ''));
            $environment       = $environment === 'sandbox' ? 'sandbox' : 'production';
            $pm                = $options->payment_method($payment_method_id);

            try {
                if (!$pm instanceof MeprPayPalVaultingGateway) {
                    throw new Exception(__('This action is not available for this payment method.', 'memberpress'));
                }

                wp_redirect($pm->connect_url($environment));
                exit;
            } catch (Exception $e) {
                $args = [
                    'page'                                => 'memberpress-options',
                    'mepr-paypal-vaulting-connect-status' => 'error',
                    'error'                               => $e->getMessage(),
                ];

                wp_redirect(add_query_arg(array_map('rawurlencode', $args), admin_url('admin.php')));
                exit;
            }
        }

        $redirect_url = remove_query_arg($connect_args);

        $license_key = isset($_GET['license_key']) ? sanitize_text_field(wp_unslash($_GET['license_key'])) : '';

        /*
         * Licensing is the only part of this controller that needs Mothership.
         * The rest of the Connect flow (the auth service token exchange and
         * the Stripe/Square/PayPal handoffs above) runs on the site UUID
         * alone, so a build without the package still connects gateways; it
         * simply has no license to activate afterwards.
         */
        if (!empty($license_key) && class_exists(LicenseManager::class)) {
            $domain = $this->credentials->getDomain();
            $result = $this->license_manager->activateLicense($license_key, $domain);

            if ($result->isFailure()) {
                $redirect_url = add_query_arg('license_error', urlencode($result->getMessage()), $redirect_url);
            }
        }

        wp_safe_redirect($redirect_url);
        exit;
    }
    // phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing

    /**
     * Displays an error notice when the Connect token exchange failed.
     *
     * @return void
     */
    public function connect_error_notice()
    {
        if (! isset($_GET['mepr-connect-status']) || 'error' !== $_GET['mepr-connect-status']) {  // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag.
            return;
        }

        if (! MeprUtils::is_mepr_admin()) {
            return;
        }

        printf(
            '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
            esc_html__('Your site could not be connected. Please try connecting again.', 'memberpress')
        );
    }

    /**
     * Process a Disconnect
     *
     * @return void
     */
    public function process_disconnect()
    {

        // Make sure we've entered our Authenticator process.
        if (! isset($_GET['mepr-disconnect']) || 'true' !== $_GET['mepr-disconnect']) {
            return;
        }

        // Validate the nonce on the WP side of things.
        if (! isset($_GET['nonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['nonce'])), 'mepr-disconnect')) {
            return;
        }

        // Make sure the user is authorized.
        if (! MeprUtils::is_mepr_admin()) {
            return;
        }

        // Only a connected site can be disconnected.
        if (! self::is_connected()) {
            wp_safe_redirect(remove_query_arg(['mepr-disconnect', 'nonce']));
            exit;
        }

        $site_email = get_option('mepr_authenticator_account_email');
        $site_uuid  = get_option('mepr_authenticator_site_uuid');

        // Create token payload.
        $payload = [
            'email'     => $site_email,
            'site_uuid' => $site_uuid,
        ];

        try {
            $jwt = self::generate_jwt($payload);
        } catch (MeprMissingSecretTokenException $e) {
            wp_safe_redirect(remove_query_arg(['mepr-disconnect', 'nonce']));
            exit;
        }

        MeprHooks::do_action('mepr_memberpress_com_pre_disconnect', $site_uuid, $site_email);

        // DELETE request to obtain token.
        $response = wp_remote_request(MEPR_AUTH_SERVICE_URL . '/api/disconnect/' . self::get_auth_product(), [
            'method'  => 'DELETE',
            'headers' => MeprUtils::jwt_header($jwt, MEPR_AUTH_SERVICE_DOMAIN),
        ]);

        $body = json_decode(wp_remote_retrieve_body($response), true);

        // The site UUID stays, so the next connect sends it and the same owner gets the same identity back.
        if (isset($body['disconnected']) && true === $body['disconnected']) {
            delete_option('mepr_authenticator_account_email');
            delete_option('mepr_authenticator_secret_token');
            delete_option('mepr_authenticator_user_uuid');
        } else {
            $reason = is_wp_error($response)
                ? $response->get_error_message()
                : 'HTTP ' . wp_remote_retrieve_response_code($response);

            if (isset($body['error']) && is_string($body['error'])) {
                $reason .= ' ' . $body['error'];
            }

            MeprUtils::debug_log('Authenticator disconnect failed: ' . $reason);
        }

        wp_safe_redirect(remove_query_arg(['mepr-disconnect', 'nonce']));
        exit;
    }

    /**
     * Whether the site is connected to the authenticator.
     *
     * True only while the site UUID, secret token and account email are all stored. A site
     * UUID stored without the other two is a disconnected site's identity, kept for its next
     * connect, not a connection.
     *
     * @return boolean
     */
    public static function is_connected(): bool
    {
        return get_option('mepr_authenticator_site_uuid')
            && get_option('mepr_authenticator_secret_token')
            && get_option('mepr_authenticator_account_email');
    }

    /**
     * Verifies that a service webhook body was signed with the stored secret token.
     *
     * A site without a secret token accepts no signature, since anyone can sign with an empty key.
     *
     * @param string $body      The raw request body.
     * @param string $signature The signature header the service sent, empty when none was sent.
     *
     * @return void
     * @throws MeprServiceSignatureException When the secret token or the signature is missing, or the signature does not match.
     */
    public static function verify_service_signature(string $body, string $signature): void
    {
        $secret = get_option('mepr_authenticator_secret_token');

        if (!is_string($secret) || $secret === '') {
            throw new MeprServiceSignatureException('Missing secret token');
        }

        if ($signature === '') {
            throw new MeprServiceSignatureException('Missing signature header');
        }

        if (!hash_equals(hash_hmac('sha256', $body, $secret), $signature)) {
            throw new MeprServiceSignatureException('Invalid signature');
        }
    }

    /**
     * Generates a JWT, signed by the stored secret token
     *
     * @param array        $payload Payload data.
     * @param string|false $secret  Used to sign the JWT, or false to use the stored secret token.
     *
     * @return string
     * @throws MeprMissingSecretTokenException When there is no secret token to sign with.
     */
    public static function generate_jwt($payload, $secret = false)
    {
        if (false === $secret) {
            $secret = get_option('mepr_authenticator_secret_token');
        }

        if (!is_string($secret) || $secret === '') {
            throw new MeprMissingSecretTokenException('Missing secret token');
        }

        // Create token header.
        $header = [
            'typ' => 'JWT',
            'alg' => 'HS256',
        ];
        $header = json_encode($header);
        $header = self::base64url_encode($header);

        // Create token payload.
        $payload = json_encode($payload);
        $payload = self::base64url_encode($payload);

        // Create Signature Hash.
        $signature = hash_hmac('sha256', "{$header}.{$payload}", $secret);
        $signature = json_encode($signature);
        $signature = self::base64url_encode($signature);

        // Create JWT.
        $jwt = "{$header}.{$payload}.{$signature}";
        return $jwt;
    }

    /**
     * Ensure that the Base64 string is passed within URLs without any URL encoding
     *
     * @param string $value The value to encode.
     *
     * @return string
     */
    public static function base64url_encode($value)
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Assembles a URL for connecting to our Authentication service
     *
     * @param boolean     $stripe_connect    Will add a query string that is used to redirect to Stripe Connect after returning from Auth service.
     * @param string|null $payment_method_id The payment method ID.
     * @param array       $additional_params Additional parameters to add to the URL.
     * @param string|null $return_url        The return URL.
     *
     * @return string
     */
    public static function get_auth_connect_url($stripe_connect = false, $payment_method_id = false, $additional_params = [], $return_url = null)
    {
        $return_url = is_null($return_url) ? admin_url('admin.php?page=memberpress-account-login', false) : $return_url;

        $connect_params = [
            'return_url' => urlencode(add_query_arg('mepr-connect', 'true', $return_url)),
            'nonce'      => wp_create_nonce('mepr-connect'),
        ];

        $site_uuid = get_option('mepr_authenticator_site_uuid');

        if ($site_uuid) {
            $connect_params['site_uuid'] = $site_uuid;
        }

        if (true === $stripe_connect && ! empty($payment_method_id)) {
            $connect_params['stripe_connect'] = 'true';
            $connect_params['method_id']      = $payment_method_id;
        }

        if (! empty($additional_params)) {
            $connect_params = array_merge($connect_params, $additional_params);
        }

        return add_query_arg($connect_params, MEPR_AUTH_SERVICE_URL . '/connect/' . self::get_auth_product());
    }

    /**
     * Resolves the product slug used on Authentication service routes
     *
     * The product segment identifies the brand the site registers as with the
     * auth service, and so the brand whose accounts the connect page signs in
     * with. The default is MemberPress; generated brand builds that register
     * under their own product slug filter this.
     *
     * @return string
     */
    public static function get_auth_product()
    {
        return MeprHooks::apply_filters('mepr_auth_connect_product', 'memberpress');
    }
}
