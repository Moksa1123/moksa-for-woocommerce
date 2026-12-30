<?php

namespace Moksafowo\Modules\PayuniShipping;

use Automattic\Jetpack\Constants;
use Moksafowo\Modules\Payuni\Credentials;
use Moksafowo\Modules\PayuniShipping\Api\Crypto;
use Moksafowo\Modules\PayuniShipping\Frontend\AddressFormatter;
use Moksafowo\Modules\PayuniShipping\Frontend\EnqueueScripts;
use Moksafowo\Modules\PayuniShipping\Frontend\CheckoutFields;
use Moksafowo\Modules\PayuniShipping\Frontend\StoreValidation;
use Moksafowo\Modules\PayuniShipping\Operations\SaveShippingMeta;
use Moksafowo\Modules\PayuniShipping\Settings\SettingsTab;
use Moksafowo\Modules\PayuniShipping\Utils\MethodIdPredicates;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\B2CFrozen;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\B2CNormal;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\C2CFrozen;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\C2CNormal;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\B2CUnified as Seven711B2CUnified;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\C2CUnified as Seven711C2CUnified;
use Moksafowo\Modules\PayuniShipping\Providers\TCat\HDFrozen;
use Moksafowo\Modules\PayuniShipping\Providers\TCat\HDNormal;
use Moksafowo\Modules\PayuniShipping\Providers\TCat\HDRefrigerated;
use Moksafowo\Modules\PayuniShipping\Providers\TCat\HDUnified;
use Moksafowo\Modules\PayuniShipping\Utils\SingletonTrait;
use Moksafowo\Modules\PayuniShipping\Utils\ShipType;
use Moksafowo\Modules\PayuniShipping\Utils\GoodsType;
use Moksafowo\Modules\PayuniShipping\Utils\LgsType;
use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;
use Moksafowo\Modules\PayuniShipping\Utils\ServiceType;
use Moksafowo\Modules\PayuniShipping\Admin\OrderEdit;
use Moksafowo\Modules\PayuniShipping\Api\ShippingRequest;
use Moksafowo\Modules\PayuniShipping\Api\ShippingResponse;
use Moksafowo\Modules\PayuniShipping\Frontend\StoreSelector;



defined( 'ABSPATH' ) || exit;


class PayuniShipping {

	use SingletonTrait;


	public static $log_enabled = false;


	public static $log = false;


	public static $mer_id;


	public static $hashkey;


	public static $hashiv;


	public static $testmode;


	public static $api_url;


	public static $shipping_status_url;



	public static $order_status_ready_shipping;


	public static $order_status_at_logistic_center;


	public static $order_status_at_sender_cvs;


	public static $order_status_delivering;


	public static $order_status_at_receiver_cvs;


	public static $order_status_pickuped;

	private static $tcat_delivery_time;


	public static $cvs_selector_layout;


	protected static $js_data;


	public static $cvs_methods = array(
		'moksafowo_payuni_shipping_711_c2c_normal' => C2CNormal::class,
		'moksafowo_payuni_shipping_711_c2c_frozen' => C2CFrozen::class,
		'moksafowo_payuni_shipping_711_b2c_normal' => B2CNormal::class,
		'moksafowo_payuni_shipping_711_b2c_frozen' => B2CFrozen::class,
		'moksafowo_payuni_shipping_711_c2c'        => Seven711C2CUnified::class,
		'moksafowo_payuni_shipping_711_b2c'        => Seven711B2CUnified::class,
	);


	public static $hd_methods = array(
		'moksafowo_payuni_shipping_tcat_normal'       => HDNormal::class,
		'moksafowo_payuni_shipping_tcat_frozen'       => HDFrozen::class,
		'moksafowo_payuni_shipping_tcat_refrigerated' => HDRefrigerated::class,
		'moksafowo_payuni_shipping_tcat'              => HDUnified::class,
	);


