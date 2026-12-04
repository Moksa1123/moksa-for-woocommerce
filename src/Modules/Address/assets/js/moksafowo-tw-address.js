/**
 * 台灣地址下拉 — Classic checkout 動態 city dropdown。
 *
 * 流程：
 *   1. 切換 country → state，state_select / state_changing 事件
 *   2. 看 moksafowo_tw_address.cities[country][state] 有沒有對應的 cities 陣列
 *   3. 有 → 把 #*_city 從 input 改成 select + 填 options
 *      沒 → 改回 input
 *   4. 選 city → 從 selected option 的 data-postcode 帶入 postcode
 *
 * Logic 對齊 RY-WC-City-Select 的 ry-city-select.js (GPLv3)。
 */
( function ( $ ) {
	'use strict';

	if ( typeof wc_country_select_params === 'undefined' || typeof moksafowo_tw_address === 'undefined' ) {
		return;
	}

	$( function () {
		// SelectWoo 美化 city dropdown（如果可用）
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

		// Country 改變時 — bridge 到 state_changing 事件
		$( document.body ).on( 'country_to_state_changing', function ( e, country, $form ) {
			const state = $form.find( '#billing_state, #shipping_state, #calc_shipping_state' ).val();
			$( document.body ).trigger( 'state_changing', [ country, state, $form ] );
		} );

		// State 改變時 — fire state_changing
		$( document.body ).on( 'change', 'select.state_select, #calc_shipping_state', function () {
			const $form = $( this ).closest( '.form-row' ).parent();
			const country = $form.find( '#billing_country, #shipping_country, #calc_shipping_country' ).val();
			const state = $( this ).val();
			$( document.body ).trigger( 'state_changing', [ country, state, $form ] );
		} );

		// 主邏輯：依 country/state 決定 city 顯示 dropdown 還是 input
		$( document.body ).on( 'state_changing', function ( e, country, state, $form ) {
			const $city = $form.find( '#billing_city, #shipping_city, #calc_shipping_city' );

			if ( moksafowo_tw_address.cities[ country ] && state && moksafowo_tw_address.cities[ country ][ state ] ) {
				render_city_dropdown( $city, moksafowo_tw_address.cities[ country ][ state ], state );
			} else {
				render_city_input( $city );
			}
		} );

		// 選 city → 自動帶入 postcode（設定頁可關）。沒選鄉鎮時清空；
		// 已填的 5、6 碼郵遞區號開頭就是這個鄉鎮的三碼時保留，不蓋回三碼。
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

		// 購物車運費試算頁的 state mutation observer（RY 同樣處理）
		if ( $( '.cart-collaterals' ).length && $( '#calc_shipping_state' ).length ) {
			new MutationObserver( function () {
				$( '#calc_shipping_state' ).trigger( 'change' );
			} ).observe( document.querySelector( '.cart-collaterals' ), { childList: true } );
		}
	} );

	function render_city_dropdown( $city, cities, state ) {
		const value = $city.val();
		// 下拉記著它是哪個縣市的清單（伺服器輸出時就帶上）。縣市真的換了就不保留原本的鄉鎮：
		// 台北市中正區換成基隆市時，不能自動停在同名的基隆市中正區。
		const previous_state = $city.attr( 'data-moksafowo-state' );
		const same_state = previous_state === undefined || previous_state === state;

		// input → select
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

		// 第一項固定是空白的「請選擇」：換縣市時不能自動選到某個鄉鎮，要顧客自己選。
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

		// 縣市沒變、原本的鄉鎮又在清單裡才保留，否則停在「請選擇」（郵遞區號跟著清空）。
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
