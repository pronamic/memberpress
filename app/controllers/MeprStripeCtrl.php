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
        add_filter('mepr_gateway_action_remote_state', [$this, 'remote_subscription_state'], 10, 5);
        add_filter('mepr_gateway_action_refund_attempted', [$this, 'remote_refund_attempted'], 10, 4);
    }

    /**
     * Reads the Stripe state of a subscription for a cancel or suspend retried by a gateway action.
     *
     * A subscription Stripe no longer has, or has cancelled, is the state either action leads to. A subscription
     * Stripe holds as paused is suspended. Any other status is reported as active, so the action writes again.
     * A subscription that is not a Stripe subscription object has no remote reader.
     *
     * For a stale resume it reads the customer's subscriptions created after the earlier attempt was sent. None
     * found is reported as suspended, so the resume writes again; any other result is a failed read.
     *
     * @param string|false|null    $state  The state read so far.
     * @param string               $action The gateway action: cancel, suspend or resume.
     * @param MeprSubscription     $sub    The subscription.
     * @param object               $pm     The gateway of the subscription.
     * @param array<string, mixed> $marker The marker of the earlier attempt.
     *
     * @return string|false|null The canonical status, false when the read failed, or null when this is not a Stripe subscription.
     */
    public function remote_subscription_state($state, $action, $sub, $pm, $marker = [])
    {
        if (null === $state && 'resume' === $action && $pm instanceof MeprStripeGateway) {
            return $this->created_since($sub, $pm, (int) ($marker['sent_at'] ?? 0));
        }

        if (null !== $state || !$pm instanceof MeprStripeGateway || 0 !== strpos((string) $sub->subscr_id, 'sub_')) {
            return $state;
        }

        $target = 'suspend' === $action ? MeprSubscription::$suspended_str : MeprSubscription::$cancelled_str;

        try {
            $status = (string) ($pm->retrieve_subscription($sub->subscr_id)->status ?? '');
        } catch (MeprRemoteException $e) {
            return 'resource_missing' === $e->get_error_code() ? $target : false;
        } catch (MeprHttpException $e) {
            return false;
        }

        if ('canceled' === $status) {
            return $target;
        }

        return 'paused' === $status ? MeprSubscription::$suspended_str : MeprSubscription::$active_str;
    }

    /**
     * Reads Stripe for the earlier refund attempt of a transaction.
     *
     * The earlier attempt sent its marker key as refund metadata, so only a refund carrying it counts.
     *
     * @param boolean|null         $attempted Whether the attempt was found so far.
     * @param MeprTransaction      $txn       The transaction.
     * @param array<string, mixed> $marker    The marker of the earlier attempt.
     * @param object               $pm        The gateway of the transaction.
     *
     * @return boolean|null False when no refund carries the key, true when one does, null when the read failed or is not possible.
     */
    public function remote_refund_attempted($attempted, $txn, $marker, $pm)
    {
        if (null !== $attempted || !$pm instanceof MeprStripeGateway) {
            return $attempted;
        }

        $param = preg_match('/^(pi_[A-Za-z0-9]+)/', (string) $txn->trans_num, $match) ? 'payment_intent' : 'charge';
        $id    = $match[1] ?? (string) $txn->trans_num;

        if ($txn->order_id && $txn->is_cart_order()) {
            $param = 'payment_intent';
            $id    = MeprCartCheckoutService::line_payment_intent_id(
                (string) $txn->trans_num,
                (string) (new MeprOrder((int) $txn->order_id))->get_meta('_mepr_cart_payment_intent_id', true)
            );

            if ('' === $id) {
                return null;
            }
        }

        try {
            $refunds = (array) $pm->send_stripe_request('refunds', [
                $param  => $id,
                'limit' => '100',
            ], 'get');
        } catch (MeprRemoteException | MeprHttpException $e) {
            return null;
        }

        // Only a complete refund list can rule the earlier attempt out.
        if (!isset($refunds['data'], $refunds['has_more']) || !is_array($refunds['data'])) {
            return null;
        }

        foreach ($refunds['data'] as $refund) {
            if (($refund['metadata']['mepr_marker'] ?? null) === ($marker['key'] ?? '')) {
                return true;
            }
        }

        return empty($refunds['has_more']) ? false : null;
    }

    /**
     * Reads the customer's Stripe subscriptions created after a resume was first sent.
     *
     * @param MeprSubscription  $sub     The subscription being resumed.
     * @param MeprStripeGateway $pm      The gateway of the subscription.
     * @param integer           $sent_at The Unix time the earlier attempt was first sent.
     *
     * @return string|false Suspended when none exists, false when one exists or the read failed.
     */
    private function created_since(MeprSubscription $sub, MeprStripeGateway $pm, int $sent_at)
    {
        $customer_id = $sub->user()->get_stripe_customer_id($pm->get_meta_gateway_id());

        if (!is_string($customer_id) || '' === $customer_id) {
            return false;
        }

        try {
            $found = (array) $pm->send_stripe_request('subscriptions', [
                'customer' => $customer_id,
                'status'   => 'all',
                'created'  => ['gte' => $sent_at],
                'limit'    => '1',
            ], 'get');
        } catch (MeprRemoteException | MeprHttpException $e) {
            return false;
        }

        return isset($found['data']) && [] === $found['data'] ? MeprSubscription::$suspended_str : false;
    }

    /**
     * Handle the Ajax request to create a SetupIntent for updating the payment method for a subscription.
     *
     * When the subscription Update form shows address fields, the posted address is validated and, if it
     * changed, saved to the member's profile first. Answers `{client_secret, address_saved}` on success and
     * `{message, address_saved}` or `{errors, address_saved}` on failure, where `address_saved` says whether
     * the address was saved before the failure.
     */
    public function create_account_setup_intent()
    {
        $subscription_id = isset($_POST['subscription_id']) && is_numeric($_POST['subscription_id']) ? (int) $_POST['subscription_id'] : 0;

        if (empty($subscription_id)) {
            self::send_error(__('Bad request', 'memberpress'));
        }

        if (!is_user_logged_in()) {
            self::send_error(__('Sorry, you must be logged in to do this.', 'memberpress'));
        }

        if (!check_ajax_referer('mepr_process_update_account_form', '_mepr_nonce', false)) {
            self::send_error(__('Security check failed.', 'memberpress'));
        }

        $sub = new MeprSubscription($subscription_id);

        if (!($sub->id > 0)) {
            self::send_error(__('Subscription not found', 'memberpress'));
        }

        $usr = $sub->user();

        if ($usr->ID !== get_current_user_id()) {
            self::send_error(__('This subscription is for another user.', 'memberpress'));
        }

        $pm = $sub->payment_method();

        if (!($pm instanceof MeprStripeGateway)) {
            self::send_error(__('Invalid payment gateway', 'memberpress'));
        }

        $address_saved = false;
        $address       = MeprStripeAddressSource::update_form_shows_address_fields($usr)
            ? self::posted_address()
            : [];

        // A form that posted no address fields (a filter removed them) leaves the profile alone.
        if ($address !== []) {
            $errors = self::update_form_address_errors($usr, $address);

            if (!empty($errors)) {
                self::send_errors($errors);
            }

            if (self::address_changed($usr, $address)) {
                MeprUsersCtrl::save_extra_profile_fields($usr->ID, true, false, false, array_keys($address));
                $address_saved = true;
            }
        }

        try {
            if (strpos($sub->subscr_id, 'sub_') === 0) {
                $subscription = $pm->retrieve_subscription($sub->subscr_id);

                // The end-of-request address sync reaches only the Customers saved for the member, so a newly saved
                // Customer is synced too, even when this request left the address unchanged.
                if ($pm->remember_subscription_customer($usr, $sub, $subscription)) {
                    MeprUsersCtrl::mark_billing_sync_needed($usr->ID);
                }
            } else {
                $subscription = $pm->get_customer_subscription($sub->subscr_id);
            }

            $setup_intent = $pm->create_update_setup_intent(
                $subscription->customer,
                (float) $sub->total,
                (float) $sub->total,
                $pm->subscription_currency($sub)
            );
        } catch (Exception $e) {
            self::send_error($e->getMessage(), $address_saved);
        }

        wp_send_json_success([
            'client_secret' => $setup_intent->client_secret,
            'address_saved' => $address_saved,
        ]);
    }

    /**
     * Answer the setup-intent request with an error message.
     *
     * @param  string  $message       The error message.
     * @param  boolean $address_saved Whether the member's address was saved before the error.
     * @return void
     */
    private static function send_error(string $message, bool $address_saved = false): void
    {
        wp_send_json_error([
            'message'       => $message,
            'address_saved' => $address_saved,
        ]);
    }

    /**
     * Answer the setup-intent request with the address validation errors. Nothing
     * was saved.
     *
     * @param  array<string, string> $errors The error messages, keyed by field key.
     * @return void
     */
    private static function send_errors(array $errors): void
    {
        wp_send_json_error([
            'errors'        => array_values($errors),
            'address_saved' => false,
        ]);
    }

    /**
     * The address fields posted with the subscription Update form, sanitized as the
     * profile save sanitizes them.
     *
     * Only the address fields actually posted are returned, since the profile save
     * blanks a selected field that is not posted.
     *
     * @return array<string, string> The sanitized values, keyed by field key.
     */
    private static function posted_address(): array
    {
        $address = [];

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- reached only after the setup-intent handler verifies its nonce.
        foreach (MeprOptions::fetch()->address_fields as $line) {
            if (isset($_POST[$line->field_key])) {
                $address[$line->field_key] = sanitize_text_field(wp_unslash($_POST[$line->field_key]));
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return $address;
    }

    /**
     * The errors in the address posted with the subscription Update form.
     *
     * Required lines are checked here as well as by the profile validation, which
     * skips MemberPress admins in admin-ajax requests and validates the address
     * only when its first line is posted.
     *
     * @param  MeprUser              $usr     The member.
     * @param  array<string, string> $address The posted address, from posted_address().
     * @return array<string, string> The error messages, keyed by field key.
     */
    private static function update_form_address_errors(MeprUser $usr, array $address): array
    {
        $errors = [];

        foreach (MeprOptions::fetch()->address_fields as $line) {
            if (empty($line->required) || !isset($address[$line->field_key]) || $address[$line->field_key] !== '') {
                continue;
            }

            if (
                $line->field_key === 'mepr-address-state'
                && in_array($address['mepr-address-country'] ?? '', MeprUtils::get_countries_without_states(), true)
            ) {
                continue;
            }

            $errors[$line->field_key] = sprintf(
                // Translators: %s: field name.
                __('%s is required.', 'memberpress'),
                MeprUtils::decode_emoji(stripslashes($line->field_name))
            );
        }

        return $errors + MeprUsersCtrl::validate_extra_profile_fields(
            null,
            true,
            $usr,
            false,
            false,
            array_keys($address)
        );
    }

    /**
     * Whether the posted address differs from the member's saved address, comparing
     * each line as the profile save would store it.
     *
     * @param  MeprUser              $usr     The member.
     * @param  array<string, string> $address The posted address, from posted_address().
     * @return boolean
     */
    private static function address_changed(MeprUser $usr, array $address): bool
    {
        foreach ($address as $key => $value) {
            // The profile save stores a line of "0" as an empty value.
            $saved_as = $value === '0' ? '' : $value;

            if ($saved_as !== (string) get_user_meta($usr->ID, $key, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Redirects to the account page, keeping the error to show there.
     *
     * When the Update form saved the member's address before the payment method
     * was set up, the error is followed by a line saying so.
     *
     * @param  string  $message       The error message.
     * @param  string  $return_url    The account page URL to redirect to.
     * @param  boolean $address_saved Whether the Update form saved the address first.
     * @return void
     */
    private function redirect_with_error(
        string $message,
        string $return_url,
        bool $address_saved = false
    ): void {
        $errors = [$message];

        if ($address_saved) {
            $errors[] = MeprStripeGateway::update_form_address_saved_after_redirect_message();
        }

        MeprUtils::wp_redirect(MeprRequestErrors::keep('account', $errors, $return_url));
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

        $address_saved = isset($_GET['address_saved']) && $_GET['address_saved'] === '1';

        $sub = new MeprSubscription($subscription_id);

        if (!($sub->id > 0)) {
            $this->redirect_with_error(__('Subscription not found', 'memberpress'), $return_url, $address_saved);
        }

        $usr = $sub->user();

        if ($usr->ID !== get_current_user_id()) {
            $this->redirect_with_error(
                __('This subscription is for another user.', 'memberpress'),
                $return_url,
                $address_saved
            );
        }

        $pm = $sub->payment_method();

        if (!($pm instanceof MeprStripeGateway)) {
            $this->redirect_with_error(__('Invalid payment gateway', 'memberpress'), $return_url, $address_saved);
        }

        try {
            $setup_intent = $pm->retrieve_setup_intent($setup_intent_id);

            if ($setup_intent->status !== 'succeeded') {
                $this->redirect_with_error(
                    __('The payment setup was unsuccessful, please try another payment method.', 'memberpress'),
                    $return_url,
                    $address_saved
                );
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
            $this->redirect_with_error($e->getMessage(), $return_url, $address_saved);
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
