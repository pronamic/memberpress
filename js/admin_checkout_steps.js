/*
 * Drives the checkout steps editor on the Cart tab of the options page: add,
 * remove and reorder custom steps, keep each field assigned to at most one
 * step, and mirror the server-render "in use elsewhere" state live.
 */
jQuery(function ($) {
  // Wizard toggle: grey out step editor when disabled
  $('#mepr-enable-checkout-wizard').on('change', function () {
    $('#mepr-checkout-steps-editor').toggleClass('mepr-disabled', !this.checked);
  });

  // Expand/collapse field assignment panel
  $(document).on('click', '.mepr-step-toggle-fields', function (e) {
    e.preventDefault();
    var $panel = $(this).closest('.mepr-checkout-step-row').find('.mepr-step-fields-panel');
    var expanded = $(this).attr('aria-expanded') === 'true';
    $(this).attr('aria-expanded', !expanded);
    $panel.toggle();
  });

  // Remove custom step
  $(document).on('click', '.mepr-checkout-step-remove', function (e) {
    e.preventDefault();
    $(this).closest('.mepr-checkout-step-row--custom').remove();
    meprRefreshFieldExclusivity(); // freed fields become available again
  });

  // Sortable step list — only custom rows are sortable; builtins stay fixed
  $('#mepr-checkout-steps-list').sortable({
    items: '> .mepr-checkout-step-row--custom',
    handle: '.mp-icon-drag-target',
    update: function (event, ui) {
      // Renumber name attribute indices on all custom step rows in DOM order
      // so POST data reflects the dragged order, not the original render order.
      $('#mepr-checkout-steps-list').find('.mepr-checkout-step-row--custom').each(function (index) {
        $(this).find('[name^="mepr-checkout-steps["]').each(function () {
          var oldName = $(this).attr('name');
          var newName = oldName.replace(/mepr-checkout-steps\[\d+\]/, 'mepr-checkout-steps[' + index + ']');
          $(this).attr('name', newName);
        });
      });
      meprRefreshFieldExclusivity(); // re-evaluate first-step ownership after reorder
    }
  });

  // Add custom step: clone template, insert before Payment li, set correct index, focus name input
  $('#mepr-add-checkout-step').on('click', function (e) {
    e.preventDefault();
    var template = $('#mepr-new-step-template').html();
    var $newRow = $(template);
    var currentCount = $('#mepr-checkout-steps-list .mepr-checkout-step-row--custom').length;
    var newIdx = currentCount;

    // Set name attributes with the correct index
    $newRow.find('.mepr-step-name-input').attr('name', 'mepr-checkout-steps[' + newIdx + '][label]');
    $newRow.find('.mepr-step-id-hidden').attr('name', 'mepr-checkout-steps[' + newIdx + '][id]');

    // A new step starts blank — give it a unique "Untitled N" once, so assigning a field
    // to it before naming never shows an empty "(in: )" note. Admin can rename freely.
    var nextUntitled = 0;
    $('#mepr-checkout-steps-list .mepr-step-name-input').each(function () {
      var m = /^Untitled (\d+)$/i.exec(($(this).val() || '').trim());
      if (m) { nextUntitled = Math.max(nextUntitled, parseInt(m[1], 10)); }
    });
    var defaultName = 'Untitled ' + (nextUntitled + 1);
    var defaultId   = defaultName.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    $newRow.find('.mepr-step-name-input').val(defaultName);
    $newRow.find('.mepr-step-id-hidden').val(defaultId);
    $newRow.attr('data-step-id', defaultId);

    // Set name attributes on field_keys checkboxes
    $newRow.find('.mepr-step-field-list input[type="checkbox"]').each(function () {
      $(this).attr('name', 'mepr-checkout-steps[' + newIdx + '][field_keys][]');
    });

    // Auto-generate step ID from name input on blur
    $newRow.find('.mepr-step-name-input').on('blur', function () {
      var stepName = $(this).val();
      var stepId = stepName.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
      $(this).closest('li').find('.mepr-step-id-hidden').val(stepId);
      $(this).closest('li').attr('data-step-id', stepId);
    });

    // Insert before the Payment built-in row (always last)
    $('#mepr-checkout-steps-list .mepr-checkout-step-row--builtin[data-step-id="payment"]').before($newRow);

    // Renumber all custom step indices to ensure correct ordering in POST data
    $('#mepr-checkout-steps-list').find('.mepr-checkout-step-row--custom').each(function (index) {
      $(this).find('[name^="mepr-checkout-steps["]').each(function () {
        var oldName = $(this).attr('name');
        var newName = oldName.replace(/mepr-checkout-steps\[\d+\]/, 'mepr-checkout-steps[' + index + ']');
        $(this).attr('name', newName);
      });
    });

    $newRow.find('.mepr-step-name-input').trigger('focus');

    meprRefreshFieldExclusivity(); // disable fields already owned by another step
  });

  // --- One-field-per-step enforcement (live) ---
  // A field assigned to a step is disabled (with an "(in: <step>)" note) in every other
  // step, so the admin can never assign the same field to two steps. Mirrors the
  // server-render guard but runs on every change / add / remove / reorder.
  var meprFieldInLabel  = MeprCheckoutSteps.field_in_label;
  var meprFieldNoLabel  = MeprCheckoutSteps.field_no_label;
  var meprFieldSingular = MeprCheckoutSteps.field_singular;
  var meprFieldPlural   = MeprCheckoutSteps.field_plural;

  function meprRefreshFieldExclusivity() {
    var $rows = $('#mepr-checkout-steps-list .mepr-checkout-step-row--custom');
    var ownerRow = {}, ownerLabel = {};

    // First step (DOM order) with a field checked owns it.
    $rows.each(function () {
      var row   = this;
      var label = ($(row).find('.mepr-step-name-input').val() || '').trim();
      $(row).find('.mepr-step-field-list input[type="checkbox"]:checked').each(function () {
        var key = $(this).val();
        if (!(key in ownerRow)) { ownerRow[key] = row; ownerLabel[key] = label; }
      });
    });

    // Everywhere a field isn't its owner: uncheck, disable, annotate.
    $rows.each(function () {
      var row = this;
      $(row).find('.mepr-step-field-list input[type="checkbox"]').each(function () {
        var $cb = $(this), key = $cb.val(), $label = $cb.closest('label');
        $label.find('.mepr-field-location').remove();
        if (ownerRow[key] && ownerRow[key] !== row) {
          $cb.prop('checked', false).prop('disabled', true);
          var ownerName = (ownerLabel[key] || '').trim() || meprFieldNoLabel;
          // Deep link to the owning step: click expands its panel and scrolls to it.
          var $loc = $('<a href="#" class="mepr-field-location mepr-goto-step"></a>')
            .attr('data-owner-index', $rows.index(ownerRow[key]))
            .text(meprFieldInLabel.replace('%s', ownerName));
          $label.addClass('mepr-field-assigned-elsewhere').append(' ').append($loc);
        } else {
          $cb.prop('disabled', false);
          $label.removeClass('mepr-field-assigned-elsewhere');
        }
      });
      var count = $(row).find('.mepr-step-field-list input[type="checkbox"]:checked').length;
      $(row).find('.mepr-step-field-count').text(count + ' ' + (count === 1 ? meprFieldSingular : meprFieldPlural));
    });
  }

  $(document).on('change', '.mepr-step-field-list input[type="checkbox"]', meprRefreshFieldExclusivity);
  $(document).on('input', '.mepr-step-name-input', meprRefreshFieldExclusivity); // keep "(in: …)" notes current on rename
  meprRefreshFieldExclusivity();

  // Deep link: clicking an "(in: <step>)" note expands that step and scrolls to it.
  $(document).on('click', '.mepr-goto-step', function (e) {
    e.preventDefault();
    var idx  = parseInt($(this).attr('data-owner-index'), 10);
    var $row = $('#mepr-checkout-steps-list .mepr-checkout-step-row--custom').eq(idx);
    if (!$row.length) { return; }

    $row.find('.mepr-step-toggle-fields').attr('aria-expanded', 'true');
    $row.find('.mepr-step-fields-panel').show();

    if ($row[0].scrollIntoView) {
      $row[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    // Brief highlight so it's obvious which step we landed on.
    $row.addClass('mepr-step-flash');
    setTimeout(function () { $row.removeClass('mepr-step-flash'); }, 1500);
  });
});
