/**
 * MemberPress Cart Page — AJAX interactions.
 *
 * Relies on MeprCart localized object:
 *   MeprCart.ajax_url     — WordPress admin-ajax.php URL
 *   MeprCart.nonce        — mepr_cart_nonce
 *   MeprCart.shop_url     — shop page URL
 *   MeprCart.checkout_url — checkout page URL
 *   MeprCart.i18n         — { removed, undo, updating, coupon_auto_removed, item_count_*, dismiss }
 */
(function ($) {
  'use strict';

  function prefersReducedMotion() {
    return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  }

  /**
   * Sync header cart icon accessible name with the badge count.
   * Templates live on #mepr-cart-icon-link data-label-* attributes.
   */
  function syncCartIconLabel(count) {
    var $link = $('#mepr-cart-icon-link');
    if (!$link.length) { return; }
    var n = parseInt(count, 10);
    if (isNaN(n) || n < 0) { n = 0; }
    var emptyTpl = $link.attr('data-label-empty') || 'Shopping cart';
    var oneTpl   = $link.attr('data-label-one') || 'Shopping cart, %d item';
    var manyTpl  = $link.attr('data-label-many') || 'Shopping cart, %d items';
    var label    = n === 0 ? emptyTpl : (n === 1 ? oneTpl : manyTpl).replace('%d', n);
    $link.attr('aria-label', label);
  }

  // ------------------------------------------------------------------------
  // Toast Manager
  // ------------------------------------------------------------------------

  /**
   * Warning toast when an applied coupon was auto-removed (orphaned by line remove).
   * Same markup/CSS as checkout notifyCouponRemoved (.mepr-coupon-removed-toast).
   */
  function notifyCouponRemoved(code) {
    var i18n = (window.MeprCart && window.MeprCart.i18n) || {};
    var tpl  = i18n.coupon_auto_removed || 'Coupon "%s" was removed because it no longer applies to your cart.';
    var msg  = tpl.replace('%s', String(code));
    var dismissLabel = i18n.dismiss || 'Dismiss';
    var icon = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">' +
      '<path d="M12 3.5L2.5 20h19L12 3.5z" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round" fill="none"/>' +
      '<path d="M12 10v4.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>' +
      '<circle cx="12" cy="17.5" r="1" fill="currentColor"/>' +
      '</svg>';

    $('.mepr-coupon-removed-toast').stop(true, true).remove();

    var $toast = $(
      '<div class="mepr-shop-card__atc-message mepr-shop-card__atc-message--warning mepr-coupon-removed-toast" role="alert">' +
        '<span class="mepr-shop-card__atc-message__icon"></span>' +
        '<span class="mepr-shop-card__atc-message__text"></span>' +
        '<button type="button" class="mepr-coupon-removed-toast__dismiss"></button>' +
      '</div>'
    );
    $toast.find('.mepr-shop-card__atc-message__icon').html(icon);
    $toast.find('.mepr-shop-card__atc-message__text').text(msg);
    $toast.find('.mepr-coupon-removed-toast__dismiss').attr('aria-label', dismissLabel).text('\u00d7');

    function dismiss() {
      var fadeMs = prefersReducedMotion() ? 0 : 200;
      $toast.stop(true, true).fadeOut(fadeMs, function () { $(this).remove(); });
    }

    $toast.on('click', '.mepr-coupon-removed-toast__dismiss', function (e) {
      e.preventDefault();
      e.stopPropagation();
      dismiss();
    });

    $('body').append($toast);
    var showMs = prefersReducedMotion() ? 0 : 150;
    $toast.hide().fadeIn(showMs);
    setTimeout(function () {
      var hideMs = prefersReducedMotion() ? 0 : 300;
      $toast.fadeOut(hideMs, function () { $(this).remove(); });
    }, 6000);
  }

  function showToast(message, options) {
    options = options || {};
    var duration = options.duration || 5000;
    var undoData = options.undoData || null;

    var $container = $('#mepr-toast-container');
    var $toast = $('<div>', { class: 'mepr-toast', role: 'status', 'aria-live': 'polite' });
    var $msg = $('<span>', { class: 'mepr-toast__message', text: message });
    $toast.append($msg);

    if (undoData) {
      var $undo = $('<button>', {
        type: 'button',
        class: 'mepr-toast__undo',
        text: MeprCart.i18n.undo || 'Undo?',
        'data-product-id': undoData.product_id,
        'data-qty': undoData.qty,
      });
      $toast.append($undo);
    }

    $container.append($toast);

    if (undoData) {
      $toast.find('.mepr-toast__undo').trigger('focus');
    }

    var dismissTimer = setTimeout(function () {
      dismissToast($toast);
    }, duration);

    $toast.data('dismiss-timer', dismissTimer);
  }

  function dismissToast($toast) {
    clearTimeout($toast.data('dismiss-timer'));
    $toast.addClass('mepr-toast--dismissing');
    setTimeout(function () { $toast.remove(); }, prefersReducedMotion() ? 0 : 320);
  }

  /**
   * Move focus after a cart line is removed so keyboard users are not left on a gone control.
   */
  function focusAfterCartRemove($row) {
    var $next = $row.nextAll('.mepr-cart-row').first().find('.mepr-cart-remove-btn').first();
    if (!$next.length) {
      $next = $row.prevAll('.mepr-cart-row').first().find('.mepr-cart-remove-btn').first();
    }
    if (!$next.length) {
      $next = $('.mepr-cart-title').first();
    }
    if (!$next.length) {
      $next = $('#mepr-cart-wrap').find('a, button, input').filter(':visible').first();
    }
    if ($next.length) {
      $next.trigger('focus');
    }
  }

  // ------------------------------------------------------------------------
  // Update live totals
  // ------------------------------------------------------------------------

  // Prices are formatted by MeprAppHelper::format_currency_for_json() on the server, which is
  // the only place that knows the symbol, its position and the locale separators. A response
  // without the string leaves the rendered figure alone rather than inventing one.
  function updateTotals(data) {
    if (data.cart_subtotal_formatted) {
      $('#mepr-cart-subtotal').text(data.cart_subtotal_formatted);
    }
    if (data.grand_total_formatted) {
      $('#mepr-cart-total').text(data.grand_total_formatted);
    }
    if (data.cart_count !== undefined) {
      updateMiniCartBadge(data.cart_count);
      updateItemCount(data.cart_count);
    }
  }

  function updateItemCount(count) {
    var n = parseInt(count, 10);
    if (isNaN(n)) { return; }
    var tpl = (n === 1)
      ? (MeprCart.i18n && MeprCart.i18n.item_count_one ? MeprCart.i18n.item_count_one : '%d item')
      : (MeprCart.i18n && MeprCart.i18n.item_count_many ? MeprCart.i18n.item_count_many : '%d items');
    $('.mepr-js-item-count').text(tpl.replace('%d', n));
  }

  function updateMiniCartBadge(count) {
    var $badge = $('#mepr-cart-badge');
    if ($badge.length) {
      $badge.text(count);
      if (count > 0) { $badge.show(); } else { $badge.hide(); }
    }
    syncCartIconLabel(count);
  }

  // ------------------------------------------------------------------------
  // Stepper Buttons
  // ------------------------------------------------------------------------

  function syncQtyButtons($input) {
    if ($input.prop('disabled')) {
      $input.siblings('.mepr-cart-qty-btn--minus').prop('disabled', true);
      $input.siblings('.mepr-cart-qty-btn--plus').prop('disabled', true);
      return;
    }
    var val = parseInt($input.val(), 10) || 1;
    var min = parseInt($input.attr('min'), 10) || 1;
    var max = parseInt($input.attr('max'), 10) || 99;
    $input.siblings('.mepr-cart-qty-btn--minus').prop('disabled', val <= min);
    $input.siblings('.mepr-cart-qty-btn--plus').prop('disabled', val >= max);
  }

  // Sync on page load.
  $('.mepr-cart-qty-input').each(function () { syncQtyButtons($(this)); });

  $(document).on('click', '.mepr-cart-qty-btn--minus', function () {
    if ($(this).prop('disabled')) { return; }
    var $input = $(this).siblings('.mepr-cart-qty-input');
    var val = parseInt($input.val(), 10) || 1;
    var min = parseInt($input.attr('min'), 10) || 1;
    if (val > min) {
      $input.val(val - 1).trigger('change');
    }
  });

  $(document).on('click', '.mepr-cart-qty-btn--plus', function () {
    if ($(this).prop('disabled')) { return; }
    var $input = $(this).siblings('.mepr-cart-qty-input');
    var val = parseInt($input.val(), 10) || 1;
    var max = parseInt($input.attr('max'), 10) || 99;
    if (val < max) {
      $input.val(val + 1).trigger('change');
    }
  });

  // ------------------------------------------------------------------------
  // Quantity Input Change
  // ------------------------------------------------------------------------

  var qtyTimer = null;

  $(document).on('change', '.mepr-cart-qty-input', function () {
    var $input    = $(this);
    var productId = $input.data('product-id');
    var newQty    = parseInt($input.val(), 10) || 1;
    var minQty    = parseInt($input.attr('min'), 10) || 1;
    var maxQty    = parseInt($input.attr('max'), 10) || 99;

    // Clamp value.
    if (newQty < minQty) { newQty = minQty; }
    if (newQty > maxQty) { newQty = maxQty; }
    $input.val(newQty);

    // Debounce AJAX call.
    clearTimeout(qtyTimer);
    qtyTimer = setTimeout(function () {
      $input.prop('disabled', true);

      $.post(MeprCart.ajax_url, {
        action: 'mepr_cart_update_qty',
        nonce: MeprCart.nonce,
        product_id: productId,
        qty: newQty,
      })
      .done(function (response) {
        if (response.success && response.data) {
          if (response.data.line_total_formatted) {
            $('#mepr-line-total-' + productId).text(response.data.line_total_formatted);
          }
          updateTotals(response.data);

          // Update remove button data-qty.
          $('#mepr-cart-row-' + productId).find('.mepr-cart-remove-btn').attr('data-qty', newQty);
        }
      })
      .always(function () {
        $input.prop('disabled', false);
        syncQtyButtons($input);
      });
    }, 300);
  });

  // ------------------------------------------------------------------------
  // Remove Item
  // ------------------------------------------------------------------------

  $(document).on('click', '.mepr-cart-remove-btn', function () {
    var $btn       = $(this);
    var productId  = $btn.data('product-id');
    var productName = $btn.data('product-name') || '';
    var qty        = parseInt($btn.data('qty'), 10) || 1;
    var $row       = $('#mepr-cart-row-' + productId);

    if ($btn.data('removing')) { return; }
    $btn.data('removing', true);

    focusAfterCartRemove($row);

    $row.addClass('mepr-cart-row--removing');
    setTimeout(function () { $row.fadeOut(prefersReducedMotion() ? 0 : 200); }, prefersReducedMotion() ? 0 : 300);

    var toastMessage = productName + ' ' + (MeprCart.i18n.removed || 'removed.');
    showToast(toastMessage, {
      duration: 5000,
      undoData: { product_id: productId, qty: qty },
    });

    $.post(MeprCart.ajax_url, {
      action: 'mepr_cart_remove',
      nonce: MeprCart.nonce,
      product_id: productId,
    })
    .done(function (response) {
      if (response.success && response.data) {
        updateTotals(response.data);

        // Last unavailable item removed — swap the disabled checkout placeholder
        // back to the live checkout link (qa#180).
        if (response.data.has_unavailable === false && response.data.checkout_url) {
          var $disabledBtn = $('.mepr-checkout-btn.mepr-btn--disabled');
          if ($disabledBtn.length) {
            $disabledBtn.replaceWith(
              $('<a>', {
                href: response.data.checkout_url,
                class: 'mepr-btn mepr-btn--primary mepr-checkout-btn',
                text: $disabledBtn.text().trim(),
              })
            );
          }
        }

        if (response.data.cart_count === 0) {
          // Empty-cart reload — skip coupon toast (navigating away).
          setTimeout(function () { window.location.reload(); }, 500);
        } else if (response.data.coupon_removed) {
          notifyCouponRemoved(response.data.coupon_removed);
        }
      } else {
        $row.removeClass('mepr-cart-row--removing').fadeIn(prefersReducedMotion() ? 0 : 200);
        $btn.data('removing', false);
        $btn.trigger('focus');
      }
    })
    .fail(function () {
      $row.removeClass('mepr-cart-row--removing').fadeIn(prefersReducedMotion() ? 0 : 200);
      $btn.data('removing', false);
      $btn.trigger('focus');
    });
  });

  // ------------------------------------------------------------------------
  // Undo Remove
  // ------------------------------------------------------------------------

  $(document).on('click', '.mepr-toast__undo', function () {
    var $undoBtn  = $(this);
    var productId = $undoBtn.data('product-id');
    var qty       = parseInt($undoBtn.data('qty'), 10) || 1;
    var $toast    = $undoBtn.closest('.mepr-toast');

    dismissToast($toast);

    $.post(MeprCart.ajax_url, {
      action: 'mepr_cart_undo_remove',
      nonce: MeprCart.nonce,
      product_id: productId,
      qty: qty,
    })
    .done(function (response) {
      if (response.success) {
        window.location.reload();
      }
    });
  });

  // ------------------------------------------------------------------------
  // Coupon Toggle
  // ------------------------------------------------------------------------
  // Coupon entry is handled on the checkout page (cart-checkout.js), not the cart.
  //
  // $(document).on('click', '#mepr-coupon-toggle', function (e) {
  //   e.preventDefault();
  //   var $form = $('#mepr-coupon-form');
  //   $form.slideToggle(200);
  //   $(this).hide();
  // });

})(jQuery);
