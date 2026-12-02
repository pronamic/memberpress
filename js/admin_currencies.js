/*
 * Drives the per-currency pricing table on the product edit screen: toggles
 * the table when standalone registration is on, validates zero-amount
 * prices, and tracks auto vs. manually overridden prices per field.
 */
jQuery(function ($) {
  var $regCheckbox = $(MeprCurrencies.reg_checkbox_id);
  var $ui = $('#mepr-currency-prices-ui');
  var $notice = $('#mepr-currency-reg-notice');
  var priceZeroMsg = MeprCurrencies.price_zero_msg;
  var trialZeroMsg = MeprCurrencies.trial_zero_msg;

  function syncCurrencyUiForRegistration() {
    var regEnabled = $regCheckbox.is(':checked');
    $ui.toggleClass('is-disabled', regEnabled);
    $ui.find('.mepr-currency-price-input').prop('disabled', regEnabled);
    if (regEnabled) {
      $notice.show();
    } else {
      $notice.hide();
    }
  }

  function isZeroCurrencyAmount(val) {
    if (val === '' || val === null || typeof val === 'undefined') {
      return false;
    }
    var trimmed = String(val).replace(/^\s+|\s+$/g, '');
    if (trimmed === '') {
      return false;
    }
    var n = parseFloat(trimmed);
    return !isNaN(n) && n === 0;
  }

  function validateCurrencyPriceInput(input) {
    var $input = $(input);
    if ($input.prop('disabled') || !$input.is(':visible')) {
      input.setCustomValidity('');
      return true;
    }
    if (!isZeroCurrencyAmount($input.val())) {
      input.setCustomValidity('');
      return true;
    }
    var currency = $input.data('currency') || '';
    var field = $input.data('field');
    var template = field === 'trial' ? trialZeroMsg : priceZeroMsg;
    input.setCustomValidity(template.replace('%s', currency));
    return false;
  }

  function validateAllCurrencyPriceInputs() {
    var firstInvalid = null;
    $ui.find('.mepr-currency-price-input').each(function () {
      if (!validateCurrencyPriceInput(this) && !firstInvalid) {
        firstInvalid = this;
      }
    });
    return firstInvalid;
  }

  $regCheckbox.on('change', syncCurrencyUiForRegistration);
  syncCurrencyUiForRegistration();

  // Toggle trial column when trial checkbox changes.
  $(MeprCurrencies.trial_checkbox_id).on('change', function () {
    if ($(this).is(':checked')) {
      $('.mepr-trial-col').show();
    } else {
      $('.mepr-trial-col').hide();
      $ui.find('.mepr-currency-price-input[data-field="trial"]').each(function () {
        this.setCustomValidity('');
      });
    }
  });

  // Auto/manual tracking on price input.
  var debounceTimers = {};
  $('.mepr-currency-price-input').on('input', function () {
    var $input = $(this);
    var currency = $input.data('currency');
    var field = $input.data('field');
    var key = currency + '_' + field;
    validateCurrencyPriceInput(this);
    clearTimeout(debounceTimers[key]);
    debounceTimers[key] = setTimeout(function () {
      var $row = $input.closest('.mepr-currency-price-row');
      $row.find('.mepr-currency-source-input[data-field="' + field + '"]').val('manual');
      $row.find('.mepr-currency-price-row__source').html('<span class="mepr-manual-label">Manual</span>');
      if (!$row.find('.mepr-reset-to-auto').length) {
        var $link = $('<a>', { 'href': '#', 'class': 'mepr-reset-to-auto' })
          .attr('data-currency', currency)
          .text(MeprCurrencies.reset_to_auto);
        $row.find('td:last').empty().append($link);
      }
    }, 500);
  }).on('blur', function () {
    validateCurrencyPriceInput(this);
    if (!this.checkValidity()) {
      this.reportValidity();
    }
  });

  $('#post').on('submit', function (e) {
    if ($ui.hasClass('is-disabled')) {
      return;
    }
    var firstInvalid = validateAllCurrencyPriceInputs();
    if (firstInvalid) {
      e.preventDefault();
      firstInvalid.focus();
      firstInvalid.reportValidity();
    }
  });

  $(document).on('click', '.mepr-reset-to-auto', function (e) {
    e.preventDefault();
    if ($ui.hasClass('is-disabled')) {
      return;
    }
    var $row = $(this).closest('.mepr-currency-price-row');
    $row.find('.mepr-currency-source-input').val('auto');
    $row.find('.mepr-currency-price-row__source').html('<span class="mepr-auto-badge">Auto</span>');
    $(this).remove();
  });
});
