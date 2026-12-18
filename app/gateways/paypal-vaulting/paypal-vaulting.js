class MeprPayPalVaultingForm {
    /**
     * Milliseconds a completion request may take before its outcome is treated as unknown:
     * well above the site's own limit for the Payments Service call plus recording.
     *
     * @type {number}
     */
    static completionTimeout = 60000;

    /**
     * Cache for PayPal SDK instances by namespace.
     * Prevents loading the same SDK configuration multiple times.
     * The namespace is generated from the config hash in PHP, so identical
     * configs share the same namespace and can reuse the SDK instance.
     *
     * @type {Object<string, Promise>}
     */
    static paypalSDKCache = {};

    /**
     * Promise for loading the Apple Pay SDK.
     * Load once and cache for all payment methods.
     *
     * @type {Promise|null}
     */
    static applePaySDKPromise = null;

    /**
     * Promise for loading the Google Pay SDK.
     * Load once and cache for all payment methods.
     *
     * @type {Promise|null}
     */
    static googlePaySDKPromise = null;

    /**
     * Get the payment source an order should be created with for a button's funding source.
     *
     * A Buttons click is a PayPal-hosted flow whatever the button is labelled. PayPal collects
     * the payment details itself, wraps a guest card in a PayPal account, and returns a `paypal`
     * payment source, so Card, Pay Later and Credit all order as `paypal`. A `card` payment source
     * belongs to the card fields integration, where the details are collected on the site. Venmo,
     * Apple Pay and Google Pay have payment sources of their own.
     *
     * @param {string} fundingSource The funding source of the button that was clicked.
     * @return {string} The payment source to create the order with.
     */
    static paymentSourceFor(fundingSource) {
        return ['card', 'paylater', 'credit'].includes(fundingSource) ? 'paypal' : fundingSource;
    }

    /**
     * Check if the current browser supports Apple Pay.
     *
     * @return {boolean} True if browser supports Apple Pay.
     */
    static isApplePaySupported() {
        if (!window.ApplePaySession) {
            return false;
        }

        return ApplePaySession.canMakePayments();
    }

    /**
     * Check if the current browser supports Google Pay.
     *
     * @return {boolean} True if browser supports Google Pay.
     */
    static isGooglePaySupported() {
        return typeof google !== 'undefined' && google.payments && typeof google.payments.api !== 'undefined';
    }

    /**
     * Build the result that shows an error in the Google Pay sheet and keeps it open.
     *
     * @param {string} message The error message shown in the sheet.
     * @return {Object} The Google Pay payment authorization result.
     */
    static googlePayError(message) {
        return {
            transactionState: 'ERROR',
            error: {
                reason: 'OTHER_ERROR',
                message: message,
                intent: 'PAYMENT_AUTHORIZATION',
            },
        };
    }

    /**
     * Load the Apple Pay SDK if not already loaded.
     * Uses paypalLoadCustomScript from paypal-js to load the SDK.
     * Note: Browser compatibility should be checked before calling this method.
     *
     * @return {Promise} Promise that resolves when SDK is loaded.
     */
    static async loadApplePaySDK() {
        if (!MeprPayPalVaultingForm.applePaySDKPromise) {
            MeprPayPalVaultingForm.applePaySDKPromise = window.paypalLoadCustomScript({
                url: 'https://applepay.cdn-apple.com/jsapi/v1/apple-pay-sdk.js',
            });
        }

        return MeprPayPalVaultingForm.applePaySDKPromise;
    }

    /**
     * Load the Google Pay SDK if not already loaded.
     * Uses paypalLoadCustomScript from paypal-js to load the SDK.
     *
     * @return {Promise} Promise that resolves when SDK is loaded.
     */
    static async loadGooglePaySDK() {
        if (!MeprPayPalVaultingForm.googlePaySDKPromise) {
            MeprPayPalVaultingForm.googlePaySDKPromise = window.paypalLoadCustomScript({
                url: 'https://pay.google.com/gp/p/js/pay.js',
            });
        }

        return MeprPayPalVaultingForm.googlePaySDKPromise;
    }

    /**
     * Creates an instance of the class managing PayPal Vaulting payment methods for the specified form.
     *
     * @param {HTMLFormElement} form The form element to be managed.
     * @return {void}
     */
    constructor(form) {
        this.form = form;
        this.type = form.classList.contains('mepr-signup-form') ? 'signup' : form.dataset.type;
        this.paymentMethods = [];
        this.submitting = false;
        this.checkoutTokens = {};
        this.cardFieldsError = null;

        // The PayPal order or setup token whose completion is running, completed or had an unknown
        // outcome. It may have been paid, so the next attempt completes it instead of creating another.
        this.heldCompletion = null;
        // The running completion request of the held order, shared by every attempt made while it runs.
        this.heldCheck = null;
        // The running Google Pay payment, whose answer a second Pay in the same sheet receives.
        this.googlePayment = null;
        // Set while the page goes to the thank-you page, when the payment flows show no errors.
        this.redirecting = false;

        this.initPaymentMethods();
    }

    /**
     * Initializes payment methods for the form by setting up PayPal payment elements.
     * The method retrieves eligible payment elements, loads the PayPal SDK with the appropriate
     * configuration for each element, and stores relevant data in the paymentMethods array.
     *
     * @return {void} This method does not return any value.
     */
    initPaymentMethods() {
        this.form.querySelectorAll('.mepr-paypal-vaulting-elements').forEach(async element => {
            try {
                const paymentMethodId = element.dataset.paymentMethodId;
                const baseConfig = JSON.parse(element.dataset.paypalConfig);
                const sdkOptions = JSON.parse(element.dataset.sdkOptions);
                const { intent, vault, amount, recurringPaymentRequest } = sdkOptions;

                // Build the complete SDK config with dynamic options.
                const completeConfig = this.buildCompleteConfig(baseConfig, intent, vault);
                const cacheKey = completeConfig.dataNamespace;

                // Load PayPal SDK with caching to avoid duplicate loads of identical configurations.
                if (!MeprPayPalVaultingForm.paypalSDKCache[cacheKey]) {
                    MeprPayPalVaultingForm.paypalSDKCache[cacheKey] = window.paypalLoadScript(completeConfig);
                }

                const paypal = await MeprPayPalVaultingForm.paypalSDKCache[cacheKey];

                // Load Apple Pay SDK once if enabled in any payment method config.
                const hasApplePay = baseConfig.components && baseConfig.components.includes('applepay');

                if (hasApplePay && MeprPayPalVaultingForm.isApplePaySupported() && !MeprPayPalVaultingForm.applePaySDKPromise) {
                    try {
                        await MeprPayPalVaultingForm.loadApplePaySDK();
                    } catch (e) {
                        console.error('[Apple Pay] Failed to load SDK:', e.message);
                    }
                }

                // Load Google Pay SDK once if enabled in any payment method config.
                const hasGooglePay = baseConfig.components && baseConfig.components.includes('googlepay');

                if (hasGooglePay && !MeprPayPalVaultingForm.googlePaySDKPromise) {
                    try {
                        await MeprPayPalVaultingForm.loadGooglePaySDK();
                    } catch (e) {
                        console.error('[Google Pay] Failed to load SDK:', e.message);
                    }
                }

                const paymentMethod = {
                    id: paymentMethodId,
                    element,
                    paypal,
                    baseConfig, // Store base config for rebuilding.
                    sdkOptions, // The exact server options this form mounted.
                    intent,
                    vault,
                    amount,
                    recurringPaymentRequest,
                };

                // Render buttons and card fields.
                await this.renderPaymentMethod(paymentMethod);

                // Only add to array after successful rendering.
                this.paymentMethods.push(paymentMethod);

                // Set initial Submit button visibility.
                if (this.type === 'signup') {
                    // For SPC, check if this is the selected payment method.
                    const selectedId = this.form.querySelector('input[name="mepr_payment_method"]:checked')?.value;
                    if (selectedId === paymentMethodId) {
                        this.handlePaymentMethodChanged(selectedId);
                    }
                } else {
                    // For standalone forms, hide the Submit button if there are no card fields.
                    if (!paymentMethod.cardFields) {
                        this.form.classList.add('mepr-paypal-vaulting-hide-submit');
                    }
                }
            } catch (e) {
                console.error('Failed to initialize PayPal payment method.', e);
                this.setPayPalError(element, MeprPayPalVaultingGateway.payment_methods_failed);
            }
        });
    }

    /**
     * Build the complete SDK config by merging base config with SDK options.
     *
     * @param {Object} baseConfig Base PayPal SDK configuration (static params).
     * @param {string|undefined} intent Payment intent ('capture' or undefined).
     * @param {boolean|undefined} vault Whether vaulting is required.
     * @return {Object} Complete SDK configuration for loadScript.
     */
    buildCompleteConfig(baseConfig, intent, vault) {
        const config = { ...baseConfig };

        // Add intent if defined.
        if (intent) {
            config.intent = intent;
        }

        // Add the vault property if defined.
        if (vault === true) {
            config.vault = true;
        }

        // Update namespace to include dynamic config for proper caching.
        const vaultSuffix = vault ? 'v' : 'nv';
        const intentSuffix = intent ? 'i' : 'ni';
        config.dataNamespace = baseConfig.dataNamespace + '_' + vaultSuffix + '_' + intentSuffix;

        return config;
    }

    /**
     * Get the funding sources to render buttons for, in display order.
     *
     * The buttons the merchant has switched on come from the container's data attribute, since
     * those settings hold for the life of the page. Whether the order needs a vaulted payment
     * method does not: an order bump can add a subscription after the page has rendered, so the
     * card button is filtered here, where the current value lives. That button hands the buyer to
     * a PayPal-hosted flow which saves a PayPal account rather than the card they typed, so it has
     * no place on a checkout that needs a payment method saved for future billing.
     *
     * A checkout needs one in either of two states: there is nothing to capture and the method is
     * saved through a setup token, which the absent intent selects, or the order vaults as it
     * captures, which the vault option marks.
     *
     * Each source is still gated on isEligible() when its button is built, which accounts for the
     * buyer's locale and the merchant's own eligibility.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {HTMLElement} buttonsElement The container the buttons render into.
     * @return {Array<string>} The funding sources to render, in order.
     * @throws {Error} If the container does not carry a usable list.
     */
    fundingSourcesFor(paymentMethod, buttonsElement) {
        const attribute = buttonsElement.dataset.fundingSources;

        if (!attribute) {
            throw new Error('PayPal funding sources are missing from the checkout.');
        }

        const fundingSources = JSON.parse(attribute);

        if (!Array.isArray(fundingSources)) {
            throw new Error('PayPal funding sources are not a list.');
        }

        const savesPaymentMethod = paymentMethod.intent !== 'capture' || paymentMethod.vault === true;

        return fundingSources.filter(
            fundingSource => !(savesPaymentMethod && fundingSource === paymentMethod.paypal.FUNDING.CARD)
        );
    }

    /**
     * Build the Buttons configuration for a single funding source.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {string} fundingSource The funding source this instance renders.
     * @return {Object} The configuration for paypal.Buttons().
     */
    buttonsConfigFor(paymentMethod, fundingSource) {
        const config = {
            fundingSource,
            style: {
                height: MeprPayPalVaultingGateway.button_height,
            },
            onClick: (data, actions) => {
                // Returning nothing lets the SDK proceed, so a click arriving while another
                // button's flow is open has to be rejected explicitly.
                if (this.submitting) {
                    return actions.reject();
                }

                this.submitting = true;
                this.showLoadingState();

                return actions.resolve();
            },
            onError: err => this.onError(err),
            onCancel: () => this.onCancel()
        };

        // App Switch hands off to the PayPal app, so it belongs to the PayPal button alone.
        if (fundingSource === paymentMethod.paypal.FUNDING.PAYPAL) {
            config.appSwitchWhenAvailable = true;
        }

        const paymentSource = MeprPayPalVaultingForm.paymentSourceFor(fundingSource);

        // Choose the callback based on intent.
        if (paymentMethod.intent === 'capture') {
            config.createOrder = () => this.processPaymentForm(paymentSource);
            config.onApprove = data => this.completePayPalTransaction(data.orderID, 'payment', paymentMethod, paymentSource);
        } else {
            config.createVaultSetupToken = () => this.processPaymentForm(paymentSource);
            config.onApprove = data => this.completePayPalTransaction(data.vaultSetupToken, 'setup', paymentMethod, paymentSource);
        }

        return config;
    }

    /**
     * Render buttons and card fields for a payment method.
     *
     * @param {Object} paymentMethod The payment method object.
     * @return {Promise<void>}
     */
    async renderPaymentMethod(paymentMethod) {
        const { element, paypal } = paymentMethod;

        // Find the container to render buttons.
        const buttonsElement = element.querySelector('.mepr-paypal-vaulting-buttons');

        if (buttonsElement && paypal.Buttons) {
            const rendered = [];

            // One instance per funding source, so the checkout offers what this integration
            // supports rather than whatever PayPal decides is eligible.
            for (const fundingSource of this.fundingSourcesFor(paymentMethod, buttonsElement)) {
                const buttons = paypal.Buttons(this.buttonsConfigFor(paymentMethod, fundingSource));

                if (!buttons.isEligible()) {
                    continue;
                }

                // Check if we're returning from App Switch, which only ever hands back through
                // the PayPal button. PayPal's hasReturned() automatically detects this.
                const isAppSwitchReturn = fundingSource === paypal.FUNDING.PAYPAL &&
                                          paymentMethod.intent === 'capture' &&
                                          buttons.hasReturned &&
                                          buttons.hasReturned();

                if (isAppSwitchReturn) {
                    // For signup forms, ensure this payment method is selected before resuming.
                    if (this.type === 'signup') {
                        const radioButton = this.form.querySelector(`input[name="mepr_payment_method"][value="${paymentMethod.id}"]`);
                        if (radioButton && !radioButton.checked) {
                            radioButton.checked = true;
                            // Trigger click event for jQuery handlers in signup.js.
                            radioButton.dispatchEvent(new MouseEvent('click', { bubbles: true }));
                        }
                    }

                    try {
                        await buttons.resume();
                    } catch (error) {
                        console.error('Failed to resume PayPal App Switch flow:', error);

                        if (!this.redirecting) {
                            this.setPayPalError(
                                paymentMethod.element,
                                'Unable to complete payment. The payment session may have expired. Please try again.'
                            );
                            this.allowResubmission();
                        }
                    }
                } else {
                    // Normal render flow.
                    await buttons.render(buttonsElement);
                }

                rendered.push(buttons);
            }

            if (rendered.length > 0) {
                paymentMethod.buttons = rendered;  // Store for cleanup.

                // Render Apple Pay button (into same container) if enabled and browser supports it.
                // Note: Apple Pay only supports payments (intent=capture), not free trials (setup tokens only).
                const hasApplePay = paymentMethod.baseConfig.components && paymentMethod.baseConfig.components.includes('applepay');
                const supportsApplePay = hasApplePay && MeprPayPalVaultingForm.isApplePaySupported() && paymentMethod.intent === 'capture';

                if (supportsApplePay) {
                    await this.renderApplePayButton(paymentMethod, buttonsElement);
                }

                // Render Google Pay button (into same container) if enabled and supported.
                // Note: Google Pay only supports one-time payments (intent=capture).
                // Don't render the button when vault=true (subscriptions/recurring payments).
                const hasGooglePay = paymentMethod.baseConfig.components && paymentMethod.baseConfig.components.includes('googlepay');
                const supportsGooglePay = hasGooglePay &&
                                          paymentMethod.intent === 'capture' &&
                                          !paymentMethod.vault;

                if (supportsGooglePay) {
                    await this.renderGooglePayButton(paymentMethod, buttonsElement);
                }
            }
        }

        // Render card fields if enabled.
        const cardFieldsContainer = element.querySelector('.mepr-paypal-vaulting-card-fields');

        if (cardFieldsContainer && paypal.CardFields) {
            const cardFieldsConfig = {
                onError: err => this.onError(err),
                onCancel: () => this.showVerificationIncomplete(paymentMethod),
                style: MeprPayPalVaultingGateway.card_field_style,
            };

            // Choose the callback based on intent.
            if (paymentMethod.intent === 'capture') {
                cardFieldsConfig.createOrder = () => this.processCardFieldsForm();
                cardFieldsConfig.onApprove = data => this.completeCardFieldsTransaction(data.orderID, 'payment', paymentMethod, data.liabilityShift);
            } else {
                cardFieldsConfig.createVaultSetupToken = () => this.processCardFieldsForm();
                cardFieldsConfig.onApprove = data => this.completeCardFieldsTransaction(data.vaultSetupToken, 'setup', paymentMethod, data.liabilityShift);
            }

            const cardFields = paypal.CardFields(cardFieldsConfig);

            if (cardFields.isEligible()) {
                const numberField = cardFields.NumberField();
                const expiryField = cardFields.ExpiryField();
                const cvvField = cardFields.CVVField();

                const numberContainer = element.querySelector('.mepr-card-field-number');
                const expiryContainer = element.querySelector('.mepr-card-field-expiry');
                const cvvContainer = element.querySelector('.mepr-card-field-cvv');

                if (numberContainer) {
                    await numberField.render(numberContainer);
                }
                if (expiryContainer) {
                    await expiryField.render(expiryContainer);
                }
                if (cvvContainer) {
                    await cvvField.render(cvvContainer);
                }

                paymentMethod.cardFields = cardFields;
                paymentMethod.numberField = numberField;
                paymentMethod.expiryField = expiryField;
                paymentMethod.cvvField = cvvField;

                this.toggleCardFields(paymentMethod, false);
            } else {
                // PayPal reports the merchant ineligible for card fields, which needs an approval
                // separate from the rest of the integration, so nothing can mount in them. Hide
                // the empty form and its separator instead of leaving a gap on the checkout.
                this.toggleCardFields(paymentMethod, true);
            }
        }
    }

    /**
     * Show or hide the card field section and the separator above it.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {boolean} hidden Whether the section is hidden.
     * @return {void}
     */
    toggleCardFields(paymentMethod, hidden) {
        ['.mepr-paypal-vaulting-or', '.mepr-paypal-vaulting-card-fields'].forEach(selector => {
            const section = paymentMethod.element.querySelector(selector);

            if (section) {
                section.style.display = hidden ? 'none' : '';
            }
        });
    }

    /**
     * Render Apple Pay button into the container element for buttons.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {HTMLElement} buttonsElement The container element for buttons.
     * @return {Promise<void>}
     */
    async renderApplePayButton(paymentMethod, buttonsElement) {
        const { paypal, element } = paymentMethod;

        // Check if Apple Pay SDK is loaded at class level.
        if (!MeprPayPalVaultingForm.applePaySDKPromise) {
            return;
        }

        // Wait for SDK to be ready.
        try {
            await MeprPayPalVaultingForm.applePaySDKPromise;
        } catch (e) {
            return;
        }

        // Get the Apple Pay instance and check eligibility.
        const applePay = paypal.Applepay();
        const applePayConfig = await applePay.config();

        if (!applePayConfig.isEligible) {
            return;
        }

        // Create a native Apple Pay button element.
        const applePayButton = document.createElement('apple-pay-button');
        applePayButton.setAttribute('buttonstyle', 'black');
        applePayButton.setAttribute('type', 'plain');
        applePayButton.setAttribute('locale', 'en');

        // Set a consistent button height.
        applePayButton.style.setProperty('--apple-pay-button-height', MeprPayPalVaultingGateway.button_height + 'px');

        // Add the click handler for the Apple Pay session.
        applePayButton.addEventListener('click', async () => {
            if (this.submitting) {
                return;
            }

            // Validate the form before showing the Apple Pay sheet.
            if (!this.validateForm(element)) {
                return;
            }

            try {
                await this.handleApplePaySession(paymentMethod, applePay, applePayConfig);
            } catch (error) {
                console.error('[Apple Pay] Payment error:', error);
                this.setPayPalError(element, error?.message || MeprPayPalVaultingGateway.payment_failed);
                this.allowResubmission();
            }
        });

        // Append button to container.
        buttonsElement.appendChild(applePayButton);

        paymentMethod.applePayButton = applePayButton;
    }

    /**
     * Handle Apple Pay payment session.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {Object} applePay The PayPal Apple Pay instance.
     * @param {Object} applePayConfig The Apple Pay configuration.
     * @return {Promise<void>}
     */
    async handleApplePaySession(paymentMethod, applePay, applePayConfig) {
        this.submitting = true;
        this.showLoadingState();

        // Create payment request for Apple Pay session.
        const paymentRequest = {
            countryCode: applePayConfig.countryCode,
            merchantCapabilities: applePayConfig.merchantCapabilities,
            supportedNetworks: applePayConfig.supportedNetworks,
            currencyCode: paymentMethod.baseConfig.currency,
            requiredBillingContactFields: ['postalAddress'],
            total: {
                label: MeprPayPalVaultingGateway.apple_pay_total_label,
                amount: paymentMethod.amount,
                type: 'final',
            },
        };

        // Determine the ApplePaySession version based on browser capability.
        // Version 14 enables recurringPaymentRequest for MPAN tokens.
        // Fall back to version 4 (DPAN) silently on older browsers.
        const supportsV14 = typeof ApplePaySession.supportsVersion === 'function'
            && ApplePaySession.supportsVersion(14);
        const sessionVersion = supportsV14 ? 14 : 4;

        // Inject recurringPaymentRequest when v14 is supported and config exists.
        if (supportsV14 && paymentMethod.recurringPaymentRequest) {
            // Clone to avoid mutating the stored config (user may cancel and retry).
            const request = {
                ...paymentMethod.recurringPaymentRequest,
                regularBilling: { ...paymentMethod.recurringPaymentRequest.regularBilling },
            };

            // Convert trialDays (integer from PHP helper) to a Date on regularBilling.
            if (request.trialDays && request.regularBilling) {
                const startDate = new Date();

                startDate.setDate(startDate.getDate() + request.trialDays);
                startDate.setHours(0, 0, 0, 0);

                request.regularBilling.recurringPaymentStartDate = startDate;
                delete request.trialDays;
            }

            paymentRequest.recurringPaymentRequest = request;
        }

        // Create an Apple Pay session (must be in user gesture handler).
        const session = new ApplePaySession(sessionVersion, paymentRequest);

        // Handle merchant validation.
        session.onvalidatemerchant = async (event) => {
            try {
                const validateResult = await applePay.validateMerchant({
                    validationUrl: event.validationURL,
                });
                session.completeMerchantValidation(validateResult.merchantSession);
            } catch (error) {
                console.error('[Apple Pay] Merchant validation failed:', error);
                session.abort();
                this.allowResubmission();
            }
        };

        let authorized = false;

        // Handle payment authorization.
        session.onpaymentauthorized = async (event) => {
            authorized = true;
            let status = ApplePaySession.STATUS_FAILURE;

            try {
                // Create an order.
                const orderId = await this.processPaymentForm('apple_pay');

                // Confirm the order with PayPal.
                await applePay.confirmOrder({
                    orderId: orderId,
                    token: event.payment.token,
                    billingContact: event.payment.billingContact,
                });

                // Complete transaction (Apple Pay only supports capture intent).
                const completionError = await this.completePayPalTransaction(orderId, 'payment', paymentMethod, 'apple_pay');

                if (!completionError) {
                    status = ApplePaySession.STATUS_SUCCESS;
                }
            } catch (error) {
                if (this.redirecting) {
                    // A held order completed instead: the page is going to the thank-you page.
                    status = ApplePaySession.STATUS_SUCCESS;
                } else {
                    console.error('[Apple Pay] Payment failed:', error);
                    // An empty message means the page already shows the validation errors.
                    this.setPayPalError(paymentMethod.element, error?.message ?? MeprPayPalVaultingGateway.payment_failed);
                    this.allowResubmission();
                }
            }

            // Either status closes the sheet. Apple closes it by itself after its 30-second limit, and this call then throws.
            try {
                session.completePayment(status);
            } catch (error) {
                console.warn('[Apple Pay] The payment sheet had already closed:', error);
            }
        };

        // Handle cancellation. Apple also cancels the session when its 30-second limit passes while an
        // authorized payment is still being completed; that payment's handler then releases the form or redirects.
        session.oncancel = () => {
            if (!authorized) {
                this.allowResubmission();
            }
        };

        // Start the session immediately (synchronously in user gesture handler).
        session.begin();
    }

    /**
     * Render the Google Pay button into the container element for buttons.
     * Uses Google's native PaymentsClient API, similar to the Apple Pay pattern.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {HTMLElement} buttonsElement The container element for buttons.
     * @return {Promise<void>}
     */
    async renderGooglePayButton(paymentMethod, buttonsElement) {
        const { paypal } = paymentMethod;

        // Check if Google Pay SDK is loaded at class level.
        if (!MeprPayPalVaultingForm.googlePaySDKPromise) {
            return;
        }

        // Wait for SDK to be ready.
        try {
            await MeprPayPalVaultingForm.googlePaySDKPromise;
        } catch (e) {
            console.error('[Google Pay] Failed to load SDK:', e);
            return;
        }

        // Check if Google Pay is supported in the browser.
        if (!MeprPayPalVaultingForm.isGooglePaySupported()) {
            return;
        }

        // Get the Google Pay instance and configuration from PayPal.
        const googlePay = paypal.Googlepay();

        let googlePayConfig;
        try {
            googlePayConfig = await googlePay.config();
        } catch (e) {
            console.error('[Google Pay] Failed to get config:', e);
            return;
        }

        // Store references for later use.
        paymentMethod.googlePay = googlePay;
        paymentMethod.googlePayConfig = googlePayConfig;

        // Create Google PaymentsClient.
        const paymentsClient = new google.payments.api.PaymentsClient({
            environment: paymentMethod.baseConfig.environment === 'production' ? 'PRODUCTION' : 'TEST',
            paymentDataCallbacks: {
                onPaymentAuthorized: (paymentData) => this.onGooglePaymentAuthorized(paymentMethod, paymentData),
            },
        });

        // Store client for cleanup.
        paymentMethod.googlePaymentsClient = paymentsClient;

        // Check if ready to pay.
        const isReadyToPayRequest = {
            apiVersion: 2,
            apiVersionMinor: 0,
            allowedPaymentMethods: googlePayConfig.allowedPaymentMethods,
        };

        try {
            const response = await paymentsClient.isReadyToPay(isReadyToPayRequest);
            if (!response.result) {
                return;
            }
        } catch (e) {
            console.error('[Google Pay] isReadyToPay failed:', e);
            return;
        }

        // Create and render the Google Pay button.
        const button = paymentsClient.createButton({
            onClick: () => this.onGooglePayButtonClicked(paymentMethod),
            buttonColor: 'black',
            buttonType: 'plain',
            buttonSizeMode: 'fill',
        });

        // Set a consistent button height.
        button.style.height = MeprPayPalVaultingGateway.button_height + 'px';

        // Append button to container.
        buttonsElement.appendChild(button);

        // Store button reference for cleanup.
        paymentMethod.googlePayButton = button;
    }

    /**
     * Handle Google Pay button click.
     *
     * @param {Object} paymentMethod The payment method object.
     * @return {Promise<void>}
     */
    async onGooglePayButtonClicked(paymentMethod) {
        if (this.submitting) {
            return;
        }

        const { element, googlePaymentsClient, googlePayConfig } = paymentMethod;

        // Validate the form before showing the Google Pay sheet.
        if (!this.validateForm(element)) {
            return;
        }

        this.submitting = true;
        this.showLoadingState();

        // Build payment data request.
        const paymentDataRequest = {
            apiVersion: 2,
            apiVersionMinor: 0,
            allowedPaymentMethods: googlePayConfig.allowedPaymentMethods,
            merchantInfo: {
                ...googlePayConfig.merchantInfo,
                // Add merchantName if not already present (required for SCA compliance).
                merchantName: googlePayConfig.merchantInfo.merchantName || MeprPayPalVaultingGateway.google_pay_merchant_name,
            },
            transactionInfo: {
                countryCode: googlePayConfig.countryCode,
                currencyCode: paymentMethod.baseConfig.currency,
                totalPriceStatus: 'FINAL',
                totalPrice: paymentMethod.amount,
            },
            callbackIntents: ['PAYMENT_AUTHORIZATION'],
        };

        try {
            await googlePaymentsClient.loadPaymentData(paymentDataRequest);
        } catch (error) {
            // The sheet can close while a payment it stopped waiting for is still running; that payment
            // releases the form or goes to the thank-you page when it ends.
            if (this.googlePayment || this.redirecting) {
                return;
            }

            // Only show an error if the user didn't cancel.
            if (error?.statusCode !== 'CANCELED') {
                console.error('[Google Pay] Payment failed:', error);
                this.setPayPalError(element, error?.message || MeprPayPalVaultingGateway.payment_failed);
            }

            this.allowResubmission();
        }
    }

    /**
     * Handle Google Pay payment authorization.
     * Called automatically by Google PaymentsClient when user authorizes payment.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {Object} paymentData The payment data from Google Pay.
     * @return {Promise<Object>} Transaction state result.
     */
    onGooglePaymentAuthorized(paymentMethod, paymentData) {
        // One Google Pay payment at a time: the sheet stays open after it stops waiting and can
        // authorize again, so a second Pay gets the running payment's answer instead of starting another.
        if (!this.googlePayment) {
            this.googlePayment = this.authorizeGooglePayment(paymentMethod, paymentData).finally(() => {
                this.googlePayment = null;
            });
        }

        return this.googlePayment;
    }

    /**
     * Run one Google Pay payment: create the order, confirm it with PayPal and complete it.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {Object} paymentData The payment data from Google Pay.
     * @return {Promise<Object>} Transaction state result.
     */
    async authorizeGooglePayment(paymentMethod, paymentData) {
        const { element, googlePay } = paymentMethod;

        // The sheet stays open after an error and can authorize again, so lock the form for each attempt.
        this.submitting = true;
        this.showLoadingState();

        try {
            // Create an order on the backend.
            const orderId = await this.processPaymentForm('google_pay');

            // Confirm the order with PayPal using Google Pay payment method data.
            const confirmResult = await googlePay.confirmOrder({
                orderId: orderId,
                paymentMethodData: paymentData.paymentMethodData,
            });

            // The 3D Secure challenge can only open once the Google Pay sheet has
            // closed, and the sheet stays open until this callback resolves. Close
            // the sheet and run the challenge and completion on the page.
            if (confirmResult?.status === 'PAYER_ACTION_REQUIRED') {
                void this.completeGooglePayThreeDSecure(paymentMethod, orderId);
                return { transactionState: 'SUCCESS' };
            }

            // Complete the transaction, showing the page's error in the sheet if it fails.
            const completionError = await this.completePayPalTransaction(orderId, 'payment', paymentMethod, 'google_pay');

            if (completionError) {
                return MeprPayPalVaultingForm.googlePayError(completionError);
            }

            return { transactionState: 'SUCCESS' };
        } catch (error) {
            // A held order completed instead: the page is going to the thank-you page.
            if (this.redirecting) {
                return { transactionState: 'SUCCESS' };
            }

            // An empty message means the page already shows the validation errors; the sheet still needs one.
            console.error('[Google Pay] Payment authorization failed:', error);
            this.setPayPalError(element, error?.message ?? MeprPayPalVaultingGateway.payment_failed);
            this.allowResubmission();
            return MeprPayPalVaultingForm.googlePayError(error?.message || MeprPayPalVaultingGateway.payment_failed);
        }
    }

    /**
     * Run the Google Pay 3D Secure challenge on the page, then complete the transaction.
     * The Google Pay sheet is closed by then, so the page reports the outcome.
     *
     * The challenge resolves with a liability shift of 'UNKNOWN' when the buyer
     * closes or cancels it or it errors, and 'NO' when the enrolled card failed
     * or was refused authentication. Any other result, including none,
     * completes the payment.
     *
     * @param {Object} paymentMethod The payment method object.
     * @param {string} orderId The PayPal order ID.
     * @return {Promise<void>}
     */
    async completeGooglePayThreeDSecure(paymentMethod, orderId) {
        let canComplete;

        try {
            const result = await paymentMethod.googlePay.initiatePayerAction({ orderId: orderId });
            canComplete = !['UNKNOWN', 'NO'].includes(result?.liabilityShift);
        } catch (error) {
            console.error('[Google Pay] 3D Secure authentication failed:', error);
            canComplete = false;
        }

        if (!canComplete) {
            this.showVerificationIncomplete(paymentMethod);
            return;
        }

        await this.completePayPalTransaction(orderId, 'payment', paymentMethod, 'google_pay');
    }

    /**
     * Process the payment form submission.
     * The backend determines whether to create an order or setup token based on payment amount.
     *
     * @param {string} paymentSource The payment source the order is created with.
     * @return {Promise<string>} A promise that resolves to the order ID or setup token ID.
     */
    async processPaymentForm(paymentSource) {
        const selectedPaymentMethod = this.getSelectedPaymentMethod();

        if (!selectedPaymentMethod) {
            throw new Error('Payment method not found');
        }

        // Clear any previous errors.
        this.clearErrors(selectedPaymentMethod.element);

        // A held order, whose completion is running, completed or had an unknown outcome, may have
        // been paid, so its outcome is settled before another is created.
        if (this.heldCompletion) {
            await this.recheckHeldCompletion();
        }

        const formData = new FormData(this.form);

        // Add action based on the form type.
        formData.append('action', 'mepr_process_' + this.type + '_form');
        formData.append('mepr_current_url', document.location.href);
        formData.append('mepr_paypal_payment_method', paymentSource);

        // Report the SDK options this form mounted (minus the wallet-sheet
        // config), so the server can reject a submission whose checkout
        // state has changed.
        if (selectedPaymentMethod.sdkOptions) {
            const sdkContext = { ...selectedPaymentMethod.sdkOptions };
            delete sdkContext.recurringPaymentRequest;
            formData.append('mepr_paypal_sdk_context', JSON.stringify(sdkContext));
        }

        // We don't want to hit our non-Ajax routes for processing the signup or payment forms.
        formData.delete('mepr_process_signup_form');
        formData.delete('mepr_process_payment_form');

        let response;
        try {
            response = await fetch(
                MeprPayPalVaultingGateway.ajax_url,
                {
                    method: 'POST',
                    body: formData
                }
            );
        } catch (error) {
            throw new Error(MeprPayPalVaultingGateway.request_failed);
        }

        jQuery(document).trigger('meprNonceHeaders', [response.headers]);

        let data;
        try {
            data = await response.json();
        } catch (error) {
            throw new Error(MeprPayPalVaultingGateway.invalid_response);
        }

        if (data.success) {
            // Keep the checkout token for the completion request, keyed by the
            // order ID/setup token ID so concurrent payment flows on the same
            // form can't clobber each other's tokens, and hand the PayPal SDK
            // the bare ID string it expects.
            this.checkoutTokens[data.data.id] = data.data.checkout_token;
            return data.data.id;
        }

        // Handle errors.
        if (data.data) {
            if (data.data.checkout_state_changed) {
                // Force a checkout-state refresh, which updates the invoice,
                // the price string, and the PayPal buttons together, so the
                // user can re-confirm the payment with the correct terms.
                jQuery(this.form).trigger('meprUpdateCheckoutState', [true]);
                throw new Error(MeprPayPalVaultingGateway.checkout_state_changed);
            } else if (data.data.errors) {
                this.handleValidationErrors(data.data.errors);
                // Throw with an empty message because errors are already displayed by handleValidationErrors().
                // The onError callback will skip showing a duplicate error when the message is empty.
                throw new Error('');
            } else {
                throw new Error(data.data);
            }
        } else {
            throw new Error(MeprPayPalVaultingGateway.invalid_response);
        }
    }

    /**
     * Process the payment form for a card fields submission.
     * Keeps the error so handleSubmit() can show it, since the card fields reject
     * submit() with an error of their own that does not carry it.
     *
     * @return {Promise<string>} A promise that resolves to the order ID or setup token ID.
     */
    async processCardFieldsForm() {
        try {
            return await this.processPaymentForm('card');
        } catch (error) {
            this.cardFieldsError = error;
            throw error;
        }
    }

    /**
     * Get the checkout token that authorizes completing the given transaction.
     *
     * The token is normally captured from the create-order response, keyed by
     * the order ID/setup token ID. After a PayPal App Switch round trip the
     * page reloads and those in-memory values are lost, so fall back to the
     * token on the return URL, then to the hidden field of the two-page
     * checkout payment form.
     *
     * @param {string} id The PayPal order ID or setup token ID being completed.
     * @return {string} The checkout token, or an empty string if unavailable.
     */
    getCheckoutToken(id) {
        // The URL and form-field fallbacks are intentionally not scoped to the
        // order/setup-token ID: after an App Switch reload the return URL carries
        // only the token for the resumed order, and a token that doesn't match the
        // transaction being completed is rejected by server-side verification.
        return this.checkoutTokens[id] ||
            new URLSearchParams(window.location.search).get('mepr_checkout_token') ||
            this.form.querySelector('[name="mepr_checkout_token"]')?.value ||
            '';
    }

    /**
     * Complete the held PayPal order or setup token, or wait for its completion when one is running.
     *
     * Returns when the site refused the completion, with the hold released, so a new order can be
     * created. Throws when it completed, so the payment flow that asked for a new order stops while
     * the page goes to the thank-you page, and throws the held message when the outcome is still unknown.
     *
     * @return {Promise<void>}
     */
    async recheckHeldCompletion() {
        const held = this.heldCompletion;

        // One request at a time: an attempt made while a completion or re-check runs waits for its outcome.
        if (!this.heldCheck) {
            this.heldCheck = this.requestCompletion(held.id, held.type, held.paymentMethod, held.paymentSource)
                .finally(() => {
                    this.heldCheck = null;
                });
        }

        const result = await this.heldCheck;

        if (result.outcome === 'completed') {
            this.redirectTo(result.url);
            throw new Error('The held order was completed.');
        }

        if (result.outcome === 'unknown') {
            throw new Error(this.heldCompletionMessage(held.type === 'payment'));
        }

        if (this.heldCompletion === held) {
            this.heldCompletion = null;
        }
    }

    /**
     * Completes a PayPal transaction (either capture payment or confirm setup token).
     *
     * The order or setup token is held from the moment its completion is sent until the site
     * refuses it: an attempt made while the request runs waits for its answer, and an attempt
     * after an unknown answer completes it again, instead of creating another.
     *
     * @param {string} id The PayPal order ID or setup token ID.
     * @param {string} type The transaction type: 'payment' or 'setup'.
     * @param {Object} paymentMethod The payment method object.
     * @param {string} paymentSource The payment source the transaction was created with.
     * @return {Promise<string>} An empty string when the transaction completed and the page is redirecting,
     *                           otherwise the error message shown on the page.
     */
    async completePayPalTransaction(id, type, paymentMethod, paymentSource) {
        // Ensure the loading state is shown (should already be shown from onClick/handleSubmit).
        this.showLoadingState();

        const isPayment = type === 'payment';
        const request = this.requestCompletion(id, type, paymentMethod, paymentSource);
        let errorMessage;

        // The order is held while its completion runs, so an attempt made meanwhile, such as a second
        // Pay in a wallet sheet that stopped waiting, waits for this answer instead of creating another.
        if (this.type !== 'update_account') {
            const check = request.finally(() => {
                if (this.heldCheck === check) {
                    this.heldCheck = null;
                }
            });

            this.heldCompletion = { id, type, paymentMethod, paymentSource };
            this.heldCheck = check;
        }

        const result = await request;

        if (result.outcome === 'completed') {
            this.redirectTo(result.url);
            return '';
        }

        if (result.outcome === 'failed') {
            if (this.heldCompletion?.id === id) {
                this.heldCompletion = null;
            }

            errorMessage = result.message;
        } else if (this.type === 'update_account') {
            // Replacing the card on an account creates no subscription, so that form asks for another try.
            errorMessage = MeprPayPalVaultingGateway.update_failed;
        } else {
            errorMessage = this.heldCompletionMessage(isPayment);
        }

        // Show error at form level.
        const hasErrors = this.form.querySelector('.mepr-form-has-errors');
        if (hasErrors) {
            hasErrors.textContent = errorMessage;
            hasErrors.style.display = 'inline';
        }

        this.allowResubmission();
        return errorMessage;
    }

    /**
     * Ask the site to complete a PayPal transaction (capture a payment or confirm a setup token).
     *
     * @param {string} id The PayPal order ID or setup token ID.
     * @param {string} type The transaction type: 'payment' or 'setup'.
     * @param {Object} paymentMethod The payment method object.
     * @param {string} paymentSource The payment source the transaction was created with.
     * @return {Promise<Object>} The outcome: `{outcome: 'completed', url}` with the thank-you page URL,
     *                           `{outcome: 'failed', message}` when the site refused it, so nothing was taken,
     *                           or `{outcome: 'unknown'}`, when the payment may have been taken.
     */
    async requestCompletion(id, type, paymentMethod, paymentSource) {
        const isPayment = type === 'payment';
        const idParam = isPayment ? 'mepr_paypal_order_id' : 'mepr_paypal_setup_token_id';
        const errorContext = isPayment ? 'Payment capture' : 'Setup token confirmation';
        const abort = new AbortController();
        const timeout = setTimeout(() => abort.abort(), MeprPayPalVaultingForm.completionTimeout);

        try {
            const formData = new FormData();

            // For account updates, use a different action and include subscription data.
            if (this.type === 'update_account') {
                formData.append('action', 'mepr_paypal_vaulting_complete_account_update');
                formData.append('mepr_subscription_id', this.form.querySelector('[name="mepr_subscription_id"]').value);
                formData.append('_ajax_nonce', this.form.querySelector('[name="_ajax_nonce"]').value);
            } else {
                formData.append('action', 'mepr_paypal_vaulting_complete_transaction');
                formData.append('mepr_paypal_payment_method_id', paymentMethod.id);
                formData.append('mepr_paypal_transaction_type', type);
                formData.append('mepr_checkout_token', this.getCheckoutToken(id));
            }

            formData.append(idParam, id);
            formData.append('mepr_paypal_payment_method', paymentSource);
            formData.append('mepr_current_url', document.location.href);

            const response = await fetch(
                MeprPayPalVaultingGateway.ajax_url,
                {
                    method: 'POST',
                    body: formData,
                    signal: abort.signal
                }
            );

            const data = await response.json();

            if (response.ok && data?.success === true) {
                return { outcome: 'completed', url: data.data };
            }

            // The site's own failure answer carries the message to show. Any other answer, such as an error page
            // from a proxy in front of the site, can arrive after the payment was taken or the subscription created.
            if (response.ok && data?.success === false) {
                const message = data.data || this.completionFailedMessage(isPayment);
                console.error(`${errorContext} failed:`, message);

                return { outcome: 'failed', message };
            }

            console.error(`Unexpected answer during ${errorContext.toLowerCase()} (HTTP ${response.status}):`, data);
        } catch (e) {
            // The request failed, timed out or the response was unreadable, so the outcome is unknown.
            console.error(`Error during ${errorContext.toLowerCase()}:`, e);
        } finally {
            clearTimeout(timeout);
        }

        return { outcome: 'unknown' };
    }

    /**
     * Go to the thank-you page. While the page leaves, the payment flows show no errors.
     *
     * @param {string} url The thank-you page URL.
     * @return {void}
     */
    redirectTo(url) {
        this.redirecting = true;
        window.location.href = url;
    }

    /**
     * The message shown when completing a transaction failed and the server sent no message of its own.
     *
     * @param {boolean} isPayment Whether the transaction is a payment.
     * @return {string} The localized message.
     */
    completionFailedMessage(isPayment) {
        if (this.type === 'update_account') {
            return MeprPayPalVaultingGateway.update_failed;
        }

        return isPayment ? MeprPayPalVaultingGateway.payment_failed : MeprPayPalVaultingGateway.subscription_failed;
    }

    /**
     * The message shown while a PayPal order or setup token is held because its outcome is unknown.
     *
     * @param {boolean} isPayment Whether the transaction is a payment.
     * @return {string} The localized message.
     */
    heldCompletionMessage(isPayment) {
        return isPayment ? MeprPayPalVaultingGateway.payment_held : MeprPayPalVaultingGateway.subscription_held;
    }

    /**
     * Destroy existing buttons and card fields.
     *
     * @param {Object} paymentMethod The payment method object.
     * @return {void}
     */
    destroyPaymentMethod(paymentMethod) {
        // Close buttons if they exist. There is one instance per rendered funding source.
        const buttonInstances = Array.isArray(paymentMethod.buttons) ? paymentMethod.buttons : [];

        buttonInstances.forEach(buttons => {
            if (typeof buttons.close !== 'function') {
                return;
            }

            try {
                buttons.close();
            } catch (e) {
                console.warn('Error closing PayPal buttons:', e);
            }
        });

        // Remove the Apple Pay button if it exists.
        if (paymentMethod.applePayButton) {
            paymentMethod.applePayButton.remove();
            delete paymentMethod.applePayButton;
        }

        // Remove the Google Pay button if it exists.
        if (paymentMethod.googlePayButton) {
            paymentMethod.googlePayButton.remove();
            delete paymentMethod.googlePayButton;
        }

        // Clear Google Pay references.
        delete paymentMethod.googlePaymentsClient;
        delete paymentMethod.googlePay;
        delete paymentMethod.googlePayConfig;

        // Close individual card fields if they exist.
        if (paymentMethod.numberField && typeof paymentMethod.numberField.close === 'function') {
            try {
                paymentMethod.numberField.close();
            } catch (e) {
                console.warn('Error closing number field:', e);
            }
        }

        if (paymentMethod.expiryField && typeof paymentMethod.expiryField.close === 'function') {
            try {
                paymentMethod.expiryField.close();
            } catch (e) {
                console.warn('Error closing expiry field:', e);
            }
        }

        if (paymentMethod.cvvField && typeof paymentMethod.cvvField.close === 'function') {
            try {
                paymentMethod.cvvField.close();
            } catch (e) {
                console.warn('Error closing CVV field:', e);
            }
        }

        // Clear button container HTML.
        const buttonsElement = paymentMethod.element.querySelector('.mepr-paypal-vaulting-buttons');
        if (buttonsElement) {
            buttonsElement.innerHTML = '';
        }

        // Clear card field containers.
        ['mepr-card-field-number', 'mepr-card-field-expiry', 'mepr-card-field-cvv'].forEach(cls => {
            const container = paymentMethod.element.querySelector('.' + cls);
            if (container) {
                container.innerHTML = '';
            }
        });

        // Clear references.
        delete paymentMethod.buttons;
        delete paymentMethod.cardFields;
        delete paymentMethod.numberField;
        delete paymentMethod.expiryField;
        delete paymentMethod.cvvField;
    }

    /**
     * Rebuild the payment method with current properties.
     *
     * @param {Object} paymentMethod The payment method object.
     * @return {Promise<void>}
     */
    async rebuildPaymentMethod(paymentMethod) {
        // Destroy existing elements.
        this.destroyPaymentMethod(paymentMethod);

        // Build the complete config from current paymentMethod properties.
        const completeConfig = this.buildCompleteConfig(
            paymentMethod.baseConfig,
            paymentMethod.intent,
            paymentMethod.vault
        );
        const cacheKey = completeConfig.dataNamespace;

        // Load PayPal SDK (might be cached).
        if (!MeprPayPalVaultingForm.paypalSDKCache[cacheKey]) {
            MeprPayPalVaultingForm.paypalSDKCache[cacheKey] = window.paypalLoadScript(completeConfig);
        }

        paymentMethod.paypal = await MeprPayPalVaultingForm.paypalSDKCache[cacheKey];

        // Render with the current configuration.
        await this.renderPaymentMethod(paymentMethod);
    }

    /**
     * Clear all errors for the form and for a specific payment method element.
     *
     * @param {HTMLElement} element The payment method element.
     * @return {void}
     */
    clearErrors(element) {
        // Clear PayPal-specific errors for this payment method.
        this.setPayPalError(element, '');

        // Clear validation errors from labels.
        this.form.querySelectorAll('.mepr-validation-error').forEach(errorSpan => {
            errorSpan.remove();
        });

        // Clear top-level error messages.
        this.form.querySelectorAll('.mepr-top-error').forEach(errorDiv => {
            errorDiv.remove();
        });

        // Clear general form errors.
        const hasErrors = this.form.querySelector('.mepr-form-has-errors');
        if (hasErrors) {
            hasErrors.style.display = 'none';
        }
    }

    /**
     * Validate the form before processing payment.
     * Clears previous errors and validates all visible inputs.
     *
     * @param {HTMLElement} element The payment method element.
     * @return {boolean} True if form is valid, false otherwise.
     */
    validateForm(element) {
        // Clear any previous errors.
        this.clearErrors(element);

        // Validate all visible form inputs.
        if (typeof window.meprValidateInput === 'function') {
            this.form.querySelectorAll('.mepr-form-input').forEach(input => {
                if (this.isVisible(input)) {
                    window.meprValidateInput(input, true);
                }
            });

            // Check for validation errors.
            const invalidInputs = Array.from(this.form.querySelectorAll('.invalid')).filter(
                input => this.isVisible(input)
            );

            return invalidInputs.length === 0;
        }

        return true;
    }

    /**
     * Shows the loading state by disabling the Submit button and showing the loading indicator.
     *
     * @return {void}
     */
    showLoadingState() {
        const submit = this.form.querySelector('.mepr-submit');
        if (submit) {
            submit.disabled = true;
        }

        const loading = this.form.querySelector('.mepr-loading-gif');
        if (loading) {
            loading.style.display = 'inline';
        }
    }

    /**
     * Allows form resubmission by re-enabling the Submit button and hiding the loading indicator.
     *
     * @return {void}
     */
    allowResubmission() {
        this.submitting = false;

        const submit = this.form.querySelector('.mepr-submit');
        if (submit) {
            submit.disabled = false;
        }

        const loading = this.form.querySelector('.mepr-loading-gif');
        if (loading) {
            loading.style.display = 'none';
        }
    }

    /**
     * Handles PayPal errors.
     *
     * @param {Error} err The error object.
     * @return {void}
     */
    onError(err) {
        // A held order completed instead: the page is going to the thank-you page.
        if (this.redirecting) {
            return;
        }

        const selectedPaymentMethod = this.getSelectedPaymentMethod();

        // Only show an error message if one exists.
        // Validation errors are shown by handleValidationErrors() and throw with empty message.
        if (selectedPaymentMethod?.element && err?.message) {
            this.setPayPalError(selectedPaymentMethod.element, err.message);
        }

        this.allowResubmission();
    }

    /**
     * Handles PayPal order cancellation.
     *
     * @return {void}
     */
    onCancel() {
        this.allowResubmission();
    }

    /**
     * Shows that the 3D Secure check did not complete and lets the buyer try again.
     *
     * @param {Object} paymentMethod The payment method object.
     * @return {void}
     */
    showVerificationIncomplete(paymentMethod) {
        this.setPayPalError(paymentMethod.element, MeprPayPalVaultingGateway.verification_incomplete);
        this.allowResubmission();
    }

    /**
     * Complete a card fields transaction unless its 3D Secure check did not complete.
     * A liability shift of 'UNKNOWN' means authentication was unavailable or errored.
     * 'NO' completes the transaction: for card fields it can mean a card that is not
     * enrolled for 3D Secure, which PayPal says to accept.
     *
     * @param {string} id The PayPal order ID or setup token ID.
     * @param {string} type The transaction type: 'payment' or 'setup'.
     * @param {Object} paymentMethod The payment method object.
     * @param {string|undefined} liabilityShift The liability shift PayPal reported, if 3D Secure ran.
     * @return {Promise<void>}
     */
    async completeCardFieldsTransaction(id, type, paymentMethod, liabilityShift) {
        if (liabilityShift === 'UNKNOWN') {
            this.showVerificationIncomplete(paymentMethod);
            return;
        }

        await this.completePayPalTransaction(id, type, paymentMethod, 'card');
    }

    /**
     * Handles form submission for PayPal Vaulting payments.
     *
     * Note: PayPal buttons are rendered in iframes and cannot be clicked programmatically.
     * Card fields can be submitted programmatically using the submit() method.
     *
     * @param {Event} e The form 'submit' event.
     * @return {void}
     */
    async handleSubmit(e) {
        const selectedPaymentMethod = this.getSelectedPaymentMethod();

        if (selectedPaymentMethod) {
            // For SPC, check if the payment methods wrapper is visible.
            if (this.type === 'signup') {
                const paymentMethodsWrapper = this.form.querySelector('.mepr-payment-methods-wrapper');

                if (paymentMethodsWrapper && !this.isVisible(paymentMethodsWrapper)) {
                    return;
                }
            }

            e.preventDefault();

            if (this.submitting) {
                return;
            }

            this.submitting = true;
            this.showLoadingState();

            // Clear any previous errors.
            this.clearErrors(selectedPaymentMethod.element);

            // If card fields are available and eligible, submit the card fields.
            if (selectedPaymentMethod.cardFields) {
                this.cardFieldsError = null;

                try {
                    const state = await selectedPaymentMethod.cardFields.getState();

                    // Submit only if the current state of the form is valid.
                    if (state.isFormValid) {
                        const billingAddress = this.getBillingAddress();

                        if (Object.keys(billingAddress).length > 0) {
                            await selectedPaymentMethod.cardFields.submit({ billingAddress });
                        } else {
                            await selectedPaymentMethod.cardFields.submit();
                        }
                    } else {
                        this.setPayPalError(
                            selectedPaymentMethod.element,
                            MeprPayPalVaultingGateway.card_fields_invalid
                        );
                        this.allowResubmission();
                    }
                } catch (error) {
                    // A held order completed instead: the page is going to the thank-you page.
                    if (this.redirecting) {
                        return;
                    }

                    // Extract user-friendly error message from PayPal error response. Saving a card charges
                    // nothing, so its fallback names the subscription or the payment method instead.
                    const paypalMessage = error?.data?.body?.details?.[0]?.description ||
                                        error?.data?.body?.message ||
                                        (selectedPaymentMethod.intent === 'capture'
                                            ? MeprPayPalVaultingGateway.card_payment_failed
                                            : this.completionFailedMessage(false));

                    // Prefer the error from processing the form, which is empty when validation errors are already shown.
                    const errorMessage = this.cardFieldsError?.message ?? paypalMessage;

                    this.setPayPalError(selectedPaymentMethod.element, errorMessage);
                    this.allowResubmission();
                    console.error('Card field submission error:', error);
                }
            } else {
                // Show an error when card fields are not available.
                this.setPayPalError(
                    selectedPaymentMethod.element,
                    MeprPayPalVaultingGateway.use_paypal_buttons
                );
                this.allowResubmission();
            }
        }
    }

    /**
     * Sets the error message for the specified payment method element.
     *
     * @param {HTMLElement} element The payment method element containing the error div.
     * @param {string} error The error message to be displayed.
     * @return {void}
     */
    setPayPalError(element, error) {
        const errorsDiv = element.querySelector('.mepr-paypal-vaulting-errors');
        if (errorsDiv) {
            errorsDiv.textContent = error;
            errorsDiv.style.display = error ? 'block' : 'none';
        }
    }

    /**
     * Retrieves the selected payment method from the available payment methods.
     *
     * If it's the Single Page Checkout, it checks the selected payment method based on user input.
     * Otherwise, it returns the first payment method.
     *
     * @return {Object|undefined} The selected payment method object if found, or undefined if no method is selected or available.
     */
    getSelectedPaymentMethod() {
        if (this.type === 'signup') {
            const paymentMethodId = this.form.querySelector('input[name="mepr_payment_method"]:checked')?.value;
            return this.paymentMethods.find(({id}) => id === paymentMethodId);
        } else {
            return this.paymentMethods[0];
        }
    }

    /**
     * Handles payment method changes for Single Page Checkout.
     *
     * Toggles the Submit button visibility based on whether PayPal is selected
     * and whether card fields are enabled. If PayPal is selected without card fields,
     * the Submit button is hidden since users must use PayPal buttons instead.
     *
     * @param {string} selectedId The ID of the newly selected payment method.
     * @return {void}
     */
    handlePaymentMethodChanged(selectedId) {
        const selectedPaymentMethod = this.getSelectedPaymentMethod();

        // If PayPal is selected and no card fields, hide the Submit button.
        if (selectedPaymentMethod && selectedPaymentMethod.id === selectedId && !selectedPaymentMethod.cardFields) {
            this.form.classList.add('mepr-paypal-vaulting-hide-submit');
        } else {
            // Not PayPal, or PayPal with card fields - remove our class.
            this.form.classList.remove('mepr-paypal-vaulting-hide-submit');
        }
    }

    /**
     * Retrieves the billing address by mapping form fields to PayPal's billing address format.
     *
     * @return {Object} An object containing the billing address information if found,
     *                  or an empty object if no information is available.
     */
    getBillingAddress() {
        const billingAddress = {};
        const fieldMap = {
            addressLine1: 'mepr-address-one',
            addressLine2: 'mepr-address-two',
            adminArea2: 'mepr-address-city',
            adminArea1: 'mepr-address-state',
            countryCode: 'mepr-address-country',
            postalCode: 'mepr-address-zip'
        };

        const getAddressValue = (fieldName) => {
            // Handle both input and select elements.
            const field = this.form.querySelector(`input[name="${fieldName}"], select[name="${fieldName}"]`);
            let value = field ? field.value : MeprPayPalVaultingGateway.userinfo[fieldName];

            return typeof value === 'string' && value.length ? value : null;
        };

        Object.entries(fieldMap).forEach(([key, field]) => {
            const value = getAddressValue(field);

            if (value) {
                billingAddress[key] = value;
            }
        });

        // PayPal requires country_code if the billing address is provided.
        // Only return the billing address if a country is present.
        if (!billingAddress.countryCode) {
            return {};
        }

        return billingAddress;
    }

    /**
     * Determines if a given DOM element is visible within the document.
     *
     * @param {HTMLElement} element The DOM element to check for visibility.
     * @return {boolean} Returns true if the element is visible, otherwise false.
     */
    isVisible(element) {
        return !!(element.offsetWidth || element.offsetHeight || element.getClientRects().length);
    }

    /**
     * Handles and processes validation errors for a form.
     *
     * This function takes an object or array of validation errors, identifies the specific fields associated with those errors,
     * and displays error messages either next to the relevant form fields or at the top of the form for general errors.
     *
     * @param {Object|Array} errors An object or array where the keys correspond to form field names and the values are the error messages.
     */
    handleValidationErrors(errors) {
        const topErrors = [];

        for (const [key, error] of Object.entries(errors)) {
            const field = this.form.querySelector(`[name="${key}"]`);
            const label = field?.closest('.mp-form-row')?.querySelector('.mp-form-label');

            if (this.isInteger(key) || !label) {
                topErrors.push(error);
            } else {
                const errorSpan = document.createElement('span');
                errorSpan.className = 'mepr-validation-error';
                MeprSafeMessage.render(errorSpan, error);
                label.appendChild(errorSpan);
            }
        }

        if (topErrors.length) {
            const list = document.createElement('ul');
            const wrap = document.createElement('div');

            wrap.className = 'mepr-top-error mepr_error';

            for (const error of topErrors) {
                const listItem = document.createElement('li');
                MeprSafeMessage.render(listItem, MeprPayPalVaultingGateway.top_error.replace('%s', error));
                list.appendChild(listItem);
            }

            wrap.appendChild(list);
            this.form.prepend(wrap);
        }

        const hasErrors = this.form.querySelector('.mepr-form-has-errors');
        if (hasErrors) {
            hasErrors.style.display = 'inline';
        }
    }

    /**
     * Checks if the provided value is an integer.
     *
     * @param {any} value The value to be checked.
     * @return {boolean} Returns true if the value is an integer, otherwise false.
     */
    isInteger(value) {
        return Number.isInteger(Number(value)) && !isNaN(Number(value));
    }

    /**
     * Handles checkout state updates triggered by the meprAfterCheckoutStateUpdated event.
     *
     * @param {Event} e The event object.
     * @param {Object} response The response object from the checkout state update.
     * @return {void}
     */
    async handleCheckoutStateUpdated(e, response) {
        if (response.payment_required && response.paypal_sdk_options) {
            for (const [id, newOptions] of Object.entries(response.paypal_sdk_options)) {
                const paymentMethod = this.paymentMethods.find(pm => pm.id === id);

                if (!paymentMethod) {
                    continue;
                }

                // Check if SDK params changed (intent or vault) that require rebuilding.
                const configChanged =
                    paymentMethod.intent !== newOptions.intent ||
                    paymentMethod.vault !== newOptions.vault;

                // Update PayLater messaging if amount changed.
                if (paymentMethod.amount !== newOptions.amount) {
                    const messagesContainer = paymentMethod.element.querySelector('.mepr-paypal-paylater-message');
                    if (messagesContainer) {
                        messagesContainer.setAttribute('data-pp-amount', newOptions.amount);
                    }
                }

                // Always update properties from new options.
                paymentMethod.sdkOptions = newOptions;
                paymentMethod.intent = newOptions.intent;
                paymentMethod.vault = newOptions.vault;
                paymentMethod.amount = newOptions.amount;
                paymentMethod.recurringPaymentRequest = newOptions.recurringPaymentRequest;

                if (configChanged) {
                    try {
                        await this.rebuildPaymentMethod(paymentMethod);
                    } catch (error) {
                        console.error('Error rebuilding PayPal payment method:', error);
                    }
                }
            }
        }
    }
}

document.addEventListener('DOMContentLoaded', async function () {
    // Check if the PayPal loader is available.
    if (!window.paypalLoadScript) {
        throw new Error('PayPal loader script failed to load properly');
    }

    const forms = document.querySelectorAll('.mepr-signup-form, .mepr-paypal-vaulting-payment-form');

    forms.forEach(form => {
        const instance = new MeprPayPalVaultingForm(form);

        jQuery(form)
            .on('submit', e => instance.handleSubmit(e))
            .on('meprAfterCheckoutStateUpdated', (e, response) => instance.handleCheckoutStateUpdated(e, response))
            .on('meprPaymentMethodChanged', (e, selectedId) => instance.handlePaymentMethodChanged(selectedId));
    });
});
