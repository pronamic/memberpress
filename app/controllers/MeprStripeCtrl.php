<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprStripeCtrl extends MeprBaseCtrl
{
    /**
     * Load hooks for the Stripe payment processing.
     *
     * @return void
     */
    public function load_hooks()
    {
        add_action('wp_ajax_mepr_stripe_create_account_setup_intent', [$this, 'create_account_setup_intent']);
        add_action('wp_ajax_nopriv_mepr_stripe_create_account_setup_intent', [$this, 'create_account_setup_intent']);
        add_action('wp_ajax_mepr_stripe_update_payment_method', [$this, 'update_payment_method']);
        add_action('wp_ajax_nopriv_mepr_stripe_update_payment_method', [$this, 'update_payment_method']);
        add_action('mepr_user_billing_details_changed', [$this, 'sync_customer_billing_details']);
        add_action('mepr_stripe_record_sub_payment', [$this, 'update_charge_metadata']);
    }

    /**
     * Handle the Ajax request to create a SetupIntent for updating the payment method for a subscription
     */
    public function create_account_setup_intent()
    {
        $subscription_id = isset($_POST['subscription_id']) && is_numeric($_POST['subscription_id']) ? (int) $_POST['subscription_id'] : 0;

        if (empty($subscription_id)) {
            wp_send_json_error(__('Bad request', 'memberpress'));
        }

        if (!is_user_logged_in()) {
            wp_send_json_error(__('Sorry, you must be logged in to do this.', 'memberpress'));
        }

        if (!check_ajax_referer('mepr_process_update_account_form', '_mepr_nonce', false)) {
            wp_send_json_error(__('Security check failed.', 'memberpress'));
        }

        $sub = new MeprSubscription($subscription_id);

        if (!($sub instanceof MeprSubscription)) {
            wp_send_json_error(__('Subscription not found', 'memberpress'));
        }

        $usr = $sub->user();

        if ($usr->ID !== get_current_user_id()) {
            wp_send_json_error(__('This subscription is for another user.', 'memberpress'));
        }

        $pm = $sub->payment_method();

        if (!($pm instanceof MeprStripeGateway)) {
            wp_send_json_error(__('Invalid payment gateway', 'memberpress'));
        }

        try {
            if (strpos($sub->subscr_id, 'sub_') === 0) {
                $subscription = $pm->retrieve_subscription($sub->subscr_id);
            } else {
                $subscription = $pm->get_customer_subscription($sub->subscr_id);
            }

            $setup_intent = $pm->create_update_setup_intent(
                $subscription->customer,
                (float) $sub->total,
                (float) $sub->total,
                $pm->subscription_currency($sub)
            );

            wp_send_json_success($setup_intent->client_secret);
        } catch (Exception $e) {
            wp_send_json_error($e->getMessage());
        }
    }

    /**
     * Redirects to the account page, keeping the error to show there.
     *
     * @param  string $message    The error message.
     * @param  string $return_url The account page URL to redirect to.
     * @return void
     */
    private function redirect_with_error(string $message, string $return_url): void
    {
        MeprUtils::wp_redirect(MeprRequestErrors::keep('account', [$message], $return_url));
    }

    /**
     * Handle the request to update the payment method for a subscription
     */
    public function update_payment_method()
    {
        $mepr_options = MeprOptions::fetch();

        $subscription_id = isset($_GET['subscription_id']) && is_numeric($_GET['subscription_id']) ? (int) $_GET['subscription_id'] : 0;
        $setup_intent_id = isset($_GET['setup_intent']) ? sanitize_text_field(wp_unslash($_GET['setup_intent'])) : '';
        $nonce           = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : '';

        $return_url = add_query_arg([
            'action' => 'update',
            'sub'    => $subscription_id,
        ], $mepr_options->account_page_url());

        /*
         * Requests that are malformed or not logged in redirect without a message,
         * so an unauthenticated caller cannot make the server store anything.
         */
        if (empty($subscription_id) || empty($setup_intent_id) || !is_user_logged_in()) {
            MeprUtils::wp_redirect($return_url);
        }

        if (!wp_verify_nonce($nonce, 'mepr_process_update_account_form')) {
            $this->redirect_with_error(__('Security check failed.', 'memberpress'), $return_url);
        }

        $sub = new MeprSubscription($subscription_id);

        if (!($sub->id > 0)) {
            $this->redirect_with_error(__('Subscription not found', 'memberpress'), $return_url);
        }

        $usr = $sub->user();

        if ($usr->ID !== get_current_user_id()) {
            $this->redirect_with_error(__('This subscription is for another user.', 'memberpress'), $return_url);
        }

        $pm = $sub->payment_method();

        if (!($pm instanceof MeprStripeGateway)) {
            $this->redirect_with_error(__('Invalid payment gateway', 'memberpress'), $return_url);
        }

        try {
            $setup_intent = $pm->retrieve_setup_intent($setup_intent_id);

            if ($setup_intent->status !== 'succeeded') {
                $this->redirect_with_error(__('The payment setup was unsuccessful, please try another payment method.', 'memberpress'), $return_url);
            }

            $subscription = $pm->update_subscription_payment_method($sub, $usr, (object) $setup_intent->payment_method);

            if ($subscription->latest_invoice && $subscription->latest_invoice['status'] === 'open') {
                try {
                    $pm->retry_invoice_payment($subscription->latest_invoice['id']);
                } catch (Exception $e) {
                    // Ignore.
                }
            }

            MeprUtils::wp_redirect(add_query_arg(['message' => urlencode(__('Your account information was successfully updated.', 'memberpress'))], $return_url));
        } catch (Exception $e) {
            $this->redirect_with_error($e->getMessage(), $return_url);
        }
    }

    /**
     * Sync the Stripe Customer's billing details when the member's profile is saved
     * on the Account page or in the admin profile, or their email or VAT details
     * change.
     *
     * This pushes the current billing details via update_customer() to every
     * Stripe customer the member has, on each Stripe gateway and in each
     * currency, keeping each Stripe Customer aligned with MemberPress. The details
     * include the address and, when Stripe Tax is on, immediate location
     * validation, so a member who fixes an address-validation failure prompts
     * Stripe to re-validate it. Best-effort: a rejected address leaves the
     * saved profile intact, and Stripe re-notifies on the next finalization
     * attempt.
     *
     * @param MeprUser $user The user whose billing details were saved or changed.
     */
    public function sync_customer_billing_details(MeprUser $user)
    {
        foreach (MeprOptions::fetch()->payment_methods(false) as $payment_method) {
            if (!$payment_method instanceof MeprStripeGateway) {
                continue;
            }

            foreach ($user->get_stripe_customer_ids($payment_method->get_meta_gateway_id()) as $customer_id) {
                try {
                    $payment_method->update_customer($customer_id, $user);
                } catch (MeprHttpException $exception) {
                    // The request got no response from Stripe (a connection failure
                    // or timeout), and the gateway's other customers share the same
                    // endpoint, so skip them rather than wait out the same failure
                    // for each one.
                    $this->log_billing_sync_failure($payment_method, $customer_id, $user, $exception);
                    break;
                } catch (Exception $exception) {
                    // The full payload is atomic on Stripe's side, so an
                    // unvalidatable address rejects the whole update and would
                    // take an email change down with it. Receipts and dunning
                    // follow the customer email, so retry that field alone; the
                    // saved profile stays intact and Stripe re-notifies about
                    // the address on the next finalization attempt.
                    try {
                        $payment_method->send_stripe_request("customers/$customer_id", ['email' => $user->user_email]);
                    } catch (Exception $retry_exception) {
                        // Best-effort like the full sync; the failure below
                        // records the gateway, customer and member for diagnosis.
                    }

                    $this->log_billing_sync_failure($payment_method, $customer_id, $user, $exception);
                }
            }
        }
    }

    /**
     * Log a failed billing-details sync for one Stripe customer.
     *
     * @param MeprStripeGateway $payment_method The gateway the customer belongs to.
     * @param string            $customer_id    The Stripe Customer ID.
     * @param MeprUser          $user           The member being synced.
     * @param Exception         $exception      The failure.
     */
    private function log_billing_sync_failure(
        MeprStripeGateway $payment_method,
        string $customer_id,
        MeprUser $user,
        Exception $exception
    ): void {
        MeprUtils::debug_log(sprintf(
            'Stripe billing-details sync failed: %s',
            wp_json_encode([
                'gateway_id'  => $payment_method->id,
                'customer_id' => $customer_id,
                'user_id'     => $user->ID,
                'message'     => $exception->getMessage(),
            ])
        ));
    }

    /**
     * Updates the metadata of a charge associated with the given transaction.
     *
     * @param MeprTransaction $txn The transaction for which the charge metadata needs to be updated.
     *
     * @return void
     */
    public function update_charge_metadata(MeprTransaction $txn)
    {
        $pm = $txn->payment_method();

        if ($pm instanceof MeprStripeGateway) {
            $pm->update_charge_metadata($txn);
        }
    }
}
