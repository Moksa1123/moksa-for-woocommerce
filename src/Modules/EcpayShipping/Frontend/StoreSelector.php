<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayShipping\Frontend;

use Moksafowo\Modules\EcpayShipping\Api\Helper;
use Moksafowo\Modules\EcpayShipping\Module;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class StoreSelector {

	private const NONCE_ACTION     = 'moksafowo_ecpay_shipping_store';
	private const TRANSIENT_PREFIX = 'moksafowo_ecpay_store_';        // store data after callback (token).
	private const STATE_PREFIX     = 'moksafowo_ecpay_state_';         // session-bound state for anti-tamper.
	private const SESSION_KEY      = 'moksafowo_ecpay_shipping_store';
	private const TOKEN_QUERY      = 'moksafowo_ecpay_store';

	public static function init(): void {
		// 在 template_redirect 兌換門市 token：改用 AJAX 會和 update_order_review 併發，門市被 session 存回蓋掉。
		add_action( 'template_redirect', [ __CLASS__, 'consume_token_early' ], 5 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
		add_action( 'woocommerce_review_order_after_shipping', [ __CLASS__, 'render_classic' ] );
		add_action( 'wp_ajax_moksafowo_ecpay_shipping_open_map', [ __CLASS__, 'ajax_open_map' ] );
		add_action( 'wp_ajax_nopriv_moksafowo_ecpay_shipping_open_map', [ __CLASS__, 'ajax_open_map' ] );

		add_action( 'wp_ajax_moksafowo_ecpay_shipping_get_store', [ __CLASS__, 'ajax_get_store' ] );
		add_action( 'wp_ajax_nopriv_moksafowo_ecpay_shipping_get_store', [ __CLASS__, 'ajax_get_store' ] );

		add_action( 'wp_ajax_moksafowo_ecpay_shipping_resolve_token', [ __CLASS__, 'ajax_resolve_token' ] );
		add_action( 'wp_ajax_nopriv_moksafowo_ecpay_shipping_resolve_token', [ __CLASS__, 'ajax_resolve_token' ] );

		add_action( 'woocommerce_api_moksafowo_ecpay_shipping_map_callback', [ __CLASS__, 'handle_callback' ] );
		add_action( 'woocommerce_checkout_create_order', [ __CLASS__, 'save_to_order' ], 20, 2 );
		add_action(
			'woocommerce_store_api_checkout_update_order_from_request',
			static function ( $order, $request ) {
				if ( $request && method_exists( $request, 'get_param' ) && $request->get_param( '__experimental_calc_totals' ) ) {
					return;
				}
				self::save_to_order( $order, [] );
			},
			20,
			2
		);
	}

	public static function enqueue(): void {
		if ( ! is_checkout() ) {
			return;
		}

		$handle   = 'moksafowo-ecpay-shipping-store';
		$js_path  = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/EcpayShipping/assets/js/store-selector.js';
		$js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : MOKSAFOWO_VERSION;
		$css_path = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/EcpayShipping/assets/css/store-selector.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : MOKSAFOWO_VERSION;

		\Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::enqueue();

		wp_register_script(
			$handle,
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/EcpayShipping/assets/js/store-selector.js',
			[ 'jquery', 'wp-i18n', \Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::SCRIPT ],
			$js_ver,
			true
		);
		wp_localize_script(
			$handle,
			'moksafowo_ecpay_shipping',
			[
				'ajax_url'    => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( self::NONCE_ACTION ),
				'cvs_methods' => array_keys(
					array_filter(
						Module::method_map(),
						static fn( string $cls ) => is_subclass_of( $cls, \Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod::class )
					)
				),
				'token_query' => self::TOKEN_QUERY,
				'i18n'        => [
					'select'        => __( 'Choose a pickup store', 'moksa-for-woocommerce' ),
					'change'        => __( 'Change store', 'moksa-for-woocommerce' ),
					'none_selected' => __( 'No store chosen yet', 'moksa-for-woocommerce' ),
					'store_id'      => __( 'Store number', 'moksa-for-woocommerce' ),
					'error'         => __( 'The ECPay store picker could not be opened. Please try again later.', 'moksa-for-woocommerce' ),
				],
			]
		);
		wp_enqueue_script( $handle );

		wp_register_style(
			$handle,
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/EcpayShipping/assets/css/store-selector.css',
			[],
			$css_ver
		);
		wp_enqueue_style( $handle );
	}

	public static function render_classic(): void {
		// colspan=2：標籤格是空的，佔著只會讓卡片被擠進右邊那條窄欄
		echo '<tr class="moksafowo-ecpay-shipping-store-row" style="display:none"><td colspan="2"><div id="moksafowo-ecpay-shipping-store-host" class="moksafowo-ecpay-shipping-store"></div></td></tr>';
	}

	public static function ajax_open_map(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$method_id = sanitize_text_field( Input::post( 'shipping_method' ) );
		if ( str_contains( $method_id, ':' ) ) {
			$method_id = strstr( $method_id, ':', true );
		}

		$map = Module::method_map();
		if ( ! isset( $map[ $method_id ] ) ) {
			wp_send_json_error( [ 'message' => __( 'This is not an ECPay shipping method.', 'moksa-for-woocommerce' ) ] );
		}

		$class = $map[ $method_id ];
		if ( ! is_subclass_of( $class, \Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod::class ) ) {
			wp_send_json_error( [ 'message' => __( 'This shipping method does not need a store.', 'moksa-for-woocommerce' ) ] );
		}

		$method = new $class();

		$pending_id = self::pending_id();
		$mtn        = Helper::generate_merchant_trade_no( $pending_id );

		$referrer = esc_url_raw( Input::post( 'referrer' ) );
		// 選店回呼沒有簽章：另帶 ExtraData（綠界原樣回傳）讓回呼猜不到。
		$extra = wp_generate_password( 20, false );
		set_transient(
			self::STATE_PREFIX . $mtn,
			[
				'method_id'  => $method_id,
				'pending_id' => $pending_id,
				'referrer'   => $referrer,
				'owner'      => \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::current(),
				'extra'      => $extra,
			],
			30 * MINUTE_IN_SECONDS
		);

		$payment       = sanitize_key( Input::post( 'payment_method' ) );
		$is_collection = self::is_cod_enabled( $payment );
		// MerchantID 要對應 subtype 的憑證組，否則綠界退「找不到加密金鑰」。
		$subtype                  = $method->logistics_sub_type();
		$payload                  = [
			'MerchantID'       => Helper::merchant_id( $subtype ),
			'MerchantTradeNo'  => $mtn,
			'LogisticsType'    => 'CVS',
			'LogisticsSubType' => $subtype,
			'IsCollection'     => $is_collection ? 'Y' : 'N',
			'ServerReplyURL'   => add_query_arg( 'wc-api', 'moksafowo_ecpay_shipping_map_callback', home_url( '/' ) ),
			'ExtraData'        => $extra,
			'Device'           => wp_is_mobile() ? '1' : '0',
		];
		$payload['CheckMacValue'] = Helper::generate_check_mac_value( $payload, $subtype );

		wp_send_json_success(
			[
				'api_url'   => Helper::map_endpoint(),
				'form_data' => $payload,
			]
		);
	}

	/**
	 * 後台改門市：state 標 context=admin，回呼才會 postMessage 回訂單頁。
	 *
	 * @return array{api_url:string,form_data:array<string,string>}|\WP_Error
	 */
	public static function admin_map_payload( \WC_Order $order, string $method_id ) {
		$map = Module::method_map();
		if ( ! isset( $map[ $method_id ] ) ) {
			return new \WP_Error( 'moksafowo_not_ecpay', __( 'This is not an ECPay shipping method.', 'moksa-for-woocommerce' ) );
		}
		$class = $map[ $method_id ];
		if ( ! is_subclass_of( $class, \Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod::class ) ) {
			return new \WP_Error( 'moksafowo_not_cvs', __( 'This shipping method does not need a store.', 'moksa-for-woocommerce' ) );
		}

		$method  = new $class();
		$subtype = $method->logistics_sub_type();
		$mtn     = Helper::generate_merchant_trade_no( $order->get_id() );

		$extra = wp_generate_password( 20, false );
		set_transient(
			self::STATE_PREFIX . $mtn,
			[
				'method_id'  => $method_id,
				'pending_id' => $order->get_id(),
				'referrer'   => '',
				'context'    => 'admin',
				'extra'      => $extra,
			],
			30 * MINUTE_IN_SECONDS
		);

		$payload                  = [
			'MerchantID'       => Helper::merchant_id( $subtype ),
			'MerchantTradeNo'  => $mtn,
			'LogisticsType'    => 'CVS',
			'LogisticsSubType' => $subtype,
			'IsCollection'     => 'cod' === (string) $order->get_payment_method() ? 'Y' : 'N',
			'ServerReplyURL'   => add_query_arg( 'wc-api', 'moksafowo_ecpay_shipping_map_callback', home_url( '/' ) ),
			'ExtraData'        => $extra,
			'Device'           => '0',
		];
		$payload['CheckMacValue'] = Helper::generate_check_mac_value( $payload, $subtype );

		return [
			'api_url'   => Helper::map_endpoint(),
			'form_data' => $payload,
		];
	}

	public static function handle_callback(): void {
		// 綠界跨站 POST，無法帶 nonce；MerchantTradeNo 要對得上開地圖時存的 transient，否則 403。
		$posted = wc_clean( Input::all_post() );

		Helper::log( 'shipping map callback', [ 'fields' => array_map( 'sanitize_key', array_keys( (array) $posted ) ) ] );

		$mtn = isset( $posted['MerchantTradeNo'] ) ? wc_clean( wp_unslash( $posted['MerchantTradeNo'] ) ) : '';
		if ( '' === $mtn ) {
			status_header( 400 );
			echo 'Missing MerchantTradeNo';
			exit;
		}

		$state = get_transient( self::STATE_PREFIX . $mtn );
		$extra = isset( $posted['ExtraData'] ) ? (string) $posted['ExtraData'] : '';
		if ( ! is_array( $state ) || ( isset( $state['extra'] ) && ! hash_equals( (string) $state['extra'], $extra ) ) ) {
			Helper::warn( 'shipping map callback unknown MTN — rejected', [ 'mtn' => $mtn ] );
			status_header( 403 );
			echo 'Unknown trade';
			exit;
		}

		$store = [
			'id'        => isset( $posted['CVSStoreID'] ) ? wc_clean( wp_unslash( $posted['CVSStoreID'] ) ) : '',
			'name'      => isset( $posted['CVSStoreName'] ) ? wc_clean( wp_unslash( $posted['CVSStoreName'] ) ) : '',
			'address'   => isset( $posted['CVSAddress'] ) ? wc_clean( wp_unslash( $posted['CVSAddress'] ) ) : '',
			'telephone' => isset( $posted['CVSTelephone'] ) ? wc_clean( wp_unslash( $posted['CVSTelephone'] ) ) : '',
			'outside'   => isset( $posted['CVSOutSide'] ) ? wc_clean( wp_unslash( $posted['CVSOutSide'] ) ) : '0',
			'method_id' => $state['method_id'],
			'mtn'       => $mtn,
			'owner'     => (string) ( $state['owner'] ?? '' ),
		];

		if ( '' === $store['id'] ) {
			status_header( 400 );
			echo 'Missing CVSStoreID';
			exit;
		}

		// 後台改門市：不碰 session 和訂單，交給商家在訂單頁確認後再存。
		if ( 'admin' === ( $state['context'] ?? '' ) ) {
			delete_transient( self::STATE_PREFIX . $mtn );
			\Moksafowo\Modules\Shipping\Admin\CvsStoreEditor::render_return( $store );
		}

		$token = wp_generate_password( 24, false );
		set_transient( self::TRANSIENT_PREFIX . $token, $store, 30 * MINUTE_IN_SECONDS );

		delete_transient( self::STATE_PREFIX . $mtn );
		$base_url = ! empty( $state['referrer'] ) ? (string) $state['referrer'] : wc_get_checkout_url();
		$home     = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$ref_host = wp_parse_url( $base_url, PHP_URL_HOST );
		if ( $ref_host !== $home ) {
			$base_url = wc_get_checkout_url();
		}
		$checkout_url = add_query_arg( self::TOKEN_QUERY, $token, $base_url );
		wp_safe_redirect( $checkout_url );
		exit;
	}

	public static function consume_token_early(): void {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}
		$token = sanitize_text_field( Input::get( self::TOKEN_QUERY ) );
		if ( '' === $token ) {
			return;
		}

		$store = get_transient( self::TRANSIENT_PREFIX . $token );
		if ( ! is_array( $store ) ) {
			return;
		}
		// 只兌換給開地圖的那個瀏覽器，別人拿到連結不能改他的門市。
		if ( ! \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::matches( $store['owner'] ?? '' ) ) {
			Helper::warn( 'store token owner mismatch — ignored' );
			return;
		}

		if ( function_exists( 'WC' ) ) {
			WC()->initialize_session();
			if ( WC()->session ) {
				WC()->session->set( self::SESSION_KEY, $store );
			}
		}
		delete_transient( self::TRANSIENT_PREFIX . $token );
	}

	public static function ajax_resolve_token(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		$token = sanitize_text_field( Input::post( 'token' ) );
		if ( '' === $token ) {
			wp_send_json_error( [ 'message' => 'missing token' ] );
		}

		$store = get_transient( self::TRANSIENT_PREFIX . $token );
		if ( ! is_array( $store ) ) {
			wp_send_json_error( [ 'message' => 'expired' ] );
		}
		if ( ! \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::matches( $store['owner'] ?? '' ) ) {
			wp_send_json_error( [ 'message' => 'expired' ] );
		}

		if ( function_exists( 'WC' ) ) {
			WC()->initialize_session();
			if ( WC()->session ) {
				WC()->session->set( self::SESSION_KEY, $store );
			}
		}
		delete_transient( self::TRANSIENT_PREFIX . $token );
		wp_send_json_success( $store );
	}

	private static function bare_method_id( string $method_id ): string {
		return str_contains( $method_id, ':' ) ? (string) strstr( $method_id, ':', true ) : $method_id;
	}

	/** 換成別家超商時舊門市不能沿用，否則會拿 7-11 門市代號去建全家的單。 */
	private static function store_matches( array $store, string $method_id ): bool {
		$picked = self::bare_method_id( (string) ( $store['method_id'] ?? '' ) );
		return '' === $picked || self::bare_method_id( $method_id ) === $picked;
	}

	/** 多個包裹時超商不一定排第一包。 */
	private static function chosen_method_id(): string {
		$chosen = WC()->session ? array_map( 'strval', (array) WC()->session->get( 'chosen_shipping_methods', [] ) ) : [];
		$map    = Module::method_map();
		foreach ( $chosen as $method ) {
			$class = $map[ self::bare_method_id( $method ) ] ?? '';
			if ( '' !== $class && is_subclass_of( $class, \Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod::class ) ) {
				return $method;
			}
		}
		return (string) reset( $chosen );
	}

	public static function session_store_id(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		$store = WC()->session->get( self::SESSION_KEY );
		if ( ! is_array( $store ) || ! self::store_matches( $store, self::chosen_method_id() ) ) {
			return '';
		}
		return (string) ( $store['id'] ?? '' );
	}

	public static function ajax_get_store(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			wp_send_json_error( [ 'message' => 'no session' ] );
		}
		$store  = WC()->session->get( self::SESSION_KEY );
		$method = isset( $_POST['shipping_method'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_method'] ) ) : self::chosen_method_id();
		if ( ! is_array( $store ) || empty( $store['id'] ) || ! self::store_matches( $store, $method ) ) {
			wp_send_json_error( [ 'message' => 'no store' ] );
		}
		wp_send_json_success( $store );
	}

	public static function save_to_order( \WC_Order $order, array $data ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$store = WC()->session->get( self::SESSION_KEY );
		if ( ! is_array( $store ) || empty( $store['id'] ) ) {
			return;
		}

		$is_ecpay_cvs = false;
		foreach ( $order->get_shipping_methods() as $method ) {
			$mid = $method->get_method_id();
			if ( isset( Module::method_map()[ $mid ] ) ) {
				$cls = Module::method_map()[ $mid ];
				if ( is_subclass_of( $cls, \Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod::class ) ) {
					$is_ecpay_cvs = self::store_matches( $store, (string) $mid );
					break;
				}
			}
		}
		if ( ! $is_ecpay_cvs ) {
			return;
		}

		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_PROVIDER, 'ecpay' );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ID, $store['id'] );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_NAME, $store['name'] ?? '' );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ADDRESS, $store['address'] ?? '' );

		if ( ! empty( $store['mtn'] ) ) {
			$order->update_meta_data( Keys::ECPAY_LOGISTIC_MERCHANT_TRADE_NO, $store['mtn'] );
		}

		WC()->session->set( self::SESSION_KEY, null );
	}

	private static function pending_id(): int {
		return 0;
	}

	/** 貨到付款要送 IsCollection=Y，地圖才不會列出不收貨款的門市。 */
	private static function is_cod_enabled( string $payment = '' ): bool {
		if ( '' === $payment && function_exists( 'WC' ) && WC()->session ) {
			$payment = (string) WC()->session->get( 'chosen_payment_method', '' );
		}
		return 'cod' === $payment;
	}
}
