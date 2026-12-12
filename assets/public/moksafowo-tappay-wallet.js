/* TapPay 電子錢包（傳統結帳）：送出時呼叫容器 data-moksafowo-tappay-sdk 指定的 getPrime()。 */

( function ( $ ) {
	'use strict';

	var cfg = window.moksafowoTappayWalletSettings || {};
	var I18N = cfg.i18n || {};

	var sdkReady = false;
	var submitting = false;

	function activeWallet() {
		var selected = $( 'input[name="payment_method"]:checked' ).val();
		if ( ! selected ) {
			return null;
		}
		var $box = $(
			'.moksafowo-tappay-wallet[data-moksafowo-tappay-gateway="' + selected + '"]'
		);
		return $box.length ? $box : null;
	}

	function setupSdk() {
		if ( sdkReady || ! window.TPDirect || ! cfg.appId || ! cfg.appKey ) {
			return sdkReady;
		}
		try {
			window.TPDirect.setupSDK(
				Number( cfg.appId ),
				String( cfg.appKey ),
				cfg.env === 'production' ? 'production' : 'sandbox'
			);
			sdkReady = true;
		} catch ( e ) {
			sdkReady = false;
		}
		return sdkReady;
	}

	function showError( $box, msg ) {
		$box.find( '.moksafowo-tappay-error' ).text( msg ).show();
	}

	function clearError( $box ) {
		$box.find( '.moksafowo-tappay-error' ).text( '' ).hide();
	}

	$( document.body ).on( 'updated_checkout payment_method_selected', function () {
		setupSdk();
	} );

	// 綁在 form.checkout 的 checkout_place_order：WC 自己的 submit handler 先跑，委派攔原生 submit 來不及；triggerHandler 不冒泡，也不能掛 body。
	function onPlaceOrder() {
		var $box = activeWallet();
		if ( ! $box ) {
			return true; // 不是我們的錢包 —— 完全不介入。
		}

		var $prime = $box.find( '.moksafowo-tappay-prime' );
		if ( $prime.val() ) {
			return true; // 已經取到 prime，放行。
		}
		if ( submitting ) {
			return false;
		}

		if ( ! setupSdk() ) {
			showError( $box, I18N.sdk_failed || 'Payment service is unavailable. Please try again later.' );
			return false;
		}

		var ns = $box.data( 'moksafowo-tappay-sdk' );
		if ( ! ns || ! window.TPDirect[ ns ] || typeof window.TPDirect[ ns ].getPrime !== 'function' ) {
			// 商家帳號沒開通時 SDK 不會掛上這個命名空間。
			showError( $box, I18N.not_enabled || 'This payment method is not available on this store.' );
			return false;
		}

		submitting = true;
		clearError( $box );
		var $form = $( 'form.checkout' );

		window.TPDirect[ ns ].getPrime( function ( result ) {
			submitting = false;
			if ( ! result || result.status !== 0 || ! result.prime ) {
				showError(
					$box,
					( result && result.msg ) || I18N.prime_failed || 'Could not start the payment. Please try again.'
				);
				return;
			}
			$prime.val( result.prime );
			$form.trigger( 'submit' );
		} );
		return false; // 先擋住，getPrime callback 內 re-submit。
	}

	function bindPlaceOrder() {
		$( 'form.checkout' )
			.off( 'checkout_place_order.moksafowoTappayWallet' )
			.on( 'checkout_place_order.moksafowoTappayWallet', onPlaceOrder );
	}

	$( document.body ).on( 'updated_checkout', bindPlaceOrder );
	$( bindPlaceOrder );
} )( jQuery );
