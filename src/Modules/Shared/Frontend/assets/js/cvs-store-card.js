// window.moksafowoCvsStore：各物流商選店共用的 escapeHtml、stepContainer、ensureHost、cardHtml、submitForm、whenCartIdle、chosenMethod、onMethodChange。
( function () {
	'use strict';

	function escapeHtml( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	function classicInputs() {
		return document.querySelectorAll( 'input[name^="shipping_method"]:checked, input[type="hidden"][name^="shipping_method"]' );
	}

	// Host 要塞進 step 的 __content，當兄弟節點會少了左右 padding 而跑版。
	function stepContainer( match ) {
		var block = document.querySelector( '.wp-block-woocommerce-checkout-shipping-method-block' );
		if ( block ) {
			return block.querySelector( '.wc-block-components-checkout-step__content' ) || block;
		}
		// 傳統結帳每個包裹各有一組運送方式，卡片要放在選了超商的那一包。
		const picked = match && Array.from( classicInputs() ).find( function ( input ) {
			return match( String( input.value || '' ) );
		} );
		return ( picked && picked.closest( 'ul, ol' ) ) || document.querySelector( '#shipping_method, .shipping_method' );
	}

	function ensureHost( id, match ) {
		var host = document.getElementById( id );
		if ( ! host ) {
			host = document.createElement( 'div' );
			host.id = id;
		}
		if ( ( ' ' + host.className + ' ' ).indexOf( ' moksafowo-cvs-store ' ) === -1 ) {
			host.className = ( 'moksafowo-cvs-store ' + host.className ).trim();
		}
		var c = stepContainer( match );
		if ( c ) {
			if ( host.parentNode !== c || c.lastElementChild !== host ) {
				c.appendChild( host );
			}
		} else if ( ! host.parentNode ) {
			document.body.appendChild( host );
		}
		return host;
	}

	function cardHtml( opts ) {
		opts = opts || {};
		var store = opts.store;
		var info;
		if ( store && store.id ) {
			info = '<div class="moksafowo-cvs-store__info">'
				+ '<span class="moksafowo-cvs-store__title">' + escapeHtml( store.name ) + '</span>'
				+ ( store.address ? '<span class="moksafowo-cvs-store__address">' + escapeHtml( store.address ) + '</span>' : '' )
				+ '<span class="moksafowo-cvs-store__meta"><span class="moksafowo-cvs-store__id">'
				+ escapeHtml( ( ( opts.storeIdLabel || '' ) + ' ' + store.id ).trim() )
				+ '</span></span>'
				+ '</div>';
		} else {
			info = '<span class="moksafowo-cvs-store__placeholder">' + escapeHtml( opts.noneText || '' ) + '</span>';
		}
		return '<div class="moksafowo-cvs-store__row">' + info + ( opts.rightHtml || '' ) + '</div>' + ( opts.belowHtml || '' );
	}

	function submitForm( apiUrl, formData ) {
		// 會整頁導離結帳頁，先存顧客填好的欄位；四家物流商都經過這裡。
		var go = function () {
			postForm( apiUrl, formData );
		};
		if ( window.moksafowoCvsFields && window.moksafowoCvsFields.leave ) {
			window.moksafowoCvsFields.leave( go );
		} else {
			go();
		}
	}

	function postForm( apiUrl, formData ) {
		var f = document.createElement( 'form' );
		f.method = 'POST';
		f.action = apiUrl;
		Object.keys( formData || {} ).forEach( function ( k ) {
			var i = document.createElement( 'input' );
			i.type = 'hidden';
			i.name = k;
			i.value = formData[ k ];
			f.appendChild( i );
		} );
		document.body.appendChild( f );
		f.submit();
	}

	function select( store ) {
		try {
			return ( window.wp && window.wp.data && window.wp.data.select( store ) ) || null;
		} catch ( e ) {
			return null; // store 還沒註冊。
		}
	}

	// 區塊結帳每個包裹選的運送方式；運費還沒載入或不是區塊結帳回 null，由畫面判斷。
	function blockMethods() {
		// 傳統結帳頁有迷你購物車時，購物車 store 也會存在。
		if ( ! document.querySelector( '.wp-block-woocommerce-checkout, .wc-block-checkout' ) ) {
			return null;
		}
		const cart = select( 'wc/store/cart' );
		const packages = ( cart && cart.getShippingRates && cart.getShippingRates() ) || [];
		if ( ! packages.length ) {
			return null;
		}
		const checkout = select( 'wc/store/checkout' );
		if ( checkout && checkout.prefersCollection && checkout.prefersCollection() ) {
			return [];
		}
		const picked = [];
		for ( let p = 0; p < packages.length; p++ ) {
			const rates = packages[ p ].shipping_rates || [];
			for ( let r = 0; r < rates.length; r++ ) {
				if ( rates[ r ].selected ) {
					picked.push( String( rates[ r ].rate_id || '' ) );
					break;
				}
			}
		}
		return picked;
	}

	// 只有一種運送方式時 WC 不印 radio：傳統結帳是 hidden input，區塊結帳要從 store 讀。
	function chosenMethods() {
		// 更新地址時 WC 會把整組運送選項換成載入中，畫面上暫時沒有 radio，所以先看購物車資料。
		const block = blockMethods();
		if ( null !== block ) {
			return block;
		}
		// 付款方式的 radio 名稱也是 radio-control- 開頭。
		const radios = document.querySelectorAll( '.wc-block-components-shipping-rates-control input[type="radio"]:checked, input[type="radio"][name^="radio-control-"]:not([name*="payment-method"]):checked' );
		const value = function ( input ) {
			return String( input.value || '' );
		};
		// 切到「取貨」分頁時運費選項被藏起來，但 radio 仍是 :checked，要排除看不見的。
		const seen = Array.from( radios ).filter( function ( radio ) {
			return radio.offsetParent !== null;
		} );
		if ( seen.length ) {
			return seen.map( value );
		}
		return Array.from( classicInputs() ).map( value );
	}

	// 多個包裹時回第一個符合 match 的，超商不一定排第一包；沒給 match 或都不符合就回第一包。
	function chosenMethod( match ) {
		const all = chosenMethods();
		return ( match && all.find( match ) ) || all[ 0 ] || '';
	}

	// 任何一包的運送方式一變就通知，包括地址更新後 WC 自己換掉的、換失敗改回來的。購物車其他變動不通知。
	function onMethodChange( cb, tries ) {
		if ( ! window.wp || ! window.wp.data || ! window.wp.data.subscribe ) {
			// 有的最佳化外掛會把 wp.data 延後載入。
			if ( ( tries || 0 ) < 16 ) {
				setTimeout( function () {
					onMethodChange( cb, ( tries || 0 ) + 1 );
				}, 500 );
			}
			return;
		}
		const read = function () {
			const all = blockMethods();
			return null === all ? null : all.join( '|' );
		};
		let last = read();
		window.wp.data.subscribe( function () {
			const now = read();
			if ( now === last ) {
				return;
			}
			// 運費暫時讀不到時不通知，但要記下來：讀回來就算是同一種，也要重畫這段時間被拿掉的按鈕。
			last = now;
			if ( null !== now ) {
				cb( now );
			}
		} );
	}

	// WC session 整筆讀寫，Store API 寫回前打開地圖會讀到舊運送方式，所以等購物車閒置（最多 5 秒）。
	function whenCartIdle( cb ) {
		var waited = 0;
		var busy = function () {
			try {
				var cart = window.wp && window.wp.data ? window.wp.data.select( 'wc/store/cart' ) : null;
				if ( ! cart ) {
					return false;
				}
				return !! ( ( cart.isShippingRateBeingSelected && cart.isShippingRateBeingSelected() )
					|| ( cart.isCustomerDataUpdating && cart.isCustomerDataUpdating() ) );
			} catch ( e ) {
				return false; // 購物車 store 還沒註冊。
			}
		};
		var tick = function () {
			if ( ! busy() || waited >= 5000 ) {
				cb();
				return;
			}
			waited += 100;
			setTimeout( tick, 100 );
		};
		tick();
	}

	window.moksafowoCvsStore = {
		whenCartIdle: whenCartIdle,
		chosenMethod: chosenMethod,
		onMethodChange: onMethodChange,
		escapeHtml: escapeHtml,
		stepContainer: stepContainer,
		ensureHost: ensureHost,
		cardHtml: cardHtml,
		submitForm: submitForm,
	};
}() );
