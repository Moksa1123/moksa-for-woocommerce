/* 綠界信用卡交易動作：查詢狀態後依回傳的 Status 顯示可用的按鈕。 */
(function ($) {
  'use strict';

  if (typeof moksafowoEcpayCreditLifecycle === 'undefined' || !moksafowoEcpayCreditLifecycle.ajaxUrl) {
    return;
  }

  const i18n = moksafowoEcpayCreditLifecycle.i18n || {};

  function ajax(action, payload) {
    return $.ajax({
      url: moksafowoEcpayCreditLifecycle.ajaxUrl,
      method: 'POST',
      dataType: 'json',
      data: $.extend({ action: action }, payload),
    });
  }

  function getRoot(el) {
    return $(el).closest('.moksafowo-ecpay-credit-lifecycle');
  }

  function setBusy($root, busy) {
    $root.find('button').prop('disabled', !!busy);
  }

  function showError($root, msg) {
    $root.find('.moksafowo-ecpay-credit-lifecycle__error').remove();
    $root.append(
      $('<p>')
        .addClass('moksafowo-ecpay-credit-lifecycle__error')
        .css({ color: '#d63638', margin: '8px 0 0', fontSize: '12px' })
        .text((i18n.genericErr || 'Error: ') + msg)
    );
  }

  function refresh($root) {
    const orderId = $root.data('order-id');
    const nonce = $root.data('nonce');
    setBusy($root, true);
    $root.find('.moksafowo-ecpay-credit-lifecycle__error').remove();
    return ajax('moksafowo_ecpay_credit_query', { order_id: orderId, nonce: nonce })
      .done(function (resp) {
        if (resp && resp.success && resp.data && resp.data.html) {
          $root.html(resp.data.html);
        } else {
          showError($root, (resp && resp.data && resp.data.message) || '');
        }
      })
      .fail(function () {
        showError($root, 'network');
      })
      .always(function () {
        setBusy($root, false);
      });
  }

  $(document).on('click', '.moksafowo-ecpay-credit-lifecycle__refresh', function (e) {
    e.preventDefault();
    refresh(getRoot(this));
  });

  $(document).on('click', '.moksafowo-ecpay-credit-lifecycle__action', function (e) {
    e.preventDefault();
    const $btn = $(this);
    const $root = getRoot($btn);
    const action = $btn.data('action');
    const orderId = $root.data('order-id');
    const nonce = $root.data('nonce');

    let amount = 0;
    let confirmMsg = '';
    if ('R' === action) {
      amount = parseInt($root.find('.moksafowo-ecpay-credit-lifecycle__amount').val(), 10) || 0;
      if (amount <= 0) {
        window.alert(i18n.refundAmtErr || 'Amount must be > 0');
        return;
      }
      confirmMsg = (i18n.refundConfirm || 'Refund? ') + 'NT$' + amount;
    } else if ('N' === action) {
      confirmMsg = i18n.cancelConfirm || 'Cancel authorization?';
    } else if ('C' === action) {
      confirmMsg = i18n.closureConfirm || 'Capture?';
    }
    if (!window.confirm(confirmMsg)) {
      return;
    }

    setBusy($root, true);
    $root.find('.moksafowo-ecpay-credit-lifecycle__error').remove();

    ajax('moksafowo_ecpay_credit_action', {
      order_id: orderId,
      nonce: nonce,
      credit_action: action,
      amount: amount,
      token: $btn.closest('.moksafowo-ecpay-credit-lifecycle__actions').data('token'),
    })
      .done(function (resp) {
        if (resp && resp.success && resp.data && resp.data.html) {
          $root.html(resp.data.html);
        } else {
          showError($root, (resp && resp.data && resp.data.message) || '');
        }
      })
      .fail(function () {
        showError($root, 'network');
      })
      .always(function () {
        setBusy($root, false);
      });
  });
})(jQuery);
