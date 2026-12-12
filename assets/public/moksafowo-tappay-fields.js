/* TapPay 信用卡（傳統結帳）：送出前先 getPrime，寫進隱藏欄位再放行。區塊結帳不靠這支。 */

( function ( $ ) {
	'use strict';

	var cfg = window.moksafowoTappaySettings || {};
	var GATEWAY = cfg.gatewayId || 'moksafowo_tappay_credit';
	var I18N = cfg.i18n || {};

	var sdkReady = false;
	var canGetPrime = false;
	var submitting = false;

	function $container() {
		return $( '.moksafowo-tappay-fields[data-moksafowo-tappay-gateway="' + GATEWAY + '"]' );
	}

	function selectedGateway() {
		var checked = $(
			'input[name="payment_method"]:checked'
		).val();
		return checked === GATEWAY;
	}

	function setError( msg ) {
		var $err = $container().find( '.moksafowo-tappay-error' );
		if ( ! $err.length ) {
			return;
		}
		if ( msg ) {
			$err.text( msg ).show();
		} else {
			$err.text( '' ).hide();
		}
	}

	function ensureSdk() {
		if ( sdkReady ) {
			return true;
		}
		if ( typeof window.TPDirect === 'undefined' ) {
			return false;
		}
		try {
			window.TPDirect.setupSDK(
				parseInt( cfg.appId, 10 ) || 0,
				cfg.appKey || '',
				cfg.env === 'production' ? 'production' : 'sandbox'
			);
			sdkReady = true;
		} catch ( e ) {
			sdkReady = true; // 已 setup 過 → 視為就緒。
		}
		return true;
	}

	function mountFields() {
		var $c = $container();
		var $number = $c.find( '#moksafowo-tappay-card-number' );
		if ( ! $c.length || ! $number.length || ! ensureSdk() ) {
			return;
		}
		// 以 DOM 為準判斷要不要重掛：update_order_review 會換掉付款欄位，用 flag 會永遠不重掛。
		if ( $number.children().length > 0 ) {
			return;
		}

		try {
			window.TPDirect.card.setup( {
				fields: {
					number: {
						element: '#moksafowo-tappay-card-number',
						placeholder: '**** **** **** ****',
					},
					expirationDate: {
						element: '#moksafowo-tappay-card-expiry',
						placeholder: 'MM / YY',
					},
					ccv: {
						element: '#moksafowo-tappay-card-ccv',
						placeholder: 'CCV',
					},
				},
				styles: {
					input: {
						color: '#1e1e1e',
						'font-size': '16px',
						'line-height': '1.4',
					},
					'.valid': { color: '#1a7f37' },
					'.invalid': { color: '#b32d2e' },
				},
				isMaskCreditCardNumber: true,
				maskCreditCardNumberRange: {
					beginIndex: 6,
					endIndex: 11,
				},
			} );

			window.TPDirect.card.onUpdate( function ( update ) {
				canGetPrime = !! update.canGetPrime;
				if ( canGetPrime ) {
					setError( '' );
				}
				togglePlaceOrder();
			} );
		} catch ( e ) {
			// 下一次 updated_checkout 會再試。
		}
	}

	function togglePlaceOrder() {
		if ( ! selectedGateway() ) {
			$( '#place_order' ).prop( 'disabled', false );
			return;
		}
		$( '#place_order' ).prop( 'disabled', ! canGetPrime );
	}

	function injectPrimeAndSubmit( $form ) {
		window.TPDirect.card.getPrime( function ( result ) {
			submitting = false;
			if ( result.status !== 0 ) {
				setError(
					result.msg ||
						I18N.primeError ||
						'無法取得付款憑證，請確認卡號。'
				);
				$( '#place_order' ).prop( 'disabled', false );
				return;
			}
			var card = result.card || {};
			var $c = $container();
			$c.find( '.moksafowo-tappay-prime' ).val( card.prime || '' );
			// 文件和 SDK 的鍵名不一致，兩種都收。
			$c.find( '.moksafowo-tappay-bin' ).val( card.bincode || card.bin_code || '' );
			$c.find( '.moksafowo-tappay-last-four' ).val(
				card.lastfour || card.last_four || ''
			);
			$c.find( '.moksafowo-tappay-issuer' ).val( card.issuer || '' );
			$form.trigger( 'submit' );
		} );
	}

	// 一定要綁在 form.checkout：WC 用 triggerHandler 觸發（不冒泡），掛 body 的話訂單會帶空 prime 送出。
	function onPlaceOrder() {
			if ( ! selectedGateway() ) {
				return true;
			}
			var $c = $container();
			var existing = $c.find( '.moksafowo-tappay-prime' ).val();
			if ( existing ) {
				return true; // 已有 prime（getPrime 後 re-submit）→ 放行。
			}
			if ( submitting ) {
				return false;
			}
			if ( ! window.TPDirect || ! window.TPDirect.card ) {
				setError(
					I18N.primeError || 'TapPay SDK 尚未就緒。'
				);
				return false;
			}
			var status =
				window.TPDirect.card.getTappayFieldsStatus();
			if ( status && status.canGetPrime === false ) {
				setError(
					I18N.incomplete || '請完整填寫信用卡資訊。'
				);
				return false;
			}
			submitting = true;
			setError( '' );
			injectPrimeAndSubmit( $( 'form.checkout' ) );
			return false; // 先擋住，getPrime callback 內 re-submit。
	}

	function bindPlaceOrder() {
		var evt = 'checkout_place_order_' + GATEWAY;
		$( 'form.checkout' )
			.off( evt + '.moksafowoTappay' )
			.on( evt + '.moksafowoTappay', onPlaceOrder );
	}

	// 付款頁、變更付款方式頁不會觸發 checkout_place_order_<id>：用 capture 先攔下取 prime 再送一次。
	function bindOrderReview() {
		var form = document.getElementById( 'order_review' );
		if ( ! form || form.getAttribute( 'data-moksafowo-tappay' ) ) {
			return;
		}
		form.setAttribute( 'data-moksafowo-tappay', '1' );
		form.addEventListener(
			'submit',
			function ( e ) {
				if ( ! selectedGateway() ) {
					return;
				}
				if ( $container().find( '.moksafowo-tappay-prime' ).val() ) {
					return;
				}
				e.preventDefault();
				e.stopImmediatePropagation();
				if ( submitting || ! window.TPDirect || ! window.TPDirect.card ) {
					return;
				}
				var status = window.TPDirect.card.getTappayFieldsStatus();
				if ( status && status.canGetPrime === false ) {
					setError( I18N.incomplete || '請完整填寫信用卡資訊。' );
					return;
				}
				submitting = true;
				setError( '' );
				window.TPDirect.card.getPrime( function ( result ) {
					submitting = false;
					if ( result.status !== 0 ) {
						setError( result.msg || I18N.primeError || '無法取得付款憑證，請確認卡號。' );
						return;
					}
					var card = result.card || {};
					var $c = $container();
					$c.find( '.moksafowo-tappay-prime' ).val( card.prime || '' );
					$c.find( '.moksafowo-tappay-bin' ).val( card.bincode || card.bin_code || '' );
					$c.find( '.moksafowo-tappay-last-four' ).val( card.lastfour || card.last_four || '' );
					$c.find( '.moksafowo-tappay-issuer' ).val( card.issuer || '' );
					var btn = document.getElementById( 'place_order' );
					if ( form.requestSubmit ) {
						form.requestSubmit( btn || undefined );
					} else {
						form.submit();
					}
				} );
			},
			true
		);
	}

	$( document.body ).on( 'updated_checkout', function () {
		bindPlaceOrder();
		mountFields();
		togglePlaceOrder();
	} );
	$( document.body ).on( 'change', 'input[name="payment_method"]', function () {
		// 避免用過期的 prime 送單。
		$container().find( '.moksafowo-tappay-prime' ).val( '' );
		mountFields();
		togglePlaceOrder();
	} );

	$( function () {
		bindPlaceOrder();
		bindOrderReview();
		mountFields();
		togglePlaceOrder();
	} );
} )( jQuery );
