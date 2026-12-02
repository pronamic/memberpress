(function() {
  'use strict';

  function init() {
    var switcher = document.querySelector('.mepr-currency-switcher');
    if (!switcher) return;

    var trigger = switcher.querySelector('.mepr-currency-switcher__trigger');
    var dropdown = switcher.querySelector('.mepr-currency-switcher__dropdown');

    if (!trigger || !dropdown) return;

    var config = window.meprCurrencySwitcher || {};
    var ajaxUrl = config.ajaxUrl || '';
    var nonce = config.nonce || '';
    var cookiePath = config.cookiePath || '/';

    // Toggle dropdown.
    trigger.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      dropdown.style.display = dropdown.style.display === 'none' ? 'block' : 'none';
    });

    // Close on outside click.
    document.addEventListener('click', function() {
      dropdown.style.display = 'none';
    });

    // Currency selection.
    var options = switcher.querySelectorAll('.mepr-currency-switcher__option');
    for (var i = 0; i < options.length; i++) {
      options[i].addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();

        var code = this.getAttribute('data-currency');

        // Set cookie directly for immediate effect.
        document.cookie = 'mepr_currency=' + code + ';path=' + cookiePath + ';max-age=2592000;SameSite=Lax';

        // Fire AJAX to sync server session, then reload.
        if (ajaxUrl && nonce) {
          var xhr = new XMLHttpRequest();
          xhr.open('POST', ajaxUrl);
          xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
          xhr.onload = function() { window.location.reload(); };
          xhr.onerror = function() { window.location.reload(); };
          xhr.send('action=mepr_currency_set&currency=' + encodeURIComponent(code) + '&_wpnonce=' + encodeURIComponent(nonce));
        } else {
          // Fallback: just reload with cookie set.
          window.location.reload();
        }
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
