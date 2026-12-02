jQuery(document).ready(function ($) {
  const body = $('body');

  /*
   * Bound first, before anything that could throw, so the pause link never navigates unconfirmed.
   * Rebound on the document with a namespace so the ReadyLaunch account script cannot add a second confirm.
   */
  $(document).off('click.meprSuspend', '.mepr-account-suspend').on('click.meprSuspend', '.mepr-account-suspend', function(e) {
    var message = $(this).attr('data-confirm') || window.meprSuspendConfirm;

    if (!window.confirm(message)) {
      e.preventDefault();
    }
  });

  $('.mepr-open-resume-confirm, .mepr-open-cancel-confirm').meprDialog({
    type: 'inline',
    closeBtnInside: false
  });

  body.on('click', '.mepr-confirm-no', function() {
    $.meprDialog.close();
  });

  // Disable the confirm button once clicked, so a second click cannot send a
  // second cancel or resume while the first request is still running.
  body.on('click', '.mepr-confirm-yes', function(){
    $(this).prop('disabled', true);
    location.href = $(this).data('url');
  });

  // A page restored from browser history can keep the disabled state.
  $(window).on('pageshow', function() {
    $('.mepr-confirm-yes').prop('disabled', false);
  });

  $('.mepr-open-upgrade-popup').meprDialog({
    type: 'inline',
    closeBtnInside: false
  });

  body.on('click', '.mepr-upgrade-cancel', function() {
    $.meprDialog.close();
  });

  body.on('click', '.mepr-upgrade-buy-now', function(){
    var id = $(this).data('id');
    var selector = 'select#mepr-upgrade-dropdown-' + id;
    location.href = $(selector).val();
  });

  var meprValidateAccountInput = function (obj) {
    $(obj).removeClass('invalid');

    if ($(obj).attr('required') !== undefined) {
      var notBlank = mpValidateFieldNotBlank($(obj));
      mpToggleFieldValidation($(obj), notBlank);
    }

    // Validate actual email only if it's not empty otherwise let the required/un-required logic hold
    if ($(obj).attr('type')==='email' && $(obj).val().length > 0) {
      var validEmail = mpValidateEmail($(obj).val());
      mpToggleFieldValidation($(obj), validEmail);
    }
  };

  body.on('click', '.mepr-account-form .mepr-submit', function (e) {
    e.preventDefault();
    var form = $(this).closest('.mepr-account-form');
    var submittedTelInputs = document.querySelectorAll(".mepr-tel-input");
    for (var i = 0; i < submittedTelInputs.length; i++) {
      if (typeof meprGetTelephoneNumber === 'function') {
        submittedTelInputs[i].value = meprGetTelephoneNumber(submittedTelInputs[i]);
      }
    }

    // Loop through each field and validate if it's required.
    $.each(form.find('.mepr-form-input:visible'), function(i,obj) {
      meprValidateAccountInput(obj);
    });

    // Validation failed? Bailout.
    if (0 < form.find('.invalid').length) {
      return;
    }

    form.submit();
  });

});
