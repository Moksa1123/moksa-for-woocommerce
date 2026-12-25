/** 區塊結帳的鄉鎮下拉；寫值一律走 wc/store/cart 並延到 React 處理完當下的 change，直接改 DOM 會被舊地址物件蓋掉。 */
( function () {
	'use strict';

	if ( typeof moksafowo_tw_district === 'undefined' ) {
		return;
	}

	const FIELD_ID    = moksafowo_tw_district.field_id;
	const BY_STATE    = moksafowo_tw_district.by_state || {};
	const POSTCODES   = moksafowo_tw_district.postcodes || {};
	const PLACEHOLDER = moksafowo_tw_district.placeholder || 'Select…';

	function fieldKey( prefix ) {
		// slash 換成 dash，例如 shipping-moksafowo-district。
		return prefix + '-' + FIELD_ID.replace( /\//g, '-' );
	}

	function getSelect( prefix ) {
		return document.getElementById( fieldKey( prefix ) );
	}

	function getStateValue( prefix ) {
		const stateSel = document.getElementById( prefix + '-state' );
		return stateSel ? stateSel.value : '';
	}

	function getCountryValue( prefix ) {
		const countrySel = document.getElementById( prefix + '-country' );
		return countrySel ? countrySel.value : '';
	}

	/** 台灣以外沒有鄉鎮可選，要讓顧客自己填城市；欄位的顯示由樣式依這個標記切換。 */
	function markForeign( prefix ) {
		const country = document.getElementById( prefix + '-country' );
		const form    = country && country.closest( '.wc-block-components-address-form' );
		if ( ! form ) {
			return;
		}
		if ( country.value && 'TW' !== country.value ) {
			form.dataset.moksafowoForeign = '1';
		} else {
			delete form.dataset.moksafowoForeign;
		}
	}

	function filterOptions( prefix ) {
		markForeign( prefix );
		const select = getSelect( prefix );
		if ( ! select ) {
			return;
		}
		const country = getCountryValue( prefix );
		const state   = getStateValue( prefix );
		const allowed = ( country === 'TW' && state && BY_STATE[ state ] )
			? new Set( BY_STATE[ state ] )
			: null;

		Array.from( select.options ).forEach( function ( opt ) {
			if ( '' === opt.value ) {
				return;
			}
			opt.hidden = allowed ? ! allowed.has( opt.value ) : true;
			opt.disabled = opt.hidden;
		} );

		const foreign = country && 'TW' !== country;
		if ( select.value && ( foreign || ( allowed && ! allowed.has( select.value ) ) ) ) {
			// city 也要一起清，不然送出的是「新縣市（或國外）＋舊鄉鎮」。
			const patch = { city: '' };
			patch[ FIELD_ID ] = '';
			if ( moksafowo_tw_district.autofill !== false ) {
				patch.postcode = '';
			}
			setAddress( prefix, patch );
		}
	}

	/** 延到下一輪，避免跟 React 正在處理的 onChange 互蓋。 */
	function setAddress( prefix, patch ) {
		setTimeout( function () {
			if ( ! window.wp || ! wp.data || ! wp.data.dispatch ) {
				return;
			}
			const cart = wp.data.dispatch( 'wc/store/cart' );
			const fn   = 'billing' === prefix ? cart && cart.setBillingAddress : cart && cart.setShippingAddress;
			if ( typeof fn === 'function' ) {
				fn( patch );
			}
			// 勾「使用相同地址」時，帳單要跟著收件一起改，不然重新整理後兩份地址不同，帳單會缺郵遞區號。
			const checkout = wp.data.select( 'wc/store/checkout' );
			if ( 'shipping' === prefix && cart && typeof cart.setBillingAddress === 'function' && checkout && typeof checkout.getUseShippingAsBilling === 'function' && checkout.getUseShippingAsBilling() ) {
				cart.setBillingAddress( patch );
			}
		}, 0 );
	}

	function syncPostcode( prefix ) {
		if ( moksafowo_tw_district.autofill === false ) {
			return;
		}
		const select = getSelect( prefix );
		if ( ! select || ! select.value ) {
			return;
		}
		const postcode = POSTCODES[ select.value ];
		if ( ! postcode ) {
			return;
		}
		setAddress( prefix, { postcode: postcode } );
	}

	function tagWrapper( select ) {
		if ( ! select ) {
			return null;
		}
		let node = select.parentElement;
		while ( node && ! ( node.parentElement && node.parentElement.classList.contains( 'wc-block-components-address-form' ) ) ) {
			node = node.parentElement;
		}
		if ( node && ! node.classList.contains( 'moksafowo-tw-district-wrapper' ) ) {
			node.classList.add( 'moksafowo-tw-district-wrapper' );
		}
		return node;
	}

	/** 區塊的額外欄位沒有排序 API，CSS order 也沒用，只能直接搬 DOM。 */
	function repositionAfterState( prefix, districtWrapper ) {
		if ( ! districtWrapper ) {
			return;
		}
		const stateInput = document.getElementById( prefix + '-state' );
		if ( ! stateInput ) {
			return;
		}
		let stateWrapper = stateInput.parentElement;
		while ( stateWrapper && ! ( stateWrapper.parentElement && stateWrapper.parentElement.classList.contains( 'wc-block-components-address-form' ) ) ) {
			stateWrapper = stateWrapper.parentElement;
		}
		if ( ! stateWrapper || stateWrapper.parentElement !== districtWrapper.parentElement ) {
			return;
		}
		// 已經在 state 後面就不動，避免無限 reflow。
		if ( districtWrapper.previousElementSibling === stateWrapper ) {
			return;
		}
		stateWrapper.parentElement.insertBefore( districtWrapper, stateWrapper.nextSibling );
	}

	function attachListeners() {
		[ 'shipping', 'billing' ].forEach( function ( prefix ) {
			const country = document.getElementById( prefix + '-country' );
			const state   = document.getElementById( prefix + '-state' );
			const select  = getSelect( prefix );

			markForeign( prefix );
			const districtWrapper = tagWrapper( select );
			repositionAfterState( prefix, districtWrapper );

			if ( country && ! country.dataset.moTwDistrictBound ) {
				country.dataset.moTwDistrictBound = '1';
				country.addEventListener( 'change', function () {
					setTimeout( function () { filterOptions( prefix ); }, 50 );
				} );
			}
			if ( state && ! state.dataset.moTwDistrictBound ) {
				state.dataset.moTwDistrictBound = '1';
				state.addEventListener( 'change', function () {
					setTimeout( function () { filterOptions( prefix ); }, 50 );
				} );
			}
			if ( select && ! select.dataset.moTwDistrictBound ) {
				select.dataset.moTwDistrictBound = '1';
				select.addEventListener( 'change', function () {
					syncPostcode( prefix );
				} );
				filterOptions( prefix );
			}
		} );
	}

	let scheduled = null;
	function schedule() {
		if ( scheduled ) {
			return;
		}
		scheduled = window.requestAnimationFrame( function () {
			scheduled = null;
			attachListeners();
		} );
	}

	/** 改縣市時 DOM 不一定重新 mount，用 wp.data 比 MutationObserver 即時。 */
	function startStoreSubscribe() {
		if ( ! window.wp || ! window.wp.data || ! window.wp.data.subscribe ) {
			return;
		}
		const cartStore = window.wp.data.select( 'wc/store/cart' );
		if ( ! cartStore || typeof cartStore.getCartData !== 'function' ) {
			return;
		}
		let lastSig = '';
		window.wp.data.subscribe( function () {
			const cart = cartStore.getCartData();
			if ( ! cart ) {
				return;
			}
			const ship = cart.shippingAddress || {};
			const bill = cart.billingAddress  || {};
			const sig  = [ ship.country, ship.state, bill.country, bill.state ].join( '|' );
			if ( sig === lastSig ) {
				return;
			}
			lastSig = sig;
			attachListeners();
			filterOptions( 'shipping' );
			filterOptions( 'billing' );
		} );
	}

	/** 城市欄換成鄉鎮下拉後，清掉留下來的城市錯誤：畫面上沒有欄位可以改，按下單只會捲回上方。沒選鄉鎮由鄉鎮欄位自己的錯誤擋。 */
	function clearHiddenCityErrors( errors ) {
		const countries = window.wc && window.wc.wcSettings ? window.wc.wcSettings.getSetting( 'countryData', {} ) : {};
		const customer  = wp.data.select( 'wc/store/cart' ).getCustomerData() || {};
		const stale     = [ 'shipping', 'billing' ].filter( function ( prefix ) {
			const country = ( customer[ prefix + 'Address' ] || {} ).country;
			const locale  = ( countries[ country ] || {} ).locale || {};
			return errors[ prefix + '_city' ] && locale.city && locale.city.hidden;
		} ).map( function ( prefix ) {
			return prefix + '_city';
		} );
		if ( stale.length ) {
			wp.data.dispatch( 'wc/store/validation' ).clearValidationErrors( stale );
		}
	}

	/** 勾「使用相同地址」後清掉殘留的帳單錯誤，否則按下單只會捲回上方；鄉鎮的錯誤不能這樣清，會變成按了沒反應。 */
	const BILLING_ERROR = /^billing[_-]/;
	function clearStaleErrors() {
		const v = wp.data.select( 'wc/store/validation' );
		const errors = v && typeof v.getValidationErrors === 'function' ? v.getValidationErrors() : null;
		if ( ! errors ) {
			return;
		}
		const keys = Object.keys( errors );
		if ( ! keys.length ) {
			return;
		}
		clearHiddenCityErrors( errors );
		const checkout  = wp.data.select( 'wc/store/checkout' );
		const sameAddr  = checkout && typeof checkout.getUseShippingAsBilling === 'function' && checkout.getUseShippingAsBilling();
		const noBilling = ! document.querySelector( '.wc-block-components-address-form [id^="billing-"]' );
		if ( ! sameAddr || ! noBilling ) {
			return;
		}
		const stale = keys.filter( function ( k ) {
			return BILLING_ERROR.test( k );
		} );
		if ( stale.length ) {
			wp.data.dispatch( 'wc/store/validation' ).clearValidationErrors( stale );
		}
	}

	function startValidationGuard( tries ) {
		tries = tries || 0;
		if ( ! window.wp || ! wp.data || ! wp.data.subscribe || ! wp.data.select( 'wc/store/validation' ) ) {
			// WC 的資料 store 可能比這支晚註冊，最多等 10 秒。
			if ( tries < 20 ) {
				setTimeout( function () { startValidationGuard( tries + 1 ); }, 500 );
			}
			return;
		}
		wp.data.subscribe( clearStaleErrors, 'wc/store/validation' );
		wp.data.subscribe( clearStaleErrors, 'wc/store/checkout' );
		clearStaleErrors();
	}

	function start() {
		attachListeners();
		startStoreSubscribe();
		startValidationGuard();
		const root = document.querySelector( '.wp-block-woocommerce-checkout, .wc-block-components-checkout-form' );
		if ( root ) {
			new MutationObserver( schedule ).observe( root, { childList: true, subtree: true } );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