	public static function init() {

		self::get_instance();

		self::$mer_id  = Credentials::merchant_id();
		self::$hashkey = Credentials::hashkey();
		self::$hashiv  = Credentials::hashiv();

		self::$log_enabled = wc_string_to_bool( get_option( 'moksafowo_payuni_shipping_debug_log_enabled', 'no' ) );
		// 跟憑證用同一個開關，API 網址與憑證才不會一個測試、一個正式。
		self::$testmode = Credentials::test_mode_enabled();
		self::$api_url  = ( self::$testmode ) ? 'https://sandbox-api.payuni.com.tw/api' : 'https://api.payuni.com.tw/api';

		self::$shipping_status_url = add_query_arg( 'wc-api', 'shipping_status_callback', home_url( '/' ) );

		self::$order_status_ready_shipping     = get_option( 'moksafowo_payuni_shipping_order_status_ready_shipping' );
		self::$order_status_at_logistic_center = get_option( 'moksafowo_payuni_shipping_order_status_at_logistic_center' );
		self::$order_status_at_sender_cvs      = get_option( 'moksafowo_payuni_shipping_order_status_at_sender_cvs' );
		self::$order_status_delivering         = get_option( 'moksafowo_payuni_shipping_order_status_delivering' );
		self::$order_status_at_receiver_cvs    = get_option( 'moksafowo_payuni_shipping_order_status_at_receiver_cvs' );
		self::$order_status_pickuped           = get_option( 'moksafowo_payuni_shipping_order_status_pickuped' );

		self::$tcat_delivery_time = get_option( 'moksafowo_payuni_shipping_tcat_delivery_time', '04' );
		// 必須跟 SettingsTab 的 'default' 一致，否則沒存過設定的站台顯示與實際欄數不同。
		self::$cvs_selector_layout = get_option( 'moksafowo_payuni_shipping_cvs_selector_layout', 'single_column' );

		add_filter( 'woocommerce_shipping_methods', array( self::get_instance(), 'moksafowo_payuni_add_shipping_methods' ) );
		add_filter( 'woocommerce_checkout_fields', array( self::get_instance(), 'moksafowo_payuni_shpping_cvs_field' ), 9999 );
		add_filter( 'woocommerce_update_order_review_fragments', array( self::get_instance(), 'shipping_choose_cvs_info' ) );
		add_action( 'woocommerce_checkout_process', array( self::get_instance(), 'moksafowo_payuni_shipping_fields_validation' ) );

		add_action( 'woocommerce_checkout_create_order', array( self::get_instance(), 'moksafowo_payuni_save_order_hd_shipping_meta' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( Frontend\StoreValidation::class, 'validate_block_phone' ), 20 );
		// 區塊結帳不跑上面那個 hook；沒寫入物流類型，付款後就建不出黑貓物流單。
		add_action(
			'woocommerce_store_api_checkout_update_order_from_request',
			static fn ( \WC_Order $order ) => SaveShippingMeta::save_hd_shipping_meta( $order, array() )
		);
		add_action( 'wp_enqueue_scripts', array( self::get_instance(), 'moksafowo_payuni_checkout_enqueue_scripts' ), 9 );
		add_filter( 'woocommerce_order_formatted_shipping_address', array( self::get_instance(), 'moksafowo_payuni_raw_shipping_address' ), 10, 2 );
		add_filter( 'woocommerce_localisation_address_formats', array( self::get_instance(), 'moksafowo_payuni_address_format' ) );
		add_filter( 'woocommerce_formatted_address_replacements', array( self::get_instance(), 'moksafowo_payuni_shipping_address_replacements' ), 10, 2 );
		add_filter( 'woocommerce_shipping_address_map_url_parts', array( self::get_instance(), 'moksafowo_payuni_shipping_address_map' ), 10, 2 );

		\Moksafowo\Support\RequestScope::front( [ Frontend\CustomerOrderView::class, 'init' ] );

		add_action( 'admin_enqueue_scripts', array( self::get_instance(), 'moksafowo_payuni_enqueue_admin_script' ) );
		add_action( 'woocommerce_saved_order_items', array( self::get_instance(), 'moksafowo_payuni_saved_order_items' ), 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( self::get_instance(), 'set_default_payment_gateway_over_20000' ) );

		ShippingRequest::init();
		ShippingResponse::init();
		add_action( 'moksafowo_payuni_update_shipping_order_status', [ Webhook\StatusMapper::class, 'handle_legacy_action' ], 20, 3 );
		Webhook\Reconciler::init();
		\Moksafowo\Support\RequestScope::order_screen( [ OrderEdit::class, 'init' ] );
		\Moksafowo\Support\RequestScope::front( [ StoreSelector::class, 'init' ] );
		Frontstage::init();
		add_filter( 'woocommerce_order_get_formatted_shipping_address', [ Admin\OrderListHelper::class, 'inject_address' ], 10, 3 );
		Operations\PrintProxy::init();
		\Moksafowo\Support\RequestScope::order_screen( [ Returns\Admin::class, 'init' ] );
		\Moksafowo\Support\RequestScope::front( [ Returns\CustomerView::class, 'init' ] );

		add_filter( 'moksafowo_shipping_batch_print_providers', [ __CLASS__, 'register_batch_print' ] );
		// 分溫層的 7-11 方式沒繼承共用超商類別，要另外登記「超商不需要鄉鎮」。
		add_filter(
			'moksafowo_cvs_shipping_method_ids',
			static fn ( array $ids ): array => array_merge( $ids, array_keys( self::$cvs_methods ) )
		);
		// 幕前模式在付款頁選門市，結帳頁不選店也不驗門市。
		if ( ! CreateMode::is_frontend() ) {
			add_filter( \Moksafowo\Modules\Shipping\Admin\CvsStoreEditor::PROVIDERS_FILTER, [ __CLASS__, 'register_cvs_store_editor' ] );
		}
		add_filter( 'moksafowo_shipping_tracking_entries', [ Emails\EmailTrackingProvider::class, 'maybe_provide' ], 10, 3 );
	}

	public static function register_cvs_store_editor( array $providers ): array {
		$methods = [];
		foreach ( array_keys( (array) self::$cvs_methods ) as $mid ) {
			$methods[ (string) $mid ] = (string) $mid;
		}
		if ( empty( $methods ) ) {
			return $providers;
		}
		$providers['payuni'] = [
			'label'            => __( 'PAYUNi convenience store pickup', 'moksa-for-woocommerce' ),
			'methods'          => $methods,
			'meta'             => [
				'id'      => \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ID,
				'name'    => \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_NAME,
				'address' => \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ADDRESS,
			],
			'open_map'         => [ Frontend\StoreSelector::class, 'admin_map_payload' ],
			'session_store_id' => [ Frontend\StoreSelector::class, 'session_store_id' ],
			// 顯示層讀 STORE_DATA_JSON／舊三鍵，要全部一起寫才對得上。
			'sync'             => static function ( \WC_Order $order, array $store ): void {
				$order->update_meta_data( Utils\OrderMeta::STORE_DATA_JSON, wp_json_encode( $store ) );
				$order->update_meta_data( Utils\OrderMeta::StoreId, $store['id'] );
				$order->update_meta_data( Utils\OrderMeta::StoreName, $store['name'] );
				$order->update_meta_data( Utils\OrderMeta::StoreAddr, $store['address'] );
			},
		];
		return $providers;
	}

	public static function register_batch_print( array $providers ): array {
		$cvs_titles = [
			'moksafowo_payuni_shipping_711_c2c'        => __( 'PAYUNi 7-ELEVEN C2C pickup', 'moksa-for-woocommerce' ),
			'moksafowo_payuni_shipping_711_b2c'        => __( 'PAYUNi 7-ELEVEN B2C pickup', 'moksa-for-woocommerce' ),
			'moksafowo_payuni_shipping_711_c2c_normal' => __( 'PAYUNi 7-ELEVEN store-to-store ambient', 'moksa-for-woocommerce' ),
			'moksafowo_payuni_shipping_711_c2c_frozen' => __( 'PAYUNi 7-ELEVEN store-to-store frozen', 'moksa-for-woocommerce' ),
			'moksafowo_payuni_shipping_711_b2c_normal' => __( 'PAYUNi 7-ELEVEN bulk ambient', 'moksa-for-woocommerce' ),
			'moksafowo_payuni_shipping_711_b2c_frozen' => __( 'PAYUNi 7-ELEVEN bulk frozen', 'moksa-for-woocommerce' ),
		];
		$hd_titles  = [
			'moksafowo_payuni_shipping_tcat'              => __( 'PAYUNi T-Cat home delivery', 'moksa-for-woocommerce' ),
			'moksafowo_payuni_shipping_tcat_normal'       => __( 'PAYUNi T-Cat ambient', 'moksa-for-woocommerce' ),
			'moksafowo_payuni_shipping_tcat_frozen'       => __( 'PAYUNi T-Cat frozen', 'moksa-for-woocommerce' ),
			'moksafowo_payuni_shipping_tcat_refrigerated' => __( 'PAYUNi T-Cat chilled', 'moksa-for-woocommerce' ),
		];
		$cvs        = array_intersect_key( $cvs_titles, self::$cvs_methods );
		$hd         = array_intersect_key( $hd_titles, self::$hd_methods );

		// 多溫層拆單有多筆紀錄；舊單只有單一 ShipTradeNo。
		$counter  = static function ( \WC_Order $o ): int {
			$records = Operations\CreateOrderUnified::get_records( $o );
			if ( ! empty( $records ) ) {
				return count( $records );
			}
			return '' !== (string) $o->get_meta( Utils\OrderMeta::ShipTradeNo ) ? 1 : 0;
		};
		$temps_fn = static function ( \WC_Order $o ): array {
			$out = [];
			foreach ( Operations\CreateOrderUnified::get_records( $o ) as $r ) {
				$t = (int) ( $r['temp'] ?? 0 );
				if ( $t > 0 ) {
					$out[ $t ] = true;
				}
			}
			return array_keys( $out );
		};

		$lister  = static function ( \WC_Order $o ): array {
			$out = [];
			foreach ( Operations\CreateOrderUnified::get_records( $o ) as $r ) {
				$out[] = [
					'id'         => (string) ( $r['ship_trade_no'] ?? '' ),
					'tracking'   => (string) ( $r['odno'] ?? '' ),
					'created_at' => (string) ( $r['created_at'] ?? '' ),
					'temp'       => (string) ( $r['temp'] ?? '' ),
					'note'       => (string) ( $r['rtn_msg'] ?? '' ),
				];
			}
			return $out;
		};
		$deleter = static fn( \WC_Order $o, string $id ): bool => Operations\CreateOrderUnified::delete_record( $o, $id );

		if ( ! empty( $cvs ) ) {
			$providers['moksafowo-payuni-cvs'] = [
				'label'           => __( 'PAYUNi convenience store labels', 'moksa-for-woocommerce' ),
				'category'        => 'cvs',
				'method_ids'      => $cvs,
				'handler'         => [ Operations\BatchPrint::class, 'cvs' ],
				'record_counter'  => $counter,
				'record_temps'    => $temps_fn,
				'record_lister'   => $lister,
				'record_deleter'  => $deleter,
				// C2C 只能 A4。
				'paper_modes'     => [ '1', '2' ],
				'row_paper_modes' => static function ( \WC_Order $o ): array {
					$lgs_type = (string) $o->get_meta( \Moksafowo\Modules\PayuniShipping\Utils\OrderMeta::LgsType );
					return 'B2C' === $lgs_type ? [ '1', '2' ] : [ '1' ];
				},
			];
		}
		if ( ! empty( $hd ) ) {
			$providers['moksafowo-payuni-home'] = [
				'label'          => __( 'PAYUNi home delivery labels', 'moksa-for-woocommerce' ),
				'category'       => 'home',
				'method_ids'     => $hd,
				'handler'        => [ Operations\BatchPrint::class, 'home' ],
				'record_counter' => $counter,
				'record_temps'   => $temps_fn,
				'record_lister'  => $lister,
				'record_deleter' => $deleter,
				'paper_modes'    => [ '1' ], // TCAT PrintType 固定 1，API 不接受 paper size
			];
		}
		return $providers;
	}


	public function moksafowo_payuni_add_shipping_methods( $methods ) {
		$methods['moksafowo_payuni_shipping_711_c2c_normal']    = C2CNormal::class;
		$methods['moksafowo_payuni_shipping_711_c2c_frozen']    = C2CFrozen::class;
		$methods['moksafowo_payuni_shipping_711_b2c_normal']    = B2CNormal::class;
		$methods['moksafowo_payuni_shipping_711_b2c_frozen']    = B2CFrozen::class;
		$methods['moksafowo_payuni_shipping_tcat_normal']       = HDNormal::class;
		$methods['moksafowo_payuni_shipping_tcat_frozen']       = HDFrozen::class;
		$methods['moksafowo_payuni_shipping_tcat_refrigerated'] = HDRefrigerated::class;
		$methods['moksafowo_payuni_shipping_711_c2c']           = Seven711C2CUnified::class;
		$methods['moksafowo_payuni_shipping_711_b2c']           = Seven711B2CUnified::class;
		$methods['moksafowo_payuni_shipping_tcat']              = HDUnified::class;
		return $methods;
	}


	public function moksafowo_payuni_add_shipping_settings( $settings ) {
		if ( is_array( $settings ) ) {
			$settings[] = new SettingsTab();
		} else {
			$other_settings = $settings;
			$settings       = array( new SettingsTab(), $other_settings );
		}

		return $settings;
	}


	public function set_default_payment_gateway_over_20000( $available_gateways ) {
		if ( ! is_admin() && is_checkout() && WC()->cart ) {
			$cart_total          = WC()->cart->total;
			$default_pro_gateway = 'moksafowo_payuni_credit';
			$default_upp_gateway = 'moksafowo_payuni_unified';

			if ( $cart_total > 20000 ) {
				if ( isset( $available_gateways[ $default_pro_gateway ] ) ) {
					WC()->session->set( 'chosen_payment_method', $default_pro_gateway );
				} elseif ( isset( $available_gateways[ $default_upp_gateway ] ) ) {
					WC()->session->set( 'chosen_payment_method', $default_upp_gateway );
				}
			}
		}
		return $available_gateways;
	}



	public static function moksafowo_payuni_shpping_cvs_field( $fields ) {
		$chosen_shipping_methods = WC()->session ? WC()->session->get( 'chosen_shipping_methods' ) : array();
		$is_payuni_cvs           = false;
		$is_payuni_hd            = false;

		if ( ! empty( $chosen_shipping_methods ) ) {
			$chosen_method = $chosen_shipping_methods[0];
			$method_id     = strpos( $chosen_method, ':' ) !== false ? explode( ':', $chosen_method )[0] : $chosen_method;

			if ( self::is_moksafowo_payuni_shipping_cvs( $method_id ) ) {
				$is_payuni_cvs = true;
			} elseif ( self::is_moksafowo_payuni_shipping_hd( $method_id ) ) {
				$is_payuni_hd = true;
			}
		}

		if ( ( $is_payuni_cvs || $is_payuni_hd ) && ! isset( $fields['shipping']['shipping_phone'] ) ) {
			$fields['shipping']['shipping_phone'] = array(
				'label'    => __( 'Shipping Phone', 'moksa-for-woocommerce' ),
				'required' => true,
				'type'     => 'tel',
				'validate' => array( 'phone' ),
				'class'    => array( 'form-row-wide', 'moksafowo-payuni-shipping-field' ),
				'priority' => 100,
			);
		}

		// 有一包是宅配就要留著地址欄。
		if ( is_checkout() && $is_payuni_cvs && StoreSelector::all_packages_cvs( $chosen_shipping_methods ) ) {
			$cvs_hide_fields = array(
				'shipping_country',
				'shipping_postcode',
				'shipping_state',
				'shipping_city',
				'shipping_address_1',
				'shipping_address_2',
				'shipping_company',
			);

			foreach ( $cvs_hide_fields as $field_key ) {
				if ( isset( $fields['shipping'][ $field_key ] ) ) {
					if ( ! isset( $fields['shipping'][ $field_key ]['class'] ) ) {
						$fields['shipping'][ $field_key ]['class'] = array();
					} elseif ( ! is_array( $fields['shipping'][ $field_key ]['class'] ) ) {
						$fields['shipping'][ $field_key ]['class'] = array( $fields['shipping'][ $field_key ]['class'] );
					}
					$fields['shipping'][ $field_key ]['class'][] = 'moksafowo-payuni-cvs-hide';
				}
			}
		}

		return apply_filters( 'moksafowo_payuni_shipping_cvs_fields', $fields );
	}


	public static function moksafowo_payuni_setup_shipping_info() {
		self::$js_data = array();

		$chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );
		$chosen_method_id        = strstr( $chosen_shipping_methods[0], ':', true );
		self::log( 'moksafowo_payuni_setup_shipping_info, chosen_method_id:' . $chosen_method_id );
		if ( ! self::is_moksafowo_payuni_shipping_cvs( $chosen_method_id ) ) {
			self::log( 'moksafowo_payuni_setup_shipping_info, chosen_method_id is not payuni 7-11 cvs, return' );
			return;
		}

		$encrypt_info = array(
			'MerID'        => Credentials::merchant_id(),
			'Timestamp'    => time(),
			'MerKeyNo'     => '1234567890',
			'GoodsType'    => '1', // 1常溫, 2冷凍
			'LgsType'      => LgsType::get_lgs_type_by_shipping_method( $chosen_method_id ),
			'ShipType'     => '1', // 1=Seven
			'MapType'      => '2',
			'MapReturnURL' => esc_url( WC()->api_request_url( 'moksafowo_payuni_choose_cvs_callback' ) . '?cid=' . WC()->cart->get_cart_hash() ),
			'Tag'          => '2',
			'MobileTag'    => wp_is_mobile() ? 'Y' : 'N',
		);

		self::log( 'payuni setup shipping info, request encrypt info:' . wc_print_r( $encrypt_info, true ) );

		self::$js_data['shipping_data']['methods']  = $chosen_method_id;
		self::$js_data['shipping_data']['ShipType'] = ShipType::get_ship_type( $chosen_method_id );

		$encrypted_info = self::encrypt( $encrypt_info );

		if ( self::is_moksafowo_payuni_shipping_cvs( $chosen_method_id ) ) {
			self::$js_data['shipping_data']['source']        = 'shipping_choose_cvs';
			self::$js_data['shipping_data']['is_payuni_cvs'] = true;
			self::$js_data['shipping_data']['MerID']         = Credentials::merchant_id();
			self::$js_data['shipping_data']['Version']       = '1.1';
			self::$js_data['shipping_data']['EncryptInfo']   = $encrypted_info;
			self::$js_data['shipping_data']['HashInfo']      = self::hash_info( $encrypted_info );
			self::$js_data['shipping_data']['ajax_url']      = self::$api_url . '/logistics/ship_map';
		}
	}


