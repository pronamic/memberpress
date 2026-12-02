(function($) {
  $(document).ready(function() {
    // Keep the checkout nonces current after the server signs a new user in.
    const applyNonceHeaders = function(getHeader) {
      const nonce = getHeader('X-Mepr-Checkout-Nonce');
      const couponNonce = getHeader('X-Mepr-Coupon-Nonce');

      if(nonce) {
        $('input[name="mepr_checkout_nonce"]').val(nonce);
      }

      if(couponNonce) {
        MeprSignup.coupon_nonce = couponNonce;
      }
    };

    $(document).ajaxComplete(function(event, xhr) {
      applyNonceHeaders(function(name) { return xhr.getResponseHeader(name); });
    });

    // Gateways that submit with fetch() pass the response headers here.
    $(document).on('meprNonceHeaders', function(event, headers) {
      applyNonceHeaders(function(name) { return headers.get(name); });
    });

    // Handle form labels
    const $placeholderInputs = $('.mp-form-row .mepr-form-input');

    $.each($placeholderInputs, function(index, input) {
      const $label = $(this).siblings('.mp-form-label').find('label');

      if($(this).val() !== '' || $(this).is('select')) {
        $label.addClass('active');
      } else {
        $label.removeClass('active');
      }

      $(input).on('keyup', function(event) {
        if($(this).val() !== '') {
          $label.addClass('active');
        } else {
          $label.removeClass('active');
        }
      });
    });

    $('body').on('click', '.mepr-signup-form .have-coupon-link', function(e) {
      e.preventDefault();
      $(this).hide();
      $('div.mepr_coupon_'+$(this).data("prdid")).show();
    });

    $('body').on('keydown', '.mepr-signup-form .mepr-coupon-code', function(e) {
      if(e.which === 13) {
        e.preventDefault();
        $(this).trigger('blur');
      }
    });

    // Store the default price string
    $('.mepr_price_cell').each(function () {
      $(this).data('default-price-string', $(this).text());
    });

    // All checkout-state bookkeeping is stored per form (as form data), so
    // multiple signup forms on the same page update and settle independently.
    // Key flags: `meprCheckoutStateUpdating` blocks submission until the state is
    // reconciled, `meprUpdateCheckoutStatePending` marks that a newer update is
    // scheduled but has not run yet, and `meprUpdatingCheckoutState` guards a
    // single in-flight request.
    const updateCheckoutState = function ($form) {
      clearTimeout($form.data('meprUpdateCheckoutStateTimeout'));

      // Block form submission until the checkout state is reconciled, and record
      // that a newer update is scheduled so an earlier request's completion does
      // not settle (and release a queued submit) before this update has run.
      $form.data('meprCheckoutStateUpdating', true);
      $form.data('meprUpdateCheckoutStatePending', true);

      $form.data('meprUpdateCheckoutStateTimeout', setTimeout(function () {
        debouncedUpdateCheckoutState($form);
      }, 50));
    };

    const settleCheckoutStateUpdate = function ($form) {
      // The completed request has finished its retry lifecycle, so clear the
      // retry flag even when a newer update is still pending: the next scheduled
      // update gets its own retry budget.
      $form.removeData('meprUpdateCheckoutStateRetried');

      // A newer update is still scheduled; keep the submission blocked until it runs
      // so the form settles against the latest checkout state, not an earlier one.
      if ($form.data('meprUpdateCheckoutStatePending')) {
        return;
      }

      $form.removeData('meprCheckoutStateUpdating');

      if ($form.data('meprSubmitWhenUpdated')) {
        $form.removeData('meprSubmitWhenUpdated');

        // A disabled button would swallow the triggered click.
        $form.find('.mepr-submit').prop('disabled', false).trigger('click');
      }
    };

    const getRequestData = function ($form) {
      let payment_methods = [];

      $form.find('input[name="mepr_payment_method"]').each(function () {
        payment_methods.push($(this).val());
      });

      const data = {
        action: 'mepr_get_checkout_state',
        mepr_product_id: $form.find('input[name="mepr_product_id"]').val(),
        'mepr-address-one': $form.find('input[name="mepr-address-one"]').val(),
        'mepr-address-two': $form.find('input[name="mepr-address-two"]').val(),
        'mepr-address-city': $form.find('input[name="mepr-address-city"]').val(),
        'mepr-address-state': $form.find('select[name="mepr-address-state"]').is(':visible') ? $form.find('select[name="mepr-address-state"]').val() : $form.find('input[name="mepr-address-state"]').val(),
        'mepr-address-country': $form.find('select[name="mepr-address-country"]').val(),
        'mepr-address-zip': $form.find('input[name="mepr-address-zip"]').val(),
        mepr_vat_number: $form.find('input[name="mepr_vat_number"]').val(),
        mepr_vat_customer_type: $form.find('input[name="mepr_vat_customer_type"]:checked').val(),
        mepr_coupon_code: $form.find('input[name="mepr_coupon_code"]').val(),
        mepr_coupon_nonce: MeprSignup.coupon_nonce,
        mepr_is_product_page: (typeof MeprProTemplateSignup !== 'undefined' && MeprProTemplateSignup.is_product_page) || MeprSignup.is_product_page,
        mpca_corporate_account_id: $form.find('input[name="mpca_corporate_account_id"]').val(),
        mpgft_gift_checkbox: $form.find('input[name="mpgft-signup-gift-checkbox"]').is(':checked'),
        mepr_payment_methods: payment_methods
      };

      if (!data.mpgft_gift_checkbox) {
        let order_bumps = [];

        $form.find('input[name="mepr_order_bumps[]"]:checked').each(function () {
          order_bumps.push($(this).val());
        });

        data.mepr_order_bumps = order_bumps;
      }

      $form.trigger('meprCheckoutStateRequestData', [data]);

      return data;
    };

    const debouncedUpdateCheckoutState = function ($form) {
      // The scheduled update is now running, so it is no longer pending.
      $form.removeData('meprUpdateCheckoutStatePending');

      // A request is already in flight. Defer via the "Again" flag; when that
      // request completes it re-runs updateCheckoutState, which re-asserts the
      // pending marker, so the submit lock is never dropped in the meantime.
      if ($form.data('meprUpdatingCheckoutState')) {
        $form.data('meprUpdateCheckoutStateAgain', true);
        return;
      }

      const data = getRequestData($form);

      if (JSON.stringify(data) === JSON.stringify($form.data('meprLastRequestData'))) {
        settleCheckoutStateUpdate($form);
        return;
      }

      $form.data('meprUpdatingCheckoutState', true);
      $form.data('meprLastRequestData', data);

      if (MeprSignup.spc_enabled === '1' && MeprSignup.spc_invoice === '1') {
        $form.find('.mepr-invoice-loader').fadeIn();
      }

      const onComplete = function () {
        if (MeprSignup.spc_enabled === '1' && MeprSignup.spc_invoice === '1') {
          $form.find('.mepr-invoice-loader').stop().hide();
        }

        $form.removeData('meprUpdatingCheckoutState');
      };

      $.ajax({
        type: 'POST',
        url: MeprI18n.ajaxurl,
        dataType: 'json',
        data: data
      })
      .done(function (response) {
        if (response && typeof response.success === 'boolean' && response.success) {
          $form.trigger('meprPriceStringUpdated', [response.data]);
          $form.find('div.mepr_price_cell').html(response.data.price_string);

          if (response.data.payment_required) {
            $form.find('.mepr-payment-methods-wrapper').show();
            $form.find('input[name="mepr_payment_methods_hidden"]').remove();
          } else {
            $form.find('.mepr-payment-methods-wrapper').hide();
            $form.append('<input type="hidden" name="mepr_payment_methods_hidden" value="1">');

            // Clear validation errors on fields now hidden
            $form.find('.mepr-payment-methods-wrapper .mepr-form-input').each(function () {
              meprValidateInput(this);
            });
          }

          $form.trigger('meprAfterPriceStringUpdated', [response.data]);

          if (MeprSignup.spc_enabled === '1' && MeprSignup.spc_invoice === '1') {
            $form.find('.mepr-transaction-invoice-wrapper > div').replaceWith(response.data.invoice_html);
            $form.find(".mepr-transaction-invoice-wrapper .mp_invoice").css({ opacity: 1 });
          }

          $form.trigger('meprAfterCheckoutStateUpdated', [response.data]);

          onComplete();

          if ($form.data('meprUpdateCheckoutStateAgain')) {
            $form.removeData('meprUpdateCheckoutStateAgain');
            updateCheckoutState($form);
          } else {
            settleCheckoutStateUpdate($form);
          }
        } else {
          onComplete();
          settleCheckoutStateUpdate($form);
        }
      })
      .fail(function () {
        onComplete();

        // Retry a failed update once before releasing any queued submission, so
        // a transient error does not let the submit proceed unreconciled.
        if (!$form.data('meprUpdateCheckoutStateRetried')) {
          $form.data('meprUpdateCheckoutStateRetried', true);
          $form.removeData('meprLastRequestData');
          updateCheckoutState($form);
          return;
        }

        settleCheckoutStateUpdate($form);
      });
    };

    $('.mepr-signup-form').on('meprUpdateCheckoutState', function (e, force) {
      // A forced update bypasses the identical-request check, for when the
      // checkout state changed server-side without any form fields changing.
      if (force) {
        $(this).removeData('meprLastRequestData');
      }

      updateCheckoutState($(this));
    });

    $('.mepr-signup-form').each(function () {
      var $form = $(this);

      if($form.find('input[name="mpgft-signup-gift-checkbox"]').is(':checked')) {
        updateCheckoutState($form);
      }

      // Trigger checkout update if coupon code exists on page load (e.g., URL parameter), otherwise the invoice is cut out
      if($form.find('input[name="mepr_coupon_code"]').val()) {
        updateCheckoutState($form);
      }

    });

    var meprValidateInput = function (obj, submitting) {
      $(obj).removeClass('invalid');

      var form = $(obj).closest('.mepr-signup-form');

      if ($(obj).attr('required') !== undefined) {
        var notBlank = mpValidateFieldNotBlank($(obj));

        // Special handling for state field - not required for countries without states
        if ($(obj).attr('name') === 'mepr-address-state') {
          var selectedCountry = form.find('select[name="mepr-address-country"]').val();

          if (selectedCountry && MeprI18n.countries_without_states &&
              MeprI18n.countries_without_states.indexOf(selectedCountry) !== -1) {
            // This country doesn't require states, so validation always passes
            mpToggleFieldValidation($(obj), true);
            return;
          }
        }

        mpToggleFieldValidation($(obj), notBlank);
      }

      // Validate actual email only if it's not empty otherwise let the required/un-required logic hold
      if ($(obj).attr('type')==='email' && $(obj).val().length > 0) {
        var validEmail = mpValidateEmail($(obj).val());
        mpToggleFieldValidation($(obj), validEmail);
      }

      // Validate the URL by using the browser validation functions
      if ($(obj).attr('type')==='url' && $(obj).val().length > 0) {
        var validURL = mpValidateUrl($(obj).val());
        mpToggleFieldValidation($(obj), validURL);
      }

      if ($(obj).hasClass('mepr-password-confirm')) {
        var confirmMatch = $(obj).val() === form.find('.mepr-password').val();
        mpToggleFieldValidation($(obj), confirmMatch);
      }

      if($(obj).hasClass('mepr-coupon-code') && !submitting) {
        var price_string = form.find('div.mepr_price_cell');

        if($(obj).val().match(/(\s|\S)/)) {
          $(obj).prev('.mp-form-label').find('.mepr-coupon-loader').fadeIn();
          $(obj).data('validating', true);

          var data = {
            action: 'mepr_validate_coupon',
            code: $(obj).val(),
            prd_id: $(obj).data("prdid"),
            user_email: form.find("input[name='user_email']").val(),
            coupon_nonce: MeprSignup.coupon_nonce
          };

          $.post(MeprI18n.ajaxurl, data, function(res) {
            $(obj).prev('.mp-form-label').find('.mepr-coupon-loader').hide();
            res = res.trim();
            mpToggleFieldValidation($(obj), (res.toString() == 'true'));

            if(res.toString() == 'true') {
              form.one('meprAfterPriceStringUpdated', function () {
                $(obj).removeData('validating');

                if($(obj).data('submit-when-valid')) {
                  $(obj).removeData('submit-when-valid');
                  form.find('.mepr-submit').trigger('click');
                }
              });

              // Let's update price string and invoice
              updateCheckoutState(form);
            }
            else {
              form.find('.mepr-payment-methods-wrapper:hidden').show();
              form.find('input[name="mepr_payment_methods_hidden"]').remove();
              price_string.text(price_string.data('default-price-string'));

              $(obj).removeData('validating');
              $(obj).removeData('submit-when-valid');

              // Invalid Coupon - update SPC Invoice
              updateCheckoutState(form);
            }
          })
          .fail(function () {
            // Also reached when the coupons feature is stripped and the
            // mepr_validate_coupon endpoint no longer exists.
            $(obj).prev('.mp-form-label').find('.mepr-coupon-loader').hide();
            mpToggleFieldValidation($(obj), false);
            $(obj).removeData('validating');
            $(obj).removeData('submit-when-valid');
          });
        }
        else if($(obj).val().trim() === '') {
          if (form.find('.mepr-payment-methods-wrapper').is(':hidden')) {
            // Looks like we need to restore the payment methods
            form.find('.mepr-payment-methods-wrapper').show();
            form.find('input[name="mepr_payment_methods_hidden"]').remove();
          }

          price_string.text(price_string.data('default-price-string'));
          // Enpty Coupon - update SPC Invoice
          updateCheckoutState(form);
        }
      }

      $(obj).trigger('mepr-validate-input');
    };

    window.meprValidateInput = meprValidateInput;

    $('body').on('focus', '.mepr-form .mepr-form-input', function (e) {
      // Password inputs sit inside a show/hide wrapper, so their label is before the wrapper.
      if ($(this).hasClass('mepr-password') || $(this).hasClass('mepr-password-confirm')) {
        $(this).parent().prev('.mp-form-label').find('.cc-error').hide();
      } else {
        $(this).prev('.mp-form-label').find('.cc-error').hide();
      }
      $(this).removeClass('invalid');
    });

    $('body').on('blur', '.mepr-form .mepr-form-input', function (e) {
      //Don't validate date fields here, wait til the push the submit button
      if(!$(this).hasClass('mepr-date-picker')) {
        meprValidateInput(this);
      }
    });

    // Specific to validating with the datepicker ui text field
    $('body').on('mepr-date-picker-closed', '.mepr-form .mepr-form-input.mepr-date-picker', function (e, date, inst) {
      meprValidateInput(this);
    });

    $('body').on('click', '.mepr-signup-form .mepr-submit', function (e) {
      // We want to control if/when the form is submitted
      e.preventDefault();

      var form = $(this).closest('.mepr-signup-form');
      var coupon = form.find('.mepr-coupon-code');

      if(coupon.data('validating')) {
        coupon.data('submit-when-valid', true);
        return;
      }

      // Wait for an in-flight checkout state update, so the payment fields are
      // reconciled with the final order before the form is submitted.
      if(form.data('meprCheckoutStateUpdating')) {
        form.data('meprSubmitWhenUpdated', true);
        return;
      }

      $.each(form.find('.mepr-form-input:visible'), function(i,obj) {
        meprValidateInput(obj, true);
      });

      if (0 < form.find('.invalid:visible').length) {
        form.find('.validation').addClass('failed');
      }
      else {
        var submittedTelInputs = document.querySelectorAll(".mepr-tel-input");
        for (var i = 0; i < submittedTelInputs.length; i++) {
          submittedTelInputs[i].value = typeof meprGetTelephoneNumber === 'function'
            ? meprGetTelephoneNumber(submittedTelInputs[i])
            : submittedTelInputs[i].value;
        }
        form.find('.validation').addClass('passed');
        this.disabled = true;
        form.find('.mepr-loading-gif').show();
        $(this).trigger('mepr-register-submit');
        form.trigger('submit');
      }
    });

    // A debounced window resize function, to fix a Square card input sizing issue.
    const windowResize = (() => {
      let timeoutId;
      return () => {
        clearTimeout(timeoutId);
        timeoutId = setTimeout(() => {
          window.dispatchEvent(new Event('resize'));
        }, 10);
      };
    })();

    $('body').on('click', '.mepr-signup-form div[class^=mepr-payment-method] input.mepr-form-radio', function () {
      var form = $(this).closest('.mepr-signup-form');

      // Reset the transaction ID to prevent any issues after switching payment methods.
      form.find('input[name="mepr_transaction_id"]').val('');

      // Fire event for gateways to react to payment method change.
      form.trigger('meprPaymentMethodChanged', [$(this).val()]);

      var pmid = '.mp-pm-desc-' + $(this).val();
      var pmid_exists = (form.find(pmid).length > 0);

      form.find('.mepr-payment-method-desc-text').addClass('mepr-close');

      if(pmid_exists) {
        form.find(pmid).removeClass('mepr-close');
      }

      //If nothing has the mepr-close class, we still need to show this one's description
      var mepr_close_exists = (form.find('.mepr-payment-method-desc-text.mepr-close').length > 0);

      if(mepr_close_exists) {
        form.find('.mepr-payment-method-desc-text.mepr-close').slideUp({
          duration: 200,
          complete: function() {
            // Clear validation errors on fields now hidden
            form.find('.mepr-payment-methods-wrapper .mepr-form-input').each(function () {
              $('.mepr-form-input.invalid').removeClass('.invalid');
              $('.cc-error').hide();
              $('.mepr-form-has-errors').hide();
            });

            if(pmid_exists) {
              form.find(pmid).slideDown(200, windowResize);
            }
          }
        });
      } else {
        // Clear validation errors on fields now hidden
        form.find('.mepr-payment-methods-wrapper .mepr-form-input').each(function () {
          $('.mepr-form-input.invalid').removeClass('.invalid');
          $('.cc-error').hide();
          $('.mepr-form-has-errors').hide();
        });

        if(pmid_exists) {
          form.find(pmid).slideDown(200, windowResize);
        }
      }
    });

    // Update price string & invoice when certain inputs change value
    $("body").on("change mepr-geolocated",
      ".mepr-form .mepr-form-input, .mepr-form .mepr-form-radios-input, .mepr-form .mepr-select-field",
      function () {
        if($(this).attr('name') == 'mepr-address-zip' ||
          $(this).attr('name') == 'mepr-address-city' ||
          $(this).attr('name') == 'mepr-address-country' ||
          $(this).attr('name') == 'mepr-address-one' ||
          $(this).attr('name') == 'mepr-address-state' ||
          $(this).attr('name') == 'mepr_vat_customer_type' ||
          $(this).attr('name') == 'mepr_vat_number' ||
          $(this).attr('name') == 'mpgft-signup-gift-checkbox'
        ) {
          updateCheckoutState($(this).closest(".mepr-signup-form"));
        }
      }
    );

    $(".mepr-replace-file").each(function(){
      $(this).closest('div').find('.mepr-file-uploader').hide();
    });
    $('body').on('click', '.mepr-replace-file', function (e) {
      $(this).closest('div').find('.mepr-file-uploader').toggle();
    });

    // Set the visibility of payment methods based on order bumps
    var handleOrderBumpToggle = function () {
      var $input = $(this),
          $order_bump = $input.closest('.mepr-order-bump'),
          $order_bumps = $order_bump.closest('.mepr-order-bumps'),
          $form = $order_bumps.closest('.mepr-signup-form'),
          has_order_bump = false,
          has_sub = false,
          $to_hide = $(),
          $to_show = $(),
          $compatible_pm,
          $incompatible_pm;

      $order_bumps.find('input[name="mepr_order_bumps[]"]:checked').each(function () {
        has_order_bump = true;

        if($(this).closest('.mepr-order-bump').hasClass('mepr-sub')) {
          has_sub = true;
        }
      });

      if ( $(this).hasClass('mepr_order_bumps_init') ) {
        return;
      }

      var is_ob_required = $order_bump.hasClass('mepr-order-bump-required');

      if (is_ob_required) {
        $(this).addClass('mepr_order_bumps_init');
      }

      $form.find('.mepr-order-bumps-notice').removeClass('mepr_error').addClass('mepr-hidden');
      $form.removeClass('mepr-order-bumps-required-error');

      var $payment_method_inputs = $form.find('div[class^=mepr-payment-method] input.mepr-form-radio, input[type="hidden"][name="mepr_payment_method"]');

      $payment_method_inputs.each(function () {
        var $pm = $(this);

        if(has_order_bump) {
          if($pm.hasClass('mepr-can-order-bumps')) {
            if(has_sub) {
              if($pm.hasClass('mepr-can-multiple-subscriptions')) {
                $to_show = $to_show.add($pm);

                if(!$compatible_pm) {
                  $compatible_pm = $pm;
                }
              } else {
                $to_hide = $to_hide.add($pm);

                if($pm.prop('checked')) {
                  $incompatible_pm = $pm;
                }
              }
            } else {
              $to_show = $to_show.add($pm);

              if(!$compatible_pm) {
                $compatible_pm = $pm;
              }
            }
          } else {
            $to_hide = $to_hide.add($pm);

            if($pm.prop('checked')) {
              $incompatible_pm = $pm;
            }
          }
        } else {
          $to_show = $to_show.add($pm);
        }
      });

      if($incompatible_pm && is_ob_required) {
        $to_hide = $to_hide.add($incompatible_pm);
        $to_hide.closest('.mepr_payment_method, .mepr-payment-option-label').hide()
      }

      if(!$to_show.length) {
        if( is_ob_required ) {
          // A real problem only when payment methods exist but none are compatible with the
          // required bump. When none are rendered the checkout collects no payment (e.g. a
          // coupon zeroed the total), so a required bump needs no gateway and submit proceeds.
          if( $payment_method_inputs.length ) {
            $form.find('.mepr-order-bumps-notice').text(MeprSignup.no_compatible_pms_ob_required).addClass('mepr_error').removeClass('mepr-hidden');
            $form.addClass('mepr-order-bumps-required-error');
          }
        } else {
          alert(MeprSignup.no_compatible_pms);
          return false;
        }
      }

      if($incompatible_pm) {
        if($compatible_pm) {
          var compatible_pm_label = $compatible_pm.data('payment-method-type'),
              prompt = MeprSignup.switch_pm_prompt.replace('%s', compatible_pm_label);

          if($.meprDialog) {
            var $switch_button = $('<div class="mepr-btn">').text(MeprSignup.switch_pm.replace('%s', compatible_pm_label)).on('click', function () {
              $compatible_pm.trigger('click');
              $input.trigger('click');
              $.meprDialog.close();
            });

            var $cancel_button = $('<div class="mepr-btn mepr-btn-secondary">').text(MeprSignup.cancel).on('click', function () {
              $.meprDialog.close();
            });

            var $popup_content = $('<div class="mepr-switch-pm-popup">').append(
              $('<img class="mepr-switch-pm-popup-icon">').attr('src', MeprSignup.warning_icon_url),
              $('<p>').text(prompt),
              $('<div class="mepr-switch-pm-popup-buttons">').append($switch_button, $cancel_button)
            );

            if( ! is_ob_required ) {
              $.meprDialog.open({
                mainClass: 'mepr-switch-pm-dialog',
                items: {
                  src: $popup_content,
                  type: 'inline'
                }
              });
            } else {
              $compatible_pm.trigger('click');
              $input.trigger('click');
            }

          } else if(confirm(prompt)) {
            $compatible_pm.trigger('click');
            $input.trigger('click');
            return;
          }
        } else {
          if( is_ob_required ) {
            $form.find('.mepr-order-bumps-notice').text(MeprSignup.no_compatible_pms_ob_required).addClass('mepr_error').removeClass('mepr-hidden');
            $form.addClass('mepr-order-bumps-required-error');
          } else {
            alert(MeprSignup.no_compatible_pms);
          }
        }

        return false;
      }

      $to_hide.closest('.mepr_payment_method, .mepr-payment-option-label').hide();
      $to_show.closest('.mepr_payment_method, .mepr-payment-option-label').show();

      $order_bump.toggleClass('mepr-order-bump-selected', this.checked);
    };

    $('body').on('click', '.mepr-signup-form input[name="mepr_order_bumps[]"]', handleOrderBumpToggle);

    if( $('.mepr-order-bump-required').length ) {

      $('input[name="mepr_order_bumps[]"]:checked').each(function () {
        handleOrderBumpToggle.call(this);
      });

      if( $('.mepr-signup-form.mepr-order-bumps-required-error').length ) {
        $('.mepr-signup-form').find('.mepr-submit').hide();
        $('.mepr-signup-form').find('.mepr-submit').attr('disabled','disabled');
      } else {
        $('.mepr-signup-form').find('.mepr-submit').show();
        $('.mepr-signup-form').find('.mepr-submit').removeAttr('disabled');
      }

      updateCheckoutState($('.mepr-signup-form'));
    }

    // Hide subscription order bumps if no payment method supports multiple subscriptions
    $('.mepr-signup-form').each(function () {
      var $form = $(this),
          $order_bumps = $form.find('.mepr-order-bumps'),
          pm_supports_multiple_subs = false;

      if(!$order_bumps.length) {
        return;
      }

      $form.find('div[class^=mepr-payment-method] input.mepr-form-radio, input[type="hidden"][name="mepr_payment_method"]').each(function (index) {
        var $pm = $(this);

        if($pm.hasClass('mepr-can-multiple-subscriptions') && pm_supports_multiple_subs === false) {
          pm_supports_multiple_subs = index;
        }
      });

      if(pm_supports_multiple_subs === false) {
        $order_bumps.find('.mepr-order-bump.mepr-sub').hide();

        if(!$order_bumps.find('.mepr-order-bump:visible').length) {
          $order_bumps.hide();
        }
      } else if(pm_supports_multiple_subs > 0) {
        var $new_first_pm = $form.find('div[class^=mepr-payment-method] input.mepr-form-radio').eq(pm_supports_multiple_subs);

        $new_first_pm
          .closest('.mepr_payment_method, .mepr-payment-option-label')
          .insertBefore(
            $form.find('div[class^=mepr-payment-method] input.mepr-form-radio')
              .eq(0)
              .closest('.mepr_payment_method, .mepr-payment-option-label')
          );

        $new_first_pm.trigger('click');
      }

      // If gift checkbox is checked, hide and disable order bumps
      if($form.find('input[name="mpgft-signup-gift-checkbox"]').is(':checked')) {
        $order_bumps.hide().find('input[name="mepr_order_bumps[]"]').prop('checked', false);
      }
    });

    $("body").on("change",
      '.mepr-form input[name="mepr_order_bumps[]"]',
      function (e) {
        let form = $(this).closest(".mepr-signup-form");
        if( $('input[type="hidden"][name="mepr_process_signup_form"]').length ) {
          if( $('input[type="hidden"][name="mepr_process_signup_form"]').val() == 'Y' ) {
            return;
          }
        }
        updateCheckoutState(form);
      }
    );

    $("body").on('change', '.mepr-signup-form input[name="mpgft-signup-gift-checkbox"]', function () {
      let $is_gift = $(this),
          $form = $is_gift.closest('.mepr-signup-form');

      if ($is_gift.is(':checked')) {
        $form.find('.mepr-order-bumps').hide().find('input[name="mepr_order_bumps[]"]:checked').prop('checked', false).each(function () {
          handleOrderBumpToggle.call(this);
        });
      } else {
        $form.find('.mepr-order-bumps').show();
      }
    });
  });
})(jQuery);
