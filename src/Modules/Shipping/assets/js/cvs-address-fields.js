/**
 * 依運送方式切換 body class 藏地址欄；區塊結帳藏起來那幾欄的驗證錯誤在這裡清掉。
 */
( function () {
	'use strict';

	var cfg = window.moksafowoCvsAddress;
	if ( ! cfg || ! cfg.methods || ! cfg.methods.length ) {
		return;
	}

	function isCvs( value ) {
		var id = String( value || '' ).split( ':' )[ 0 ];
		return id !== '' && cfg.methods.indexOf( id ) !== -1;
	}

	function allCvs( values ) {
		if ( ! values.length ) {
			return false;
		}
		for ( var i = 0; i < values.length; i++ ) {
			if ( ! isCvs( values[ i ] ) ) {
				return false;
			}
		}
		return true;
	}

	function setActive( on ) {
		document.body.classList.toggle( cfg.bodyClass, !! on );
	}


	var HIDDEN_ERROR = /^(shipping|billing)[_-](country|state|city|postcode|address_1|address_2|company)$/;
	var blockActive = false;

	function selectedBlockRates() {
		var picked = [];
		try {
			var packages = wp.data.select( 'wc/store/cart' ).getShippingRates() || [];
			packages.forEach( function ( pkg ) {
				( pkg.shipping_rates || [] ).forEach( function ( rate ) {
					if ( rate.selected ) {
						picked.push( rate.method_id || rate.rate_id );
					}
				} );
			} );
		} catch ( e ) {} // 購物車 store 還沒註冊。
		return picked;
	}

	// 清掉的錯誤先記著，切回宅配要還回去才擋得住空地址。
	var clearedErrors = {};
	// 切回宅配後，還在等 WooCommerce 自己加回來的縣市錯誤。
	var pendingState = {};

	function clearHiddenErrors() {
		if ( ! blockActive ) {
			return;
		}
		try {
			var store = 'wc/store/validation';
			var errors = wp.data.select( store ).getValidationErrors() || {};
			var keys = Object.keys( errors ).filter( function ( k ) {
				return HIDDEN_ERROR.test( k );
			} );
			if ( keys.length ) {
				keys.forEach( function ( k ) {
					clearedErrors[ k ] = errors[ k ];
				} );
				wp.data.dispatch( store ).clearValidationErrors( keys );
			}
		} catch ( e ) {} // 驗證 store 還沒註冊。
	}

	function addressPart( group, field ) {
		try {
			var data = wp.data.select( 'wc/store/cart' ).getCustomerData() || {};
			var addr = ( 'shipping' === group ? data.shippingAddress : data.billingAddress ) || {};
			return String( addr[ field ] || '' ).trim();
		} catch ( e ) {
			return '';
		}
	}

	function addressValue( key ) {
		var m = /^(shipping|billing)[_-](.+)$/.exec( key );
		return m ? addressPart( m[ 1 ], m[ 2 ] ) : '';
	}

	// 顧客現在的表單沒有這一欄：整份地址表單沒顯示，或這個國家不用填（台灣用鄉鎮下拉時沒有城市欄）。
	function notInForm( key ) {
		var m = /^(shipping|billing)[_-](.+)$/.exec( key );
		try {
			var checkout = wp.data.select( 'wc/store/checkout' );
			var pickup = checkout.prefersCollection();
			// 自取只填帳單地址；其他情況勾「使用相同地址」就只填收件地址。
			if ( 'shipping' === m[ 1 ] ? pickup : ! pickup && checkout.getUseShippingAsBilling() ) {
				return true;
			}
		} catch ( e ) {} // 結帳 store 還沒註冊。
		try {
			var countries = window.wc.wcSettings.getSetting( 'countryData', {} );
			return !! countries[ addressPart( m[ 1 ], 'country' ) ].locale[ m[ 2 ] ].hidden;
		} catch ( e ) {
			return false; // 國家沒有自己的欄位設定。
		}
	}

	function setErrors( errors ) {
		if ( Object.keys( errors ).length ) {
			try {
				wp.data.dispatch( 'wc/store/validation' ).setValidationErrors( errors );
			} catch ( e ) {} // 驗證 store 還沒註冊。
		}
	}

	function restoreClearedErrors() {
		var restore = {};
		Object.keys( clearedErrors ).forEach( function ( k ) {
			// 沒有欄位的錯誤還回去就清不掉，按下單只會捲回上方。欄位之後再出現時，WooCommerce 會自己加回錯誤。
			if ( '' === addressValue( k ) && ! notInForm( k ) ) {
				// 跟剛進頁面一樣先不顯示，按下單才秀出來。
				var error = Object.assign( {}, clearedErrors[ k ], { hidden: true } );
				// WooCommerce 接著會檢查縣市：已經有錯誤就直接顯示，沒有才加一筆不顯示的，所以縣市讓它自己加。
				if ( /_state$/.test( k ) ) {
					pendingState[ k ] = error;
				} else {
					restore[ k ] = error;
				}
			}
		} );
		clearedErrors = {};
		setErrors( restore );
	}

	function isSubmitting() {
		try {
			return wp.data.select( 'wc/store/checkout' ).isBeforeProcessing();
		} catch ( e ) {
			return false; // 結帳 store 還沒註冊。
		}
	}

	// 顧客按下單時 WooCommerce 還沒加回縣市錯誤，就由這裡補上，空白地址才擋得住。
	function settlePendingState() {
		var keys = Object.keys( pendingState );
		if ( ! keys.length ) {
			return;
		}
		var errors = {};
		try {
			errors = wp.data.select( 'wc/store/validation' ).getValidationErrors() || {};
		} catch ( e ) {} // 驗證 store 還沒註冊。
		var submitting = isSubmitting();
		var restore = {};
		keys.forEach( function ( k ) {
			if ( errors[ k ] || '' !== addressValue( k ) ) {
				delete pendingState[ k ];
			} else if ( submitting ) {
				restore[ k ] = pendingState[ k ];
				delete pendingState[ k ];
			}
		} );
		setErrors( restore );
	}

	function updateBlock() {
		var on = allCvs( selectedBlockRates() );
		if ( on !== blockActive ) {
			blockActive = on;
			setActive( on );
			pendingState = {};
			if ( ! on ) {
				restoreClearedErrors();
			}
		}
		clearHiddenErrors();
		settlePendingState();
	}

	function initBlock() {
		if ( ! window.wp || ! wp.data || ! wp.data.subscribe ) {
			return;
		}
		updateBlock();
		wp.data.subscribe( updateBlock );
	}


	function selectedClassicMethods() {
		var $ = window.jQuery;
		var picked = {};
		$( 'input[name^="shipping_method["], select[name^="shipping_method["]' ).each( function () {
			var $el = $( this );
			var name = $el.attr( 'name' );
			if ( $el.is( 'select' ) || $el.attr( 'type' ) === 'hidden' || $el.is( ':checked' ) ) {
				picked[ name ] = String( $el.val() || '' );
			}
		} );
		return Object.keys( picked ).map( function ( k ) {
			return picked[ k ];
		} );
	}

	function hideClassic() {
		var $ = window.jQuery;
		$( '.' + cfg.fieldClass ).each( function () {
			var $field = $( this );
			$field.find( 'input, select' ).prop( 'required', false );
			$field.removeClass( 'validate-required woocommerce-invalid woocommerce-invalid-required-field woocommerce-validated' );
		} );
	}

	function showClassic() {
		var $ = window.jQuery;
		$( '.' + cfg.homeClass ).each( function () {
			var $field = $( this );
			$field.addClass( 'validate-required' );
			var $label = $field.find( 'label' ).first();
			$label.find( '.optional' ).remove();
			if ( ! $label.find( '.required' ).length ) {
				$label.append( ' <span class="required" aria-hidden="true">*</span>' );
			}
			$label.find( '.required' ).show();
		} );
	}

	function updateClassic() {
		var on = allCvs( selectedClassicMethods() );
		setActive( on );
		if ( on ) {
			hideClassic();
		} else {
			showClassic();
		}
	}

	function initClassic() {
		var $ = window.jQuery;
		if ( ! $ ) {
			return;
		}
		// 排在同一事件的其他處理之後，免得別的物流腳本又把必填標記加回藏起來的欄位。
		function later() {
			setTimeout( updateClassic, 0 );
		}
		$( function () {
			updateClassic();
			$( document.body ).on( 'updated_checkout', later );
			$( document ).on( 'change', 'input[name^="shipping_method["], select[name^="shipping_method["]', later );
		} );
	}

	if ( cfg.mode === 'block' ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', initBlock );
		} else {
			initBlock();
		}
	} else {
		initClassic();
	}
}() );
