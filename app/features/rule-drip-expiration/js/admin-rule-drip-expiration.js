/* global jQuery */
jQuery(function ($) {
  // Each Enable checkbox shows or hides the settings it names.
  $('.mepr-rule-drip-expiration-enabled').each(function () {
    const $enabled = $(this);
    const $area = $($enabled.data('area'));

    $area.toggle($enabled.is(':checked'));
    $enabled.on('change', function () {
      if ($enabled.is(':checked')) {
        $area.slideDown('fast');
      } else {
        $area.slideUp('fast');
      }
    });
  });

  // The date field shows only while a section counts from a fixed date.
  $('.mepr-rule-drip-expiration-after').each(function () {
    const $after = $(this);
    const $date = $($after.data('fixed-date'));
    const showDate = function () {
      $date.toggle($after.val() === 'fixed');
    };

    showDate();
    $after.on('change', showDate);
  });
});
