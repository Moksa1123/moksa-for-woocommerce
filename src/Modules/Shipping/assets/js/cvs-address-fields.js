/**
 * 超商取貨不用填地址：依選的運送方式切換 body class，CSS 把地址欄藏起來。
 *
 * - 傳統結帳：必填在伺服器端已依運送方式改掉；這裡切換畫面與必填標記，切回宅配時恢復。
 * - 區塊結帳：結帳頁的地址欄仍是必填（切回宅配時標籤才正確），藏起來那幾欄的前端驗證錯誤在這裡清掉。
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

	/* ---------- 區塊結帳 ---------- */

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

	// 超商時清掉的錯誤先記著：藏起來的欄位不會再被碰到，WC 不會自己重驗，切回宅配要還回去才擋得住空地址。
	var clearedErrors = {};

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

	function addressValue( key ) {
		var m = /^(shipping|billing)[_-](.+)$/.exec( key );
		if ( ! m ) {
			return '';
		}
		try {
			var data = wp.data.select( 'wc/store/cart' ).getCustomerData() || {};
			var addr = ( 'shipping' === m[ 1 ] ? data.shippingAddress : data.billingAddress ) || {};
			return String( addr[ m[ 2 ] ] || '' ).trim();
		} catch ( e ) {
			return '';
		}
	}

	function restoreClearedErrors() {
		var restore = {};
		Object.keys( clearedErrors ).forEach( function ( k ) {
			if ( '' === addressValue( k ) ) {
				// hidden：跟剛進頁面時一樣先不顯示，按下單才一起秀出來。
				restore[ k ] = Object.assign( {}, clearedErrors[ k ], { hidden: true } );
			}
		} );
		clearedErrors = {};
		if ( Object.keys( restore ).length ) {
			try {
				wp.data.dispatch( 'wc/store/validation' ).setValidationErrors( restore );
			} catch ( e ) {} // 驗證 store 還沒註冊。
		}
	}

	function updateBlock() {
		var on = allCvs( selectedBlockRates() );
		if ( on !== blockActive ) {
			blockActive = on;
			setActive( on );
			if ( ! on ) {
				restoreClearedErrors();
			}
		}
		clearHiddenErrors();
	}

	function initBlock() {
		if ( ! window.wp || ! wp.data || ! wp.data.subscribe ) {
			return;
		}
		updateBlock();
		wp.data.subscribe( updateBlock );
	}

	/* ---------- 傳統結帳 ---------- */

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
