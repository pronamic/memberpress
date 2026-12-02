/*
 * Manually refreshes secondary-currency exchange rates from the Cart tab of
 * the options page and reports the result next to the button.
 */
jQuery(function ($) {
  $('.mepr-exchange-rate-refresh-btn').on('click', function () {
    var $btn = $(this);
    $btn.prop('disabled', true).text(MeprExchangeRates.refreshing_text);
    $.post(ajaxurl, {
      action: 'mepr_refresh_exchange_rates',
      _wpnonce: MeprExchangeRates.refresh_nonce
    }, function (response) {
      $btn.prop('disabled', false).text(MeprExchangeRates.refresh_text);
      if (response.success) {
        $('.mepr-exchange-rate-status').html('<span class="mepr-rate-status-ok">' + response.data.message + '</span>');
      } else {
        $('.mepr-exchange-rate-status').html('<span class="mepr-rate-status-error">' + response.data.message + '</span>');
      }
    });
  });
});
