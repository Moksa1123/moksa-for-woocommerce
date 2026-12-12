jQuery(function ($) {
	'use strict';

	const { __, _x, _n, _nx } = wp.i18n;
	var linepay_admin = {
		init: function () {
			// 測試／正式欄位的顯示由設定頁 CSS 處理。
			$( document ).on( 'click', '.moksafowo-linepay-confirm-btn', function( event ){
				event.preventDefault();
				if ( ! window.confirm( moksafowo_linepay.confirm_msg ) ) {
					return;
				}
				var $btn = $(this);
				var post_id = $btn.data('id');
				$('.linepay-notice').remove();
				$btn.prop('disabled', true);
				if ($.blockUI) {
					$('#woocommerce-linepay-meta-boxes').block({
						message: null,
					});
				}
			$.ajax({
				url: moksafowo_linepay.ajax_url,
				data: {
					action: 'moksafowo_linepay_confirm',
					post_id: post_id,
					security: moksafowo_linepay.confirm_nonce,
				},
				dataType: "json",
				type: 'post',
				success: function (data) {
					if (data.success) {
						alert(data.message);
						window.location.reload();
						return;
					}
					alert(data.message);
					$btn.prop('disabled', false);
				},
				error: function () {
					alert(moksafowo_linepay.error_msg);
					$btn.prop('disabled', false);
				},
				complete: function () {
					if ($.blockUI) {
						$('#woocommerce-linepay-meta-boxes').unblock();
					}
				}
			});

	});

		}
	};

	linepay_admin.init();
});
