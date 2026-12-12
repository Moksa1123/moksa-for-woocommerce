/**
 * TapPay 行動支付（傳統結帳）。裝置不支援時回報給伺服器，is_available() 據此隱藏這個付款方式。
 * 各家 SDK 介面不同，拿到 prime 後跟信用卡一樣直接成交。
 */

( function ( $ ) {
	'use strict';

	var cfg = window.moksafowoTappayDeviceSettings || {};
	var I18N = cfg.i18n || {};

	var sdkReady = false;
	var reported = {};   // gatewayId -> true，避免重複回報
	var prepared = {};   // gatewayId -> true，避免重複 setup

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

	function report( gatewayId, supported ) {
		if ( reported[ gatewayId ] ) {
			return;
		}
		reported[ gatewayId ] = true;
		$.post( cfg.ajax_url, {
			action: 'moksafowo_tappay_device_support',
			nonce: cfg.nonce,
			gateway: gatewayId,
			supported: supported ? 1 : 0
		} ).always( function () {
			if ( ! supported ) {
				// 只有不支援時要刷新（把這個方式藏掉）。
				$( document.body ).trigger( 'update_checkout' );
			}
		} );
	}

	function showError( $box, msg ) {
		$box.find( '.moksafowo-tappay-error' ).text( msg ).show();
	}


	function prepareApplePay( $box, gatewayId, onPrime ) {
		var api = window.TPDirect.paymentRequestApi;
		if ( ! api || ! api.checkAvailability() ) {
			report( gatewayId, false );
			return;
		}
		api.setupApplePay( {
			merchantIdentifier: cfg.applePayMerchantId || '',
			countryCode: 'TW'
		} );
		api.setupPaymentRequest( buildPaymentRequest(), function ( result ) {
			// 瀏覽器支援但沒有可用的卡，一樣不顯示。
			var ok = !! ( result && result.browserSupportPaymentRequest && result.canMakePaymentWithActiveCard );
			report( gatewayId, ok );
			if ( ! ok ) {
				return;
			}
			renderButton( $box, 'apple', function () {
				api.getPrime( function ( r ) {
					if ( ! r || r.status !== 0 || ! r.prime ) {
						showError( $box, ( r && r.msg ) || I18N.prime_failed );
						return;
					}
					onPrime( r.prime );
				} );
			} );
		} );
	}

	function prepareGooglePay( $box, gatewayId, onPrime ) {
		var api = window.TPDirect.googlePay;
		if ( ! api ) {
			report( gatewayId, false );
			return;
		}
		api.setupGooglePay( {
			googleMerchantId: cfg.googleMerchantId || '',
			allowedCardAuthMethods: [ 'PAN_ONLY', 'CRYPTOGRAM_3DS' ],
			merchantName: cfg.googleMerchantName || ''
		} );
		api.setupPaymentRequest( {
			allowedNetworks: [ 'AMEX', 'JCB', 'MASTERCARD', 'VISA' ],
			price: String( cfg.amount || '0' ),
			currency: 'TWD'
		}, function ( err, result ) {
			var ok = ! err && !! ( result && result.canUseGooglePay );
			report( gatewayId, ok );
			if ( ! ok ) {
				return;
			}
			// Google 要求用官方按鈕。
			api.setupGooglePayButton( {
				el: $box.find( '.moksafowo-tappay-devicewallet-button' ).get( 0 ),
				color: 'black',
				type: 'long',
				getPrimeCallback: function ( gErr, prime ) {
					if ( gErr || ! prime ) {
						showError( $box, I18N.prime_failed );
						return;
					}
					onPrime( prime );
				}
			} );
		} );
	}

	function prepareSamsungPay( $box, gatewayId, onPrime ) {
		var api = window.TPDirect.samsungPay;
		if ( ! api || typeof api.setup !== 'function' ) {
			report( gatewayId, false );
			return;
		}
		try {
			api.setup( { country_code: 'tw' } );
			api.setupPaymentRequest( buildPaymentRequest() );
		} catch ( e ) {
			report( gatewayId, false );
			return;
		}
		// Samsung Pay 沒有 checkAvailability：渲染不出按鈕就當作不支援。
		var el = $box.find( '.moksafowo-tappay-devicewallet-button' ).get( 0 );
		try {
			api.setupSamsungPayButton( el, 'buy' );
		} catch ( e2 ) {
			report( gatewayId, false );
			return;
		}
		report( gatewayId, true );
		$( el ).on( 'click', function () {
			api.getPrime( function ( r ) {
				if ( ! r || r.status !== 0 || ! r.prime ) {
					showError( $box, ( r && r.msg ) || I18N.prime_failed );
					return;
				}
				onPrime( r.prime );
			} );
		} );
	}

	function buildPaymentRequest() {
		var amount = String( cfg.amount || '0' );
		return {
			supportedNetworks: [ 'MASTERCARD', 'VISA', 'JCB' ],
			supportedMethods: [ 'apple_pay' ],
			total: {
				label: cfg.merchantLabel || '',
				amount: { currency: 'TWD', value: amount }
			},
			options: {
				requestPayerEmail: false,
				requestPayerName: false,
				requestPayerPhone: false,
				requestShipping: false
			}
		};
	}

	function renderButton( $box, kind, onClick ) {
		var $slot = $box.find( '.moksafowo-tappay-devicewallet-button' );
		if ( $slot.children().length ) {
			return;
		}
		var $btn = $( '<button type="button" class="button moksafowo-tappay-device-btn"></button>' )
			.text( kind === 'apple' ? ( I18N.pay_apple || 'Apple Pay' ) : ( I18N.pay_samsung || 'Samsung Pay' ) );
		$btn.on( 'click', function ( e ) {
			e.preventDefault();
			onClick();
		} );
		$slot.append( $btn );
	}


	function mountAll() {
		if ( ! setupSdk() ) {
			return;
		}
		$( '.moksafowo-tappay-devicewallet' ).each( function () {
			var $box = $( this );
			var gatewayId = $box.data( 'moksafowo-tappay-gateway' );
			var ns = $box.data( 'moksafowo-tappay-sdk' );
			if ( ! gatewayId || prepared[ gatewayId ] ) {
				return;
			}
			prepared[ gatewayId ] = true;

			var onPrime = function ( prime ) {
				$box.find( '.moksafowo-tappay-prime' ).val( prime );
				$( 'form.checkout' ).trigger( 'submit' );
			};

			if ( ns === 'paymentRequestApi' ) {
				prepareApplePay( $box, gatewayId, onPrime );
			} else if ( ns === 'googlePay' ) {
				prepareGooglePay( $box, gatewayId, onPrime );
			} else if ( ns === 'samsungPay' ) {
				prepareSamsungPay( $box, gatewayId, onPrime );
			}
		} );
	}

	/** 顧客直接按「下單購買」時 prime 是空的，在這裡擋下。要綁在 form.checkout（triggerHandler 不冒泡）。 */
	function onPlaceOrder() {
		var selected = $( 'input[name="payment_method"]:checked' ).val();
		var $box = $( '.moksafowo-tappay-devicewallet[data-moksafowo-tappay-gateway="' + selected + '"]' );
		if ( ! $box.length ) {
			return true; // 不是我們的行動支付 —— 完全不介入。
		}
		if ( $box.find( '.moksafowo-tappay-prime' ).val() ) {
			return true; // 按鈕流程已拿到 prime，放行。
		}
		showError( $box, I18N.use_button || 'Please pay with the button above.' );
		return false;
	}

	function bindPlaceOrder() {
		$( 'form.checkout' )
			.off( 'checkout_place_order.moksafowoTappayDevice' )
			.on( 'checkout_place_order.moksafowoTappayDevice', onPlaceOrder );
	}

	$( document.body ).on( 'updated_checkout payment_method_selected', function () {
		// 付款方式重畫後容器是新的。
		prepared = {};
		bindPlaceOrder();
		mountAll();
	} );

	$( function () {
		bindPlaceOrder();
		mountAll();
	} );
} )( jQuery );
