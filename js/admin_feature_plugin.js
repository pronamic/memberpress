/* globals _, wp, mepr_feature_plugin_data */
jQuery(function($) {
  // The once-per-session mark a data-auto button leaves; see the auto-start at the bottom.
  var autoKey = function(slug) {
    return 'mepr-auto-install-' + slug;
  };

  // Once the add-on is installed and active, a card that carries data-connect-* (the Membership MCP page) moves on to
  // its second step: "Connect your site", a button to the add-on's own connection page. The install notice goes too:
  // the card itself now says where the admin is. Returns whether it did, so the caller does not also redirect there.
  var showConnectStep = function(button, url) {
    var step = button.closest('.mepr-sister-plugin-step');
    var title = step.data('connect-title');

    if (!step.length || !title || !url) {
      return false;
    }

    step.find('.mepr-sister-plugin-step-number').text('2');
    step.find('.mepr-sister-plugin-step-title').text(title);
    step.find('.mepr-feature-plugin-notice').hide();
    $('<a class="mepr-feature-plugin-connect button button-primary button-hero"></a>')
      .attr('href', url)
      .text(step.data('connect-label') || title)
      .appendTo(step.find('.mepr-sister-plugin-step-button'));

    return true;
  };

  // The auto-start waits AUTO_SECONDS on screen first, so "No thanks" can refuse even the first install. Any click,
  // the button's own or "No thanks", ends the wait.
  var AUTO_SECONDS = 5;
  var countdown = null;
  var stopCountdown = function() {
    if (countdown) {
      clearTimeout(countdown);
      countdown = null;
    }
  };

  $('.mepr-feature-plugin').on('click', function(event) {
    event.preventDefault();
    stopCountdown();

    var button = $(this);
    var action = button.data('action');
    var slug = button.data('slug');
    var name = button.data('name');
    var plugin = button.data('plugin');
    var redirect = button.data('redirect');

    button.prop('disabled', true);
    // "No thanks" can only refuse an install that has not started.
    button.closest('.mepr-sister-plugin-step').find('.mepr-feature-plugin-dismiss').remove();

    var displayNotice = function(message = '', type = 'success') {
      var notice = button.closest('.mepr-sister-plugin-step-detail').find('.mepr-feature-plugin-notice');

      notice.find('p').html(message);
      notice.removeClass('notice-success notice-error notice-info');
      notice.addClass('notice-' + type)
      notice.show();

      button.prop('disabled', false);
    };

    // Progress while the add-on installs and activates: the button stays disabled.
    var displayProgress = function(message) {
      var notice = button.closest('.mepr-sister-plugin-step-detail').find('.mepr-feature-plugin-notice');

      notice.find('p').text(message);
      notice.removeClass('notice-success notice-error').addClass('notice-info');
      notice.show();
    };

    var activate = function() {
      displayProgress(mepr_feature_plugin_data.activating);

      return wp.updates.activatePlugin({
        slug,
        name,
        plugin,
        success: function() {
          var message = action === 'install'
            ? mepr_feature_plugin_data.install_success
            : mepr_feature_plugin_data.activate_success;

          displayNotice(message);
          var connecting = showConnectStep(button, redirect);
          button.remove();

          // Only a failure should use up the session: after a success, a later visit with the add-on gone starts again.
          try {
            window.sessionStorage.removeItem(autoKey(slug));
          } catch (e) {}

          if (!connecting && redirect && redirect.length > 0) {
            setTimeout(function() {
              window.location.href = redirect;
            }, 500);
          }
        },
        error: function(response) {
          var message = mepr_feature_plugin_data.activate_error;
          message += '<br />' + _.escape(response.errorMessage);
          displayNotice(message, 'error');
        },
      });
    };

    if (action === 'install') {
      displayProgress(mepr_feature_plugin_data.installing);

      wp.updates.installPlugin({
        slug,
        error: function(response) {
          var message = mepr_feature_plugin_data.install_error;
          message += '<br />' + _.escape(response.errorMessage);
          displayNotice(message, 'error');
        },
      }).done(function() {
        activate()
      });
    } else if (action === 'activate') {
      activate();
    }
  });

  var dismissFailed = function(link, notice) {
    notice.find('p').text(mepr_feature_plugin_data.dismiss_error);
    notice.removeClass('notice-success notice-info').addClass('notice-error');
    notice.show();
    link.prop('disabled', false);
  };

  // "No thanks": saved by its own action, so the page never starts the install on its own again. The button stays for
  // the admin to use. The link goes only once the server has saved it; a refusal or a failed request keeps it, with an
  // error, so the admin can try again. An install started meanwhile removes the link, and then owns the notice: a late
  // answer to this request changes nothing.
  var linkGone = function(link) {
    return !$.contains(document, link[0]);
  };
  $('.mepr-feature-plugin-dismiss').on('click', function(event) {
    event.preventDefault();

    var link = $(this);
    var notice = link.closest('.mepr-sister-plugin-step-detail').find('.mepr-feature-plugin-notice');

    stopCountdown();
    notice.hide();
    link.prop('disabled', true);
    $.post(window.ajaxurl, {
      action: 'mepr_dismiss_mcp_auto_install',
      _ajax_nonce: link.data('nonce'),
    }).done(function(response) {
      if (linkGone(link)) {
        return;
      }
      if (response && response.success) {
        notice.hide();
        link.remove();
      } else {
        dismissFailed(link, notice);
      }
    }).fail(function() {
      if (!linkGone(link)) {
        dismissFailed(link, notice);
      }
    });
  });

  // "Installing Membership MCP in 5 seconds", counting down, then the install.
  var startCountdown = function(button) {
    var notice = button.closest('.mepr-sister-plugin-step-detail').find('.mepr-feature-plugin-notice');
    var seconds = AUTO_SECONDS;
    var tick = function() {
      if (seconds === 0) {
        countdown = null;
        button.trigger('click');
        return;
      }
      var text = seconds === 1 ? mepr_feature_plugin_data.auto_countdown_one : mepr_feature_plugin_data.auto_countdown;
      notice.find('p').text(text.replace('%1$s', button.data('name')).replace('%2$d', seconds));
      notice.removeClass('notice-success notice-error').addClass('notice-info');
      notice.show();
      seconds--;
      countdown = setTimeout(tick, 1000);
    };
    tick();
  };

  // A page that marks its button data-auto (the Membership MCP page, for a user who may install plugins) starts it on
  // landing, after the countdown. Only to install, never to activate: an installed, inactive add-on is one an admin
  // switched off. Once per browser session, so a failed attempt leaves the button and its error rather than retrying
  // on reload; a successful one clears the mark (in activate() above). Storage that throws counts as already started:
  // without the mark, every load would start it again.
  var auto = $('.mepr-feature-plugin[data-auto="1"][data-action="install"]').first();
  if (auto.length) {
    var key = autoKey(auto.data('slug'));
    var started = true;
    try {
      started = window.sessionStorage.getItem(key) === '1';
      window.sessionStorage.setItem(key, '1');
    } catch (e) {
      started = true;
    }
    if (!started) {
      startCountdown(auto);
    }
  }
});