	public static function shipping_choose_cvs_info( $fragments ) {

		$chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );
		// 購物車不用寄送，或顧客還沒選運送方式。
		if ( ! is_array( $chosen_shipping_methods ) || empty( $chosen_shipping_methods[0] ) ) {
			return $fragments;
		}
		$chosen_method_id = strstr( $chosen_shipping_methods[0], ':', true );

		if ( ! self::is_moksafowo_payuni_shipping_cvs( $chosen_method_id ) ) {
			return $fragments;
		}

		if ( ! empty( self::$js_data ) ) {

			$ship_type               = ShipType::get_ship_type( $chosen_method_id );
			$chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );
			$chosen_method_id        = strstr( $chosen_shipping_methods[0], ':', true );
			self::log( 'chosen_method_id:' . $chosen_method_id );

			if ( self::is_moksafowo_payuni_shipping_cvs( $chosen_method_id ) ) {
				self::$js_data['shipping_data']['ShipType'] = $ship_type;
				if ( array_key_exists( 'methods', self::$js_data['shipping_data'] ) ) {
					self::$js_data['shipping_data']['methods'] = $chosen_method_id;
				}

				$store_data = WC()->session->get( 'moksafowo_payuni_selected_store_data' );
				if ( ! empty( $store_data ) && is_array( $store_data ) ) {
					self::$js_data['shipping_data']['store_info']    = array(
						'store_id'      => $store_data['id'] ?? '',
						'store_name'    => $store_data['name'] ?? '',
						'store_address' => $store_data['address'] ?? '',
					);
					self::$js_data['shipping_data']['is_payuni_cvs'] = true;
				} else {
					self::$js_data['shipping_data']['store_info']    = null;
					self::$js_data['shipping_data']['is_payuni_cvs'] = true;
				}
			} elseif ( self::is_moksafowo_payuni_shipping_hd( $chosen_method_id ) ) {
				self::$js_data['shipping_data']                  = array();
				self::$js_data['shipping_data']['ShipType']      = $ship_type;
				self::$js_data['shipping_data']['methods']       = $chosen_method_id;
				self::$js_data['shipping_data']['is_payuni_cvs'] = false;
			} else {
				self::$js_data['shipping_data']                  = array();
				self::$js_data['shipping_data']['is_payuni_cvs'] = false;
			}

