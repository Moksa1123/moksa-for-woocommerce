<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Frontend;

use Moksafowo\Modules\NewebpayShipping\Api\Helper;
use Moksafowo\Modules\NewebpayShipping\Api\ShippingRequest;
use Moksafowo\Modules\NewebpayShipping\Module;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class StoreSelector {

	private const NONCE_ACTION     = 'moksafowo_newebpay_shipping_store';
	private const TRANSIENT_PREFIX = 'moksafowo_newebpay_store_';
	private const STATE_PREFIX     = 'moksafowo_newebpay_state_';
	private const SESSION_KEY      = 'moksafowo_newebpay_shipping_store';
	private const TOKEN_QUERY      = 'moksafowo_newebpay_store';

	public static function init(): void {
		// 門市 token 在渲染結帳頁的請求裡就兌換：走 AJAX 會跟 update_order_review 併發，門市被蓋掉而結不了帳。
		add_action( 'template_redirect', [ __CLASS__, 'consume_token_early' ], 5 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );

		add_action( 'wp_ajax_moksafowo_newebpay_shipping_open_map', [ __CLASS__, 'ajax_open_map' ] );
		add_action( 'wp_ajax_nopriv_moksafowo_newebpay_shipping_open_map', [ __CLASS__, 'ajax_open_map' ] );
		add_action( 'wp_ajax_moksafowo_newebpay_shipping_resolve_token', [ __CLASS__, 'ajax_resolve_token' ] );
		add_action( 'wp_ajax_nopriv_moksafowo_newebpay_shipping_resolve_token', [ __CLASS__, 'ajax_resolve_token' ] );

		add_action( 'woocommerce_api_moksafowo_newebpay_shipping_map_callback', [ __CLASS__, 'handle_callback' ] );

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
		if ( ! self::is_checkout_page() ) {
			return;
		}
		$handle  = 'moksafowo-newebpay-shipping-store';
		$js_path = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/NewebpayShipping/assets/js/store-selector.js';
		$ver     = file_exists( $js_path ) ? (string) filemtime( $js_path ) : MOKSAFOWO_VERSION;

		\Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::enqueue();
		wp_register_script(
			$handle,
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/NewebpayShipping/assets/js/store-selector.js',
			[ 'jquery', \Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::SCRIPT ],
			$ver,
			true
		);
		wp_localize_script(
			$handle,
			'moksafowo_newebpay_shipping',
			[
				'ajax_url'    => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( self::NONCE_ACTION ),
				'cvs_methods' => array_keys( Module::method_map() ),
				'token_query' => self::TOKEN_QUERY,
				'carriers'    => self::enabled_carriers(),
				// token 已在 template_redirect 兌換進 session。
				'store'       => self::session_store(),
				'i18n'        => [
					'select'        => __( 'Choose a pickup store', 'moksa-for-woocommerce' ),
					'change'        => __( 'Change store', 'moksa-for-woocommerce' ),
					'pick_carrier'  => __( 'Choose a convenience store:', 'moksa-for-woocommerce' ),
					'none_selected' => __( 'No pickup store chosen yet', 'moksa-for-woocommerce' ),
					'store_id'      => __( 'Store number', 'moksa-for-woocommerce' ),
					'error'         => __( 'The NewebPay store picker could not be opened. Please try again later.', 'moksa-for-woocommerce' ),
				],
			]
		);
		wp_enqueue_script( $handle );
	}

	/** @return array<int, array{ship_type:string, name:string}> B2C 只支援 7-ELEVEN。 */
	private static function enabled_carriers(): array {
		$labels = [
			'1' => __( '7-ELEVEN', 'moksa-for-woocommerce' ),
			'2' => __( 'FamilyMart', 'moksa-for-woocommerce' ),
			'3' => __( 'Hi-Life', 'moksa-for-woocommerce' ),
			'4' => __( 'OK mart', 'moksa-for-woocommerce' ),
		];
		if ( 'B2C' === \Moksafowo\Modules\NewebpayShipping\Api\Helper::lgs_type() ) {
			return [
				[
					'ship_type' => '1',
					'name'      => $labels['1'],
				],
			];
		}
		$enabled = array_map( 'strval', (array) get_option( 'moksafowo_newebpay_shipping_enabled_carriers', [ '1', '2', '3', '4' ] ) );
		$out     = [];
		foreach ( $labels as $type => $name ) {
			// 數字字串鍵會被轉成 int。
			if ( in_array( (string) $type, $enabled, true ) ) {
				$out[] = [
					'ship_type' => (string) $type,
					'name'      => $name,
				];
			}
		}
		return ! empty( $out ) ? $out : [
			[
				'ship_type' => '1',
				'name'      => $labels['1'],
			],
		];
	}

	private static function is_checkout_page(): bool {
		if ( is_checkout() ) {
			return true;
		}
		$post = get_post();
		return $post instanceof \WP_Post && (
			has_block( 'woocommerce/checkout', $post )
			|| has_block( 'woocommerce/classic-shortcode', $post )
			|| has_shortcode( $post->post_content, 'woocommerce_checkout' )
		);
	}

	public static function ajax_open_map(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$method_id = sanitize_text_field( Input::post( 'shipping_method' ) );
		if ( str_contains( $method_id, ':' ) ) {
			$method_id = strstr( $method_id, ':', true );
		}
		if ( ! isset( Module::method_map()[ $method_id ] ) ) {
			wp_send_json_error( [ 'message' => __( 'This is not a NewebPay shipping method.', 'moksa-for-woocommerce' ) ] );
		}

		$mtn = self::generate_mtn();
		set_transient(
			self::STATE_PREFIX . $mtn,
			[
				'method_id' => $method_id,
				'time'      => time(),
				'owner'     => \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::current(),
			],
			30 * MINUTE_IN_SECONDS
		);

		$lgs_type  = \Moksafowo\Modules\NewebpayShipping\Api\Helper::lgs_type();
		$ship_type = isset( $_POST['ship_type'] ) ? sanitize_text_field( wp_unslash( $_POST['ship_type'] ) ) : '1';

		$enabled = (array) get_option( 'moksafowo_newebpay_shipping_enabled_carriers', [ '1', '2', '3', '4' ] );
		if ( $enabled && ! in_array( (string) $ship_type, $enabled, true ) ) {
			$ship_type = (string) reset( $enabled ) ?: '1';
		}
		$referrer = esc_url_raw( Input::post( 'referrer' ) );
		set_transient( self::STATE_PREFIX . $mtn . '_ref', $referrer, 30 * MINUTE_IN_SECONDS );

		$result = ShippingRequest::open_store_map(
			[
				'MerchantOrderNo' => $mtn,
				'LgsType'         => $lgs_type,
				'ShipType'        => $ship_type,
				'ReturnURL'       => add_query_arg( 'wc-api', 'moksafowo_newebpay_shipping_map_callback', home_url( '/' ) ),
			]
		);
		if ( ! $result['ok'] ) {
			wp_send_json_error( [ 'message' => $result['message'] ] );
		}
		wp_send_json_success(
			[
				'api_url'   => $result['api_url'],
				'form_data' => $result['form_data'],
			]
		);
	}

	/**
	 * 後台改門市的地圖 payload；state 標 context=admin，callback 才知道要 postMessage 回訂單頁。
	 *
	 * @return array{api_url:string,form_data:array<string,string>}|\WP_Error
	 */
	public static function admin_map_payload( \WC_Order $order, string $method_id ) {
		if ( ! isset( Module::method_map()[ $method_id ] ) ) {
			return new \WP_Error( 'moksafowo_not_newebpay', __( 'This is not a NewebPay shipping method.', 'moksa-for-woocommerce' ) );
		}

		$mtn = self::generate_mtn();
		set_transient(
			self::STATE_PREFIX . $mtn,
			[
				'method_id' => $method_id,
				'time'      => time(),
				'context'   => 'admin',
			],
			30 * MINUTE_IN_SECONDS
		);

		$enabled   = (array) get_option( 'moksafowo_newebpay_shipping_enabled_carriers', [ '1', '2', '3', '4' ] );
		$ship_type = (string) ( $order->get_meta( Keys::NEWEBPAY_SHIPPING_SHIP_TYPE ) ?: '' );
		if ( '' === $ship_type || ( $enabled && ! in_array( $ship_type, $enabled, true ) ) ) {
			$ship_type = $enabled ? (string) reset( $enabled ) : '1';
		}

		$result = ShippingRequest::open_store_map(
			[
				'MerchantOrderNo' => $mtn,
				'LgsType'         => \Moksafowo\Modules\NewebpayShipping\Api\Helper::lgs_type(),
				'ShipType'        => $ship_type,
				'ReturnURL'       => add_query_arg( 'wc-api', 'moksafowo_newebpay_shipping_map_callback', home_url( '/' ) ),
			]
		);
		if ( ! $result['ok'] ) {
			return new \WP_Error( 'moksafowo_map_failed', (string) $result['message'] );
		}

		return [
			'api_url'   => $result['api_url'],
			'form_data' => $result['form_data'],
		];
	}

	public static function handle_callback(): void {
		// 跨站 POST 帶不了 nonce：解密前先驗 HashData，MerchantOrderNo 要對到開地圖時的 transient。
		$encrypted = Input::post( 'EncryptData' );
		$hash      = Input::post( 'HashData' );
		if ( '' === $encrypted || '' === $hash ) {
			Helper::log( 'storeMap callback: missing EncryptData / HashData' );
			status_header( 400 );
			exit( 'Missing payload' );
		}
		// 沒帶或不符一律拒絕。
		$expected = strtoupper( hash( 'sha256', 'HashKey=' . Helper::hash_key() . '&' . $encrypted . '&HashIV=' . Helper::hash_iv() ) );
		if ( ! hash_equals( $expected, strtoupper( $hash ) ) ) {
			Helper::warn( 'storeMap callback: HashData mismatch' );
			status_header( 400 );
			exit( 'Bad hash' );
		}

		$decrypted = Helper::decrypt_trade_info( $encrypted );
		if ( ! is_array( $decrypted ) ) {
			Helper::log( 'storeMap callback: decrypt failed' );
			status_header( 400 );
			exit( 'Decrypt fail' );
		}

		$mtn   = (string) ( $decrypted['MerchantOrderNo'] ?? '' );
		$state = $mtn !== '' ? get_transient( self::STATE_PREFIX . $mtn ) : null;
		if ( ! is_array( $state ) ) {
			// 只記欄位數量，不記內容（門市與訂單資料）。
			Helper::warn(
				'storeMap callback: unknown MTN',
				[
					'mtn'    => $mtn,
					'fields' => count( $decrypted ),
				]
			);
			status_header( 403 );
			exit( 'Unknown trade' );
		}

		// 解密內容是遠端輸入，逐欄 sanitize。
		$clean = static fn( $k ) => sanitize_text_field( (string) ( $decrypted[ $k ] ?? '' ) );
		$store = [
			'id'        => $clean( 'StoreID' ),
			'name'      => $clean( 'StoreName' ),
			'address'   => $clean( 'StoreAddr' ),
			'telephone' => $clean( 'StoreTel' ),
			'lgs_type'  => $clean( 'LgsType' ),
			'ship_type' => $clean( 'ShipType' ),
			'method_id' => sanitize_text_field( (string) ( $state['method_id'] ?? '' ) ),
			'mtn'       => $mtn,
			'owner'     => (string) ( $state['owner'] ?? '' ),
		];
		if ( '' === $store['id'] ) {
			status_header( 400 );
			exit( 'Missing StoreID' );
		}

		// 後台改門市：不碰 session 和訂單，postMessage 回訂單頁讓商家確認。
		if ( 'admin' === ( $state['context'] ?? '' ) ) {
			delete_transient( self::STATE_PREFIX . $mtn );
			delete_transient( self::STATE_PREFIX . $mtn . '_ref' );
			\Moksafowo\Modules\Shipping\Admin\CvsStoreEditor::render_return( $store );
		}

		// 跨站導回時的 session 通常不是顧客的；門市先放 token，回到商店頁再兌換。
		$token = wp_generate_password( 24, false );
		set_transient( self::TRANSIENT_PREFIX . $token, $store, 30 * MINUTE_IN_SECONDS );

		delete_transient( self::STATE_PREFIX . $mtn );
		$referrer = (string) get_transient( self::STATE_PREFIX . $mtn . '_ref' );
		delete_transient( self::STATE_PREFIX . $mtn . '_ref' );

		$base      = $referrer !== '' ? $referrer : wc_get_checkout_url();
		$home_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$base_host = wp_parse_url( $base, PHP_URL_HOST );
		if ( $base_host !== $home_host ) {
			$base = wc_get_checkout_url();
		}
		$url = add_query_arg( self::TOKEN_QUERY, $token, $base );
		wp_safe_redirect( $url );
		exit;
	}

	/** 當場兌換進 session，避開 update_order_review 競態。 */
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
			return; // 已被兌換或過期；前端會退回讀 session。
		}
		// 只兌換給開地圖的那個瀏覽器。
		if ( ! \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::matches( $store['owner'] ?? '' ) ) {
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
		if ( ! is_array( $store ) || ! \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::matches( $store['owner'] ?? '' ) ) {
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

	private static function session_store(): ?array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}
		$store = WC()->session->get( self::SESSION_KEY );
		if ( ! is_array( $store ) || empty( $store['id'] ) ) {
			return null;
		}
		return array(
			'id'      => sanitize_text_field( (string) $store['id'] ),
			'name'    => sanitize_text_field( (string) ( $store['name'] ?? '' ) ),
			'address' => sanitize_text_field( (string) ( $store['address'] ?? '' ) ),
		);
	}

	public static function session_store_id(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		$store = WC()->session->get( self::SESSION_KEY );
		return is_array( $store ) ? (string) ( $store['id'] ?? '' ) : '';
	}

	public static function save_to_order( \WC_Order $order, array $data ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$store = WC()->session->get( self::SESSION_KEY );
		if ( ! is_array( $store ) || empty( $store['id'] ) ) {
			return;
		}
		$is_match = false;
		foreach ( $order->get_shipping_methods() as $m ) {
			if ( str_starts_with( (string) $m->get_method_id(), 'moksafowo_newebpay_shipping_' ) ) {
				$is_match = true;
				break;
			}
		}
		if ( ! $is_match ) {
			return;
		}
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_ID, $store['id'] );
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_NAME, $store['name'] ?? '' );
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_ADDR, $store['address'] ?? '' );
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_TYPE, $store['lgs_type'] ?? 'C2C' );
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_SHIP_TYPE, $store['ship_type'] ?? '1' );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_PROVIDER, 'newebpay' );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ID, $store['id'] );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_NAME, $store['name'] ?? '' );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ADDRESS, $store['address'] ?? '' );
		WC()->session->set( self::SESSION_KEY, null );
	}

	private static function generate_mtn(): string {
		return substr( 'mowpns' . time() . bin2hex( random_bytes( 3 ) ), 0, 30 );
	}
}
