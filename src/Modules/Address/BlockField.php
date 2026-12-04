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
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_block_assets' ] );
		add_filter( 'body_class', [ __CLASS__, 'add_body_class' ] );
		add_filter( 'woocommerce_get_country_locale', [ __CLASS__, 'make_tw_city_optional' ], 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'fill_city_from_district' ], 10, 2 );

		// 條件式必填：宅配（HOME）才要鄉鎮市區，CVS 取貨送門市不需。
		// Classic 走 after_checkout_validation；Block(Store API) 該 hook 不擋，改在
		// update_order_from_request（priority 20，跑在 fill_city_from_district 之後）丟 RouteException。
		add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'validate_district_for_home' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'enforce_district_block' ], 20, 2 );

		// 鄉鎮市區已同步進 city（地址行顯示用），WC 又會把 address-location 額外欄位
		// 渲染成獨立一行「鄉鎮市區：信義區」造成重複。訂單建立後清掉額外欄位儲存值
		// （city 保留），WC 顯示時跳過空值 → 消除重複行。客戶儲存地址不受影響。
		add_action( 'woocommerce_store_api_checkout_order_processed', [ __CLASS__, 'strip_district_additional_meta' ] );
		// 清值之前的舊訂單：訂單頁地址區只跳過自己的鄉鎮區欄位，別的外掛登記的地址欄位照常顯示。
		add_filter( 'woocommerce_filter_fields_for_order_confirmation', [ __CLASS__, 'hide_district_in_order_address' ], 10, 4 );

		// Lazy register — 只在 Store API request 或 frontend cart/checkout/edit-address 頁攤平 370 鄉鎮。
		add_action( 'rest_api_init', [ __CLASS__, 'maybe_register_field' ] );
		add_action( 'wp', [ __CLASS__, 'maybe_register_field' ] );
		add_action( 'template_redirect', [ __CLASS__, 'drop_invalid_saved_district' ], 20 );

		// 我的帳號的編輯地址是傳統表單，鄉鎮市區就是 city 下拉；區塊用的鄉鎮欄位（全台攤平、不分縣市）
		// 不放進表單，改在 WooCommerce 存檔（template_redirect 10）之前照送出的縣市與 city 補上它的值，
		// 存進去的就跟 city 是同一個鄉鎮，也不會因為欄位空白被判成沒填。
		add_filter( 'woocommerce_address_to_edit', [ __CLASS__, 'remove_from_account_form' ], 20, 2 );
		add_action( 'template_redirect', [ __CLASS__, 'fill_account_district' ], 9 );
	}

	/**
	 * @param mixed $address      表單欄位。
	 * @param mixed $address_type billing 或 shipping。
	 * @return mixed
	 */
	public static function remove_from_account_form( $address, $address_type ) {
		if ( is_array( $address ) && is_string( $address_type ) ) {
			unset( $address[ '_wc_' . $address_type . '/' . self::FIELD_ID ] );
		}
		return $address;
	}

	/**
	 * 編輯地址送出時，把區塊鄉鎮欄位的值照送出的縣市與 city 補進請求（WooCommerce 從 $_POST 讀額外欄位）。
	 * 跟 WooCommerce 驗同一顆 nonce；city 不屬於該縣市時補空值，由 DistrictCheck 擋下並說明。
	 */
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
	 * 某縣市的鄉鎮在區塊鄉鎮欄位裡的選項值（同名鄉鎮第二次出現起帶 |縣市）；對不上回空字串。
	 *
	 * @param string $state 縣市代碼。
	 * @param string $city  鄉鎮市區名稱。
	 */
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

	/**
	 * 只在區塊結帳把核心 city 藏起來 —— 那裡由 moksafowo/district 額外欄位取代它。
	 *
	 * 傳統結帳沒有額外欄位這回事，city 就是鄉鎮市區的下拉本體；若在這裡也標
	 * hidden，WooCommerce 的 country-select.js 會照 locale 把 #billing_city_field
	 * 藏掉，而 validate_district_for_home() 又要求宅配必填 → 顧客看不到欄位、
	 * 卻被擋在「請選擇鄉鎮市區」，整頁結不了帳。「我的帳號 → 地址」也是傳統表單。
	 */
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

	/** Store API 請求一律是區塊；前台則看結帳頁本身是不是區塊，且只限結帳頁。 */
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


	/**
	 * @param bool                $show    是否顯示。
	 * @param array<string,mixed> $field   欄位定義。
	 * @param array<string,mixed> $fields  所有欄位。
	 * @param array<string,mixed> $context 呼叫情境。
	 */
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
		// CVS 取貨 → 不需鄉鎮市區。
		if ( self::chosen_shipping_is_cvs() ) {
			return;
		}
		// 不需運送或寄到國外 → 沒有台灣鄉鎮可選。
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
		// 不需運送（虛擬、下載商品）或寄到國外的訂單沒有台灣鄉鎮可選，不檢查。
		if ( empty( $order->get_shipping_methods() ) ) {
			return;
		}
		$country = (string) ( $order->get_shipping_country() ?: $order->get_billing_country() );
		if ( '' !== $country && 'TW' !== $country ) {
			return;
		}
		if ( self::order_ships_to_cvs( $order ) ) {
			return; // CVS 取貨 → 免填
		}
		if ( '' === $order->get_shipping_city() && '' === $order->get_billing_city() ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'moksafowo_district_required',
				esc_html__( 'Please select a district for home delivery orders.', 'moksa-for-woocommerce' ),
				400
			);
		}
	}

	/**
	 * 超商取貨的運送方式：繼承共用超商類別的，加上各物流模組自己登記的
	 * （PAYUNi 依溫層分開的 7-11 方式沒有繼承共用類別）。
	 *
	 * @param string              $id      運送方式 ID（不含 instance 編號）。
	 * @param array<string,mixed> $methods WC 已註冊的運送方式。
	 */
	private static function is_cvs_method( string $id, array $methods ): bool {
		if ( ( $methods[ $id ] ?? null ) instanceof \Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod ) {
			return true;
		}
		return in_array( $id, (array) apply_filters( 'moksafowo_cvs_shipping_method_ids', [] ), true );
	}

	/**
	 * 訂單選的是超商取貨。
	 *
	 * @param \WC_Order $order 訂單。
	 */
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
		// Block Store API：additional_fields[moksafowo/district]
		$fields = CheckoutInput::post_array( 'additional_fields' );
		$v      = isset( $fields[ self::FIELD_ID ] ) && is_string( $fields[ self::FIELD_ID ] ) ? $fields[ self::FIELD_ID ] : '';
		if ( '' !== $v ) {
			return explode( '|', $v, 2 )[0];
		}
		// Block 下單時 fill_city_from_district 已把值寫進 customer/order city — 再撈一次 session customer。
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
	 * 鄉鎮下拉的選項：API 不支援動態 options，攤平全 370 鄉鎮一次列入；同名（如「東區」）加 |state 後綴。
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
	 * 會員資料裡存的鄉鎮值不在選單裡（其他格式、手動匯入、其他外掛寫的）時清掉。
	 * 區塊結帳會把它帶進表單，送出時 WC 回「提供的 moksafowo/district 無效」整筆擋下，
	 * 即使選超商、欄位標「選填」也一樣。清掉後顧客重選即可。
	 */
	public static function drop_invalid_saved_district(): void {
		if ( ! is_user_logged_in() || ! function_exists( 'WC' ) || ! ( is_checkout() || is_cart() ) ) {
			return;
		}
		$valid = array_column( self::options(), 'value' );
		if ( ! $valid ) {
			return;
		}
		$keys = [ '_wc_shipping/' . self::FIELD_ID, '_wc_billing/' . self::FIELD_ID ];
		// 工作階段裡的顧客（結帳頁讀這份）跟資料庫裡的會員資料各清一次。
		$targets = [];
		if ( WC()->customer instanceof \WC_Customer ) {
			$targets[] = WC()->customer;
		}
		$targets[] = new \WC_Customer( get_current_user_id() );
		foreach ( $targets as $customer ) {
			$changed = false;
			foreach ( $keys as $key ) {
				$value = $customer->get_meta( $key, true, 'edit' );
				if ( is_string( $value ) && '' !== $value && ! in_array( $value, $valid, true ) ) {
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
				// 宅配才必填：超商取貨送門市不需要鄉鎮。寫成條件式，標籤會跟著運送方式即時切換
				// （固定 false 時宅配也標「選填」）；伺服器另由 enforce_district_block() 守門。
				'required'    => self::required_for_home_delivery(),
				'placeholder' => __( 'Select…', 'moksa-for-woocommerce' ),
				'options'     => $options,
			// additional checkout fields 沒有 priority option，順序與寬度走 CSS order property。
			]
		);
	}

	/**
	 * 台灣地址、需要寄送、而且選的不是超商時才必填。
	 *
	 * @return array<string,mixed>
	 */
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
