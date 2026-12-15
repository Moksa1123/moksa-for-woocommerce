<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

defined( 'ABSPATH' ) || exit;

final class TwAddress {

	private static ?array $states_cache = null;

	private static ?array $cities_cache = null;

	/**
	 * FieldManager 的 hook 用類別回呼登記：類別等 hook 觸發才載入。
	 * 舊的排序勾選還在才需要搬遷（要載入 FieldManager）。
	 */
	private static function init_field_manager(): void {
		add_action( 'woocommerce_admin_field_moksafowo_field_manager', [ FieldManager::class, 'render_field' ] );
		\Moksafowo\Support\RequestScope::screen_hook( [ 'wc-settings' ], 'admin_enqueue_scripts', [ FieldManager::class, 'enqueue_admin_assets' ] );
		add_action( 'wp_enqueue_scripts', [ FieldManager::class, 'enqueue_pairing_script' ] );
		if ( null !== get_option( 'moksafowo_tw_address_reorder_fields', null ) ) {
			FieldManager::migrate_legacy_toggle();
		}
		if ( \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::TW_FIELD_LAYOUT ) ) {
			add_filter( 'woocommerce_default_address_fields', [ FieldManager::class, 'apply_to_default_fields' ], 20 );
			add_filter( 'woocommerce_billing_fields', [ FieldManager::class, 'apply_to_billing_fields' ], 20 );
			add_filter( 'woocommerce_shipping_fields', [ FieldManager::class, 'apply_to_shipping_fields' ], 20 );

			// 區塊結帳不讀 fields filter，要改 WC 的 visibility option 才同步。
			add_filter( 'option_woocommerce_checkout_company_field', [ FieldManager::class, 'override_wc_company_visibility' ] );
			add_filter( 'option_woocommerce_checkout_address_2_field', [ FieldManager::class, 'override_wc_address_2_visibility' ] );
			add_filter( 'option_woocommerce_checkout_phone_field', [ FieldManager::class, 'override_wc_phone_visibility' ] );
		}
	}

	/** 後台限定：訂單列表電話欄只在訂單畫面登記；一行地址在後台（含 AJAX）都套。 */
	private static function init_admin_display(): void {
		if ( is_admin() && 'yes' === get_option( 'moksafowo_admin_order_list_phone', 'no' ) ) {
			\Moksafowo\Support\RequestScope::order_screen( [ AdminAddressDisplay::class, 'init_list_column' ] );
		}
		if ( is_admin() && 'yes' === get_option( 'moksafowo_admin_order_one_line_address', 'no' ) ) {
			add_filter( 'woocommerce_order_get_formatted_billing_address', [ AdminAddressDisplay::class, 'one_line' ], 20, 3 );
			add_filter( 'woocommerce_order_get_formatted_shipping_address', [ AdminAddressDisplay::class, 'one_line' ], 20, 3 );
		}
	}

	public static function init(): void {
		// 欄位排序：設定頁欄位渲染一定要登記；區塊開關只管排序本身。
		self::init_field_manager();

		// 電話格式不跟地址工具的區塊開關連動。與 PhoneRule::enabled() 同一個設定。
		if ( 'yes' === get_option( 'moksafowo_tw_address_phone_validate', 'no' ) ) {
			PhoneValidator::init();
		}
		self::init_admin_display();

		// 欄位順序是另一區，不能被 TW_ADDRESS 的早退擋掉。
		$layout_on = self::field_layout_on();

		if ( ! \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::TW_ADDRESS ) ) {
			if ( $layout_on ) {
				self::init_frontend_assets();
			}
			return;
		}

		if ( 'yes' === get_option( 'moksafowo_tw_address_dropdown_enabled', 'no' ) ) {
			self::init_dropdown();
			LegacyStateMap::init();
		}
		if ( 'yes' === get_option( 'moksafowo_tw_address_name_swap', 'no' ) ) {
			self::init_name_swap();
		}
		if ( self::hide_country_active() ) {
			self::init_hide_country();
		}

		// 區塊結帳只認 {name}；100 要跑在 PayuniShipping（10）之後。
		add_filter( 'woocommerce_localisation_address_formats', [ __CLASS__, 'tw_address_format_use_name_token' ], 100 );
		add_filter( 'woocommerce_formatted_address_replacements', [ __CLASS__, 'tw_name_token_last_first_order' ], 10, 2 );
		// 99：要跑在物流外掛（多半 10）之後，否則縣市名又被蓋回代碼。
		add_filter( 'woocommerce_formatted_address_replacements', [ __CLASS__, 'repair_pseudo_country_state' ], 99, 2 );

		if ( self::any_toggle_on() || $layout_on ) {
			self::init_frontend_assets();
			add_filter( 'woocommerce_countries', [ __CLASS__, 'tw_first_in_dropdown' ] );
		}
	}

	/** 地址工具與欄位順序兩區共用，重複 add_* 由 WP 去重。 */
	private static function init_frontend_assets(): void {
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_shared_css' ] );
		add_filter( 'body_class', [ __CLASS__, 'add_body_classes' ] );
	}

	public static function tw_address_format_use_name_token( array $formats ): array {
		if ( isset( $formats['TW'] ) ) {
			$formats['TW'] = "{postcode}\n{country} {state} {city}\n{address_1} {address_2}\n{company}\n{last_name} {first_name}\n";
		}
		return $formats;
	}

	/** 物流外掛把 country 換成 PNHD 之類的假值時，WC 查不到縣市名；國別不是 TW 但縣市對得上台灣代碼時補中文。 */
	public static function repair_pseudo_country_state( array $replacements, array $args ): array {
		$country = (string) ( $args['country'] ?? '' );
		$state   = (string) ( $args['state'] ?? '' );
		if ( '' === $state || 'TW' === $country ) {
			return $replacements;
		}
		$label = self::state_label( $state );
		if ( $label !== $state ) {
			$replacements['{state}'] = $label;
		}
		return $replacements;
	}

	public static function tw_name_token_last_first_order( array $replacements, array $args ): array {
		if ( ( $args['country'] ?? '' ) !== 'TW' ) {
			return $replacements;
		}
		$last  = (string) ( $args['last_name'] ?? '' );
		$first = (string) ( $args['first_name'] ?? '' );
		$name  = trim( $last . ' ' . $first );
		if ( '' !== $name ) {
			$replacements['{name}'] = $name;
		}
		return $replacements;
	}

	/** 閘門必須跟 FieldManager::layout_enabled() 一樣，古典與區塊結帳才一致。 */
	private static function field_layout_on(): bool {
		return \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::TW_FIELD_LAYOUT );
	}

	private static function any_toggle_on(): bool {
		foreach ( [
			'moksafowo_tw_address_dropdown_enabled',
			'moksafowo_tw_address_name_swap',
			'moksafowo_tw_address_hide_country',
		] as $opt ) {
			if ( 'yes' === get_option( $opt, 'no' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function init_dropdown(): void {
		add_filter( 'woocommerce_states', [ __CLASS__, 'load_states' ] );
		add_filter( 'woocommerce_billing_fields', [ __CLASS__, 'set_city_field_type' ] );
		add_filter( 'woocommerce_shipping_fields', [ __CLASS__, 'set_city_field_type' ] );
		// 強制 city 非必填，由 validate_district_for_home 單一裁定。
		add_filter( 'woocommerce_checkout_fields', [ __CLASS__, 'relax_checkout_city_required' ], 100 );
		add_filter( 'woocommerce_form_field_city', [ __CLASS__, 'render_city_field' ], 10, 4 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_dropdown_assets' ] );

		BlockField::init();
		DistrictCheck::init();
	}

	public static function load_states( array $states ): array {
		$tw = self::get_states();
		if ( ! empty( $tw ) ) {
			$states = array_merge( $states, [ 'TW' => $tw ] );
		}
		return $states;
	}

	public static function relax_checkout_city_required( array $fields ): array {
		foreach ( [ 'billing', 'shipping' ] as $group ) {
			if ( isset( $fields[ $group ][ $group . '_city' ] ) ) {
				$fields[ $group ][ $group . '_city' ]['required'] = false;
			}
		}
		return $fields;
	}

	public static function set_city_field_type( array $fields ): array {
		$account = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'edit-address' );
		foreach ( [ 'billing_city', 'shipping_city' ] as $key ) {
			if ( isset( $fields[ $key ] ) ) {
				$fields[ $key ]['type'] = 'city';
				// 結帳時改由 BlockField::validate_district_for_home() 依物流類型驗證。
				if ( ! $account ) {
					$fields[ $key ]['required'] = false;
				}
			}
		}
		return $fields;
	}

	public static function render_city_field( string $field, string $key, array $args, $value ): string {
		$after              = ! empty( $args['clear'] ) ? '<div class="clear"></div>' : '';
		$required_indicator = '';
		if ( $args['required'] ) {
			$args['class'][]    = 'validate-required';
			$required_indicator = '&nbsp;<span class="required" aria-hidden="true">*</span>';
		}
		if ( ! empty( $args['validate'] ) ) {
			foreach ( $args['validate'] as $v ) {
				$args['class'][] = 'validate-' . $v;
			}
		}

		$custom_attrs = [];
		if ( ! empty( $args['custom_attributes'] ) && is_array( $args['custom_attributes'] ) ) {
			foreach ( $args['custom_attributes'] as $a => $v ) {
				$custom_attrs[] = esc_attr( $a ) . '="' . esc_attr( $v ) . '"';
			}
		}

		$html = '<p class="form-row ' . esc_attr( implode( ' ', $args['class'] ) ) . '" id="' . esc_attr( $args['id'] ) . '_field">';
		if ( $args['label'] ) {
			$html .= '<label for="' . esc_attr( $args['id'] ) . '" class="' . esc_attr( implode( ' ', $args['label_class'] ) ) . '">' . wp_kses_post( $args['label'] ) . $required_indicator . '</label>';
		}

		$country_key = 'billing_city' === $key ? 'billing_country' : 'shipping_country';
		$state_key   = 'billing_city' === $key ? 'billing_state' : 'shipping_state';
		$current_cc  = WC()->checkout->get_value( $country_key );
		$current_sc  = WC()->checkout->get_value( $state_key );

		$country_cities = self::get_cities( $current_cc );

		$html .= '<span class="woocommerce-input-wrapper">';
		if ( is_array( $country_cities ) ) {
			// data-moksafowo-state：前端換縣市時靠它判斷要不要保留原本的鄉鎮。
			$html .= '<select name="' . esc_attr( $key ) . '" id="' . esc_attr( $args['id'] ) . '" class="city_select ' . esc_attr( implode( ' ', $args['input_class'] ) ) . '" data-moksafowo-state="' . esc_attr( (string) $current_sc ) . '" ' . implode( ' ', $custom_attrs ) . ' placeholder="' . esc_attr( $args['placeholder'] ) . '">';
			$html .= '<option value="">' . esc_html__( 'Select…', 'moksa-for-woocommerce' ) . '</option>';

			$dropdown = [];
			if ( $current_sc && isset( $country_cities[ $current_sc ] ) ) {
				$dropdown = $country_cities[ $current_sc ];
			}

			foreach ( $dropdown as $city ) {
				$opt_attr = '';
				if ( is_array( $city ) ) {
					$opt_attr  = 'value="' . esc_attr( $city[0] ) . '" data-postcode="' . esc_attr( $city[1] ) . '"';
					$opt_attr .= selected( $value, $city[0], false );
					$label     = $city[0];
				} else {
					$opt_attr = 'value="' . esc_attr( $city ) . '"' . selected( $value, $city, false );
					$label    = $city;
				}
				$html .= '<option ' . $opt_attr . '>' . esc_html( $label ) . '</option>';
			}
			$html .= '</select>';
		} else {
			$html .= '<input type="text" class="input-text ' . esc_attr( implode( ' ', $args['input_class'] ) ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $args['placeholder'] ) . '" name="' . esc_attr( $key ) . '" id="' . esc_attr( $args['id'] ) . '" ' . implode( ' ', $custom_attrs ) . ' />';
		}

		if ( $args['description'] ) {
			$html .= '<span class="description">' . esc_attr( $args['description'] ) . '</span>';
		}
		$html .= '</span></p>' . $after;

		return $html;
	}

	public static function postcode_autofill_enabled(): bool {
		return 'yes' === get_option( 'moksafowo_tw_address_postcode_autofill', 'yes' );
	}

	public static function enqueue_dropdown_assets(): void {
		if ( ! is_cart() && ! is_checkout() && ! is_wc_endpoint_url( 'edit-address' ) ) {
			return;
		}

		$shared_data = [
			'cities'            => self::get_cities(),
			'postcode_autofill' => self::postcode_autofill_enabled(),
			'i18n'              => [
				'select_placeholder' => __( 'Select…', 'moksa-for-woocommerce' ),
			],
		];

		wp_enqueue_script(
			'moksafowo-tw-address',
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/Address/assets/js/moksafowo-tw-address.js',
			// 要在 wc-country-select 的換縣市事件之後接著換鄉鎮清單。
			[ 'jquery', 'woocommerce', 'wc-country-select' ],
			MOKSAFOWO_VERSION,
			true
		);
		wp_localize_script( 'moksafowo-tw-address', 'moksafowo_tw_address', $shared_data );
	}

	private static function init_name_swap(): void {
		// 區塊結帳的順序改由 block_field_order_css() 控制。
		add_filter( 'woocommerce_default_address_fields', [ __CLASS__, 'swap_name_priorities' ] );
	}

	public static function swap_name_priorities( array $fields ): array {
		if ( isset( $fields['last_name'] ) ) {
			$fields['last_name']['priority'] = 5;
		}
		if ( isset( $fields['first_name'] ) ) {
			$fields['first_name']['priority'] = 15;
		}
		return $fields;
	}

	/** 區塊結帳不讀 priority，改用 CSS order 排（地址表單是 flex）。 */
	private static function block_field_order_css(): string {
		$scope = '.wp-block-woocommerce-checkout';
		$map   = [
			'first_name' => '.wc-block-components-address-form__first_name',
			'last_name'  => '.wc-block-components-address-form__last_name',
			'company'    => '.wc-block-components-address-form__company',
			'country'    => '.wc-block-components-address-form__country',
			'address_1'  => '.wc-block-components-address-form__address_1',
			// 地址第二行收合時連結也要跟著排。
			'address_2'  => ':is(.wc-block-components-address-form__address_2,.wc-block-components-address-form__address_2-toggle)',
			'state'      => '.wc-block-components-address-form__state',
			// 外層 class 由 JS 加上會被 React 洗掉，所以同時比對 WC 的固定 class。
			'city'       => ':is(.moksafowo-tw-district-wrapper,.wc-block-components-select-input-moksafowo-district,.wc-block-components-address-form__city)',
			'postcode'   => '.wc-block-components-address-form__postcode',
			'phone'      => '.wc-block-components-address-form__phone',
		];

		// 50% 與 flex 預設基準相同（兩兩並排），100% 用 flex:0 0 100% 整列。
		if ( self::field_layout_on() ) {
			$css  = '';
			$idx  = 0;
			$used = [];
			foreach ( FieldManager::get_layout() as $item ) {
				$key = (string) ( $item['key'] ?? '' );
				if ( ! isset( $map[ $key ] ) ) {
					continue;
				}
				++$idx;
				$used[] = $map[ $key ];
				$flex   = 50 === (int) ( $item['width'] ?? 100 ) ? '1 0 calc(50% - 12px)' : '0 0 100%';
				$css   .= sprintf( '%s %s{order:%d;flex:%s !important}', $scope, $map[ $key ], $idx, $flex );
			}
			return $css . self::narrow_screen_flex_fallback( $scope, $used );
		}

		if ( 'yes' === get_option( 'moksafowo_tw_address_name_swap', 'no' ) ) {
			return sprintf(
				'%1$s %2$s{order:-2}%1$s %3$s{order:-1}',
				$scope,
				$map['last_name'],
				$map['first_name']
			) . self::narrow_screen_flex_fallback( $scope, [ $map['last_name'], $map['first_name'] ] );
		}

		return '';
	}

	/** WC 在 400px 以下沒宣告 flex，order 會失效；補 flex 並一律整列（WC 在這寬度本來就是單欄）。 */
	private static function narrow_screen_flex_fallback( string $scope, array $selectors ): string {
		if ( empty( $selectors ) ) {
			return '';
		}
		$form = sprintf(
			'%1$s .wc-block-checkout__billing-fields .wc-block-components-address-form,%1$s .wc-block-checkout__shipping-fields .wc-block-components-address-form',
			$scope
		);
		$full = implode(
			',',
			array_map(
				static fn ( string $sel ): string => $scope . ' ' . $sel,
				array_unique( $selectors )
			)
		);
		// 新版 WC 用 @container、舊版用 @media，兩種都補。
		$rule = sprintf( '{%s{display:flex;flex-wrap:wrap}%s{flex:0 0 100%% !important}}', $form, $full );
		return '@media (max-width:399px)' . $rule . '@container (max-width:399px)' . $rule;
	}

	public static function default_location_tw( $location ) {
		$location = is_array( $location ) ? $location : [];
		if ( 'TW' !== ( $location['country'] ?? '' ) ) {
			$location['country'] = 'TW';
			$location['state']   = '';
		}
		return $location;
	}

	private static function init_hide_country(): void {
		add_filter( 'default_checkout_billing_country', [ __CLASS__, 'default_country_tw' ] );
		add_filter( 'default_checkout_shipping_country', [ __CLASS__, 'default_country_tw' ] );
		// 區塊結帳的國家欄也藏起來，顧客改不了，所以新顧客一律從台灣開始。
		add_filter( 'woocommerce_customer_default_location_array', [ __CLASS__, 'default_location_tw' ] );
		// 110：要跑在 tw_address_format_use_name_token(100) 之後。
		add_filter( 'woocommerce_localisation_address_formats', [ __CLASS__, 'strip_country_from_tw_format' ], 110 );
	}

	/**
	 * 區塊結帳的地址摘要卡是一整個字串，CSS 蓋不掉，要從格式拿掉 {country}；格式全站共用且會快取，所以只在結帳／購物車頁改。
	 *
	 * @return array<string,string>
	 */
	public static function strip_country_from_tw_format( array $formats ): array {
		if ( is_admin() || ! isset( $formats['TW'] ) ) {
			return $formats;
		}
		if ( ! function_exists( 'is_checkout' ) || ( ! is_checkout() && ! is_cart() ) ) {
			return $formats;
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return $formats;
		}

		// 連同後面的空格一起拿掉，避免雙空白。
		$formats['TW'] = str_replace( [ '{country} ', '{country}' ], '', $formats['TW'] );
		return $formats;
	}

	public static function default_country_tw( $country ) {
		return $country ?: 'TW';
	}

	public static function tw_first_in_dropdown( array $countries ): array {
		if ( is_admin() ) {
			return $countries;
		}
		if ( ! isset( $countries['TW'] ) ) {
			return $countries;
		}
		$tw = $countries['TW'];
		unset( $countries['TW'] );
		return [ 'TW' => $tw ] + $countries;
	}

	/** 欄位排版也靠這個判斷配對，兩邊不一致會錯位。 */
	public static function hide_country_active(): bool {
		return \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::TW_ADDRESS )
			&& 'yes' === get_option( 'moksafowo_tw_address_hide_country', 'no' );
	}

	public static function add_body_classes( array $classes ): array {
		if ( self::hide_country_active() ) {
			$classes[] = 'moksafowo-tw-hide-country';
		}
		if ( 'yes' === get_option( 'moksafowo_tw_address_name_swap', 'no' ) ) {
			$classes[] = 'moksafowo-tw-name-swap';
		}

		if ( self::field_layout_on() ) {
			foreach ( FieldManager::get_layout() as $item ) {
				$key = sanitize_html_class( (string) $item['key'] );
				if ( empty( $item['enabled'] ) ) {
					$classes[] = 'moksafowo-tw-disable-' . $key;
					continue;
				}
				$width     = (int) ( $item['width'] ?? 100 );
				$classes[] = 'moksafowo-tw-w-' . $key . '-' . ( 50 === $width ? 50 : 100 );
			}
		}

		return $classes;
	}

	public static function enqueue_shared_css(): void {
		if ( ! is_cart() && ! is_checkout() && ! is_wc_endpoint_url( 'edit-address' ) ) {
			return;
		}
		$path    = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/Address/assets/css/moksafowo-tw-address.css';
		$version = file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOWO_VERSION;
		wp_enqueue_style(
			'moksafowo-tw-address',
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/Address/assets/css/moksafowo-tw-address.css',
			[],
			$version
		);

		$order_css = self::block_field_order_css();
		if ( '' !== $order_css ) {
			wp_add_inline_style( 'moksafowo-tw-address', $order_css );
		}
	}

	public static function state_label( string $code ): string {
		if ( '' === $code ) {
			return '';
		}
		$map = self::get_states();
		return isset( $map[ $code ] ) ? (string) $map[ $code ] : $code;
	}

	/** @return string[] */
	public static function shipping_address_lines( \WC_Order $order ): array {
		$lines    = array();
		$postcode = (string) $order->get_shipping_postcode();
		if ( '' !== $postcode ) {
			$lines[] = $postcode;
		}
		$city = (string) $order->get_shipping_city();
		if ( '' === $city ) {
			$city = (string) $order->get_meta( '_wc_shipping/moksafowo/district' );
		}
		$state_city = trim( self::state_label( (string) $order->get_shipping_state() ) . ' ' . $city );
		if ( '' !== $state_city ) {
			$lines[] = $state_city;
		}
		$street = trim( (string) $order->get_shipping_address_1() . ' ' . (string) $order->get_shipping_address_2() );
		if ( '' !== $street ) {
			$lines[] = $street;
		}
		return $lines;
	}

	public static function format_shipping_address( \WC_Order $order, bool $with_zip = true ): string {
		// city 空才退用區塊結帳的鄉鎮附加欄位。
		$district = (string) $order->get_shipping_city();
		if ( '' === $district ) {
			$district = (string) $order->get_meta( '_wc_shipping/moksafowo/district' );
		}
		$parts = array_filter(
			[
				self::state_label( (string) $order->get_shipping_state() ),
				$district,
				(string) $order->get_shipping_address_1(),
				(string) $order->get_shipping_address_2(),
			],
			static fn( string $v ): bool => '' !== $v
		);

			if ( $with_zip ) {
				$zip = (string) $order->get_shipping_postcode();
				if ( '' !== $zip ) {
					array_unshift( $parts, $zip );
				}
			}
			return implode( ' ', $parts );
	}

	private static function get_states(): array {
		if ( null === self::$states_cache ) {
			$file               = __DIR__ . '/Data/states-tw.php';
			$data               = is_file( $file ) ? include $file : [];
			self::$states_cache = $data['TW'] ?? [];
		}
		return self::$states_cache;
	}

	public static function get_cities( ?string $cc = null ) {
		if ( null === self::$cities_cache ) {
			$file               = __DIR__ . '/Data/cities-tw.php';
			$data               = is_file( $file ) ? include $file : [];
			self::$cities_cache = is_array( $data ) ? $data : [];
		}

		if ( null !== $cc ) {
			return self::$cities_cache[ $cc ] ?? false;
		}
		return self::$cities_cache;
	}
}
