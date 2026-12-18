(function($) {
  var __ = wp.i18n.__;

  function resetToggle( $button, show ) {
    $button
      .attr({
        'aria-label': show ? __('Show password', 'memberpress') : __('Hide password', 'memberpress')
      })
      .find( '.text' )
        .text( show ? __('Show', 'memberpress') : __('Hide', 'memberpress') )
      .end()
      .find( '.dashicons' )
        .removeClass( show ? 'dashicons-hidden' : 'dashicons-visibility' )
        .addClass( show ? 'dashicons-visibility' : 'dashicons-hidden' );
  }

  $(document).ready( function() {
    // Keep focus in the password field so the toggle doesn't trigger blur validation.
    $('body').on('mousedown', 'button.mp-hide-pw', function (e) {
      e.preventDefault();
    });

    $('body').on('click', 'button.mp-hide-pw', function () {
      var $button = $(this),
        $pass = $button.siblings('#user_pass');

      // Detect alternative password field if the default one is not found.
      if( ! $pass.length ){
        $pass = $button.parent('div.mp-hide-pw').find('input');
      }

      // Bailout if the password field is not found.
      if( ! $pass.length ){
        return;
      }

      if ( 'password' === $pass.attr( 'type' ) ) {
        $pass.attr( 'type', 'text' );
        resetToggle( $button, false );
      } else {
        $pass.attr( 'type', 'password' );
        resetToggle( $button, true );
      }
    });

    // Pro Template
    if( $('#mepro-login-hero').length ){
      if( $('#mepr_loginform').length ){
        $("#user_login, #user_pass").on("input", function(){
          if ( $('#user_login').val().length > 0 && $('#user_pass').val().length > 0) {
            $('#wp-submit').removeClass('disabled');
          }
        })
      }
    }

    // Handle form labels
    const $usernameInput = $('#user_login');
    const $passwordInput = $('#user_pass');
    const $usernameLabel = $usernameInput.closest('.mp-form-row').find('label');
    const $passwordLabel = $passwordInput.closest('.mp-form-row').find('label');

    handleFormLabels(null, $usernameInput, $usernameLabel);
    handleFormLabels(null, $passwordInput, $passwordLabel);

    $usernameInput.on('keyup', function(event) {
      handleFormLabels(event, $usernameInput, $usernameLabel);
    });
    $passwordInput.on('keyup', function(event) {
      handleFormLabels(event, $passwordInput, $passwordLabel);
    });

    function handleFormLabels(event, input, label) {
      if (input.val() === '') {
        label.removeClass('active');
      } else {
        label.addClass('active');
      }
    }
    // End Pro Template
  });
})(jQuery);
