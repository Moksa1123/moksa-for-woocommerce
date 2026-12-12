/* Shopline Payments 顧客自行換卡：1 元驗卡綁卡，結果以 webhook 為準。 */
( function ( $ ) {
	'use strict';

	var cfg = window.moksafowoSlpCardChange || {};
	var I18N = cfg.i18n || {};
	var payment = null;
	var busy = false;

	function setError( msg ) {
		var $err = $( '.moksafowo-slp-card-change .moksafowo-slp-error' );
		if ( msg ) {
			$err.text( msg ).show();
		} else {
			$err.text( '' ).hide();
		}
	}

	function setBusy( state ) {
		busy = state;
		$( '.moksafowo-slp-card-change-submit' ).prop( 'disabled', state );
	}

	function mount() {
		if ( ! window.ShoplinePayments || ! document.getElementById( 'moksafowo-slp-card-change-container' ) ) {
			setError( I18N.loadError );
			return;
		}
		window
			.ShoplinePayments( {
				clientKey: cfg.clientKey,
				merchantId: cfg.merchantId,
				paymentMethod: 'CreditCard',
				currency: 'TWD',
				amount: 100,
				element: '#moksafowo-slp-card-change-container',
				env: cfg.env === 'production' ? 'production' : 'sandbox',
				paymentInstrument: {
					bindCard: {
						enable: true,
						protocol: {
							switchVisible: false,
							textType: { paymentAgreement: true, subscribeAgreement: true },
						},
					},
				},
			} )
			.then( function ( res ) {
				if ( ! res || res.error ) {
					setError( I18N.loadError );
					return;
				}
				payment = res.payment;
			} )
			.catch( function () {
				setError( I18N.loadError );
			} );
	}

	function fail( msg ) {
		setBusy( false );
		setError( msg || I18N.payError );
	}

	function submit() {
		if ( busy || ! payment ) {
			return;
		}
		setError( '' );
		setBusy( true );
		payment
			.createPayment()
			.then( function ( res ) {
				// 卡號有誤時 SDK 會自己提示。
				if ( ! res || res.error || ! res.paySession ) {
					setBusy( false );
					return;
				}
				var session = typeof res.paySession === 'string' ? res.paySession : JSON.stringify( res.paySession );
				$.post( cfg.startUrl, {
					subscription_id: cfg.subscriptionId,
					nonce: cfg.nonce,
					pay_session: session,
				} )
					.done( function ( r ) {
						if ( ! r || ! r.success || ! r.data ) {
							fail( r && r.data && r.data.message );
							return;
						}
						var next = r.data.nextAction;
						if ( ! next ) {
							window.location = r.data.redirect;
							return;
						}
						try {
							next = JSON.parse( next );
						} catch ( e ) {}
						payment
							.pay( next )
							.then( function ( p ) {
								if ( p && p.error ) {
									fail();
									return;
								}
								// SDK 沒導走時才手動回訂閱頁。
								window.location = r.data.redirect;
							} )
							.catch( function () {
								fail();
							} );
					} )
					.fail( function ( xhr ) {
						fail( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message );
					} );
			} )
			.catch( function () {
				fail();
			} );
	}

	$( function () {
		mount();
		$( document.body ).on( 'click', '.moksafowo-slp-card-change-submit', submit );
	} );
} )( jQuery );
