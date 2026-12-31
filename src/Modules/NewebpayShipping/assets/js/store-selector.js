( function () {
	'use strict';

	if ( ! window.moksafowo_newebpay_shipping ) return;
	const cfg = window.moksafowo_newebpay_shipping;
	const HOST_ID = 'moksafowo-newebpay-shipping-store-host';

	function chosenShippingMethod() {
		const v = window.moksafowoCvsStore.chosenMethod( ( id ) => isNewebPayCvs( id.split( ':' )[0] ) );
		return /^moksafowo_newebpay_shipping_/.test( v ) ? v.split( ':' )[0] : '';
	}

	function isNewebPayCvs( methodId ) {
		return cfg.cvs_methods.indexOf( methodId ) !== -1;
	}

	const M = window.moksafowoCvsStore;

	function carriers() {
		return ( cfg.carriers && cfg.carriers.length ) ? cfg.carriers : [ { ship_type: '1', name: '7-ELEVEN' } ];
	}

	// 藍新的電子地圖靠 ShipType 決定開哪家、地圖內不能切換，所以先讓顧客選超商。
	function carrierButtonsHtml( btnPrefix ) {
		const esc = M.escapeHtml;
		const list = carriers();
		if ( list.length === 1 ) {
			const c = list[ 0 ];
			return `<div class="moksafowo-cvs-store__carriers"><button type="button" class="moksafowo-cvs-store__btn button" data-ship-type="${ esc( c.ship_type ) }">${ esc( btnPrefix ) }（${ esc( c.name ) }）</button></div>`;
		}
		const tip = `<div class="moksafowo-cvs-store__carriers-tip">${ esc( cfg.i18n.pick_carrier ) }</div>`;
		const btns = list.map( ( c ) => `<button type="button" class="moksafowo-cvs-store__carrier button" data-ship-type="${ esc( c.ship_type ) }">${ esc( c.name ) }</button>` ).join( '' );
		return `<div class="moksafowo-cvs-store__carriers">${ tip }<div>${ btns }</div></div>`;
	}

	function renderHost( store ) {
		const host = M.ensureHost( HOST_ID, ( id ) => isNewebPayCvs( id.split( ':' )[0] ) );
		host.innerHTML = M.cardHtml( {
			store: store,
			storeIdLabel: cfg.i18n.store_id,
			noneText: cfg.i18n.none_selected,
			belowHtml: carrierButtonsHtml( store ? cfg.i18n.change : cfg.i18n.select ),
		} );
	}

	function clearHost() {
		const host = document.getElementById( HOST_ID );
		if ( host && host.parentNode ) host.parentNode.removeChild( host );
	}

	function refresh() {
		const method = chosenShippingMethod();
		if ( ! isNewebPayCvs( method ) ) {
			clearHost();
			return;
		}
		renderHost( window.__moksafowoNewebpayStore || cfg.store || null );
	}

	function openMap( shipType ) {
		// 剛切換的運送方式還沒寫回 session，先等購物車更新完。
		M.whenCartIdle( function () {
			sendOpenMap( shipType );
		} );
	}

	function sendOpenMap( shipType ) {
		const fd = new FormData();
		fd.append( 'action', 'moksafowo_newebpay_shipping_open_map' );
		fd.append( 'shipping_method', chosenShippingMethod() );
		fd.append( 'ship_type', shipType || '1' );
		fd.append( 'referrer', window.location.href );
		fd.append( 'nonce', cfg.nonce );
		fetch( cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' } )
			.then( ( r ) => r.json() )
			.then( ( res ) => {
				if ( res.success && res.data && res.data.api_url ) {
					M.submitForm( res.data.api_url, res.data.form_data );
				} else {
					alert( res.data?.message || cfg.i18n.error );
				}
			} )
			.catch( () => alert( cfg.i18n.error ) );
	}

	function onClick( e ) {
		const t = e.target;
		if ( t && t.tagName === 'BUTTON' && t.hasAttribute( 'data-ship-type' ) && t.closest( '#' + HOST_ID ) ) {
			e.preventDefault();
			openMap( t.getAttribute( 'data-ship-type' ) || '1' );
		}
	}

	function resolveToken() {
		const t = new URL( window.location.href ).searchParams.get( cfg.token_query );
		if ( ! t ) return;
		const fd = new FormData();
		fd.append( 'action', 'moksafowo_newebpay_shipping_resolve_token' );
		fd.append( 'token', t );
		fd.append( 'nonce', cfg.nonce );
		fetch( cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' } )
			.then( ( r ) => r.json() )
			.then( ( res ) => {
				if ( ! res || ! res.success ) {
					// token 已被兌換是正常情形，refresh() 會從 session 讀到門市。
					refresh();
					return;
				}
				window.__moksafowoNewebpayStore = res.data;
				refresh();
			} )
			.catch( function () {
				// 不能靜默失敗，否則顧客選了門市卻看到空白。
				refresh();
			} )
			.finally( function () {
				// 避免重新整理時重送失效的 token。
				const u = new URL( window.location.href );
				u.searchParams.delete( cfg.token_query );
				history.replaceState( null, '', u.toString() );
			} );
	}

	document.addEventListener( 'click', onClick );
	// 這個切換是 div role=radio，不會觸發 change。
	document.addEventListener( 'click', ( e ) => {
		if ( e.target && e.target.closest && e.target.closest( '.wc-block-checkout__shipping-method-option' ) ) {
			setTimeout( refresh, 300 );
		}
	} );
	document.addEventListener( 'change', ( e ) => {
		const t = e.target;
		if ( t && (
			t.matches( 'input[name^="shipping_method"]' )
			|| t.matches( 'input[type="radio"][name^="radio-control-"]' )
		) ) {
			setTimeout( refresh, 200 );
		}
	} );
	M.onMethodChange( () => setTimeout( refresh, 0 ) );
	// update_order_review 會換掉整個訂單摘要，卡片要在這個事件後重畫。
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'updated_checkout updated_shipping_method', () => setTimeout( refresh, 0 ) );
	}

	// 區塊結帳載入時會重畫運送區塊，把已放上的卡片一起移除；卡片該在卻不在時補回來。
	let checking = false;
	function restoreHost() {
		if ( checking ) {
			return;
		}
		checking = true;
		setTimeout( () => {
			checking = false;
			if ( isNewebPayCvs( chosenShippingMethod() ) && ! document.getElementById( HOST_ID ) ) {
				refresh();
			}
		}, 200 );
	}
	if ( window.MutationObserver ) {
		new MutationObserver( restoreHost ).observe( document.querySelector( '.wc-block-checkout, .wp-block-woocommerce-checkout, form.checkout' ) || document.body, { childList: true, subtree: true } );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', () => { resolveToken(); refresh(); } );
	} else {
		resolveToken();
		refresh();
	}
}() );
