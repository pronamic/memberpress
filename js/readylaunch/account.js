jQuery(document).ready(function ($) {
  // keep track of prior active element
  let priorFocus;

  // Add all our events here
  $(document).on("click", ".mepr-profile-details__button", openModal);
  $(document).on("click", ".mepr_modal", closeModal);
  $(document).on("click", ".mepr_modal__close", { force: true }, closeModal);
  $(document).on('submit', '.mepr_modal_form', saveChanges);
  $(document).on("add-disabled-attr", disableElements)
  $(document).on("remove-disabled-attr", reEnableElements)
  $(document).on("click", "#load-more-subscriptions", loadMoreSubscriptions)
  $(document).on("click", "#load-more-payments", loadMorePayments)
  $(document).off("click.meprSuspend", ".mepr-account-suspend").on("click.meprSuspend", ".mepr-account-suspend", confirmSuspend)

  /**
   * Asks for confirmation before following the pause link.
   * @param {Object} event object.
   */
  function confirmSuspend(event) {
    var message = $(this).attr('data-confirm') || window.meprSuspendConfirm;

    if (!window.confirm(message)) {
      event.preventDefault();
    }
  }

  /**
   * Opens Modal Window
   * @param {Object} event object.
   */
  function openModal(event) {
    var $modal = $("#mepr-account-modal");
    priorFocus = document.activeElement;

    $modal.show();
    var fieldName = $(this).data('name');

    // get the current row.
    if ('billing_address' == fieldName) {
      var $currentRow = $modal.find($("input[id^='mepr-address'], select[id^='mepr-address']")).closest('.mp-form-row');
      $modal.find('#mp-address-group-label').show()
    } else if ('name' == fieldName) {
      var $currentRow = $modal.find($("input[id^='user_first_name'], select[id^='user_last_name']")).closest('.mp-form-row');
    } else {
      // Custom-field keys can hold percent-encoded emoji (%f0…), which break an unescaped selector.
      var $currentRow = $modal.find('#' + $.escapeSelector(fieldName)).closest('.mp-form-row');
    }

    // add diabled class to all form elements except those of current row.
    // this will prevent JS errors (eg ...is not focusable) when submitting form.
    $modal.find('.mp-form-row')
      .not($currentRow)
      .find('input, textarea, button, select')
      .addClass('--disabled')
      .trigger('add-disabled-attr');

    $currentRow.show();

    // handle a11y focus events
    focusModal($modal);

    // close modal on ESC key
    $(document).on('keyup', function(event) {
      const key = event.key || event.keyCode;
      if (key === 'Escape' || key === 'Esc' || key === 27) {
        $('.mepr_modal__close').trigger('click');
      }
    });
  }

  /**
   * Closes Modal Window
   * @param {Object} event object.
   */
  function closeModal(event) {
    var $modal = $("#mepr-account-modal");

    var forceDelete = event.data != undefined && 'force' in event.data;
    if (!event.target.closest('.mepr_modal__box') || forceDelete) {
      // select last focused element
      if (priorFocus) {
        priorFocus.focus();
      }
      // get the current row.
      var $currentRow = $modal.find('.mp-form-row:visible');

      // remove diabled attr from elements with --disabled class
      $modal.find('.mp-form-row')
        .not($currentRow)
        .find('input, textarea, button, select')
        .removeClass('--disabled')
        .trigger('remove-disabled-attr');

      // hide modal and its form rows
      $modal.hide();
      $modal.find('.mp-form-row').hide();
      $modal.find('#mp-address-group-label').hide()

      // clear errors
      $modal.find('.mepr_pro_error').addClass('hidden')
      $modal.find('.mepr_pro_error ul').empty()
    }

  }

  function focusModal(element) {
    const focusableEls = element.find('input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])');
    const closeButton = element.find('.mepr_modal__close');
    const firstFocusableEl = focusableEls.first().focus();
    const KEYCODE_TAB = 9;

    firstFocusableEl.focus();

    element.on('keydown', function(e) {
      const isTabOrSpacePressed = (e.key === 'Tab' || e.keyCode === KEYCODE_TAB || e.code === 'Space' || e.keyCode === 32);

      if (!isTabOrSpacePressed) {
        return;
      }

      if (e.shiftKey) { // shift + tab
        if (document.activeElement === firstFocusableEl.get(0)) {
          closeButton.get(0).focus();
          e.preventDefault();
        }
      } else { // tab
        if (document.activeElement === closeButton.get(0)) {
          firstFocusableEl.focus();
          e.preventDefault();
        }
      }
    });
  }

  // Saves our Changes
  function saveChanges(e) {
    e.preventDefault();

    var $form = $(this);
    var formData = new FormData(this);
    formData.append("action", "mepr_save_profile_changes");
    formData.append("nonce", MeprAccount.nonce);

    // Let's add checkboxes, whether checked or unchecked
    for (var i = 0; i < this.elements.length; i++) {
      var e = this.elements[i];
      if (!e.disabled && e.type == 'checkbox') {
        var val = e.checked ? 'on' : '';
        formData.append(e.name, val);
      }
    }

    // Loop through each field and validate if it's required.
    $.each($form.find('.mepr-form-input:visible'), function(i,obj) {
      if ($(obj).attr('required') !== undefined) {
        $(obj).removeClass('invalid');
        var notBlank = mpValidateFieldNotBlank($(obj));
        mpToggleFieldValidation($(obj), notBlank);
      }
    });

    // Validation failed? Bailout.
    if (0 < $form.find('.invalid').length) {
      return;
    }

    _fetch(formData).done(function (response) {
      $form.find('.mepr_pro_error ul').empty()

      if(false === response.success){
        $form.find('.mepr_pro_error').removeClass('hidden');
        for (let i = 0; i < response.data.length; i++){
          var list = document.createElement('li');
          list.innerText=response.data[i];
          $form.find('.mepr_pro_error ul').append(list);
        }
      } else {
        location.reload();
      }
    });
  }



  /**
   * Adds disabled attr to all elements with the --disabled class
   * @param {Event} e the event object.
   */
  function disableElements(e) {
    $(e.target).prop('disabled', true);
  };

  /**
   * Removes disabled attr to all elements with the --disabled class
   * @param {Event} e the event object.
   */
  function reEnableElements(e) {
    $(e.target).prop('disabled', false);
  };

  function loadMoreSubscriptions() {
    var count = $(this).data('count');
    var $spinner = $(this).parent().find('.mepr-account-meta__spinner');
    $spinner.show();
    $(this).hide();

    var formData = new FormData();
    formData.append("count", count);
    formData.append("action", "load_more_subscriptions");
    formData.append("account_url", MeprAccount.account_url);
    formData.append("nonce", MeprAccount.nonce);

    _fetch(formData)
      .done(function (response) {
        $('#mepr-account-content').html(response.data);

        $('.mepr-open-resume-confirm, .mepr-open-cancel-confirm').meprDialog({
          type: 'inline',
          closeBtnInside: false
        });

        $('.mepr-open-upgrade-popup').meprDialog({
          type: 'inline',
          closeBtnInside: false
        });

        createPopperInstances();

        $spinner.hide();
      });
  }

  function loadMorePayments() {
    var count = $(this).data('count');
    var $spinner = $(this).parent().find('.mepr-account-meta__spinner');
    $spinner.show();
    $(this).hide();

    var formData = new FormData();
    formData.append("count", count);
    formData.append("action", "load_more_payments");
    formData.append("nonce", MeprAccount.nonce);

    _fetch(formData)
      .done(function (response) {
        $('#mepr-account-content').html(response.data);
        createPopperInstances();
        $spinner.hide();
      });
  }

  /**
   * A wrapper to perform AJAX requests.
   * Although named 'fetch', this is XHR not Fetch API
   * @param {Object} data Data to pass to AJAX.
   * @returns Promise
   */
  function _fetch(data = {}) {
    var args = {
      type: 'POST',
      url: MeprAccount.ajax_url,
      dataType: 'json',
      data: data,
      cache: false,
      processData: false,
      contentType: false,
    };

    return $.ajax(args);
  }

  // Tooltip
  var popperInstances = [];

  createPopperInstances();

  $(document).on('click', handlePopperEvents);
  $(document).on('keyup', handlePopperEvents);

  function handlePopperEvents(e) {
    // Only run on click or keyup
    if (e.type !== 'click' && (e.type !== 'keyup')) {
      return;
    }

    // On keyup only run on Escape
    if (e.type === 'keyup' && e.key !== 'Escape') {
      return;
    }

    var $trigger = $('.mepr-tooltip-trigger');
    var $popover = $('.mepr-tooltip-content');
    var $target = $(e.target);

    // Change target to parent if child element was clicked
    if(!$target.is($trigger) && $target.closest($trigger)){
      $target = $target.closest('.mepr-tooltip-trigger');
    }

    if ($target.is($popover)) {
      return;
    }

    if (e.type === 'keyup' && e.key === 'Escape') {
      hidePopperAll($popover);
      return;
    }

    if ($target.is($trigger)) {
      var index = $trigger.index($target.get(0));
      var instance = popperInstances[index];
      var popover = $target.parent().find('.mepr-tooltip-content').get(0);

      if (!instance) return;

      togglePopper(instance, popover);
    } else {
      hidePopperAll($popover)
    }
  }

  function createPopperInstances() {
    destroyPopperInstances();
    $('.mepr-tooltip-trigger').each(function (index) {
      var $trigger = $(this);
      var $content = $(this).parent().find('.mepr-tooltip-content');
      var PopperInstance = Popper.createPopper($trigger.get(0), $content.get(0), {
        modifiers: [
          {
            name: 'offset',
            options: {
              offset: [0, 8],
            },
          },
        ],
      });

      popperInstances.push(PopperInstance);
    });
  }

  function destroyPopperInstances() {
    popperInstances.forEach(function (instance) {
      instance.destroy();
    });
    popperInstances = [];
  }

  function togglePopper(instance, tooltip) {
    if (tooltip.hasAttribute("data-show")) {
      hidePopper(instance, tooltip);
    } else {
      showPopper(instance, tooltip);
    }
  }

  //show and create popper
  function showPopper(instance, tooltip) {
    tooltip.setAttribute('data-show', '');

    instance.setOptions((options) => ({
      ...options,
      modifiers: [
        ...options.modifiers,
        { name: 'eventListeners', enabled: true },
      ],
    }));

    // Update its position
    instance.update();
  }

  //hide and destroy popper instance
  function hidePopper(instance, tooltip) {
    tooltip.removeAttribute('data-show');

    instance.setOptions((options) => ({
      ...options,
      modifiers: [
        ...options.modifiers,
        { name: 'eventListeners', enabled: false },
      ],
    }));
  }

  //hide and destroy popper instance
  function hidePopperAll(tooltips) {
    tooltips.each(function (index, tooltip) {
      tooltip.removeAttribute('data-show');
    })

    popperInstances.forEach(function (instance) {
      instance.setOptions((options) => ({
        ...options,
        modifiers: [
          ...options.modifiers,
          { name: 'eventListeners', enabled: false },
        ],
      }));
    })
  }
});
