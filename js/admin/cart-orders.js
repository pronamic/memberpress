/* global meprCartOrders, jQuery */
( function( $ ) {
  'use strict';

  var config = typeof meprCartOrders !== 'undefined' ? meprCartOrders : {};

  // Running refunded total, seeded from the server so it is never re-parsed from rendered text.
  var amountRefundedTotal = null;

  var ajaxUrl     = config.ajaxUrl     || '';
  var nonce       = config.nonce       || '';
  var actionNonce = config.actionNonce || '';
  var orderId     = config.orderId     || 0;

  // Refund amounts move in the currency's smallest unit (whole yen for JPY); the server rounds to it.
  var amountStep  = config.isZeroDecimal ? '1' : '0.01';
  var i18n        = config.i18n        || {};

  // -------------------------------------------------------------------------
  // Helpers
  // -------------------------------------------------------------------------

  /**
   * X close control for .mepr-order-modal (chip look via mepr-ds-modal__close).
   *
   * @returns {string}
   */
  function orderModalCloseBtnHtml() {
    var closeLabel = ( i18n.close || 'Close' ).replace( /"/g, '&quot;' );
    return '<button type="button" class="mepr-order-modal__close mepr-ds-modal__close" aria-label="' + closeLabel + '">' +
      '<span aria-hidden="true">&times;</span>' +
    '</button>';
  }

  /**
   * Format a currency amount the way MeprAppHelper::format_currency() does, so a repaint
   * agrees with the server-rendered table.
   *
   * @param  {number} amount
   * @returns {string}
   */
  function formatAmount( amount ) {
    var value = parseFloat( amount );

    if ( ! isFinite( value ) ) {
      value = 0;
    }

    var negative = value < 0;
    var decimals = config.isZeroDecimal ? 0 : 2;
    var symbol   = ( config.currencySymbol !== undefined && config.currencySymbol !== '' )
      ? config.currencySymbol
      : ( config.orderCurrency || 'USD' ).toString().toUpperCase();
    var rstr     = groupDigits( Math.abs( value ), decimals );

    rstr = config.symbolAfter ? rstr + symbol : symbol + rstr;

    return negative ? '(' + rstr + ')' : rstr;
  }

  /**
   * Group digits without touching the currency symbol.
   *
   * Intl handles the separators, which PHP stores HTML-encoded and so cannot be shipped to
   * JS directly; the symbol and its position still come from the saved settings above.
   *
   * @param  {number} value
   * @param  {number} decimals
   * @returns {string}
   */
  function groupDigits( value, decimals ) {
    try {
      return new Intl.NumberFormat( undefined, {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals
      } ).format( value );
    } catch ( e ) {
      return value.toFixed( decimals );
    }
  }

  /**
   * Show an inline feedback notice.
   *
   * @param {jQuery} $el    The container element to show the notice in.
   * @param {string} msg    The message text.
   * @param {string} type   'success' or 'error'.
   */
  function showFeedback( $el, msg, type ) {
    var cls = type === 'error' ? 'notice-error' : 'notice-success';
    $el.removeClass( 'notice-error notice-success' )
      .addClass( 'notice ' + cls )
      .empty()
      .append( $( '<p>' ).text( msg ) )
      .show();
  }

  /**
   * Reload the page shortly after a successful state-changing action (refund, cancel,
   * mark complete) so the admin sees the fresh server-rendered order — status, line-item
   * states, totals, and the new order note. The brief delay lets the success notice register.
   */
  function reloadAfterAction() {
    window.setTimeout( function() {
      window.location.reload();
    }, 900 );
  }

  /**
   * Build markup matching MeprAppHelper::info_tooltip() for dynamic updates.
   *
   * @param {string} id    Unique tooltip id suffix.
   * @param {string} title Pointer heading text.
   * @param {string} info   Pointer body text (may include &lt;br&gt;).
   * @return {string}
   */
  function buildInfoTooltip( id, title, info ) {
    return '<span id="mepr-tooltip-' + id + '" class="mepr-tooltip">' +
      '<span><i class="mp-icon mp-icon-info-circled mp-16"></i></span>' +
      '<span class="mepr-data-title mepr-hidden">' + title + '</span>' +
      '<span class="mepr-data-info mepr-hidden">' + info + '</span>' +
      '</span>';
  }

  /**
   * Remove any click tooltip rendered beside a line-item status badge.
   *
   * @param {jQuery} $badge Status badge element.
   */
  function removeStatusTooltip( $badge ) {
    $badge.siblings( '.mepr-tooltip' ).remove();
  }

  /**
   * Read existing Details tooltip body lines (split on &lt;br&gt;).
   *
   * @param {jQuery} $badge Status badge element.
   * @return {string[]}
   */
  function getStatusTooltipLines( $badge ) {
    var html = $badge.siblings( '.mepr-tooltip' ).find( '.mepr-data-info' ).html() || '';
    if ( ! html ) {
      return [];
    }
    return html.split( /<br\s*\/?>/i ).map( function( line ) {
      return String( line ?? '' ).trim();
    } ).filter( Boolean );
  }

  /**
   * Paint line status badge + one bundled Details tooltip (or clear tooltip).
   *
   * @param {jQuery} $badge   Status badge element.
   * @param {number} txnId    Transaction id.
   * @param {string} badgeClass Status class slug (e.g. complete, partial, refunded, cancelled).
   * @param {string} badgeLabel Badge text.
   * @param {string[]} bodyLines Tooltip body lines (joined with &lt;br&gt;).
   */
  function paintTxnStatus( $badge, txnId, badgeClass, badgeLabel, bodyLines ) {
    bodyLines = ( bodyLines || [] ).filter( Boolean );
    removeStatusTooltip( $badge );
    var badgeHtml = '<span class="mepr-order-status mepr-order-status-' + badgeClass +
      ' mepr-txn-status-badge">' + badgeLabel + '</span>';
    if ( bodyLines.length ) {
      badgeHtml += buildInfoTooltip(
        'mepr-cart-order-txn-details-' + txnId,
        i18n.details || 'Details',
        bodyLines.join( '<br>' )
      );
    }
    $badge.replaceWith( badgeHtml );
  }

  /**
   * Build the refunded-of body line for a partial refund.
   *
   * @param {Object} data AJAX response data.
   * @return {string}
   */
  function buildRefundedOfLine( data ) {
    var refunded = parseFloat( data.line_refunded );
    var total    = parseFloat( data.line_total );
    if ( isNaN( refunded ) || isNaN( total ) ) {
      return '';
    }
    // Server strings when present: toFixed() drops the symbol and forces a "." decimal.
    var amt   = data.line_refunded_formatted || formatAmount( refunded );
    var tot   = data.line_total_formatted || formatAmount( total );
    var date  = data.refund_time || '';
    if ( date && i18n.refunded_of_date ) {
      return i18n.refunded_of_date.replace( '%1$s', amt ).replace( '%2$s', tot ).replace( '%3$s', date );
    }
    if ( i18n.refunded_of ) {
      var line = i18n.refunded_of.replace( '%1$s', amt ).replace( '%2$s', tot );
      if ( date ) {
        line += ' — ' + date;
      }
      return line;
    }
    return '';
  }

  /**
   * Build the cancelled / access-until body line.
   *
   * @param {string} accessUntil Formatted access end date, or ''.
   * @return {string}
   */
  function buildCancelledLine( accessUntil ) {
    if ( accessUntil && i18n.cancelled_access_until ) {
      return i18n.cancelled_access_until.replace( '%s', accessUntil );
    }
    if ( accessUntil && i18n.access_until ) {
      return ( i18n.cancelled || 'Cancelled' ) + ' — ' + i18n.access_until.replace( '%s', accessUntil );
    }
    // No useful detail beyond the badge label — omit tooltip line.
    return '';
  }

  /**
   * True when a tooltip body line is the cancelled / access-until line.
   *
   * @param {string} line
   * @return {boolean}
   */
  function isCancelledTooltipLine( line ) {
    var cancelled = i18n.cancelled || 'Cancelled';
    return line.indexOf( cancelled ) === 0;
  }

  /**
   * True when a tooltip body line is the refunded-of line.
   *
   * @param {string} line
   * @return {boolean}
   */
  function isRefundedOfLine( line ) {
    var refunded = ( i18n.refunded || 'Refunded' );
    return line.indexOf( refunded ) === 0;
  }

  /**
   * Build a reason dropdown markup from the i18n cancel_reason_items map.
   *
   * @return {string} HTML string for a <select> element.
   */
  function buildReasonSelect() {
    var items = i18n.cancel_reason_items || {};
    var html  = '<select class="mepr-cancel-reason-select">';
    $.each( items, function( val, label ) {
      html += '<option value="' + val + '">' + label + '</option>';
    } );
    html += '</select>';
    return html;
  }

  /**
   * Update the order status badge(s) on the page.
   *
   * @param {string} newStatus  New status string.
   */
  function updateOrderStatusBadge( newStatus ) {
    var label = newStatus.charAt( 0 ).toUpperCase() + newStatus.slice( 1 );
    $( '.mepr-order-status' ).filter( function() {
      // Only update badges that represent the overall order status (not txn badges).
      return ! $( this ).hasClass( 'mepr-txn-status-badge' );
    } ).each( function() {
      var $badge = $( this );
      // Strip old status class.
      $badge.removeClass( function( _i, cls ) {
        return ( cls.match( /(^|\s)mepr-order-status-\S+/g ) || [] ).join( ' ' );
      } ).addClass( 'mepr-order-status-' + newStatus ).text( label );
    } );
  }

  // -------------------------------------------------------------------------
  // Add Order Note
  // -------------------------------------------------------------------------

  $( document ).ready( function() {

    var $addBtn    = $( '#mepr-add-note-btn' );
    var $textarea  = $( '#mepr-note-message' );
    var $typeSelect = $( '#mepr-note-type' );
    var $timeline  = $( '#mepr-notes-timeline' );
    var $empty     = $( '#mepr-notes-empty' );

    $addBtn.on( 'click', function() {
      var message = String( $textarea.val() ?? '' ).trim();
      var type    = $typeSelect.val();

      if ( ! message ) {
        $textarea.focus();
        return;
      }

      $addBtn.prop( 'disabled', true ).text( i18n.adding || 'Adding…' );

      $.post( ajaxUrl, {
        action:   'mepr_add_order_note',
        nonce:    nonce,
        order_id: orderId,
        message:  message,
        type:     type
      }, function( response ) {
        if ( response.success && response.data && response.data.html ) {
          $empty.remove();
          $timeline.prepend( response.data.html );
          $textarea.val( '' );
        } else {
          var msg = ( response.data && response.data.message )
            ? response.data.message
            : ( i18n.error || 'Failed to add note. Please try again.' );
          // eslint-disable-next-line no-alert
          alert( msg );
        }
      } ).fail( function() {
        // eslint-disable-next-line no-alert
        alert( i18n.error || 'Failed to add note. Please try again.' );
      } ).always( function() {
        $addBtn.prop( 'disabled', false ).text( i18n.add || 'Add Note' );
      } );
    } );

    // -------------------------------------------------------------------------
    // Refund modal — shared helpers
    // -------------------------------------------------------------------------

    function openOrderModal( fields, onConfirm, title ) {
      var modalTitle = title || i18n.refund_title || 'Process Refund';
      // Shared modal serves refund-item, refund-all and cancel-item — all
      // single-step irreversible actions, so the confirm reads destructive.
      var $overlay = $( '<div class="mepr-order-modal-overlay mepr-order-modal--destructive">' +
        '<div class="mepr-order-modal" role="dialog" aria-modal="true">' +
          orderModalCloseBtnHtml() +
          '<p class="mepr-order-modal__title">' + modalTitle + '</p>' +
          fields +
          '<div class="mepr-order-modal__actions">' +
            '<button type="button" class="button mepr-order-modal-cancel">' + ( i18n.back_btn || 'Cancel' ) + '</button>' +
            '<button type="button" class="button button-primary mepr-order-modal-confirm">' + ( i18n.confirm_btn || 'Confirm' ) + '</button>' +
          '</div>' +
        '</div>' +
      '</div>' );

      $( 'body' ).append( $overlay );
      $overlay.find( '.mepr-order-modal input' ).first().trigger( 'focus' );

      // Cancel button and X close both dismiss (same as overlay click).
      $overlay.find( '.mepr-order-modal-cancel, .mepr-order-modal__close' ).on( 'click', function() {
        $overlay.remove();
      } );

      $overlay.on( 'click', function( e ) {
        if ( $( e.target ).is( '.mepr-order-modal-overlay' ) ) {
          $overlay.remove();
        }
      } );

      $overlay.find( '.mepr-order-modal-confirm' ).on( 'click', function() {
        var $confirmBtn = $( this );
        $overlay.find( '.mepr-order-modal__error' ).remove();
        $confirmBtn.prop( 'disabled', true ).text( i18n.processing || 'Processing...' );
        onConfirm( $overlay, $confirmBtn );
      } );

      return $overlay;
    }

    /**
     * Show an error inside an open modal and re-enable its confirm button,
     * so the admin can correct the input and retry without losing the modal.
     *
     * @param {jQuery} $overlay    The modal overlay.
     * @param {jQuery} $confirmBtn The confirm button to re-enable.
     * @param {string} msg         The error message.
     */
    function showModalError( $overlay, $confirmBtn, msg ) {
      var $modal = $overlay.find( '.mepr-order-modal' );
      var $err   = $modal.find( '.mepr-order-modal__error' );

      if ( ! $err.length ) {
        $err = $( '<p class="mepr-order-modal__error"></p>' ).insertBefore( $modal.find( '.mepr-order-modal__actions' ) );
      }

      $err.text( msg );
      $confirmBtn.prop( 'disabled', false ).text( i18n.confirm_btn || 'Confirm' );
    }

    // -------------------------------------------------------------------------
    // Refund — per-item
    // -------------------------------------------------------------------------

    $( document ).on( 'click', '.mepr-btn-refund-item', function() {
      var $btn     = $( this );
      var txnId    = $btn.data( 'txn-id' );
      var amount   = $btn.data( 'amount' );
      var $row     = $btn.closest( 'tr' );
      var $actions = $row.find( '.mepr-line-item-actions' );

      // Amount defaults to the remaining refundable balance. It may not exceed that
      // balance — the server also enforces this authoritatively.
      var fields = '<div class="mepr-order-modal__field">' +
          '<label>' + ( i18n.amount_label || 'Amount' ) + '</label>' +
          '<input type="number" class="mepr-refund-amount" value="' + amount + '" step="' + amountStep + '" min="' + amountStep + '" max="' + amount + '">' +
        '</div>' +
        '<div class="mepr-order-modal__field">' +
          '<label>' + ( i18n.reason_label || 'Reason (optional)' ) + '</label>' +
          '<input type="text" class="mepr-refund-reason" placeholder="' + ( i18n.reason_placeholder || '' ) + '">' +
        '</div>';

      openOrderModal( fields, function( $overlay, $confirmBtn ) {
        var refundAmt = parseFloat( $overlay.find( '.mepr-refund-amount' ).val() );
        var reason    = String( $overlay.find( '.mepr-refund-reason' ).val() ?? '' ).trim();

        // Reject empty/zero/negative or an amount above the remaining balance.
        if ( isNaN( refundAmt ) || refundAmt <= 0 || refundAmt > amount ) {
          showModalError( $overlay, $confirmBtn, i18n.invalid_amount || 'Please enter a valid refund amount.' );
          return;
        }

        $.post( ajaxUrl, {
          action:         'mepr_refund_cart_order',
          nonce:          actionNonce,
          order_id:       orderId,
          transaction_id: txnId,
          amount:         refundAmt,
          reason:         reason
        }, function( response ) {
          if ( response.success ) {
            $overlay.remove();
            var data          = response.data || {};
            var lineRemaining = parseFloat( data.line_remaining );
            var isRefunded    = data.txn_status === 'refunded' || ( ! isNaN( lineRemaining ) && lineRemaining <= 0 );
            var isPartial     = ! isRefunded && ( data.is_partial || ( data.txn_status === 'complete' && lineRemaining > 0 ) );
            var $badge        = $row.find( '.mepr-txn-status-badge' );

            if ( isRefunded ) {
              // Full refund: Refunded badge only — strip any Details tooltip sibling.
              paintTxnStatus(
                $badge,
                txnId,
                'refunded',
                i18n.refunded || 'Refunded',
                []
              );
              $btn.remove();
              if ( ! $actions.children().length ) {
                $actions.html( '<span class="description">&mdash;</span>' );
              }
            } else if ( isPartial ) {
              var existingLines = getStatusTooltipLines( $badge );
              var bodyLines     = existingLines.filter( function( line ) {
                return isCancelledTooltipLine( line );
              } );
              var refundLine = buildRefundedOfLine( data );
              if ( refundLine ) {
                bodyLines.unshift( refundLine );
              }
              // Money first: Partially refunded (+ Details; cancel line kept if present).
              paintTxnStatus(
                $badge,
                txnId,
                'partial',
                i18n.partially_refunded || 'Partially refunded',
                bodyLines
              );
              $btn.data( 'amount', lineRemaining ).attr( 'data-amount', lineRemaining );
            }
            if ( response.data.order_status ) {
              updateOrderStatusBadge( response.data.order_status );
            }
            updateAmountRefunded( response.data.refunded_amount, response.data.amount_refunded_formatted );
            showFeedback( $( '#mepr-order-action-feedback' ), response.data.message, 'success' );
            reloadAfterAction();
          } else {
            var errMsg = ( response.data && response.data.message ) ? response.data.message : ( i18n.refund_error || 'Refund failed.' );
            showModalError( $overlay, $confirmBtn, errMsg );
          }
        } ).fail( function() {
          showModalError( $overlay, $confirmBtn, i18n.refund_error || 'Refund failed.' );
        } );
      } );
    } );

    // -------------------------------------------------------------------------
    // Refund All — full order
    // -------------------------------------------------------------------------

    $( document ).on( 'click', '.mepr-btn-refund-all', function() {
      var $btn = $( this );

      var fields = '<div class="mepr-order-modal__field">' +
          '<label>' + ( i18n.reason_label || 'Reason (optional)' ) + '</label>' +
          '<input type="text" class="mepr-refund-all-reason">' +
        '</div>';

      openOrderModal( fields, function( $overlay, $confirmBtn ) {
        var reason = String( $overlay.find( '.mepr-refund-all-reason' ).val() ?? '' ).trim();

        $.post( ajaxUrl, {
          action:   'mepr_refund_cart_order',
          nonce:    actionNonce,
          order_id: orderId,
          reason:   reason
        }, function( response ) {
          if ( response.success ) {
            $overlay.remove();
            $( '.mepr-txn-status-badge' ).each( function() {
              var $badge = $( this );
              removeStatusTooltip( $badge );
              $badge.removeClass()
                .addClass( 'mepr-order-status mepr-order-status-refunded mepr-txn-status-badge' )
                .text( i18n.refunded || 'Refunded' );
            } );
            $( '.mepr-line-item-actions' ).html(
              '<span class="mepr-item-action-status description">' + ( i18n.refunded || 'Refunded' ) + '</span>'
            );
            $btn.parent().empty();
            updateOrderStatusBadge( response.data.order_status || 'refunded' );
            // Add what this refund moved; earlier partials are already counted.
            updateAmountRefunded( response.data.refunded_amount, response.data.amount_refunded_formatted );
            showFeedback( $( '#mepr-order-action-feedback' ), response.data.message, 'success' );
            reloadAfterAction();
          } else {
            var errMsg = ( response.data && response.data.message ) ? response.data.message : ( i18n.refund_error || 'Refund failed.' );
            showModalError( $overlay, $confirmBtn, errMsg );
          }
        } ).fail( function() {
          showModalError( $overlay, $confirmBtn, i18n.refund_error || 'Refund failed.' );
        } );
      } );
    } );

    // -------------------------------------------------------------------------
    // Cancel — shared reason fields builder
    // -------------------------------------------------------------------------

    function buildCancelFields( textClass ) {
      var otherPlaceholder = i18n.cancel_reason_items && i18n.cancel_reason_items.other ? i18n.cancel_reason_items.other : 'Other';
      return '<div class="mepr-order-modal__field">' +
          '<label>' + ( i18n.reason_label || 'Reason (optional)' ) + '</label>' +
          buildReasonSelect() +
        '</div>' +
        '<div class="mepr-order-modal__field" style="display:none;">' +
          '<input type="text" class="' + textClass + '" placeholder="' + otherPlaceholder + '">' +
        '</div>';
    }

    $( document ).on( 'change', '.mepr-cancel-reason-select', function() {
      var $field = $( this ).closest( '.mepr-order-modal__field' ).next( '.mepr-order-modal__field' );
      $field.toggle( $( this ).val() === 'other' );
    } );

    function resolveCancelReason( $overlay, textClass ) {
      var selectedReason = $overlay.find( '.mepr-cancel-reason-select' ).val();
      var freeText       = String( $overlay.find( '.' + textClass ).val() ?? '' ).trim();
      var reason         = selectedReason ? ( i18n.cancel_reason_items[ selectedReason ] || selectedReason ) : '';
      if ( freeText ) {
        reason = reason ? reason + ': ' + freeText : freeText;
      }
      return reason;
    }

    // -------------------------------------------------------------------------
    // Cancel — per-item
    // -------------------------------------------------------------------------

    $( document ).on( 'click', '.mepr-btn-cancel-item', function() {
      var $btn     = $( this );
      var txnId    = $btn.data( 'txn-id' );
      var $row     = $btn.closest( 'tr' );
      var $actions = $row.find( '.mepr-line-item-actions' );

      openOrderModal( buildCancelFields( 'mepr-cancel-reason-text' ), function( $overlay, $confirmBtn ) {
        var reason = resolveCancelReason( $overlay, 'mepr-cancel-reason-text' );

        $.post( ajaxUrl, {
          action:         'mepr_cancel_cart_order',
          nonce:          actionNonce,
          order_id:       orderId,
          transaction_id: txnId,
          reason:         reason
        }, function( response ) {
          if ( response.success ) {
            $overlay.remove();
            // Badge priority: Refunded > Partially refunded > Cancelled.
            $btn.remove();
            var $badge     = $row.find( '.mepr-txn-status-badge' );
            var isRefunded = $badge.hasClass( 'mepr-order-status-refunded' );
            var isPartial  = $badge.hasClass( 'mepr-order-status-partial' );
            var badgeClass;
            var badgeLabel;
            var bodyLines  = [];
            if ( isRefunded ) {
              badgeClass = 'refunded';
              badgeLabel = i18n.refunded || 'Refunded';
            } else if ( isPartial ) {
              badgeClass = 'partial';
              badgeLabel = i18n.partially_refunded || 'Partially refunded';
              var accessUntilPartial = ( response.data && response.data.access_until ) ? response.data.access_until : '';
              var existingPartial    = getStatusTooltipLines( $badge );
              bodyLines = existingPartial.filter( function( line ) {
                return isRefundedOfLine( line );
              } );
              bodyLines.push( buildCancelledLine( accessUntilPartial ) );
            } else {
              badgeClass = 'cancelled';
              badgeLabel = i18n.cancelled || 'Cancelled';
              var accessUntil = ( response.data && response.data.access_until ) ? response.data.access_until : '';
              var existingLines = getStatusTooltipLines( $badge );
              bodyLines = existingLines.filter( function( line ) {
                return isRefundedOfLine( line );
              } );
              bodyLines.push( buildCancelledLine( accessUntil ) );
            }
            paintTxnStatus(
              $badge,
              txnId,
              badgeClass,
              badgeLabel,
              bodyLines
            );
            if ( ! $actions.find( 'button' ).length ) {
              $actions.html( '<span class="description">&mdash;</span>' );
            }
            if ( response.data.order_status ) {
              updateOrderStatusBadge( response.data.order_status );
            }
            showFeedback( $( '#mepr-order-action-feedback' ), response.data.message, 'success' );
            reloadAfterAction();
          } else {
            var errMsg = ( response.data && response.data.message ) ? response.data.message : ( i18n.cancel_error || 'Cancellation failed.' );
            showModalError( $overlay, $confirmBtn, errMsg );
          }
        } ).fail( function() {
          showModalError( $overlay, $confirmBtn, i18n.cancel_error || 'Cancellation failed.' );
        } );
      }, i18n.cancel_title || 'Cancel Item' );
    } );

    // -------------------------------------------------------------------------
    // Cancel Order — full order (multi-step flow)
    // -------------------------------------------------------------------------

    /**
     * Build the refund step HTML (Step 1).
     *
     * @returns {string}
     */
    function buildCancelStepRefund() {
      // A full refund refunds what's left on the order, which an earlier partial makes less than the total.
      var total = config.refundableFormatted || formatAmount( config.refundable || 0 );
      return '<div class="mepr-order-modal__field">' +
        '<label><input type="radio" name="mepr_cancel_refund" value="full"> ' +
          ( i18n.refund_full || 'Full refund' ) + ' (' + total + ')</label>' +
        '</div>' +
        '<div class="mepr-order-modal__field">' +
        '<label><input type="radio" name="mepr_cancel_refund" value="partial"> ' +
          ( i18n.refund_partial || 'Partial refund' ) + '</label>' +
        '<input type="number" class="mepr-cancel-partial-amount" placeholder="' + ( config.isZeroDecimal ? '0' : '0.00' ) + '" min="' + amountStep + '" ' +
          'max="' + ( config.refundable || '' ) + '" step="' + amountStep + '" style="display:none;margin-top:6px;">' +
        '</div>' +
        '<div class="mepr-order-modal__field">' +
        '<label><input type="radio" name="mepr_cancel_refund" value="none" checked> ' +
          ( i18n.refund_none || 'No refund' ) + '</label>' +
        '</div>';
    }

    /**
     * Build the subscriptions step HTML (Step 2).
     *
     * @param  {Array} subscriptions
     * @returns {string}
     */
    function buildCancelStepSubscriptions( subscriptions ) {
      var html = '<p class="description" style="margin-bottom:10px;">' +
        ( i18n.subs_label || 'These subscriptions will also be cancelled:' ) + '</p>';

      $.each( subscriptions, function( index, sub ) {
        var label = $( '<span>' ).text( sub.productName ).html();
        if ( sub.renewsAt ) {
          label += ' &mdash; ' + ( i18n.subs_renews || 'Renews %s' ).replace( '%s', sub.renewsAt );
        }
        html += '<div class="mepr-order-modal__field">' +
          '<label style="font-weight:400;">' +
          '<input type="checkbox" class="mepr-cancel-sub-checkbox" value="' + sub.id + '" checked> ' +
          label +
          '</label>' +
          '</div>';
      } );

      return html;
    }

    /**
     * Build the reason step HTML (Step 3).
     *
     * @returns {string}
     */
    function buildCancelStepReason() {
      return buildCancelFields( 'mepr-cancel-order-reason-text' );
    }

    /**
     * Build the summary step HTML (Step 4) from current state.
     *
     * @param  {Object} state  { refundType, refundAmount, selectedSubIds, reason }
     * @param  {Array}  subscriptions
     * @returns {string}
     */
    function buildCancelStepSummary( state, subscriptions ) {
      var html = '<p class="description" style="margin-bottom:10px;">' +
        ( i18n.summary_intro || 'You are about to:' ) + '</p><ul style="margin:0 0 0 16px;">';

      // Refund line — omitted entirely when there was nothing to refund (no refund step shown).
      if ( parseFloat( config.refundable || 0 ) > 0 ) {
        if ( state.refundType === 'full' ) {
          html += '<li>' + ( i18n.summary_refund_full || 'Refund %s to customer' )
            .replace( '%s', config.refundableFormatted || formatAmount( config.refundable || 0 ) ) + '</li>';
        } else if ( state.refundType === 'partial' ) {
          // The only amount with no server string: the admin is still typing it, so there is
          // nothing to round-trip. Symbol and position come from the settings; only the digit
          // grouping follows the browser locale.
          html += '<li>' + ( i18n.summary_refund_part || 'Partial refund of %s to customer' )
            .replace( '%s', formatAmount( state.refundAmount ) ) + '</li>';
        } else {
          html += '<li>' + ( i18n.summary_no_refund || 'No refund' ) + '</li>';
        }
      }

      // Subscription lines.
      $.each( subscriptions, function( index, sub ) {
        if ( $.inArray( sub.id, state.selectedSubIds ) !== -1 ) {
          html += '<li>' + ( i18n.summary_cancel_sub || 'Cancel subscription: %s' )
            .replace( '%s', $( '<span>' ).text( sub.productName ).html() ) + '</li>';
        }
      } );

      // Order cancel line.
      html += '<li>' + ( i18n.summary_cancel_order || 'Cancel this order' );
      if ( state.reason ) {
        html += ' &mdash; ' + $( '<span>' ).text( state.reason ).html();
      }
      html += '</li></ul>';

      return html;
    }

    /**
     * Open the multi-step cancel order modal.
     */
    function openCancelOrderModal() {
      var subscriptions = config.subscriptions || [];

      // Build ordered list of steps. Skip the refund step when there is nothing left
      // to refund (e.g. a $0 order or one already fully refunded).
      var steps = [];
      if ( parseFloat( config.refundable || 0 ) > 0 ) {
        steps.push( 'refund' );
      }
      if ( subscriptions.length > 0 ) {
        steps.push( 'subscriptions' );
      }
      steps.push( 'reason' );
      steps.push( 'summary' );

      var currentStep = 0;

      // Cancellation state collected across steps.
      var state = {
        refundType:      'none',
        refundAmount:    0,
        selectedSubIds:  $.map( subscriptions, function( s ) { return s.id; } ),
        reason:          ''
      };

      var $overlay = $( '<div class="mepr-order-modal-overlay">' +
        '<div class="mepr-order-modal" role="dialog" aria-modal="true">' +
          orderModalCloseBtnHtml() +
          '<p class="mepr-order-modal__title"></p>' +
          '<div class="mepr-cancel-step-body"></div>' +
          '<div class="mepr-order-modal__actions">' +
            '<button type="button" class="button mepr-cancel-back-btn">' +
              ( i18n.back_btn || 'Back' ) +
            '</button>' +
            '<button type="button" class="button button-primary mepr-cancel-next-btn">' +
              ( i18n.next_btn || 'Next' ) +
            '</button>' +
          '</div>' +
        '</div>' +
      '</div>' );

      $( 'body' ).append( $overlay );

      // X close dismisses the wizard (same as backdrop click — not Back).
      $overlay.on( 'click', '.mepr-order-modal__close', function() {
        $overlay.remove();
      } );

      /**
       * Render a specific step.
       *
       * @param {number} index
       */
      function renderStep( index ) {
        var step     = steps[ index ];
        var isFirst  = index === 0;
        var isLast   = index === steps.length - 1;
        var $title   = $overlay.find( '.mepr-order-modal__title' );
        var $body    = $overlay.find( '.mepr-cancel-step-body' );
        var $backBtn = $overlay.find( '.mepr-cancel-back-btn' );
        var $nextBtn = $overlay.find( '.mepr-cancel-next-btn' );

        $backBtn.toggle( ! isFirst );
        $nextBtn.text( isLast
          ? ( i18n.confirm_cancel_btn || 'Confirm Cancellation' )
          : ( i18n.next_btn || 'Next' )
        );
        // Destructive styling only on the final confirmation step.
        $overlay.toggleClass( 'mepr-order-modal--destructive', isLast );

        if ( step === 'refund' ) {
          $title.text( i18n.refund_title || 'Choose Refund' );
          $body.html( buildCancelStepRefund() );

          // Pre-select saved state.
          $body.find( 'input[name="mepr_cancel_refund"][value="' + state.refundType + '"]' ).prop( 'checked', true );
          if ( state.refundType === 'partial' ) {
            $body.find( '.mepr-cancel-partial-amount' ).show().val( state.refundAmount );
          }

          // Toggle partial amount field.
          $body.on( 'change', 'input[name="mepr_cancel_refund"]', function() {
            $body.find( '.mepr-cancel-partial-amount' ).toggle( $( this ).val() === 'partial' );
          } );

        } else if ( step === 'subscriptions' ) {
          $title.text( i18n.subs_title || 'Cancel Subscriptions' );
          $body.html( buildCancelStepSubscriptions( subscriptions ) );

          // Pre-select saved state.
          $body.find( '.mepr-cancel-sub-checkbox' ).each( function() {
            $( this ).prop( 'checked', $.inArray( parseInt( $( this ).val(), 10 ), state.selectedSubIds ) !== -1 );
          } );

        } else if ( step === 'reason' ) {
          $title.text( i18n.reason_title || 'Reason' );
          $body.html( buildCancelStepReason() );

          // Pre-select saved state.
          if ( state.reason ) {
            $body.find( '.mepr-cancel-order-reason-text' ).val( state.reason );
          }

        } else if ( step === 'summary' ) {
          $title.text( i18n.summary_title || 'Review Cancellation' );
          $body.html( buildCancelStepSummary( state, subscriptions ) );
        }

        $body.find( 'input, select' ).first().trigger( 'focus' );
      }

      /**
       * Collect and save state from the current step before advancing.
       *
       * @returns {string|null} Validation error message or null if valid.
       */
      function collectStep() {
        var step = steps[ currentStep ];

        if ( step === 'refund' ) {
          state.refundType = $overlay.find( 'input[name="mepr_cancel_refund"]:checked' ).val() || 'none';
          if ( state.refundType === 'partial' ) {
            var amt = parseFloat( $overlay.find( '.mepr-cancel-partial-amount' ).val() );
            if ( isNaN( amt ) || amt <= 0 ) {
              return i18n.amount_label ? i18n.amount_label + ' ' + ( i18n.refund_partial || 'Partial refund' ) + ' — please enter a valid amount.' : 'Please enter a valid refund amount.';
            }
            state.refundAmount = amt;
          }

        } else if ( step === 'subscriptions' ) {
          state.selectedSubIds = [];
          $overlay.find( '.mepr-cancel-sub-checkbox:checked' ).each( function() {
            state.selectedSubIds.push( parseInt( $( this ).val(), 10 ) );
          } );

        } else if ( step === 'reason' ) {
          state.reason = resolveCancelReason( $overlay, 'mepr-cancel-order-reason-text' );
        }

        return null;
      }

      /**
       * Execute cancellation: refund (if selected) then cancel order.
       */
      function executeCancel() {
        var $nextBtn  = $overlay.find( '.mepr-cancel-next-btn' );
        var nextLabel = $nextBtn.text();
        $nextBtn.prop( 'disabled', true ).text( i18n.processing || 'Processing...' );

        // Keep the wizard open on failure: show the error in the step body and
        // re-enable the confirm button so the admin can retry or go back.
        function showWizardError( msg ) {
          var $body = $overlay.find( '.mepr-cancel-step-body' );
          $body.find( '.mepr-cancel-validation-error' ).remove();
          $body.prepend( $( '<p class="mepr-cancel-validation-error" style="color:#cc1818;margin:0 0 8px;">' ).text( msg ) );
          $nextBtn.prop( 'disabled', false ).text( nextLabel );
        }

        // Build skip_subscription_ids — subscriptions NOT in selectedSubIds.
        var allSubIds    = $.map( subscriptions, function( s ) { return s.id; } );
        var skipSubIds   = $.grep( allSubIds, function( id ) {
          return $.inArray( id, state.selectedSubIds ) === -1;
        } );

        /**
         * Step 2: Cancel the order.
         */
        function doCancel() {
          var postData = {
            action:          'mepr_cancel_cart_order',
            nonce:           actionNonce,
            order_id:        orderId,
            reason:          state.reason,
            refunded_amount: state.refundType !== 'none' ? state.refundAmount || ( config.refundable || 0 ) : 0,
          };

          $.each( skipSubIds, function( idx, id ) {
            postData[ 'skip_subscription_ids[' + idx + ']' ] = id;
          } );

          $.post( ajaxUrl, postData, function( response ) {
            if ( response.success ) {
              $overlay.remove();
              // Do not paint every txn badge Cancelled — subscription payment txns stay
              // complete for period-end access. Hide cancel actions; reload is truth.
              $( '.mepr-btn-cancel-item' ).remove();
              $( '#mepr-cancel-order-btn' ).remove();
              updateOrderStatusBadge( response.data.order_status || 'cancelled' );
              showFeedback( $( '#mepr-order-header-feedback' ), response.data.message, 'success' );
              reloadAfterAction();
            } else {
              var errMsg = ( response.data && response.data.message ) ? response.data.message : ( i18n.cancel_error || 'Cancellation failed.' );
              showWizardError( errMsg );
            }
          } ).fail( function() {
            showWizardError( i18n.cancel_error || 'Cancellation failed.' );
          } );
        }

        /**
         * Step 1: Refund if needed, then cancel.
         */
        if ( state.refundType !== 'none' ) {
          var refundData = {
            action:   'mepr_refund_cart_order',
            nonce:    actionNonce,
            order_id: orderId,
          };
          if ( state.refundType === 'partial' ) {
            refundData.amount = state.refundAmount;
          }

          $.post( ajaxUrl, refundData, function( response ) {
            if ( response.success ) {
              updateAmountRefunded( response.data.refunded_amount, response.data.amount_refunded_formatted );
              // Announce what was actually refunded in the cancellation note and email.
              state.refundAmount = parseFloat( response.data.refunded_amount ) || state.refundAmount;
              doCancel();
            } else {
              var errMsg = ( response.data && response.data.message ) ? response.data.message : ( i18n.refund_error || 'Refund failed.' );
              showWizardError( errMsg );
            }
          } ).fail( function() {
            showWizardError( i18n.refund_error || 'Refund failed.' );
          } );
        } else {
          doCancel();
        }
      }

      // Next / Confirm button.
      $overlay.on( 'click', '.mepr-cancel-next-btn', function() {
        var validationError = collectStep();
        if ( validationError ) {
          // Show inline error inside modal.
          $overlay.find( '.mepr-cancel-step-body' ).find( '.mepr-cancel-validation-error' ).remove();
          $overlay.find( '.mepr-cancel-step-body' ).prepend(
            '<p class="mepr-cancel-validation-error" style="color:#cc1818;margin:0 0 8px;">' + validationError + '</p>'
          );
          return;
        }

        if ( currentStep === steps.length - 1 ) {
          executeCancel();
        } else {
          currentStep++;
          renderStep( currentStep );
        }
      } );

      // Back button.
      $overlay.on( 'click', '.mepr-cancel-back-btn', function() {
        if ( currentStep > 0 ) {
          currentStep--;
          renderStep( currentStep );
        }
      } );

      // Backdrop click closes modal.
      $overlay.on( 'click', function( e ) {
        if ( $( e.target ).is( '.mepr-order-modal-overlay' ) ) {
          $overlay.remove();
        }
      } );

      // Render first step.
      renderStep( currentStep );
    }

    $( document ).on( 'click', '#mepr-cancel-order-btn', function() {
      openCancelOrderModal();
    } );

    $( document ).on( 'click', '#mepr-complete-order-btn', function() {
      openCompleteOrderModal();
    } );

    $( document ).on( 'click', '#mepr-resend-receipt-btn', function() {
      var $btn      = $( this );
      var $feedback = $( '#mepr-order-header-feedback' );
      var original  = $btn.text();

      $btn.prop( 'disabled', true ).text( i18n.resend_receipt_sending || 'Sending...' );

      $.post( ajaxUrl, {
        action:   'mepr_resend_cart_receipt',
        nonce:    actionNonce,
        order_id: orderId,
      } )
      .done( function( response ) {
        if ( response.success ) {
          showFeedback( $feedback, i18n.resend_receipt_success || response.data.message, 'success' );
        } else {
          var msg = ( response.data && response.data.message ) ? response.data.message : ( i18n.resend_receipt_error || 'Could not resend the receipt.' );
          showFeedback( $feedback, msg, 'error' );
        }
      } )
      .fail( function() {
        showFeedback( $feedback, i18n.resend_receipt_error || 'Could not resend the receipt. Please try again.', 'error' );
      } )
      .always( function() {
        $btn.prop( 'disabled', false ).text( original );
      } );
    } );

  } );

  // -------------------------------------------------------------------------
  // openCompleteOrderModal — single-step confirmation for offline pending orders
  // -------------------------------------------------------------------------

  function openCompleteOrderModal() {
    var $feedback = $( '#mepr-order-header-feedback' );

    var $overlay = $( '<div class="mepr-order-modal-overlay">' +
      '<div class="mepr-order-modal" role="dialog" aria-modal="true">' +
        orderModalCloseBtnHtml() +
        '<p class="mepr-order-modal__title">' + ( i18n.complete_order_title || 'Mark Order as Complete' ) + '</p>' +
        '<p class="mepr-order-modal__body">' + ( i18n.complete_order_body || 'This will complete the order and send the customer a receipt.' ) + '</p>' +
        '<div class="mepr-order-modal__actions">' +
          '<button type="button" class="button mepr-complete-cancel-btn">' + ( i18n.back_btn || 'Cancel' ) + '</button>' +
          '<button type="button" class="button button-primary mepr-complete-confirm-btn">' + ( i18n.complete_order_btn || 'Complete Order' ) + '</button>' +
        '</div>' +
      '</div>' +
    '</div>' );

    $( 'body' ).append( $overlay );

    $overlay.on( 'click', '.mepr-complete-cancel-btn, .mepr-order-modal__close', function() {
      $overlay.remove();
    } );

    $overlay.on( 'click', function( e ) {
      if ( $( e.target ).is( '.mepr-order-modal-overlay' ) ) {
        $overlay.remove();
      }
    } );

    $overlay.on( 'click', '.mepr-complete-confirm-btn', function() {
      var $btn = $( this );
      $btn.prop( 'disabled', true ).text( i18n.processing || 'Processing...' );

      $.post( ajaxUrl, {
        action:   'mepr_complete_cart_order',
        nonce:    actionNonce,
        order_id: orderId,
      } )
      .done( function( response ) {
        $overlay.remove();
        if ( response.success ) {
          showFeedback( $feedback, i18n.complete_order_success || response.data.message, 'success' );
          updateOrderStatusBadge( response.data.new_status );
          $( '#mepr-complete-order-btn' ).remove();
          reloadAfterAction();
        } else {
          var msg = ( response.data && response.data.message ) ? response.data.message : ( i18n.complete_order_error || 'Could not complete order.' );
          showFeedback( $feedback, msg, 'error' );
        }
      } )
      .fail( function() {
        $overlay.remove();
        showFeedback( $feedback, i18n.complete_order_error || 'Could not complete order. Please try again.', 'error' );
      } );
    } );
  }

  // -------------------------------------------------------------------------
  // Private: update amount refunded display
  // -------------------------------------------------------------------------

  /**
   * Update or show the Amount Refunded row in the totals table.
   *
   * @param {number} addedAmount  The amount being added to the total refunded.
   */
  function updateAmountRefunded( addedAmount, formattedTotal ) {
    var $row  = $( '#mepr-totals-refunded-row' );
    var $cell = $( '#mepr-amount-refunded' );

    // Track the running total numerically. Reading it back from the rendered text broke on
    // any locale whose separators are not "," and "." \u2014 1.250,00 parsed as 1.25.
    if ( amountRefundedTotal === null ) {
      amountRefundedTotal = parseFloat( config.amountRefunded || 0 ) || 0;
    }

    amountRefundedTotal += parseFloat( addedAmount ) || 0;

    // Prefer the server's string: Intl below would group digits by the browser's locale,
    // which need not match the site's.
    $cell.text( formattedTotal ? '\u2212' + formattedTotal : '\u2212' + formatAmount( amountRefundedTotal ) );
    $row.show();
  }

} )( jQuery );
