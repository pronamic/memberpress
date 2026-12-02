<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

require_once(__DIR__ . '/../gateways/MeprAuthorizeAPI.php');
require_once(__DIR__ . '/../gateways/MeprAuthorizeWebhooks.php');

/**
 * Job to retry Authorize.net transactions.
 *
 * @property string $transaction_data JSON-encoded Authorize.net transaction data.
 * @property string $gateway_id The id of the gateway this job belongs to.
 * @property boolean $payment_failed Whether this job is for a failed payment (true), or a successful one (false).
 */
class MeprAuthorizeRetryJob extends MeprBaseJob
{
    /**
     * Perform this job.
     *
     * @throws Exception When subscription data is missing or Authorize.net API request fails.
     */
    public function perform()
    {
        $last_transaction = json_decode($this->transaction_data);
        $settings         = $this->gateway_settings();
        $authorize_api    = new MeprAuthorizeAPI($settings);
        $auth_transaction = $authorize_api->get_transaction_details($last_transaction->transId);

        if (is_object($auth_transaction)) {
            if (!isset($auth_transaction->transaction->subscription)) {
                throw new Exception(esc_html__('No subscription data available', 'memberpress'));
            } else {
                $auth_webhook = new MeprAuthorizeWebhooks($settings);

                if ($this->payment_failed) {
                    $auth_webhook->record_payment_failure($auth_transaction->transaction, false);
                } else {
                    $auth_webhook->record_subscription_payment($auth_transaction->transaction, false);
                }
            }
        } else {
            throw new Exception(esc_html__('There was a problem with the Authorize.net API request.', 'memberpress'));
        }
    }

    /**
     * The settings of the gateway this job belongs to.
     *
     * The job stores only the gateway's id and reads the settings when it runs,
     * so the queue never holds the API credentials. Settings carried on the job
     * itself are honored too, so a job already queued still runs.
     *
     * @return object The gateway settings.
     * @throws Exception When the gateway is no longer configured.
     */
    private function gateway_settings(): object
    {
        if (!empty($this->gateway_id)) {
            $payment_method = MeprOptions::fetch()->payment_method($this->gateway_id);

            if (is_object($payment_method) && isset($payment_method->settings)) {
                return (object) $payment_method->settings;
            }
        } elseif (!empty($this->gateway_settings)) {
            return (object) $this->gateway_settings;
        }

        throw new Exception(wp_kses(__('The payment gateway is no longer configured.', 'memberpress'), []));
    }
}
