/** 傳統結帳的半寬配對：欄位會在 PHP 渲染後被藏掉，所以每次 WC 刷新後依可見欄位重算。 */
( function ( $ ) {
	'use strict';

	var WRAPPERS =
		'.woocommerce-billing-fields__field-wrapper,' +
		'.woocommerce-shipping-fields__field-wrapper,' +
		'.woocommerce-address-fields__field-wrapper';

	function widthOf( $row ) {
		if ( $row.hasClass( 'moksafowo-w-50' ) ) {
			return 50;
		}
		if ( $row.hasClass( 'moksafowo-w-100' ) ) {
			return 100;
		}
		return null;
	}

	function repair( $wrapper ) {
		var rows = $wrapper.children( '.form-row' ).filter( function () {
			return $( this ).is( ':visible' );
		} ).toArray();
		var i = 0;
		while ( i < rows.length ) {
			var $cur = $( rows[ i ] );
			var w = widthOf( $cur );
			if ( null === w ) {
				i++;
				continue;
			}
			var $next = rows[ i + 1 ] ? $( rows[ i + 1 ] ) : null;
			var nw = $next ? widthOf( $next ) : null;
			$cur.removeClass( 'form-row-first form-row-last form-row-wide' );
			if ( 50 === w && 50 === nw ) {
				$cur.addClass( 'form-row-first' );
				$next.removeClass( 'form-row-first form-row-last form-row-wide' ).addClass( 'form-row-last' );
				i += 2;
				continue;
			}
			$cur.addClass( 'form-row-wide' );
			i++;
		}
	}

	function run() {
		$( WRAPPERS ).each( function () {
			repair( $( this ) );
		} );
	}

	$( run );
	// 排到其他也在 updated_checkout 藏欄位的模組之後再算。
	$( document.body ).on( 'updated_checkout', function () {
		setTimeout( run, 0 );
	} );
	$( document.body ).on( 'change', 'input[name^="shipping_method"], input[name="payment_method"], #ship-to-different-address-checkbox', function () {
		setTimeout( run, 50 );
	} );
} )( jQuery );
