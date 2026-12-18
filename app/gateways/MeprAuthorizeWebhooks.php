<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

require_once(__DIR__ . '/MeprAuthorizeAPI.php');
require_once(__DIR__ . '/../jobs/MeprAuthorizeRetryJob.php');

class MeprAuthorizeWebhooks
{
    /**
     * The gateway settings.
     *
     * @var object
     */
    private $gateway_settings;
    /**
     * The HTTP client for Authorize.net profile.
     *
     * @var MeprAuthorizeAPI|MeprArtificialAuthorizeNetProfileHttpClient
     */
    private $authorize_api;

    /**
     * Constructor for the MeprAuthorizeWebhooks class.
     *
     * @param object                                                            $gateway_settings The gateway settings.
     * @param MeprAuthorizeAPI|MeprArtificialAuthorizeNetProfileHttpClient|null $authorize_api    Optional. The HTTP client for Authorize.net profile.
     */
    public function __construct($gateway_settings, $authorize_api = null)
    {
        $this->gateway_settings = $gateway_settings;
        // This allows me to pass in a mock API for tests.
        $this->authorize_api = isset($authorize_api) ? $authorize_api : new MeprAuthorizeAPI($gateway_settings);
    }

    /**
     * Validate and process select Authorize.net webhooks
     *
     * @throws MeprGatewayException When webhook validation fails or processing encounters an error.
     * @return object|false MeprTransaction or false
     */
    public function process_webhook()
    {
        $request_body = $this->get_input_stream();
        MeprUtils::debug_log('Authorize.net Webhook Received ' . $request_body);
        if ($this->validate_webhook($request_body)) {
            MeprUtils::debug_log('Authorize.net Validate Webhook Passed');
            $request_json = json_decode($request_body);
            if ($request_json && preg_match('/^net.authorize.payment/', $request_json->eventType)) {
                MeprUtils::debug_log('Authorize.net Valid eventType');
                $auth_transaction = $this->authorize_api->get_transaction_details($request_json->payload->id);
                if ($auth_transaction && $auth_transaction !== '') {
                    MeprUtils::debug_log('Authorize.net auth_transaction: ', [$auth_transaction]);
                    switch ($request_json->eventType) {
                        case 'net.authorize.payment.authcapture.created':
                        case 'net.authorize.payment.capture.created':
                        case 'net.authorize.payment.fraud.approved':
                            if ($request_json->payload->responseCode > 1) {
                                return $this->record_payment_failure($auth_transaction->transaction);
                            } else {
                                return $this->record_subscription_payment($auth_transaction->transaction);
                            }
                        case 'net.authorize.payment.refund.created':
                            return $this->record_refund($auth_transaction->transaction);
                        case 'net.authorize.payment.fraud.declined':
                            return $this->record_payment_failure($auth_transaction->transaction);
                        default:
                              MeprUtils::debug_log('Authorize.net Webhook not processed: ' . $request_json->eventType);
                    }
                } else {
                    // Transaction details are null.
                    throw new MeprGatewayException(esc_html__('MeprAuthorizeAPI Error: Unable to retrieve transaction details. Check your logs for errors.', 'memberpress'));
                }
            } elseif ($request_json && $request_json->eventType === 'net.authorize.customer.subscription.failed') {
                MeprUtils::debug_log('Received net.authorize.customer.subscription.failed eventType');
                $auth_transaction = $this->authorize_api->get_transaction_details($request_json->payload->transactionDetails->transId);

                if (is_object($auth_transaction)) {
                    MeprUtils::debug_log('Authorize.net auth_transaction: ', [$auth_transaction]);
                    return $this->record_payment_failure($auth_transaction->transaction);
                }
            }
        } else {
            throw new MeprGatewayException(esc_html__('This is not a valid Webhook! Check your settings.', 'memberpress'));
        }

        return false;
    }

    /**
     * Get the raw HTTP request body from the input stream.
     *
     * @return string The raw HTTP request body.
     */
    public function get_input_stream()
    {
        return file_get_contents('php://input');
    }

    /**
     * Validate the webhook signature from Authorize.net
     *
     * @param  string $request_body Raw HTTP request body.
     * @return boolean
     */
    private function validate_webhook($request_body)
    {
        if (isset($_SERVER['HTTP_X_ANET_SIGNATURE'])) {
            $webhook_signature = strtoupper(explode('=', sanitize_text_field(wp_unslash($_SERVER['HTTP_X_ANET_SIGNATURE'])))[1]);
            $hashed_body       = strtoupper(hash_hmac('sha512', $request_body, $this->gateway_settings->signature_key));
            return $webhook_signature === $hashed_body;
        }
        return false;
    }

