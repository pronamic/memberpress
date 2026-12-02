<?php

if (! defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

class MeprArtificialAuthorizeNetProfileHttpClient
{
    /**
     * Whether the client is in test mode.
     *
     * @var boolean
     */
    protected $is_test;
    /**
     * The API endpoint URL.
     *
     * @var string
     */
    protected $endpoint;
    /**
     * The gateway ID.
     *
     * @var string
     */
    protected $gateway_id;
    /**
     * The login name for authentication.
     *
     * @var string
     */
    protected $login_name;
    /**
     * The transaction key for authentication.
     *
     * @var string
     */
    protected $transaction_key;
    /**
     * The cache for the customer profiles.
     *
     * @var array
     */
    protected $cache = [];

    /**
     * Constructor for the MeprArtificialAuthorizeNetProfileHttpClient class.
     *
     * @param boolean $is_test         Whether the client is in test mode.
     * @param string  $endpoint        The API endpoint URL.
     * @param string  $gateway_id      The gateway ID.
     * @param string  $login_name      The login name for authentication.
     * @param string  $transaction_key The transaction key for authentication.
     */
    public function __construct($is_test, $endpoint, $gateway_id, $login_name, $transaction_key)
    {
        $this->is_test         = $is_test;
        $this->endpoint        = $endpoint;
        $this->gateway_id      = $gateway_id;
        $this->login_name      = $login_name;
        $this->transaction_key = $transaction_key;
    }

    /**
     * Processes a refund transaction.
     *
     * @param MeprTransaction $txn The transaction object.
     *
     * @return mixed The transaction number or an error.
     * @throws MeprException If the refund cannot be processed.
     */
    public function refund_transaction($txn)
    {
        // An order's rows are numbered synthetically, because one capture paid
        // for all of them, so the processor has no transaction to credit
        // against and answers about the card instead. Refusing here keeps the
        // reason honest. Refunding the order as a whole is not supported.
        if (strpos((string) $txn->trans_num, 'mi_') === 0) {
            throw new MeprException(wp_kses(__('This payment was part of a multi-item order, so it cannot be refunded on its own.', 'memberpress'), []));
        }

        $product = $txn->product();

        if ($product->is_one_time_payment()) {
            $last4cc = $txn->get_meta('cc_last4', true);
        } else {
            $subscription = $txn->subscription();
            $last4cc      = $subscription->cc_last4;
        }

        $xml = '<createTransactionRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
  <merchantAuthentication>
     <name>' . esc_xml($this->login_name) . '</name>
     <transactionKey>' . esc_xml($this->transaction_key) . '</transactionKey>
  </merchantAuthentication>
  <refId>' . esc_xml($txn->trans_num) . '-refund</refId>
  <transactionRequest>
    <transactionType>refundTransaction</transactionType>
    <amount>' . esc_xml($txn->total) . '</amount>
    <payment>
      <creditCard>
        <cardNumber>' . esc_xml($last4cc) . '</cardNumber>
        <expirationDate>XXXX</expirationDate>
      </creditCard>
    </payment>
    <refTransId>' . esc_xml($txn->trans_num) . '</refTransId>
  </transactionRequest>
</createTransactionRequest>';

        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);
        $response = $this->parse_authnet_response($response);

        if (
            isset($response['messages']['resultCode'])
            && $response['messages']['resultCode'] === 'Ok'
        ) {
            $trans_num = $response['transactionResponse']['transId'];

            return $trans_num;
        }

        // SimpleXML collapses a single <error> or <message> and expands
        // repeated ones, so the reasons are gathered from both shapes and from
        // both levels: the transaction's own errors first, then the request's
        // messages. Only a response that explains nothing falls back to our own
        // message, which must not guess at a cause.
        $errors  = $response['transactionResponse']['errors']['error'] ?? [];
        $errors  = isset($errors['errorText']) ? [$errors] : (array) $errors;
        $reasons = array_filter(array_column($errors, 'errorText'));

        if (empty($reasons)) {
            $messages = $response['messages']['message'] ?? [];
            $messages = isset($messages['code']) ? [$messages] : (array) $messages;
            $reasons  = array_filter(array_column($messages, 'text'));
        }

        if (!empty($reasons)) {
            throw new MeprException(implode(' ', $reasons)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- remote API text, escaped where it is output.
        }

        throw new MeprException(wp_kses(__('The payment could not be refunded. Check the gateway logs for the reason.', 'memberpress'), []));
    }

    /**
     * Captures a payment from the customer's payment profile.
     *
     * @param array           $authorize_net_customer The resolved customer, as
     *                                                `{ customerProfileId, customerPaymentProfileId }`.
     * @param MeprTransaction $txn                    The order's primary transaction, for request context.
     * @param float           $amount                 The amount to capture.
     * @param string|null     $cvc_code               The CVC code for the card.
     *
     * @return array{trans_num:string,card:array{last4:string}} The capture's
     *               transaction number and the card it charged.
     * @throws MeprException If the charge cannot be processed.
     */
    public function charge_customer($authorize_net_customer, $txn, $amount, $cvc_code = null)
    {
        if (empty($authorize_net_customer['customerPaymentProfileId'])) {
            throw new MeprException(esc_html__('Profile does not have a payment source', 'memberpress'));
        }

        $customer_ip   = filter_var(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''), FILTER_VALIDATE_IP);
        $product_title = $txn->product()->post_title ?? '';

        $xml = '<createTransactionRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
    <merchantAuthentication>
     <name>' . esc_xml($this->login_name) . '</name>
     <transactionKey>' . esc_xml($this->transaction_key) . '</transactionKey>
    </merchantAuthentication>
    <refId>' . esc_xml($txn->id) . '</refId>
    <transactionRequest>
        <transactionType>authCaptureTransaction</transactionType>
        <amount>' . esc_xml(MeprUtils::format_float((float) $amount)) . '</amount>
        <profile>
           <customerProfileId>' . esc_xml($authorize_net_customer['customerProfileId']) . '</customerProfileId>
          <paymentProfile>
            <paymentProfileId>' . esc_xml($authorize_net_customer['customerPaymentProfileId']) . '</paymentProfileId>'
            . ($cvc_code ? '<cardCode>' . esc_xml($cvc_code) . '</cardCode>' : '') .
          '</paymentProfile>
        </profile>' .
        ($product_title ? '<order><description>' . esc_xml($product_title) . '</description></order>' : '') .
        '<poNumber>' . esc_xml($txn->id) . '</poNumber>
        <customer>
            <id>' . esc_xml($authorize_net_customer['customerProfileId']) . '</id>
        </customer>' .
        ($customer_ip ? '<customerIP>' . esc_xml($customer_ip) . '</customerIP>' : '') . '
        <authorizationIndicatorType>
            <authorizationIndicator>final</authorizationIndicator>
        </authorizationIndicatorType>
    </transactionRequest>
</createTransactionRequest>';

        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);
        $response = $this->parse_authnet_response($response);

        if (
            isset($response['messages']['resultCode'])
            && $response['messages']['resultCode'] === 'Ok'
            && (int) $response['transactionResponse']['responseCode'] === 1
            && ! isset($response['transactionResponse']['errors'])
        ) {
            $last4 = substr($response['transactionResponse']['accountNumber'], - 4);

            $txn->update_meta('cc_last4', $last4);

            // The card rides back with the number, in the shape the recorders
            // take, so the subscriptions this capture paid for can carry the
            // card that paid them. The capture response is the only place the
            // charged card is named.
            return [
                'trans_num' => $response['transactionResponse']['transId'],
                'card'      => ['last4' => $last4],
            ];
        } else {
            if (isset($response['transactionResponse']['errors']['error']['errorText'])) {
                throw new MeprException(esc_html($response['transactionResponse']['errors']['error']['errorText']));
            }

            throw new MeprException(esc_html__('Can not complete the payment.', 'memberpress'));
        }
    }

    /**
     * Creates a customer payment profile.
     *
     * @param MeprUser $user                  The purchasing user.
     * @param array    $authorizenet_customer The Authorize.net customer profile data.
     * @param string   $data_value            The data value for the payment profile.
     * @param string   $data_desc             The data descriptor for the payment profile.
     *
     * @return string|null The customer payment profile ID or null on failure.
     */
    public function create_customer_payment_profile($user, $authorizenet_customer, $data_value, $data_desc)
    {
        if (empty($data_value) || empty($data_desc)) {
            return null;
        }

        $address = [
            'line1'       => get_user_meta($user->ID, 'mepr-address-one', true),
            'line2'       => get_user_meta($user->ID, 'mepr-address-two', true),
            'city'        => get_user_meta($user->ID, 'mepr-address-city', true),
            'state'       => get_user_meta($user->ID, 'mepr-address-state', true),
            'country'     => get_user_meta($user->ID, 'mepr-address-country', true),
            'postal_code' => get_user_meta($user->ID, 'mepr-address-zip', true),
        ];
        // A recurring schedule is refused (E00014) against a payment profile
        // with no bill-to name, so a site that collects none sends a
        // placeholder, exactly as create_customer_profile() does.
        $first_name = empty($user->first_name) ? 'Customer' : $user->first_name;
        $last_name  = empty($user->last_name) ? 'Customer' : $user->last_name;

        $xml     = '<createCustomerPaymentProfileRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
    <merchantAuthentication>
        <name>' . esc_xml($this->login_name) . '</name>
        <transactionKey>' . esc_xml($this->transaction_key) . '</transactionKey>
    </merchantAuthentication>
    <customerProfileId>' . esc_xml($authorizenet_customer['customerProfileId']) . '</customerProfileId>
    <paymentProfile>
        <billTo>
          <firstName>' . esc_xml($first_name) . '</firstName>
          <lastName>' . esc_xml($last_name) . '</lastName>
          <company></company>
          <address>' . esc_xml($address['line1']) . '</address>
          <city>' . esc_xml($address['city']) . '</city>
          <state>' . esc_xml($address['state']) . '</state>
          <zip>' . esc_xml($address['postal_code']) . '</zip>
          <country>' . esc_xml($address['country']) . '</country>
        </billTo>
        <payment>
          <opaqueData>
            <dataDescriptor>' . esc_xml($data_desc) . '</dataDescriptor>
            <dataValue>' . esc_xml($data_value) . '</dataValue>
          </opaqueData>
         </payment>
        <defaultPaymentProfile>true</defaultPaymentProfile>
    </paymentProfile>
</createCustomerPaymentProfileRequest>';

        $cache_key = md5(serialize($xml));

        if (isset($this->cache[ $cache_key ])) {
            return $this->cache[ $cache_key ];
        }

        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);
        $response = $this->parse_authnet_response($response);

        // SimpleXML collapses a single <message> and expands repeated ones, so
        // the codes are gathered from both shapes.
        $messages = $response['messages']['message'] ?? [];
        $messages = isset($messages['code']) ? [$messages] : (array) $messages;
        $codes    = array_column($messages, 'code');
        $resolved = isset($response['customerPaymentProfileId']) ? (string) $response['customerPaymentProfileId'] : '';
        $stored   = isset($response['messages']['resultCode']) && $response['messages']['resultCode'] === 'Ok';

        // Authorize.net answers with the payment profile id both when it stores
        // the card and when this customer already has the card stored (E00039),
        // and those are the two outcomes that yield a card to charge. The id's
        // presence is the signal; the accompanying message text is wording
        // rather than contract, so it is not matched on.
        if ($resolved !== '' && ($stored || in_array('E00039', $codes, true))) {
            $this->cache[ $cache_key ] = $resolved;

            return $resolved;
        }

        $this->cache[ $cache_key ] = null;

        return null;
    }

    /**
     * Cancels a subscription.
     *
     * @param string $subscription_id The ID of the subscription to cancel.
     *
     * @return string The subscription ID.
     * @throws MeprException If the subscription cannot be canceled.
     */
    public function cancel_subscription($subscription_id)
    {
        $xml = '<ARBCancelSubscriptionRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
    <merchantAuthentication>
        <name>' . esc_xml($this->login_name) . '</name>
        <transactionKey>' . esc_xml($this->transaction_key) . '</transactionKey>
    </merchantAuthentication>
    <refId>' . esc_xml($subscription_id) . '-cancel</refId>
    <subscriptionId>' . esc_xml($subscription_id) . '</subscriptionId>
</ARBCancelSubscriptionRequest>';

        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);
        $response = $this->parse_authnet_response($response);

        if (isset($response['messages']['resultCode']) && $response['messages']['resultCode'] === 'Ok') {
            return $subscription_id;
        } else {
            throw new MeprException(esc_html__('Can not cancel subscription', 'memberpress'));
        }
    }

    /**
     * Converts an array to XML.
     *
     * @param  SimpleXMLElement $simple_xml The SimpleXMLElement object.
     * @param  array            $array      The array to convert.
     * @return SimpleXMLElement The updated SimpleXMLElement object.
     */
    public function array2_xml($simple_xml, $array)
    {
        foreach ($array as $key => $item) {
            if (!is_array($item)) {
                $simple_xml->addChild($key, esc_xml($item));
            } else {
                $child = $simple_xml->addChild($key);
                $this->array2_xml($child, $item);
            }
        }
        return $simple_xml;
    }

    /**
     * Updates a subscription.
     *
     * @param  array $args The arguments for updating the subscription.
     * @return mixed The response from the API.
     * @throws MeprException If the subscription cannot be updated.
     */
    public function update_subscription($args)
    {
        $xml_str = '<ARBUpdateSubscriptionRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd"></ARBUpdateSubscriptionRequest>';

        try {
            $simple_xml = new SimpleXMLElement($xml_str, LIBXML_NOWARNING);
        } catch (Exception $e) {
            throw new MeprException(esc_html__('Failed to create XML element for subscription update', 'memberpress'));
        }
        $auth = $simple_xml->addChild('merchantAuthentication');
        $auth->addChild('name', esc_xml($this->login_name));
        $auth->addChild('transactionKey', esc_xml($this->transaction_key));
        $this->array2_xml($simple_xml, $args);
        $xml      = $simple_xml->asXML();
        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);
        $response = $this->parse_authnet_response($response);

        if (isset($response['messages']['resultCode']) && $response['messages']['resultCode'] === 'Ok') {
            return $response;
        } else {
            throw new MeprException(esc_html__('Can not update subscription', 'memberpress'));
        }
    }

    /**
     * Creates an ARB subscription billing the renewals of a subscription
     * whose first period is settled at checkout.
     *
     * @param array            $authorizenet_customer The resolved customer, as
     *                                                `{ customerProfileId, customerPaymentProfileId }`, so the
     *                                                schedule bills the card the capture charged.
     * @param MeprTransaction  $txn                   The subscription's transaction row.
     * @param MeprSubscription $sub                   The subscription object.
     * @param array            $schedule              The schedule to send, computed by the gateway.
     *
     * @return string The subscription ID.
     * @throws MeprException If the subscription cannot be created.
     */
    public function create_subscription_from_customer($authorizenet_customer, $txn, $sub, array $schedule)
    {
        $xml = '<ARBCreateSubscriptionRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
  <merchantAuthentication>
   <name>' . esc_xml($this->login_name) . '</name>
   <transactionKey>' . esc_xml($this->transaction_key) . '</transactionKey>
  </merchantAuthentication>
  <refId>mpsub' . esc_xml($sub->id . '-' . $txn->id) . '</refId>
  <subscription>
    <name>' . esc_xml($sub->product()->post_title) . '</name>
    <paymentSchedule>
      <interval>
        <length>' . esc_xml($schedule['length']) . '</length>
        <unit>' . esc_xml($schedule['unit']) . '</unit>
      </interval>
      <startDate>' . esc_xml($schedule['start_date']) . '</startDate>
      <totalOccurrences>' . esc_xml($schedule['total_occurrences']) . '</totalOccurrences>
    </paymentSchedule>
    <amount>' . esc_xml($schedule['amount']) . '</amount>
    <order>
      <invoiceNumber>' . esc_xml($schedule['invoice_number']) . '</invoiceNumber>
    </order>
    <profile>
      <customerProfileId>' . esc_xml($authorizenet_customer['customerProfileId']) . '</customerProfileId>
      <customerPaymentProfileId>' . esc_xml($authorizenet_customer['customerPaymentProfileId']) . '</customerPaymentProfileId>
    </profile>
  </subscription>
</ARBCreateSubscriptionRequest>';

        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);
        $response = $this->parse_authnet_response($response);

        if (isset($response['subscriptionId'])) {
            return $response['subscriptionId'];
        }

        // SimpleXML collapses a single <message> and expands repeated ones, so
        // the reasons are gathered from both shapes. Authorize.net answers a
        // refused schedule with one message per problem, and reading only the
        // single shape leaves the failure with no reason at all.
        $messages = $response['messages']['message'] ?? [];
        $messages = isset($messages['code']) ? [$messages] : (array) $messages;
        $codes    = array_column($messages, 'code');
        $reasons  = array_filter(array_column($messages, 'text'));

        if (in_array('E00012', $codes, true)) {
            throw new MeprException(esc_html__('You have subscribed to a membership which has the same pricing term. Subscription can not be created with Authorize.net', 'memberpress'));
        }

        throw new MeprException(implode(' ', $reasons)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- remote API text, escaped where it is output.
    }

    /**
     * Creates a customer profile.
     *
     * @param MeprUser $user       The purchasing user.
     * @param string   $data_value The data value for the customer profile.
     * @param string   $data_desc  The data descriptor for the customer profile.
     *
     * @return array|null The response from the API or null on failure.
     * @throws MeprGatewayException If the email is already registered on the gateway.
     */
    public function create_customer_profile($user, $data_value, $data_desc)
    {
        $address = [
            'line1'       => get_user_meta($user->ID, 'mepr-address-one', true),
            'line2'       => get_user_meta($user->ID, 'mepr-address-two', true),
            'city'        => get_user_meta($user->ID, 'mepr-address-city', true),
            'state'       => get_user_meta($user->ID, 'mepr-address-state', true),
            'country'     => get_user_meta($user->ID, 'mepr-address-country', true),
            'postal_code' => get_user_meta($user->ID, 'mepr-address-zip', true),
        ];

        // First name and last name are required for recurring payment so if they are disabled
        // in MP we need a placeholder.
        $first_name = empty($user->first_name) ? 'Customer' : $user->first_name;
        $last_name  = empty($user->last_name) ? 'Customer' : $user->last_name;
        $xml        = '<createCustomerProfileRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
   <merchantAuthentication>
     <name>' . esc_xml($this->login_name) . '</name>
     <transactionKey>' . esc_xml($this->transaction_key) . '</transactionKey>
    </merchantAuthentication>
   <profile>
     <merchantCustomerId>' . esc_xml($user->ID) . '</merchantCustomerId>
     <description>MemberPress Customer</description>
     <email>' . esc_xml($user->user_email) . '</email>
     <paymentProfiles>
       <customerType>individual</customerType>
        <billTo>
          <firstName>' . esc_xml($first_name) . '</firstName>
          <lastName>' . esc_xml($last_name) . '</lastName>
          <company></company>
          <address>' . esc_xml($address['line1']) . '</address>
          <city>' . esc_xml($address['city']) . '</city>
          <state>' . esc_xml($address['state']) . '</state>
          <zip>' . esc_xml($address['postal_code']) . '</zip>
          <country>' . esc_xml($address['country']) . '</country>
        </billTo>
        <payment>
          <opaqueData>
            <dataDescriptor>' . esc_xml($data_desc) . '</dataDescriptor>
            <dataValue>' . esc_xml($data_value) . '</dataValue>
          </opaqueData>
         </payment>
      </paymentProfiles>
    </profile>
  </createCustomerProfileRequest>';

        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);
        $response = $this->parse_authnet_response($response);

        if (isset($response['customerProfileId'])) {
            update_user_meta($user->ID, 'mepr_authorizenet_profile_id_' . $this->gateway_id, $response['customerProfileId']);

            return $response;
        } else {
            if (isset($response['messages']['message']['code']) && $response['messages']['message']['code'] === 'E00039') {
                throw new MeprGatewayException(esc_html__('Your email is already registered on the gateway. Please contact us.', 'memberpress'));
            }

            return null;
        }
    }

    /**
     * Parses the Authorize.net response.
     *
     * @param string  $response The XML response from the API.
     * @param boolean $object   Whether to return the response as an object.
     *
     * @return array|object The parsed response.
     */
    protected function parse_authnet_response($response, $object = false)
    {
        $response = simplexml_load_string($response, 'SimpleXMLElement', LIBXML_NOWARNING);
        if ($response === false) {
            return $object ? (object)[] : [];
        }

        if ($object) {
            $json_result = json_decode(json_encode((array) $response), false);
            return $json_result !== null ? $json_result : (object)[];
        }

        $json_result = json_decode(json_encode((array) $response), true);
        return $json_result !== null ? $json_result : [];
    }

    /**
     * Retrieves transaction details.
     *
     * @param string $transaction_id The ID of the transaction.
     *
     * @return object|null The transaction details or null on failure.
     */
    public function get_transaction_details($transaction_id)
    {
        $xml = '
<getTransactionDetailsRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
      <merchantAuthentication>
         <name>' . esc_xml($this->login_name) . '</name>
         <transactionKey>' . esc_xml($this->transaction_key) . '</transactionKey>
      </merchantAuthentication>
      <transId>' . esc_xml($transaction_id) . '</transId>
</getTransactionDetailsRequest>';

        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);

        $data = $this->parse_authnet_response($response, true);

        if (isset($data->transaction)) {
            return $data;
        } else {
            return null;
        }
    }

    /**
     * Retrieves a customer profile.
     *
     * @param integer $user_id The ID of the WordPress user.
     *
     * @return array|null The customer profile data or null on failure.
     */
    public function get_customer_profile($user_id)
    {
        $meta = get_user_meta($user_id, 'mepr_authorizenet_profile_id_' . $this->gateway_id, true);

        if (empty($meta)) {
            return null;
        }

        $xml = '<getCustomerProfileRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
  <merchantAuthentication>
    <name>' . esc_xml($this->login_name) . '</name>
    <transactionKey>' . esc_xml($this->transaction_key) . '</transactionKey>
  </merchantAuthentication>
  <customerProfileId>' . esc_xml($meta) . '</customerProfileId>
  <includeIssuerInfo>true</includeIssuerInfo>
</getCustomerProfileRequest>';

        $cache_key = md5(serialize($xml));

        if (isset($this->cache[ $cache_key ])) {
            return $this->cache[ $cache_key ];
        }

        $response = wp_remote_post($this->endpoint, $this->prepare_options($xml));
        $response = wp_remote_retrieve_body($response);

        $data = $this->parse_authnet_response($response);

        if (isset($data['profile'])) {
            $this->cache[ $cache_key ] = $data['profile'];

            return $data['profile'];
        } else {
            return null;
        }
    }

    /**
     * Prepares options for the HTTP request.
     *
     * @param string $args The XML string to send in the request body.
     *
     * @return array The prepared options for the request.
     */
    protected function prepare_options($args)
    {
        $options = [
            'body'        => $args,
            'headers'     => [
                'Content-Type' => 'application/xml; charset=utf-8',
            ],
            'timeout'     => 60,
            'redirection' => 5,
            'blocking'    => true,
            'httpversion' => '1.0',
            'sslverify'   => true,
            'data_format' => 'body',
        ];

        return $options;
    }
}
