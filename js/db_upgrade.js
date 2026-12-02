/*
 * Drives the standalone database upgrade page: kicks off the upgrade, polls for
 * progress, and redirects to the success, not-needed or error page.
 *
 * Runs through jQuery's ready callback with a scoped $ so it works against the
 * jQuery WordPress ships, which loads in noConflict mode and defines no global $.
 */
jQuery(function ($) {
  var ajaxurl = MeprDbUpgrade.ajax_url;
  var errorCount = 0;
  var lastProgress = 0;

  /*
   * Sends the browser to the page for a finished upgrade.
   */
  function upgradeDbSuccess() {
    window.location.href = MeprDbUpgrade.success_url;
  }

  /*
   * Sends the browser to the page for a database that needed no upgrade.
   */
  function upgradeDbNotNeeded() {
    window.location.href = MeprDbUpgrade.not_needed_url;
  }

  /*
   * Redirects to the error page once the failures seen in a row reach retries.
   * Transient failures are common while the upgrade holds the database, so a
   * single failure is reported only when retries is zero.
   *
   * @param {number} retries Failures tolerated before redirecting.
   */
  function upgradeDbError(retries) {
    errorCount = errorCount + 1;

    if (errorCount >= retries) {
      window.location.href = MeprDbUpgrade.error_url;
      return;
    }

    console.info('An error occurred (' + errorCount + '), retrying');
  }

  /*
   * Updates the progress bar with the latest message and completion counts.
   *
   * @param {string} message   Description of the step in progress.
   * @param {number} progress  Percentage complete reported by the server.
   * @param {number} completed Steps finished so far.
   * @param {number} total     Steps in the whole upgrade.
   */
  function workingNotice(message, progress, completed, total) {
    var $bar = $('.progress-bar');
    var current = $bar.text();

    if (current === '' || current === ' ') {
      $bar.text(MeprDbUpgrade.upgrading_text);
    } else {
      $bar.text(' ');
    }

    $('.progress-bar-status').html('<em>' + message + ' ...</em> <strong>(' + completed + '/' + total + ')</strong>');

    var shown = parseFloat($bar.attr('aria-valuenow'));
    progress = parseFloat(progress);

    /*
     * Nudge the bar along when the server reports no movement, so a long
     * running step still looks alive.
     */
    if (progress === lastProgress) {
      lastProgress = progress;
      progress = shown + 0.3;
    }

    $bar.css('width', progress + '%').attr('aria-valuenow', progress);
  }

  /*
   * Polls the upgrade progress endpoint once and updates the page from it.
   *
   * @param {number} retries Failures tolerated before redirecting to the error page.
   */
  function pollProgress(retries) {
    return $.ajax({
      url: ajaxurl,
      type: 'GET',
      dataType: 'json',
      data: {
        action: 'mepr_db_upgrade_in_progress',
        mepr_db_upgrade_nonce: MeprDbUpgrade.in_progress_nonce
      }
    }).fail(function () {
      upgradeDbError(retries);
    });
  }

  /*
   * Shows the progress modal via Bootstrap's Modal API. Guarded so a display
   * failure cannot block the upgrade itself.
   */
  function showUpgradeModal() {
    try {
      var upgradeModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('upgrade_db'), {
        backdrop: 'static',
        keyboard: false
      });
      upgradeModal.show();
    } catch (e) {
      console.info('Unable to show the upgrade modal', e);
    }
  }

  /*
   * Starts the upgrade and begins polling for its progress.
   *
   * @param {boolean} alreadyUpgrading Whether an upgrade is already running, in
   *                                   which case only polling is started.
   */
  function upgradeDb(alreadyUpgrading) {
    $('#upgrade_db_trigger').attr('disabled', true);

    if (!alreadyUpgrading) {
      $.ajax({
        url: ajaxurl,
        type: 'POST',
        dataType: 'json',
        data: {
          action: 'mepr_db_upgrade',
          mepr_db_upgrade_nonce: MeprDbUpgrade.upgrade_nonce
        }
      }).done(function (data) {
        if (data.status === 'complete') {
          upgradeDbSuccess();
        } else if (data.status === 'already_migrated') {
          upgradeDbNotNeeded();
        }
      }).fail(function () {
        upgradeDbError(0);
      });
    }

    setInterval(function () {
      pollProgress(3).done(function (data) {
        if (data.status === 'not_in_progress') {
          upgradeDbSuccess();
        } else if (data.status === 'in_progress') {
          errorCount = 0;
          workingNotice(data.message, data.progress, data.completed, data.total);
        }
      });
    }, 5000);

    showUpgradeModal();
  }

  pollProgress(0).done(function (data) {
    if (data.status === 'in_progress') {
      workingNotice(data.message, data.progress, data.completed, data.total);
      upgradeDb(true);
    }
  });

  $('#upgrade_db_trigger').on('click', function () {
    upgradeDb(false);
  });
});