    /**
     * Handle payment failure webhook notifications (responseCode > 1)
     * Only used for recurring payments through ARB
     * net.authorize.payment.authcapture.created
     * net.authorize.payment.capture.created
     * net.authorize.payment.fraud.approved
     *
     * @param  object  $auth_transaction JSON transaction object.
     * @param  boolean $setup_job        Set to true to enqueue a job to retry if subscription data is not yet available.
     * @return object|false MeprTransaction or false
     */
    public function record_payment_failure($auth_transaction, $setup_job = true)
    {
        if (isset($auth_transaction->transId) and !empty($auth_transaction->transId)) {
            $txn_res = MeprTransaction::get_one_by_trans_num($auth_transaction->transId);

            if (is_object($txn_res) and isset($txn_res->id)) {
                $txn = new MeprTransaction($txn_res->id);

                // A repeat delivery of a failure already recorded is a no-op,
                // otherwise one failed payment would notify the member each
                // time an event about it arrives.
                if ($txn->status === MeprTransaction::$failed_str) {
                    return $txn;
                }

                $txn->status = MeprTransaction::$failed_str;
                $txn->store();
            } elseif (MeprOrder::trans_num_exists((string) $auth_transaction->transId)) {
                // A charge captured at checkout settles rows that carry
                // synthetic numbers, so the lookup above cannot find it; the
                // order carries the capture's own number. Such a charge
                // settles no schedule, so it has no renewal payment to fail.
                return false;
            } elseif (!isset($auth_transaction->subscription->id) && $setup_job) {
                $job                   = new MeprAuthorizeRetryJob();
                $job->gateway_id       = $this->gateway_settings->id;
                $job->transaction_data = json_encode($auth_transaction);
                $job->payment_failed   = true;
                $job->enqueue_in('10m'); // Try again in 10 minutes, then it will retry every 30 minutes after.
                return false;
            } else {
                if (isset($auth_transaction->subscription->id)) {
                    $sub = MeprSubscription::get_one_by_subscr_id($auth_transaction->subscription->id);
                    if ($sub) {
                        $txn = $this->insert_transaction($sub, $auth_transaction, MeprTransaction::$failed_str);

                        $sub->status  = MeprSubscription::$active_str;
                        $sub->gateway = $this->gateway_settings->id;
                        $sub->expire_txns();
                    }
                }
            }

            if (isset($txn) && $txn instanceof MeprTransaction) {
                if (!defined('TESTS_RUNNING')) {
                    MeprUtils::send_failed_txn_notices($txn);
                }

                return $txn;
            }
        }

        return false;
    }

    /**
     * Log data to the authorize-net.log file if debugging is enabled.
     *
     * @param mixed $data The data to log.
     *
     * @return void
     */
    public function log($data)
    {
        MeprUtils::debug_log('', [$data], MeprUtils::protected_log_path('authorize-net.log'));
    }

    /**
     * Handle successful payment webhook notifications (responseCode 1)
     * Only used for recurring payments through ARB
     * net.authorize.payment.authcapture.created
     * net.authorize.payment.capture.created
     * net.authorize.payment.fraud.approved
     *
     * @param  object  $auth_transaction JSON transaction object.
     * @param  boolean $setup_job        Optional. Set to true to enqueue a job to retry if subscription data is not yet available.
     * @return object|false MeprTransaction or false
     */
    public function record_subscription_payment($auth_transaction, $setup_job = true)
    {
        $failed_txn = null;

        // Whether this site has already recorded the transaction is settled
        // first, and from two records, because a transaction it recorded is
        // never a renewal to record again — except a failed row, which is
        // completed in place (below).
        if (!empty($auth_transaction->transId)) {
            $txn = MeprTransaction::get_instance_by_trans_num((string) $auth_transaction->transId);

            if ($txn instanceof MeprTransaction) {
                // A fraud hold and its later approval share the same
                // Authorize.net transaction id. Complete the failed row
                // rather than treating the approval as a redelivery.
                if ($txn->status === MeprTransaction::$failed_str) {
                    $failed_txn = $txn;
                } else {
                    // A repeat delivery of an already-recorded transaction is a no-op,
                    // otherwise webhook redeliveries would create duplicate transactions.
                    return $txn;
                }
            }

            // A charge captured at checkout settles rows that carry synthetic
            // numbers, so the lookup above cannot find it; the order carries
            // the capture's own number. The checkout records those rows, and
            // recording here as well would book the money twice.
            if (MeprOrder::trans_num_exists((string) $auth_transaction->transId)) {
                return false;
            }
        }

        if ($setup_job && !isset($auth_transaction->subscription)) {
            // Enqueue a job to try again in 30 minutes.
            $job                   = new MeprAuthorizeRetryJob();
            $job->gateway_id       = $this->gateway_settings->id;
            $job->transaction_data = json_encode($auth_transaction);
            $job->payment_failed   = false;
            $job->enqueue_in('10m'); // Try again in 10 minutes. Then it will retry every 30 minutes after.
            return false;
        }

        $this->log('New recurring payment came');
        $this->log($auth_transaction);
        $sub = MeprSubscription::get_one_by_subscr_id($auth_transaction->subscription->id);
        if (!$sub) {
            return false;
        }

        if ($failed_txn instanceof MeprTransaction) {
            $txn = $this->complete_failed_transaction($failed_txn, $sub, $auth_transaction);
        } else {
            $txn = $this->insert_transaction($sub, $auth_transaction, MeprTransaction::$complete_str);
        }

        $sub->status   = MeprSubscription::$active_str;
        $sub->cc_last4 = substr($auth_transaction->payment->creditCard->cardNumber, -4); // Don't get the XXXX part of the string.
        $sub->gateway  = $this->gateway_settings->id;
        $sub->store();
        $sub->limit_payment_cycles();

        if (!defined('TESTS_RUNNING')) {
            MeprUtils::send_transaction_receipt_notices($txn);
        }

        return $txn;
    }

