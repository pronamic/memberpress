/* global jQuery */
jQuery(function($) {
  const $list = $('#who-can-purchase-list');
  const template = document.getElementById('mepr-who-can-purchase-template');

  // Shows a rule's membership choices only when the rule is for Members.
  function syncUserType($rule) {
    const forMembers = $rule.find('select.user_types_dropdown').val() === 'members';

    $rule.find('span.mepr-who-memberships').toggleClass('mepr-hidden', !forMembers);
  }

  // The membership choices that apply only to a current subscription, as the select lists them.
  function currentOnlyChoices($membership) {
    return String($membership.attr('data-current-only') || '').split(' ');
  }

  // Hides the choices that apply only to a current subscription when the rule asks who had a membership.
  function syncPurchaseType($rule) {
    const had = $rule.find('select.purchase_type_dropdown').val() === 'had';
    const $membership = $rule.find('select.who_can_purchase_product');
    const currentOnly = currentOnlyChoices($membership);

    $membership.find('option').each(function() {
      if (currentOnly.includes(this.value)) {
        $(this).toggle(!had);
      }
    });

    return had;
  }

  $list.children('li').each(function() {
    syncPurchaseType($(this));
  });

  $list.sortable();

  $list.on('change', 'select.user_types_dropdown', function() {
    syncUserType($(this).closest('li'));
  });

  // Switching a rule to who had moves it off a hidden choice to "any product".
  $list.on('change', 'select.purchase_type_dropdown', function() {
    const $rule = $(this).closest('li');
    const $membership = $rule.find('select.who_can_purchase_product');

    if (syncPurchaseType($rule) && currentOnlyChoices($membership).includes($membership.val())) {
      $membership.val('anything');
    }
  });

  $list.on('click', 'a.remove-who-can-purchase-rule', function(e) {
    e.preventDefault();
    $(this).closest('li').remove();
  });

  $('a.add-new-who').on('click', function(e) {
    e.preventDefault();
    $list.append($(template.content.querySelector('li').cloneNode(true)));
  });
});
