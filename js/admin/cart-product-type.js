(function($) {
  $(document).ready(function() {

    var $typeSelect = $('[name="_mepr_product_type"]');

    // Product-type constants from PHP (MeprProduct::TYPE_*) — avoids hard-coded type strings.
    var TYPES = window.MeprProductTypes || { membership: 'membership', digital: 'digital', physical: 'physical' };

    /**
     * Show or hide fields based on the selected product type.
     * Elements with data-show-for-types="digital,physical" are shown
     * only when the current type appears in that comma-separated list.
     *
     * isTypeChange is true only when the admin changes the type dropdown —
     * initial page load must reflect stored data, never rewrite it.
     */
    function updateFieldVisibility(isTypeChange) {
      var selectedType = $typeSelect.val();

      // Show/hide rows that have data-show-for-types attribute.
      $('[data-show-for-types]').each(function() {
        var allowedTypes = $(this).data('show-for-types').split(',');
        if (allowedTypes.indexOf(selectedType) !== -1) {
          $(this).show();
        } else {
          $(this).hide();
        }
      });

      // Show/hide legacy membership-only sidebar fields.
      // These rows contain inputs for membership billing terms.
      var $membershipOnlyFields = $(
        '[name="_mepr_product_period"],' +
        '[name="_mepr_product_trial"],' +
        '[name="_mepr_product_limit_cycles"],' +
        '[name="_mepr_product_period_type"]'
      ).closest('tr');

      if (selectedType === 'membership') {
        $membershipOnlyFields.show();
      } else {
        $membershipOnlyFields.hide();
      }

      // When type is not physical, also hide shipping cost row.
      if (selectedType !== 'physical') {
        $('#mepr-cart-shipping-cost-row').hide();
      }

      // Drive billing panel visibility from the product type.
      updateBillingPanelFromType(isTypeChange);
    }

    /**
     * Drive the billing panel from the product type. Digital/Physical are one-time by
     * definition: the Billing Type row hides and the select is forced to single. Membership
     * keeps the row visible and the admin's choice editable — a one-time (lifetime)
     * membership is valid, so stored data is only rewritten on an explicit type change,
     * never on page load (a legacy lifetime membership must survive a blind save).
     */
    function updateBillingPanelFromType(isTypeChange) {
      var selectedType = $typeSelect.val();

      if (selectedType === 'membership') {
        $('#mepr-billing-type-row').show();

        if (isTypeChange) {
          // Switched from digital/physical (lifetime by definition) — default to
          // recurring Monthly, still editable via the now-visible Billing Type select.
          $('#mepr-product-billing-type').val('recurring').trigger('change');

          var $periodType = $('#_mepr_product_period_type');
          if ($periodType.val() === 'lifetime') {
            $periodType.val('months');
            $('#_mepr_product_period').val(1);
            var $presets = $('#_mepr_product_period_type-presets');
            if ($presets.length) {
              $presets.val('monthly').trigger('change');
            }
          }
        } else {
          // Initial load — mirror the stored period_type into the select.
          var storedBilling = $('#_mepr_product_period_type').val() === 'lifetime' ? 'single' : 'recurring';
          $('#mepr-product-billing-type').val(storedBilling).trigger('change');
        }
      } else {
        // One-time billing for digital and physical products — no choice to offer.
        $('#mepr-billing-type-row').hide();
        $('#mepr-product-billing-type').val('single').trigger('change');

        // Hide the one-time membership nudge when the type is not membership.
        $('#mepr-one-time-membership-nudge').addClass('mepr-hidden');
      }
    }

    /**
     * Show or hide the shipping cost field based on requires_shipping checkbox state.
     * Only relevant when type is physical.
     */
    function updateShippingCostVisibility() {
      var selectedType = $typeSelect.val();
      var $shippingCostRow = $('#mepr-cart-shipping-cost-row');

      if (selectedType === 'physical' && $('[name="_mepr_product_requires_shipping"]').is(':checked')) {
        $shippingCostRow.show();
      } else {
        $shippingCostRow.hide();
      }
    }

    // Listen for type dropdown changes.
    $typeSelect.on('change', function() {
      updateFieldVisibility(true);
      updateShippingCostVisibility();
    });

    // Listen for requires_shipping checkbox changes.
    $('[name="_mepr_product_requires_shipping"]').on('change', function() {
      updateShippingCostVisibility();
    });

    // Fire on page load to set initial visibility state.
    updateFieldVisibility();
    updateShippingCostVisibility();

  });
})(jQuery);

// Registration gating — separate from product-type onchange logic above.
(function($) {
  $(document).ready(function() {

    var $regCheckbox = $('#_mepr_product_enable_registration_page');
    if (!$regCheckbox.length) {
      return;
    }

    /**
     * Gate registration-only product options behind the Standalone registration page checkbox.
     * Uses a body class + CSS so this stays independent of product-type gating
     * (which may call .show() on data-show-for-types elements).
     */
    function syncRegistrationGating() {
      var regEnabled = $regCheckbox.is(':checked');
      $('body').toggleClass('mepr-standalone-reg-off', !regEnabled);

      // Page thank-you can't apply without a standalone registration page. If it was selected,
      // fall back to the message path so the cart-compatible option remains usable.
      if (!regEnabled && $('#_mepr_thank_you_page_type_page').is(':checked')) {
        $('#_mepr_thank_you_page_type_message').prop('checked', true).trigger('click');
      }
    }

    $regCheckbox.on('change', syncRegistrationGating);
    syncRegistrationGating();

  });
})(jQuery);
