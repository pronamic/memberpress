if (typeof meprTel === 'undefined') {
  var meprTel = {};
}
if (typeof meprTel.i18n === 'undefined') {
  meprTel.i18n = {
    countryChangedTo: 'Country changed to',
    countryCode: 'country code',
    phoneNumberInput: 'Phone number input',
    noSearchResults: 'No results found',
    oneSearchResult: '1 result found',
    searchResults: '%s results found'
  };
}
if (typeof meprTel.uiTranslations === 'undefined') {
  meprTel.uiTranslations = {
    selectedCountryAriaLabel: 'Change country for phone number, currently selected ${countryName} (${dialCode})',
    noCountrySelected: 'Select country for phone number',
    countryListAriaLabel: 'List of countries',
    searchPlaceholder: 'Search',
    clearSearchAriaLabel: 'Clear search',
    searchEmptyState: 'No results found'
  };
}

function meprGetTelephoneNumber(input) {
  if (!input || !window.intlTelInput || typeof window.intlTelInput.getInstance !== 'function') {
    return input ? input.value : '';
  }

  var iti = window.intlTelInput.getInstance(input);
  var telephoneNumber = iti && typeof iti.getNumber === 'function' ? iti.getNumber() : '';

  return telephoneNumber || input.value;
}

function meprGetSearchSummaryAria(resultCount) {
  if (resultCount === 0) {
    return meprTel.i18n.noSearchResults;
  }

  if (resultCount === 1) {
    return meprTel.i18n.oneSearchResult;
  }

  return meprTel.i18n.searchResults.replace('%s', resultCount);
}

var telInputs = document.querySelectorAll(".mepr-tel-input");
telInputs.forEach(input => {
  var iti = window.intlTelInput(input, {
    separateDialCode: true,
    strictMode: false,
    initialCountry: meprTel.defaultCountry,
    onlyCountries: meprTel.onlyCountries ? meprTel.onlyCountries : [],
    uiTranslations: Object.assign({}, meprTel.uiTranslations, {
      searchSummaryAria: meprGetSearchSummaryAria
    })
  });

  adjustPadding(input); // On load
  input.addEventListener('countrychange', () => adjustPadding(input)); // On country change
  input.addEventListener('keyup', () => adjustPadding(input)); // To fix padding conflict with WPForms

  // Fix accessibility issues with the intl-tel-input library - apply after initialization
  enhanceAccessibility(input, iti);
});

function enhanceAccessibility(input, iti) {
  // Add a delay to ensure intl-tel-input has finished initialization.
  setTimeout(function() {
    try {
      enhancePhoneInput(input);
      setupLiveRegion(input, iti);
    } catch (e) {
      console.warn('MemberPress phone accessibility: Error enhancing accessibility', e);
    }
  }, 200);
}

function enhancePhoneInput(input) {
  if (input && input.setAttribute) {
    if (!input.getAttribute('role')) {
      input.setAttribute('role', 'textbox');
    }

    // Add aria-label if not already present
    if (!input.getAttribute('aria-label') && !input.getAttribute('aria-labelledby')) {
      input.setAttribute('aria-label', meprTel.i18n.phoneNumberInput);
    }
  }
}

/*
 * Tracks the countrychange handler bound to each input so setupLiveRegion() can remove the
 * actual prior listener instead of a freshly-constructed reference that was never registered.
 */
var meprTelCountryChangeHandlers = new WeakMap();

function setupLiveRegion(input, iti) {
  // Add live region for country code announcements
  var liveRegion = document.getElementById('phone-country-live-region');
  if (!liveRegion) {
    liveRegion = document.createElement('div');
    liveRegion.id = 'phone-country-live-region';
    liveRegion.setAttribute('aria-live', 'polite');
    liveRegion.setAttribute('aria-atomic', 'true');
    liveRegion.style.position = 'absolute';
    liveRegion.style.left = '-10000px';
    liveRegion.style.width = '1px';
    liveRegion.style.height = '1px';
    liveRegion.style.overflow = 'hidden';
    document.body.appendChild(liveRegion);
  }

  /*
   * Remove the listener actually bound by a prior call, if any, so re-running this
   * function for the same input (e.g. a reopened modal) never accumulates listeners
   */
  var previousHandler = meprTelCountryChangeHandlers.get(input);
  if (previousHandler) {
    input.removeEventListener('countrychange', previousHandler);
  }

  var countryChangeHandler = function() {
    try {
      var selectedCountryData = iti.getSelectedCountryData();
      if (selectedCountryData && liveRegion) {
        liveRegion.textContent = meprTel.i18n.countryChangedTo + ' ' + selectedCountryData.name +
                                 ', ' + meprTel.i18n.countryCode + ' ' + selectedCountryData.dialCode;
      }
    } catch (e) {
      // Silently handle errors
    }
  };

  input.addEventListener('countrychange', countryChangeHandler);
  meprTelCountryChangeHandlers.set(input, countryChangeHandler);
}

function adjustPadding(input) {
  var flagContainer = input.parentElement.querySelector('.iti__country-container');

  if (!flagContainer) {
    return;
  }

  var flagWidth = window.getComputedStyle(flagContainer).getPropertyValue('width'),
      adjustedWidth = `${parseInt(flagWidth) + 10}px`;

  // Check if body has RTL class
  if (document.body.classList.contains('rtl')) {
    input.style.setProperty('padding-left', '10px', 'important');
    input.style.setProperty('padding-right', adjustedWidth, 'important');
  } else {
    input.style.setProperty('padding-left', adjustedWidth, 'important');
  }
}

// Handle phone field padding on ReadyLaunch Account
document.querySelectorAll('.mepr-profile-details__button').forEach(button => {
  button.addEventListener('click', () => {
    setTimeout(() => {
      telInputs.forEach(input => {
        adjustPadding(input);
        // Re-apply accessibility enhancements for dynamically loaded forms
        var iti = window.intlTelInput.getInstance(input);
        if (iti) {
          enhanceAccessibility(input, iti);
        }
      });
    }, 100); // Delay until open modal
  });
});
