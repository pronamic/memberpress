jQuery(document).ready(function($) {
  $('.mepr-popup.mepr-auto-open').each( function() {
    var _this = this;

    $.meprDialog.open({
      items: {
        src: _this,
        type: 'inline'
      },
      closeOnBgClick: false,
      closeBtnInside: false
    });
  });

  var mepr_stop_popup = function(popup, cb) {
    var args = {
      action: 'mepr_stop_popup',
      security: MeprPopup.security,
      popup: popup,
    };

    $.post(ajaxurl, args, cb, 'json')
      .fail(function(response) {
        alert(MeprPopup.error);
        $.meprDialog.close();
      });
  };

  $('.mepr-stop-popup').on('click', function(e) {
    e.preventDefault();

    var _this = this;
    var popup = $(this).data('popup');
    mepr_stop_popup(popup, function(response) {
      $(_this).trigger('mepr-popup-stopped',[popup]);
      if(typeof response.error === 'undefined') {
        $.meprDialog.close();
      }
      else {
        alert(response.error);
        $.meprDialog.close();
      }
    });
  });

  var mepr_delay_popup = function(popup, cb) {
    var args = {
      action: 'mepr_delay_popup',
      security: MeprPopup.security,
      popup: popup
    };

    $.post(ajaxurl, args, cb, 'json')
      .fail(function(response) {
        alert(MeprPopup.error);
        $.meprDialog.close();
      });
  };

  $('.mepr-delay-popup').on('click', function(e) {
    e.preventDefault();

    var _this = this;
    var popup = $(this).data('popup');

    mepr_delay_popup(popup, function(response) {
      $(_this).trigger('mepr-popup-delayed',[popup]);
      $.meprDialog.close();
      if(typeof $(_this).data('href') !== 'undefined') {
        window.location.href = $(_this).data('href');
      }
    });
  });
});
