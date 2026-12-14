(function( $ ) {
	'use strict';

	// 介面文字由 PHP 翻好傳進來。
	function t( key, a, b ) {
		var all = ( window.moksafowo_payuni_shipping && moksafowo_payuni_shipping.translations ) || {};
		var s   = all[ key ] || key;
		if ( undefined !== a ) {
			s = s.replace( '%1$s', a ).replace( '%s', a );
		}
		if ( undefined !== b ) {
			s = s.replace( '%2$s', b );
		}
		return s;
	}

	// 列印／下載標籤：開新分頁送 PAYUNi，只送一次。
	// 不可以重新載入那個分頁：重載會再送一次取號，黑貓會重複產單或中斷下載。
	$(document).on('click', '.print-label', function(event){
		event.preventDefault();
		window.open(ajaxurl + '?' + $.param({
			action: $(this).data('action'),
			orderids: $(this).data('id'),
			service: $(this).data('service'),
			security: moksafowo_payuni_shipping.security
		}), '_blank');
	});

	$(document).on('click', '.update-delivery-status', function(event){
		event.preventDefault();
		var $btn = $(this);
		if ($btn.prop('disabled')) {
			return;
		}
		$btn.prop('disabled', true);
		$.ajax({
			url: moksafowo_payuni_shipping.ajax_url,
			data: {
				action: 'moksafowo_payuni_shipping_delivery_status',
				post_id: $btn.data('id'),
				security: moksafowo_payuni_shipping.security,
			},
			dataType: "json",
			type: 'post',
			success: function (data) {
				if (data && data.success) {
					window.location.reload();
					return;
				}
				var reason = data ? (typeof data.result === 'string' ? data.result : (typeof data.data === 'string' ? data.data : '')) : '';
				alert(t('shipping_status_update_failed') + ' ' + reason);
				// 失敗也可能寫了備註，重新整理才看得到。
				window.location.reload();
			},
			error: function () {
				alert(t('shipping_status_update_failed'));
				$btn.prop('disabled', false);
			}
		});

	});

	$(document).on('click', '.cancel-shipping', function (event) {

		event.preventDefault();
		var post_id = $(this).data('id');
		$.ajax({
			url: moksafowo_payuni_shipping.ajax_url,
			data: {
				action: 'cancel_shipping_order',
				post_id: post_id,
				security: moksafowo_payuni_shipping.security,
			},
			dataType: "json",
			type: 'post',
			success: function ( data ) {
				console.log(data);
				if (data.success) {

				} else {
					alert( moksafowo_payuni_shipping.translations.cancel_shipping_failed + ' ' + data.result);
				}
				window.location.reload();

			},
			always: function () {}
		});

	});

	$(document).on('change', '#package-spec-select', function(event){
		event.preventDefault();
		var $select = $(this);
		var $cell = $select.closest('td');
		var order_id = $select.data('order-id');
		var package_spec = $select.val();
		var original_value = $select.data('original-value') || $select.find('option:selected').val();
		
		if (!$select.data('original-value')) {
			$select.data('original-value', original_value);
		}
		
		$select.prop('disabled', true);
		$cell.append('<span class="package-spec-loading" style="margin-left: 8px; color: #666;"><span class="spinner" style="visibility: visible; float: none; width: 16px; height: 16px; margin: 0;"></span> ' + moksafowo_payuni_shipping.translations.updating + '</span>');
		
		$.ajax({
			url: moksafowo_payuni_shipping.ajax_url,
			data: {
				action: 'moksafowo_payuni_shipping_update_package_spec',
				order_id: order_id,
				package_spec: package_spec,
				security: moksafowo_payuni_shipping.security,
			},
			dataType: "json",
			type: 'post',
			success: function (data) {
				console.log(data);
				if (data.success) {
					$select.data('original-value', package_spec);

					// 重載整頁，讓備註、meta、狀態與後端一致。
					$('.package-spec-loading').html('<span style="color: #46b450;">✓ ' + moksafowo_payuni_shipping.translations.updated + '</span>');
					setTimeout(function() {
						window.location.reload();
					}, 600);
				} else {
					$('.package-spec-loading').html('<span style="color: #dc3232;">✗ ' + moksafowo_payuni_shipping.translations.update_failed + '</span>');
					$select.val(original_value);
					
					var error_msg = data.result || 'Unknown error';
					setTimeout(function() {
						$('.package-spec-loading').empty().append( $( '<span style="color: #dc3232;"></span>' ).attr( 'title', error_msg ).text( moksafowo_payuni_shipping.translations.update_failed ) );
						setTimeout(function() {
							$('.package-spec-loading').fadeOut(300, function() {
								$(this).remove();
							});
						}, 2000);
					}, 1000);
				}
			},
			error: function() {
				$('.package-spec-loading').html('<span style="color: #dc3232;">✗ ' + moksafowo_payuni_shipping.translations.request_failed + '</span>');
				$select.val(original_value);
				
				setTimeout(function() {
					$('.package-spec-loading').fadeOut(300, function() {
						$(this).remove();
					});
				}, 2000);
			},
			complete: function () {
				$select.prop('disabled', false);
			}
		});
	});

})( jQuery );