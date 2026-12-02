(function ($) {
  $(document).ready(function() {
    $('.mepr-signup-form, #mepr-stripe-payment-form').each(function () {
      new MeprStripeForm(this);
    });
  });

  /**
   * Initialize Stripe, tolerating pinned Stripe.js builds that reject apiVersion.
   *
   * Another plugin may swap js.stripe.com/v3 for a pinned release, which throws
   * when apiVersion is passed to the constructor; retry without it so the
   * Payment Element still mounts (the API version is pinned server-side anyway).
   *
   * @param {object} $cardElement The jQuery card element holding the public key.
   * @return {object} The Stripe instance.
   */
  function initStripe ($cardElement) {
    var options = {
      locale: $cardElement.data('locale-code').toLowerCase(),
      apiVersion: MeprStripeGateway.api_version
    };

    try {
      return Stripe($cardElement.data('stripe-public-key'), options);
    } catch (e) {
      delete options.apiVersion;
      return Stripe($cardElement.data('stripe-public-key'), options);
    }
  }

  /**
   * The MemberPress Stripe form class
   *
   * @constructor
   * @param {HTMLFormElement} form
   */
  function MeprStripeForm (form) {
    this.form = form;
    this.$form = $(form);
    this.isSpc = this.$form.hasClass('mepr-signup-form');
    this.paymentMethods = [];
    this.selectedPaymentMethod = null;
    this.submitting = false;
    this.updateBillingDetailsTimeout = null;
    this.initPaymentMethods();
    this.$form.on('submit', $.proxy(this.handleSubmit, this));
    this.$form.on('meprAfterCheckoutStateUpdated', $.proxy(this.updateElements, this));
    this.$form.find('input[name="user_email"]').on('change', $.proxy(this.updateBillingDetails, this));
  }

  /**
   * Initialize Stripe elements
   */
  MeprStripeForm.prototype.initPaymentMethods = function () {
    var self = this,
        templateOutdated = false;

    self.$form.find('.mepr-stripe-card-element').each(function () {
      var $cardElement = $(this),
          $cardErrors = $cardElement.closest('.mepr-stripe-elements').find('.mepr-stripe-card-errors'),
          stripe = initStripe($cardElement),
          paymentMethodId = $cardElement.data('payment-method-id'),
          elementsOptions = $cardElement.data('elements-options'),
          wrapperSelector = self.isSpc ? '.mepr-payment-method' : '.mp_payment_form_wrapper',
          $wrapper = $cardElement.closest(wrapperSelector),
          paymentMethod = {
            id: paymentMethodId,
            $cardElement: $cardElement,
            $cardErrors: $cardErrors,
            $wrapper: $wrapper,
            stripe: stripe,
            elements: null,
            paymentElement: null
          };

      self.paymentMethods.push(paymentMethod);

      if (elementsOptions) {
        self.createElements(paymentMethod, elementsOptions);
      } else if (self.isSpc) {
        templateOutdated = true;
      }
    });

    if (templateOutdated) {
      self.$form.trigger('meprUpdateCheckoutState');
      console.log('Your MemberPress form template is out of date, please update it to the latest version.');
    }
  };

  /**
   * Create an instance of Elements and a Payment Element
   *
   * @param {object} paymentMethod
   * @param options
   */
  MeprStripeForm.prototype.createElements = function (paymentMethod, options) {
    try {
      var self = this,
          applePayConfig = self.processApplePayConfig(options.applePay || null);

      delete options.applePay;

      // Snapshot the server-provided options for the submit-time staleness check,
      // before the client-side Elements additions below.
      paymentMethod.appliedElementsContext = JSON.stringify(options);

      options = $.extend({
        currency: MeprStripeGateway.currency,
        appearance: MeprStripeGateway.elements_appearance
      }, options);

      paymentMethod.elements = paymentMethod.stripe.elements(options);
      paymentMethod.applePayConfig = applePayConfig;

      var paymentElementOptions = {
        defaultValues: {
          billingDetails: self.getBillingDetails(paymentMethod)
        },
        terms: MeprStripeGateway.payment_element_terms
      };

      if (applePayConfig) {
        paymentElementOptions.applePay = applePayConfig;
      }

      paymentMethod.paymentElement = paymentMethod.elements.create('payment', paymentElementOptions);

      self.attachPaymentElementHandlers(paymentMethod);

      paymentMethod.paymentElement.mount(paymentMethod.$cardElement[0]);
    } catch (e) {
      paymentMethod.$cardErrors.text(e.message);
      throw e;
    }
  };

  /**
   * Process an Apple Pay config from the server, converting trialDays to a Date for regularBilling.recurringPaymentStartDate.
   *
   * @param  {object|null} applePayConfig The Apple Pay config from the server.
   * @return {object|null} The processed config ready for Stripe.
   */
  MeprStripeForm.prototype.processApplePayConfig = function (applePayConfig) {
    if (!applePayConfig || !applePayConfig.recurringPaymentRequest) {
      return null;
    }

    var request = applePayConfig.recurringPaymentRequest;

    // Stripe's Payment Element handles paymentTiming internally and their docs don't include it.
    if (request.regularBilling) {
      delete request.regularBilling.paymentTiming;
    }

    if (request.trialDays) {
      if (request.regularBilling) {
        var trialEndDate = new Date();

        trialEndDate.setDate(trialEndDate.getDate() + request.trialDays);
        trialEndDate.setHours(0, 0, 0, 0);

        request.regularBilling.recurringPaymentStartDate = trialEndDate;
      }

      delete request.trialDays;
    }

    return applePayConfig;
  };

  /**
   * Attach event handlers to a payment element.
   *
   * @param {object} paymentMethod The payment method object.
   */
  MeprStripeForm.prototype.attachPaymentElementHandlers = function (paymentMethod) {
    paymentMethod.paymentElement.on('loaderror', function (event) {
      if (event.error) {
        paymentMethod.$cardErrors.text(event.error.message || 'Failed to create Payment element');
      }
    });

    paymentMethod.paymentElement.on('change', function (event) {
      if (typeof event.value === 'object' && typeof event.value.type === 'string') {
        paymentMethod.paymentMethodType = event.value.type;
      } else {
        paymentMethod.paymentMethodType = null;
      }
    });
  };

  /**
   * Updates the Elements instance with new options
   *
   * @param {object} event
   * @param {object} response
   */
  MeprStripeForm.prototype.updateElements = function (event, response) {
    var self = this;

    if (response.payment_required && response.elements_options) {
      $.each(response.elements_options, function (paymentMethodId, options) {
        var paymentMethod = self.getPaymentMethodById(paymentMethodId);

        if (paymentMethod) {
          if (paymentMethod.elements) {
            var newApplePayConfig = self.processApplePayConfig(options.applePay || null);

            delete options.applePay;

            paymentMethod.elements.update(options);

            // Snapshot the applied options for the submit-time staleness check.
            paymentMethod.appliedElementsContext = JSON.stringify(options);

            // Destroy and recreate the payment element when the Apple Pay config needs
            // to be removed, since paymentElement.update() uses a shallow merge and
            // cannot unset an existing Apple Pay config.
            if (paymentMethod.applePayConfig && !newApplePayConfig) {
              paymentMethod.applePayConfig = null;
              paymentMethod.paymentElement.destroy();

              paymentMethod.paymentElement = paymentMethod.elements.create('payment', {
                defaultValues: {
                  billingDetails: self.getBillingDetails(paymentMethod)
                },
                terms: MeprStripeGateway.payment_element_terms
              });

              self.attachPaymentElementHandlers(paymentMethod);

              paymentMethod.paymentElement.mount(paymentMethod.$cardElement[0]);
            } else {
              paymentMethod.applePayConfig = newApplePayConfig;

              if (newApplePayConfig) {
                paymentMethod.paymentElement.update({ applePay: newApplePayConfig });
              }
            }
          } else {
            self.createElements(paymentMethod, options);
          }
        }
      });
    }

    self.updateBillingDetails();
  };

  /**
   * Update the billing details on each Payment Element in this form
   */
  MeprStripeForm.prototype.updateBillingDetails = function () {
    var self = this;

    clearTimeout(self.updateBillingDetailsTimeout);

    self.updateBillingDetailsTimeout = setTimeout(function () {
      for (var i = 0; i < self.paymentMethods.length; i++) {
        var paymentMethod = self.paymentMethods[i];

        if (paymentMethod.paymentElement) {
          paymentMethod.paymentElement.update({
            defaultValues: {
              billingDetails: self.getBillingDetails(paymentMethod)
            }
          });
        }
      }
    }, 50);
  };

  /**
   * Handle the payment form submission
   *
   * @param {jQuery.Event} e
   */
  MeprStripeForm.prototype.handleSubmit = async function (e) {
    var self = this;

    if (self.$form.find('.mepr-payment-methods-wrapper').is(':hidden')) {
      return;
    }

    self.selectedPaymentMethod = self.getSelectedPaymentMethod();

    if (self.selectedPaymentMethod) {
      e.preventDefault();

      // Wait for an in-flight checkout state update, so the Payment Element is
      // reconciled with the final order before confirming.
      if (self.$form.data('meprCheckoutStateUpdating')) {
        self.$form.data('meprSubmitWhenUpdated', true);
        return;
      }

      if (self.submitting) {
        return;
      }

      self.submitting = true;
      self.$form.find('.mepr-form-has-errors').hide();
      self.$form.find('.mepr-submit').prop('disabled', true);
      self.$form.find('.mepr-loading-gif').show();

      self.selectedPaymentMethod.$cardErrors.html('');

      let result;

      // Covers a missing Elements instance as well as Stripe.js throwing.
      try {
        result = await self.selectedPaymentMethod.elements.submit();
      } catch (err) {
        self.handlePaymentError(MeprStripeGateway.error_please_try_again);
        console.error(err);
        return;
      }

      if (result.error) {
        self.handlePaymentError(result.error.message);
        return;
      }

      self.processForm();
    }
  };

  /**
   * Get the data for a payment method by ID
   *
   * @param {string} paymentMethodId
   * @return {object|null}
   */
  MeprStripeForm.prototype.getPaymentMethodById = function (paymentMethodId) {
    for (var i = 0; i < this.paymentMethods.length; i++) {
      if (this.paymentMethods[i].id === paymentMethodId) {
        return this.paymentMethods[i];
      }
    }

    return null;
  };

  /**
   * Get the currently selected payment method data
   *
   * @return {object|null}
   */
  MeprStripeForm.prototype.getSelectedPaymentMethod = function () {
    if (this.isSpc) {
      return this.getPaymentMethodById(this.$form.find('input[name="mepr_payment_method"]:checked').val());
    } else {
      return this.paymentMethods.length ? this.paymentMethods[0] : null;
    }
  };

  /**
   * Get the billing details object to pass to Stripe
   *
   * @param  {object} paymentMethod The selected payment method.
   * @return {object}
   */
  MeprStripeForm.prototype.getBillingDetails = function (paymentMethod) {
    var self = this,
        keys = {
          line1: 'mepr-address-one',
          line2: 'mepr-address-two',
          city: 'mepr-address-city',
          country: 'mepr-address-country',
          state: 'mepr-address-state',
          postal_code: 'mepr-address-zip'
        },
        email = '',
        name = [],
        address = {},
        addressFieldsPresent = false,
        details = {
          address: {}
        };

    var $emailField = self.$form.find('input[name="user_email"]');

    if ($emailField.length) {
      email = $emailField.val();
    } else {
      email = paymentMethod.$cardElement.data('user-email');
    }

    if (email && email.length) {
      details.email = email;
    }

    $.each(['user_first_name', 'user_last_name'], function (index, value) {
      var $field = self.$form.find('input[name="' + value + '"]');

      if ($field.length) {
        var val = $field.val();

        if (typeof val == 'string' && val.length) {
          name.push(val);
        }
      }
    });

    if (name.length) {
      details.name = name.join(' ');
    } else {
      $.each(['card-first-name', 'card-last-name'], function (index, value) {
        var $field = paymentMethod.$wrapper.find('input[name="' + value + '"]');

        if ($field.length) {
          var val = $field.val();

          if (typeof val == 'string' && val.length) {
            name.push(val);
          }
        }
      });

      if (name.length) {
        details.name = name.join(' ');
      }
    }

    $.each(keys, function (key, value) {
      var $field = self.$form.find('input[name="' + value + '"], select[name="' + value + '"]');

      if ($field.length) {
        var val = $field.val();

        if (typeof val == 'string' && val.length) {
          address[key] = val;
        }

        addressFieldsPresent = true;
      }
    });

    if (addressFieldsPresent) {
      details.address = address;
    } else {
      $.each(keys, function (key, value) {
        var cardAddressKey = value.replace('mepr-', 'card-'),
            $field = paymentMethod.$wrapper.find('input[name="' + cardAddressKey + '"]');

        if ($field.length) {
          var val = $field.val();

          if (typeof val == 'string' && val.length) {
            details.address[key] = val;
          }
        }
      });
    }

    return details;
  };

  /**
   * Allow the form to be submitted again
   */
  MeprStripeForm.prototype.allowResubmission = function () {
    this.submitting = false;
    this.$form.find('.mepr-submit').prop('disabled', false);
    this.$form.find('.mepr-loading-gif').hide();
    this.$form.find('.mepr-form-has-errors').show();
    this.$form.find('.mepr-validation-error, .mepr-top-error').remove();
  };

  /**
   * Handle form validation errors
   *
   * @param {array} errors The validation errors array
   */
  MeprStripeForm.prototype.handleValidationErrors = function (errors) {
    // Allow the form to be submitted again
    this.allowResubmission();

    var topErrors = [];

    for (var key in errors) {
      if (errors.hasOwnProperty(key)) {
        var $field = this.$form.find('[name="' + key + '"]').first(),
            $label = $field.closest('.mp-form-row').find('.mp-form-label');

        if ((!isNaN(parseFloat(key)) && isFinite(key)) || !$label.length) {
          topErrors.push(errors[key]);
        } else {
          $label.append(MeprSafeMessage.render($('<span class="mepr-validation-error">')[0], errors[key]));
        }
      }
    }

    if (topErrors.length) {
      var $list = $('<ul>'),
          $wrap = $('<div class="mepr-top-error mepr_error">');

      for (var i = 0; i < topErrors.length; i++) {
        $list.append(MeprSafeMessage.render($('<li>')[0], MeprStripeGateway.top_error.replace('%s', topErrors[i])));
      }

      $wrap.append($list).prependTo(this.$form);
    }
  };

  /**
   * Handle an error with the payment
   *
   * @param {string} error The error message to display
   */
  MeprStripeForm.prototype.handlePaymentError = function (error) {
    // Allow the form to be submitted again
    this.allowResubmission();

    // Inform the user if there was an error
    this.selectedPaymentMethod.$cardErrors.text(error);
  };

  /**
   * Handle any SCA actions, and confirms the payment or card setup
   *
   * @param {string} action
   * @param {string} clientSecret
   * @param {string} returnUrl
   */
  MeprStripeForm.prototype.handleAction = async function (action, clientSecret, returnUrl) {
    var self = this,
        stripe = self.selectedPaymentMethod.stripe,
        elements = self.selectedPaymentMethod.elements,
        billingDetails = self.getBillingDetails(self.selectedPaymentMethod),
        confirmParams = {
          return_url: returnUrl,
          payment_method_data: {
            billing_details: billingDetails
          }
        };

    if (self.selectedPaymentMethod.paymentMethodType === 'affirm') {
      // Affirm seems to have issues if the billing address is provided
      delete confirmParams.payment_method_data;
    }

    if (self.selectedPaymentMethod.paymentMethodType === 'afterpay_clearpay') {
      // Afterpay/Clearpay require a shipping address
      confirmParams.shipping = {
        name: billingDetails.name || '',
        address: billingDetails.address
      };
    }

    const { error } = await stripe[action]({
      elements: elements,
      clientSecret: clientSecret,
      confirmParams: confirmParams
    });

    if (error) {
      self.handlePaymentError(error.message);
    }
  };

  /**
   * Process the form.
   */
  MeprStripeForm.prototype.processForm = function () {
    var self = this,
        formData = new FormData(self.form);

    formData.append('action', 'mepr_process_' + (self.isSpc ? 'signup' : 'payment') + '_form');

    // We don't want to hit our routes for processing the signup or payment forms
    formData.delete('mepr_process_signup_form');
    formData.delete('mepr_process_payment_form');

    // Report the applied Elements options so the server can detect a stale
    // checkout. The field is absent when the Elements were never created (for
    // example, outdated form templates or cached scripts), in which case the
    // server skips the reconciliation. The standalone payment form never reports
    // a context: its render and submit inputs are the same stored transaction
    // state, so the contexts cannot diverge there.
    if (self.isSpc && self.selectedPaymentMethod.appliedElementsContext) {
      formData.append('mepr_stripe_elements_context', self.selectedPaymentMethod.appliedElementsContext);
    }

    $.ajax({
      type: 'POST',
      url: MeprStripeGateway.ajax_url,
      data: formData,
      dataType: 'json',
      cache: false,
      processData: false,
      contentType: false,
      headers: {
        'cache-control': 'no-cache'
      }
    })
    .done(function (response, textStatus, jqXHR) {
      if (response === null || typeof response !== 'object' || typeof response.success !== 'boolean') {
        self.handlePaymentError(MeprStripeGateway.invalid_response_error);
        self.debugCheckoutError({
          status: jqXHR.status,
          status_text: jqXHR.statusText,
          response_text: jqXHR.responseText,
          text_status: textStatus,
          error_thrown: 'Response was null or not an object'
        });
      } else {
        if (response.success) {
            self.handleAction(response.data.action, response.data.client_secret, response.data.return_url);
        } else {
            if (response.data && response.data.checkout_state_changed) {
                // Force a checkout-state refresh, which updates the invoice, the
                // price string, and the Payment Element together, so the user can
                // re-confirm the payment with the correct terms.
                self.$form.trigger('meprUpdateCheckoutState', [true]);
                self.handlePaymentError(MeprStripeGateway.checkout_state_changed);
            } else if (response.data.errors) {
                self.handleValidationErrors(response.data.errors);
            } else {
                self.handlePaymentError(response.data);
            }
        }
      }
    })
    .fail(function (jqXHR, textStatus, errorThrown) {
      if (jqXHR.status === 0) {
        // Don't send a debug email for errors with status 0
        self.handlePaymentError(MeprStripeGateway.error_please_try_again);
      } else {
        self.handlePaymentError(MeprStripeGateway.ajax_error);
        self.debugCheckoutError({
          status: jqXHR.status,
          status_text: jqXHR.statusText,
          response_text: jqXHR.responseText,
          text_status: textStatus,
          error_thrown: '' + errorThrown
        });
      }
    });
  };

  /**
   * Debug a critical checkout error
   *
   * @param {object} data
   */
  MeprStripeForm.prototype.debugCheckoutError = function (data) {
    data.transaction_id = this.$form.find('input[name="mepr_transaction_id"]').val();
    data.customer_email = this.$form.find('input[name="user_email"]').val();
    data.checkout_token = this.$form.find('input[name="mepr_checkout_token"]').val();

    $.ajax({
      type: 'POST',
      url: MeprStripeGateway.ajax_url,
      dataType: 'json',
      data: {
        action: 'mepr_debug_checkout_error',
        data: JSON.stringify(data)
      }
    });
  };
})(jQuery);
