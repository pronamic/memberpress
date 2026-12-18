/**
 * Decides which billing fields Stripe's SEPA Direct Debit form hides, and builds
 * the billing details sent when the payment is confirmed.
 *
 * When the MemberPress form holds the member's email or address, Stripe's SEPA
 * form does not ask for it again: the field is set to 'never' and MemberPress's
 * value is sent at confirm. Every other payment method keeps Stripe's fields.
 *
 * The address source comes from the server (MeprStripeAddressSource):
 * 'required' hides SEPA's address from the start, 'optional' hides it once the
 * address is complete, and 'none' keeps it. A Payment Element whose payment
 * method types, also from the server, do not include SEPA gets no fields option.
 */
(function (root) {
  const MAIN_LINES = ['line1', 'city', 'country', 'postal_code'],
        ADDRESS_KEYS = ['line1', 'line2', 'city', 'state', 'postal_code', 'country'],
        // MemberPress's address inputs, by Stripe address key, after the 'mepr-' (visible) or 'card-' (saved,
        // hidden) prefix.
        ADDRESS_INPUTS = {
          line1: 'address-one',
          line2: 'address-two',
          city: 'address-city',
          country: 'address-country',
          state: 'address-state',
          postal_code: 'address-zip'
        };

  /**
   * Trim a value, treating anything but a string as blank.
   *
   * @param  {*} value
   * @return {string}
   */
  function trim(value) {
    return typeof value === 'string' ? value.trim() : '';
  }

  /**
   * Whether a Payment Element's payment method types include SEPA Direct Debit.
   *
   * @param  {string[]|undefined} types The payment method types the server gave the element.
   * @return {boolean}
   */
  function offersSepa(types) {
    return Array.isArray(types) && types.indexOf('sepa_debit') !== -1;
  }

  /**
   * Whether an address has every line a complete address needs: line 1, city,
   * country and postal code, which is what Stripe needs for an IBAN from outside
   * the European Economic Area.
   *
   * @param  {object|null} address
   * @return {boolean}
   */
  function isComplete(address) {
    if (!address || typeof address !== 'object') {
      return false;
    }

    for (let i = 0; i < MAIN_LINES.length; i++) {
      if (trim(address[MAIN_LINES[i]]) === '') {
        return false;
      }
    }

    return true;
  }

  /**
   * Whether a form has the inputs for the address lines a complete address needs.
   *
   * @param  {function(string): boolean} hasInput Says whether the form has the input for an address key
   *                                              ('line1', 'city', 'country' or 'postal_code').
   * @return {boolean}
   */
  function hasAddressInputs(hasInput) {
    return MAIN_LINES.every(hasInput);
  }

  /**
   * Which of SEPA's fields Stripe hides.
   *
   * @param  {string}  source           The address source: 'required', 'optional' or 'none'.
   * @param  {object}  address          The address in the MemberPress form.
   * @param  {boolean} hasEmail         Whether the form holds the member's email.
   * @param  {boolean} addressInputs    Whether the form has the line 1, city, country and postal code inputs.
   * @return {{email: boolean, address: boolean}}
   */
  function hidden(source, address, hasEmail, addressInputs) {
    let hideAddress = false;

    if (addressInputs) {
      hideAddress = source === 'required' || (source === 'optional' && isComplete(address));
    }

    return {
      email: !!hasEmail,
      address: hideAddress
    };
  }

  /**
   * The Payment Element's fields option for a hidden state.
   *
   * @param  {{email: boolean, address: boolean}} state
   * @return {object}
   */
  function fields(state) {
    return {
      sepa_debit: {
        billingDetails: {
          email: state.email ? 'never' : 'auto',
          address: state.address ? 'never' : 'auto'
        }
      }
    };
  }

  /**
   * Apply a new hidden state to a Payment Element.
   *
   * @param  {object} paymentElement The Payment Element.
   * @param  {{email: boolean, address: boolean}} current The state the element has.
   * @param  {{email: boolean, address: boolean}} next    The state it should have.
   * @return {boolean} Whether a hidden field was revealed, which the member has not seen yet.
   */
  function sync(paymentElement, current, next) {
    if (current.email === next.email && current.address === next.address) {
      return false;
    }

    paymentElement.update({fields: fields(next)});

    return (current.email && !next.email) || (current.address && !next.address);
  }

  /**
   * The billing details a Payment Element is prefilled with.
   *
   * Stripe applies the prefill when a payment method's form first renders and
   * keeps every value it was given, including one its form does not show. SEPA's
   * form has no state field, so an element offering SEPA is never seeded with a
   * state, which would otherwise end up on the payment method beside the address
   * the member types. Other elements keep the state.
   *
   * @param  {object}             details The billing details read from the form.
   * @param  {string[]|undefined} types   The payment method types the server gave the element.
   * @return {object} A copy of the details, or the details themselves when nothing is left out.
   */
  function forPrefill(details, types) {
    if (!offersSepa(types) || !details.address) {
      return details;
    }

    const address = Object.assign({}, details.address);

    delete address.state;

    return Object.assign({}, details, {address});
  }

  /**
   * The billing details sent at confirm, trimmed.
   *
   * SEPA with its address hidden sends all six address keys, blanks as empty
   * strings. SEPA with Stripe's address shown sends no address, so Stripe's
   * block is the whole address. Every other type sends only the filled keys,
   * since Stripe's own fields supply the rest. A blank email or name is left out.
   *
   * @param  {object}      details           The billing details read from the form.
   * @param  {string|null} type              The selected payment method type.
   * @param  {boolean}     sepaAddressHidden Whether SEPA's address is hidden.
   * @return {object}
   */
  function forConfirm(details, type, sepaAddressHidden) {
    const result = {},
          address = details.address || {},
          email = trim(details.email),
          name = trim(details.name),
          isSepa = type === 'sepa_debit';

    if (email !== '') {
      result.email = email;
    }

    if (name !== '') {
      result.name = name;
    }

    if (isSepa && !sepaAddressHidden) {
      return result;
    }

    result.address = {};

    for (let i = 0; i < ADDRESS_KEYS.length; i++) {
      const key = ADDRESS_KEYS[i],
            value = trim(address[key]);

      // A SEPA address reaching this point is hidden, so every key is sent.
      if (isSepa || value !== '') {
        result.address[key] = value;
      }
    }

    return result;
  }

  /**
   * The hidden values that are blank.
   *
   * @param  {object} details The billing details read from the form.
   * @param  {{email: boolean, address: boolean}} checks Which values to check.
   * @return {string[]} 'email' and/or 'address'.
   */
  function missing(details, checks) {
    const result = [];

    if (checks.email && trim(details.email) === '') {
      result.push('email');
    }

    if (checks.address && !isComplete(details.address)) {
      result.push('address');
    }

    return result;
  }

  /**
   * The check run when a form is submitted, before anything is sent.
   *
   * The Payment Element is brought in line with the form. When SEPA is the selected payment method, a field
   * revealed now has not been seen by the member, so the submit stops for them to check it; and a hidden
   * value the server does not validate in this request must be present, or Stripe.js would reject the payment
   * after the server step has run.
   *
   * @param  {object} paymentElement The Payment Element.
   * @param  {{email: boolean, address: boolean}} current The hidden state the element has.
   * @param  {{email: boolean, address: boolean}} next    The hidden state the form calls for.
   * @param  {string|null} type    The selected payment method type.
   * @param  {object}      details The billing details read from the form.
   * @param  {{email: boolean, address: boolean}} unvalidated Which values the server does not validate.
   * @return {{state: string, missing: string[]}} The state is 'ok', 'revealed' or 'missing'.
   */
  function check(paymentElement, current, next, type, details, unvalidated) {
    const revealed = sync(paymentElement, current, next);

    if (type !== 'sepa_debit') {
      return {state: 'ok', missing: []};
    }

    if (revealed) {
      return {state: 'revealed', missing: []};
    }

    const blank = missing(details, {
      email: next.email && unvalidated.email,
      address: next.address && unvalidated.address
    });

    return {state: blank.length ? 'missing' : 'ok', missing: blank};
  }

  root.MeprStripeBillingDetails = {
    ADDRESS_INPUTS: ADDRESS_INPUTS,
    offersSepa: offersSepa,
    isComplete: isComplete,
    hasAddressInputs: hasAddressInputs,
    hidden: hidden,
    fields: fields,
    sync: sync,
    forPrefill: forPrefill,
    forConfirm: forConfirm,
    missing: missing,
    check: check
  };
})(window);
