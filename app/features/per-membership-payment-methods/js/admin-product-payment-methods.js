/* global jQuery */
jQuery(function($) {
  const $customize = $('#_mepr_customize_payment_methods');
  const $methods = $('#mepr-product-payment-methods');
  const $active = $('#mepr-product-active-payment-methods');
  const $inactive = $('#mepr-product-inactive-payment-methods');
  const $inactiveTitle = $('#mepr-product-inactive-payment-methods-title');
  const $json = $('#mepr-product-payment-methods-json');

  // Writes the active methods, in their current order, to the field the save reads.
  function rebuildJson() {
    const ids = $active.find('input').map(function() {
      return $(this).attr('data-id');
    }).get();

    $json.val(JSON.stringify(ids));
  }

  function showInactive(show) {
    $inactive.toggle(show);
    $inactiveTitle.toggle(show);
  }

  $methods.toggle($customize.is(':checked'));
  $customize.on('change', function() {
    $methods.stop(true, true)[this.checked ? 'slideDown' : 'slideUp']('fast');
  });

  showInactive($inactive.find('li').length > 0);

  $active.sortable({ stop: rebuildJson });

  // Unticking a method moves it to the inactive list; the last active method stays.
  $active.on('change', 'input', function() {
    if ($active.find('li').length > 1) {
      $inactive.append($(this).closest('li'));
      showInactive(true);
      rebuildJson();
    } else {
      $(this).prop('checked', true);
    }
  });

  // Ticking an inactive method moves it to the end of the active list.
  $inactive.on('change', 'input', function() {
    $active.append($(this).closest('li'));
    rebuildJson();
    showInactive($inactive.find('li').length > 0);
  });
});
