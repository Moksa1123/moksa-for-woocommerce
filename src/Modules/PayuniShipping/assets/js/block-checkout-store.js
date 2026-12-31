/**
 * 區塊結帳選店。不用 MutationObserver（會和 React 互踩弄壞「運送／取貨」tab）；
 * host 放在 React 樹外面，才不會被 reconcile 掉。
 */
( function () {
	'use strict';

	if ( ! window.moksafowo_payuni_block ) {
		return;
	}
	const cfg = window.moksafowo_payuni_block;
	const HOST_ID = 'moksafowo-payuni-block-store-host';

	function isCvs( methodId ) {
		return typeof methodId === 'string' && methodId.indexOf( cfg.cvs_method_prefix ) !== -1;
	}

	const M = window.moksafowoCvsStore;

	function removeHost() {
		const host = document.getElementById( HOST_ID );
		if ( host && host.parentNode ) {
			host.parentNode.removeChild( host );
		}
	}

	function paint( store ) {
		const host = M.ensureHost( HOST_ID );
		if ( ! host ) {
			return;
		}
		host.classList.toggle( 'is-selected', !! ( store && store.id ) );
		// 內容沒變就不重建，否則按鈕被換掉、點擊會落空。
		const sig = store && store.id ? String( store.id ) : '-';
		if ( host.getAttribute( 'data-sig' ) === sig && host.querySelector( '.moksafowo-cvs-store__btn' ) ) {
			return;
		}
		host.setAttribute( 'data-sig', sig );
		const rightHtml = '<button type="button" class="moksafowo-cvs-store__btn button wp-element-button">'
			+ M.escapeHtml( store && store.id ? cfg.i18n.change : cfg.i18n.select ) + '</button>';
		host.innerHTML = M.cardHtml( {
			store: store,
			storeIdLabel: cfg.i18n.store_id_label,
			noneText: cfg.i18n.none,
			rightHtml: rightHtml,
		} );
		const btn = host.querySelector( '.moksafowo-cvs-store__btn' );
		if ( btn ) {
			btn.addEventListener( 'click', onOpenMap );
		}
	}

	function onOpenMap( e ) {
		e.preventDefault();
		// 伺服器只認 session 已選的運送方式，先等購物車更新完。
		M.whenCartIdle( sendOpenMap );
	}

	function sendOpenMap() {
		const method = M.chosenMethod( isCvs );
		if ( ! isCvs( method ) ) {
			return;
		}
		const fd = new FormData();
		fd.append( 'action', 'moksafowo_payuni_open_store_map' );
		fd.append( 'shipping_method', method );
		fd.append( 'nonce', cfg.search_nonce );

		fetch( cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( resp ) {
				if ( ! resp || ! resp.success ) {
					alert( ( resp && resp.data && resp.data.message ) || cfg.i18n.error );
					return;
				}
				M.submitForm( resp.data.api_url, resp.data.form_data );
			} )
			.catch( function () { alert( cfg.i18n.error ); } );
	}

	function readUrlToken() {
		try {
			return new URL( window.location.href ).searchParams.get( 'moksafowo_store' ) || '';
		} catch ( _ ) {
			return '';
		}
	}

	function cleanUrlToken() {
		try {
			const url = new URL( window.location.href );
			url.searchParams.delete( 'moksafowo_store' );
			window.history.replaceState( null, '', url.toString() );
		} catch ( _ ) { /* noop */ }
	}

	function fetchSelectedStore( cb ) {
		// 跨站回來 session 會掉，用 token 取回門市。
		const token = readUrlToken();
		if ( token ) {
			const fd = new FormData();
			fd.append( 'action', 'moksafowo_payuni_resolve_store_token' );
			fd.append( 'token', token );
			fd.append( 'nonce', cfg.search_nonce );
			fetch( cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( resp ) {
					cleanUrlToken();
					if ( resp && resp.success && resp.data && resp.data.id ) {
						cb( resp.data );
						return;
					}
					sessionLookup( cb );
				} )
				.catch( function () { sessionLookup( cb ); } );
			return;
		}
		sessionLookup( cb );
	}

	function sessionLookup( cb ) {
		const fd = new FormData();
		fd.append( 'action', 'moksafowo_payuni_get_store_data' );
		fd.append( 'nonce', cfg.search_nonce );
		fetch( cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( resp ) {
				cb( resp && resp.success && resp.data && resp.data.id ? resp.data : null );
			} )
			.catch( function () { cb( null ); } );
	}

	// 全部包裹都是超商才藏地址，要和共用的 cvs-address-fields.js 一致，否則會卡在看不見的欄位。
	function allPackagesCvs() {
		try {
			const packages = wp.data.select( 'wc/store/cart' ).getShippingRates() || [];
			if ( packages.length < 2 ) {
				return true;
			}
			return packages.every( function ( pkg ) {
				return ( pkg.shipping_rates || [] ).some( function ( rate ) {
					return rate.selected && isCvs( rate.rate_id || rate.method_id );
				} );
			} );
		} catch ( e ) {
			return true; // 購物車 store 還沒註冊。
		}
	}

	function setBodyCvsFlag( on ) {
		const cvsActive = !! on && 'no' !== cfg.hide_address && allPackagesCvs();
		document.body.classList.toggle( 'moksafowo-cvs-shipping-active', cvsActive );
	}

	// 有一包改成宅配時，按鈕還在，地址欄要跟著回來。
	function watchPackages( tries ) {
		if ( ! window.wp || ! window.wp.data || ! window.wp.data.subscribe ) {
			// 有的最佳化外掛會把 wp.data 延後載入。
			if ( tries < 16 ) {
				setTimeout( function () {
					watchPackages( tries + 1 );
				}, 500 );
			}
			return;
		}
		let last = allPackagesCvs();
		window.wp.data.subscribe( function () {
			const now = allPackagesCvs();
			if ( now !== last ) {
				last = now;
				setBodyCvsFlag( isCvs( M.chosenMethod( isCvs ) ) );
			}
		} );
	}

	let renderRequestId = 0;
	let lookingUp = ''; // 正在替哪個運送方式查門市。
	function render() {
		const method = M.chosenMethod( isCvs );
		if ( ! isCvs( method ) ) {
			removeHost();
			setBodyCvsFlag( false );
			renderRequestId++;
			lookingUp = '';
			return;
		}
		setBodyCvsFlag( true );
		// 幕前模式在付款頁選門市，這裡只藏地址欄。
		if ( cfg.pick_store === 'no' ) {
			return;
		}
		// 重查會讓還沒回來的那次作廢，網路慢時按鈕會更晚出現。
		if ( lookingUp === method ) {
			return;
		}
		lookingUp = method;
		const myId = ++renderRequestId;
		fetchSelectedStore( function ( store ) {
			// 等回應時換成別的運送方式，那次 render() 會讓這個編號作廢。
			if ( myId !== renderRequestId ) {
				return;
			}
			lookingUp = '';
			if ( isCvs( M.chosenMethod( isCvs ) ) ) {
				paint( store );
			}
		} );
	}

	let renderQueued = false;
	function scheduleRender() {
		if ( renderQueued ) {
			return;
		}
		renderQueued = true;
		setTimeout( function () {
			renderQueued = false;
			render();
		}, 30 );
	}

	function init() {
		let tries = 0;
		const seekInterval = setInterval( function () {
			tries++;
			if ( M.chosenMethod( isCvs ) || tries >= 16 ) {
				clearInterval( seekInterval );
				render();
			}
		}, 500 );
		M.onMethodChange( scheduleRender );
		watchPackages( 0 );

		document.addEventListener( 'click', function ( e ) {
			if ( ! e.target || ! e.target.closest || e.target.closest( '#' + HOST_ID ) ) {
				return;
			}
			// 切換「運送／取貨」可能連卡片一起重建；每次重畫都會打 admin-ajax，所以對得上就不重畫。
			if ( e.target.closest( '.wc-block-checkout__shipping-method-option, .wc-block-components-shipping-rates-control' ) ) {
				setTimeout( function () {
					if ( cfg.pick_store !== 'no' && isCvs( M.chosenMethod( isCvs ) ) !== !! document.getElementById( HOST_ID ) ) {
						render();
					}
				}, 600 );
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
