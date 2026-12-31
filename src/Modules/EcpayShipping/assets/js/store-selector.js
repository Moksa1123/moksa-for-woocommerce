( function () {
	'use strict';
	if ( ! window.moksafowo_ecpay_shipping ) {
		return;
	}
	const cfg = window.moksafowo_ecpay_shipping;
	const HOST_ID = 'moksafowo-ecpay-shipping-store-host';

	function isCvsMethod( methodId ) {
		if ( ! methodId ) {
			return false;
		}
		const id = String( methodId ).split( ':' )[ 0 ];
		return cfg.cvs_methods.indexOf( id ) !== -1;
	}

	function chosenShippingMethod() {
		return window.moksafowoCvsStore.chosenMethod( isCvsMethod );
	}

	function findHost() {
		// 傳統結帳的 host 在 <tr> 裡，不能用 ensureHost 搬走。
		const existing = document.getElementById( HOST_ID );
		if ( existing && existing.closest( 'tr.moksafowo-ecpay-shipping-store-row' ) ) {
			return existing;
		}
		return window.moksafowoCvsStore ? window.moksafowoCvsStore.ensureHost( HOST_ID ) : null;
	}

	function showRow( show ) {
		const row = document.querySelector( '.moksafowo-ecpay-shipping-store-row' );
		if ( row ) {
			row.style.display = show ? '' : 'none';
		}
	}

	function paint( store ) {
		const host = findHost();
		if ( ! host ) {
			return;
		}
		showRow( true );

		const M = window.moksafowoCvsStore;
		const btnLabel = store && store.id ? cfg.i18n.change : cfg.i18n.select;
		const rightHtml = '<button type="button" class="button moksafowo-cvs-store__btn">' + M.escapeHtml( btnLabel ) + '</button>';
		host.innerHTML = M.cardHtml( {
			store: store,
			storeIdLabel: cfg.i18n.store_id,
			noneText: cfg.i18n.none_selected,
			rightHtml: rightHtml,
		} );
		const btn = host.querySelector( '.moksafowo-cvs-store__btn' );
		if ( btn ) {
			btn.addEventListener( 'click', onSelect );
		}
	}

	function clear() {
		const host = document.getElementById( HOST_ID );
		if ( host ) {
			host.innerHTML = '';
			// 區塊結帳的 host 沒有 <tr> 可隱藏，清空後要整個移除。
			const tr = host.closest( 'tr.moksafowo-ecpay-shipping-store-row' );
			if ( ! tr ) {
				host.remove();
			}
		}
		showRow( false );
	}

	function onSelect( e ) {
		e.preventDefault();
		const method = chosenShippingMethod();
		if ( ! isCvsMethod( method ) ) {
			return;
		}
		const fd = new FormData();
		fd.append( 'action', 'moksafowo_ecpay_shipping_open_map' );
		fd.append( 'shipping_method', method );
		fd.append( 'nonce', cfg.nonce );
		fd.append( 'referrer', window.location.href );
		// 區塊結帳換付款方式不會寫回 session，由前端帶，地圖才知道要不要只列代收門市。
		let payment = '';
		try {
			payment = window.wp && wp.data && wp.data.select( 'wc/store/payment' ) ? wp.data.select( 'wc/store/payment' ).getActivePaymentMethod() : '';
		} catch ( e ) {} // 傳統結帳沒有這個 store。
		if ( ! payment ) {
			const classicPay = document.querySelector( 'input[name="payment_method"]:checked' );
			payment = classicPay ? classicPay.value : '';
		}
		fd.append( 'payment_method', payment || '' );
		window.moksafowoCvsStore.whenCartIdle( function () {
			fetch( cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( resp ) {
					if ( ! resp || ! resp.success ) {
						alert( ( resp && resp.data && resp.data.message ) || cfg.i18n.error );
						return;
					}
					window.moksafowoCvsStore.submitForm( resp.data.api_url, resp.data.form_data );
				} )
				.catch( function () { alert( cfg.i18n.error ); } );
		} );
	}

	function readToken() {
		try {
			return new URL( window.location.href ).searchParams.get( cfg.token_query ) || '';
		} catch ( _ ) {
			return '';
		}
	}

	function cleanToken() {
		try {
			const url = new URL( window.location.href );
			url.searchParams.delete( cfg.token_query );
			window.history.replaceState( null, '', url.toString() );
		} catch ( _ ) { /* noop */ }
	}

	// token 已在伺服器端兌換進 session，這裡只清掉網址上的 token。
	function fetchStore( cb ) {
		if ( readToken() ) {
			cleanToken();
		}
		sessionLookup( cb );
	}

	function sessionLookup( cb ) {
		const fd = new FormData();
		fd.append( 'action', 'moksafowo_ecpay_shipping_get_store' );
		fd.append( 'nonce', cfg.nonce );
		fd.append( 'shipping_method', chosenShippingMethod() || '' );
		fetch( cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( resp ) {
				cb( resp && resp.success && resp.data ? resp.data : null );
			} )
			.catch( function () { cb( null ); } );
	}

	let renderQueued = false;
	let lastStore = null;
	function render() {
		const method = chosenShippingMethod();
		if ( ! isCvsMethod( method ) ) {
			lastStore = null;
			clear();
			return;
		}
		// 換成別家超商時，前一家選的門市不能沿用。
		const bare = function ( id ) { return String( id || '' ).split( ':' )[ 0 ]; };
		if ( lastStore && lastStore.method_id && bare( lastStore.method_id ) !== bare( method ) ) {
			lastStore = null;
		}
		fetchStore( function ( store ) {
			// 等回應時已經換成別的運送方式，那次會自己重畫。
			if ( chosenShippingMethod() !== method ) {
				return;
			}
			// 併發時慢的請求可能在 session 寫入前查詢，不能讓空結果蓋掉已有門市。
			if ( ( ! store || ! store.id ) && lastStore ) {
				return;
			}
			lastStore = store && store.id ? store : null;
			paint( lastStore );
		} );
	}
	function scheduleRender() {
		if ( renderQueued ) {
			return;
		}
		renderQueued = true;
		setTimeout( function () {
			renderQueued = false;
			render();
		}, 50 );
	}

	function init() {
		scheduleRender();
		setTimeout( render, 500 );
		setTimeout( render, 1500 );

		document.addEventListener( 'change', function ( e ) {
			const t = e.target;
			if ( ! t || ! t.matches ) {
				return;
			}
			if (
				t.matches( 'input[name^="shipping_method"]' ) ||
				t.matches( '.wc-block-components-shipping-rates-control input[type="radio"]' )
			) {
				scheduleRender();
			}
		} );
		// 區塊結帳的「運送／取貨」切換是 div，不會觸發 change。
		document.addEventListener( 'click', function ( e ) {
			if ( e.target && e.target.closest && e.target.closest( '.wc-block-checkout__shipping-method-option' ) ) {
				setTimeout( render, 300 );
			}
		} );
		window.moksafowoCvsStore.onMethodChange( scheduleRender );
		if ( window.jQuery ) {
			window.jQuery( document.body ).on( 'updated_checkout updated_shipping_method', scheduleRender );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
