<?php
namespace Moksafowo\Modules\PayuniShipping\Frontend;

use Automattic\Jetpack\Constants;
use Moksafowo\Modules\Payuni\Credentials;
use Moksafowo\Modules\PayuniShipping\Api\ShippingRequest;
use Moksafowo\Modules\PayuniShipping\PayuniShipping;
use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Modules\PayuniShipping\Utils\LgsType;
use Moksafowo\Modules\PayuniShipping\Utils\GoodsType;
use Moksafowo\Modules\PayuniShipping\Utils\ServiceType;
use Moksafowo\Modules\PayuniShipping\Utils\ShipType;
use Moksafowo\Modules\PayuniShipping\Utils\SingletonTrait;

use Moksafowo\Modules\Shared\Frontend\Interstitial;
use Moksafowo\Modules\Shipping\Admin\CvsStoreEditor;
use Moksafowo\Modules\Shipping\Frontend\CvsAddressFields;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

class StoreSelector {

	use SingletonTrait;

	public static function init() {

		self::get_instance();

		// 幕前模式在統一金流付款頁選門市，結帳頁不顯示選店。
		$pick_on_checkout = ! \Moksafowo\Modules\PayuniShipping\CreateMode::is_frontend();
		if ( $pick_on_checkout ) {
			add_action( 'woocommerce_review_order_after_shipping', array( self::get_instance(), 'display_store_selector_after_shipping' ) );
		}

		// 訪客也要能開地圖；handler 以 nonce + session 驗源。
		add_action( 'wp_ajax_moksafowo_payuni_open_store_map', array( __CLASS__, 'ajax_open_store_map' ) );
		add_action( 'wp_ajax_nopriv_moksafowo_payuni_open_store_map', array( __CLASS__, 'ajax_open_store_map' ) );

		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_store_selection' ), 10, 2 );

		// Store API 不觸發 checkout_create_order；試算請求不能清 session，否則真下單找不到門市。
		add_action(
			'woocommerce_store_api_checkout_update_order_from_request',
			static function ( $order, $request ) {
				if ( $request && $request->get_param( '__experimental_calc_totals' ) ) {
					return;
				}
				self::save_store_selection( $order, array() );
			},
			20,
			2
		);

		add_action( 'wp_ajax_moksafowo_payuni_get_store_data', array( __CLASS__, 'ajax_get_store_data' ) );
		add_action( 'wp_ajax_nopriv_moksafowo_payuni_get_store_data', array( __CLASS__, 'ajax_get_store_data' ) );

		// PAYUNi 跨站 POST 在 SameSite=Lax 下會丟 session cookie，改用 transient + token 取回門市。
		add_action( 'wp_ajax_moksafowo_payuni_resolve_store_token', array( __CLASS__, 'ajax_resolve_store_token' ) );
		add_action( 'wp_ajax_nopriv_moksafowo_payuni_resolve_store_token', array( __CLASS__, 'ajax_resolve_store_token' ) );

		add_action( 'wp_ajax_moksafowo_payuni_clear_store_data', array( __CLASS__, 'ajax_clear_store_data' ) );
		add_action( 'wp_ajax_nopriv_moksafowo_payuni_clear_store_data', array( __CLASS__, 'ajax_clear_store_data' ) );

		add_action( 'woocommerce_api_moksafowo_payuni_store_callback', array( __CLASS__, 'handle_store_map_return' ) );

		add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'add_store_data_fragment' ) );

		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'update_session_shipping_method' ) );

		// 渲染結帳頁時就兌換 token：改走 AJAX 會和 update_order_review 併發而把門市蓋掉。
		add_action( 'template_redirect', array( __CLASS__, 'consume_token_early' ), 5 );
		if ( $pick_on_checkout ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		} else {
			// 幕前模式沒有 store-selector.js，隱藏地址欄的腳本要另外載入。
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_billing_toggle' ) );
		}

		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'modify_billing_fields_for_cvs' ), 110 );
		add_filter( 'woocommerce_get_country_locale', array( __CLASS__, 'relax_tw_locale_for_cvs' ), 200 );
		add_filter( 'woocommerce_checkout_posted_data', array( __CLASS__, 'set_default_billing_address_for_cvs' ), 10 );
		add_filter( 'woocommerce_checkout_get_value', array( __CLASS__, 'strip_na_placeholder_for_home_delivery' ), 10, 2 );
		// 會員資料可能存有 'N/A' 佔位；區塊結帳直接讀 customer，不經上面那條。
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( array( 'address_1', 'address_2', 'company', 'postcode', 'city', 'state' ) as $prop ) {
				add_filter( "woocommerce_customer_get_{$type}_{$prop}", array( __CLASS__, 'strip_na_customer_prop' ) );
			}
		}
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'clear_addresses_for_cvs_order' ), 100, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'clear_addresses_for_cvs_block_order' ), 100 );
	}

	public static function clear_addresses_for_cvs_order( \WC_Order $order, array $data ): void {
		if ( ! self::hide_billing_enabled() ) {
			return;
		}
		self::clear_cvs_order_addresses( $order );
	}

	public static function clear_addresses_for_cvs_block_order( \WC_Order $order ): void {
		if ( ! CvsAddressFields::enabled() ) {
			return;
		}
		self::clear_cvs_order_addresses( $order );
	}

	/** 本模組選項和物流進階設定的「超商取貨隱藏地址欄」都要開。 */
	private static function hide_billing_enabled(): bool {
		return CvsAddressFields::enabled()
			&& 'yes' === get_option( 'moksafowo_payuni_shipping_hide_billing_address_fields', 'no' );
	}

	private static function clear_cvs_order_addresses( \WC_Order $order ): void {
		$is_cvs = false;
		foreach ( $order->get_shipping_methods() as $method ) {
			if ( PayuniShipping::needs_cvs( $method->get_method_id() ) ) {
				$is_cvs = true;
				break;
			}
		}
		if ( ! $is_cvs ) {
			return;
		}

		$order->set_billing_address_1( '' );
		$order->set_billing_address_2( '' );
		$order->set_billing_city( '' );
		$order->set_billing_state( '' );
		$order->set_billing_postcode( '' );
		$order->set_billing_company( '' );

		$order->set_shipping_address_1( '' );
		$order->set_shipping_address_2( '' );
		$order->set_shipping_city( '' );
		$order->set_shipping_state( '' );
		$order->set_shipping_postcode( '' );
		$order->set_shipping_company( '' );

		PayuniShipping::log( 'CVS order ' . $order->get_id() . ' addresses cleared.' );
	}

	public static function strip_na_placeholder_for_home_delivery( $value, $input ) {
		if ( ! WC()->session ) {
			return $value;
		}

		// country 不清：它決定運送區域，清掉會讓運送方式全部消失。
		$is_address_field = (bool) preg_match( '/^billing_(address_|postcode|city|state|company)/', (string) $input );
		if ( ! $is_address_field ) {
			if ( 'N/A' === $value && (bool) preg_match( '/^shipping_(address_|postcode|city|state|country|company)/', (string) $input ) ) {
				return '';
			}
			return $value;
		}

		$chosen          = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		$shipping_method = $chosen[0] ?? '';
		$method_id       = strpos( $shipping_method, ':' ) !== false ? explode( ':', $shipping_method )[0] : $shipping_method;
		$is_cvs          = $method_id !== '' && PayuniShipping::needs_cvs( $method_id );
		$hide_billing    = self::hide_billing_enabled();

		// 擋自動帶入，避免會員舊地址灌進隱藏欄位。
		if ( $is_cvs && $hide_billing ) {
			return '';
		}

		if ( ! $is_cvs && 'N/A' === $value ) {
			return '';
		}

		return $value;
	}

	/** 有冷凍包裹就要用冷凍地圖，否則選到不收冷凍的店，建單才被拒。 */
	private static function map_goods_type( string $method_id, ?\WC_Order $order = null ): string {
		if ( str_contains( $method_id, '_frozen' ) ) {
			return '2';
		}
		if ( str_contains( $method_id, '_normal' ) ) {
			return '1';
		}
		$temps = null !== $order
			? array_keys( \Moksafowo\Modules\Shipping\Temp\ProductTemp::group_order_items( $order ) )
			: \Moksafowo\Modules\Shipping\Temp\ProductTemp::temps_in_cart();
		return in_array( \Moksafowo\Modules\Shipping\Temp\ProductTemp::FROZEN, array_map( 'intval', $temps ), true ) ? '2' : '1';
	}

	public static function strip_na_customer_prop( $value ) {
		return 'N/A' === $value ? '' : $value;
	}

	/** 幕前模式選超商時仍要藏地址欄：區塊結帳一律藏，傳統結帳看設定。 */
	public static function enqueue_billing_toggle(): void {
		$post = get_post();
		if ( ! WC()->cart || ! WC()->cart->needs_shipping() || ! CvsAddressFields::enabled() ) {
			return;
		}
		if ( $post instanceof \WP_Post && has_block( 'woocommerce/checkout', $post ) ) {
			$path = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/PayuniShipping/assets/js/block-checkout-store.js';
			\Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::enqueue();
			wp_enqueue_style( 'moksafowo-payuni-store-selector', MOKSAFOWO_PLUGIN_URL . 'src/Modules/PayuniShipping/assets/css/store-selector.css', array(), MOKSAFOWO_VERSION );
			wp_enqueue_script(
				'moksafowo-payuni-block-checkout-store',
				MOKSAFOWO_PLUGIN_URL . 'src/Modules/PayuniShipping/assets/js/block-checkout-store.js',
				array( \Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::SCRIPT ),
				file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOWO_VERSION,
				true
			);
			wp_localize_script(
				'moksafowo-payuni-block-checkout-store',
				'moksafowo_payuni_block',
				array(
					'cvs_method_prefix' => 'moksafowo_payuni_shipping_711',
					'pick_store'        => 'no', // wp_localize_script 會把 false 轉成空字串。
				)
			);
			return;
		}
		if ( ! self::hide_billing_enabled() ) {
			return;
		}
		$is_classic = is_checkout() || ( $post instanceof \WP_Post && ( has_shortcode( $post->post_content, 'woocommerce_checkout' ) || has_block( 'woocommerce/classic-shortcode', $post ) ) );
		if ( ! $is_classic ) {
			return;
		}
		$path = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/PayuniShipping/assets/js/cvs-billing-toggle.js';
		wp_enqueue_script(
			'moksafowo-payuni-cvs-billing-toggle',
			MOKSAFOWO_PLUGIN_URL . 'src/Modules/PayuniShipping/assets/js/cvs-billing-toggle.js',
			array( 'jquery', 'wc-checkout' ),
			file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOWO_VERSION,
			true
		);
	}

	public static function enqueue_scripts() {
		// is_checkout() 不認其他放了結帳短代碼或區塊的頁面。
		$post         = get_post();
		$has_checkout = false;
		if ( $post instanceof \WP_Post ) {
			$has_checkout = has_block( 'woocommerce/checkout', $post )
				|| has_block( 'woocommerce/classic-shortcode', $post )
				|| has_shortcode( $post->post_content, 'woocommerce_checkout' );
		}
		if ( ! is_checkout() && ! $has_checkout ) {
			return;
		}

		if ( ! WC()->cart || ! WC()->cart->needs_shipping() ) {
			return;
		}

		$selector_js = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/PayuniShipping/assets/js/store-selector.js';
		wp_enqueue_script( 'moksafowo-payuni-store-selector', ( MOKSAFOWO_PLUGIN_URL . 'src/Modules/PayuniShipping/' ) . 'assets/js/store-selector.js', array( 'jquery' ), file_exists( $selector_js ) ? (string) filemtime( $selector_js ) : MOKSAFOWO_VERSION, true );
		wp_enqueue_style( 'moksafowo-payuni-store-selector', ( MOKSAFOWO_PLUGIN_URL . 'src/Modules/PayuniShipping/' ) . 'assets/css/store-selector.css', array(), MOKSAFOWO_VERSION );

		if ( $post && has_block( 'woocommerce/checkout', $post ) ) {
			$path    = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/PayuniShipping/assets/js/block-checkout-store.js';
			$version = file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOWO_VERSION;
			\Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::enqueue();
			wp_enqueue_script(
				'moksafowo-payuni-block-checkout-store',
				( MOKSAFOWO_PLUGIN_URL . 'src/Modules/PayuniShipping/' ) . 'assets/js/block-checkout-store.js',
				array( \Moksafowo\Modules\Shared\Frontend\CvsStoreAssets::SCRIPT ),
				$version,
				true
			);
			wp_localize_script(
				'moksafowo-payuni-block-checkout-store',
				'moksafowo_payuni_block',
				array(
					'ajax_url'          => admin_url( 'admin-ajax.php' ),
					'search_nonce'      => wp_create_nonce( 'moksafowo_payuni_store_search' ),
					'cvs_method_prefix' => 'moksafowo_payuni_shipping_711',
					'hide_address'      => CvsAddressFields::enabled() ? 'yes' : 'no',
					'i18n'              => array(
						'select'         => __( 'Choose a store', 'moksa-for-woocommerce' ),
						'change'         => __( 'Change store', 'moksa-for-woocommerce' ),
						'none'           => __( 'No pickup store chosen yet', 'moksa-for-woocommerce' ),
						'openMap'        => __( 'Open the store map', 'moksa-for-woocommerce' ),
						'loading'        => __( 'Loading…', 'moksa-for-woocommerce' ),
						'error'          => __( 'Loading failed. Please try again later', 'moksa-for-woocommerce' ),
						'label'          => __( 'Store chosen', 'moksa-for-woocommerce' ),
						'store_id_label' => __( 'Store number:', 'moksa-for-woocommerce' ),
					),
				)
			);
		}

		// 傳統結帳換金流要重算運費（超商選項可能限貨到付款）。
		wp_add_inline_script(
			'moksafowo-payuni-store-selector',
			<<<'JS'
jQuery(function($){$('form.checkout').on('change','input[name="payment_method"]',function(){$(document.body).trigger('update_checkout');});});
JS
		);

		$stored_store_data = null;
		if ( WC()->session ) {
			$stored_store_data = WC()->session->get( 'moksafowo_payuni_selected_store_data', null );
		}

		wp_localize_script(
			'moksafowo-payuni-store-selector',
			'moksafowo_payuni_store_selector',
			array(
				'ajax_url'                    => admin_url( 'admin-ajax.php' ),
				'nonce'                       => wp_create_nonce( 'moksafowo_payuni_store_search' ),
				'return_url'                  => home_url( '/?payuni_store_return=1' ),
				'stored_store_data'           => $stored_store_data,
				'hide_billing_address_fields' => self::hide_billing_enabled(),
				'labels'                      => array(
					'select_store'      => __( 'Choose a store', 'moksa-for-woocommerce' ),
					'change_store'      => __( 'Change store', 'moksa-for-woocommerce' ),
					'no_store_selected' => __( 'No store chosen yet', 'moksa-for-woocommerce' ),
					'open_map'          => __( 'Choose a store', 'moksa-for-woocommerce' ),
					'loading'           => __( 'Redirecting…', 'moksa-for-woocommerce' ),
					'error'             => __( 'Loading failed. Please try again later', 'moksa-for-woocommerce' ),
					'store_id'          => __( 'Store number: ', 'moksa-for-woocommerce' ),
					'recipient_toggle'  => __( 'Different recipient?', 'moksa-for-woocommerce' ),
					'ship_to_different' => __( 'Ship to a different address?', 'moksa-for-woocommerce' ),
				),
			)
		);
	}

	public static function ajax_open_store_map() {
		check_ajax_referer( 'moksafowo_payuni_store_search', 'nonce' );

		$shipping_method = isset( $_POST['shipping_method'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_method'] ) ) : '';

		$method_id = strpos( $shipping_method, ':' ) !== false ? explode( ':', $shipping_method )[0] : $shipping_method;

		// 只替 session 已選的運送方式產生地圖請求。
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart || WC()->cart->is_empty() ) {
			wp_send_json_error( array( 'message' => __( 'The cart is empty or the session has expired.', 'moksa-for-woocommerce' ) ), 400 );
		}
		$chosen = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		if ( ! in_array( $shipping_method, $chosen, true ) ) {
			PayuniShipping::log( 'StoreMap signing-oracle blocked: requested ' . $shipping_method . ' but chosen=' . wp_json_encode( $chosen ) );
			wp_send_json_error( array( 'message' => __( 'The chosen shipping method does not match the cart.', 'moksa-for-woocommerce' ) ), 403 );
		}

		if ( empty( $method_id ) || strpos( $method_id, 'moksafowo_payuni_shipping_711' ) === false ) {
			wp_send_json_error( array( 'message' => __( 'Please choose a convenience store pickup method', 'moksa-for-woocommerce' ) ) );
		}

		// 一次性 token：callback 用它確認地圖是我們開出去的。
		$token = wp_generate_password( 24, false, false );
		set_transient(
			'moksafowo_payuni_store_' . $token,
			array(
				'pending' => true,
				'owner'   => \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::current(),
			),
			30 * MINUTE_IN_SECONDS
		);
		$callback_url = add_query_arg( 'moksafowo_token', $token, WC()->api_request_url( 'moksafowo_payuni_store_callback' ) );

		$encrypt_info = array(
			'MerID'        => Credentials::merchant_id(),
			'Timestamp'    => time(),
			'MerKeyNo'     => '1234567890',
			'GoodsType'    => self::map_goods_type( $method_id ),
			'LgsType'      => LgsType::get_lgs_type_by_shipping_method( $method_id ),
			'ShipType'     => '1', // 1=Seven
			'MapType'      => '2',
			'MapReturnURL' => esc_url_raw( $callback_url ),
			'Tag'          => '2',
			'MobileTag'    => wp_is_mobile() ? 'Y' : 'N',
		);

		PayuniShipping::log( 'PAYUNi Store Map Parameters: ' . wc_print_r( $encrypt_info, true ) );

		$encrypted_info = PayuniShipping::encrypt( $encrypt_info );
		$hash_info      = PayuniShipping::hash_info( $encrypted_info );

		$form_data = array(
			'MerID'       => Credentials::merchant_id(),
			'Version'     => '1.1',
			'EncryptInfo' => $encrypted_info,
			'HashInfo'    => $hash_info,
		);

		wp_send_json_success(
			array(
				'form_data' => $form_data,
				'api_url'   => PayuniShipping::$api_url . '/logistics/ship_map',
			)
		);
	}

	/**
	 * 後台改門市：沒有 session 可綁，以訂單運送方式授權；token 標 context=admin 讓 callback 回到訂單頁。
	 *
	 * @return array{api_url:string,form_data:array<string,string>}|\WP_Error
	 */
	public static function admin_map_payload( \WC_Order $order, string $method_id ) {
		if ( ! str_contains( $method_id, 'moksafowo_payuni_shipping_711' ) ) {
			return new \WP_Error( 'moksafowo_not_cvs', __( 'Please choose a convenience store pickup method', 'moksa-for-woocommerce' ) );
		}

		$token = wp_generate_password( 24, false, false );
		set_transient(
			'moksafowo_payuni_store_' . $token,
			array(
				'pending' => true,
				'context' => 'admin',
			),
			30 * MINUTE_IN_SECONDS
		);
		$callback_url = add_query_arg( 'moksafowo_token', $token, WC()->api_request_url( 'moksafowo_payuni_store_callback' ) );

		$encrypt_info = array(
			'MerID'        => Credentials::merchant_id(),
			'Timestamp'    => time(),
			'MerKeyNo'     => '1234567890',
			'GoodsType'    => self::map_goods_type( $method_id, $order ),
			'LgsType'      => LgsType::get_lgs_type_by_shipping_method( $method_id ),
			'ShipType'     => '1',
			'MapType'      => '2',
			'MapReturnURL' => esc_url_raw( $callback_url ),
			'Tag'          => '2',
			'MobileTag'    => 'N',
		);

		$encrypted_info = PayuniShipping::encrypt( $encrypt_info );

		return array(
			'api_url'   => PayuniShipping::$api_url . '/logistics/ship_map',
			'form_data' => array(
				'MerID'       => Credentials::merchant_id(),
				'Version'     => '1.1',
				'EncryptInfo' => $encrypted_info,
				'HashInfo'    => PayuniShipping::hash_info( $encrypted_info ),
			),
		);
	}

	public static function handle_store_map_return() {
		// PAYUNi 跨站 POST 無法帶 nonce，解密前先驗 HashInfo。
		$posted = wc_clean( Input::all_post() );
		// 驗章前只記欄位名稱。
		PayuniShipping::log( 'PAYUNi store map return, fields: ' . implode( ',', array_map( 'sanitize_key', array_keys( (array) $posted ) ) ) );

		$store_data = array();

		$encrypt_info = $posted['EncryptInfo'] ?? '';
		$posted_hash  = $posted['HashInfo'] ?? '';

		if ( '' === $encrypt_info || '' === $posted_hash
			|| ! hash_equals( PayuniShipping::hash_info( (string) $encrypt_info ), strtoupper( (string) $posted_hash ) ) ) {
			PayuniShipping::log( 'PAYUNi store callback HashInfo mismatch — rejected.' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		if ( isset( $posted['Status'] ) && 'SUCCESS' === $posted['Status'] ) {
			$decrypted_info = PayuniShipping::decrypt( $encrypt_info );

			if ( isset( $decrypted_info['MapJson'] ) ) {
				$map_data = json_decode( $decrypted_info['MapJson'], true );
				$map_data = is_array( $map_data )
					? map_deep( $map_data, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v )
					: array();

				$store_data = array(
					'id'      => $map_data['StoreID'] ?? '',
					'name'    => $map_data['StoreName'] ?? '',
					'address' => $map_data['Address'] ?? '',
				);
			}
		}

		if ( empty( $store_data['id'] ) ) {
			PayuniShipping::log( 'PAYUNi Store Map Return: Missing store data' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// 跨站 POST 可能在新 session 執行，以 token 為準。
		$incoming_token = sanitize_key( Input::get( 'moksafowo_token' ) );
		$state          = strlen( $incoming_token ) >= 16 ? get_transient( 'moksafowo_payuni_store_' . $incoming_token ) : false;

		// 後台改門市：不碰 session 和訂單，回傳給訂單頁讓商家確認後再存。
		if ( is_array( $state ) && 'admin' === ( $state['context'] ?? '' ) ) {
			delete_transient( 'moksafowo_payuni_store_' . $incoming_token );
			CvsStoreEditor::render_return( $store_data );
		}

		// 門市先存在 token，回到結帳頁確認是同一瀏覽器才寫進 session。
		if ( ! is_array( $state ) ) {
			PayuniShipping::log( 'Store callback missing/invalid moksafowo_token — rejected' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}
		$store_data['owner'] = (string) ( $state['owner'] ?? '' );
		set_transient( 'moksafowo_payuni_store_' . $incoming_token, $store_data, 30 * MINUTE_IN_SECONDS );

		$forms_html = '<form method="get" id="moksafowo-payuni-store-redirect" action="' . esc_url( wc_get_checkout_url() ) . '">'
			. '<input type="hidden" name="moksafowo_store" value="' . esc_attr( $incoming_token ) . '">'
			. '</form>';

		Interstitial::render(
			__( 'Returning to checkout…', 'moksa-for-woocommerce' ),
			__( 'Store selected', 'moksa-for-woocommerce' ),
			[
				/* translators: %s: store name */
				sprintf( __( 'Store chosen: %s', 'moksa-for-woocommerce' ), '<strong>' . esc_html( $store_data['name'] ) . '</strong>' ),
				/* translators: %s: store address */
				sprintf( __( 'Store address: %s', 'moksa-for-woocommerce' ), esc_html( $store_data['address'] ) ),
				__( 'Returning to checkout…', 'moksa-for-woocommerce' ),
			],
			$forms_html,
			'setTimeout(function(){document.getElementById("moksafowo-payuni-store-redirect").submit();},1500);'
		);
		exit;
	}

	public static function session_store_id(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		$store = WC()->session->get( 'moksafowo_payuni_selected_store_data' );
		return is_array( $store ) ? (string) ( $store['id'] ?? '' ) : '';
	}

	public static function ajax_get_store_data() {
		check_ajax_referer( 'moksafowo_payuni_store_search', 'nonce' );
		$cid = WC()->session ? WC()->session->get_customer_id() : '(no session)';
		PayuniShipping::log( 'ajax_get_store_data called; customer_id=' . $cid );

		$store_data = WC()->session ? WC()->session->get( 'moksafowo_payuni_selected_store_data', null ) : null;
		PayuniShipping::log( 'ajax_get_store_data result: ' . wc_print_r( $store_data, true ) );

		if ( $store_data ) {
			wp_send_json_success( $store_data );
		} else {
			wp_send_json_error( array( 'message' => __( 'No store has been chosen yet.', 'moksa-for-woocommerce' ) ) );
		}
	}

	/** 不刪 transient：區塊結帳 JS 還會經 ajax_resolve_store_token 讀一次，由那邊刪。 */
	public static function consume_token_early() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}
		$token = sanitize_key( Input::get( 'moksafowo_store' ) );
		if ( strlen( $token ) < 16 ) {
			return;
		}

		$store_data = get_transient( 'moksafowo_payuni_store_' . $token );
		if ( ! is_array( $store_data ) || empty( $store_data['id'] ) ) {
			return; // 已過期或還沒選店。
		}
		// 只兌換給開地圖的那個瀏覽器。
		if ( ! \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::matches( $store_data['owner'] ?? '' ) ) {
			return;
		}
		unset( $store_data['owner'] );

		if ( function_exists( 'WC' ) ) {
			WC()->initialize_session();
			if ( WC()->session ) {
				WC()->session->set( 'moksafowo_payuni_selected_store_data', $store_data );
			}
		}
	}

	public static function ajax_resolve_store_token() {
		check_ajax_referer( 'moksafowo_payuni_store_search', 'nonce' );
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		if ( strlen( $token ) < 16 ) {
			wp_send_json_error( array( 'message' => __( 'This store selection link is no longer valid.', 'moksa-for-woocommerce' ) ), 400 );
		}
		$store_data = get_transient( 'moksafowo_payuni_store_' . $token );
		PayuniShipping::log( 'ajax_resolve_store_token; token=' . substr( $token, 0, 8 ) . '…; data=' . wc_print_r( $store_data, true ) );

		if ( ! is_array( $store_data ) || ! isset( $store_data['id'] ) || empty( $store_data['id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'The store selection has expired. Please choose the store again.', 'moksa-for-woocommerce' ) ), 404 );
		}
		if ( ! \Moksafowo\Modules\Shared\Frontend\StoreSessionOwner::matches( $store_data['owner'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => __( 'The store selection has expired. Please choose the store again.', 'moksa-for-woocommerce' ) ), 404 );
		}
		unset( $store_data['owner'] );

		// 寫進 session 供建單用，token 用完即刪。
		if ( WC()->session ) {
			WC()->session->set( 'moksafowo_payuni_selected_store_data', $store_data );
		}
		delete_transient( 'moksafowo_payuni_store_' . $token );

		wp_send_json_success( $store_data );
	}

	public static function ajax_clear_store_data() {
		check_ajax_referer( 'moksafowo_payuni_store_search', 'nonce' );

		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'moksafowo_payuni_selected_store_data', null );
		}

		wp_send_json_success( array( 'message' => __( 'The store selection was cleared.', 'moksa-for-woocommerce' ) ) );
	}

	public static function save_store_selection( $order, $data ) {
		// WC 在此 hook 之前已驗過結帳 nonce。
		PayuniShipping::log( 'save_store_selection called with HPOS-compatible hook' );

		$shipping_methods   = $order->get_shipping_methods();
		$shipping_method_id = '';

		foreach ( $shipping_methods as $shipping_method ) {
			$shipping_method_id = $shipping_method->get_method_id();
			break;
		}

		PayuniShipping::log( 'Shipping method ID: ' . $shipping_method_id );
		if ( strpos( $shipping_method_id, 'moksafowo_payuni_shipping_711' ) === false ) {
			PayuniShipping::log( 'Not a CVS shipping method, skipping store data save' );
			return;
		}

		if ( ! empty( $shipping_method_id ) ) {
			$lgs_type = LgsType::get_lgs_type_by_shipping_method( $shipping_method_id );
			if ( ! empty( $lgs_type ) ) {
				$order->update_meta_data( OrderMeta::LgsType, $lgs_type );
				PayuniShipping::log( 'Saved LgsType: ' . $lgs_type );
			}

			$ship_type = ShipType::get_ship_type( $shipping_method_id );
			if ( ! empty( $ship_type ) ) {
				$order->update_meta_data( OrderMeta::ShipType, $ship_type );
				PayuniShipping::log( 'Saved ShipType: ' . $ship_type );
			}

			$goods_type = GoodsType::NORMAL;
			if ( strpos( $shipping_method_id, '_frozen' ) !== false ) {
				$goods_type = GoodsType::FROZEN;
			} elseif ( strpos( $shipping_method_id, '_refrigerated' ) !== false ) {
				$goods_type = GoodsType::REFRIGERATED;
			}
			$order->update_meta_data( OrderMeta::GoodsType, $goods_type );
			PayuniShipping::log( 'Saved GoodsType: ' . $goods_type . ' (' . GoodsType::get_name( $goods_type ) . ')' );

			if ( isset( $data['shipping_phone'] ) ) {
				if ( version_compare( Constants::get_constant( 'WC_VERSION' ), '5.6.0', '<' ) ) {
					$order->update_meta_data( '_shipping_phone', $data['shipping_phone'] );
				}
			}

			if ( $order->get_payment_method() === 'cod' ) {
				$order->update_meta_data( OrderMeta::ServiceType, ServiceType::COD );
				$order->update_meta_data( OrderMeta::TradeAmt, ShippingRequest::get_trade_amt( $order ) );
			} else {
				$order->update_meta_data( OrderMeta::ServiceType, ServiceType::NOT_COD );
				$order->update_meta_data( OrderMeta::TradeAmt, ShippingRequest::get_trade_amt( $order ) );
			}
		}

		// 門市只採用 session 裡驗過簽章的那筆，不信表單欄位。
		$selected_store_id   = '';
		$selected_store_data = '';

		if ( WC()->session ) {
			try {
				$stored_data = WC()->session->get( 'moksafowo_payuni_selected_store_data', null );
				if ( $stored_data && is_array( $stored_data ) ) {
					$selected_store_id   = $stored_data['id'] ?? '';
					$selected_store_data = wp_json_encode( $stored_data );

					PayuniShipping::log( 'Retrieved from session - Store ID: ' . $selected_store_id );
				}
			} catch ( \Exception $e ) {
				PayuniShipping::log( 'Error accessing session: ' . $e->getMessage() );
			}
		}

		if ( empty( $selected_store_id ) || empty( $selected_store_data ) ) {
			PayuniShipping::log( 'No store selection data found in POST or session' );
			return;
		}

		$store_data = json_decode( $selected_store_data, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			PayuniShipping::log( 'JSON decode error: ' . json_last_error_msg() );
			return;
		}

		if ( ! is_array( $store_data ) || empty( $store_data['id'] ) ) {
			PayuniShipping::log( 'Invalid store data format or missing store ID' );
			return;
		}

		// json_decode 後逐欄消毒。
		$store_data = map_deep( $store_data, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );

		PayuniShipping::log( sprintf( 'Saving store data - Store ID: %s, Name: %s', $store_data['id'], $store_data['name'] ) );

		$unified_store_data = array(
			'id'      => $store_data['id'],
			'name'    => $store_data['name'],
			'address' => $store_data['address'],
		);

		$order->update_meta_data( OrderMeta::STORE_DATA_JSON, wp_json_encode( $unified_store_data ) );
		$order->update_meta_data( OrderMeta::StoreId, $store_data['id'] );
		$order->update_meta_data( OrderMeta::StoreName, $store_data['name'] );
		$order->update_meta_data( OrderMeta::StoreAddr, $store_data['address'] );
		// 各物流商共用的門市 meta。
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ID, (string) $store_data['id'] );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_NAME, (string) $store_data['name'] );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ADDRESS, (string) $store_data['address'] );
		$order->update_meta_data( Keys::SHIPPING_CVS_STORE_PROVIDER, 'payuni' );

		PayuniShipping::log( 'Store data saved in JSON format: ' . wc_print_r( $unified_store_data, true ) );

		if ( WC()->session ) {
			WC()->session->set( 'moksafowo_payuni_selected_store_data', null );
		}

		do_action( 'moksafowo_payuni_shipping_save_cvs_order_meta', $order, $data );
	}

	public static function add_store_data_fragment( $fragments ) {
		$stored_store_data = null;
		if ( WC()->session ) {
			$stored_store_data = WC()->session->get( 'moksafowo_payuni_selected_store_data', null );
		}

		if ( $stored_store_data ) {
			$fragments['moksafowo_payuni_stored_data'] = $stored_store_data;
			PayuniShipping::log( 'PAYUNi Store Selector: Adding store data to fragments: ' . wc_print_r( $stored_store_data, true ) );
		}

		return $fragments;
	}

	public static function get_order_store_data( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return null;
		}

		$json_data = $order->get_meta( OrderMeta::STORE_DATA_JSON );
		if ( ! empty( $json_data ) ) {
			$store_data = json_decode( $json_data, true );
			if ( is_array( $store_data ) && ! empty( $store_data['id'] ) ) {
				return array(
					'store_id'        => $store_data['id'],
					'store_name'      => $store_data['name'],
					'store_address'   => $store_data['address'],
					'store_telephone' => $store_data['telephone'] ?? '',
					'store_outside'   => $store_data['outside'] ?? '0',
					'store_ship'      => $store_data['ship'] ?? '',
					'version'         => $store_data['version'] ?? '2.0',
				);
			}
		}

		$legacy_data = self::read_legacy_store_data( $order );

		if ( $legacy_data ) {
			$migrated_data = self::migrate_legacy_store_data( $order, $legacy_data );

			if ( $migrated_data ) {
				PayuniShipping::log( 'Auto-migrated store data to v2.0 format for order #' . $order_id );
				return $migrated_data;
			}
		}

		return null;
	}

	private static function read_legacy_store_data( $order ) {
		$old_store_id = $order->get_meta( OrderMeta::StoreId );
		if ( ! empty( $old_store_id ) ) {
			return array(
				'id'      => $old_store_id,
				'name'    => $order->get_meta( OrderMeta::StoreName ),
				'address' => $order->get_meta( OrderMeta::StoreAddr ),
			);
		}

		return null;
	}

	private static function migrate_legacy_store_data( $order, $legacy_data ) {
		if ( empty( $legacy_data['id'] ) ) {
			return null;
		}

		$unified_data = array(
			'id'      => $legacy_data['id'],
			'name'    => $legacy_data['name'] ?? '',
			'address' => $legacy_data['address'] ?? '',
		);

		$order->update_meta_data( OrderMeta::STORE_DATA_JSON, wp_json_encode( $unified_data ) );
		$order->save();

		return array(
			'store_id'      => $unified_data['id'],
			'store_name'    => $unified_data['name'],
			'store_address' => $unified_data['address'],
		);
	}

	public static function update_session_shipping_method( $posted_data ) {
		parse_str( (string) $posted_data, $data );

		if ( ! isset( $data['shipping_method'] ) || ! is_array( $data['shipping_method'] ) || ! WC()->session ) {
			return;
		}

		$clean = array();
		foreach ( $data['shipping_method'] as $package_idx => $method ) {
			$method = (string) $method;
			if ( '' === $method || ! preg_match( '/^[A-Za-z0-9_:\\-]+$/', $method ) ) {
				continue;
			}
			$clean[ (int) $package_idx ] = sanitize_text_field( wp_unslash( $method ) );
		}

		WC()->session->set( 'chosen_shipping_methods', $clean );
	}

	public static function display_store_selector_after_shipping() {
		$chosen_methods = WC()->session->get( 'chosen_shipping_methods' );
		PayuniShipping::log( 'display_store_selector_after_shipping fired; chosen=' . wc_print_r( $chosen_methods, true ) );

		if ( empty( $chosen_methods ) ) {
			PayuniShipping::log( 'display_store_selector: bail — chosen_methods empty' );
			return;
		}

		$shipping_method = $chosen_methods[0];
		$method_id       = strpos( $shipping_method, ':' ) !== false ? explode( ':', $shipping_method )[0] : $shipping_method;

		if ( ! PayuniShipping::needs_cvs( $method_id ) ) {
			PayuniShipping::log( 'display_store_selector: bail — needs_cvs(' . $method_id . ') false' );
			return;
		}
		PayuniShipping::log( 'display_store_selector: rendering for method=' . $method_id );

		$stored_store_data = WC()->session->get( 'moksafowo_payuni_selected_store_data', array() );

		?>
		<tr class="moksafowo-payuni-store-selector-row moksafowo-payuni-layout-<?php echo esc_attr( PayuniShipping::$cvs_selector_layout ); ?>">
			<?php if ( PayuniShipping::$cvs_selector_layout === 'two_column' ) : ?>
				<th class="moksafowo-payuni-store-selector-label">
					<?php esc_html_e( 'Convenience store', 'moksa-for-woocommerce' ); ?>
				</th>
				<td class="moksafowo-payuni-store-selector-content">
					<div class="moksafowo-payuni-store-selector">
						<?php self::render_store_selector_content( $stored_store_data ); ?>
					</div>
				</td>
			<?php else : ?>
				<td colspan="2">
					<div class="moksafowo-payuni-select-store-heading"><?php esc_html_e( 'Convenience store', 'moksa-for-woocommerce' ); ?></div>
					<div class="moksafowo-payuni-store-selector">
						<?php self::render_store_selector_content( $stored_store_data ); ?>
					</div>
				</td>
			<?php endif; ?>
		</tr>
		<?php
	}

	private static function render_store_selector_content( $stored_store_data ) {
		if ( empty( $stored_store_data ) ) {
			$stored_store_data = WC()->session->get( 'moksafowo_payuni_selected_store_data', array() );
		}

		PayuniShipping::log( 'render_store_selector_content - stored_store_data: ' . wc_print_r( $stored_store_data, true ) );

		if ( ! empty( $stored_store_data ) && is_array( $stored_store_data ) ) :
			?>
			<div class="moksafowo-payuni-selected-store">
				<div class="store-info">
					<div class="store-name"><?php echo esc_html( $stored_store_data['name'] ?? '' ); ?></div>
					<div class="store-address"><?php echo esc_html( $stored_store_data['address'] ?? '' ); ?></div>
					<div class="store-meta">
						<?php /* translators: %s: convenience store ID */ ?>
						<span class="store-id"><?php echo esc_html( sprintf( __( 'Store number: %s', 'moksa-for-woocommerce' ), $stored_store_data['id'] ?? '' ) ); ?></span>
						<?php if ( isset( $stored_store_data['outside'] ) && ( $stored_store_data['outside'] === '1' || $stored_store_data['outside'] === 1 ) ) : ?>
							<span class="store-outside">⚠ <?php esc_html_e( 'Outlying islands', 'moksa-for-woocommerce' ); ?></span>
						<?php endif; ?>
					</div>
				</div>
				<button type="button" class="moksafowo-payuni-store-map-btn button"><?php esc_html_e( 'Change store', 'moksa-for-woocommerce' ); ?></button>
			</div>
		<?php else : ?>
			<div class="moksafowo-payuni-no-store">
				<p style="margin-bottom: 10px; color: #856404;"><?php esc_html_e( 'No pickup store chosen yet', 'moksa-for-woocommerce' ); ?></p>
				<button type="button" class="moksafowo-payuni-store-map-btn button"><?php esc_html_e( 'Choose a store', 'moksa-for-woocommerce' ); ?></button>
			</div>
			<?php
		endif;
	}


	/** 區塊結帳地址欄只是 CSS 藏起來、驗證照跑；只放寬 Store API，結帳頁 locale 載入後就固定不能放寬。 */
	public static function relax_tw_locale_for_cvs( $locale ) {
		if ( ! is_array( $locale ) || ! WC()->session || ! self::is_block_checkout_context() || ! CvsAddressFields::enabled() ) {
			return $locale;
		}
		$chosen = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		if ( empty( $chosen ) ) {
			return $locale;
		}
		foreach ( $chosen as $method ) {
			$method    = (string) $method;
			$method_id = strpos( $method, ':' ) !== false ? explode( ':', $method )[0] : $method;
			if ( '' === $method_id || ! PayuniShipping::needs_cvs( $method_id ) ) {
				return $locale;
			}
		}
		foreach ( array( 'state', 'city', 'postcode', 'address_1' ) as $key ) {
			$locale['TW'][ $key ]['required'] = false;
		}
		return $locale;
	}

	/** 傳統結帳由 modify_billing_fields_for_cvs 處理。 */
	private static function is_block_checkout_context(): bool {
		return \Moksafowo\Http\StoreApi::is_request();
	}

	public static function modify_billing_fields_for_cvs( $fields ) {
		if ( ! self::hide_billing_enabled() ) {
			return $fields;
		}

		$chosen_methods = WC()->session->get( 'chosen_shipping_methods' );
		if ( empty( $chosen_methods ) ) {
			return $fields;
		}

		$shipping_method = $chosen_methods[0];
		$method_id       = strpos( $shipping_method, ':' ) !== false ? explode( ':', $shipping_method )[0] : $shipping_method;

		if ( ! PayuniShipping::needs_cvs( $method_id ) ) {
			return $fields;
		}

		// 不含 billing_country：國家清空會對不到運送區域，運送方式消失、頁面來回翻轉。
		$address_fields = array(
			'billing_postcode',
			'billing_state',
			'billing_city',
			'billing_address_1',
			'billing_address_2',
			'billing_company',
		);

		foreach ( $address_fields as $field ) {
			if ( isset( $fields['billing'][ $field ] ) ) {
				// 標記原本必填，切回宅配時加回。
				if ( ! empty( $fields['billing'][ $field ]['required'] ) ) {
					$fields['billing'][ $field ]['class']   = (array) ( $fields['billing'][ $field ]['class'] ?? array() );
					$fields['billing'][ $field ]['class'][] = 'moksafowo-payuni-required-for-home';
				}
				$fields['billing'][ $field ]['required'] = false;
				// 不用 'N/A' 佔位：切回宅配時舊值會跑出來。
				if ( ! isset( $fields['billing'][ $field ]['default'] ) ) {
					$fields['billing'][ $field ]['default'] = '';
				} elseif ( 'N/A' === $fields['billing'][ $field ]['default'] ) {
					$fields['billing'][ $field ]['default'] = '';
				}
			}
		}

		PayuniShipping::log( 'Modified billing fields for CVS shipping - removed required validation' );

		return $fields;
	}

	public static function set_default_billing_address_for_cvs( $data ) {
		if ( ! self::hide_billing_enabled() ) {
			return $data;
		}

		if ( empty( $data['shipping_method'] ) ) {
			return $data;
		}

		$shipping_method = is_array( $data['shipping_method'] ) ? $data['shipping_method'][0] : $data['shipping_method'];
		$method_id       = strpos( $shipping_method, ':' ) !== false ? explode( ':', $shipping_method )[0] : $shipping_method;

		if ( ! PayuniShipping::needs_cvs( $method_id ) ) {
			return $data;
		}

		// 超商取貨不留住址（含自動帶入的舊地址）。
		$fields_to_clear = array(
			'billing_address_1',
			'billing_address_2',
			'billing_city',
			'billing_state',
			'billing_postcode',
			'billing_company',
			// 保留收件人姓名、電話（取件要用）。
			'shipping_address_1',
			'shipping_address_2',
			'shipping_city',
			'shipping_state',
			'shipping_postcode',
			'shipping_company',
		);
		foreach ( $fields_to_clear as $field ) {
			$data[ $field ] = '';
		}

		if ( empty( $data['billing_country'] ) || $data['billing_country'] === 'N/A' ) {
			$data['billing_country'] = WC()->countries->get_base_country();
		}

		PayuniShipping::log( 'Set default billing address for CVS shipping' );

		return $data;
	}
}
