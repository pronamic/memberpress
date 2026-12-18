// Custom URI rules have no Unauthorized Access settings: their URLs redirect.
(function($) {
  $(document).on('change', '#_mepr_rules_type', function() {
    $('#memberpress-rule-unauth').toggle($(this).val() !== 'custom');
  });

  $(function() {
    if ($('#_mepr_rules_type').val() === 'custom') {
      $('#memberpress-rule-unauth').hide();
    }
  });
})(jQuery);
