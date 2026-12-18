<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprStripeConnectCtrl extends MeprBaseCtrl
{
    /**
     * Load hooks.
     *
     * @return void
     */
    public function load_hooks()
    {

        if (!defined('MEPR_STRIPE_SERVICE_DOMAIN')) {
            define('MEPR_STRIPE_SERVICE_DOMAIN', 'stripe.memberpress.com');
        }

        define('MEPR_STRIPE_SERVICE_URL', 'https://' . MEPR_STRIPE_SERVICE_DOMAIN);

        if (defined('MEPR_DISABLE_STRIPE_CONNECT')) {
            return;
        }

        add_action('admin_init', [$this, 'persist_display_keys']);
        add_action('admin_notices', [$this, 'upgrade_notice']);
        add_action('admin_notices', [$this, 'mp_disconnect_notice']);
        add_action('admin_notices', [$this, 'admin_notices']);
        add_filter('site_status_tests', [$this, 'add_site_health_test']);
        add_action('mepr_weekly_summary_email_inner_table_top_tr', [$this, 'maybe_add_notice_to_weekly_summary_email']);
        add_action('wp_ajax_mepr_stripe_connect_update_creds', [$this, 'process_update_creds']);
        add_action('wp_ajax_mepr_stripe_connect_refresh', [$this, 'process_refresh_tokens']);
        add_action('wp_ajax_mepr_stripe_connect_disconnect', [$this, 'process_disconnect']);

        add_action('mepr_memberpress_com_pre_disconnect', [$this, 'disconnect_all'], 10, 2);

        add_action('mepr_process_options', [$this, 'disconnect_deleted_methods']);

        add_action('wp_ajax_mepr_create_new_payment_method', [$this, 'create_new_payment_method']);

        add_action('wp_ajax_mepr_stripe_connect_launch', [$this, 'launch_stripe_connect']);

        add_action('mepr_stripe_connect_credentials_updated', [$this, 'connect_credentials_updated']);

        add_action(MeprStripeSiteReportService::CRON_HOOK, [new MeprStripeSiteReportService(), 'report_if_changed']);
        MeprUtils::schedule_event_on_init(time(), 'daily', MeprStripeSiteReportService::CRON_HOOK);
    }

    /**
     * Posts the connect JWT to the service in the request body, not the URL.
     *
     * Mints the token server-side and renders an auto-submitting form, so it
     * travels in the POST body and never reaches the service's access log.
     *
     * @return void
     */
    public function launch_stripe_connect()
    {
        echo $this->stripe_connect_launch_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The view escapes its output.
        exit;
    }

    /**
     * Builds the launcher page after enforcing the admin and nonce guards.
     *
     * Split from launch_stripe_connect() so the guards and the wiring of the
     * method into the posted form can be covered without the terminating exit.
     *
     * @return string The launcher page HTML.
     */
    public function stripe_connect_launch_html()
    {
        if (! MeprUtils::is_mepr_admin()) {
            wp_die(esc_html__('Sorry, you don\'t have permission to do this.', 'memberpress'));
        }

        if (! isset($_GET['_wpnonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'mepr-stripe-connect-launch')) {
            wp_die(esc_html__('Sorry, that connection link has expired. Please try again.', 'memberpress'));
        }

        $method_id  = sanitize_text_field(wp_unslash($_GET['method_id'] ?? ''));
        $onboarding = isset($_GET['onboarding']) && 'true' === $_GET['onboarding'];

        $payload = MeprStripeGateway::get_stripe_connect_payload($method_id, $onboarding);

        if (false === $payload) {
            wp_die(esc_html__('Your site is not connected yet. Please reconnect and try again.', 'memberpress'));
        }

        try {
            $jwt = MeprAuthenticatorCtrl::generate_jwt($payload);
        } catch (MeprMissingSecretTokenException $e) {
            wp_die(esc_html__('Your site is not connected yet. Please reconnect and try again.', 'memberpress'));
        }

        $action_url = MEPR_STRIPE_SERVICE_URL . '/connect';

        return MeprView::get_string('/admin/gateways/stripe/connect-post-form', compact('action_url', 'jwt'));
    }

    /**
     * Update the country of the Stripe account.
     *
     * @wp-hook mepr_stripe_connect_credentials_updated
     *
     * @param string $method_id The ID of the payment method.
     *
     * @return void
     */
    public function connect_credentials_updated($method_id)
    {
        // Refresh options to ensure we have the latest credentials.
        $mepr_options    = MeprOptions::fetch(true);
        $account_country = MeprStripeGateway::get_account_country($method_id, true);

        if ($account_country !== false) {
            $mepr_options->integrations[$method_id]['country'] = $account_country;
            $mepr_options->store(false);
        }
    }

    /**
     * When the ?display-keys query param is set, set a cookie to persist the "selection"
     *
     * @return void
     */
    public function persist_display_keys()
    {
        if (isset($_GET['page']) && $_GET['page'] === 'memberpress-options' && isset($_GET['display-keys']) && MeprUtils::is_mepr_admin()) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display preference for admins only; the cookie toggles whether the keys are shown.
            setcookie('mepr_stripe_display_keys', '1', time() + HOUR_IN_SECONDS, '/');
        }
    }

    /**
     * Display an admin notice for upgrading Stripe payment methods to Stripe Connect
     *
     * @return void
     */
    public function upgrade_notice()
    {
        if (MeprStripeGateway::has_method_with_connect_status('not-connected') && ( ! isset($_COOKIE['mepr_stripe_connect_upgrade_dismissed']) || false === (bool) $_COOKIE['mepr_stripe_connect_upgrade_dismissed'] )) {
            ?>
        <div class="notice notice-error mepr-notice is-dismissible" id="mepr_stripe_connect_upgrade_notice">
          <p>
            <p><span class="dashicons dashicons-warning mepr-warning-notice-icon"></span><strong class="mepr-warning-notice-title"><?php esc_html_e('MemberPress Security Notice', 'memberpress'); ?></strong></p>
            <p><strong><?php esc_html_e('Your current Stripe payment connection is out of date and may become insecure. Please click the button below to re-connect your Stripe payment method now.', 'memberpress'); ?></strong></p>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=memberpress-options#mepr-integration')); ?>" class="button button-primary"><?php esc_html_e('Re-connect Stripe Payments to Fix this Error Now', 'memberpress'); ?></a></p>
          </p>
            <?php wp_nonce_field('mepr_stripe_connect_upgrade_notice_dismiss', 'mepr_stripe_connect_upgrade_notice_dismiss'); ?>
        </div>
            <?php
        }
    }

    /**
     * Display a notice about the Stripe gateway when the MemberPress.com account has been disconnected.
     *
     * @return void
     */
    public function mp_disconnect_notice()
    {
        $mepr_options    = MeprOptions::fetch();
        $payment_methods = $mepr_options->payment_methods();
        $using_stripe    = false;

        if (is_array($payment_methods)) {
            foreach ($payment_methods as $pm) {
                if (isset($pm->key) && $pm->key === 'stripe') {
                    $using_stripe = true;
                }
            }
        }

        if ($using_stripe && ! MeprAuthenticatorCtrl::is_connected()) {
            ?>

      <div class="notice notice-error is-dismissible">
        <p><?php esc_html_e('Your MemberPress.com account and Stripe gateway have been disconnected. Please re-connect the Stripe gateway by clicking the button below in order to start taking payments again.', 'memberpress'); ?></p>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=memberpress-options#mepr-integration')); ?>" class="button button-primary"><?php esc_html_e('Re-connect Stripe', 'memberpress'); ?></a></p>
      </div>

            <?php
        }
    }

    /**
     * Adds admin notices depending on what action was completed
     *
     * @return void
     */
    public function admin_notices()
    {
        // These are read-only notice parameters set by redirects after a Stripe action.
        $notice_action = sanitize_text_field(wp_unslash($_GET['mepr-action'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice parameter.
        $notice_error  = sanitize_text_field(wp_unslash($_GET['error'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice parameter.
        $stripe_action = sanitize_text_field(wp_unslash($_REQUEST['stripe-action'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice parameter.

        if ('error' === $notice_action && ! empty($notice_error)) : ?>
      <div class="notice notice-error mepr-removable-notice is-dismissible">
        <p><?php echo esc_html($notice_error); ?></p>
      </div>
        <?php endif;

        if ($stripe_action !== '') {
            switch ($stripe_action) {
                case 'connected':
                    $notice_text = __('Your payment method was successfully connected to your Stripe account.', 'memberpress');
                    break;

                case 'updated':
                    $notice_text = __('Your payment method\'s Stripe Connect keys were successfully updated.', 'memberpress');
                    break;

                case 'refreshed':
                    $notice_text = __('Your Stripe tokens were successfully refreshed.', 'memberpress');
                    break;

                case 'disconnected':
                    $notice_text = __('You successfully disconnected this payment method from your Stripe account.', 'memberpress');
                    break;

                default:
                    break;
            }

            ?>

      <div class="notice notice-success mepr-removable-notice is-dismissible">
        <p><?php echo esc_html($notice_text); ?></p>
      </div>

            <?php
        }
    }

    /**
     * Add a site health test callback
     *
     * @param array $tests Array of tests to be run.
     *
     * @return array
     */
    public function add_site_health_test($tests)
    {

        $tests['direct']['mepr_stripe_connect_test'] = [
            'label' => __('MemberPress - Stripe Connect Security', 'memberpress'),
            'test'  => [$this, 'run_site_health_test'],
        ];

        return $tests;
    }

    /**
     * Run a site health check and return the result
     *
     * @return array
     */
    public function run_site_health_test()
    {

        $result = [
            'label'       => __('MemberPress is securely connected to Stripe', 'memberpress'),
            'status'      => 'good',
            'badge'       => [
                'label' => __('Security', 'memberpress'),
                'color' => 'blue',
            ],
            'description' => sprintf(
                '<p>%s</p>',
                __('Your MemberPress Stripe connection is complete and secure.', 'memberpress')
            ),
            'actions'     => '',
            'test'        => 'run_site_health_test',
        ];

        if (class_exists('MeprStripeGateway') && MeprStripeGateway::has_method_with_connect_status('not-connected')) {
            $result = [
                'label'       => __('MemberPress is not securely connected to Stripe', 'memberpress'),
                'status'      => 'critical',
                'badge'       => [
                    'label' => __('Security', 'memberpress'),
                    'color' => 'red',
                ],
                'description' => sprintf(
                    '<p>%s</p>',
                    __('Your current Stripe payment connection is out of date and may become insecure or stop working. Please click the button below to re-connect your Stripe payment method now.', 'memberpress')
                ),
                'actions'     => '<a href="' . admin_url('admin.php?page=memberpress-options#mepr-integration') . '" class="button button-primary">' . __('Re-connect Stripe Payments to Fix this Error Now', 'memberpress') . '</a>',
                'test'        => 'run_site_health_test',
            ];
        }

        return $result;
    }

    /**
     * Adds a notice to the top of the Weekly Summary email about Stripe Connect
     *
     * @return void
     */
    public function maybe_add_notice_to_weekly_summary_email()
    {
        if (class_exists('MeprStripeGateway') && MeprStripeGateway::has_method_with_connect_status('not-connected')) {
            ?>
        <tr>
          <td valign="top">
            <div style="padding:30px;background-color:#f1f1f1;">
              <h2 style="color:#dc3232;"><?php esc_html_e('MemberPress Security Notice', 'memberpress'); ?></h2>
              <p style="font-family:Helvetica,Arial,sans-serif;line-height:1.5;">
                <?php esc_html_e('Your current Stripe payment connection is out of date and may become insecure. Please click the link below to re-connect your Stripe payment method now.', 'memberpress'); ?>
              </p>
              <p><a href="<?php echo esc_url(admin_url('admin.php?page=memberpress-options#mepr-integration')); ?>"><?php esc_html_e('Re-connect Stripe Payments to Fix this Error Now', 'memberpress'); ?></a></p>
            </div>
          </td>
        </tr>
            <?php
        }
    }

    /**
     * Process a request to retrieve credentials after a connection
     *
     * @return void
     */
    public function process_update_creds()
    {
        // Security check.
        if (! isset($_GET['_wpnonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'stripe-update-creds')) {
            wp_die(esc_html__('Sorry, updating your credentials failed. (security)', 'memberpress'));
        }

        // Check for the existence of any errors passed back from the service.
        if (isset($_GET['error'])) {
            wp_die(esc_html(sanitize_text_field(wp_unslash($_GET['error']))));
        }

        // Without a method ID or an error, the cause is unknown, so the message names none.
        if (! isset($_GET['pmt'])) {
            wp_die(esc_html__('Sorry, connecting to Stripe failed. Please try connecting again.', 'memberpress'));
        }

        // Make sure the user is authorized.
        if (! MeprUtils::is_mepr_admin()) {
            wp_die(esc_html__('Sorry, you don\'t have permission to do this.', 'memberpress'));
        }

        $mepr_options = MeprOptions::fetch();

        $method_id = sanitize_text_field(wp_unslash($_GET['pmt']));
        $pm        = $mepr_options->payment_method($method_id);

        if (!($pm instanceof MeprStripeGateway)) {
            wp_die(esc_html__('Sorry, this only works with Stripe.', 'memberpress'));
        }

        if (false === $pm->update_connect_credentials()) {
            wp_die(esc_html__('Sorry, updating your credentials failed. (creds)', 'memberpress'));
        }

        MeprUtils::debug_log(
            "MeprStripeConnectCtrl->process_update_creds() stored payment methods [{$method_id}]: ",
            [$mepr_options->integrations[$method_id]['api_keys']['test']['secret']]
        );

        $stripe_action = ( ! empty($_GET['stripe-action']) ? sanitize_text_field(wp_unslash($_GET['stripe-action'])) : 'updated' );

        $onboarding = isset($_GET['onboarding']) ? sanitize_text_field(wp_unslash($_GET['onboarding'])) : '';

        if ($onboarding === 'true') {
            $redirect_url = MeprHooks::apply_filters('mepr_onboarding_payment_gateway_redirect_url', '', $method_id, $stripe_action);
            if ($redirect_url !== '' && wp_http_validate_url($redirect_url) !== false) {
                wp_safe_redirect($redirect_url);
                exit;
            }
            $onboarding_step = MeprHooks::apply_filters('mepr_onboarding_payment_step', '6', $method_id);
            $onboarding_page = MeprHooks::apply_filters('mepr_onboarding_admin_page_slug', '');
            $redirect_url    = $onboarding_page !== ''
                ? add_query_arg([
                    'page'          => $onboarding_page,
                    'step'          => $onboarding_step,
                    'stripe-action' => $stripe_action,
                ], admin_url('admin.php'))
                : add_query_arg([
                    'page'          => 'memberpress-options',
                    'stripe-action' => $stripe_action,
                ], admin_url('admin.php')) . '#mepr-integration';
        } else {
            $redirect_url = add_query_arg([
                'page'          => 'memberpress-options',
                'stripe-action' => $stripe_action,
            ], admin_url('admin.php')) . '#mepr-integration';
        }

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Process a request to refresh tokens
     *
     * @return void
     */
    public function process_refresh_tokens()
    {

        // Security check.
        if (! isset($_GET['_wpnonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'stripe-refresh')) {
            wp_die(esc_html__('Sorry, the refresh failed.', 'memberpress'));
        }

        // Make sure we have a method ID.
        if (! isset($_GET['method-id'])) {
            wp_die(esc_html__('Sorry, the refresh failed.', 'memberpress'));
        }

        // Make sure the user is authorized.
        if (! MeprUtils::is_mepr_admin()) {
            wp_die(esc_html__('Sorry, you don\'t have permission to do this.', 'memberpress'));
        }

        $method_id = sanitize_text_field(wp_unslash($_GET['method-id']));
        $site_uuid = get_option('mepr_authenticator_site_uuid');

        $payload = [
            'site_uuid' => $site_uuid,
        ];

        try {
            $jwt = MeprAuthenticatorCtrl::generate_jwt($payload);
        } catch (MeprMissingSecretTokenException $e) {
            wp_die(esc_html__('Sorry, the refresh failed.', 'memberpress'));
        }

        // Send request to Connect service.
        $response = wp_remote_post(MEPR_STRIPE_SERVICE_URL . "/api/refresh/{$method_id}", [
            'headers' => MeprUtils::jwt_header($jwt, MEPR_STRIPE_SERVICE_DOMAIN),
        ]);

        $body = MeprStripeGateway::parse_connect_credentials($response);

        if (null === $body || 'refreshed' !== ($body['connect_status'] ?? '')) {
            wp_die(esc_html__('Sorry, the refresh failed.', 'memberpress'));
        }

        $mepr_options = MeprOptions::fetch();

        $integration_updated_count = 0;

        foreach ($mepr_options->integrations as $method_id => $integ) {
            // Update ALL of the payment methods connected to this account.
            if (
                isset($mepr_options->integrations[$method_id]['service_account_id']) &&
                $mepr_options->integrations[$method_id]['service_account_id'] === sanitize_text_field($body['service_account_id'])
            ) {
                $mepr_options->integrations[$method_id]['service_account_name']       = sanitize_text_field($body['service_account_name']);
                $mepr_options->integrations[$method_id]['api_keys']['test']['public'] = sanitize_text_field($body['test_publishable_key']);
                $mepr_options->integrations[$method_id]['api_keys']['test']['secret'] = sanitize_text_field($body['test_secret_key']);
                $mepr_options->integrations[$method_id]['api_keys']['live']['public'] = sanitize_text_field($body['live_publishable_key']);
                $mepr_options->integrations[$method_id]['api_keys']['live']['secret'] = sanitize_text_field($body['live_secret_key']);
                ++$integration_updated_count;
            }
        }

        if ($integration_updated_count > 0) {
            $mepr_options->store(false);
        }

        $redirect_url = add_query_arg([
            'page'          => 'memberpress-options',
            'stripe-action' => 'refreshed',
        ], admin_url('admin.php')) . '#mepr-integration';

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Process a request to disconnect
     *
     * @return void
     */
    public function process_disconnect()
    {

        // Security check.
        if (! isset($_GET['_wpnonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'stripe-disconnect')) {
            wp_die(esc_html__('Sorry, the disconnect failed.', 'memberpress'));
        }

        // Make sure we have a method ID.
        if (! isset($_GET['method-id'])) {
            wp_die(esc_html__('Sorry, the disconnect failed.', 'memberpress'));
        }

        // Make sure the user is authorized.
        if (! MeprUtils::is_mepr_admin()) {
            wp_die(esc_html__('Sorry, you don\'t have permission to do this.', 'memberpress'));
        }

        $method_id = sanitize_text_field(wp_unslash($_GET['method-id']));

        $res = $this->disconnect($method_id);

        if (!$res) {
            wp_die(esc_html__('Sorry, the disconnect failed.', 'memberpress'));
        }

        $redirect_url = add_query_arg([
            'page'          => 'memberpress-options',
            'stripe-action' => 'disconnected',
        ], admin_url('admin.php')) . '#mepr-integration';

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Disconnect ALL stripe connected payment methods
     *
     * @param  string $site_uuid  The site UUID.
     * @param  string $site_email The site email.
     * @return void
     */
    public function disconnect_all($site_uuid, $site_email)
    {
        MeprUtils::debug_log('********** IN disconnect_all!');
        $mepr_options = MeprOptions::fetch();
        $pms          = $mepr_options->payment_methods(false);
        foreach ($pms as $method_id => $pm) {
            MeprUtils::debug_log("********** disconnect_all: $method_id");
            if ($pm instanceof MeprStripeGateway && MeprStripeGateway::is_stripe_connect($method_id)) {
                MeprUtils::debug_log("********** disconnect_all: Disconnecting: $method_id");
                $res = $this->disconnect($method_id);
                MeprUtils::debug_log('********** disconnect_all: Disconnection ' . ($res ? 'SUCCESSFUL!' : 'FAILED!'));
            }
        }
    }

    /**
     * Disconnect a payment method
     *
     * @param  string $method_id       The method ID.
     * @param  string $disconnect_type The disconnect type.
     * @return boolean
     */
    public function disconnect($method_id, $disconnect_type = 'full')
    {

        if ($disconnect_type === 'full') {
            // Update connection data.
            $mepr_options            = MeprOptions::fetch();
            $integ                   = $mepr_options->integrations[$method_id];
            $integ['connect_status'] = 'disconnected';
            unset($integ['service_account_id']);
            unset($integ['service_account_name']);

            $mepr_options->integrations[$method_id] = $integ;
            $mepr_options->store(false);
        }

        $site_uuid = get_option('mepr_authenticator_site_uuid');

        // Attempt to disconnect at the service.
        $payload = [
            'method_id' => $method_id,
            'site_uuid' => $site_uuid,
        ];

        try {
            $jwt = MeprAuthenticatorCtrl::generate_jwt($payload);
        } catch (MeprMissingSecretTokenException $e) {
            MeprUtils::debug_log("MeprStripeConnectCtrl::disconnect: {$e->getMessage()} for [$method_id]");

            return false;
        }

        // Send request to Connect service.
        $response = wp_remote_request(MEPR_STRIPE_SERVICE_URL . "/api/disconnect/{$method_id}", [
            'method'  => 'DELETE',
            'headers' => MeprUtils::jwt_header($jwt, MEPR_STRIPE_SERVICE_DOMAIN),
        ]);

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (! isset($body['connect_status']) || 'disconnected' !== $body['connect_status']) {
            return false;
        }

        return true;
    }

    /**
     * Create a new payment method before redirection to Stripe Connect
     */
    public function create_new_payment_method()
    {
        check_ajax_referer('new-stripe-connect', 'security');

        // Make sure the user is authorized.
        if (! MeprUtils::is_mepr_admin()) {
            wp_send_json_error(__('Sorry, you don\'t have permission to do this.', 'memberpress'), 403);
        }

        // Left encoded for parse_str(): decoding it first splits values holding & and turns + into a space.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
        $form_data = is_string($_POST['form_data'] ?? null) ? wp_unslash($_POST['form_data']) : '';

        $pm = [];
        parse_str($form_data, $pm);

        if (! isset($pm['mepr-integrations']) || ! is_array($pm['mepr-integrations'])) {
            wp_send_json_error(__('Sorry, the payment method data was invalid.', 'memberpress'), 400);
        }

        $mepr_options               = MeprOptions::fetch();
        $integrations               = map_deep($pm['mepr-integrations'], 'sanitize_text_field');
        $mepr_options->integrations = array_merge($mepr_options->integrations, $integrations);
        $mepr_options->store(false);

        wp_send_json([
            'status'  => 'success',
            'message' => __('You successfully stored a new payment method yo.', 'memberpress'),
        ]);
    }

    /**
     * When connected payment method is deleted, it should be disconnected.
     *
     * @param  array $params The params.
     * @return void
     */
    public function disconnect_deleted_methods($params)
    {
        $mepr_options = MeprOptions::fetch();

        // Bail early if no payment methods have been deleted.
        if (empty($params['mepr_deleted_payment_methods'])) {
            return;
        }

        foreach ($params['mepr_deleted_payment_methods'] as $method_id) {
            if (empty($mepr_options->integrations[$method_id])) {
                continue;
            }

            $integ = $mepr_options->integrations[$method_id];

            if ($integ['gateway'] === 'MeprStripeGateway' && MeprStripeGateway::is_stripe_connect($method_id)) {
                $this->disconnect($method_id, 'remote-only');
            }
        }
    }
}
