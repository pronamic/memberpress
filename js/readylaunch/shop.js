/**
 * MemberPress ReadyLaunch — Shop Page JavaScript
 *
 * Handles:
 *  1. AJAX Add to Cart with "Added to Cart" modal
 *  2. Tab-style product type navigation
 *  3. Sort dropdown
 *  4. Search bar with Enter key
 *  5. Pagination via AJAX
 *
 * Depends on: MeprShop localized object (ajax_url, nonce, cart_url, checkout_url, i18n)
 * Enqueued by: MeprReadyLaunchCtrl::add_template_scripts('shop')
 */
(function ($) {
  'use strict';

  if (typeof MeprShop === 'undefined') {
    return;
  }

  /* -------------------------------------------------------------------------
     Helper: Toast notification (for errors only)
  ------------------------------------------------------------------------- */
  var toastTimer;
  var modalPreviousFocus = null;

  function shopI18n(key, fallback) {
    return (MeprShop.i18n && MeprShop.i18n[key]) ? MeprShop.i18n[key] : fallback;
  }

  function sprintfS(template, value) {
    return String(template || '').replace('%s', value);
  }

  function announceStatus(message) {
    var $region = $('#mepr-shop-a11y-status');
    if (!$region.length) {
      $region = $('<span>', { id: 'mepr-shop-a11y-status', class: 'mepr-shop-a11y-status', 'aria-live': 'polite' }).appendTo('body');
    }
    $region.text(message);
  }

  function atcProductName($btn, $context) {
    var name = $btn.attr('data-product-name');
    if (name) {
      return name;
    }
    if ($context && $context.length) {
      return $context.find('.mepr-shop-card__title a, .mepr-shop-card__title, .mepr-product-page__title').first().text().trim();
    }
    return '';
  }

  function showToast(message) {
    // Reuse a single toast and reset its timer so rapid re-triggers show for the
    // full duration (consistent timing) instead of stacking or hiding early.
    var $toast = $('#mepr-shop-toast');
    if (!$toast.length) {
      $toast = $('<div class="mepr-toast" id="mepr-shop-toast" role="alert"></div>');
      $('body').append($toast);
    }
    $toast.stop(true, true).show().text(message);
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () {
      $toast.fadeOut(300, function () { $toast.remove(); });
    }, 5000);
  }

  /* -------------------------------------------------------------------------
     Helper: in-card add-to-cart message (Figma toast shape; severity = error|warning)
  ------------------------------------------------------------------------- */
  function clearCardMessage($context) {
    if ($context && $context.length) {
      var t = $context.data('atc-msg-timer');
      if (t) { clearTimeout(t); $context.removeData('atc-msg-timer'); }
      $context.find('.mepr-shop-card__atc-message').stop(true, true).remove();
    }
  }

  function cardMessageIconSvg() {
    return '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">' +
      '<path d="M12 3.5L2.5 20h19L12 3.5z" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round" fill="none"/>' +
      '<path d="M12 10v4.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>' +
      '<circle cx="12" cy="17.5" r="1" fill="currentColor"/>' +
      '</svg>';
  }

  function showCardMessage($context, $btn, message, severity) {
    // Fall back to the toast if we have no usable context to anchor the message in.
    if (!$context || !$context.length) {
      showToast(message);
      return;
    }

    severity = severity === 'warning' ? 'warning' : 'error';

    // Reuse a single message element and reset its hide timer so rapid re-triggers
    // always display for the full duration (consistent timing) instead of being cut
    // short by the next click or hidden early by an orphaned timer.
    var prevTimer = $context.data('atc-msg-timer');
    if (prevTimer) { clearTimeout(prevTimer); }

    var $msg = $context.find('.mepr-shop-card__atc-message').first();
    if (!$msg.length) {
      $msg = $(
        '<div class="mepr-shop-card__atc-message" role="alert">' +
          '<span class="mepr-shop-card__atc-message__icon"></span>' +
          '<span class="mepr-shop-card__atc-message__text"></span>' +
        '</div>'
      );

      // Overlay the message centered on the card image; on a product page, right after the button.
      var $imageWrap = $context.find('.mepr-shop-card__image-wrap').first();
      if ($imageWrap.length) {
        $imageWrap.append($msg);
      } else if ($btn && $btn.length) {
        $btn.after($msg);
      } else {
        $context.append($msg);
      }
    }

    $msg
      .removeClass('mepr-shop-card__atc-message--error mepr-shop-card__atc-message--warning')
      .addClass('mepr-shop-card__atc-message--' + severity);
    $msg.find('.mepr-shop-card__atc-message__icon').html(cardMessageIconSvg());
    $msg.find('.mepr-shop-card__atc-message__text').text(message);
    $msg.stop(true, true).show();

    var timer = setTimeout(function () {
      $msg.fadeOut(300, function () { $msg.remove(); });
      $context.removeData('atc-msg-timer');
    }, 3000);
    $context.data('atc-msg-timer', timer);
  }

  /* -------------------------------------------------------------------------
     Helper: Show/hide AJAX loading overlay
  ------------------------------------------------------------------------- */
  function showGridLoading() {
    // Clear prior results announcement so loading + results don't compete.
    $('#mepr-shop-results-status').text('');

    var $overlay = $('#mepr-shop-loading');
    if ($overlay.length) {
      $overlay.show().attr('aria-hidden', 'false');
      $overlay.find('.mepr-shop-sr-only').removeAttr('aria-hidden');
    }
    $('#mepr-shop-wrap').attr('aria-busy', 'true');
  }

  function hideGridLoading() {
    var $overlay = $('#mepr-shop-loading');
    if ($overlay.length) {
      // Hide + clear loading live text before results announce so SRs don't stick.
      $overlay.hide().attr('aria-hidden', 'true');
      $overlay.find('.mepr-shop-sr-only').attr('aria-hidden', 'true');
    }
    $('#mepr-shop-wrap').removeAttr('aria-busy');
  }

  /* -------------------------------------------------------------------------
     Helper: Announce filter/sort/search/pagination result counts (a11y)
  ------------------------------------------------------------------------- */
  function sprintfD(template, value) {
    return String(template || '').replace('%d', value);
  }

  function resultsCountMessage(total) {
    total = parseInt(total, 10);
    if (isNaN(total) || total < 0) {
      total = 0;
    }
    if (total === 0) {
      return shopI18n('no_products_found', 'No products found.');
    }
    if (total === 1) {
      return sprintfD(shopI18n('products_found_one', '%d product found'), total);
    }
    return sprintfD(shopI18n('products_found_many', '%d products found'), total);
  }

  function announceFilterResults(total) {
    var message = resultsCountMessage(total);
    var $status = $('#mepr-shop-results-status');
    if (!$status.length) {
      $status = $('<div id="mepr-shop-results-status" class="mepr-shop-sr-only" role="status" aria-live="polite" aria-atomic="true"></div>');
      $('#mepr-shop-wrap').append($status);
    }
    // Clear then set so identical consecutive counts still announce.
    $status.text('');
    window.setTimeout(function () {
      $status.text(message);
    }, 50);
  }

  function updateResultsCount(total) {
    var searchVal = $('#mepr-shop-search').val() || '';
    var productType = $('.mepr-shop-tab--active').data('type') || '';
    var hasActiveFilter = !!(String(searchVal).trim() || productType);
    var $count = $('.mepr-shop-results-count');

    total = parseInt(total, 10);
    if (isNaN(total) || total < 0) {
      total = 0;
    }

    // Match page.php: visible count only when filters are active and results exist.
    if (hasActiveFilter && total > 0) {
      var message = resultsCountMessage(total);
      if ($count.length) {
        $count.text(message).show();
      } else {
        $('<p class="mepr-shop-results-count"></p>')
          .text(message)
          .insertBefore('#mepr-shop-grid');
      }
    } else if ($count.length) {
      $count.remove();
    }
  }

  /* -------------------------------------------------------------------------
     Helper: "Added to Cart" modal (Figma Added-to-Cart shell)
  ------------------------------------------------------------------------- */
  function showAddedModal(productName, thumbHtml, cartCount, cartSubtotal) {
    // Remove any existing modal.
    $('.mepr-cart-modal-overlay').remove();

    var checkoutUrl = MeprShop.checkout_url || '#';

    // Label only (count); the amount is rendered once in the styled subtotal-price span below.
    // Strip %total% defensively so an older cached string can't leak a raw placeholder or a
    // duplicate amount into the label.
    var subtotalText = shopI18n('cart_subtotal', 'Cart subtotal (%count% items):')
      .replace('%count%', cartCount)
      .replace('%total%', '')
      .trim();

    // Figma: checkout CTA has no item count in the label.
    var checkoutLabel = shopI18n('proceed_to_checkout', 'Proceed to Checkout');

    // Flat rounded frame; show product thumb when available, else placeholder bg only.
    var thumbContent = thumbHtml || '';

    var closeLabel = shopI18n('close', 'Close');

    // Prices come formatted from the server. Without one, omit the whole line: the label on
    // its own reads as a broken total, and inventing a symbol here would contradict the page.
    var subtotalHtml = cartSubtotal
      ? '<span class="mepr-cart-modal__subtotal-label">' + subtotalText + '</span> ' +
        '<span class="mepr-cart-modal__subtotal-price">' + cartSubtotal + '</span>'
      : '';

    modalPreviousFocus = document.activeElement;

    var html =
      '<div class="mepr-cart-modal-overlay">' +
        '<div class="mepr-cart-modal" role="dialog" aria-modal="true" aria-labelledby="mepr-cart-modal-title">' +
          '<button type="button" class="mepr-cart-modal__close mepr-ds-modal__close" aria-label="' + closeLabel.replace(/"/g, '&quot;') + '">' +
            '<span aria-hidden="true">&times;</span>' +
          '</button>' +
          '<div class="mepr-cart-modal__header">' +
            '<span class="mepr-cart-modal__check" aria-hidden="true">' +
              '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><polyline points="20 6 9 17 4 12"/></svg>' +
            '</span>' +
            '<h3 id="mepr-cart-modal-title" class="mepr-cart-modal__title">' + shopI18n('added_to_cart', 'Added to Cart') + '</h3>' +
          '</div>' +
          '<div class="mepr-cart-modal__body">' +
            '<div class="mepr-cart-modal__thumb" aria-hidden="true">' + thumbContent + '</div>' +
            '<div class="mepr-cart-modal__info">' +
              subtotalHtml +
            '</div>' +
          '</div>' +
          '<div class="mepr-cart-modal__actions">' +
            '<button type="button" class="mepr-cart-modal__continue">' + shopI18n('continue_shopping', 'Continue Shopping') + '</button>' +
            '<a href="' + checkoutUrl + '" class="mepr-cart-modal__checkout">' + checkoutLabel + '</a>' +
          '</div>' +
        '</div>' +
      '</div>';

    $('body').append(html);

    var $closeBtn = $('.mepr-cart-modal__close').first();
    if ($closeBtn.length) {
      $closeBtn.trigger('focus');
    }

    // Close handlers.
    $(document).on('click.meprModal', '.mepr-cart-modal__close, .mepr-cart-modal__continue', function () {
      closeModal();
    });

    $(document).on('click.meprModal', '.mepr-cart-modal-overlay', function (e) {
      if ($(e.target).hasClass('mepr-cart-modal-overlay')) {
        closeModal();
      }
    });

    $(document).on('keydown.meprModal', function (e) {
      if (e.key === 'Escape') {
        closeModal();
      }
    });
  }

  function closeModal() {
    $('.mepr-cart-modal-overlay').fadeOut(150, function () {
      $(this).remove();
    });
    $(document).off('.meprModal');
    if (modalPreviousFocus && typeof modalPreviousFocus.focus === 'function') {
      modalPreviousFocus.focus();
    }
    modalPreviousFocus = null;
  }

  /* -------------------------------------------------------------------------
     Helper: paint ATC in-cart / available state (button label + companion qty only).
     Does not touch View Details or other non-ATC controls.
  ------------------------------------------------------------------------- */
  function setAtcInCartState($btn, inCart) {
    if (!$btn || !$btn.length || !$btn.hasClass('mepr-add-to-cart')) {
      return;
    }

    var $context = $btn.closest('.mepr-shop-card, .mepr-product-page');
    var $qtyInput = $context.find('.mepr-shop-qty');
    var productName = atcProductName($btn, $context);

    if (inCart) {
      $btn.addClass('--in-cart').text(shopI18n('in_cart', 'In Cart'));
      $qtyInput.prop('disabled', true);
      $context.find('.mepr-shop-stepper__btn').prop('disabled', true);
      if (productName) {
        $btn.attr('aria-label', sprintfS(shopI18n('in_cart_named', '"%s" is in your cart'), productName));
      }
    } else {
      $btn.removeClass('--in-cart').text(shopI18n('add_to_cart', 'Add To Cart'));
      $qtyInput.prop('disabled', false);
      if ($qtyInput.length) {
        var min = parseInt($qtyInput.attr('min'), 10);
        if (isNaN(min)) {
          min = 1;
        }
        $qtyInput.val(min);
        syncStepperButtons($qtyInput);
      }
      if (productName) {
        $btn.attr('aria-label', sprintfS(shopI18n('add_to_cart_named', 'Add "%s" to cart'), productName));
      }
    }
  }

  function clearInCartForProduct(productId) {
    if (!productId) {
      return;
    }
    // Same-group replace only: reset ATC for the product that left the cart.
    $('.mepr-add-to-cart[data-product-id="' + productId + '"]').each(function () {
      setAtcInCartState($(this), false);
    });
  }

  /* -------------------------------------------------------------------------
     1. Add to Cart
     Extension points for add-ons:
       MeprShop._giftableHandler       — function($btn, productId, $card, proceed)
                                         intercepts ATC on cards with data-giftable="1".
                                         Call proceed(extraPostData) to continue.
       MeprShop._addToCartCollectors   — array of functions($btn, productId, $context)
                                         each returns an object merged into POST data.
  ------------------------------------------------------------------------- */
  function doAddToCart($btn, productId, $context, extraData) {
    var $card        = $context.hasClass('mepr-shop-card') ? $context : $();
    var $productPage = $context.hasClass('mepr-product-page') ? $context : $();

    // Grab thumbnail HTML for the "Added to Cart" modal.
    var thumbHtml = '';
    var $img;
    if ($card.length) {
      $img = $card.find('.mepr-shop-card__image img');
      thumbHtml = $img.length ? '<img src="' + $img.attr('src') + '" alt="">' : '';
    } else if ($productPage.length) {
      $img = $productPage.find('.mepr-product-page__image-wrap img');
      thumbHtml = $img.length ? '<img src="' + $img.attr('src') + '" alt="">' : '';
    }

    // Qty: from qty input in current context.
    var $qtyInput = $context.find('.mepr-shop-qty');
    var qty = $qtyInput.length ? Math.max(1, parseInt($qtyInput.val(), 10) || 1) : 1;

    // Loading state.
    $btn.addClass('--loading').attr('aria-busy', 'true');
    var originalHtml = $btn.html();
    $btn.text(shopI18n('adding', 'Adding...'));

    var postData = $.extend(
      { action: 'mepr_cart_add', nonce: MeprShop.nonce, product_id: productId, qty: qty },
      extraData || {}
    );

    var errorGeneric = shopI18n('error_generic', 'An error occurred. Please try again.');

    $.post(
      MeprShop.ajax_url,
      postData,
      function (response) {
        $btn.removeClass('--loading').removeAttr('aria-busy');

        if (response && response.success) {
          clearCardMessage($context);

          // Add-on redirect — if response carries redirect_url, go there instead of modal.
          if (response.data && response.data.redirect_url) {
            window.location.href = response.data.redirect_url;
            return;
          }

          // Same-group replace: reset the replaced-out product's ATC (not View Details).
          if (response.data && response.data.action === 'replaced' && response.data.replaced_product_id) {
            clearInCartForProduct(response.data.replaced_product_id);
          }

          // Newly added / kept product stays In Cart.
          setAtcInCartState($btn, true);

          // Keep overlay visible (harmless if already persistent in P1 layout).
          $btn.closest('.mepr-shop-card__overlay').css('transform', 'translateY(0)');

          // Update mini-cart badge count + accessible name on the header cart icon.
          var cartCount = response.data && response.data.cart_count;
          if (cartCount !== undefined) {
            var $badge = $('#mepr-cart-badge');
            if ($badge.length) {
              $badge.text(cartCount).show();
            }
            var $cartLink = $('#mepr-cart-icon-link');
            if ($cartLink.length) {
              var n = parseInt(cartCount, 10);
              if (isNaN(n) || n < 0) { n = 0; }
              var emptyTpl = $cartLink.attr('data-label-empty') || 'Shopping cart';
              var oneTpl   = $cartLink.attr('data-label-one') || 'Shopping cart, %d item';
              var manyTpl  = $cartLink.attr('data-label-many') || 'Shopping cart, %d items';
              var label    = n === 0 ? emptyTpl : (n === 1 ? oneTpl : manyTpl).replace('%d', n);
              $cartLink.attr('aria-label', label);
            }
          }

          // Server-formatted only: inventing a symbol here would contradict the page.
          var subtotalDisplay = response.data.cart_subtotal_formatted || '';
          var productName = atcProductName($btn, $context);

          showAddedModal(productName, thumbHtml, cartCount || 1, subtotalDisplay);
        } else {
          $btn.html(originalHtml);
          var errorMsg = (response && response.data && response.data.message)
            ? response.data.message
            : errorGeneric;
          showCardMessage($context, $btn, errorMsg);
        }
      }
    ).fail(function () {
      $btn.removeClass('--loading').removeAttr('aria-busy').html(originalHtml);
      showCardMessage($context, $btn, errorGeneric);
    });
  }

  /* -------------------------------------------------------------------------
     Quantity stepper (− / +) — updates .mepr-shop-qty; respects min/max/disabled
  ------------------------------------------------------------------------- */
  function syncStepperButtons($input) {
    if (!$input || !$input.length) {
      return;
    }

    var $stepper = $input.closest('.mepr-shop-stepper');
    if (!$stepper.length) {
      return;
    }

    var disabled = $input.is(':disabled');
    var val = parseInt($input.val(), 10);
    if (isNaN(val)) {
      val = 1;
    }

    var min = parseInt($input.attr('min'), 10);
    if (isNaN(min)) {
      min = 1;
    }

    var maxAttr = $input.attr('max');
    var max = (maxAttr !== undefined && maxAttr !== '') ? parseInt(maxAttr, 10) : NaN;

    $stepper.find('.mepr-shop-stepper__minus').prop('disabled', disabled || val <= min);
    $stepper.find('.mepr-shop-stepper__plus').prop(
      'disabled',
      disabled || (!isNaN(max) && val >= max)
    );
  }

  $(document).on('click', '.mepr-shop-stepper__btn', function (e) {
    e.preventDefault();

    var $btn = $(this);
    if ($btn.is(':disabled')) {
      return;
    }

    var $stepper = $btn.closest('.mepr-shop-stepper');
    var $input = $stepper.find('.mepr-shop-qty').first();
    if (!$input.length || $input.is(':disabled')) {
      return;
    }

    var val = parseInt($input.val(), 10);
    if (isNaN(val)) {
      val = 1;
    }

    var min = parseInt($input.attr('min'), 10);
    if (isNaN(min)) {
      min = 1;
    }

    var maxAttr = $input.attr('max');
    var max = (maxAttr !== undefined && maxAttr !== '') ? parseInt(maxAttr, 10) : NaN;

    if ($btn.hasClass('mepr-shop-stepper__minus')) {
      val = Math.max(min, val - 1);
    } else {
      val = val + 1;
      if (!isNaN(max)) {
        val = Math.min(max, val);
      }
    }

    $input.val(val).trigger('change');
    syncStepperButtons($input);
  });

  $(document).on('change input', '.mepr-shop-stepper .mepr-shop-qty', function (e) {
    var $input = $(this);
    if ($input.is(':disabled')) {
      return;
    }

    var raw = String($input.val()).trim();
    var val = parseInt(raw, 10);
    var min = parseInt($input.attr('min'), 10);
    if (isNaN(min)) {
      min = 1;
    }

    var maxAttr = $input.attr('max');
    var max = (maxAttr !== undefined && maxAttr !== '') ? parseInt(maxAttr, 10) : NaN;

    if (isNaN(val) || val < min) {
      val = min;
    }
    if (!isNaN(max) && val > max) {
      val = max;
    }

    $input.val(val);
    syncStepperButtons($input);

    // Announce silent clamping, but only on committed changes — not per keystroke.
    if (e.type === 'change' && raw !== String(val)) {
      announceStatus(sprintfD(shopI18n('qty_adjusted', 'Quantity adjusted to %d'), val));
    }
  });

  $(document).on('click', '.mepr-add-to-cart', function (e) {
    e.preventDefault();

    var $btn = $(this);

    if ($btn.hasClass('--loading')) {
      return;
    }

    // "In Cart" button acts as a shortcut to the cart page.
    if ($btn.hasClass('--in-cart')) {
      window.location.href = MeprShop.cart_url;
      return;
    }

    var productId    = $btn.data('product-id');
    var $card        = $btn.closest('.mepr-shop-card');
    var $productPage = $btn.closest('.mepr-product-page');
    var $context     = $card.length ? $card : $productPage;

    // Extension point: delegate to add-on handler for cards that opted in.
    if ($card.length && $card.data('giftable') && MeprShop._giftableHandler) {
      MeprShop._giftableHandler($btn, productId, $card, function (extraData) {
        doAddToCart($btn, productId, $card, extraData || {});
      });
      return;
    }

    // Extension point: collect extra POST data from registered add-on collectors.
    var extraData = {};
    if (MeprShop._addToCartCollectors) {
      MeprShop._addToCartCollectors.forEach(function (fn) {
        $.extend(extraData, fn($btn, productId, $context) || {});
      });
    }

    doAddToCart($btn, productId, $context, extraData);
  });

  /* -------------------------------------------------------------------------
     2. Tab-style product type navigation
  ------------------------------------------------------------------------- */
  $(document).on('click', '.mepr-shop-tab', function () {
    var $tab = $(this);
    var type = $tab.data('type') || '';

    // Update active state.
    $('.mepr-shop-tab').removeClass('mepr-shop-tab--active').attr('aria-selected', 'false');
    $tab.addClass('mepr-shop-tab--active').attr('aria-selected', 'true');

    runFilter(1);
  });

  /* -------------------------------------------------------------------------
     3. Sort dropdown
  ------------------------------------------------------------------------- */
  $(document).on('click', '#mepr-shop-sort-btn', function (e) {
    e.stopPropagation();
    var $dropdown = $('#mepr-shop-sort-dropdown');
    var isOpen = $dropdown.is(':visible');

    if (isOpen) {
      $dropdown.hide();
      $(this).attr('aria-expanded', 'false');
    } else {
      $dropdown.show();
      $(this).attr('aria-expanded', 'true');
    }
  });

  $(document).on('click', '.mepr-shop-sort__option', function () {
    var $opt = $(this);
    var sort = $opt.data('sort') || '';

    // Update active state.
    $('.mepr-shop-sort__option').removeClass('mepr-shop-sort__option--active').attr('aria-selected', 'false');
    $opt.addClass('mepr-shop-sort__option--active').attr('aria-selected', 'true');

    // Update button label.
    var labelPrefix = shopI18n('sort_by', 'Sort By');
    var sortLabel = $opt.text().trim();
    $('#mepr-shop-sort-btn .mepr-shop-sort__label').text(labelPrefix + ': ' + sortLabel);

    // Close dropdown.
    $('#mepr-shop-sort-dropdown').hide();
    $('#mepr-shop-sort-btn').attr('aria-expanded', 'false').trigger('focus');

    runFilter(1);
  });

  // Close sort dropdown when clicking outside.
  $(document).on('click', function (e) {
    if (!$(e.target).closest('.mepr-shop-sort').length) {
      $('#mepr-shop-sort-dropdown').hide();
      $('#mepr-shop-sort-btn').attr('aria-expanded', 'false');
    }
  });

  // Close sort dropdown on Escape.
  $(document).on('keydown', function (e) {
    if (e.key !== 'Escape') {
      return;
    }
    var $dropdown = $('#mepr-shop-sort-dropdown');
    if ($dropdown.length && $dropdown.is(':visible')) {
      $dropdown.hide();
      $('#mepr-shop-sort-btn').attr('aria-expanded', 'false').trigger('focus');
    }
  });

  /* -------------------------------------------------------------------------
     4. Search bar with Enter key
  ------------------------------------------------------------------------- */
  $(document).on('keydown', '.mepr-shop-search', function (e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      runFilter(1);
    }
  });

  /* -------------------------------------------------------------------------
     5. Pagination via AJAX
  ------------------------------------------------------------------------- */
  $(document).on('click', '.mepr-shop-pagination a.page-numbers', function (e) {
    e.preventDefault();

    var href  = $(this).attr('href') || '';
    var match = href.match(/paged=(\d+)/);
    var page  = match ? parseInt(match[1], 10) : 1;

    runFilter(page);

    var $grid = $('#mepr-shop-wrap');
    if ($grid.length) {
      var top = $grid.offset().top - 40;
      if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        window.scrollTo(0, top);
      } else {
        $('html, body').animate({ scrollTop: top }, 300);
      }
    }
  });

  /* -------------------------------------------------------------------------
     Core filter/search/pagination AJAX function
  ------------------------------------------------------------------------- */
  function runFilter(page) {
    showGridLoading();

    var searchVal   = $('#mepr-shop-search').val() || '';
    var productType = $('.mepr-shop-tab--active').data('type') || '';
    var sortVal     = $('.mepr-shop-sort__option--active').data('sort') || '';

    $.post(
      MeprShop.ajax_url,
      {
        action:       'mepr_shop_filter',
        nonce:        MeprShop.nonce,
        s:            searchVal,
        product_type: productType,
        sort:         sortVal,
        paged:        page || 1,
      },
      function (response) {
        // Clear loading live region before announcing results.
        hideGridLoading();

        if (response && response.success && response.data) {
          $('#mepr-shop-grid').html(response.data.html);
          $('#mepr-shop-pagination').html(response.data.pagination);

          var total = response.data.total;
          updateResultsCount(total);
          announceFilterResults(total);
        }
      }
    ).fail(function () {
      hideGridLoading();
    });
  }

})(jQuery);
