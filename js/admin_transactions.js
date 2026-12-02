jQuery(document).ready(function($) {
  // Server error messages arrive HTML-escaped; alert() shows plain text.
  function decodeText(html) {
    return new DOMParser().parseFromString(html, 'text/html').documentElement.textContent;
  }

  function updateStatusClass(element, newStatus) {
    jQuery(element).removeClass(function (i, className) {
        return (className.match(/\bmepr_status_\S+/g) || []).join(' ');
    }).addClass('mepr_status_' + newStatus);
  }

  //Click initial status field, show select
  jQuery('.status_initial').click(function() {
    var i = jQuery(this).attr('data-value');
    jQuery(this).hide();
    jQuery('.status_editable_'+i).show();
    return false;
  });

  //Click cancel
  jQuery('.cancel_change').click(function() {
    var i = jQuery(this).attr('data-value');
    jQuery('div.status_editable_' + i).hide();
    jQuery('div.status_initial_' + i).show();
  });

  //Saving status field
  jQuery('.status_save').click(function() {
    var i = jQuery(this).attr('data-value');
    var $statusEdit = jQuery('.status_edit_'+i);
    var v = $statusEdit.val();
    var isCartTxn = $statusEdit.data('cart-txn') == 1 || $statusEdit.attr('data-cart-txn') === '1';

    // Cart → Refunded: confirm only when the line still has refundable remaining.
    // The row sends 0 when the server won't send money to the gateway, so there is nothing to confirm.
    if (isCartTxn && v === 'refunded') {
      var remaining = parseFloat($statusEdit.attr('data-refundable-remaining'));
      if (isNaN(remaining)) {
        remaining = parseFloat($statusEdit.data('refundable-remaining'));
      }
      if (remaining > 0) {
        var confirmMsg = (MeprTxn.cart_refund_confirm || MeprTxn.refund_txn);
        if (!window.confirm(confirmMsg)) {
          return false;
        }
      }
    }

    var data = {
             action: 'mepr_edit_status',
             id: i,
             value: v,
             edit_txn_status_nonce: MeprTxn.edit_txn_status_nonce
    };
    jQuery('.status_editable_'+i).hide();
    jQuery('.status_saving_'+i).show();
    jQuery.post(ajaxurl, data)
      .done(function(response) {
        var status = v;
        var notice = '';

        // Soft success (e.g. already-refunded status correction) returns JSON via wp_send_json_success.
        if (response && typeof response === 'object' && response.success && response.data) {
          status = response.data.status || v;
          notice = response.data.message || '';
        } else {
          status = (response || '').toString().replace(/^\s+|\s+$/g, '') || v; //Trim whitespace
        }

        var label = (status === 'refunded' && MeprTxn.refunded_text) ? MeprTxn.refunded_text : status;

        $statusEdit.val(status);
        jQuery('.status_initial_'+i+' a').html(label);
        jQuery('.status_saving_'+i).hide();
        jQuery('.status_initial_'+i).show();
        updateStatusClass(jQuery('.status_initial_'+i), status);

        if (notice) {
          alert(notice);
        }
      })
      .fail(function(xhr) {
        var msg = (xhr && xhr.responseText) ? xhr.responseText.replace(/^\s+|\s+$/g, '') : '';
        jQuery('.status_saving_'+i).hide();
        jQuery('.status_editable_'+i).hide();
        jQuery('.status_initial_'+i).show();
        if (msg) {
          alert(msg);
        } else if (isCartTxn && v === 'refunded' && MeprTxn.refund_txn_error) {
          alert(MeprTxn.refund_txn_error);
        }
      });
    return false;
  });

  jQuery('a.remove-txn-row').click(function(e) {
    e.preventDefault();
    var transactionId = jQuery(this).attr('data-value');
    var cartOrderId   = jQuery(this).attr('data-cart-order-id');
    // Cart transactions are a line item of an order — warn that deletion affects the order.
    var modalTitle    = cartOrderId ? MeprTxn.del_cart_txn_title : MeprTxn.del_txn_title;
    var modalMessage  = cartOrderId ? MeprTxn.del_cart_txn.replace('%s', cartOrderId) : MeprTxn.del_txn;
      window.MeprModal({
        title: modalTitle,
        message: modalMessage,
        confirmText: MeprTxn.confirm_text,
        cancelText: MeprTxn.cancel_text,
        isDestructive: true,
        ajaxData: {
          action: 'mepr_delete_transaction',
          id: transactionId,
          mepr_transactions_nonce: MeprTxn.delete_transaction_nonce
        },
        onError: function() {
          alert(MeprTxn.del_txn_error);
        },
        onSuccess: function() {
          jQuery('tr#record_' + transactionId).fadeOut('slow');
        }
      });
    }
  );
  //Resend TXN Email JS
  jQuery('a.mepr_resend_txn_email').click(function() {
    var i = jQuery(this).attr('data-value');

    jQuery('tr#record_' + i + ' .mepr_loader').show();

    var data = {
      action: 'mepr_resend_txn_email',
      id: i,
      mepr_transactions_nonce: MeprTxn.resend_txn_email_nonce
    };

    jQuery.post(ajaxurl, data, function(response) {
      var trimmed_data = response.replace(/^\s+|\s+$/g, ''); //Trim whitespace

      jQuery('tr#record_' + i + ' .mepr_loader').hide();

      alert(trimmed_data);
    });

    return false;
  });

  //Send Welcome Email
  jQuery('a.mepr_send_welcome_email').click(function() {
    var i = jQuery(this).attr('data-value');

    jQuery('tr#record_' + i + ' .mepr_loader').show();

    var data = {
      action: 'mepr_send_welcome_email',
      id: i,
      mepr_transactions_nonce: MeprTxn.send_welcome_email_nonce
    };

    jQuery.post(ajaxurl, data, function(response) {
      var trimmed_data = response.replace(/^\s+|\s+$/g, ''); //Trim whitespace

      jQuery('tr#record_' + i + ' .mepr_loader').hide();

      alert(trimmed_data);
    });

    return false;
  });


  // Refund TXN JS
  jQuery('a.mepr-refund-txn').click(function(e) {
    e.preventDefault();
    var transactionId = jQuery(this).attr('data-value');
    window.MeprModal({
      title: MeprTxn.refund_txn_title,
      message: MeprTxn.refund_txn,
      confirmText: MeprTxn.confirm_text,
      cancelText: MeprTxn.cancel_text,
      ajaxData: {
        action: 'mepr_refund_transaction',
        id: transactionId,
        refund_txn_nonce: MeprTxn.refund_txn_nonce
      },
      onError: function(response) {
        alert(MeprTxn.refund_txn_error + ": " + decodeText(response));
      },
      onSuccess: function() {
        jQuery('div.status_initial_' + transactionId + ' a').text(MeprTxn.refunded_text);
        jQuery('select.status_edit_' + transactionId).val('refunded');
        jQuery('tr#record_' + transactionId + ' .mepr-refund-txn-action').remove();
        jQuery('tr#record_' + transactionId + ' .mepr-refund-txn-and-cancel-sub-action').remove();
        alert(MeprTxn.refund_txn_success);
      }
    });
  });

  // Refund TXN & Cancel SUB JS
  jQuery('a.mepr-refund-txn-and-cancel-sub').click(function(e) {
    e.preventDefault();
    var transactionId = jQuery(this).attr('data-value');
    window.MeprModal({
      title: MeprTxn.refund_txn_and_cancel_sub_title,
      message: MeprTxn.refund_txn_and_cancel_sub,
      confirmText: MeprTxn.confirm_text,
      cancelText: MeprTxn.cancel_text,
      ajaxData: {
        action: 'mepr_refund_txn_and_cancel_sub',
        id: transactionId,
        refund_txn_cancel_sub_nonce: MeprTxn.refund_txn_cancel_sub_nonce
      },
      onError: function(response) {
        alert(MeprTxn.refund_txn_error + ": " + decodeText(response));
      },
      onSuccess: function() {
        jQuery('div.status_initial_' + transactionId + ' a').text(MeprTxn.refunded_text);
        jQuery('select.status_edit_' + transactionId).val('refunded');
        jQuery('tr#record_' + transactionId + ' .mepr-refund-txn-action').remove();
        jQuery('tr#record_' + transactionId + ' .mepr-refund-txn-and-cancel-sub-action').remove();
        alert(MeprTxn.refund_txn_and_cancel_sub_success);
      }
    });
    return false;
  });

  if($.fn.tooltipster) {
    $('.wp_list_mepr_transactions .column-col_trans_num > a').each(function () {
      var $link = $(this),
          tooltip_text = $link.data('tooltip-text'),
          order_trans_num = $link.data('order-trans-num');

      if(tooltip_text && order_trans_num) {
        var $content = $('<span>').text(tooltip_text);

        if(window.ClipboardJS) {
          var $icon = $('<i class="mp-clipboardjs mp-icon mp-icon-clipboard mp-16"></i>').attr('data-clipboard-text', order_trans_num).attr('title', MeprTxn.click_to_copy),
              clipboard = new ClipboardJS($icon.get(0)),
              timeout;

          clipboard.on('success', function () {
            clearTimeout(timeout);

            $icon.removeClass('mp-icon-clipboard').addClass('mp-icon-ok');

            timeout = setTimeout(function () {
              $icon.removeClass('mp-icon-ok').addClass('mp-icon-clipboard');
            }, 1000);
          });

          $content = $content.add($icon);
        }

        $link.tooltipster({
          theme: ['tooltipster-borderless', 'mepr-order-trans-num-tooltip'],
          content: $content,
          interactive: true
        });
      }
    });
  }
});
