/* global MeprAccountPaymentMethods, jQuery */
/**
 * Account — Saved payment methods.
 *
 * Confirm UX follows cart modal peers (shop ATC modal / admin order modal):
 * JS builds a mepr-ds-modal shell, appends to body, removes on dismiss.
 */
( function( $ ) {
  'use strict';

  var config  = typeof MeprAccountPaymentMethods !== 'undefined' ? MeprAccountPaymentMethods : {};
  var ajaxUrl = config.ajaxUrl || '';
  var i18n    = config.i18n || {};

  var $wrap   = $( '.mepr-payment-methods-wrap' );
  var $notice = $wrap.find( '.mepr-pm-notice' );
  var PENDING_DELETE_CLASS = 'mepr-pm-row--pending-delete';

  if ( ! $wrap.length ) {
    return;
  }

  /**
   * Clear pending-delete row highlight (only one row at a time).
   */
  function clearPendingDeleteHighlight() {
    $wrap.find( '.' + PENDING_DELETE_CLASS ).removeClass( PENDING_DELETE_CLASS );
  }

  /**
   * Escape a string for use inside an HTML double-quoted attribute.
   *
   * @param  {string} str
   * @returns {string}
   */
  function escAttr( str ) {
    return String( str )
      .replace( /&/g, '&amp;' )
      .replace( /"/g, '&quot;' )
      .replace( /</g, '&lt;' );
  }

  /**
   * Replace the first %s placeholder (WordPress sprintf-style).
   *
   * @param  {string} template
   * @param  {string} value
   * @returns {string}
   */
  function sprintfS( template, value ) {
    return String( template ).replace( '%s', value );
  }

  function showNotice( msg, isError ) {
    $notice
      .removeClass( 'mepr-pm-notice--error mepr-pm-notice--success' )
      .addClass( isError ? 'mepr-pm-notice--error' : 'mepr-pm-notice--success' )
      .text( msg )
      .show();
    setTimeout( function() {
      $notice.hide();
    }, 5000 );
  }

  /**
   * Open a destructive confirm modal (mepr-ds-modal).
   * Peer: openOrderModal() in js/admin/cart-orders.js / shop ATC modal.
   *
   * @param {Object}   opts
   * @param {string}   opts.title
   * @param {string}   opts.message
   * @param {Function} opts.onConfirm
   */
  function openConfirmModal( opts ) {
    var title     = opts.title || '';
    var message   = opts.message || '';
    var onConfirm = opts.onConfirm;
    var closeLabel = escAttr( i18n.close || 'Close' );

    closeConfirmModal();

    var $overlay = $(
      '<div id="mepr-pm-delete-modal" class="mepr-ds-modal-overlay" role="presentation">' +
        '<div class="mepr-ds-modal" role="dialog" aria-modal="true" aria-labelledby="mepr-pm-delete-title">' +
          '<button type="button" class="mepr-ds-modal__close mepr-pm-delete-modal__close" aria-label="' + closeLabel + '">' +
            '<span aria-hidden="true">&times;</span>' +
          '</button>' +
          '<div class="mepr-ds-modal__header">' +
            '<h3 id="mepr-pm-delete-title" class="mepr-ds-modal__title"></h3>' +
          '</div>' +
          '<div class="mepr-ds-modal__body">' +
            '<p class="mepr-pm-delete-modal__message"></p>' +
          '</div>' +
          '<div class="mepr-ds-modal__footer">' +
            '<button type="button" class="mepr-ds-btn mepr-ds-btn--secondary mepr-pm-delete-modal__cancel"></button>' +
            '<button type="button" class="mepr-ds-btn mepr-ds-btn--destructive mepr-pm-delete-modal__confirm"></button>' +
          '</div>' +
        '</div>' +
      '</div>'
    );

    $overlay.find( '.mepr-ds-modal__title' ).text( title );
    $overlay.find( '.mepr-pm-delete-modal__message' ).text( message );
    $overlay.find( '.mepr-pm-delete-modal__cancel' ).text( i18n.cancel || 'Cancel' );
    $overlay.find( '.mepr-pm-delete-modal__confirm' ).text( i18n.confirm || 'Confirm' );

    $( 'body' ).append( $overlay );
    $overlay.find( '.mepr-pm-delete-modal__cancel' ).trigger( 'focus' );

    function dismiss() {
      closeConfirmModal();
    }

    $overlay.on( 'click', '.mepr-pm-delete-modal__cancel, .mepr-pm-delete-modal__close', dismiss );

    $overlay.on( 'click', function( e ) {
      if ( $( e.target ).is( '#mepr-pm-delete-modal' ) ) {
        dismiss();
      }
    } );

    $overlay.on( 'click', '.mepr-pm-delete-modal__confirm', function() {
      dismiss();
      if ( typeof onConfirm === 'function' ) {
        onConfirm();
      }
    } );

    $( document ).on( 'keydown.meprPmConfirmModal', function( e ) {
      if ( e.key === 'Escape' ) {
        dismiss();
      }
    } );
  }

  function closeConfirmModal() {
    $( '#mepr-pm-delete-modal' ).remove();
    $( document ).off( 'keydown.meprPmConfirmModal' );
    clearPendingDeleteHighlight();
  }

  function deletePaymentMethod( $btn, methodId, nonce ) {
    $btn.prop( 'disabled', true ).text( i18n.removing || 'Removing...' );

    $.post(
      ajaxUrl,
      {
        action: 'mepr_delete_payment_method',
        method_id: methodId,
        nonce: nonce,
      },
      function( response ) {
        if ( response.success ) {
          $btn.closest( '.mepr-pm-row' ).fadeOut( 300, function() {
            $( this ).remove();
            if ( $( '#mepr-pm-list .mepr-pm-row' ).length === 0 ) {
              location.reload();
            }
          } );
        } else {
          showNotice(
            ( response.data && response.data.message ) ? response.data.message : ( i18n.error || 'An error occurred.' ),
            true
          );
          $btn.prop( 'disabled', false ).text( i18n.delete || 'Delete' );
        }
      }
    );
  }

  // Set Default.
  $wrap.on( 'click', '.mepr-pm-set-default-btn', function() {
    var $btn     = $( this );
    var methodId = $btn.data( 'method-id' );
    var nonce    = $btn.data( 'nonce' );

    $btn.prop( 'disabled', true ).text( i18n.saving || 'Saving...' );

    $.post(
      ajaxUrl,
      {
        action: 'mepr_set_default_payment_method',
        method_id: methodId,
        nonce: nonce,
      },
      function( response ) {
        if ( response.success ) {
          location.reload();
        } else {
          showNotice(
            ( response.data && response.data.message ) ? response.data.message : ( i18n.error || 'An error occurred.' ),
            true
          );
          $btn.prop( 'disabled', false ).text( i18n.set_default || 'Set Default' );
        }
      }
    );
  } );

  // Delete — open DS confirm modal (not window.confirm).
  $wrap.on( 'click', '.mepr-pm-delete-btn', function() {
    var $btn  = $( this );
    var $row  = $btn.closest( '.mepr-pm-row' );
    var label = $btn.data( 'label' ) || '';
    var message;

    if ( label && i18n.confirm_delete ) {
      message = sprintfS( i18n.confirm_delete, label );
    } else {
      message = i18n.confirm_delete_fallback || 'Are you sure you want to remove this payment method?';
    }

    openConfirmModal( {
      title: i18n.delete_title || 'Delete payment method',
      message: message,
      onConfirm: function() {
        deletePaymentMethod( $btn, $btn.data( 'method-id' ), $btn.data( 'nonce' ) );
      },
    } );

    // Highlight row while confirm modal is open (cleared in closeConfirmModal).
    clearPendingDeleteHighlight();
    $row.addClass( PENDING_DELETE_CLASS );
  } );
}( jQuery ) );
