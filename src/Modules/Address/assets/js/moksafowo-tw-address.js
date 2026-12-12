/** 傳統結帳的台灣鄉鎮下拉：依縣市把 city 換成 select，選鄉鎮帶入郵遞區號。 */
( function ( $ ) {
	'use strict';

	if ( typeof wc_country_select_params === 'undefined' || typeof moksafowo_tw_address === 'undefined' ) {
		return;
	}

	$( function () {
		if ( $.fn.selectWoo ) {
			const select_args = function () {
				return {
					placeholder: $( this ).attr( 'data-placeholder' ) || $( this ).attr( 'placeholder' ) || '',
					width: '100%',
				};
			};
			const apply_select_woo = function () {
				$( 'select.city_select:visible' ).each( function () {
					$( this ).on( 'select2:select', function () {
						$( this ).trigger( 'focus' );
					} ).selectWoo( select_args.call( this ) );
				} );
			};
			apply_select_woo();
			$( document.body ).on( 'city_to_select', apply_select_woo );
		}

		$( document.body ).on( 'country_to_state_changing', function ( e, country, $form ) {
			const state = $form.find( '#billing_state, #shipping_state, #calc_shipping_state' ).val();
			$( document.body ).trigger( 'state_changing', [ country, state, $form ] );
		} );

		$( document.body ).on( 'change', 'select.state_select, #calc_shipping_state', function () {
			const $form = $( this ).closest( '.form-row' ).parent();
			const country = $form.find( '#billing_country, #shipping_country, #calc_shipping_country' ).val();
			const state = $( this ).val();
			$( document.body ).trigger( 'state_changing', [ country, state, $form ] );
		} );

		$( document.body ).on( 'state_changing', function ( e, country, state, $form ) {
			const $city = $form.find( '#billing_city, #shipping_city, #calc_shipping_city' );

			if ( moksafowo_tw_address.cities[ country ] && state && moksafowo_tw_address.cities[ country ][ state ] ) {
				render_city_dropdown( $city, moksafowo_tw_address.cities[ country ][ state ], state );
			} else {
				render_city_input( $city );
			}
		} );

		// 已填的 5、6 碼郵遞區號開頭符合這個鄉鎮時保留，不蓋回三碼。
		$( document.body ).on( 'change', 'select.city_select', function () {
			if ( moksafowo_tw_address.postcode_autofill === false ) {
				return;
			}
			const $form = $( this ).closest( '.form-row' ).parent();
			const postcode = $( this ).find( ':selected' ).data( 'postcode' );
			const $postcode = $form.find( '#billing_postcode, #shipping_postcode, #calc_shipping_postcode' );
			if ( postcode === undefined || postcode === '' ) {
				$postcode.val( '' );
				return;
			}
			const current = String( $postcode.val() || '' ).replace( /\D/g, '' );
			if ( current.indexOf( String( postcode ) ) !== 0 ) {
				$postcode.val( postcode );
			}
		} );

		if ( $( '.cart-collaterals' ).length && $( '#calc_shipping_state' ).length ) {
			new MutationObserver( function () {
				$( '#calc_shipping_state' ).trigger( 'change' );
			} ).observe( document.querySelector( '.cart-collaterals' ), { childList: true } );
		}
	} );

	function render_city_dropdown( $city, cities, state ) {
		const value = $city.val();
		// 縣市換了就不保留原本的鄉鎮，免得停在新縣市的同名鄉鎮。
		const previous_state = $city.attr( 'data-moksafowo-state' );
		const same_state = previous_state === undefined || previous_state === state;

		if ( $city.is( 'input' ) ) {
			const name = $city.attr( 'name' );
			const id = $city.attr( 'id' );
			const placeholder = $city.attr( 'placeholder' );
			const $select = $( '<select></select>' )
				.prop( 'id', id )
				.prop( 'name', name )
				.data( 'placeholder', placeholder )
				.addClass( 'city_select' );
			$city.replaceWith( $select );
			$city = $( '#' + id );
		} else {
			$city.prop( 'disabled', false );
		}

		// 第一項固定是空白，換縣市時要顧客自己選。
		$city.empty();
		$city.append( $( '<option></option>' ).prop( 'value', '' ).text( moksafowo_tw_address.i18n.select_placeholder ) );
		for ( const k in cities ) {
			if ( ! Object.prototype.hasOwnProperty.call( cities, k ) ) {
				continue;
			}
			const city = cities[ k ];
			const $opt = $( '<option></option>' );
			let label;
			if ( city instanceof Array ) {
				label = city[0];
				$opt.attr( 'data-postcode', city[1] );
			} else {
				label = city;
			}
			$opt.prop( 'value', label ).text( label );
			$city.append( $opt );
		}

		$city.attr( 'data-moksafowo-state', state );

		const $existing = value && same_state ? $city.find( 'option' ).filter( function () {
			return this.value === value;
		} ) : $();
		if ( $existing.length ) {
			$existing.first().prop( 'selected', true );
		} else {
			$city.val( '' );
		}
		$city.trigger( 'change' );
		$( document.body ).trigger( 'city_to_select' );
	}

	function render_city_input( $city ) {
		if ( $city.is( 'input' ) ) {
			$city.prop( 'disabled', false );
			return;
		}
		const name = $city.attr( 'name' );
		const id = $city.attr( 'id' );
		const placeholder = $city.attr( 'placeholder' );
		const $input = $( '<input type="text">' )
			.prop( 'id', id )
			.prop( 'name', name )
			.prop( 'placeholder', placeholder )
			.addClass( 'input-text' );
		$city.parent().find( '.select2-container' ).remove();
		$city.replaceWith( $input );
		$( '#' + id )
			.closest( '.form-row' )
			.parent()
			.find( '#billing_postcode, #shipping_postcode, #calc_shipping_postcode' )
			.val( '' );
	}
} )( jQuery );
