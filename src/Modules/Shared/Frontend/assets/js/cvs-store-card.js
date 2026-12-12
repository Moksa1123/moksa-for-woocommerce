// window.moksafowoCvsStore：各物流商選店共用的 escapeHtml、stepContainer、ensureHost、cardHtml、submitForm、whenCartIdle。
( function () {
	'use strict';

	function escapeHtml( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	// Host 要塞進 step 的 __content，當兄弟節點會少了左右 padding 而跑版。
	function stepContainer() {
		var block = document.querySelector( '.wp-block-woocommerce-checkout-shipping-method-block' );
		if ( block ) {
			return block.querySelector( '.wc-block-components-checkout-step__content' ) || block;
		}
		return document.querySelector( '#shipping_method, .shipping_method' ); // Classic fallback
	}

	function ensureHost( id ) {
		var host = document.getElementById( id );
		if ( ! host ) {
			host = document.createElement( 'div' );
			host.id = id;
		}
		if ( ( ' ' + host.className + ' ' ).indexOf( ' moksafowo-cvs-store ' ) === -1 ) {
			host.className = ( 'moksafowo-cvs-store ' + host.className ).trim();
		}
		var c = stepContainer();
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

	// 只有一種運送方式時 WC 不印 radio：傳統結帳是 hidden input，區塊結帳要從 store 讀。
	function chosenMethod() {
		const radios = document.querySelectorAll( '.wc-block-components-shipping-rates-control input[type="radio"]:checked, input[type="radio"][name^="radio-control-"]:checked' );
		for ( let i = 0; i < radios.length; i++ ) {
			// 切到「取貨」分頁時運費選項被藏起來，但 radio 仍是 :checked，要排除看不見的。
			if ( radios[ i ].offsetParent !== null ) {
				return String( radios[ i ].value || '' );
			}
		}
		const classic = document.querySelector( 'input[name^="shipping_method"]:checked' );
		if ( classic ) {
			return String( classic.value || '' );
		}
		const single = document.querySelector( 'input[type="hidden"][name^="shipping_method"]' );
		if ( single ) {
			return String( single.value || '' );
		}
		try {
			const packages = window.wp && window.wp.data ? window.wp.data.select( 'wc/store/cart' ).getShippingRates() : [];
			for ( let p = 0; p < packages.length; p++ ) {
				const rates = packages[ p ].shipping_rates || [];
				for ( let r = 0; r < rates.length; r++ ) {
					if ( rates[ r ].selected ) {
						return String( rates[ r ].rate_id || '' );
					}
				}
			}
		} catch ( e ) {}
		return '';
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
		escapeHtml: escapeHtml,
		stepContainer: stepContainer,
		ensureHost: ensureHost,
		cardHtml: cardHtml,
		submitForm: submitForm,
	};
}() );
