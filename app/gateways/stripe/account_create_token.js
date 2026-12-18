jQuery(function ($) {
  const ADDRESS_INPUTS = MeprStripeBillingDetails.ADDRESS_INPUTS;

  // Whether the Payment Element offers SEPA Direct Debit, whose email and address the form can hide.
  const OFFERS_SEPA = MeprStripeBillingDetails.offersSepa(MeprStripeAccountForm.payment_method_types);

  let $stripePaymentForm = $('#mepr-stripe-payment-form'),
      $cardElement = $('#card-element'),
      stripe = initStripe(),
      elements = stripe.elements({
        mode: 'setup',
        currency: MeprStripeAccountForm.currency,
        paymentMethodTypes: MeprStripeAccountForm.payment_method_types,
        appearance: MeprStripeAccountForm.elements_appearance
      }),
      billingFields = billingFieldsFor(),
      paymentElement = elements.create('payment', paymentElementOptions()),
      paymentMethodType = null,
      prefillTimer = null,
      submitting = false;

  paymentElement.mount($cardElement[0]);

  paymentElement.on('loaderror', function (e) {
    if (e.error) {
      handleError(e.error.message);
    }
  });

  paymentElement.on('change', function (e) {
    paymentMethodType = e && e.value && typeof e.value.type === 'string' ? e.value.type : null;
  });

  // Geolocation and a browser restore change address values without an input event, so their own events are bound
  // too; the submit check catches any other change.
  $stripePaymentForm.on('input change mepr-geolocated', '[name^="mepr-address-"]', function () {
    syncBillingFields();
    refreshPrefill();
  });
  $(window).on('pageshow', syncBillingFields);

  $stripePaymentForm.on('submit', async function (e) {
    e.preventDefault();

    if (submitting) {
      return;
    }

    submitting = true;
    $('#card-errors').empty();

    // The billing details confirmed later are the ones checked now.
    const submitDetails = getBillingDetails();

    if (!checkBillingFields(submitDetails)) {
      return;
    }

    // The form data sent is read with the billing details just checked.
    const submitAddressHidden = billingFields.address,
          formData = new FormData($stripePaymentForm.get(0));

    formData.append('action', 'mepr_stripe_create_account_setup_intent');
    formData.append('subscription_id', $stripePaymentForm.data('sub-id'));

    let result;

    // Covers Stripe.js throwing as well as returning an error.
    try {
      result = await elements.submit();
    } catch (err) {
      console.error(err);
      handleError();
      return;
    }

    if (result.error) {
      handleError(result.error.message);
      return;
    }

    $stripePaymentForm.find('.mepr-submit').prop('disabled', true);
    $stripePaymentForm.find('.mepr-loading-gif').show();

    $.ajax({
      type: 'POST',
      url: MeprStripeAccountForm.ajax_url,
      data: formData,
      processData: false,
      contentType: false,
      dataType: 'json'
    })
    .done(async function (response) {
      if (!response || typeof response.success !== 'boolean') {
        handleError();
        return;
      }

      const data = response.data || {},
            addressSaved = data.address_saved === true;

      if (!response.success) {
        handleError(data.errors || data.message, addressSaved);
        return;
      }

      try {
        const result = await stripe.confirmSetup({
          elements: elements,
          clientSecret: data.client_secret,
          confirmParams: {
            return_url: MeprStripeAccountForm.return_url + (addressSaved ? '&address_saved=1' : ''),
            payment_method_data: {
              billing_details: MeprStripeBillingDetails.forConfirm(
                submitDetails,
                paymentMethodType,
                submitAddressHidden
              )
            }
          }
        });

        if (result.error) {
          handleError(result.error.message, addressSaved);
        }
      } catch (err) {
        // Stripe.js throws, rather than returning an error, when a hidden billing field has no value.
        console.error(err);
        handleError(MeprStripeAccountForm.error_please_try_again, addressSaved);
      }
    })
    .fail(function () {
      handleError();
    });
  });

  /**
   * Initialize Stripe, tolerating pinned Stripe.js builds that reject apiVersion.
   *
   * Another plugin may swap js.stripe.com/v3 for a pinned release, which throws
   * when apiVersion is passed to the constructor; retry without it so the
   * Payment Element still mounts (the API version is pinned server-side anyway).
   *
   * @return {object} The Stripe instance.
   */
  function initStripe() {
    let options = {
      locale: $cardElement.data('locale-code').toLowerCase(),
      apiVersion: MeprStripeAccountForm.api_version
    };

    try {
      return Stripe(MeprStripeAccountForm.public_key, options);
    } catch (e) {
      delete options.apiVersion;
      return Stripe(MeprStripeAccountForm.public_key, options);
    }
  }

  /**
   * Whether the form shows MemberPress's address fields, rather than carrying
   * the saved address in hidden inputs.
   *
   * @return {boolean}
   */
  function showsAddressFields() {
    return $stripePaymentForm.find('[name^="mepr-address-"]').length > 0;
  }

  /**
   * The form's input or select with a name.
   *
   * @param  {string} name
   * @return {jQuery}
   */
  function field(name) {
    return $stripePaymentForm.find('input[name="' + name + '"], select[name="' + name + '"]').first();
  }

  /**
   * The value of a form field, by name.
   *
   * @param  {string} name
   * @return {string}
   */
  function fieldValue(name) {
    let $field = field(name),
        value = $field.length ? $field.val() : '';

    return typeof value === 'string' ? value : '';
  }

  /**
   * The name of the input that holds an address key: the visible field when the form shows them, else the
   * hidden input carrying the saved address.
   *
   * @param  {string} key A Stripe address key.
   * @return {string}
   */
  function addressInputName(key) {
    return (showsAddressFields() ? 'mepr-' : 'card-') + ADDRESS_INPUTS[key];
  }

  /**
   * Get the billing details object to pass to Stripe, read from the form as it is now.
   *
   * @return {object}
   */
  function getBillingDetails() {
    let name = [fieldValue('card-first-name'), fieldValue('card-last-name')].filter(function (part) {
          return part.length > 0;
        }),
        details = {
          email: $cardElement.data('user-email') || '',
          name: name.join(' '),
          address: {}
        };

    $.each(ADDRESS_INPUTS, function (key) {
      let value = fieldValue(addressInputName(key));

      if (value.length) {
        details.address[key] = value;
      }
    });

    return details;
  }

  /**
   * Whether the form has the address lines a complete address needs, in the inputs getBillingDetails() reads.
   *
   * @return {boolean}
   */
  function hasAddressInputs() {
    return MeprStripeBillingDetails.hasAddressInputs(function (key) {
      return field(addressInputName(key)).length > 0;
    });
  }

  /**
   * The options the Payment Element is created with. The billing details prefill Stripe's fields, hidden or not;
   * when the element offers SEPA, its email and address are hidden when the form holds them.
   *
   * @return {object}
   */
  function paymentElementOptions() {
    const options = {
      defaultValues: {
        billingDetails: prefillDetails()
      },
      terms: MeprStripeAccountForm.payment_element_terms
    };

    if (OFFERS_SEPA) {
      options.fields = MeprStripeBillingDetails.fields(billingFields);
    }

    return options;
  }

  /**
   * Which of SEPA's billing fields Stripe hides, given the form as it is now: none when the element does not
   * offer SEPA.
   *
   * @return {{email: boolean, address: boolean}}
   */
  function billingFieldsFor() {
    if (!OFFERS_SEPA) {
      return {email: false, address: false};
    }

    return MeprStripeBillingDetails.hidden(
      MeprStripeAccountForm.address_source,
      getBillingDetails().address,
      !!$cardElement.data('user-email'),
      hasAddressInputs()
    );
  }

  /**
   * Bring the Payment Element's hidden SEPA fields in line with the form.
   */
  function syncBillingFields() {
    // The billing details of a submit in flight are already captured.
    if (submitting) {
      return;
    }

    let next = billingFieldsFor();

    MeprStripeBillingDetails.sync(paymentElement, billingFields, next);
    billingFields = next;
  }

  /**
   * The member's current details as the Payment Element's prefill.
   *
   * @return {object} The billing details to prefill.
   */
  function prefillDetails() {
    return MeprStripeBillingDetails.forPrefill(getBillingDetails(), MeprStripeAccountForm.payment_method_types);
  }

  /**
   * Push the member's current details into the Payment Element's prefill, which Stripe applies only to fields
   * it has not rendered yet.
   */
  function refreshPrefill() {
    clearTimeout(prefillTimer);
    prefillTimer = setTimeout(function () {
      paymentElement.update({defaultValues: {billingDetails: prefillDetails()}});
    }, 50);
  }

  /**
   * Bring the hidden SEPA fields in line with the form before it is submitted.
   *
   * A field revealed now has not been seen by the member, so the submit stops for them to check it. A hidden
   * value the server does not validate in this request must be present, or Stripe.js would reject the
   * payment method after the address was saved.
   *
   * @param  {object} details The billing details read from the form for this submit.
   * @return {boolean} Whether the form can be submitted.
   */
  function checkBillingFields(details) {
    const next = billingFieldsFor(),
          result = MeprStripeBillingDetails.check(paymentElement, billingFields, next, paymentMethodType, details, {
            email: true,
            // Visible required address fields are validated by the server before the payment method is set up.
            address: !(MeprStripeAccountForm.address_source === 'required' && showsAddressFields())
          });

    billingFields = next;

    if (result.state === 'revealed') {
      handleError(MeprStripeAccountForm.check_bank_details);
      return false;
    }

    if (result.state === 'missing') {
      console.error('MemberPress: the billing details hidden from Stripe are missing: ' + result.missing.join(', '));
      handleError(MeprStripeAccountForm.error_please_try_again);
      return false;
    }

    return true;
  }

  /**
   * Handle an error
   *
   * @param {string|string[]} [messages]     The error message, or messages, to display; the generic error when omitted.
   * @param {boolean}         [addressSaved] Whether the address was saved before the error.
   */
  function handleError(messages, addressSaved) {
    let $errors = $('#card-errors').empty();

    submitting = false;

    messages = Array.isArray(messages) ? messages.slice() : [messages || MeprStripeAccountForm.error_please_try_again];

    if (addressSaved) {
      messages.push(MeprStripeAccountForm.address_saved_message);
    }

    // re-enable the submit button
    $stripePaymentForm.find('.mepr-submit').prop('disabled', false);
    $stripePaymentForm.find('.mepr-loading-gif').hide();

    // Inform the user that there was an error
    $.each(messages, function (index, message) {
      $errors.append($('<div>').text(message));
    });
  }
});
