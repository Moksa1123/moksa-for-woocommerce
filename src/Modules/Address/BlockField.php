<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

use Moksafowo\Http\CheckoutInput;

defined( 'ABSPATH' ) || exit;

final class BlockField {

	private const FIELD_ID = 'moksafowo/district';

	public static function init(): void {
		if ( 'yes' !== get_option( 'moksafowo_tw_address_dropdown_enabled', 'no' ) ) {
			return;
		}
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		add_action( 'woocommerce_set_additional_field_value', [ __CLASS__, 'sync_to_core_city' ], 10, 4 );
		add_filter( 'woocommerce_get_default_value_for_' . self::FIELD_ID, [ __CLASS__, 'default_from_saved_city' ], 10, 3 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_block_assets' ] );
		add_filter( 'body_class', [ __CLASS__, 'add_body_class' ] );
		add_filter( 'woocommerce_get_country_locale', [ __CLASS__, 'make_tw_city_optional' ], 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'fill_city_from_district' ], 10, 2 );

		// 區塊結帳不走 after_checkout_validation，改在 update_order_from_request（20，在 fill_city_from_district 之後）擋。
		add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'validate_district_for_home' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'enforce_district_block' ], 20, 2 );

		// 鄉鎮已同步進 city，清掉額外欄位的值，免得訂單地址多一行重複的鄉鎮市區。
		add_action( 'woocommerce_store_api_checkout_order_processed', [ __CLASS__, 'strip_district_additional_meta' ] );
		// 清值之前的舊訂單：只跳過自己的鄉鎮欄位。
		add_filter( 'woocommerce_filter_fields_for_order_confirmation', [ __CLASS__, 'hide_district_in_order_address' ], 10, 4 );

		// 只在需要時才攤平 370 個鄉鎮。
		add_action( 'rest_api_init', [ __CLASS__, 'maybe_register_field' ] );
		add_action( 'wp', [ __CLASS__, 'maybe_register_field' ] );
		add_action( 'template_redirect', [ __CLASS__, 'drop_invalid_saved_district' ], 20 );

		// 我的帳號是傳統表單，city 就是鄉鎮下拉；區塊鄉鎮欄位不放進表單，改在存檔前照 city 補值，才不會被判成沒填。
		add_filter( 'woocommerce_address_to_edit', [ __CLASS__, 'remove_from_account_form' ], 20, 2 );
		add_action( 'template_redirect', [ __CLASS__, 'fill_account_district' ], 9 );
	}

	public static function remove_from_account_form( $address, $address_type ) {
		if ( is_array( $address ) && is_string( $address_type ) ) {
			unset( $address[ '_wc_' . $address_type . '/' . self::FIELD_ID ] );
		}
		return $address;
	}

	/** WooCommerce 從 $_POST 讀額外欄位；city 不屬於該縣市時補空值，由 DistrictCheck 擋下。 */
	public static function fill_account_district(): void {
		if ( ! isset( $_POST['action'], $_POST['woocommerce-edit-address-nonce'] ) || 'edit_address' !== $_POST['action'] ) {
			return;
		}
		if ( ! is_string( $_POST['woocommerce-edit-address-nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce-edit-address-nonce'] ) ), 'woocommerce-edit_address' ) ) {
			return;
		}
		global $wp;
		$type = isset( $wp->query_vars['edit-address'] ) ? wc_edit_address_i18n( sanitize_title( (string) $wp->query_vars['edit-address'] ), true ) : 'billing';
		if ( ! in_array( $type, [ 'billing', 'shipping' ], true ) ) {
			return;
		}
		$state = isset( $_POST[ $type . '_state' ] ) && is_string( $_POST[ $type . '_state' ] ) ? sanitize_text_field( wp_unslash( $_POST[ $type . '_state' ] ) ) : '';
		$city  = isset( $_POST[ $type . '_city' ] ) && is_string( $_POST[ $type . '_city' ] ) ? sanitize_text_field( wp_unslash( $_POST[ $type . '_city' ] ) ) : '';

		$_POST[ '_wc_' . $type . '/' . self::FIELD_ID ] = self::option_value( $state, $city );
	}

	/**
	 * 顧客存的地址只有 city、沒有鄉鎮欄位時（傳統結帳、後台或匯入的地址），照縣市和 city 帶出選項。
	 *
	 * 只給顧客資料用：訂單的鄉鎮已經在 city，再補值會讓訂單地址多一行。
	 *
	 * @param mixed  $value     其他程式已給的預設值。
	 * @param string $group     billing 或 shipping。
	 * @param mixed  $wc_object 顧客或訂單。
	 * @return mixed
	 */
	public static function default_from_saved_city( $value, $group, $wc_object ) {
		if ( ( null !== $value && '' !== $value ) || ! $wc_object instanceof \WC_Customer || ! in_array( $group, [ 'billing', 'shipping' ], true ) ) {
			return $value;
		}
		$option = self::option_from_customer( $wc_object, $group );
		return '' === $option ? $value : $option;
	}

	private static function option_from_customer( \WC_Customer $customer, string $group ): string {
		$get = static fn( string $prop ): string => trim( (string) $customer->{"get_{$group}_{$prop}"}( 'edit' ) );
		return 'TW' === $get( 'country' ) ? self::option_value( $get( 'state' ), $get( 'city' ) ) : '';
	}

	/** 同名鄉鎮第二次出現起帶 |縣市；對不上回空字串。 */
	private static function option_value( string $state, string $city ): string {
		$cities = TwAddress::get_cities( 'TW' );
		if ( '' === $city || ! is_array( $cities ) || ! isset( $cities[ $state ] ) ) {
			return '';
		}
		if ( null !== DistrictRule::issue( $cities, $state, $city, '' ) ) {
			return '';
		}
		foreach ( self::options() as $option ) {
			if ( $option['value'] === $city . '|' . $state ) {
				return $option['value'];
			}
		}
		return $city;
	}

	public static function maybe_register_field(): void {
		static $registered = false;
		if ( $registered ) {
			return;
		}

		if ( doing_action( 'rest_api_init' ) ) {
			if ( ! \Moksafowo\Http\StoreApi::is_request() ) {
				return;
			}
		} elseif ( ! is_checkout() && ! is_cart() && ! is_wc_endpoint_url( 'edit-address' ) ) {
			return;
		}

		self::register_field();
		$registered = true;
	}

	/** 只在區塊結帳藏 city；傳統表單也藏的話，country-select.js 會把欄位藏掉，宅配必填又擋下，整頁結不了帳。 */
	public static function make_tw_city_optional( array $locale ): array {
		if ( ! self::is_block_checkout_context() ) {
			return $locale;
		}
		if ( ! isset( $locale['TW'] ) || ! is_array( $locale['TW'] ) ) {
			$locale['TW'] = [];
		}
		if ( ! isset( $locale['TW']['city'] ) || ! is_array( $locale['TW']['city'] ) ) {
			$locale['TW']['city'] = [];
		}
		$locale['TW']['city']['required'] = false;
		$locale['TW']['city']['hidden']   = true;
		return $locale;
	}

	private static function is_block_checkout_context(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return \Moksafowo\Http\StoreApi::is_request();
		}
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return false;
		}
		$page_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
		return $page_id > 0 && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $page_id );
	}

	public static function fill_city_from_district( \WC_Order $order, $request ): void {
		$additional = $request->get_param( 'extensions' ) ?? [];
		$billing    = (array) ( $request->get_param( 'billing_address' ) ?? [] );
		$shipping   = (array) ( $request->get_param( 'shipping_address' ) ?? [] );

		$pick = static function ( $arr ): string {
			if ( ! is_array( $arr ) ) {
				return '';
			}
			$v = $arr[ self::FIELD_ID ] ?? ( $arr['moksafowo/district'] ?? '' );
			if ( ! is_string( $v ) || '' === $v ) {
				return '';
			}
			return explode( '|', $v, 2 )[0];
		};

		$shipping_city = $pick( $shipping );
		$billing_city  = $pick( $billing );

		if ( '' !== $shipping_city && '' === $order->get_shipping_city() ) {
			$order->set_shipping_city( $shipping_city );
		}
		if ( '' !== $billing_city && '' === $order->get_billing_city() ) {
			$order->set_billing_city( $billing_city );
		}
	}

	public static function hide_district_in_order_address( $show, $field, $fields, $context ): bool {
		if ( self::FIELD_ID === ( $field['id'] ?? '' ) && 'CheckoutFieldsFrontend::render_order_address_fields' === ( $context['caller'] ?? '' ) ) {
			return false;
		}
		return (bool) $show;
	}

	public static function strip_district_additional_meta( \WC_Order $order ): void {
		$changed = false;
		foreach ( [ '_wc_billing/moksafowo/district', '_wc_shipping/moksafowo/district' ] as $key ) {
			if ( '' !== (string) $order->get_meta( $key ) ) {
				$order->delete_meta_data( $key );
				$changed = true;
			}
		}
		if ( $changed ) {
			$order->save();
		}
	}

	public static function validate_district_for_home( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}
		if ( self::chosen_shipping_is_cvs() ) {
			return;
		}
		if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->needs_shipping() ) {
			return;
		}
		$data    = is_array( $data ) ? $data : [];
		$country = (string) ( ! empty( $data['ship_to_different_address'] ) ? ( $data['shipping_country'] ?? '' ) : ( $data['billing_country'] ?? '' ) );
		if ( '' !== $country && 'TW' !== $country ) {
			return;
		}
		$district = self::posted_district( is_array( $data ) ? $data : [] );
		if ( '' === $district ) {
			$errors->add( 'moksafowo_district_required', __( 'Please select a district for home delivery orders.', 'moksa-for-woocommerce' ) );
		}
	}

	public static function enforce_district_block( \WC_Order $order, $request ): void {
		// 虛擬商品或寄到國外的訂單沒有台灣鄉鎮可選。
		if ( empty( $order->get_shipping_methods() ) ) {
			return;
		}
		$country = (string) ( $order->get_shipping_country() ?: $order->get_billing_country() );
		if ( '' !== $country && 'TW' !== $country ) {
			return;
		}
		if ( self::order_ships_to_cvs( $order ) ) {
			return;
		}
		// 自取的收件地址是自取點，不是顧客填的。
		if ( DistrictCheck::all_local_pickup( array_map( static fn( $m ): string => (string) $m->get_method_id(), array_values( $order->get_shipping_methods() ) ) ) ) {
			return;
		}
		// 收件和帳單是同一個地址，才能拿帳單的鄉鎮補。
		if ( '' === trim( ChineseAddress::district( $order, 'shipping' ) ) && self::same_street( $order ) ) {
			$order->set_shipping_city( ChineseAddress::district( $order, 'billing' ) );
		}
		if ( '' === trim( ChineseAddress::district( $order, 'shipping' ) ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'moksafowo_district_required',
				esc_html__( 'Please select a district for home delivery orders.', 'moksa-for-woocommerce' ),
				400
			);
		}
	}

	private static function same_street( \WC_Order $order ): bool {
		$ship_state = ChineseAddress::state( trim( (string) $order->get_shipping_state() ) );
		$bill_state = ChineseAddress::state( trim( (string) $order->get_billing_state() ) );
		if ( '' === trim( (string) $order->get_shipping_address_1() ) ) {
			return '' === $ship_state || $ship_state === $bill_state;
		}
		return [ $ship_state, trim( (string) $order->get_shipping_address_1() ), trim( (string) $order->get_shipping_address_2() ) ]
			=== [ $bill_state, trim( (string) $order->get_billing_address_1() ), trim( (string) $order->get_billing_address_2() ) ];
	}

	/** PAYUNi 依溫層分開的 7-11 方式沒有繼承共用超商類別，要另外登記。 */
	private static function is_cvs_method( string $id, array $methods ): bool {
		if ( ( $methods[ $id ] ?? null ) instanceof \Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod ) {
			return true;
		}
		return in_array( $id, (array) apply_filters( 'moksafowo_cvs_shipping_method_ids', [] ), true );
	}

	private static function order_ships_to_cvs( \WC_Order $order ): bool {
		$methods = ( function_exists( 'WC' ) && WC()->shipping() ) ? WC()->shipping()->get_shipping_methods() : [];
		foreach ( $order->get_shipping_methods() as $sm ) {
			if ( self::is_cvs_method( (string) $sm->get_method_id(), $methods ) ) {
				return true;
			}
		}
		return false;
	}

	private static function chosen_shipping_is_cvs(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}
		$chosen  = (array) WC()->session->get( 'chosen_shipping_methods', [] );
		$methods = ( WC()->shipping() ) ? WC()->shipping()->get_shipping_methods() : [];
		foreach ( $chosen as $entry ) {
			$id = ( false !== strpos( (string) $entry, ':' ) ) ? strstr( (string) $entry, ':', true ) : (string) $entry;
			if ( self::is_cvs_method( $id, $methods ) ) {
				return true;
			}
		}
		return false;
	}

	private static function posted_district( array $data ): string {
		foreach ( [ 'shipping_city', 'billing_city' ] as $k ) {
			if ( ! empty( $data[ $k ] ) ) {
				return (string) $data[ $k ];
			}
		}
		$fields = CheckoutInput::post_array( 'additional_fields' );
		$v      = isset( $fields[ self::FIELD_ID ] ) && is_string( $fields[ self::FIELD_ID ] ) ? $fields[ self::FIELD_ID ] : '';
		if ( '' !== $v ) {
			return explode( '|', $v, 2 )[0];
		}
		if ( function_exists( 'WC' ) && WC()->customer ) {
			$c = (string) WC()->customer->get_shipping_city();
			if ( '' !== $c ) {
				return $c;
			}
			$b = (string) WC()->customer->get_billing_city();
			if ( '' !== $b ) {
				return $b;
			}
		}
		return '';
	}

	/**
	 * API 不支援動態 options，攤平全部鄉鎮一次列入；同名的加 |state 後綴。
	 *
	 * @return array<int,array{value:string,label:string}>
	 */
	private static function options(): array {
		static $options = null;
		if ( null !== $options ) {
			return $options;
		}
		$options = [];
		$cities  = TwAddress::get_cities( 'TW' );
		if ( ! is_array( $cities ) ) {
			return $options;
		}
		$seen = [];
		foreach ( $cities as $state_key => $city_list ) {
			foreach ( $city_list as $city ) {
				$name = is_array( $city ) ? (string) $city[0] : (string) $city;
				if ( isset( $seen[ $name ] ) ) {
					$value = $name . '|' . $state_key;
				} else {
					$value         = $name;
					$seen[ $name ] = true;
				}
				$options[] = [
					'value' => $value,
					'label' => $name,
				];
			}
		}
		return $options;
	}

	/**
	 * 清掉不能用的鄉鎮欄位值，改由 default_from_saved_city() 照 city 帶出。
	 *
	 * - 不在選單裡的值：區塊結帳送出會整筆被擋（即使選超商）。
	 * - 跟 city 不同的值：傳統結帳和後台改地址只會改 city，照舊值送出會寄到舊的鄉鎮。
	 */
	public static function drop_invalid_saved_district(): void {
		if ( ! is_user_logged_in() || ! function_exists( 'WC' ) || ! ( is_checkout() || is_cart() ) ) {
			return;
		}
		$valid = array_column( self::options(), 'value' );
		if ( ! $valid ) {
			return;
		}
		$targets = [];
		if ( WC()->customer instanceof \WC_Customer ) {
			$targets[] = WC()->customer;
		}
		$targets[] = new \WC_Customer( get_current_user_id() );
		foreach ( $targets as $customer ) {
			$changed = false;
			foreach ( [ 'shipping', 'billing' ] as $group ) {
				$key   = '_wc_' . $group . '/' . self::FIELD_ID;
				$value = $customer->get_meta( $key, true, 'edit' );
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				$from_city = self::option_from_customer( $customer, $group );
				if ( ! in_array( $value, $valid, true ) || ( '' !== $from_city && $from_city !== $value ) ) {
					$customer->delete_meta_data( $key );
					$changed = true;
				}
			}
			if ( $changed ) {
				$customer->save();
			}
		}
	}

	public static function register_field(): void {
		$options = self::options();
		if ( ! $options ) {
			return;
		}

		woocommerce_register_additional_checkout_field(
			[
				'id'          => self::FIELD_ID,
				'label'       => __( 'District', 'moksa-for-woocommerce' ),
				'location'    => 'address',
				'type'        => 'select',
				// 寫成條件式，標籤才會跟著運送方式切換；伺服器另由 enforce_district_block() 守門。
				'required'    => self::required_for_home_delivery(),
				'placeholder' => __( 'Select…', 'moksa-for-woocommerce' ),
				'options'     => $options,
			// additional checkout fields 沒有 priority，順序與寬度走 CSS order。
			]
		);
	}

	private static function required_for_home_delivery(): array {
		$cart = [ 'needs_shipping' => [ 'const' => true ] ];

		$cvs_ids = [];
		$methods = ( function_exists( 'WC' ) && WC()->shipping() ) ? WC()->shipping()->get_shipping_methods() : [];
		foreach ( array_keys( $methods ) as $id ) {
			if ( self::is_cvs_method( (string) $id, $methods ) ) {
				$cvs_ids[] = preg_quote( (string) $id, '/' );
			}
		}
		if ( $cvs_ids ) {
			$cart['shipping_rates'] = [ 'not' => [ 'contains' => [ 'pattern' => '^(' . implode( '|', $cvs_ids ) . '):' ] ] ];
		}

		return [
			'type'       => 'object',
			'properties' => [
				'cart'     => [ 'properties' => $cart ],
				'customer' => [
					'properties' => [
						'address' => [ 'properties' => [ 'country' => [ 'const' => 'TW' ] ] ],
					],
				],
			],
		];
	}

	public static function sync_to_core_city( string $key, $value, string $group, $object ): void {
		if ( self::FIELD_ID !== $key ) {
			return;
		}

		$city_value = is_string( $value ) ? explode( '|', $value, 2 )[0] : '';
		if ( '' === $city_value ) {
			return;
		}

		if ( $object instanceof \WC_Customer ) {
			if ( 'billing' === $group ) {
				$object->set_billing_city( $city_value );
			} elseif ( 'shipping' === $group ) {
				$object->set_shipping_city( $city_value );
			}
		} elseif ( $object instanceof \WC_Order ) {
			if ( 'billing' === $group ) {
				$object->set_billing_city( $city_value );
			} elseif ( 'shipping' === $group ) {
				$object->set_shipping_city( $city_value );
			}
		}
	}

	public static function enqueue_block_assets(): void {
		if ( ! is_cart() && ! is_checkout() && ! is_wc_endpoint_url( 'edit-address' ) ) {
			return;
		}

		wp_enqueue_script(
			'moksafowo-tw-district-block',
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/Address/assets/js/moksafowo-tw-district-block.js',
			[],
			MOKSAFOWO_VERSION . '.' . (string) filemtime( MOKSAFOWO_PLUGIN_DIR . 'src/Modules/Address/assets/js/moksafowo-tw-district-block.js' ),
			true
		);

		$cities          = TwAddress::get_cities( 'TW' );
		$state_to_cities = [];
		$postcode_map    = [];
		$seen            = [];
		if ( is_array( $cities ) ) {
			foreach ( $cities as $state_key => $city_list ) {
				$values = [];
				foreach ( $city_list as $city ) {
					$name = is_array( $city ) ? (string) $city[0] : (string) $city;
					if ( isset( $seen[ $name ] ) && $seen[ $name ] !== $state_key ) {
						$value = $name . '|' . $state_key;
					} else {
						$value         = $name;
						$seen[ $name ] = $state_key;
					}
					$values[] = $value;
					if ( is_array( $city ) ) {
						$postcode_map[ $value ] = (string) $city[1];
					}
				}
				$state_to_cities[ $state_key ] = $values;
			}
		}

		wp_localize_script(
			'moksafowo-tw-district-block',
			'moksafowo_tw_district',
			[
				'field_id'    => self::FIELD_ID,
				'by_state'    => $state_to_cities,
				'postcodes'   => $postcode_map,
				'autofill'    => TwAddress::postcode_autofill_enabled(),
				'placeholder' => __( 'Select…', 'moksa-for-woocommerce' ),
			]
		);
	}

	public static function add_body_class( array $classes ): array {
		$classes[] = 'moksafowo-tw-block-district-enabled';
		return $classes;
	}
}
