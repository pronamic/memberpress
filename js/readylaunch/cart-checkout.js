/**
 * MemberPress Cart Checkout — Wizard navigation, step validation, form persistence,
 * account creation AJAX, inline login, and Stripe Payment Element integration.
 *
 * Relies on MeprCartCheckout localized object (wp_localize_script):
 *   MeprCartCheckout.ajax_url     — WordPress admin-ajax.php URL
 *   MeprCartCheckout.nonce        — mepr_cart_checkout_nonce
 *   MeprCartCheckout.thankyou_url — thank-you page URL
 *   MeprCartCheckout.cart_url     — cart page URL
 *   MeprCartCheckout.available_gateways — [{id, key, label, stripe_key, ...}]
 *   MeprCartCheckout.currency     — currency code (lowercase, e.g. 'usd')
 *   MeprCartCheckout.mode         — 'wizard' or 'single'
 *   MeprCartCheckout.steps        — comma-separated step IDs
 *   MeprCartCheckout.payment_element_terms — Stripe Payment Element terms option
 *   MeprCartCheckout.i18n         — translated messages
 *
 * The module object is CartCheckout; the config is always read as window.MeprCartCheckout.
 *
 * Checkout data for form restoration is read from:
 *   #mepr-cart-checkout-form data-checkout attribute (JSON-encoded)
 *   #mepr-cart-checkout-form data-current-step attribute (integer index)
 */
