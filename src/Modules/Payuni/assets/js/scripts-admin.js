jQuery(function ($) {
	'use strict';

	const { __, _x, _n, _nx } = wp.i18n;
	/**
	 * Object to handle PAYUNi admin functions.
	 */
	var moksafowo_payuni_admin = {
		/**
		 * Initialize.
		 */
		init: function () {
			// 測試／正式欄位的顯示由設定頁的 CSS 依開關決定（Settings\EnvBanner），這裡不處理。
			$( document ).on( 'click', '#moksafowo-payuni-query-btn', function( event ){
				event.preventDefault();
				var $btn = $(this);
				var order_id = $btn.data('id');
				$btn.prop('disabled', true);
				if ($.blockUI) {
					$('#moksafowo-payuni-order-meta-boxes').block({
						message: null,
					});
				}
				$.ajax({
					url: moksafowo_payuni.ajax_url,
					data: {
						action: 'moksafowo_payuni_query',
						order_id: order_id,
						security: moksafowo_payuni.query_nonce,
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
						alert(moksafowo_payuni.error_msg);
						$btn.prop('disabled', false);
					},
					complete: function () {
						if ($.blockUI) {
							$('#moksafowo-payuni-order-meta-boxes').unblock();
						}
					}
				});//ajax

			});

        }//init
    };

	moksafowo_payuni_admin.init();
});
