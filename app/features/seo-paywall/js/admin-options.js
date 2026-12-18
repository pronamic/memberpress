/* global jQuery */
jQuery(function($) {
  const $authorizeSeoViews = $('#mepr-authorize-seo-views');
  const $noindexArea = $('#mepr-seo-noindex-area');
  const $paywallEnabled = $('#mepr-paywall-enabled');
  const $paywallOptionsArea = $('#mepr-paywall-options-area');

  // Block Search Engines only applies while search engines are not authorized.
  $noindexArea.toggle(!$authorizeSeoViews.is(':checked'));
  $authorizeSeoViews.on('change', function() {
    $noindexArea.stop(true, true)[this.checked ? 'slideUp' : 'slideDown']('fast');
  });

  // The free views count only applies while the PayWall is on.
  $paywallOptionsArea.toggle($paywallEnabled.is(':checked'));
  $paywallEnabled.on('change', function() {
    $paywallOptionsArea.stop(true, true)[this.checked ? 'slideDown' : 'slideUp']('fast');
  });
});
