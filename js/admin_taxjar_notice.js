/*
 * Sends the admin from the TaxJar business state notice straight to the state
 * field: opens the Info tab, then focuses and scrolls the field into view.
 */
jQuery(function ($) {
  $('#mp-taxjar-update-state').on('click', function (e) {
    e.preventDefault();
    $('#info').trigger('click');
    $('input[name="mepr_biz_state"]').trigger('select').get(0).scrollIntoView();
  });
});