			$fragments['moksafowo_payuni_shipping_info'] = apply_filters( 'moksafowo_payuni_setup_cvs_data', self::$js_data, $chosen_shipping_methods );

		}

		return $fragments;
	}



	public static function moksafowo_payuni_shipping_fields_validation() {
		StoreValidation::classic_fields_validation();
	}

	public static function setup_family_frozen_shipping_fields_requirements( $fields ) {
		return CheckoutFields::setup_family_frozen_shipping_fields_requirements( $fields );
	}

	public static function setup_cvs_shipping_fields_requirements( $fields ) {
		return CheckoutFields::setup_cvs_shipping_fields_requirements( $fields );
	}

	public static function setup_hd_shipping_fields_requirements( $fields ) {
		return CheckoutFields::setup_hd_shipping_fields_requirements( $fields );
	}

	public static function remove_shipping_phone_required( $fields ) {
		return CheckoutFields::remove_shipping_phone_required( $fields );
	}


	public static function moksafowo_payuni_save_order_hd_shipping_meta( $order, $data ) {
		SaveShippingMeta::save_hd_shipping_meta( $order, $data );
	}

	public static function moksafowo_payuni_checkout_enqueue_scripts() {
		EnqueueScripts::checkout();
	}

	public static function moksafowo_payuni_enqueue_admin_script() {
		EnqueueScripts::admin();
	}


	public static function moksafowo_payuni_raw_shipping_address( $raw_address, $order ) {
		return AddressFormatter::raw_shipping_address( $raw_address, $order );
	}

	public static function moksafowo_payuni_address_format( $address_formats ) {
		return AddressFormatter::address_format( $address_formats );
	}

	public static function moksafowo_payuni_shipping_address_replacements( $replacements, $args ) {
		return AddressFormatter::address_replacements( $replacements, $args );
	}

	public static function moksafowo_payuni_shipping_address_map( $address, $order ) {
		return AddressFormatter::address_map( $address, $order );
	}


	public static function save_shipping_info( $order, $data ) {
		SaveShippingMeta::save_ship_trade_no( $order, $data );
	}

	public static function moksafowo_payuni_saved_order_items( $order_id, $items ) {
		SaveShippingMeta::on_saved_order_items( $order_id, $items );
	}

	public static function get_order_total_weight( $order ) {
		return SaveShippingMeta::get_order_total_weight( $order );
	}


	public static function needs_cvs( $method_id ) {
		return MethodIdPredicates::needs_cvs( $method_id );
	}

	public static function is_moksafowo_payuni_shipping_cvs( $shipping_method_id ) {
		return MethodIdPredicates::is_moksafowo_payuni_shipping_cvs( $shipping_method_id );
	}

	public static function is_payuni_shipping( $shipping_method_id ) {
		return MethodIdPredicates::is_payuni_shipping( $shipping_method_id );
	}

	public static function is_moksafowo_payuni_shipping_hd( $shipping_method_id ) {
		return MethodIdPredicates::is_moksafowo_payuni_shipping_hd( $shipping_method_id );
	}

	public static function is_payuni_payment( $payment_method ) {
		return MethodIdPredicates::is_payuni_payment( $payment_method );
	}


	public static function moksafowo_payuni_get_shipping_phone( $order ) {
		if ( version_compare( Constants::get_constant( 'WC_VERSION' ), '5.6.0', '>=' ) ) {
			// 區塊結帳常只填帳單電話；收件手機空的話 PAYUNi 會拒絕建單。
			return $order->get_shipping_phone() ?: $order->get_billing_phone();
		} else {
			return $order->get_meta( '_shipping_phone' );
		}
	}


	public function update_checkout_on_payment_method_change() {
		// no-op
	}

	public static function format_cvs_shipno( $order ) {
		return AddressFormatter::format_cvs_shipno( $order );
	}


	public static function credentials(): array {
		return [ Credentials::hashkey(), Credentials::hashiv() ];
	}

	public static function encrypt( $encrypt_info ) {
		return Crypto::encrypt( is_array( $encrypt_info ) ? $encrypt_info : [] );
	}

	public static function decrypt( string $encrypt_str = '' ) {
		return Crypto::decrypt( $encrypt_str );
	}

	public static function hash_info( string $encrypt_str = '' ) {
		return Crypto::hash_info( $encrypt_str );
	}


	public function moksafowo_payuni_add_action_links( $links ) {
		$setting_links = array(
			'<a href="' . admin_url( 'admin.php?page=wc-settings&tab=payuni&section=shipping' ) . '">' . __( 'General Settings', 'moksa-for-woocommerce' ) . '</a>',
			'<a href="' . admin_url( 'admin.php?page=wc-settings&tab=shipping' ) . '">' . __( 'Shipping Settings', 'moksa-for-woocommerce' ) . '</a>',
		);
		return array_merge( $links, $setting_links );
	}


	public static function log( $message, $level = 'info' ) {
		if ( ! self::$log_enabled ) {
			return;
		}
		$msg_str = is_string( $message ) ? $message : (string) wp_json_encode( $message );
		$method  = in_array( $level, [ 'info', 'warning', 'error', 'debug' ], true ) ? $level : 'info';
		\Moksafowo\Logging\Logger::{$method}( 'payuni-shipping', $msg_str );
	}


	public static function get_mer_id() {
		return self::$mer_id;
	}


	public static function get_tcat_delivery_time() {
		return self::$tcat_delivery_time;
	}
}
