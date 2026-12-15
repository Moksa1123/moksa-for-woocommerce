<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayShipping;

use Moksafowo\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	public function slug(): string {
		return 'ecpay_shipping';
	}

	public function label(): string {
		return __( 'ECPay shipping — 7-ELEVEN, FamilyMart, Hi-Life and OK Mart pickup, plus T-Cat and Chunghwa Post home delivery', 'moksa-for-woocommerce' );
	}

	public function category(): string {
		return 'shipping';
	}

	public function name(): string {
		return __( 'ECPay shipping', 'moksa-for-woocommerce' );
	}

	public function tagline(): string {
		return __( '7-ELEVEN, FamilyMart, Hi-Life and OK Mart pickup, plus T-Cat and post office delivery', 'moksa-for-woocommerce' );
	}

	public function methods(): array {
		return [
			__( '7-ELEVEN pickup', 'moksa-for-woocommerce' ),
			__( 'FamilyMart pickup', 'moksa-for-woocommerce' ),
			__( 'Hi-Life pickup', 'moksa-for-woocommerce' ),
			__( 'OK Mart pickup', 'moksa-for-woocommerce' ),
			__( 'T-Cat home delivery', 'moksa-for-woocommerce' ),
			__( 'Chunghwa Post', 'moksa-for-woocommerce' ),
		];
	}

	public function settings_section(): string {
		return 'ecpay-shipping';
	}

	public function boot(): void {
		add_filter( 'woocommerce_shipping_methods', [ __CLASS__, 'register_methods' ] );
		add_filter( 'woocommerce_available_payment_gateways', [ __CLASS__, 'hide_cod_for_post' ] );

		add_action( 'woocommerce_api_moksafowo_ecpay_shipping_status', [ Webhook\IpnHandler::class, 'handle' ] );
		add_action( 'moksafowo_ecpay_shipping_status_received', [ Webhook\StatusMapper::class, 'handle_legacy_action' ], 20, 3 );
		add_action( 'moksafowo_shipping_status_received_ecpay_4444', [ Webhook\StatusMapper::class, 'note_create_failed' ], 10, 2 );
		add_filter( 'moksafowo_shipping_reconcilers', [ Webhook\Reconciler::class, 'add_reconciler' ] );
		add_filter( 'moksafowo_shipping_reconcile_meta_keys', [ Webhook\Reconciler::class, 'add_meta_keys' ] );
		\Moksafowo\Support\RequestScope::front( [ Frontend\StoreSelector::class, 'init' ] );
		if ( ! \Moksafowo\Support\RequestScope::is_admin_page() ) {
			add_action( 'woocommerce_order_details_before_order_table', [ Frontend\CustomerOrderView::class, 'render' ], 5, 1 );
			// 物流卡片只在我的帳號與感謝頁出現；先判斷頁面，其他頁不載入類別。
			add_action(
				'wp_enqueue_scripts',
				static function (): void {
					if ( function_exists( 'is_account_page' ) && ( is_account_page() || is_order_received_page() ) ) {
						Frontend\CustomerOrderView::enqueue_copy_script();
					}
				},
				20
			);
		}
		// 後台（訂單列表「運送至」、訂單編輯的運送項目、訂單預覽 AJAX）把綠界物流名稱換成完整的物流商名稱。
		// 只在後台生效（CustomerOrderView::should_relabel），所以前台不登記；不整列覆寫「運送」：會吃掉運費金額，也會影響非綠界訂單。
		if ( is_admin() ) {
			add_filter( 'woocommerce_order_item_name', [ Frontend\CustomerOrderView::class, 'filter_item_name' ], 10, 2 );
			add_filter( 'woocommerce_order_shipping_method', [ Frontend\CustomerOrderView::class, 'filter_shipping_method_string' ], 10, 2 );
		}
		add_filter( 'woocommerce_order_get_formatted_shipping_address', [ Admin\OrderMetaBox::class, 'inject_cvs_shipping_address' ], 10, 3 );
		add_filter( 'woocommerce_get_order_address', [ Admin\OrderMetaBox::class, 'inject_cvs_address_fields' ], 10, 3 );
		if ( is_admin() ) {
			\Moksafowo\Support\RequestScope::order_screen( [ Admin\OrderMetaBox::class, 'init' ] );
			\Moksafowo\Support\RequestScope::order_screen( [ Operations\PrintProxy::class, 'init' ] );
		}
		add_filter( 'moksafowo_shipping_batch_print_providers', [ __CLASS__, 'register_batch_print' ] );
		// 字串和 Shipping\Admin\CvsStoreEditor::PROVIDERS_FILTER 相同（tests/Unit/HookNameLiteralTest.php 會比對）；讀常數會載入整個類別。
		add_filter( 'moksafowo_cvs_store_editor_providers', [ __CLASS__, 'register_cvs_store_editor' ] );
		add_filter( 'moksafowo_shipping_tracking_entries', [ Emails\EmailTrackingProvider::class, 'maybe_provide' ], 10, 3 );
	}

	public static function register_cvs_store_editor( array $providers ): array {
		$methods = [];
		foreach ( self::method_map() as $id => $class ) {
			if ( is_subclass_of( $class, \Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod::class ) ) {
				$methods[ $id ] = $id;
			}
		}
		if ( empty( $methods ) ) {
			return $providers;
		}
		$providers['ecpay'] = [
			'label'            => __( 'ECPay convenience store pickup', 'moksa-for-woocommerce' ),
			'methods'          => $methods,
			'meta'             => [
				'id'      => \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ID,
				'name'    => \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_NAME,
				'address' => \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ADDRESS,
			],
			'open_map'         => [ Frontend\StoreSelector::class, 'admin_map_payload' ],
			'session_store_id' => [ Frontend\StoreSelector::class, 'session_store_id' ],
		];
		return $providers;
	}

	public static function register_batch_print( array $providers ): array {
		$titles = [
			'moksafowo_ecpay_shipping_cvs_711'            => __( 'ECPay 7-ELEVEN pickup', 'moksa-for-woocommerce' ),
			'moksafowo_ecpay_shipping_cvs_711_b2c_freeze' => __( 'ECPay 7-ELEVEN B2C frozen', 'moksa-for-woocommerce' ),
			'moksafowo_ecpay_shipping_cvs_family'         => __( 'ECPay FamilyMart pickup', 'moksa-for-woocommerce' ),
			'moksafowo_ecpay_shipping_cvs_hilife'         => __( 'ECPay Hi-Life pickup', 'moksa-for-woocommerce' ),
			'moksafowo_ecpay_shipping_cvs_okmart'         => __( 'ECPay OK Mart pickup', 'moksa-for-woocommerce' ),
			'moksafowo_ecpay_shipping_home_tcat'          => __( 'ECPay T-Cat home delivery', 'moksa-for-woocommerce' ),
			'moksafowo_ecpay_shipping_home_post'          => __( 'ECPay Chunghwa Post', 'moksa-for-woocommerce' ),
		];
		$cvs    = [];
		$home   = [];
		foreach ( self::method_map() as $id => $class ) {
			$title = $titles[ $id ] ?? $id;
			if ( str_contains( $id, '_cvs_' ) ) {
				$cvs[ $id ] = $title;
			} elseif ( str_contains( $id, '_home_' ) ) {
				$home[ $id ] = $title;
			}
		}
		$counter   = static fn( \WC_Order $o ): int => count( Operations\CreateOrder::get_records( $o ) );
		$lister    = static function ( \WC_Order $o ): array {
			$out = [];
			foreach ( Operations\CreateOrder::get_records( $o ) as $r ) {
				$out[] = [
					'id'         => (string) ( $r['id'] ?? '' ),
					'tracking'   => trim( (string) ( $r['cvs_payment_no'] ?? '' ) . ' ' . (string) ( $r['cvs_validation_no'] ?? '' ) ),
					'created_at' => (string) ( $r['created_at'] ?? '' ),
					'temp'       => (string) ( $r['temp'] ?? '' ),
					'note'       => (string) ( $r['rtn_msg'] ?? '' ),
				];
			}
			return $out;
		};
		$deleter   = static fn( \WC_Order $o, string $id ): bool => Operations\CreateOrder::delete_record( $o, $id );
		$row_modes = static function ( \WC_Order $o ): array {
			$records = Operations\CreateOrder::get_records( $o );
			if ( empty( $records ) ) {
				return [ '1', '2' ];
			}
			$latest  = end( $records );
			$subtype = (string) ( $latest['subtype'] ?? '' );
			return in_array( $subtype, Operations\PrintProxy::A6_SUBTYPES, true ) ? [ '1', '2' ] : [ '1' ];
		};
		$temps     = static function ( \WC_Order $o ): array {
			$out = [];
			foreach ( Operations\CreateOrder::get_records( $o ) as $r ) {
				$t = (int) ( $r['temp'] ?? 0 );
				if ( 0 === $t ) {
					$t = 'UNIMARTFREEZE' === ( $r['subtype'] ?? '' ) ? 3 : 1;
				}
				$out[ $t ] = true;
			}
			return array_keys( $out );
		};
		if ( ! empty( $cvs ) ) {
			$providers['ecpay-cvs'] = [
				'label'           => __( 'ECPay convenience store labels', 'moksa-for-woocommerce' ),
				'category'        => 'cvs',
				'method_ids'      => $cvs,
				'handler'         => [ Operations\BatchPrint::class, 'render' ],
				'record_counter'  => $counter,
				'record_temps'    => $temps,
				'record_lister'   => $lister,
				'record_deleter'  => $deleter,
				'paper_modes'     => [ '1', '2' ],
				'row_paper_modes' => $row_modes,
			];
		}
		if ( ! empty( $home ) ) {
			$providers['ecpay-home'] = [
				'label'           => __( 'ECPay home delivery labels', 'moksa-for-woocommerce' ),
				'category'        => 'home',
				'method_ids'      => $home,
				'handler'         => [ Operations\BatchPrint::class, 'render' ],
				'record_counter'  => $counter,
				'record_temps'    => $temps,
				'record_lister'   => $lister,
				'record_deleter'  => $deleter,
				'paper_modes'     => [ '1', '2' ], // POST 支援 A6；TCAT 只 A4（row_paper_modes 細控）
				'row_paper_modes' => $row_modes,
			];
		}
		return $providers;
	}

	public static function method_map(): array {
		// 綠界已不提供嘉里大榮（ECAN），不註冊。
		return [
			'moksafowo_ecpay_shipping_cvs_711'            => Methods\Cvs711::class,
			'moksafowo_ecpay_shipping_cvs_711_b2c_freeze' => Methods\Cvs711B2CFreeze::class,
			'moksafowo_ecpay_shipping_cvs_family'         => Methods\CvsFamily::class,
			'moksafowo_ecpay_shipping_cvs_hilife'         => Methods\CvsHilife::class,
			'moksafowo_ecpay_shipping_cvs_okmart'         => Methods\CvsOkmart::class,
			'moksafowo_ecpay_shipping_home_tcat'          => Methods\HomeTcat::class,
			'moksafowo_ecpay_shipping_home_post'          => Methods\HomePost::class,
		];
	}

	public static function register_methods( array $methods ): array {
		foreach ( self::method_map() as $id => $class ) {
			$methods[ $id ] = $class;
		}
		return $methods;
	}

	/** 中華郵政不能代收，選綠界郵局時拿掉 cod；可用 moksafowo_ecpay_post_hide_cod 關掉。 */
	public static function hide_cod_for_post( $gateways ) {
		if ( ! is_array( $gateways ) || ! isset( $gateways['cod'] ) || ( is_admin() && ! wp_doing_ajax() ) || ! WC()->session ) {
			return $gateways;
		}
		if ( function_exists( 'is_add_payment_method_page' ) && is_add_payment_method_page() ) {
			return $gateways;
		}
		// 訂單付款頁看訂單本身的運送方式，工作階段裡可能是舊的選擇。
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order  = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			$method = '';
			if ( $order instanceof \WC_Order ) {
				foreach ( $order->get_shipping_methods() as $item ) {
					$method = (string) $item->get_method_id();
					break;
				}
			}
		} else {
			$chosen = (array) WC()->session->get( 'chosen_shipping_methods', [] );
			$method = (string) ( $chosen[0] ?? '' );
		}
		if ( str_starts_with( $method, 'moksafowo_ecpay_shipping_home_post' ) && apply_filters( 'moksafowo_ecpay_post_hide_cod', true ) ) {
			unset( $gateways['cod'] );
		}
		return $gateways;
	}
}
