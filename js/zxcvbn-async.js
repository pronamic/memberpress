/*
 * The zxcvbn library itself is loaded by the zxcvbn-async handle WordPress
 * registers, which this script depends on. Scoring is guarded on the library
 * being present because that handle fetches it asynchronously.
 */

function mepr_score_it($el) {
  if (typeof zxcvbn === 'undefined') {
    return;
  }

  var score = zxcvbn($el.val()).score;

  // The meter lives in the same form as the password field. The cart checkout has no
  // <form> wrapper, so fall back to its step container there — forms are unaffected.
  var $scope = $el.closest('form');
  if (!$scope.length) {
    $scope = $el.closest('.mepr-checkout-step');
  }

  if($el.val().length == 0) {
    $scope.find('.mp-password-strength-display').attr('class', 'mp-password-strength-display mp-nopass');
    $scope.find('.mp-password-strength-display').html(MeprZXCVBN.indicator + '<br/><small>' + MeprZXCVBN.required + '</small>');
    $scope.find('.mp-pass-strength').val('0');
  } else {
    switch(score) {
      case 0:
        $scope.find('.mp-password-strength-display').attr('class', 'mp-password-strength-display mp-weakpass');
        $scope.find('.mp-password-strength-display').html(MeprZXCVBN.very_weak + '<br/><small>' + MeprZXCVBN.required + '</small>');
        $scope.find('.mp-pass-strength').val('0');
        break;
      case 1:
        $scope.find('.mp-password-strength-display').attr('class', 'mp-password-strength-display mp-weakpass');
        $scope.find('.mp-password-strength-display').html(MeprZXCVBN.weak + '<br/><small>' + MeprZXCVBN.required + '</small>');
        $scope.find('.mp-pass-strength').val('1');
        break;
      case 2:
        $scope.find('.mp-password-strength-display').attr('class', 'mp-password-strength-display mp-mediumpass');
        $scope.find('.mp-password-strength-display').html(MeprZXCVBN.medium + '<br/><small>' + MeprZXCVBN.required + '</small>');
        $scope.find('.mp-pass-strength').val('2');
        break;
      case 3:
        $scope.find('.mp-password-strength-display').attr('class', 'mp-password-strength-display mp-strongpass');
        $scope.find('.mp-password-strength-display').html(MeprZXCVBN.strong + '<br/><small>' + MeprZXCVBN.required + '</small>');
        $scope.find('.mp-pass-strength').val('3');
        break;
      case 4:
        $scope.find('.mp-password-strength-display').attr('class', 'mp-password-strength-display mp-strongpass');
        $scope.find('.mp-password-strength-display').html(MeprZXCVBN.very_strong + '<br/><small>' + MeprZXCVBN.required + '</small>');
        $scope.find('.mp-pass-strength').val('4');
        break;
      default:
        $scope.find('.mp-password-strength-display').attr('class', 'mp-password-strength-display mp-nopass');
        $scope.find('.mp-password-strength-display').html(MeprZXCVBN.indicator + '<br/><small>' + MeprZXCVBN.required + '</small>');
        $scope.find('.mp-pass-strength').val('0');
        break;
    }
  }
}

jQuery(function($) {
  //Signup forms
  function mepr_check() {
    if(typeof zxcvbn !== 'undefined') {
      if($('.mepr-password').length && $('.mepr-password').val().length > 0) {
        mepr_score_it($('.mepr-password'));
      }
    } else {
      setTimeout(mepr_check, 100);
    }
  }
  mepr_check();

  var selectors = '.mepr-password, .mepr-new-password, .mepr-forgot-password';

  document.body.addEventListener('keyup', function (e) {
    if(e.target && e.target.matches && e.target.matches(selectors)) {
      mepr_score_it($(e.target));
    }
  });

  document.body.addEventListener('paste', function (e) {
    if(e.target && e.target.matches && e.target.matches(selectors) && (e.clipboardData || window.clipboardData)) {
      e.preventDefault();
      e.target.value = (e.clipboardData || window.clipboardData).getData('text');
      mepr_score_it($(e.target));
    }
  });

  $(document).on('change', selectors, function(e) {
    mepr_score_it($(e.target));
  });
});