(function ($) {
  'use strict';

  // ---------------------------------------------------------------------------
  // CartCheckout — main wizard object
  // ---------------------------------------------------------------------------

  var CartCheckout = {

    // Current step index (0-based).
    currentStep: 0,

    // Array of step IDs in order (e.g. ['account', 'billing', 'shipping', 'payment']).
    steps: [],

    // Whether we are in wizard mode (true) or single-page mode (false).
    isWizard: true,

    // Guard to prevent double-clicks during AJAX validation.
    isProcessing: false,

    // Payment-step settle state. _initSeq sequences overlapping prepare requests so only the
    // latest response applies (no saved-card flicker); paymentReady gates order submission so the
    // Pay/Complete button can't be clicked while the payment UI is still re-initializing.
    _initSeq: 0,
    paymentReady: false,

    // Billing / VAT change debounce timer (tax recalculation).
    billingTimer: null,

    // Debounce timer for pushing the buyer's details into the Payment Element's prefill.
    _prefillTimer: null,

    // A tax recalc is in flight, and whether a change arrived while it was.
    taxRecalcBusy: false,
    taxRecalcPending: false,

    // Per-product debounce timers for sidebar qty stepper (keyed by product ID).
    sidebarQtyTimers: {},

    // Per-product committed qty — the last server-confirmed value used for rollback.
    sidebarQtyCommitted: {},

    // Stripe.js objects (set during initPaymentStep).
    stripeInstance: null,
    stripeElements: null,
    stripePaymentElement: null,

    // The payment method type selected in the Payment Element, from its change event.
    stripePaymentType: null,

    // Which of the SEPA form's billing fields the Payment Element hides ({email, address}).
    billingFields: { email: false, address: false },

    // The payment method types the Payment Element was created with, from the mount config.
    stripePaymentMethodTypes: null,

    // Where the buyer's address comes from ('required', 'optional' or 'none'), and a logged-in
    // buyer's email and name, from the payment mount config.
    addressSource: 'none',
    buyer: null,

    // Whether the Stripe Payment Element has been mounted at least once.
    stripeElementMounted: false,

    // The deferred Elements mode ('payment' | 'setup') the Element is currently mounted in.
    // Lets initPaymentStep update the amount in place when the mode is unchanged.
    _elementsMode: null,

    // Order ID — created server-side at Pay Now (create_payment_intent for Stripe, place_order for
    // offline), never on payment-step entry. 0/null until the customer commits.
    orderId: null,

    // Selected saved payment method token (null = use new card via Stripe Elements).
    selectedSavedToken: null,

    // Whether the current cart total is $0 (free checkout mode — no Stripe required).
    isFreeCheckout: false,

    // Whether the active gateway is offline (no Stripe PI required).
    isOfflineCheckout: false,

    // The gateway instance ID selected by the user (or auto-selected when only one).
    selectedGatewayId: null,

    // ---------------------------------------------------------------------------
    // init — read DOM, set mode, restore state, bind events
    // ---------------------------------------------------------------------------

    init: function () {
      var $form = $('#mepr-cart-checkout-form');
      if (!$form.length) { return; }

      var config   = window.MeprCartCheckout || {};
      var stepStr  = $form.data('steps') || config.steps || '';
      var mode     = $form.data('mode') || config.mode || 'wizard';
      var savedIdx = parseInt($form.data('current-step'), 10) || 0;

      this.steps    = stepStr ? stepStr.split(',') : [];
      this.isWizard = ( mode !== 'single' );

      // Restore to the step the server indicated (from checkout_data.current_step).
      this.currentStep = ( savedIdx >= 0 && savedIdx < this.steps.length ) ? savedIdx : 0;

      if (this.isWizard) {
        this.restoreFormState();
        this.syncBillingStateField();
        // Reveal Customer Type when billing country is already an EU VAT country
        // (session / user-meta / browser-restored), not only on country change.
        this.syncVatFieldVisibility();
        this.showStep(this.currentStep);
      } else {
        // Single-page: show all steps.
        $('.mepr-checkout-step').show();
        this.restoreFormState();
        this.syncBillingStateField();
        this.syncVatFieldVisibility();
        // Match wizard payment-step path: mount payment UI, then tax with restored billing.
        this.initPaymentStep();
        this.recalculateTax();
      }

      this.bindEvents();

      // Keep Pay disabled when the cart has unpurchasable items (PHP sets the flag + disabled).
      if (this.isPurchaseBlocked()) {
        this.setPaymentUpdating(false);
      }

      // Browser form restore / bfcache can populate country after DOM-ready without
      // firing a change event — re-sync so Customer Type stays visible after refresh.
      var self = this;
      $(window).on('pageshow', function () {
        self.syncBillingStateField();
        self.syncVatFieldVisibility();
        self.syncBillingFields();
        var $radio = $('.mepr-gateway-radio:checked');
        if ($radio.length) {
          self.syncGatewayPanelFromRadio($radio);
        }
      });
    },

    // True when checkout rendered with unpurchasable cart items (already subscribed, etc.).
    isPurchaseBlocked: function () {
      return $('#mepr-cart-checkout-form').attr('data-purchase-blocked') === '1';
    },

    // ---------------------------------------------------------------------------
    // bindEvents — delegate all event listeners to document
    // ---------------------------------------------------------------------------

    bindEvents: function () {
      var self = this;

      // Keep the prefill and the hidden SEPA fields of the Payment Element in line with what the buyer enters.
      $(document).on('input change', '[data-step="billing"] [name^="billing["]', function () {
        self.syncBillingFields();
        self.refreshPrefill();
      });
      $(document).on('input change', '[data-step="account"] [name="account[email]"], [data-step="account"] [name="account[first_name]"], [data-step="account"] [name="account[last_name]"]', function () {
        self.refreshPrefill();
      });

      // Next / Continue button.
      $(document).on('click', '.mepr-checkout-next', function (e) {
        e.preventDefault();
        self.nextStep(e);
      });

      // Back button.
      $(document).on('click', '.mepr-checkout-back', function (e) {
        e.preventDefault();
        self.prevStep(e);
      });

      // Gateway selector — switch payment UI panels when user picks a different method.
      $(document).on('change', '.mepr-gateway-radio', function () {
        var $radio     = $(this);
        var gatewayKey = $radio.data('gatewayKey');
        var gatewayId  = $radio.val();
        var prevId     = self.selectedGatewayId;

        self.syncGatewayPanelFromRadio($radio);

        if (gatewayKey === 'stripe') {
          $('#mepr-saved-methods-wrapper').show();
        }

        // Tear down the Element when leaving Stripe or switching Stripe accounts.
        // Coupon/tax refreshes on the same gateway keep the mounted Element.
        if (gatewayKey !== 'stripe' || String(gatewayId) !== String(prevId)) {
          self.resetStripeElement();
        }

        // Re-initialise the payment step for the newly selected gateway.
        self.orderId = null;
        self.initPaymentStep();
      });

      // Completed step circle click — jump backward to that step (wizard only).
      // Clicking a completed step in the progress bar lets the user revise an
      // earlier step without having to press Back multiple times.
      $(document).on('click keydown', '.mepr-checkout-progress__step.is-complete', function (e) {
        // Allow keyboard activation (Enter or Space) for accessibility.
        if (e.type === 'keydown' && e.which !== 13 && e.which !== 32) { return; }
        if (e.type === 'keydown') { e.preventDefault(); }

        var targetIndex = parseInt($(this).data('step-index'), 10);
        if (isNaN(targetIndex) || targetIndex >= self.currentStep) { return; }

        // Save current field data before jumping back (non-blocking).
        self.saveStepData(function () {});
        self.showStep(targetIndex, 'backward');
      });

      // Place Order button (stub for Plan 05).
      $(document).on('click', '#mepr-cart-place-order', function (e) {
        e.preventDefault();
        if (self.isPurchaseBlocked() || $(this).prop('disabled')) {
          return;
        }
        self.placeOrder(e);
      });

      // Checking a consent box clears its invalid state and the error message.
      $(document).on('change', '.mepr-checkout-consent input[type="checkbox"]', function () {
        if (this.checked) {
          $(this).closest('.mepr-checkout-consent').removeClass('invalid');
          $('#mepr-cart-payment-errors').hide().text('');
        }
      });

      // Free checkout button — submit $0 order without Stripe.
      $(document).on('click', '.mepr-free-checkout-btn', function (e) {
        e.preventDefault();
        if (self.isPurchaseBlocked() || $(this).prop('disabled')) {
          return;
        }
        self.placeFreeOrder(e);
      });

      // Inline login button (email collision flow).
      $(document).on('click', '.mepr-checkout-inline-login-btn', function (e) {
        e.preventDefault();
        self.handleInlineLogin();
      });

      // Billing field change — triggers tax recalculation (Plan 04 wires this up fully).
      $(document).on('change', '.mepr-billing-field', function () {
        self.onBillingChange();
      });

      // Shipping: same-as-billing toggle.
      $(document).on('change', '#mepr-same-as-billing', function () {
        self.toggleShippingForm();
      });

      // Password visibility toggle.
      $(document).on('click', '.mepr-checkout-toggle-pw', function () {
        var targetId = $(this).data('target');
        var $input   = $('#' + targetId);
        var type     = $input.attr('type') === 'password' ? 'text' : 'password';
        $input.attr('type', type);
        $(this).find('.dashicons')
          .toggleClass('dashicons-visibility', type === 'password')
          .toggleClass('dashicons-hidden', type === 'text');
      });

      // Saved payment method: Change link reveals all saved cards and new card form.
      $(document).on('click', '#mepr-change-payment-method', $.proxy(this.onChangePaymentMethod, this));

      // Saved payment method: radio selection changes active payment path.
      $(document).on('change', 'input[name="saved_payment_method"]', $.proxy(this.onSavedMethodSelect, this));

      // Order bump checkbox toggle — update sidebar and recalculate.
      $(document).on('change', '.mepr-order-bump-card__checkbox', $.proxy(this.onBumpToggle, this));

      // Coupon: toggle discount code form.
      $(document).on('click', '.mepr-coupon-toggle', function (e) {
        e.preventDefault();
        $('#mepr-coupon-form').slideDown(200);
        $(this).hide();
        $('#mepr-coupon-code').focus();
      });

      // Coupon: apply button.
      $(document).on('click', '.mepr-coupon-apply-btn', $.proxy(this.onCouponApply, this));

      // Coupon: remove button.
      $(document).on('click', '.mepr-coupon-remove', $.proxy(this.onCouponRemove, this));

      // VAT field: show/hide based on EU country selection.
      $(document).on('change', '[name="billing[country]"]', $.proxy(this.onBillingCountryChange, this));

      // VAT field: validate on blur.
      $(document).on('blur', '#mepr_vat_number', $.proxy(this.onVatBlur, this));
      $(document).on('change', '[name="mepr_vat_customer_type"]', $.proxy(this.onVatCustomerTypeChange, this));

      // Sidebar: qty stepper buttons.
      $(document).on('click', '.mepr-sidebar-qty-btn', $.proxy(this.onSidebarQtyChange, this));

      // Sidebar: remove item.
      $(document).on('click', '.mepr-sidebar-item__remove', $.proxy(this.onSidebarRemove, this));

      // Sidebar: mobile toggle.
      $(document).on('click', '.mepr-checkout-sidebar__toggle', function () {
        var $content = $('#mepr-sidebar-content');
        var $icon    = $(this).find('.mepr-checkout-sidebar__toggle-icon');
        var expanded = $(this).attr('aria-expanded') === 'true';
        $(this).attr('aria-expanded', !expanded);
        $content.slideToggle(200);
        $icon.css('transform', expanded ? 'rotate(0deg)' : 'rotate(180deg)');
      });
    },

    // ---------------------------------------------------------------------------
    // showStep — display step at given index, update progress bar, animate
    // ---------------------------------------------------------------------------

    showStep: function (index, direction) {
      if (!this.isWizard) { return; }

      var self      = this;
      var stepId    = this.steps[index];
      var fromIndex = this.currentStep;

      if (!stepId) { return; }

      // Default to forward if not specified, inferred from index comparison.
      if (!direction) {
        direction = ( index > fromIndex ) ? 'forward' : 'backward';
      }

      var $current = $('[data-step="' + this.steps[fromIndex] + '"]');
      var $target  = $('[data-step="' + stepId + '"]');

      // Update internal state.
      this.currentStep = index;
      this.updateProgressBar();

      // Persist the step ID to the server-side session so that navigating
      // away and returning restores the user to their last step (STEP-07).
      this.persistStepId(stepId);

      // Animate the transition.
      var outClass = ( direction === 'forward' ) ? 'mepr-slide-out-left'  : 'mepr-slide-out-right';
      var inClass  = ( direction === 'forward' ) ? 'mepr-slide-in-right'  : 'mepr-slide-in-left';
      var ANIM_MS  = 250;

      if ($current.length && $current[0] !== $target[0] && fromIndex !== index) {
        // Slide current step out.
        $current.addClass(outClass);

        setTimeout(function () {
          // Hide current step, remove animation class, reveal target.
          $current.hide().removeClass(outClass);

          $target.show().addClass(inClass);
          setTimeout(function () {
            $target.removeClass(inClass);
          }, ANIM_MS + 10);

          self.afterShowStep(stepId);
        }, ANIM_MS);
      } else {
        // First render or same-step call: no animation needed.
        $('.mepr-checkout-step').hide();
        $target.show();
        self.afterShowStep(stepId);
      }
    },

    // ---------------------------------------------------------------------------
    // afterShowStep — post-show cleanup: scroll and Stripe lazy init
    // ---------------------------------------------------------------------------

    afterShowStep: function (stepId) {
      // Scroll to top of the form.
      var $form = $('#mepr-cart-checkout-form');
      if ($form.length) {
        $('html, body').animate({ scrollTop: $form.offset().top - 40 }, 200);
      }

      // Notify add-ons which step just became active (e.g. funnels order_bumps step).
      $(document).trigger('mepr:stepShown', [stepId]);

      if (stepId === 'billing') {
        // Reveal the VAT block if the (pre-filled) country is in the EU.
        this.syncVatFieldVisibility();
        this.recalculateTax();
      }

      if (stepId === 'payment') {
        // Back → Continue keeps the "Use a new payment method" radio checked, but
        // initPaymentStep() without forNewCard rebuilds the saved-card panel and
        // hides the Element. Stripe also blanks after the step was display:none.
        var forNewCard = $('input[name="saved_payment_method"]:checked').val() === 'new';
        if (forNewCard) {
          this.stripeElementMounted = false;
        }
        this.initPaymentStep(forNewCard);
        this.recalculateTax();
      }
    },

    // ---------------------------------------------------------------------------
    // persistStepId — fire-and-forget AJAX to save current_step ID in session
    //
    // Calls wp_ajax_mepr_cart_save_step which stores the step ID string
    // so that page reloads restore the user to their last active step (STEP-07).
    // ---------------------------------------------------------------------------

    persistStepId: function (stepId) {
      if (!window.MeprCartCheckout || !window.MeprCartCheckout.ajax_url) { return; }

      $.post(window.MeprCartCheckout.ajax_url, {
        action:  'mepr_cart_save_step',
        step_id: stepId,
        nonce:   window.MeprCartCheckout.nonce,
      });
      // Fire-and-forget: failures are non-fatal; session simply restores to step 0.
    },

    // ---------------------------------------------------------------------------
    // nextStep — validate current step then advance
    // ---------------------------------------------------------------------------

    nextStep: function (e) {
      if (this.isProcessing) { return; }

      this.isProcessing = true;
      this.clearStepError();

      var self = this;

      this.validateCurrentStep(function (valid) {
        self.isProcessing = false;

        if (valid) {
          var nextIdx = self.currentStep + 1;

          if (nextIdx < self.steps.length) {
            self.showStep(nextIdx, 'forward');
          }
        }
      });
    },

    // ---------------------------------------------------------------------------
    // prevStep — save current data to session (fire-and-forget) then go back
    // ---------------------------------------------------------------------------

    prevStep: function (e) {
      // Save current step data without validation so fields are preserved.
      this.saveStepData(function () {}); // fire-and-forget

      var prevIdx = this.currentStep - 1;

      if (prevIdx >= 0) {
        this.showStep(prevIdx, 'backward');
      }
    },

    // ---------------------------------------------------------------------------
    // validateCurrentStep — AJAX POST to validate_step endpoint
    // ---------------------------------------------------------------------------

    validateCurrentStep: function (callback) {
      this.validateStep(this.steps[this.currentStep], callback);
    },

    // ---------------------------------------------------------------------------
    // validateStep — AJAX-validate one step by id (shared by wizard Continue and
    // the single-page Pay pipeline)
    // ---------------------------------------------------------------------------

    validateStep: function (stepId, callback) {
      var self = this;

      if (!stepId) {
        if (typeof callback === 'function') { callback(true); }
        return;
      }

      var $step    = $('[data-step="' + stepId + '"]');
      var formData = this.getStepFormData(stepId);

      // Clear this step's stale inline errors and the step banner before re-validating.
      $step.find('.mepr-checkout-field__error').hide().text('');
      $step.find('[aria-invalid="true"]').removeAttr('aria-invalid');
      this.clearStepError();

      // Payment step has no server validation — Stripe handles it.
      if (stepId === 'payment') {
        if (typeof callback === 'function') { callback(true); }
        return;
      }

      var $nextBtn = $step.find('.mepr-checkout-next');
      $nextBtn.prop('disabled', true).text('Validating...');

      this._ajax({
        url:      window.MeprCartCheckout.ajax_url,
        dataType: 'json',
        xhrFields: { withCredentials: true },
      }, $.extend({}, formData, {
        action: 'mepr_cart_checkout_validate_step',
        nonce:  window.MeprCartCheckout.nonce,
        step:   stepId,
      }), this.getStepFiles(stepId))
      .done(function (response) {
        if (response.success) {
          var data = response.data || {};
          if (stepId === 'account') {
            self.handleAccountStep(data);
            // handleAccountStep reloads the page on account creation — stop here.
            if (data.redirect) { return; }
          }
          // Refresh nonce after any step so subsequent requests never fail (e.g. after guest becomes logged-in).
          if (data.new_nonce) {
            window.MeprCartCheckout.nonce = data.new_nonce;
          }
          if (typeof callback === 'function') { callback(true); }
        } else {
          var data = response.data || {};

          // Email collision on account step.
          if (data.email_collision) {
            self.handleEmailCollision(data.email || '');
            if (typeof callback === 'function') { callback(false); }
            return;
          }

          var message = data.message || 'Please check the fields above.';

          // Inline field errors are the primary display — the step banner only fires
          // when an error has no field element to land on (nothing goes invisible).
          var errorCount = data.errors ? Object.keys(data.errors).length : 0;
          var shownCount = errorCount ? self.showFieldErrors(stepId, data.errors) : 0;
          if (!errorCount || shownCount < errorCount) {
            self.showStepError(message);
          }

          if (typeof callback === 'function') { callback(false); }
        }
      })
      .fail(function (xhr) {
        var r = xhr.responseJSON;
        // Sign-in was refused after the account was created: send the buyer to log in and return to checkout.
        if (r && r.data && r.data.redirect) {
          window.location.href = r.data.redirect;
          return;
        }
        var msg = (r && r.data && r.data.message) ? r.data.message : self.genericError();
        var failErrors = (r && r.data && r.data.errors) ? r.data.errors : null;
        var failCount  = failErrors ? Object.keys(failErrors).length : 0;
        var failShown  = failCount ? self.showFieldErrors(stepId, failErrors) : 0;
        if (!failCount || failShown < failCount) {
          self.showStepError(msg);
        }
        if (typeof callback === 'function') { callback(false); }
      })
      .always(function () {
        $nextBtn.prop('disabled', false).text('Continue');
      });
    },

    // ---------------------------------------------------------------------------
    // saveStepData — fire-and-forget save to session (for back navigation)
    // ---------------------------------------------------------------------------

    saveStepData: function (callback) {
      var stepId   = this.steps[this.currentStep];
      if (!stepId) {
        if (typeof callback === 'function') { callback(); }
        return;
      }

      var formData = this.getStepFormData(stepId);

      $.post(window.MeprCartCheckout.ajax_url, {
        action: 'mepr_cart_checkout_save_step',
        nonce:  window.MeprCartCheckout.nonce,
        step:   stepId,
        data:   formData.data || {},
      })
      .always(function () {
        if (typeof callback === 'function') { callback(); }
      });
    },

    // ---------------------------------------------------------------------------
    // updateProgressBar — set is-active / is-complete classes
    // ---------------------------------------------------------------------------

    updateProgressBar: function () {
      var self = this;
      var i18n = (window.MeprCartCheckout && window.MeprCartCheckout.i18n) || {};
      var backTpl = i18n.step_completed_back || '%s, completed — click to go back';

      $('.mepr-checkout-progress__step').each(function (idx) {
        var $step = $(this);
        var label = $step.find('.mepr-checkout-progress__label').text().trim();

        $step.removeClass('is-active is-complete');
        $step.removeAttr('aria-current role tabindex aria-label');

        if (idx < self.currentStep) {
          $step.addClass('is-complete');
          $step.attr({
            role: 'button',
            tabindex: '0',
            'aria-label': backTpl.replace('%s', label)
          });
        } else if (idx === self.currentStep) {
          $step.addClass('is-active');
          $step.attr('aria-current', 'step');
        }
      });
    },

    // ---------------------------------------------------------------------------
    // handleAccountStep — process successful account creation response
    // ---------------------------------------------------------------------------

    handleAccountStep: function (data) {
      // After account creation the server sets auth cookies via wp_set_auth_cookie().
      // Those cookies are queued as Set-Cookie headers but are NOT present in $_COOKIE
      // for the remainder of the current PHP request, so any nonce generated server-side
      // before the reload would be built with an empty session token and would fail on
      // the next request. The correct fix is a page reload — same as handleInlineLogin.
      if (data.redirect) {
        window.location.reload();
        return;
      }
    },

    // ---------------------------------------------------------------------------
    // handleEmailCollision — show inline login prompt
    // ---------------------------------------------------------------------------

    handleEmailCollision: function (email) {
      var $prompt = $('#mepr-checkout-login-prompt');
      if (!$prompt.length) { return; }

      // Pre-fill email in the inline login form.
      if (email) {
        $('#mepr-inline-login-email').val(email);
      }

      $prompt.slideDown(200);
      $('#mepr-inline-login-password').focus();

      this.showStepError('An account with this email exists. Please log in below to continue.');
    },

    // ---------------------------------------------------------------------------
    // handleInlineLogin — log in via AJAX, reload page on success
    // ---------------------------------------------------------------------------

    handleInlineLogin: function () {
      var $btn      = $('.mepr-checkout-inline-login-btn');
      var email     = $('#mepr-inline-login-email').val().trim();
      var password  = $('#mepr-inline-login-password').val();
      var $errorEl  = $('#mepr-inline-login-error');

      $errorEl.hide().text('');
      $btn.prop('disabled', true).text('Logging in...');

      $.post(window.MeprCartCheckout.ajax_url, {
        action:   'mepr_cart_checkout_login',
        nonce:    window.MeprCartCheckout.nonce,
        email:    email,
        password: password,
      })
      .done(function (response) {
        if (response.success) {
          // Cart merge and login happened server-side. Reload to get fresh state.
          window.location.reload();
        } else {
          var msg = (response.data && response.data.message) ? response.data.message : 'Invalid email or password.';
          $errorEl.text(msg).show();
          $btn.prop('disabled', false).text('Log In');
        }
      })
      .fail(function () {
        $errorEl.text(CartCheckout.genericError()).show();
        $btn.prop('disabled', false).text('Log In');
      });
    },

    // ---------------------------------------------------------------------------
    // restoreFormState — populate fields from saved checkout_data
    // ---------------------------------------------------------------------------

    restoreFormState: function () {
      var $form        = $('#mepr-cart-checkout-form');
      var checkoutData = {};

      try {
        checkoutData = JSON.parse($form.attr('data-checkout') || '{}') || {};
      } catch (e) {
        checkoutData = {};
      }

      // For each step, populate form fields from saved data.
      var self = this;

      $.each(this.steps, function (idx, stepId) {
        var stepData = checkoutData[stepId];
        if (!stepData || typeof stepData !== 'object') { return; }

        var $step = $('[data-step="' + stepId + '"]');
        if (!$step.length) { return; }

        $.each(stepData, function (key, value) {
          var $field = $step.find('[name="' + stepId + '[' + key + ']"]');
          // Fallback for flat-named inputs (e.g. mepr_vat_number, mepr_vat_customer_type).
          if (!$field.length) {
            $field = $step.find('[name="' + key + '"]');
          }
          if (!$field.length) { return; }

          // A file input can't be set; a session saved by an older version may hold the browser's fake path.
          if ($field.attr('type') === 'file') { return; }

          if ($field.is(':radio')) {
            $step.find('[name="' + $field.attr('name') + '"][value="' + value + '"]').prop('checked', true);
          } else if ($field.is(':checkbox')) {
            $field.prop('checked', value === true || value === '1' || value === 1);
            if ($field.attr('id') === 'mepr-same-as-billing') {
              self.toggleShippingForm();
            }
          } else {
            $field.val(value);
          }
        });
      });
    },

    // ---------------------------------------------------------------------------
    // getStepFormData — gather all named inputs for the given step
    // ---------------------------------------------------------------------------

    getStepFormData: function (stepId) {
      var $step  = $('[data-step="' + stepId + '"]');
      var data   = {};
      var flat   = {}; // Top-level POST params for custom field inputs (name="mepr_field_key").
      var prefix = stepId + '[';

      $step.find('input, select, textarea').each(function () {
        var $el  = $(this);
        var name = $el.attr('name');
        if (!name) { return; }

        // The chosen file is sent by getStepFiles(); $el.val() is only the browser's fake path.
        if (this.type === 'file') { return; }

        var isPrefixed = (name.indexOf(prefix) === 0);
        var key, value;

        // A Multi-select (key[]) and Checkboxes (key[option]) custom field post what a native form would.
        var multi = null;
        if (!isPrefixed && name.indexOf('[') > 0 && $step.attr('data-step-view') === 'custom-fields') {
          multi = name.match(/^([^\[\]]+)\[([^\[\]]*)\]$/);
        }
        if (multi) {
          if ($el.is('select')) {
            flat[multi[1]] = data[multi[1]] = $el.val() || [];
          } else if ($el.is(':checkbox')) {
            flat[multi[1]] = data[multi[1]] = flat[multi[1]] || {};
            if ($el.is(':checked')) { flat[multi[1]][multi[2]] = 'on'; }
          }
          return;
        }

        if ($el.is(':checkbox')) {
          value = $el.is(':checked') ? '1' : '0';
        } else if ($el.is(':radio')) {
          if (!$el.is(':checked')) { return; }
          value = $el.val();
        } else {
          value = $el.hasClass('mepr-tel-input') && typeof meprGetTelephoneNumber === 'function'
            ? meprGetTelephoneNumber($el[0])
            : $el.val();
        }

        if (isPrefixed) {
          key = name.replace(prefix, '').replace(']', '');
          data[key] = value;
        } else if (name.indexOf('[') === -1) {
          // Flat-named input (e.g. mepr_company_name) — custom fields in checkout.
          flat[name] = value;
          data[name] = value; // Also include in step data for save_step.
        }
      });

      // Build the POST data structure matching what the PHP expects.
      var postData = {};
      postData[stepId] = data;
      postData.data    = data; // Also included for save_step endpoint.

      // Merge flat custom field values as top-level POST params so PHP
      // can read $_POST['mepr_company_name'] in validate_custom_fields_step().
      $.extend(postData, flat);

      return postData;
    },

    // ---------------------------------------------------------------------------
    // getStepFiles — the files chosen in the step's file inputs, keyed by input name
    // ---------------------------------------------------------------------------

    getStepFiles: function (stepId) {
      var files = {};

      // A File field takes one file, so only the first is read.
      $('[data-step="' + stepId + '"]').find('input[type="file"]').each(function () {
        var name = $(this).attr('name');
        if (name && this.files && this.files.length) { files[name] = this.files[0]; }
      });

      return files;
    },

    // ---------------------------------------------------------------------------
    // _ajax — POST; multipart (as the signup and account forms send it) only when files are attached
    // ---------------------------------------------------------------------------

    _ajax: function (options, data, files) {
      var names = Object.keys(files || {});

      if (!names.length) {
        return $.ajax($.extend({}, options, { type: 'POST', data: data }));
      }

      var body = new FormData();
      new URLSearchParams($.param(data)).forEach(function (value, key) { body.append(key, value); });
      names.forEach(function (name) { body.append(name, files[name]); });

      return $.ajax($.extend({}, options, { type: 'POST', data: body, processData: false, contentType: false }));
    },

    // ---------------------------------------------------------------------------
    // showStepError / clearStepError
    // ---------------------------------------------------------------------------

    showStepError: function (message) {
      var $err = $('#mepr-checkout-step-error');
      $err.text(message).show();

      // Scroll to error.
      if ($err.length) {
        $('html, body').animate({ scrollTop: $err.offset().top - 20 }, 200);
      }
    },

    clearStepError: function () {
      $('#mepr-checkout-step-error').hide().text('');
    },

    // ---------------------------------------------------------------------------
    // showFieldErrors — display per-field error messages
    // ---------------------------------------------------------------------------

    showFieldErrors: function (stepId, errors) {
      var shown = 0;
      var $firstInvalid = null;
      $.each(errors, function (fieldKey, message) {
        // Built-in step fields render "mepr-{step}-{field}-error"; custom fields use the fallback below.
        // Keys can hold percent-encoded emoji (%f0…), which break an unescaped selector.
        var $errEl = $('#' + $.escapeSelector('mepr-' + stepId + '-' + fieldKey.replace('_', '-') + '-error'));
        if (!$errEl.length) {
          // Custom-field partials render their error element as "{field_key}-error".
          $errEl = $('#' + $.escapeSelector(fieldKey + '-error'));
        }
        if ($errEl.length) {
          $errEl.text(message).show();
          // Tie the message to its field for assistive tech.
          var $field = $errEl.closest('.mepr-checkout-field').find('input, select, textarea').filter(':visible').first();
          if ($field.length) {
            var described = ($field.attr('aria-describedby') || '').split(/\s+/).filter(Boolean);
            if (described.indexOf($errEl.attr('id')) === -1) {
              described.push($errEl.attr('id'));
            }
            $field.attr({ 'aria-invalid': 'true', 'aria-describedby': described.join(' ') });
            if (!$firstInvalid) {
              $firstInvalid = $field;
            }
          }
          shown++;
        }
      });
      if ($firstInvalid) {
        $firstInvalid.trigger('focus');
      }
      return shown;
    },

    // ---------------------------------------------------------------------------
    // toggleShippingForm — show/hide shipping fields based on same-as-billing checkbox
    // ---------------------------------------------------------------------------

    toggleShippingForm: function () {
      var isChecked = $('#mepr-same-as-billing').is(':checked');
      var $fields   = $('#mepr-shipping-fields');

      if (isChecked) {
        $fields.slideUp(200);
      } else {
        $fields.slideDown(200);
      }
    },

    // ---------------------------------------------------------------------------
    // onBillingChange — debounced billing field watcher for tax recalculation
    // ---------------------------------------------------------------------------

    onBillingChange: function () {
      this.queueTaxRecalc(function () {
        // Emit billing change event for external listeners.
        $(document).trigger('mepr:billingChanged', {
          country:  $('[name="billing[country]"]').val() || '',
          state:    $('[name="billing[state]"]').val() || '',
          city:     $('[name="billing[city]"]').val() || '',
          postcode: $('[name="billing[postcode]"]').val() || '',
          street:   $('[name="billing[street]"]').val() || '',
        });
      });
    },

    // ---------------------------------------------------------------------------
    // queueTaxRecalc — the one debounce for billing + VAT changes
    // ---------------------------------------------------------------------------

    // Raise if mid-typing calls show up in the Stripe logs — each distinct address bills.
    taxRecalcDelay: 400,

    // One timer for the country select (a .mepr-billing-field with its own handler too)
    // and the VAT handlers, so a change costs one recalc instead of two.
    queueTaxRecalc: function (before) {
      var self = this;
      clearTimeout(this.billingTimer);

      this.billingTimer = setTimeout(function () {
        if (typeof before === 'function') { before(); }
        self.recalculateTax();
      }, this.taxRecalcDelay);
    },

    // ---------------------------------------------------------------------------
    // getTaxRequestFields — billing + VAT payload shared by tax + coupon AJAX
    // ---------------------------------------------------------------------------

    getTaxRequestFields: function () {
      var $billingStep = $('[data-step="billing"]');
      return {
        billing_country:        $billingStep.find('[name="billing[country]"]').val() || '',
        billing_state:          $billingStep.find('[name="billing[state]"]').val() || '',
        billing_city:           $billingStep.find('[name="billing[city]"]').val() || '',
        billing_postcode:       $billingStep.find('[name="billing[postcode]"]').val() || '',
        billing_street:         $billingStep.find('[name="billing[street]"]').val() || '',
        mepr_vat_customer_type: $billingStep.find('[name="mepr_vat_customer_type"]:checked').val() || '',
        mepr_vat_number:        $billingStep.find('#mepr_vat_number').val() || '',
      };
    },

    // ---------------------------------------------------------------------------
    // recalculateTax — AJAX call to mepr_calculate_cart_tax
    // ---------------------------------------------------------------------------

    recalculateTax: function (forceReverseCharge) {
      // Tax calculation is off for this store — don't fire the XHR (the server would no-op anyway).
      if (!window.MeprCartCheckout || !window.MeprCartCheckout.tax_enabled) {
        return;
      }

      // Add-ons (e.g. funnels) set this flag when they've already calculated tax
      // for the current step, so the payment step doesn't fire a duplicate request.
      if (window.MeprCartCheckout && window.MeprCartCheckout.skipNextTaxRecalc) {
        window.MeprCartCheckout.skipNextTaxRecalc = false;
        return;
      }

      var self = this;
      var taxFields = this.getTaxRequestFields();

      if (!taxFields.billing_country) {
        this.renderTaxPlaceholder();
        return;
      }

      // Mid-flight change: queue one replay. The paint token drops the stale response
      // but never re-fires, so the sidebar kept the older number.
      if (this.taxRecalcBusy) {
        this.taxRecalcPending = true;
        return;
      }

      // Sequence token: only the newest tax paint may touch the sidebar. Kills the
      // stale-repaint flash when overlapping recalcs (or a bump-toggle response)
      // settle out of order.
      var paintSeq = this.beginTaxPaint();

      this.renderTaxLoading();

      // A tax change moves the total. If a deferred Element is already mounted, lock Pay Now for the
      // whole round-trip (XHR + Element amount re-sync) so a fast click can't confirm against a stale
      // Element amount (Stripe rejects an amount mismatch). Not locked before the first mount (entry).
      var lockPay = self.stripeElementMounted;
      if (lockPay) { self.setPaymentUpdating(true); }

      this.taxRecalcBusy = true;

      $.post(window.MeprCartCheckout.ajax_url, $.extend({
        action: 'mepr_calculate_cart_tax',
        nonce:  window.MeprCartCheckout.nonce,
      }, taxFields))
      .done(function (response) {
        if (!self.isCurrentTaxPaint(paintSeq)) {
          if (lockPay) { self.setPaymentUpdating(false); }
          return;
        }
        if (response.success && response.data) {
          self.updateTotalsDisplay(response.data);
          // Sync the deferred Element's amount so the intent created at Pay Now matches. initPaymentStep
          // owns the unlock (fast-path = no flicker); gated so it never double-mounts on entry.
          if (self.stripeElementMounted) {
            self.initPaymentStep();
            return;
          }
        } else {
          self.renderTaxError();
        }
        if (lockPay) { self.setPaymentUpdating(false); }
      })
      .fail(function () {
        if (self.isCurrentTaxPaint(paintSeq)) {
          self.renderTaxError();
        }
        if (lockPay) { self.setPaymentUpdating(false); }
      })
      // One unwind: the stale-paint, initPaymentStep and .fail() paths all return early
      // and share no other tail. The replay is immediate — its debounce already ran.
      .always(function () {
        self.taxRecalcBusy = false;

        if (self.taxRecalcPending) {
          self.taxRecalcPending = false;
          self.recalculateTax();
        }
      });
    },

    // ---------------------------------------------------------------------------
    // beginTaxPaint / isCurrentTaxPaint — stale-response guard for sidebar tax paints
    // ---------------------------------------------------------------------------

    taxPaintSeq: 0,

    beginTaxPaint: function () {
      this.taxPaintSeq += 1;
      return this.taxPaintSeq;
    },

    isCurrentTaxPaint: function (token) {
      return token === this.taxPaintSeq;
    },

    // ---------------------------------------------------------------------------
    // updateTaxDisplay — render per-product tax rows inside #mepr-checkout-tax-section
    // ---------------------------------------------------------------------------

    updateTaxDisplay: function (taxItems, subtotal, totals) {
      var self = this;
      var $section = $('#mepr-checkout-tax-section');
      if (!$section.length) {
        return;
      }

      totals = totals || {};

      // Subtotal always lives in #mepr-sidebar-subtotal-row (above Discount).
      if (typeof subtotal === 'number' || (typeof subtotal === 'string' && subtotal !== '')) {
        $('.mepr-cart-subtotal').text(totals.subtotal_formatted || self.formatAmount(subtotal));
      }
      $('#mepr-sidebar-subtotal-row').removeClass('mepr-hidden');

      if (!taxItems || !taxItems.length) {
        $section.html(
          '<div class="mepr-totals-row mp-cart-tax-placeholder">' +
            '<span class="mepr-totals-row__label">' + (window.MeprCartCheckout.i18n ? window.MeprCartCheckout.i18n.tax : 'Tax') + '</span>' +
            '<span class="mepr-totals-row__value">' + self.escapeHtml(totals.zero_formatted || self.formatAmount(0)) + '</span>' +
          '</div>'
        );
        return;
      }

      var productTaxCount = 0;
      $.each(taxItems, function (i, item) {
        if (item.product_id) {
          productTaxCount += 1;
        }
      });
      var showProductTitle = productTaxCount > 1;
      var html = '';

      $.each(taxItems, function (i, item) {
        var amount      = parseFloat(item.amount) || 0;
        var percent     = parseFloat(item.percent) || 0;
        // Server flag is authoritative; the amount<=0 heuristic only covers legacy
        // rows without it (exempt $0 lines are not reverse charge).
        var isReversal  = (item.reverse_charge !== undefined) ? !!item.reverse_charge : amount <= 0;
        var extraClass  = isReversal ? ' mepr-reverse-charge' : '';
        var labelText   = self.formatTaxPercent(item.percent) + '% ' + item.type;
        if (isReversal && percent > 0) {
          var suffix = (window.MeprCartCheckout.i18n && window.MeprCartCheckout.i18n.reverse_charge_suffix) || 'reverse charge';
          labelText += ' (' + suffix + ')';
        }
        var labelHtml = self.escapeHtml(labelText);

        if (showProductTitle && item.product_name) {
          labelHtml += '<br><small>' + self.escapeHtml(item.product_name) + '</small>';
        }

        var amountClass = isReversal ? ' mepr-reverse-charge-amount' : '';

        html += '<div class="mepr-totals-row mp-cart-tax-item' + extraClass + '">' +
          '<span class="mepr-totals-row__label mepr-tax-invoice">' + labelHtml + '</span>' +
          '<span class="mepr-totals-row__value mp-currency-cell' + amountClass + '">' +
            self.escapeHtml(item.amount_formatted || self.formatAmount(item.amount)) +
          '</span>' +
        '</div>';
      });

      $section.html(html);
    },

    // ---------------------------------------------------------------------------
    // Tax state renderers
    // ---------------------------------------------------------------------------

    renderTaxPlaceholder: function () {
      var $section = $('#mepr-checkout-tax-section');
      if (!$section.length) { return; }
      $section.html(
        '<div class="mepr-totals-row mp-cart-tax-placeholder">' +
          '<span class="mepr-totals-row__label">' + (window.MeprCartCheckout.i18n ? window.MeprCartCheckout.i18n.tax : 'Tax') + '</span>' +
          '<span class="mepr-totals-row__value mepr-tax-placeholder-text">' + (window.MeprCartCheckout.i18n ? window.MeprCartCheckout.i18n.enter_billing : 'Enter billing address') + '</span>' +
        '</div>'
      );
    },

    renderTaxLoading: function () {
      var $section = $('#mepr-checkout-tax-section');
      if (!$section.length) { return; }
      $section.html(
        '<div class="mepr-totals-row mp-cart-tax-item mepr-tax-loading">' +
          '<span class="mepr-totals-row__label">' + (window.MeprCartCheckout.i18n ? window.MeprCartCheckout.i18n.tax : 'Tax') + '</span>' +
          '<span class="mepr-totals-row__value mp-currency-cell"><span class="mepr-tax-spinner"></span></span>' +
        '</div>'
      );
    },

    renderTaxError: function () {
      var $section = $('#mepr-checkout-tax-section');
      if (!$section.length) { return; }
      $section.html(
        '<div class="mepr-totals-row mp-cart-tax-item mepr-tax-error">' +
          '<span class="mepr-totals-row__label">' + (window.MeprCartCheckout.i18n ? window.MeprCartCheckout.i18n.tax : 'Tax') + '</span>' +
          '<span class="mepr-totals-row__value mepr-tax-error-text">' + (window.MeprCartCheckout.i18n ? window.MeprCartCheckout.i18n.tax_error : 'Tax could not be calculated.') + '</span>' +
        '</div>'
      );
    },

    // ---------------------------------------------------------------------------
    // VAT field show/hide + blur validation
    // ---------------------------------------------------------------------------

    /**
     * Show or hide the VAT number field based on whether the selected billing
     * country is in the EU (window.meprVatCountries array).
     */
    onBillingCountryChange: function () {
      this.syncBillingStateField();
      var wasHidden = $('#mepr-vat-field-wrapper').hasClass('mepr-hidden');
      this.syncVatFieldVisibility();
      // When the country leaves the EU the VAT field hides — restore normal tax.
      if (!wasHidden && $('#mepr-vat-field-wrapper').hasClass('mepr-hidden')) {
        this.queueTaxRecalc();
      }
    },

    /**
     * Swap billing state between <select> and text input based on country,
     * matching classic signup (mepr_populate_states / MeprUtils::states()).
     */
    syncBillingStateField: function () {
      var $step = $('[data-step="billing"]');
      if (!$step.length) { return; }

      var $country  = $step.find('[name="billing[country]"]');
      var $dropdown = $step.find('.mepr-states-dropdown');
      var $text     = $step.find('.mepr-states-text');
      if (!$dropdown.length || !$text.length) { return; }

      var config   = window.MeprCartCheckout || {};
      var states   = config.states || {};
      var i18n     = config.i18n || {};
      var without  = config.countries_without_states || [];
      if (!Array.isArray(without)) {
        without = $.map(without, function (code) { return code; });
      }

      var country = $country.val() || '';
      var fieldname = $dropdown.data('fieldname') || 'billing[state]';
      // Prefer the currently posted control's value, then saved data-value.
      var currentVal = '';
      if ($dropdown.attr('name')) {
        currentVal = $dropdown.val() || '';
      } else if ($text.attr('name')) {
        currentVal = $text.val() || '';
      }
      if (!currentVal) {
        currentVal = String($dropdown.data('value') || $text.data('value') || '');
      }
      currentVal = String(currentVal).trim();

      $dropdown.attr('data-value', currentVal).data('value', currentVal);
      $text.attr('data-value', currentVal).data('value', currentVal);

      var countryWithoutStates = without.indexOf(country) !== -1;
      var addressRequired = !!$country.prop('required');
      var stateRequired = addressRequired && !countryWithoutStates;
      var $reqMark = $step.find('.mepr-billing-state-required');

      $dropdown.empty();

      if (states[country] !== undefined) {
        $dropdown
          .attr({ name: fieldname, id: 'mepr-billing-state' })
          .prop('required', stateRequired)
          .removeClass('mepr-hidden')
          .show();
        $text
          .removeAttr('name')
          .removeAttr('id')
          .prop('required', false)
          .hide();

        var placeholder = i18n.please_select_state || '-- Select State --';
        $dropdown.append($('<option/>').attr('value', '').text(placeholder));

        $.each(states[country], function (code, label) {
          var $opt = $('<option/>').attr('value', code).text(label);
          if (currentVal === String(code)) {
            $opt.prop('selected', true);
          }
          $dropdown.append($opt);
        });
      } else {
        $dropdown
          .removeAttr('name')
          .removeAttr('id')
          .prop('required', false)
          .addClass('mepr-hidden')
          .hide();
        $text
          .attr({ name: fieldname, id: 'mepr-billing-state' })
          .prop('required', stateRequired)
          .val(currentVal)
          .show();
      }

      if ($reqMark.length) {
        $reqMark.toggle(stateRequired);
      }
    },

    /**
     * Show/hide the VAT block based on the current billing country, and the VAT
     * number sub-field based on the selected customer type. Reads live DOM state
     * so it works on initial load / step re-entry, not just on country change.
     */
    syncVatFieldVisibility: function () {
      var $wrapper = $('#mepr-vat-field-wrapper');
      if (!$wrapper.length) { return; }

      var country     = ($('[name="billing[country]"]').val() || '').toUpperCase();
      var euCountries = window.meprVatCountries || [];
      // wp_localize_script may emit a plain object for numeric arrays in some WP builds.
      if (!Array.isArray(euCountries)) {
        euCountries = $.map(euCountries, function (code) { return code; });
      }

      if (euCountries.indexOf(country) !== -1) {
        $wrapper.removeClass('mepr-hidden');
        // Reveal the VAT number only for business customers.
        var isBusiness = $('[name="mepr_vat_customer_type"]:checked').val() === 'business';
        $('#mepr-vat-number-wrapper').toggleClass('mepr-hidden', !isBusiness);
      } else {
        // Hide until an EU country is selected. Only clear identity for a concrete
        // non-EU country — empty country (pre-restore) must not wipe saved values.
        $wrapper.addClass('mepr-hidden');
        $('#mepr-vat-number-wrapper').addClass('mepr-hidden');
        if (country) {
          $('[name="mepr_vat_customer_type"][value="consumer"]').prop('checked', true);
          $('#mepr_vat_number').val('');
          $('#mepr-vat-error').addClass('mepr-hidden').text('');
        }
      }
    },

    /**
     * Toggle the VAT number sub-field by customer type. The VAT number only
     * applies to business customers; consumers are taxed normally.
     */
    onVatCustomerTypeChange: function (e) {
      var isBusiness = $(e.target).val() === 'business';
      var $vatNumber = $('#mepr-vat-number-wrapper');

      if (isBusiness) {
        $vatNumber.removeClass('mepr-hidden');
      } else {
        $vatNumber.addClass('mepr-hidden');
        $('#mepr_vat_number').val('');
        $('#mepr-vat-error').addClass('mepr-hidden').text('');
      }

      this.queueTaxRecalc();
    },

    /**
     * Validate the VAT number on blur: sends to mepr_cart_validate_vat,
     * and on valid B2B VAT shows Reverse Charge in the tax display.
     */
    onVatBlur: function () {
      var self      = this;
      var vatNumber = $('#mepr_vat_number').val().trim();
      var country   = $('[name="billing[country]"]').val() || '';
      var $error    = $('#mepr-vat-error');

      $error.addClass('mepr-hidden').text('');

      if (!vatNumber) {
        self.queueTaxRecalc();
        return;
      }

      $.post(window.MeprCartCheckout.ajax_url, {
        action:          'mepr_cart_validate_vat',
        nonce:           window.MeprCartCheckout.nonce,
        vat_number:      vatNumber,
        billing_country: country,
      })
      .done(function (response) {
        if (response.success && response.data && response.data.valid) {
          self.queueTaxRecalc();
        } else {
          var msg = (response.data && response.data.message)
            ? response.data.message
            : 'VAT number not found. Tax will be calculated based on your billing address.';
          $error.text(msg).removeClass('mepr-hidden');
          self.queueTaxRecalc();
        }
      })
      .fail(function () {
        self.queueTaxRecalc();
      });
    },

    // ---------------------------------------------------------------------------
    // setPaymentUpdating — single owner of the order-button enabled state.
    // While updating: disable the Pay/Complete and free buttons, show a spinner beside them,
    // and block submission (paymentReady=false). When settled: re-enable + hide the spinner.
    // ---------------------------------------------------------------------------

    setPaymentUpdating: function (updating) {
      var blocked = this.isPurchaseBlocked();
      this.paymentReady = !updating && !blocked;

      // Disable + dim both order buttons and show an in-button spinner (via the
      // .mepr-btn--updating class). Keeps the label intact and avoids a floating sibling spinner.
      // Purchase-blocked carts stay disabled even after payment UI settles.
      $('#mepr-cart-place-order, #mepr-free-checkout-btn')
        .prop('disabled', updating || blocked)
        .toggleClass('mepr-btn--updating', updating && !blocked);
    },

    // Whether the payment step is the active step. Used to limit payment-UI refreshes
    // (payment_config / Element amount sync) to when the user is actually on that step.
    isPaymentStepActive: function () {
      return this.steps && this.steps[this.currentStep] === 'payment';
    },

    // Whether the payment step renders the no-gateway markup (no cart gateway is configured).
    hasNoGateways: function () {
      return $('[data-step="payment"] .mepr-checkout-step__inner').attr('data-no-gateways') === '1';
    },

    // Whether a total change should refresh the payment UI now. Wizard mode refreshes only on the
    // payment step. Single-page mode never has an active payment step, but the no-gateway free/notice
    // swap is always visible there, so it must follow every total change.
    shouldRefreshPaymentUi: function () {
      return this.isPaymentStepActive() || (!this.isWizard && this.hasNoGateways());
    },

    /*
     * Re-syncs the payment UI after a total change when it is visible. initPaymentStep()
     * owns the order button unlock once started, so the caller must skip its own unlock
     * when this returns true.
     */
    refreshPaymentUiAfterTotalChange: function () {
      if (!this.shouldRefreshPaymentUi()) {
        return false;
      }
      this.initPaymentStep();
      return true;
    },

    // Match the visible gateway panel to the checked radio. PHP shows the first
    // panel only; a reload can restore Stripe as checked without firing change,
    // which leaves the Offline description up and mounts Stripe in a hidden div.
    syncGatewayPanelFromRadio: function ($radio) {
      if (!$radio || !$radio.length) {
        return;
      }

      var gatewayId  = $radio.val();
      var gatewayKey = $radio.data('gatewayKey');

      this.selectedGatewayId = gatewayId;
      this.isOfflineCheckout = (gatewayKey === 'offline');

      $('[data-step="payment"] .mepr-checkout-step__inner')
        .data('defaultGatewayId', gatewayId)
        .data('defaultGatewayKey', gatewayKey);

      $('.mepr-gateway-panel').hide();
      $('#mepr-gateway-panel-' + gatewayId).show();

      if (gatewayKey !== 'stripe') {
        $('#mepr-saved-methods-wrapper').hide();
        this.selectedSavedToken = null;
      }
    },

    // The Stripe mount lives inside the selected gateway panel. Never use a
    // document-wide id — two cart Stripe accounts each render their own node.
    selectedGatewayPanel: function () {
      if (!this.selectedGatewayId) {
        return $();
      }
      return $('#mepr-gateway-panel-' + this.selectedGatewayId);
    },

    stripeMountPoint: function () {
      return this.selectedGatewayPanel().find('.mepr-stripe-payment-element');
    },

    stripeMountWrap: function () {
      return this.selectedGatewayPanel().find('.mepr-checkout-payment-element-wrap');
    },

    stripeSaveCard: function () {
      return this.selectedGatewayPanel().find('.mepr-checkout-save-card');
    },

    stripeSaveCardValue: function () {
      var $fields = this.selectedGatewayPanel().find('[name="payment[save_card]"]');
      if ($fields.filter(':checked').length || $fields.filter('[type="hidden"]').length) {
        return '1';
      }
      return '0';
    },

    resetStripeElement: function () {
      if (this.stripePaymentElement && typeof this.stripePaymentElement.unmount === 'function') {
        try { this.stripePaymentElement.unmount(); } catch (e) { /* already gone */ }
      }
      this.stripeInstance = null;
      this.stripeElements = null;
      this.stripePaymentElement = null;
      this.stripeElementMounted = false;
      this.stripePaymentType = null;
      this.stripePaymentMethodTypes = null;
      this.billingFields = { email: false, address: false };
    },

    // ---------------------------------------------------------------------------
    // setNoGatewayFreeUi — with no cart gateway, swap between the free-checkout UI
    // (consents + Complete Order) and the "no payment method" notice. No-op otherwise.
    // ---------------------------------------------------------------------------

    setNoGatewayFreeUi: function (isFree) {
      if (!this.hasNoGateways()) { return; }

      $('#mepr-no-gateway-notice').toggle(!isFree);
      $('#mepr-free-checkout-fields').toggle(isFree);
      $('#mepr-free-checkout-btn').toggle(isFree);
    },

    // ---------------------------------------------------------------------------
    // initPaymentStep — fetch the payment-step mount config (no order/PI created)
    // and mount the deferred Stripe Payment Element. The order + PaymentIntent are
    // created later, only on Pay Now (placeOrder). This is also the single entry for
    // refreshing the payment UI when the total changes (coupon/bump) — it updates the
    // mounted Element's amount in place rather than re-creating it.
    // ---------------------------------------------------------------------------

    initPaymentStep: function (forNewCard) {
      var self        = this;
      var $errorEl    = $('#mepr-cart-payment-errors');
      var $btn        = $('#mepr-cart-place-order');

      // Unpurchasable cart: keep the top banner only — do not call payment_config (that AJAX
      // would paint the specific block reason into #mepr-cart-payment-errors and re-enable Pay).
      if (self.isPurchaseBlocked()) {
        $errorEl.hide().text('');
        self.setPaymentUpdating(false);
        return;
      }

      // Resolve the active gateway.
      // Priority: selected radio (multi-gateway) → DOM data attrs (single/filtered gateway).
      // Never fall back to the localized config — it is unfiltered and may not match the
      // product-level restrictions applied by the PHP template.
      var $selectedRadio = $('.mepr-gateway-radio:checked');
      if ($selectedRadio.length) {
        self.syncGatewayPanelFromRadio($selectedRadio);
      } else if (!self.selectedGatewayId) {
        // Single gateway or no selector: read from the payment step's data attributes
        // which are set by the PHP template using the product-filtered gateway list.
        var $inner = $('[data-step="payment"] .mepr-checkout-step__inner');
        self.selectedGatewayId = $inner.data('defaultGatewayId') || '';
        self.isOfflineCheckout = ($inner.data('defaultGatewayKey') === 'offline');
      }

      var $mountPoint = self.stripeMountPoint();
      var $mountWrap  = self.stripeMountWrap();

      // No cart gateway is configured: there is nothing to mount, but the server still decides
      // whether the cart is free (Complete Order) or needs the "no payment method" notice.
      var noGateways = self.hasNoGateways();

      if (!$mountPoint.length && !self.isOfflineCheckout && !noGateways) { return; }

      // Always fetch payment_config from the server — even for offline. It's the authoritative
      // source for the current total AND it re-validates the cart (rejects an emptied/changed cart
      // or unavailable items). We must NOT trust the client-rendered total: the customer could have
      // changed or cleared the cart in another tab. It creates no order/PaymentIntent/Stripe call.

      // Clear previous errors and lock the order button until this config settles + the
      // Element is mounted (paymentReady=false) so Pay Now can't be clicked mid-mount.
      $errorEl.hide().text('');
      var mySeq = ++self._initSeq;
      self.setPaymentUpdating(true);

      var saveCardVal = self.stripeSaveCardValue();

      $.post(window.MeprCartCheckout.ajax_url, {
        action:     'mepr_cart_payment_config',
        nonce:      window.MeprCartCheckout.nonce,
        save_card:  saveCardVal,
        gateway_id: self.selectedGatewayId || '',
      })
      .done(function (response) {
        // Ignore a stale response — a newer initPaymentStep() has superseded this one.
        if (mySeq !== self._initSeq) { return; }

        if (!response.success) {
          var msg = (response.data && response.data.message) ? response.data.message : 'Unable to initialize payment. Please try again.';
          $errorEl.text(msg).show();
          self.setPaymentUpdating(false);
          return;
        }

        var data = response.data;

        // Reset per-response state; the relevant branch below sets it as needed.
        self.isSetupIntent = false;

        // Paid cart with no gateway: show the notice, hide the free-checkout UI.
        if (data.no_gateway === true) {
          self.isFreeCheckout = false;
          self.setNoGatewayFreeUi(false);
          self.setPaymentUpdating(false);
          return;
        }

        // Free checkout path: $0 total — skip Stripe, show a free-complete button.
        if (data.free_checkout === true) {
          self.isFreeCheckout = true;
          self.selectedSavedToken = null;
          self.stripeElementMounted = false;
          $mountPoint.empty();
          $('.mepr-checkout-payment-element-wrap').hide();
          $('#mepr-saved-methods-wrapper').hide();
          $('.mepr-checkout-save-card').hide();
          $btn.hide();
          self.setNoGatewayFreeUi(true);
          // Show the free checkout button; create it if it doesn't exist yet.
          var $freeBtn = $('#mepr-free-checkout-btn');
          if (!$freeBtn.length) {
            $freeBtn = $('<button type="button" id="mepr-free-checkout-btn" class="mepr-btn mepr-btn--primary mepr-free-checkout-btn">' +
              (data.message || 'Complete Order') +
              '</button>');
            $btn.after($freeBtn);
          }
          $freeBtn.show();
          self.setPaymentUpdating(false);
          return;
        }

        // Offline gateway path: no Stripe PI and no order yet — the order is created on Pay Now.
        if (data.offline === true) {
          self.isOfflineCheckout = true;
          self.orderId = 0;
          self.selectedSavedToken = null;
          self.stripeElementMounted = false;
          $mountPoint.empty();
          $('.mepr-checkout-payment-element-wrap').hide();
          $('#mepr-saved-methods-wrapper').hide();
          $('.mepr-checkout-save-card').hide();
          $('#mepr-free-checkout-btn').hide();
          $btn.show();
          self.updatePaymentAmount(data.total, data.total_formatted);
          self.setPaymentUpdating(false);
          return;
        }

        // Paid (Stripe) path: clear free/offline state in case the total changed (e.g. coupon removed).
        if (self.isFreeCheckout) {
          self.isFreeCheckout = false;
          $('#mepr-free-checkout-btn').hide();
          $btn.show();
          $mountWrap.show();
        }
        self.isOfflineCheckout = false;

        var elementsOpts = data.elements_options || {};
        var total        = data.total;
        var savedMethods = data.saved_methods || [];

        self.addressSource = data.address_source || 'none';
        self.buyer         = data.buyer || null;

        // No order/PI yet — created on Pay Now. Track the confirm mode for that moment.
        self.orderId       = 0;
        self.isSetupIntent = (data.setup_intent === true);

        // Update the Place Order button label (does not enable it — the Element-ready
        // event / saved-method branch below owns the enabled state).
        self.updatePaymentAmount(total, data.total_formatted);

        // If returning user has saved methods, set default token so the new card form
        // stays hidden and they can pay with one click. Skip when forcing a new card.
        if (savedMethods.length > 0 && !forNewCard && $('#mepr-saved-methods-wrapper').length) {
          var defaultMethod = null;
          for (var i = 0; i < savedMethods.length; i++) {
            if (savedMethods[i].is_default) {
              defaultMethod = savedMethods[i];
              break;
            }
          }
          if (!defaultMethod) {
            defaultMethod = savedMethods[0];
          }
          self.selectedSavedToken = defaultMethod.token;
          // Rebuild the panel from the payload — the usable list can change mid-session (the
          // active-currency customer filter), so server-rendered rows may be stale.
          self.renderSavedMethods(savedMethods, defaultMethod);
          // Saved-card path: show the saved panel, hide the new-card element + save-card option.
          $('#mepr-saved-methods-wrapper').show();
          $mountWrap.hide();
          $('.mepr-checkout-save-card').hide();
          // No Element to mount — saved card can be submitted immediately.
          self.setPaymentUpdating(false);
          return;
        }

        // No saved methods (or forNewCard) — hide the (possibly stale server-rendered) saved panel,
        // show the save-card option and the deferred Payment Element (the saved-card branch may
        // have hidden its container on a previous render).
        self.selectedSavedToken = null;
        if (!forNewCard) {
          $('#mepr-saved-methods-wrapper').hide();
        }
        $mountWrap.show();
        self.stripeSaveCard().show();

        // Fast path: an Element is already mounted in the same mode (e.g. coupon/bump changed the
        // amount). Update its amount in place — no re-create, no flicker, keeps a typed-in card.
        if (self.stripeElementMounted && self.stripeElements && self._elementsMode === elementsOpts.mode) {
          if (elementsOpts.mode === 'payment' && typeof elementsOpts.amount !== 'undefined') {
            self.stripeElements.update({ amount: elementsOpts.amount });
          }
          // The address source can change with the cart (a bump adding a physical product).
          self.syncBillingFields();
          self.setPaymentUpdating(false);
          return;
        }

        // Find the Stripe key for the selected gateway.
        var gws       = (window.MeprCartCheckout.available_gateways || []);
        var activeGw  = null;
        for (var gi = 0; gi < gws.length; gi++) {
          if (gws[gi].id === self.selectedGatewayId) { activeGw = gws[gi]; break; }
        }
        var stripeKey = activeGw ? activeGw.stripe_key : '';
        if (!stripeKey || typeof Stripe === 'undefined') {
          $errorEl.text('Stripe is not available. Please refresh and try again.').show();
          return; // Leave the button locked — cannot pay without Stripe.
        }

        self.stripeInstance = Stripe(stripeKey);

        // Deferred mode: create Elements with mode/amount/currency/paymentMethodTypes and NO
        // client_secret. The PaymentIntent/SetupIntent is created server-side at Pay Now and the
        // Element confirms against its client_secret then. paymentMethodTypes mirrors the intent's
        // (same gateway filtering), so the customized methods shown == what the intent accepts.
        var elementsConfig = {
          mode:               elementsOpts.mode,
          currency:           elementsOpts.currency,
          paymentMethodTypes: elementsOpts.paymentMethodTypes,
        };
        if (elementsOpts.mode === 'payment' && typeof elementsOpts.amount !== 'undefined') {
          elementsConfig.amount = elementsOpts.amount;
        }
        if (elementsOpts.setupFutureUsage) { elementsConfig.setupFutureUsage = elementsOpts.setupFutureUsage; }
        if (elementsOpts.appearance) { elementsConfig.appearance = elementsOpts.appearance; }
        if (elementsOpts.locale) { elementsConfig.locale = elementsOpts.locale; }

        self.stripeElements = self.stripeInstance.elements(elementsConfig);
        self._elementsMode  = elementsOpts.mode;

        // Create and mount the Payment Element. Keep the button locked until the Element fires
        // 'ready' so Pay Now can't be clicked before the form is interactive (race guard).
        // Seed the collected billing address and pass the gateway's Payment Element terms.
        // When the Element offers SEPA, its email and address are hidden when the buyer's details hold them.
        self.stripePaymentMethodTypes = elementsOpts.paymentMethodTypes || null;
        self.billingFields = self.billingFieldsFor();
        var paymentElementOptions = {
          defaultValues: { billingDetails: MeprStripeBillingDetails.forPrefill(self.getBillingDetails(), self.stripePaymentMethodTypes) }
        };
        if (MeprStripeBillingDetails.offersSepa(self.stripePaymentMethodTypes)) {
          paymentElementOptions.fields = MeprStripeBillingDetails.fields(self.billingFields);
        }
        if (window.MeprCartCheckout.payment_element_terms) {
          paymentElementOptions.terms = window.MeprCartCheckout.payment_element_terms;
        }

        self.stripePaymentType    = null;
        self.stripePaymentElement = self.stripeElements.create('payment', paymentElementOptions);
        self.stripePaymentElement.on('change', function (event) {
          self.stripePaymentType = (event && event.value && typeof event.value.type === 'string') ? event.value.type : null;
        });
        self.stripePaymentElement.on('ready', function () {
          if (mySeq !== self._initSeq) { return; }
          self.setPaymentUpdating(false);
        });
        self.stripePaymentElement.on('loaderror', function () {
          if (mySeq !== self._initSeq) { return; }
          $errorEl.text('Unable to load the payment form. Please refresh and try again.').show();
          // Leave the button locked — the form failed to load.
        });
        $mountPoint.empty();
        if ($mountPoint[0]) {
          self.stripePaymentElement.mount($mountPoint[0]);
          self.stripeElementMounted = true;
        }
      })
      .fail(function (xhr) {
        if (mySeq !== self._initSeq) { return; }
        var msg = 'Unable to initialize payment. Please try again.';
        try {
          var resp = JSON.parse(xhr.responseText);
          if (resp && resp.data && resp.data.message) { msg = resp.data.message; }
        } catch (e) { /* use default */ }
        $errorEl.text(msg).show();
        self.setPaymentUpdating(false);
      });
    },

    // ---------------------------------------------------------------------------
    // placeOrder — Stripe Payment Element submission and order completion
    // ---------------------------------------------------------------------------

    // Single-page mode: validate + persist every non-payment section before paying.
    // The account step is what creates and logs in a guest buyer (it may reload the
    // page on account creation, same as the wizard flow). Wizard mode never runs this.
    _validateAllStepsThen: function (done) {
      var self    = this;
      var isGuest = this._isSinglePageGuest();
      var pending = this.steps.filter(function (id) {
        if (id === 'payment') { return false; }
        // Guests: the account step is created inside the payment request itself
        // (one-click pay) — validating it here would create the user + reload.
        if (id === 'account' && isGuest) { return false; }
        return true;
      });

      var next = function () {
        if (!pending.length) { done(true); return; }
        self.validateStep(pending.shift(), function (ok) {
          if (!ok) { done(false); return; }
          next();
        });
      };

      next();
    },

    // True for a guest on the single-page checkout, whose payment request creates the account.
    _isSinglePageGuest: function () {
      return !this.isWizard && !!$('.mepr-checkout-account--guest').length;
    },

    // Single-page guests send their account fields with the payment request — the
    // server creates the account inside that request. Empty for wizard/logged-in.
    _inlineAccountPayload: function () {
      if (!this._isSinglePageGuest()) { return {}; }
      return this.getStepFormData('account');
    },

    // Single-page guests: the custom field steps, saved once the account exists.
    _inlineDetailsSteps: function () {
      if (!this._isSinglePageGuest()) { return []; }
      return $.grep(this.steps, function (id) {
        return $('[data-step="' + id + '"]').attr('data-step-view') === 'custom-fields';
      });
    },

    // The custom field values a single-page guest's order request carries.
    _inlineDetailsPayload: function () {
      var self = this, values = {};
      $.each(this._inlineDetailsSteps(), function (i, id) { $.extend(values, self.getStepFormData(id).data); });
      return values;
    },

    // The files a single-page guest's order request carries.
    _orderFiles: function () {
      var self = this, files = {};
      $.each(this._inlineDetailsSteps(), function (i, id) { $.extend(files, self.getStepFiles(id)); });
      return files;
    },

    // The buyer's form values the order request carries: consents, signup fields, custom fields and a guest's account.
    _orderFields: function () {
      return $.extend({}, this._consentValues(), this._signupFieldValues(), this._inlineAccountPayload(), this._inlineDetailsPayload());
    },

    // Account errors returned by the payment endpoints (single-page guest flow).
    // Returns true when the response was fully presented to the buyer.
    _handleAccountPaymentError: function (data) {
      if (!data) { return false; }
      if (data.email_collision) {
        this.handleEmailCollision(data.email || '');
        return true;
      }
      if (data.redirect) {
        window.location.href = data.redirect;
        return true;
      }
      if (data.reload) {
        window.location.reload();
        return true;
      }
      if (data.errors) {
        var total = Object.keys(data.errors).length;
        return this.showFieldErrors('account', data.errors) === total;
      }
      return false;
    },

    // ToS / Privacy Policy checkboxes — legacy-style validation: mark the row invalid and
    // show the message in the payment errors area (no native browser popups).
    _consentsAccepted: function () {
      var i18n     = (window.MeprCartCheckout && window.MeprCartCheckout.i18n) || {};
      var $errorEl = $('#mepr-cart-payment-errors');
      var message  = '';

      $('.mepr-checkout-consent input[type="checkbox"]').each(function () {
        $(this).closest('.mepr-checkout-consent').toggleClass('invalid', !this.checked);
        if (!this.checked && !message) {
          message = this.id === 'mepr_agree_to_tos'
            ? (i18n.tos_required || 'You must agree to the Terms of Service')
            : (i18n.privacy_required || 'You must agree to the Privacy Policy');
        }
      });

      if (message) {
        $errorEl.text(message).show();
        return false;
      }

      $errorEl.hide().text('');
      return true;
    },

    // Consent values for the payment endpoints — same field names as the legacy signup form.
    _consentValues: function () {
      return {
        mepr_agree_to_tos:            $('#mepr_agree_to_tos').is(':checked') ? '1' : '',
        mepr_agree_to_privacy_policy: $('#mepr_agree_to_privacy_policy').is(':checked') ? '1' : '',
      };
    },

    // Email add-on opt-ins; unticked boxes are left out because add-ons test isset().
    _signupFieldValues: function () {
      var values = {};
      $('.mepr-checkout-signup-fields').find('input, select, textarea').each(function () {
        var $el  = $(this);
        var name = $el.attr('name');
        if (!name || (($el.is(':checkbox') || $el.is(':radio')) && !$el.is(':checked'))) { return; }
        values[name] = $el.val();
      });
      return values;
    },

    placeOrder: function (e) {
      e.preventDefault();

      if (this.isProcessing) { return; }
      // Block submission while the payment step is still (re)initializing / mounting.
      if (!this.paymentReady) { return; }
      if (!this._consentsAccepted()) { return; }

      this._lockBillingStep();

      // Single-page mode only: run the step pipeline (account/billing/custom fields)
      // before payment — wizard mode has already validated each step via Continue.
      var self0 = this;
      if (!this.isWizard && !this._stepsValidated) {
        this._validateAllStepsThen(function (ok) {
          if (!ok) {
            self0._unlockBillingStep();
            return;
          }
          self0._stepsValidated = true;
          self0.placeOrder(e);
          self0._stepsValidated = false;
        });
        return;
      }

      var self         = this;
      var $btn         = $('#mepr-cart-place-order');
      var $errorEl     = $('#mepr-cart-payment-errors');
      var originalHtml = $btn.html();

      this.isProcessing = true;
      var processingLabel = (window.MeprCartCheckout.i18n && window.MeprCartCheckout.i18n.processing) || 'Processing...';
      $btn.prop('disabled', true).html('<span class="mepr-checkout-spinner" aria-hidden="true"></span> ' + processingLabel);
      $errorEl.hide().text('');

      // Disable all form fields to prevent changes during payment.
      var $formFields = $('[data-step="payment"]').find('input, select, textarea, button');
      $formFields.prop('disabled', true);

      // The buyer's form values every order request in this click carries, read once.
      var orderFields = self._orderFields();
      var orderFiles  = self._orderFiles();

      // The files ride only the first order request of this click: the one that can create the guest's account.
      // A request that fails before the account exists has used them up; the next click reads them again.
      var takeOrderFiles = function () {
        var files = orderFiles;
        orderFiles = {};
        return files;
      };

      // Ends a poll. A paid order keeps Pay disabled for good; Offline took no payment, and a new click
      // settles the same order, so it shows the server's message and gives Pay back.
      var showStillProcessing = function (fallbackMsg) {
        if (self.isOfflineCheckout) {
          $errorEl.text(fallbackMsg || self.genericError()).show();
          self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
          return;
        }
        $errorEl.text((window.MeprCartCheckout.i18n && window.MeprCartCheckout.i18n.order_still_processing) || fallbackMsg || self.genericError()).show();
      };

      // Shared, gateway-neutral order completion: POST place_order. The server routes to the
      // active gateway's handler (confirm_payment) and returns a redirect. extraData carries
      // gateway-specific proof of payment (payment_intent_id / payment_method token / none for
      // offline). New gateways reuse this unchanged.
      var submitFinalOrder = function (extraData, attempt, checkError) {
        attempt = attempt || 0;
        var savedToken = self.selectedSavedToken;
        self._ajax({ url: window.MeprCartCheckout.ajax_url }, $.extend({
          action:     'mepr_cart_place_order',
          nonce:      window.MeprCartCheckout.nonce,
          gateway_id: self.selectedGatewayId || '',
        }, orderFields, extraData), takeOrderFiles())
        .done(function (response) {
          if (response.success && response.data && response.data.redirect) {
            window.location.href = response.data.redirect;
          } else {
            if (attempt > 0) {
              showStillProcessing(response.data && response.data.message);
              return;
            }
            if (self._handleAccountPaymentError(response.data)) {
              self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
              return;
            }
            var msg = (response.data && response.data.message) ? response.data.message : self.genericError();
            $errorEl.text(msg).show();
            // Saved card permanently invalid — drop it and re-init so the user can enter a new card.
            if (response.data && response.data.error_code === 'saved_card_invalid' && savedToken) {
              $('input[name="saved_payment_method"][value="' + savedToken + '"]').closest('label').remove();
              self.selectedSavedToken = null;
              self.resetStripeElement();
              self.stripeMountWrap().show();
              self.initPaymentStep();
            }
            self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
          }
        })
        .fail(function (xhr) {
          var r    = xhr.responseJSON;
          var data = r && r.data;
          // A 402 means nothing was charged and nothing is in flight: show the error and give Pay back.
          if (xhr.status === 402) {
            $errorEl.text(checkError || (data && data.message) || self.genericError()).show();
            self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
            return;
          }
          // Another request is completing this paid order: poll the same order with Pay kept disabled.
          var isProcessing = data && data.error_code === 'order_processing';
          // A dropped or timed-out request is retried once polling has started, or once Stripe.js confirmed the
          // payment (payment_intent_id, which also carries a SetupIntent id), since Pay would charge again.
          var isTransient = (attempt > 0 || !!extraData.payment_intent_id) && (xhr.status === 0 || xhr.status >= 500);
          // A saved card is charged inside this request, so one that got no clean answer may have charged it:
          // check once without the token; the server completes a charged order or answers 402.
          var isSavedCardCheck = attempt === 0 && !!extraData.payment_method && (xhr.status === 0 || xhr.status >= 500);
          if (isProcessing || isTransient || isSavedCardCheck) {
            // An inline guest login rotated the session; poll with the nonce issued for it.
            if (data && data.new_nonce) {
              window.MeprCartCheckout.nonce = data.new_nonce;
            }
            if (attempt < 5) {
              var pollData = $.extend({}, extraData);
              delete pollData.payment_method; // Never re-confirm a saved card; the server reads the stored intent.
              if (data && data.order_id) {
                pollData.order_id = data.order_id;
              }
              var firstError = isSavedCardCheck ? ((data && data.message) || '') : checkError;
              setTimeout(function () { submitFinalOrder(pollData, attempt + 1, firstError); }, 2000);
            } else {
              showStillProcessing(data && data.message);
            }
            return;
          }
          if (attempt > 0) {
            showStillProcessing(data && data.message);
            return;
          }
          if (self._handleAccountPaymentError(r && r.data)) {
            self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
            return;
          }
          var msg = (r && r.data && r.data.message) ? r.data.message : self.genericError();
          $errorEl.text(msg).show();
          self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
        });
      };

      // Create the order + gateway intent NOW (deferred to this click — never on step entry).
      // Server-side this is gateway-neutral (initiate_payment → handler.initiate); for Stripe it
      // returns a client_secret to confirm against. Resolves with response.data, rejects with {message}.
      var createOrderIntent = function () {
        var saveCard = self.stripeSaveCardValue();
        return self._ajax({ url: window.MeprCartCheckout.ajax_url }, $.extend({
          action:     'mepr_cart_create_payment_intent',
          nonce:      window.MeprCartCheckout.nonce,
          save_card:  saveCard,
          gateway_id: self.selectedGatewayId || '',
        }, orderFields), takeOrderFiles()).then(function (response) {
          if (!response || !response.success) {
            var data = (response && response.data) || {};
            if (self._handleAccountPaymentError(data)) {
              return $.Deferred().reject({ handled: true }).promise();
            }
            return $.Deferred().reject({ message: data.message || self.genericError() }).promise();
          }
          // Inline account creation rotates the session — adopt the fresh nonce for place_order.
          if (response.data.new_nonce) {
            window.MeprCartCheckout.nonce = response.data.new_nonce;
          }
          return response.data;
        }, function (xhr) {
          // Validation failures arrive as HTTP 4xx — route account errors to their fields.
          var data = (xhr && xhr.responseJSON && xhr.responseJSON.data) || null;
          // A guest signed in by this request gets a nonce for the new session, so Pay can be retried.
          if (data && data.new_nonce) {
            window.MeprCartCheckout.nonce = data.new_nonce;
          }
          if (self._handleAccountPaymentError(data)) {
            return $.Deferred().reject({ handled: true }).promise();
          }
          return $.Deferred().reject({ message: (data && data.message) || self.genericError() }).promise();
        });
      };

      // --- Gateway dispatch ---------------------------------------------------------------
      // Each gateway's Pay Now flow is one branch below. Adding a gateway (PayPal, Square,
      // Authorize.net, ...) = add a server handler (prepare/initiate/confirm) + a branch here.
      // The order is created server-side in this click for every gateway, never earlier.

      // Offline: server creates + completes the order (no order_id, no intent).
      if (self.isOfflineCheckout) {
        submitFinalOrder({});
        return;
      }

      // Stripe — saved card: create the intent, then confirm server-side with the stored token.
      var savedToken = self.selectedSavedToken;
      if (savedToken && savedToken !== 'new') {
        var saveCardSaved = self.stripeSaveCardValue();
        createOrderIntent()
        .done(function (data) {
          if (data.free_checkout === true) { self._resetPlaceOrderBtn($btn, originalHtml, $formFields); self.initPaymentStep(); return; }
          self.orderId = data.order_id;
          submitFinalOrder({ order_id: self.orderId, payment_method: savedToken, save_card: saveCardSaved });
        })
        .fail(function (err) {
          if (err && err.handled) {
            self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
            return;
          }
          $errorEl.text((err && err.message) || self.genericError()).show();
          self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
        });
        return;
      }

      // Stripe — new card via the deferred Payment Element.
      if (!this.stripeInstance || !this.stripeElements) {
        $errorEl.text('Payment form is not ready. Please wait and try again.').show();
        self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
        return;
      }

      // Bring the hidden SEPA fields in line with the buyer's details before anything is sent.
      var billingCheck = self.checkBillingFields();
      if (billingCheck !== 'ok') {
        var checkMessage = billingCheck === 'revealed' && window.MeprCartCheckout.i18n && window.MeprCartCheckout.i18n.check_bank_details;
        $errorEl.text(checkMessage || self.genericError()).show();
        self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
        return;
      }

      // The billing details confirmed below are the ones read now, with the rest of the order.
      var submitDetails       = self.getBillingDetails();
      var submitAddressHidden = self.billingFields.address;

      // Step 1: Validate the Payment Element (deferred mode requires submit() before intent creation).
      self.stripeElements.submit()
      .then(function (result) {
        if (result.error) {
          $errorEl.text(result.error.message).show();
          self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
          return null;
        }
        // Step 2: Create the order + PaymentIntent/SetupIntent server-side; get its client_secret.
        return createOrderIntent();
      })
      .then(function (data) {
        if (!data) { return null; } // submit() validation error handled above.
        if (data.free_checkout === true) {
          // Total dropped to $0 between mount and Pay Now — switch to the free flow.
          self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
          self.initPaymentStep();
          return null;
        }
        self.orderId       = data.order_id;
        self.isSetupIntent = (data.setup_intent === true);

        // Sync deferred Element amount to the intent (invoice tax rounding can differ by a cent).
        var intentAmount = data.elements_options && data.elements_options.amount;
        if (intentAmount && self.stripeElements && typeof self.stripeElements.update === 'function') {
          try { self.stripeElements.update({ amount: intentAmount }); } catch (e) { /* ignore */ }
        }

        // Step 3: Confirm against the freshly created intent. redirect:'if_required' resolves the
        // promise for on-page flows; 3DS / redirect methods (BNPL, wallets) navigate via return_url.
        var confirmOpts = {
          elements:      self.stripeElements,
          clientSecret:  data.client_secret,
          confirmParams: {
            return_url:          window.MeprCartCheckout.thankyou_url + '?order_id=' + (self.orderId || ''),
            payment_method_data: {
              billing_details: MeprStripeBillingDetails.forConfirm(
                submitDetails,
                self.stripePaymentType,
                submitAddressHidden
              ),
            },
          },
          redirect: 'if_required',
        };

        return self.isSetupIntent
          ? self.stripeInstance.confirmSetup(confirmOpts)
          : self.stripeInstance.confirmPayment(confirmOpts);
      })
      .then(function (result) {
        if (!result) { return; } // Handled above (validation error / free path).

        if (result.error) {
          // Payment error (card declined, etc.) — show message and re-enable.
          $errorEl.text(result.error.message).show();
          self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
          return;
        }

        // Step 4: Confirmed client-side — complete the order server-side and redirect.
        var intent   = result.paymentIntent || result.setupIntent;
        var piId     = intent ? intent.id : '';
        var saveCard = self.stripeSaveCardValue();

        submitFinalOrder({ order_id: self.orderId, payment_intent_id: piId, save_card: saveCard });
      })
      .catch(function (err) {
        if (err && err.handled) {
          self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
          return;
        }
        var msg;
        if (err instanceof Error) {
          // Stripe.js throws, rather than rejecting with a message, when a hidden billing field has
          // no value. The server's own failures arrive as plain { message } objects and keep their text.
          console.error(err);
          msg = self.genericError();
        } else {
          msg = (err && err.message) ? err.message : self.genericError();
        }
        $errorEl.text(msg).show();
        self._resetPlaceOrderBtn($btn, originalHtml, $formFields);
      });
    },

    // ---------------------------------------------------------------------------
    // placeFreeOrder — submit a $0 cart order without Stripe
    // ---------------------------------------------------------------------------

    placeFreeOrder: function (e) {
      if (this.isProcessing) { return; }
      if (!this.paymentReady) { return; }
      if (!this._consentsAccepted()) { return; }

      // Single-page mode only: run the step pipeline before the free order (see placeOrder).
      var self0 = this;
      if (!this.isWizard && !this._stepsValidated) {
        this._validateAllStepsThen(function (ok) {
          if (!ok) { return; }
          self0._stepsValidated = true;
          self0.placeFreeOrder(e);
          self0._stepsValidated = false;
        });
        return;
      }

      var self        = this;
      var $freeBtn    = $('#mepr-free-checkout-btn');
      var $errorEl    = $('#mepr-cart-payment-errors');
      var originalTxt = $freeBtn.text();

      this.isProcessing = true;
      $freeBtn.prop('disabled', true).text((window.MeprCartCheckout.i18n && window.MeprCartCheckout.i18n.processing) || 'Processing...');
      $errorEl.hide().text('');

      this._ajax({ url: window.MeprCartCheckout.ajax_url }, $.extend({
        action:        'mepr_cart_place_order',
        nonce:         window.MeprCartCheckout.nonce,
        free_checkout: 'true',
      }, this._orderFields()), this._orderFiles())
      .done(function (response) {
        if (response.success && response.data && response.data.redirect) {
          window.location.href = response.data.redirect;
        } else {
          if (!self._handleAccountPaymentError(response.data)) {
            var msg = (response.data && response.data.message) ? response.data.message : self.genericError();
            $errorEl.text(msg).show();
          }
          self.isProcessing = false;
          $freeBtn.prop('disabled', false).text(originalTxt);
        }
      })
      .fail(function (xhr) {
        var msg = '';
        try {
          var resp = JSON.parse(xhr.responseText);
          if (resp && resp.data && self._handleAccountPaymentError(resp.data)) {
            self.isProcessing = false;
            $freeBtn.prop('disabled', false).text(originalTxt);
            return;
          }
          if (resp && resp.data && resp.data.message) { msg = resp.data.message; }
        } catch (e) { /* use default */ }
        $errorEl.text(msg || self.genericError()).show();
        self.isProcessing = false;
        $freeBtn.prop('disabled', false).text(originalTxt);
      });
    },

    // ---------------------------------------------------------------------------
    // _resetPlaceOrderBtn — internal helper to restore button and form after error
    // ---------------------------------------------------------------------------

    _resetPlaceOrderBtn: function ($btn, originalHtml, $formFields) {
      this.isProcessing = false;
      $btn.prop('disabled', this.isPurchaseBlocked()).html(originalHtml);
      if ($formFields) {
        $formFields.prop('disabled', false);
      }
      this._unlockBillingStep();
    },

    // The billing step stays unchanged while a Pay is in flight: an edit would recalculate tax and save an address
    // other than the one validated and confirmed. Validation reads the fields' values directly, disabled or not.
    _lockBillingStep: function () {
      if (this._lockedBillingFields) { return; }
      this._lockedBillingFields = $('[data-step="billing"]').find('input, select, textarea').filter(':enabled').prop('disabled', true);
    },

    // Enables only the billing fields the lock disabled, so a field disabled for another reason stays disabled.
    _unlockBillingStep: function () {
      if (!this._lockedBillingFields) { return; }
      this._lockedBillingFields.prop('disabled', false);
      this._lockedBillingFields = null;
    },

    // ---------------------------------------------------------------------------
    // onChangePaymentMethod — reveal saved cards list and new card option
    // ---------------------------------------------------------------------------

    onChangePaymentMethod: function (e) {
      e.preventDefault();
      $('#mepr-saved-method-default').hide();
      $('#mepr-saved-methods-list').slideDown(200);
    },

    // ---------------------------------------------------------------------------
    // renderSavedMethods — rebuild the saved panel from the AJAX payload (the usable
    // list is filtered to the active-currency Stripe customer, so server-rendered
    // rows can be stale after a currency change)
    // ---------------------------------------------------------------------------

    renderSavedMethods: function (methods, defaultMethod) {
      var i18n     = (window.MeprCartCheckout && window.MeprCartCheckout.i18n) || {};
      var endingIn = i18n.ending_in || 'ending in %s';
      var ucfirst  = function (str) { return str ? str.charAt(0).toUpperCase() + str.slice(1) : ''; };

      var $def = $('#mepr-saved-method-default');
      if ($def.length && defaultMethod) {
        $def.find('.mepr-card-brand').text(ucfirst(defaultMethod.brand));
        $def.find('.mepr-card-last4').text(endingIn.replace('%s', defaultMethod.last4 || ''));
        $def.find('.mepr-card-exp').text(defaultMethod.exp || '');
      }

      var $list = $('#mepr-saved-methods-list');
      if (!$list.length) {
        return;
      }
      var $newOpt = $list.find('.mepr-saved-method-option--new').detach();
      $list.empty();
      for (var i = 0; i < methods.length; i++) {
        var m      = methods[i];
        var $label = $('<label>', { 'class': 'mepr-saved-method-option' });
        $('<input>', { type: 'radio', name: 'saved_payment_method', value: m.token }).prop('checked', defaultMethod && m.token === defaultMethod.token).appendTo($label);
        $('<span>', { 'class': 'mepr-card-brand', text: ucfirst(m.brand) }).appendTo($label);
        $('<span>', { 'class': 'mepr-card-last4', text: endingIn.replace('%s', m.last4 || '') }).appendTo($label);
        $('<span>', { 'class': 'mepr-card-exp', text: m.exp || '' }).appendTo($label);
        $list.append($label);
      }
      if ($newOpt.length) {
        $list.append($newOpt);
      } else {
        var $newLabel = $('<label>', { 'class': 'mepr-saved-method-option mepr-saved-method-option--new' });
        $('<input>', { type: 'radio', name: 'saved_payment_method', value: 'new' }).appendTo($newLabel);
        $('<span>', { text: i18n.use_new_method || 'Use a new payment method' }).appendTo($newLabel);
        $list.append($newLabel);
      }
    },

    // ---------------------------------------------------------------------------
    // onSavedMethodSelect — handle radio selection among saved cards / new card
    // ---------------------------------------------------------------------------

    onSavedMethodSelect: function (e) {
      var value = $(e.target).val();

      if (value === 'new') {
        // User wants to enter a new card — show the deferred Payment Element + save card option.
        // Always route through initPaymentStep(true): it fetches the mount config and mounts the
        // Element, keeping the Pay Now button locked until the Element fires 'ready' (race guard).
        this.selectedSavedToken = null;
        this.resetStripeElement();
        this.stripeMountWrap().show();
        this.stripeSaveCard().show();
        this.initPaymentStep(true);
      } else {
        // User selected a saved card — hide the Stripe Payment Element and save card option.
        this.selectedSavedToken = value;
        this.stripeMountWrap().slideUp(200);
        this.stripeSaveCard().hide();
      }
    },

    // ---------------------------------------------------------------------------
    // getBillingDetails — build Stripe billing_details from billing step fields
    // ---------------------------------------------------------------------------

    getBillingDetails: function () {
      var $billingStep = $('[data-step="billing"]');
      var $accountStep = $('[data-step="account"]');

      // Name: from account step or billing step.
      var firstName = $billingStep.find('[name="billing[first_name]"]').val()
                   || $accountStep.find('[name="account[first_name]"]').val()
                   || '';
      var lastName  = $billingStep.find('[name="billing[last_name]"]').val()
                   || $accountStep.find('[name="account[last_name]"]').val()
                   || '';
      var email     = $accountStep.find('[name="account[email]"]').val()
                   || $billingStep.find('[name="billing[email]"]').val()
                   || '';

      // A logged-in buyer has no account step; their email and name come from the mount config, and so does their
      // saved address when the cart has no billing step.
      var buyer   = this.buyer || {};
      var address = (!$billingStep.length && buyer.address) ? $.extend({}, buyer.address) : {
        country:     $billingStep.find('[name="billing[country]"]').val()  || '',
        state:       $billingStep.find('[name="billing[state]"]').val()    || '',
        city:        $billingStep.find('[name="billing[city]"]').val()     || '',
        postal_code: $billingStep.find('[name="billing[postcode]"]').val() || '',
        line1:       $billingStep.find('[name="billing[street]"]').val()   || '',
        line2:       '',
      };

      return {
        name:    String(firstName + ' ' + lastName).trim() || String(buyer.name || ''),
        email:   String(email).trim() || String(buyer.email || ''),
        address: address,
      };
    },

    // ---------------------------------------------------------------------------
    // billingFieldsFor — which of the SEPA form's billing fields to hide, given the form now
    // (none when the Payment Element does not offer SEPA)
    // ---------------------------------------------------------------------------

    /**
     * @return {{email: boolean, address: boolean}}
     */
    billingFieldsFor: function () {
      if (!MeprStripeBillingDetails.offersSepa(this.stripePaymentMethodTypes)) {
        return { email: false, address: false };
      }

      var $billingStep = $('[data-step="billing"]');
      var hasEmail     = $('[data-step="account"]').find('[name="account[email]"]').length > 0 || !!(this.buyer && this.buyer.email);
      var names        = { line1: 'street', city: 'city', country: 'country', postal_code: 'postcode' };
      // Without a billing step, the saved address the server sends stands in for the inputs.
      var hasAddress   = (!$billingStep.length && !!(this.buyer && this.buyer.address)) || MeprStripeBillingDetails.hasAddressInputs(function (key) {
        var name = 'billing[' + names[key] + ']';

        return $billingStep.find('input[name="' + name + '"], select[name="' + name + '"]').length > 0;
      });

      // The saved-address source applies only without a billing step; a billing step still on the page (an order bump
      // that needed one was removed) hides SEPA's address only once its own inputs are complete.
      var source = (this.buyer && this.buyer.address && $billingStep.length) ? 'optional' : this.addressSource;

      return MeprStripeBillingDetails.hidden(source, this.getBillingDetails().address, hasEmail, hasAddress);
    },

    // ---------------------------------------------------------------------------
    // syncBillingFields — bring the Payment Element's hidden SEPA fields in line with the form
    // ---------------------------------------------------------------------------

    syncBillingFields: function () {
      // The billing details of a Pay Now in flight are already captured.
      if (!this.stripePaymentElement || this.isProcessing) { return; }

      var next = this.billingFieldsFor();

      MeprStripeBillingDetails.sync(this.stripePaymentElement, this.billingFields, next);
      this.billingFields = next;
    },

    // ---------------------------------------------------------------------------
    // checkBillingFields — the Pay Now check of the hidden SEPA fields (MeprStripeBillingDetails.check):
    // 'ok', 'revealed' (a field the buyer has not seen was just revealed) or 'missing' (a hidden value
    // the server does not validate is blank).
    // ---------------------------------------------------------------------------

    checkBillingFields: function () {
      if (!this.stripePaymentElement) { return 'ok'; }

      var next   = this.billingFieldsFor();
      var result = MeprStripeBillingDetails.check(
        this.stripePaymentElement,
        this.billingFields,
        next,
        this.stripePaymentType,
        this.getBillingDetails(),
        {
          // A guest's email and a required address are validated by the server before the order is created.
          email:   !$('.mepr-checkout-account--guest').length,
          address: this.addressSource !== 'required',
        }
      );

      this.billingFields = next;

      if (result.state === 'missing') {
        console.error('MemberPress: the billing details hidden from Stripe are missing: ' + result.missing.join(', '));
      }

      return result.state;
    },

    // ---------------------------------------------------------------------------
    // refreshPrefill — push the buyer's current details into the Payment Element's prefill.
    // Stripe applies it only to fields it has not rendered yet.
    // ---------------------------------------------------------------------------

    refreshPrefill: function () {
      var self = this;

      clearTimeout(self._prefillTimer);
      self._prefillTimer = setTimeout(function () {
        if (self.stripePaymentElement) {
          self.stripePaymentElement.update({ defaultValues: { billingDetails: MeprStripeBillingDetails.forPrefill(self.getBillingDetails(), self.stripePaymentMethodTypes) } });
        }
      }, 50);
    },

    // ---------------------------------------------------------------------------
    // updatePaymentAmount — update Place Order button text with live total
    // ---------------------------------------------------------------------------

    // totalFormatted is the server's display string; total is only the fallback source.
    updatePaymentAmount: function (total, totalFormatted) {
      if (total === undefined || total === null) { return; }

      var $btn = $('#mepr-cart-place-order');

      // Free vs SetupIntent vs card is the server's decision (initPaymentStep), never inferred
      // from the total here. On the billing step isSetupIntent isn't known yet, so a $0 total
      // would otherwise create a free-checkout button and strand it on the payment step.
      // The server renders the button as a translated label plus an amount span. Setting
      // .text() below discards that span, so keep the original markup to restore from when
      // the cart stops being a SetupIntent (e.g. a coupon that zeroed the first payment is
      // removed) — otherwise the button keeps the wrong label and no amount at all.
      if (this.payButtonHtml === undefined) {
        this.payButtonHtml = $btn.html();
      }

      if (this.isSetupIntent) {
        // Only set the label/visibility — initPaymentStep (via setPaymentUpdating) owns the
        // enabled state so the button can't be clicked mid-reinitialization.
        $btn.text((window.MeprCartCheckout.i18n && window.MeprCartCheckout.i18n.complete_order) || 'Complete Order').show();
        return;
      }

      // While the server-driven free button is showing there is no amount to label.
      if (this.isFreeCheckout) { return; }

      if (!$btn.find('.mepr-cart-total-amount').length && this.payButtonHtml) {
        $btn.html(this.payButtonHtml);
      }

      $btn.find('.mepr-cart-total-amount').text(totalFormatted || this.formatAmount(total));
    },

    // ---------------------------------------------------------------------------
    // Sidebar — qty stepper (Plan 04 implementation)
    // ---------------------------------------------------------------------------

    onSidebarQtyChange: function (e) {
      e.preventDefault();
      var $btn      = $(e.currentTarget);
      if ($btn.prop('disabled')) { return; }

      var self      = CartCheckout;
      var productId = $btn.data('product-id');
      var $qtyVal   = $('.mepr-sidebar-qty-value[data-product-id="' + productId + '"]');
      var $minus    = $('.mepr-sidebar-qty-minus[data-product-id="' + productId + '"]');
      var $plus     = $('.mepr-sidebar-qty-plus[data-product-id="' + productId + '"]');
      var maxQty    = parseInt($plus.data('max'), 10) || 99;
      var isMinus   = $btn.hasClass('mepr-sidebar-qty-minus');
      var currentQty = parseInt($qtyVal.text(), 10) || 1;
      var newQty     = isMinus ? Math.max(1, currentQty - 1) : Math.min(maxQty, currentQty + 1);

      if (newQty === currentQty) { return; }

      // Record the committed qty at the start of a debounce session (first click
      // after the previous AJAX settled) so we can roll back on failure.
      if (!self.sidebarQtyTimers[productId]) {
        self.sidebarQtyCommitted[productId] = currentQty;
      }

      // Optimistic UI — update display and button states immediately on every click.
      $qtyVal.text(newQty);
      $minus.prop('disabled', newQty <= 1);
      $plus.prop('disabled', newQty >= maxQty);

      // Debounce — cancel any pending request and reschedule after 300 ms.
      clearTimeout(self.sidebarQtyTimers[productId]);
      self.sidebarQtyTimers[productId] = setTimeout(function () {
        self.sidebarQtyTimers[productId] = null;

        var finalQty     = parseInt($qtyVal.text(), 10) || 1;
        var committedQty = self.sidebarQtyCommitted[productId];
        var refreshing   = false;
        self.setPaymentUpdating(true);

        $.post(window.MeprCartCheckout.ajax_url, {
          action:     'mepr_cart_update_sidebar',
          nonce:      window.MeprCartCheckout.nonce,
          sub_action: 'update_qty',
          product_id: productId,
          qty:        finalQty,
        })
        .done(function (response) {
          if (response.success && response.data) {
            if (response.data.sidebar_html && window.MeprCartCheckout.replaceSidebarHtml) {
              window.MeprCartCheckout.replaceSidebarHtml(response.data.sidebar_html);
            }
            CartCheckout.updateTotalsDisplay(response.data.totals);
            CartCheckout.updateBylines(response.data.bylines);
            CartCheckout.updateCartBadge(response.data.cart_count);
            // Qty change can orphan a product-specific coupon — same endpoint returns coupon_removed.
            if (response.data.coupon_removed) {
              CartCheckout.notifyCouponRemoved(response.data.coupon_removed);
            }
            self.sidebarQtyCommitted[productId] = finalQty;
            refreshing = self.refreshPaymentUiAfterTotalChange();
          } else {
            // Server rejected — roll back display to last confirmed qty.
            $qtyVal.text(committedQty);
            $minus.prop('disabled', committedQty <= 1);
            $plus.prop('disabled', committedQty >= maxQty);
          }
        })
        .fail(function () {
          $qtyVal.text(committedQty);
          $minus.prop('disabled', committedQty <= 1);
          $plus.prop('disabled', committedQty >= maxQty);
        })
        .always(function () {
          if (!refreshing) {
            self.setPaymentUpdating(false);
          }
        });
      }, 300);
    },

    // ---------------------------------------------------------------------------
    // Sidebar — remove item (Plan 04 implementation)
    // ---------------------------------------------------------------------------

    onSidebarRemove: function (e) {
      e.preventDefault();
      var $btn      = $(e.currentTarget);
      var productId = $btn.data('product-id');
      var $item     = $btn.closest('.mepr-sidebar-item');

      // Move focus before the row disappears so keyboard users are not stranded.
      var $nextFocus = $item.nextAll('.mepr-sidebar-item').first().find('.mepr-sidebar-item__remove').first();
      if (!$nextFocus.length) {
        $nextFocus = $item.prevAll('.mepr-sidebar-item').first().find('.mepr-sidebar-item__remove').first();
      }
      if (!$nextFocus.length) {
        $nextFocus = $('#mepr-coupon-toggle, .mepr-checkout-sidebar__toggle, #mepr-cart-place-order').filter(':visible').first();
      }
      if ($nextFocus.length) {
        $nextFocus.trigger('focus');
      }

      $item.addClass('mepr-sidebar-item--removing');

      var refreshing = false;
      CartCheckout.setPaymentUpdating(true);

      $.post(window.MeprCartCheckout.ajax_url, {
        action:     'mepr_cart_update_sidebar',
        nonce:      window.MeprCartCheckout.nonce,
        sub_action: 'remove',
        product_id: productId,
      })
      .done(function (response) {
        if (response.success && response.data) {
          if (response.data.redirect_to_cart) {
            window.location.href = window.MeprCartCheckout.cart_url;
            return;
          }
          if (response.data.sidebar_html && window.MeprCartCheckout.replaceSidebarHtml) {
            window.MeprCartCheckout.replaceSidebarHtml(response.data.sidebar_html);
          } else {
            $item.remove();
          }
          CartCheckout.updateTotalsDisplay(response.data.totals);
          CartCheckout.updateBylines(response.data.bylines);
          CartCheckout.updateCartBadge(response.data.cart_count);
          // Removing the item may have orphaned the applied coupon — the server detached it and the
          // re-rendered sidebar dropped the coupon row; just notify the buyer.
          if (response.data.coupon_removed) {
            CartCheckout.notifyCouponRemoved(response.data.coupon_removed);
          }
          refreshing = CartCheckout.refreshPaymentUiAfterTotalChange();
        } else {
          $item.removeClass('mepr-sidebar-item--removing');
          $btn.trigger('focus');
        }
      })
      .fail(function () {
        $item.removeClass('mepr-sidebar-item--removing');
        $btn.trigger('focus');
      })
      .always(function () {
        if (!refreshing) {
          CartCheckout.setPaymentUpdating(false);
        }
      });
    },

    // ---------------------------------------------------------------------------
    // updateCartBadge — sync header cart icon bubble count
    // ---------------------------------------------------------------------------

    updateCartBadge: function (count) {
      if (count === undefined) { return; }
      var $badge = $('#mepr-cart-badge');
      if ($badge.length) {
        $badge.text(count).toggle(count > 0);
      }
      var $link = $('#mepr-cart-icon-link');
      if (!$link.length) { return; }
      var n = parseInt(count, 10);
      if (isNaN(n) || n < 0) { n = 0; }
      var emptyTpl = $link.attr('data-label-empty') || 'Shopping cart';
      var oneTpl   = $link.attr('data-label-one') || 'Shopping cart, %d item';
      var manyTpl  = $link.attr('data-label-many') || 'Shopping cart, %d items';
      var label    = n === 0 ? emptyTpl : (n === 1 ? oneTpl : manyTpl).replace('%d', n);
      $link.attr('aria-label', label);
    },

    /**
     * Replace the Order Summary sidebar with server-rendered HTML (sidebar.php).
     * Preserves mobile expand state. Add-ons should listen for mepr:sidebarReplaced.
     */
    replaceSidebarHtml: function (html) {
      if (!html) { return false; }
      var $current = $('#mepr-checkout-sidebar');
      if (!$current.length) { return false; }

      var wasExpanded = $current.find('.mepr-checkout-sidebar__toggle').attr('aria-expanded') === 'true';
      var trimmed = String(html).trim();
      // Prefer a wrapper so leading text nodes / whitespace can't break the root match.
      var $wrap = $('<div></div>').append($.parseHTML(trimmed, document, false));
      var $next = $wrap.children('#mepr-checkout-sidebar');
      if (!$next.length) {
        $next = $wrap.find('#mepr-checkout-sidebar').first();
      }
      if (!$next.length) { return false; }

      $current.replaceWith($next);
      var $sidebar = $('#mepr-checkout-sidebar');
      if (wasExpanded) {
        $sidebar.find('.mepr-checkout-sidebar__toggle').attr('aria-expanded', 'true');
        $sidebar.addClass('is-expanded');
      }
      $(document).trigger('mepr:sidebarReplaced', [$sidebar]);
      return true;
    },

    // updateTotalsDisplay — update sidebar totals rows
    // ---------------------------------------------------------------------------

    updateTotalsDisplay: function (totals) {
      if (!totals) { return; }
      var self = this;

      // Same as thank-you: net line/subtotal when inclusive tax has split, so
      // Subtotal + VAT = Total. Coupon dollars stay in the Discount row.
      var paintSubtotal = totals.subtotal;
      var paintDiscount = totals.discount_total;

      if (totals.line_items !== undefined) {
        $.each(totals.line_items, function (i, line) {
          var amount = (line.line_base !== undefined) ? line.line_base : line.line_total;
          $('#mepr-sidebar-line-total-' + line.product_id)
            .text(line.line_total_formatted || self.formatAmount(amount));
        });
      }

      if (paintSubtotal !== undefined) {
        $('.mepr-cart-subtotal').text(totals.subtotal_formatted || this.formatAmount(paintSubtotal));
      }

      if (paintDiscount !== undefined) {
        if (parseFloat(paintDiscount) > 0) {
          var $discountRow = $('.mepr-totals-row--discount');
          if (!$discountRow.length) {
            // Create the discount row if it doesn't exist yet — after Subtotal, before Tax.
            $discountRow = $(
              '<div class="mepr-totals-row mepr-totals-row--discount">' +
                '<span class="mepr-totals-row__label">' + (window.MeprCartCheckout.i18n ? window.MeprCartCheckout.i18n.discount : 'Discount') + '</span>' +
                '<span class="mepr-totals-row__value mepr-cart-discount"></span>' +
              '</div>'
            );
            var $subtotalRow = $('#mepr-sidebar-subtotal-row');
            var $taxSection  = $('#mepr-checkout-tax-section');
            if ($subtotalRow.length) {
              $subtotalRow.after($discountRow);
            } else if ($taxSection.length) {
              $taxSection.before($discountRow);
            } else {
              $('#mepr-checkout-totals').prepend($discountRow);
            }
          }
          $discountRow.show();
          $('.mepr-cart-discount').text('-' + (totals.discount_total_formatted || this.formatAmount(paintDiscount)));
        } else {
          $('.mepr-totals-row--discount').hide();
        }
      }

      // Tax section: tax rows only (Subtotal stays above Discount).
      if (totals.tax_items !== undefined) {
        this.updateTaxDisplay(totals.tax_items, paintSubtotal || 0, totals);
      } else if (totals.tax_total !== undefined) {
        if (parseFloat(totals.tax_total) > 0) {
          $('.mepr-cart-tax').text(totals.tax_total_formatted || this.formatAmount(totals.tax_total));
        } else {
          $('.mepr-cart-tax').html('<span class="mepr-tax-placeholder">Calculated at checkout</span>');
        }
      }

      if (totals.shipping_total !== undefined && parseFloat(totals.shipping_total) > 0) {
        $('.mepr-cart-shipping').text(totals.shipping_total_formatted || this.formatAmount(totals.shipping_total));
      }

      if (totals.grand_total !== undefined) {
        $('.mepr-cart-grand-total').text(totals.grand_total_formatted || this.formatAmount(totals.grand_total));
        // Update the Place Order button label. The deferred Element's amount is synced separately
        // via initPaymentStep (coupon/bump handlers); no PaymentIntent exists until Pay Now.
        this.updatePaymentAmount(totals.grand_total, totals.grand_total_formatted);
      }

      if (totals.bylines) {
        this.updateBylines(totals.bylines);
      }
    },

    // ---------------------------------------------------------------------------
    // onBumpToggle — order bump checked/unchecked on Payment step
    // ---------------------------------------------------------------------------

    onBumpToggle: function (e) {
      var self      = this;
      var $checkbox = $(e.target);
      var bumpId    = $checkbox.val();
      var isChecked = $checkbox.is(':checked');
      var $card     = $checkbox.closest('.mepr-order-bump-card');
      var bumpName  = $card.find('.mepr-order-bump-card__name').text().trim();
      var bumpPrice = $card.find('.mepr-order-bump-card__price').text().trim();

      // Add/remove bump as a regular line item in the sidebar items list.
      var $sidebarItems = $('#mepr-sidebar-items');

      if (isChecked) {
        var html = '<div class="mepr-sidebar-item mepr-sidebar-item--bump" data-product-id="' + self.escapeHtml(bumpId) + '">' +
          '<div class="mepr-sidebar-item__info">' +
            '<span class="mepr-sidebar-item__name">' + self.escapeHtml(bumpName) + '</span>' +
            '<div class="mepr-sidebar-item__qty-wrap"><span class="mepr-sidebar-qty-value">1</span></div>' +
          '</div>' +
          '<div class="mepr-sidebar-item__actions">' +
            '<span class="mepr-sidebar-item__total">' + self.escapeHtml(bumpPrice) + '</span>' +
          '</div>' +
          '</div>';
        $sidebarItems.append(html);
      } else {
        $sidebarItems.find('.mepr-sidebar-item--bump[data-product-id="' + bumpId + '"]').remove();
      }

      // Collect all selected bump IDs and recalculate.
      var bumpIds = [];
      $('.mepr-order-bump-card__checkbox:checked').each(function () {
        bumpIds.push($(this).val());
      });

      var $billingStep = $('[data-step="billing"]');

      // Bumps live on the payment step and change the total — lock Pay Now for the round-trip
      // (recalc XHR + Element amount re-sync) so a fast click can't confirm against a stale Element
      // amount (Stripe rejects an amount mismatch). initPaymentStep owns the unlock when it runs.
      var lockPay = self.shouldRefreshPaymentUi();
      if (lockPay) { self.setPaymentUpdating(true); }

      $.post(window.MeprCartCheckout.ajax_url, {
        action:          'mepr_cart_recalculate',
        nonce:           window.MeprCartCheckout.nonce,
        billing_country: $billingStep.find('[name="billing[country]"]').val() || '',
        billing_state:   $billingStep.find('[name="billing[state]"]').val() || '',
        billing_city:    $billingStep.find('[name="billing[city]"]').val() || '',
        billing_postcode:$billingStep.find('[name="billing[postcode]"]').val() || '',
        billing_street:  $billingStep.find('[name="billing[street]"]').val() || '',
        bump_ids:        bumpIds,
      })
      .done(function (response) {
        if (response.success && response.data) {
          self.updateTotalsDisplay(response.data);
          // Sync the deferred Element's amount to the new total (fast-path elements.update, no
          // re-mount) so the intent created at Pay Now matches; initPaymentStep owns the unlock.
          if (lockPay) {
            self.initPaymentStep();
            return;
          }
        }
        if (lockPay) { self.setPaymentUpdating(false); }
      })
      .fail(function () {
        if (lockPay) { self.setPaymentUpdating(false); }
      });
    },

    // ---------------------------------------------------------------------------
    // Coupon handlers
    // ---------------------------------------------------------------------------

    onCouponApply: function (e) {
      e.preventDefault();
      var self     = this;
      var $btn     = $(e.currentTarget);
      var $input   = $('#mepr-coupon-code');
      var code     = $input.val().trim();
      var $error   = $('.mepr-coupon-feedback');

      var i18n = (window.MeprCartCheckout && window.MeprCartCheckout.i18n) || {};
      if (!code) {
        $error.text(i18n.coupon_empty || 'Please enter a coupon code.').show();
        return;
      }

      $btn.prop('disabled', true).text(i18n.coupon_applying || 'Applying...');
      $error.hide().text('');
      // Lock the order button for the whole coupon operation (apply round-trip + payment re-init),
      // so it can't be clicked while the total/intent is changing.
      self.setPaymentUpdating(true);

      // Include billing/VAT so the server keeps tax (and reverse charge) on coupon apply.
      $.post(window.MeprCartCheckout.ajax_url, $.extend({
        action:      'mepr_cart_apply_coupon',
        nonce:       window.MeprCartCheckout.nonce,
        coupon_code: code,
      }, self.getTaxRequestFields()))
      .done(function (response) {
        if (response.success && response.data) {
          // Replace coupon area with applied tag — preserve aria-label from i18n.
          var $coupon = $('#mepr-checkout-coupon');
          var removeLabel = i18n.coupon_remove || 'Remove coupon';
          $coupon.html(
            '<div class="mepr-coupon-applied">' +
              '<span class="mepr-coupon-tag">' +
                '<span class="mepr-coupon-tag__code">' + self.escapeHtml(response.data.coupon_code) + '</span>' +
                '<button type="button" class="mepr-coupon-remove" aria-label="' + self.escapeHtml(removeLabel) + '">&times;</button>' +
              '</span>' +
            '</div>'
          );
          // Update totals.
          if (response.data.totals) {
            self.updateTotalsDisplay(response.data.totals);
          }
          // Update recurring billing-term bylines (coupon-aware) in the sidebar.
          self.updateBylines(response.data.bylines);
          // Re-init the payment UI only when it's visible (active wizard step, or the single-page
          // no-gateway swap), so the method (free / SetupIntent / card)
          // and PI amount re-sync with the new total. Off the payment step we
          // don't prepare (no premature order/PI) — the payment step prepares on entry.
          if (self.shouldRefreshPaymentUi()) {
            self.initPaymentStep();
          } else {
            self.setPaymentUpdating(false);
          }
        } else {
          var msg = (response.data && response.data.message) ? response.data.message : (i18n.coupon_invalid || 'Invalid coupon code.');
          $error.text(msg).show();
          self.setPaymentUpdating(false); // apply failed — nothing changed, unlock the order button.
        }
      })
      .fail(function () {
        $error.text(self.genericError()).show();
        self.setPaymentUpdating(false);
      })
      .always(function () {
        $btn.prop('disabled', false).text(i18n.coupon_apply || 'Apply');
      });
    },

    onCouponRemove: function (e) {
      e.preventDefault();
      var self = this;
      var i18n = (window.MeprCartCheckout && window.MeprCartCheckout.i18n) || {};

      // Lock the order button while the coupon is removed and the payment step re-syncs.
      self.setPaymentUpdating(true);

      // Include billing/VAT so the server restores tax after coupon remove.
      $.post(window.MeprCartCheckout.ajax_url, $.extend({
        action: 'mepr_cart_remove_coupon',
        nonce:  window.MeprCartCheckout.nonce,
      }, self.getTaxRequestFields()))
      .done(function (response) {
        if (response.success && response.data) {
          // Restore coupon toggle link and form — keep aria/i18n from localized bag.
          var $coupon = $('#mepr-checkout-coupon');
          var toggleTxt = i18n.coupon_toggle || 'Have a discount code?';
          var placeholder = i18n.coupon_placeholder || 'Enter code';
          var codeLabel = i18n.coupon_code_label || 'Coupon code';
          var applyTxt = i18n.coupon_apply || 'Apply';
          $coupon.html(
            '<a href="#" class="mepr-coupon-toggle" id="mepr-coupon-toggle" role="button">' + self.escapeHtml(toggleTxt) + '</a>' +
            '<div class="mepr-coupon-form" id="mepr-coupon-form" style="display:none;">' +
              '<div class="mepr-coupon-form__row">' +
                '<input type="text" id="mepr-coupon-code" class="mepr-coupon-code-input" placeholder="' + self.escapeHtml(placeholder) + '" aria-label="' + self.escapeHtml(codeLabel) + '" />' +
                '<button type="button" class="mepr-coupon-apply-btn mepr-btn mepr-btn--secondary">' + self.escapeHtml(applyTxt) + '</button>' +
              '</div>' +
              '<div class="mepr-coupon-error mepr-coupon-feedback" style="display:none;" role="alert"></div>' +
            '</div>'
          );
          // Update totals.
          if (response.data.totals) {
            self.updateTotalsDisplay(response.data.totals);
          }
          // Restore non-discounted billing-term bylines in the sidebar.
          self.updateBylines(response.data.bylines);
          // Re-init the payment UI only when it's visible: active wizard step, or the single-page
          // no-gateway swap (refresh method + PI amount).
          // Off the payment step we don't prepare — the payment step prepares on entry.
          if (self.shouldRefreshPaymentUi()) {
            self.initPaymentStep();
          } else {
            self.setPaymentUpdating(false);
          }
        } else {
          self.setPaymentUpdating(false); // removal failed — unlock the order button.
        }
      })
      .fail(function () {
        self.setPaymentUpdating(false);
      });
    },

    // Notify the buyer that an applied coupon was auto-removed (its product left the cart) with the
    // cart's warning toast — reuses the Figma toast-gift-error component
    // (.mepr-shop-card__atc-message--warning, amber, from mepr-ds-components.css).
    notifyCouponRemoved: function (code) {
      var i18n = (window.MeprCartCheckout && window.MeprCartCheckout.i18n) || {};
      var tpl  = i18n.coupon_auto_removed || 'Coupon "%s" was removed because it no longer applies to your cart.';
      var msg  = tpl.replace('%s', String(code));
      var dismissLabel = i18n.dismiss || 'Dismiss';
      var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      var icon = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">' +
        '<path d="M12 3.5L2.5 20h19L12 3.5z" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round" fill="none"/>' +
        '<path d="M12 10v4.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>' +
        '<circle cx="12" cy="17.5" r="1" fill="currentColor"/>' +
        '</svg>';

      $('.mepr-coupon-removed-toast').stop(true, true).remove();

      var $toast = $(
        '<div class="mepr-shop-card__atc-message mepr-shop-card__atc-message--warning mepr-coupon-removed-toast" role="alert">' +
          '<span class="mepr-shop-card__atc-message__icon"></span>' +
          '<span class="mepr-shop-card__atc-message__text"></span>' +
          '<button type="button" class="mepr-coupon-removed-toast__dismiss"></button>' +
        '</div>'
      );
      $toast.find('.mepr-shop-card__atc-message__icon').html(icon);
      $toast.find('.mepr-shop-card__atc-message__text').text(msg);
      $toast.find('.mepr-coupon-removed-toast__dismiss').attr('aria-label', dismissLabel).text('\u00d7');

      function dismiss() {
        $toast.stop(true, true).fadeOut(reducedMotion ? 0 : 200, function () { $(this).remove(); });
      }

      $toast.on('click', '.mepr-coupon-removed-toast__dismiss', function (e) {
        e.preventDefault();
        e.stopPropagation();
        dismiss();
      });

      $('body').append($toast);
      $toast.hide().fadeIn(reducedMotion ? 0 : 150);
      setTimeout(function () { $toast.fadeOut(reducedMotion ? 0 : 300, function () { $(this).remove(); }); }, 6000);
    },

    // Update each item's billing-term byline from a {product_id: terms} map.
    // An empty value clears the byline (the span stays in the DOM; CSS hides it when empty).
    updateBylines: function (bylines) {
      if (!bylines) { return; }
      $('#mepr-sidebar-items .mepr-sidebar-item').each(function () {
        var pid = $(this).data('productId');
        if (pid === undefined) { return; }
        var text = bylines[pid];
        if (text === undefined) {
          text = bylines[String(pid)];
        }
        if (text === undefined) { return; }
        $(this).find('.mepr-sidebar-item__billing-byline').text(text || '');
      });
    },

    // ---------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------

    // Last-resort fallback only. Every recalc response carries *_formatted strings built by
    // MeprAppHelper::format_currency(), which is the single place that knows the symbol,
    // its placement, the locale separators and zero-decimal rounding. Reproducing those
    // rules here is what made a repaint disagree with the server-rendered figure.
    formatAmount: function (amount) {
      var cfg      = window.MeprCartCheckout || {};
      var value    = parseFloat(amount);
      var decimals = cfg.is_zero_decimal ? 0 : 2;

      if (!isFinite(value)) {
        value = 0;
      }

      var digits;
      try {
        // Intl groups the digits; the separators PHP holds are HTML-encoded and cannot be
        // shipped to JS as-is. The symbol itself never comes from Intl.
        digits = new Intl.NumberFormat(undefined, {
          minimumFractionDigits: decimals,
          maximumFractionDigits: decimals
        }).format(Math.abs(value));
      } catch (e) {
        digits = Math.abs(value).toFixed(decimals);
      }

      var symbol = cfg.currency_symbol || '';
      var rstr   = cfg.symbol_after ? digits + symbol : symbol + digits;

      return value < 0 ? '(' + rstr + ')' : rstr;
    },

    // Match MeprUtils::format_tax_percent_for_display(): up to 3 decimals, drop trailing zeros.
    formatTaxPercent: function (percent) {
      var p = parseFloat(percent);
      if (!isFinite(p)) {
        return '0';
      }
      var formatted = (Math.round(p * 1000) / 1000).toFixed(3).replace(/\.?0+$/, '');
      return formatted === '' ? '0' : formatted;
    },

    escapeHtml: function (str) {
      return $('<div>').text(str).html();
    },

    // The localized generic error, or its English text when the config has none.
    genericError: function () {
      return (window.MeprCartCheckout.i18n && window.MeprCartCheckout.i18n.generic_error) || 'An error occurred. Please try again.';
    },

  }; // end CartCheckout

  // ---------------------------------------------------------------------------
  // Expose display helpers on the localized config object so add-ons can update
  // the sidebar without duplicating rendering logic.
  if (window.MeprCartCheckout) {
    window.MeprCartCheckout.updateTotalsDisplay = function (totals) { CartCheckout.updateTotalsDisplay(totals); };
    window.MeprCartCheckout.updateTaxDisplay    = function (items, sub, totals) { CartCheckout.updateTaxDisplay(items, sub, totals); };
    window.MeprCartCheckout.updateCartBadge     = function (count) { CartCheckout.updateCartBadge(count); };
    window.MeprCartCheckout.updateBylines       = function (bylines) { CartCheckout.updateBylines(bylines); };
    window.MeprCartCheckout.replaceSidebarHtml  = function (html) { return CartCheckout.replaceSidebarHtml(html); };
    window.MeprCartCheckout.getTaxRequestFields = function () { return CartCheckout.getTaxRequestFields(); };
    window.MeprCartCheckout.beginTaxPaint       = function () { return CartCheckout.beginTaxPaint(); };
    window.MeprCartCheckout.isCurrentTaxPaint   = function (token) { return CartCheckout.isCurrentTaxPaint(token); };
  }

  /*
   * Stale nonce recovery.
   *
   * A page that was cached or left open past the nonce lifetime sends a nonce the
   * server rejects with a 403 carrying the invalid_nonce code. For mepr_cart_* requests
   * and the tax calculation the nonce is refreshed and the request is replayed once with
   * it. The replay's outcome, including a second failure, is what the original callers
   * receive.
   */

  var REFRESH_ACTION = 'mepr_cart_checkout_refresh_nonce';
  var TAX_ACTION = 'mepr_calculate_cart_tax';

  function isSecurityCheckFailure(xhr) {
    var body;

    if (xhr.status !== 403) { return false; }

    try {
      body = JSON.parse(xhr.responseText);
    } catch (e) {
      return false;
    }

    return !!(body && body.success === false && body.data && body.data.code === 'invalid_nonce');
  }

  $.ajaxPrefilter(function (options, originalOptions, jqXHR) {
    var params;
    var action;
    var deferred;
    var isMultipart = typeof FormData !== 'undefined' && options.data instanceof FormData;

    if (options.meprNonceReplay || (typeof options.data !== 'string' && !isMultipart) || !window.MeprCartCheckout) { return; }

    // A multipart body is replayed as is (file kept) with only the nonce swapped.
    params = isMultipart ? options.data : new URLSearchParams(options.data);
    action = params.get('action') || '';

    if ((action.indexOf('mepr_cart_') !== 0 && action !== TAX_ACTION) || action === REFRESH_ACTION || !params.has('nonce')) { return; }

    deferred = $.Deferred();
    jqXHR.done(deferred.resolve);
    jqXHR.fail(function () {
      var failureArgs = arguments;

      if (!isSecurityCheckFailure(jqXHR)) {
        deferred.rejectWith(this, failureArgs);
        return;
      }

      $.post(window.MeprCartCheckout.ajax_url, { action: REFRESH_ACTION }, null, 'json')
        .done(function (response) {
          var nonce = response && response.success && response.data ? response.data.nonce : '';

          if (!nonce) {
            deferred.rejectWith(jqXHR, failureArgs);
            return;
          }

          window.MeprCartCheckout.nonce = nonce;
          params.set('nonce', nonce);

          $.ajax($.extend({}, originalOptions, {
            url:             originalOptions.url || options.url,
            data:            isMultipart ? params : params.toString(),
            meprNonceReplay: true,
            success:         null,
            error:           null,
            complete:        null,
          })).done(deferred.resolve).fail(deferred.reject);
        })
        .fail(function () {
          deferred.rejectWith(jqXHR, failureArgs);
        });
    });

    deferred.promise(jqXHR);
  });

  // Boot on document ready
  // ---------------------------------------------------------------------------

  $(function () {
    if ($('#mepr-cart-checkout-form').length) {
      CartCheckout.init();
    }
  });

})(jQuery);