    /**
     * Handle payment refund webhook notifications
     * Only used for recurring payments through ARB
     * net.authorize.payment.refund.created
     *
     * @param  object $auth_transaction JSON transaction object.
     * @return object|false MeprTransaction or false
     */
    private function record_refund($auth_transaction)
    {
        $txn_res = MeprTransaction::get_one_by_trans_num($auth_transaction->transId);

        if (!isset($txn_res) or empty($txn_res)) {
            return false;
        }

        /*
         * Wait briefly for the lock so the common case records now, and check the status again inside it.
         * A lock still held after the wait answers 503, and Authorize.net sends the event again.
         */
        return MeprGatewayActionService::synchronized(
            MeprGatewayActionService::refund_locks(new MeprTransaction($txn_res->id)),
            function () use ($txn_res) {
                $txn = new MeprTransaction($txn_res->id);

                if ($txn->status === MeprTransaction::$refunded_str) {
                    return $txn;
                }

                $txn->status      = MeprTransaction::$refunded_str;
                $txn->refunded_at = MeprUtils::db_now();
                $txn->store();

                if (!defined('TESTS_RUNNING')) {
                    MeprUtils::send_refunded_txn_notices($txn);
                }

                return $txn;
            },
            MeprGatewayActionService::WEBHOOK_LOCK_WAIT
        );
    }

    /**
     * Create a MeprTransaction from the Authorize.net transaction
     *
     * @param  object $sub              MeprSubscription.
     * @param  object $auth_transaction AuthorizeNet transaction object.
     * @param  string $status           The status of the transaction.
     * @return object MeprTransaction
     */
    private function insert_transaction($sub, $auth_transaction, $status)
    {
        $first_txn = $sub->first_txn();
        if (!($first_txn instanceof MeprTransaction)) {
            $coupon_id = $sub->coupon_id;
        } else {
            $coupon_id = $first_txn->coupon_id;
        }

        $txn                  = new MeprTransaction();
        $txn->user_id         = $sub->user_id;
        $txn->product_id      = $sub->product_id;
        $txn->coupon_id       = $coupon_id;
        $txn->txn_type        = MeprTransaction::$payment_str;
        $txn->status          = $status;
        $txn->subscription_id = $sub->id;
        $txn->trans_num       = $auth_transaction->transId;
        $txn->gateway         = $this->gateway_settings->id;
        $txn->set_gross(isset($auth_transaction->settleAmount) ? $auth_transaction->settleAmount : $auth_transaction->authAmount);
        $txn->store();

        return $txn;
    }

    /**
     * Complete a transaction previously recorded as failed.
     *
     * A fraud hold and its later approval share the same Authorize.net
     * transaction id, so the approval must update the failed row rather
     * than treat it as a redelivery. expires_at is recomputed the same
     * way MeprTransaction::create() does, because expire_txns() has
     * already set it one day in the past.
     *
     * @param  object $txn              Failed MeprTransaction.
     * @param  object $sub              MeprSubscription.
     * @param  object $auth_transaction AuthorizeNet transaction object.
     * @return object MeprTransaction
     */
    private function complete_failed_transaction($txn, $sub, $auth_transaction)
    {
        $txn->status = MeprTransaction::$complete_str;
        $amount      = isset($auth_transaction->settleAmount)
            ? $auth_transaction->settleAmount
            : $auth_transaction->authAmount;
        $txn->set_gross($amount);

        $expires_at_ts = $sub->get_expires_at(strtotime($txn->created_at));

        if (is_null($expires_at_ts) || empty($expires_at_ts)) {
            $txn->expires_at = MeprUtils::db_lifetime();
        } else {
            $txn->expires_at = MeprUtils::ts_to_mysql_date($expires_at_ts, 'Y-m-d 23:59:59');
        }

        $txn->store();

        return $txn;
    }
}
