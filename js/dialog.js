/**
 * Initializes MemberPress's inline dialog API.
 *
 * @param {jQuery} $ jQuery instance.
 * @return {void}
 */
(function ($) {
  'use strict';

  var activeDialog = null;
  var activeSource = null;
  var sourceMarker = null;
  var sourceWasAttached = false;
  var sourceWasHidden = false;
  var previousFocus = null;
  var dialogTitleId = 0;

  /**
   * Returns a translated dialog label with a safe fallback.
   *
   * @param {string} key Translation key.
   * @param {string} fallback Fallback label.
   * @return {string} The dialog label.
   */
  function dialogLabel(key, fallback) {
    if (window.MeprDialogL10n && window.MeprDialogL10n[key]) {
      return window.MeprDialogL10n[key];
    }

    return fallback;
  }

  /**
   * Applies an accessible name to a dialog container.
   *
   * @param {jQuery} container Dialog container.
   * @param {jQuery} source Dialog content source.
   * @param {Object} settings Dialog settings.
   * @return {void}
   */
  function labelDialog(container, source, settings) {
    var title = source.find('h1, h2, h3, h4, h5, h6').first();

    if (title.length) {
      var titleId = title.attr('id');

      if (!titleId) {
        dialogTitleId += 1;
        titleId = 'mepr-dialog-title-' + dialogTitleId;
        title.attr('id', titleId);
      }

      container.attr('aria-labelledby', titleId);
      return;
    }

    container.attr('aria-label', settings.dialogLabel);
  }

  /**
   * Resolves a dialog source into a jQuery object.
   *
   * @param {string|Element|jQuery} source Dialog content source.
   * @return {jQuery} The resolved dialog content.
   */
  function resolveSource(source) {
    if (source && source.jquery) {
      return source.first();
    }

    return $(source).first();
  }

  /**
   * Restores dialog content to its original document position.
   *
   * @return {void}
   */
  function restoreSource() {
    if (!activeSource) {
      return;
    }

    if (sourceWasHidden) {
      activeSource.addClass('mepr-dialog-hidden');
    }

    if (sourceWasAttached && sourceMarker) {
      $(sourceMarker).before(activeSource);
      $(sourceMarker).remove();
    } else {
      activeSource.remove();
    }

    activeSource = null;
    sourceMarker = null;
    sourceWasAttached = false;
    sourceWasHidden = false;
  }

  /**
   * Closes the active dialog and restores focus.
   *
   * @return {void}
   */
  function closeDialog() {
    if (!activeDialog) {
      return;
    }

    restoreSource();
    activeDialog.remove();
    activeDialog = null;
    $('body').removeClass('mepr-dialog-open');
    $(document).off('keydown.meprDialog');

    if (previousFocus && document.contains(previousFocus)) {
      previousFocus.focus();
    }

    previousFocus = null;
  }

  /**
   * Keeps keyboard focus inside the active dialog.
   *
   * @param {KeyboardEvent} event Keyboard event.
   * @return {void}
   */
  function handleKeydown(event) {
    if (event.key === 'Escape') {
      closeDialog();
      return;
    }

    if (event.key !== 'Tab' || !activeDialog) {
      return;
    }

    var focusable = activeDialog.find('a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])');
    var first = focusable.first()[0];
    var last = focusable.last()[0];

    if (!first) {
      event.preventDefault();
      activeDialog.find('.mepr-dialog-container').trigger('focus');
    } else if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  }

  /**
   * Opens inline content in an accessible dialog overlay.
   *
   * @param {Object} options Dialog options.
   * @return {void}
   */
  function openDialog(options) {
    var settings = $.extend({
      closeOnBgClick: true,
      closeBtnInside: true,
      mainClass: '',
      closeLabel: dialogLabel('closeLabel', 'Close'),
      dialogLabel: dialogLabel('dialogLabel', 'Dialog')
    }, options || {});
    var item = settings.items || {};
    var source = resolveSource(item.src);

    if (!source.length) {
      return;
    }

    closeDialog();

    previousFocus = document.activeElement;
    activeSource = source;
    sourceWasAttached = $.contains(document, source[0]);
    sourceWasHidden = source.hasClass('mepr-dialog-hidden');

    if (sourceWasAttached) {
      sourceMarker = document.createComment('mepr-dialog-source');
      source.before(sourceMarker);
      source.detach();
    }

    source.removeClass('mepr-dialog-hidden');

    var overlay = $('<div class="mepr-dialog-overlay">');
    var container = $('<div class="mepr-dialog-container" role="dialog" aria-modal="true" tabindex="-1">');
    var content = $('<div class="mepr-dialog-content">').append(source);
    var closeButton = $('<button type="button" class="mepr-dialog-close">&#215;</button>').attr('aria-label', settings.closeLabel);

    labelDialog(container, source, settings);

    if (settings.mainClass) {
      overlay.addClass(settings.mainClass);
      container.addClass(settings.mainClass);
    }

    if (settings.closeBtnInside === false) {
      closeButton.addClass('mepr-dialog-close-outside');
      container.append(content, closeButton);
    } else {
      content.append(closeButton);
      container.append(content);
    }

    closeButton.on('click', closeDialog);
    /**
     * Closes the dialog when its backdrop is clicked.
     *
     * @param {MouseEvent} event Click event.
     * @return {void}
     */
    function handleOverlayClick(event) {
      if (
        settings.closeOnBgClick &&
        !$.contains(source[0], event.target) &&
        event.target !== source[0]
      ) {
        closeDialog();
      }
    }

    overlay.append(container).on('click', handleOverlayClick);

    $('body').addClass('mepr-dialog-open').append(overlay);
    activeDialog = overlay;
    $(document).on('keydown.meprDialog', handleKeydown);

    var firstFocusable = container.find('a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])').first();
    (firstFocusable.length ? firstFocusable : container).trigger('focus');
  }

  /**
   * Binds dialog behavior to links that target inline content.
   *
   * @param {Object} options Dialog options.
   * @return {jQuery} The original jQuery collection.
   */
  $.fn.meprDialog = function (options) {
    /**
     * Opens the target associated with a dialog trigger.
     *
     * @param {MouseEvent} event Click event.
     * @return {void}
     */
    function handleDialogTrigger(event) {
      event.preventDefault();
      openDialog($.extend({}, options, {
        items: {
          src: $(this).data('mepr-dialog-src') || $(this).attr('href')
        }
      }));
    }

    return this.off('click.meprDialog').on('click.meprDialog', handleDialogTrigger);
  };

  $.meprDialog = {
    open: openDialog,
    close: closeDialog
  };
})(jQuery);
