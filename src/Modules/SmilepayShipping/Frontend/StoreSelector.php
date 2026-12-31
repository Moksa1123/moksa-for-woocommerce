<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayShipping\Frontend;

use Moksafowo\Modules\SmilepayShipping\Api\Helper;
use Moksafowo\Modules\SmilepayShipping\Api\ShippingRequest;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class StoreSelector {

	private static bool $booted = false;

	public static function init(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'woocommerce_api_moksafowo_smilepay_shipping_emap', [ __CLASS__, 'handle_emap_callback' ] );
		// EMAP 的 url 參數不能帶 query string（回傳時直接接 ?storeid=），後台改門市另開 endpoint。
		add_action( 'woocommerce_api_moksafowo_smilepay_shipping_emap_admin', [ __CLASS__, 'handle_admin_emap_callback' ] );

		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );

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
		if ( ! is_checkout() && ! self::has_checkout_block() ) {
			return;
		}
		$handle  = 'moksafowo-smilepay-shipping-store';
		$js_path = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/SmilepayShipping/assets/js/store-selector.js';
		$ver     = file_exists( $js_path ) ? (string) filemtime( $js_path ) : MOKSAFOWO_VERSION;

		\Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::enqueue();

		wp_register_script(
			$handle,
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/SmilepayShipping/assets/js/store-selector.js',
			[ 'jquery', \Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::SCRIPT ],
			$ver,
			true
		);

		$cvs_service_type = Helper::cvs_service_type(); // C2C or B2C
		$return_url       = home_url( '/wc-api/moksafowo_smilepay_shipping_emap' );
		// 訪客的 nonce 全站相同，擋不住跨站連結，改用 session 算出的值。
		$tempvar = \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::tag( 'smilepay-emap' );

		$emap_urls = [
			'moksafowo_smilepay_shipping_cvs_711'  => ShippingRequest::build_emap_url(
				'711' . $cvs_service_type,
				$tempvar,
				$return_url
			),
			'moksafowo_smilepay_shipping_cvs_fami' => ShippingRequest::build_emap_url(
				'FAMI' . $cvs_service_type,
				$tempvar,
				$return_url
			),
		];

		$selected_store = WC()->session ? [
			'id'      => (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_id', '' ),
			'name'    => (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_name', '' ),
			'address' => (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_address', '' ),
			'method'  => (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_method', '' ),
		] : [];

		wp_localize_script(
			$handle,
			'moksafowo_smilepay_shipping',
			[
				'emap_urls'      => $emap_urls,
				'cvs_methods'    => array_keys( $emap_urls ),
				'selected_store' => $selected_store,
				'i18n'           => [
					'select'        => __( 'Choose a pickup store', 'moksa-for-woocommerce' ),
					'change'        => __( 'Change store', 'moksa-for-woocommerce' ),
					'none_selected' => __( 'No pickup store chosen yet', 'moksa-for-woocommerce' ),
					'store_id'      => __( 'Store number', 'moksa-for-woocommerce' ),
				],
			]
		);
		wp_enqueue_script( $handle );
	}

	private static function has_checkout_block(): bool {
		$post = get_post();
		return $post instanceof \WP_Post && (
			has_block( 'woocommerce/checkout', $post )
			|| has_shortcode( $post->post_content, 'woocommerce_checkout' )
		);
	}

	private const ADMIN_STATE = 'moksafowo_smilepay_admin_emap_';

	/**
	 * 後台改門市的 EMAP 網址。SmilePay 沒有簽章，回程只認同一個管理者剛開過地圖的 transient，且不寫訂單。
	 *
	 * @return array{url:string}|\WP_Error
	 */
	public static function admin_map_payload( \WC_Order $order, string $method_id ) {
		$brands = [
			'moksafowo_smilepay_shipping_cvs_711'  => '711',
			'moksafowo_smilepay_shipping_cvs_fami' => 'FAMI',
		];
		if ( ! isset( $brands[ $method_id ] ) ) {
			return new \WP_Error( 'moksafowo_not_cvs', __( 'This shipping method does not need a store.', 'moksa-for-woocommerce' ) );
		}

		set_transient( self::ADMIN_STATE . get_current_user_id(), 1, 30 * MINUTE_IN_SECONDS );

		return [
			'url' => ShippingRequest::build_emap_url(
				$brands[ $method_id ] . Helper::cvs_service_type(),
				wp_create_nonce( 'moksafowo_smilepay_emap_' . get_current_user_id() ),
				home_url( '/wc-api/moksafowo_smilepay_shipping_emap_admin' )
			),
		];
	}

	public static function handle_admin_emap_callback(): void {
		// 回程無簽章：只把門市畫回訂單編輯頁，商家按更新才存。
		$tempvar = sanitize_text_field( Input::get( 'tempvar' ) );
		if ( ! current_user_can( 'edit_shop_orders' ) || ! get_transient( self::ADMIN_STATE . get_current_user_id() )
			|| ! wp_verify_nonce( $tempvar, 'moksafowo_smilepay_emap_' . get_current_user_id() ) ) {
			wp_die( esc_html__( 'You are not allowed to edit orders.', 'moksa-for-woocommerce' ), 403 );
		}
		delete_transient( self::ADMIN_STATE . get_current_user_id() );

		$store = [
			'id'      => sanitize_text_field( Input::get( 'storeid' ) ),
			'name'    => sanitize_text_field( Input::get( 'storename' ) ),
			'address' => sanitize_text_field( Input::get( 'storeaddress' ) ),
		];
		if ( '' === $store['id'] ) {
			wp_die( esc_html__( 'No pickup store has been chosen yet.', 'moksa-for-woocommerce' ), 400 );
		}

		\Moksafowo\Modules\Shipping\Admin\CvsStoreEditor::render_return( $store );
	}

	public static function handle_emap_callback(): void {
		// 回程無簽章：只寫 session，訂單 meta 在結帳時才寫。
		$store_id      = sanitize_text_field( Input::request( 'storeid' ) );
		$store_name    = sanitize_text_field( Input::request( 'storename' ) );
		$store_address = sanitize_text_field( Input::request( 'storeaddress' ) );

		// 驗不過代表不是本人開的地圖。
		$tempvar = sanitize_text_field( Input::request( 'tempvar' ) );
		if ( '' === $tempvar || ! hash_equals( \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::tag( 'smilepay-emap' ), $tempvar ) ) {
			Helper::warn( 'EMAP callback tempvar invalid — ignored' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		if ( '' === $store_id ) {
			Helper::log( 'EMAP callback missing storeid' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		if ( ! WC()->session ) {
			WC()->initialize_session();
		}
		WC()->session->set( 'moksafowo_smilepay_shipping_store_id', $store_id );
		WC()->session->set( 'moksafowo_smilepay_shipping_store_name', $store_name );
		WC()->session->set( 'moksafowo_smilepay_shipping_store_address', $store_address );
		// 換運送方式時舊門市不能沿用。
		WC()->session->set( 'moksafowo_smilepay_shipping_store_method', self::chosen_method_id() );

		Helper::log(
			'EMAP callback ok',
			[
				'store_id'   => $store_id,
				'store_name' => $store_name,
			]
		);

		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	private static function bare_method_id( string $method_id ): string {
		return str_contains( $method_id, ':' ) ? (string) strstr( $method_id, ':', true ) : $method_id;
	}

	/** 多個包裹時超商不一定排第一包。 */
	private static function chosen_method_id(): string {
		$chosen = WC()->session ? array_map( 'strval', (array) WC()->session->get( 'chosen_shipping_methods', [] ) ) : [];
		foreach ( $chosen as $method ) {
			if ( str_starts_with( $method, 'moksafowo_smilepay_shipping_cvs_' ) ) {
				return self::bare_method_id( $method );
			}
		}
		return self::bare_method_id( (string) reset( $chosen ) );
	}

	private static function store_matches( string $method_id ): bool {
		$picked = WC()->session ? (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_method', '' ) : '';
		return '' === $picked || self::bare_method_id( $method_id ) === $picked;
	}

	public static function session_store_id(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! self::store_matches( self::chosen_method_id() ) ) {
			return '';
		}
		return (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_id', '' );
	}

	public static function save_to_order( $order, $data ): void {
		if ( ! $order instanceof \WC_Order || ! WC()->session ) {
			return;
		}
		$is_smilepay_cvs = false;
		foreach ( $order->get_shipping_methods() as $m ) {
			$mid = (string) $m->get_method_id();
			if ( str_contains( $mid, 'moksafowo_smilepay_shipping_cvs_' ) ) {
				$is_smilepay_cvs = self::store_matches( $mid );
				break;
			}
		}
		if ( ! $is_smilepay_cvs ) {
			return;
		}
		$store_id   = (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_id', '' );
		$store_name = (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_name', '' );
		$store_addr = (string) WC()->session->get( 'moksafowo_smilepay_shipping_store_address', '' );
		if ( '' === $store_id ) {
			return;
		}
		$order->update_meta_data( Keys::SMILEPAY_SHIPPING_STORE_ID, $store_id );
		$order->update_meta_data( Keys::SMILEPAY_SHIPPING_STORE_NAME, $store_name );
		$order->update_meta_data( Keys::SMILEPAY_SHIPPING_STORE_ADDR, $store_addr );
		// 共用門市欄位：通知信、客服查單、AI 都讀這組。
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_PROVIDER, 'smilepay' );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ID, $store_id );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_NAME, $store_name );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ADDRESS, $store_addr );

		// 避免下一張訂單沿用。
		WC()->session->__unset( 'moksafowo_smilepay_shipping_store_id' );
		WC()->session->__unset( 'moksafowo_smilepay_shipping_store_name' );
		WC()->session->__unset( 'moksafowo_smilepay_shipping_store_address' );
		WC()->session->__unset( 'moksafowo_smilepay_shipping_store_method' );
	}
}
