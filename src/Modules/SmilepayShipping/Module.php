<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayShipping;

use Moksafowo\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	public function slug(): string {
		return 'smilepay_shipping';
	}

	public function label(): string {
		return __( 'SmilePay shipping — 7-ELEVEN and FamilyMart pickup, plus T-Cat ambient, chilled and frozen', 'moksa-for-woocommerce' );
	}

	public function category(): string {
		return 'shipping';
	}

	public function name(): string {
		return __( 'SmilePay shipping', 'moksa-for-woocommerce' );
	}

	public function tagline(): string {
		return __( '7-ELEVEN and FamilyMart pickup, plus T-Cat ambient, chilled and frozen', 'moksa-for-woocommerce' );
	}

	public function methods(): array {
		return [
			__( '7-ELEVEN pickup', 'moksa-for-woocommerce' ),
			__( 'FamilyMart pickup', 'moksa-for-woocommerce' ),
			__( 'T-Cat ambient', 'moksa-for-woocommerce' ),
			__( 'T-Cat chilled', 'moksa-for-woocommerce' ),
			__( 'T-Cat frozen', 'moksa-for-woocommerce' ),
		];
	}

	public function settings_section(): string {
		return 'smilepay-shipping';
	}

	public function boot(): void {
		add_filter( 'woocommerce_shipping_methods', [ __CLASS__, 'register_methods' ] );

		add_action( 'woocommerce_api_moksafowo_smilepay_shipping_status', [ Api\IpnHandler::class, 'handle' ] );
		add_filter( 'woocommerce_default_address_fields', [ __CLASS__, 'relax_cvs_required_fields' ] );
		add_filter( 'moksafowo_shipping_batch_print_providers', [ __CLASS__, 'register_batch_print' ] );
		add_filter( \Moksafowo\Modules\Shipping\Admin\CvsStoreEditor::PROVIDERS_FILTER, [ __CLASS__, 'register_cvs_store_editor' ] );
		\Moksafowo\Support\RequestScope::front( [ Frontend\StoreSelector::class, 'init' ] );
		\Moksafowo\Support\RequestScope::front( [ Frontend\CustomerOrderView::class, 'init' ] );
		add_filter( 'woocommerce_order_get_formatted_shipping_address', [ __CLASS__, 'store_as_shipping_address' ], 10, 3 );
		add_filter( 'woocommerce_available_payment_gateways', [ __CLASS__, 'hide_cod_below_tcat_min' ] );
		foreach ( array_keys( self::method_map() ) as $method_id ) {
			add_filter( 'woocommerce_shipping_' . $method_id . '_is_available', [ __CLASS__, 'hide_without_test_credentials' ] );
		}
		if ( is_admin() ) {
			\Moksafowo\Support\RequestScope::order_screen( [ Admin\OrderMetaBox::class, 'init' ] );
			Operations\PrintProxy::init();
			\Moksafowo\Modules\Shared\Admin\SmilepayTestNotice::add( __( 'SmilePay shipping', 'moksa-for-woocommerce' ), $this->settings_section(), [ Api\Helper::class, 'sandbox_missing' ] );
		}
		Emails\EmailTrackingProvider::init();
		add_filter( 'woocommerce_privacy_remove_order_personal_data_meta', [ __CLASS__, 'personal_data_meta' ] );
	}

	/** WooCommerce 清除訂單個資時一起清掉送出的地址。 */
	public static function personal_data_meta( array $meta ): array {
		$meta[ \Moksafowo\Order\Meta\Keys::SMILEPAY_SHIPPING_SENT_ADDR ] = 'text';
		return $meta;
	}

	public static function register_cvs_store_editor( array $providers ): array {
		$providers['smilepay'] = [
			'label'            => __( 'SmilePay convenience store pickup', 'moksa-for-woocommerce' ),
			'methods'          => [
				'moksafowo_smilepay_shipping_cvs_711'  => 'moksafowo_smilepay_shipping_cvs_711',
				'moksafowo_smilepay_shipping_cvs_fami' => 'moksafowo_smilepay_shipping_cvs_fami',
			],
			'meta'             => [
				'id'      => \Moksafowo\Order\Meta\Keys::SMILEPAY_SHIPPING_STORE_ID,
				'name'    => \Moksafowo\Order\Meta\Keys::SMILEPAY_SHIPPING_STORE_NAME,
				'address' => \Moksafowo\Order\Meta\Keys::SMILEPAY_SHIPPING_STORE_ADDR,
			],
			'open_map'         => [ Frontend\StoreSelector::class, 'admin_map_payload' ],
			'session_store_id' => [ Frontend\StoreSelector::class, 'session_store_id' ],
			// 通知信、客服查單讀共用鍵，換門市時一起寫。
			'sync'             => static function ( \WC_Order $order, array $store ): void {
				$order->update_meta_data( \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_PROVIDER, 'smilepay' );
				$order->update_meta_data( \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ID, $store['id'] );
				$order->update_meta_data( \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_NAME, $store['name'] );
				$order->update_meta_data( \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ADDRESS, $store['address'] );
			},
		];
		return $providers;
	}

	public static function method_map(): array {
		return [
			'moksafowo_smilepay_shipping_cvs_711'      => Methods\Cvs711::class,
			'moksafowo_smilepay_shipping_cvs_fami'     => Methods\CvsFami::class,
			'moksafowo_smilepay_shipping_tcat'         => Methods\Tcat::class,
			'moksafowo_smilepay_shipping_tcat_normal'  => Methods\TcatNormal::class,
			'moksafowo_smilepay_shipping_tcat_refrige' => Methods\TcatRefrige::class,
			'moksafowo_smilepay_shipping_tcat_freeze'  => Methods\TcatFreeze::class,
		];
	}

	/** @param mixed $available */
	public static function hide_without_test_credentials( $available ): bool {
		return (bool) $available && ! Api\Helper::sandbox_missing();
	}

	/**
	 * 選速買配黑貓、金額又低於代收下限時拿掉貨到付款；可用 moksafowo_smilepay_tcat_hide_low_cod 關掉。
	 *
	 * @param mixed $gateways 可用的付款方式。
	 * @return mixed
	 */
	public static function hide_cod_below_tcat_min( $gateways ) {
		if ( ! is_array( $gateways ) || ! isset( $gateways['cod'] ) || ( is_admin() && ! wp_doing_ajax() ) || ! WC()->session ) {
			return $gateways;
		}
		if ( function_exists( 'is_add_payment_method_page' ) && is_add_payment_method_page() ) {
			return $gateways;
		}
		$method = '';
		$total  = 0.0;
		// 訂單付款頁看訂單本身的運送方式和金額，工作階段裡可能是舊的選擇。
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			if ( $order instanceof \WC_Order ) {
				foreach ( $order->get_shipping_methods() as $item ) {
					$method = (string) $item->get_method_id();
					break;
				}
				$total = (float) $order->get_total();
			}
		} else {
			$chosen = (array) WC()->session->get( 'chosen_shipping_methods', [] );
			$method = (string) ( $chosen[0] ?? '' );
			$total  = WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0.0;
		}
		if ( str_starts_with( $method, 'moksafowo_smilepay_shipping_tcat' )
			&& Support\TcatCod::too_low( (int) ceil( $total ) )
			&& apply_filters( 'moksafowo_smilepay_tcat_hide_low_cod', true ) ) {
			unset( $gateways['cod'] );
		}
		return $gateways;
	}

	public static function register_methods( array $methods ): array {
		foreach ( self::method_map() as $id => $class ) {
			$methods[ $id ] = $class;
		}
		return $methods;
	}

	public static function relax_cvs_required_fields( array $fields ): array {
		return $fields;
	}

	public static function register_batch_print( array $providers ): array {
		$counter = static fn( \WC_Order $o ): int => Operations\BatchPrint::record_count( $o );

		$cvs_titles = [
			'moksafowo_smilepay_shipping_cvs_711'  => __( 'SmilePay 7-ELEVEN pickup', 'moksa-for-woocommerce' ),
			'moksafowo_smilepay_shipping_cvs_fami' => __( 'SmilePay FamilyMart pickup', 'moksa-for-woocommerce' ),
		];
		$lister     = static function ( \WC_Order $o ): array {
			$out = [];
			foreach ( Operations\CreateOrder::get_records( $o ) as $r ) {
				$out[] = [
					'id'         => (string) ( $r['smseid'] ?? '' ),
					'tracking'   => (string) ( $r['track_num'] ?? '' ),
					'created_at' => (string) ( $r['created_at'] ?? '' ),
					'temp'       => (string) ( $r['temp'] ?? '' ),
					'note'       => (string) ( $r['rtn_msg'] ?? '' ),
				];
			}
			return $out;
		};
		$deleter    = static fn( \WC_Order $o, string $id ): bool => Operations\CreateOrder::delete_record( $o, $id );

		$providers['smilepay-cvs'] = [
			'label'          => __( 'SmilePay convenience store labels', 'moksa-for-woocommerce' ),
			'category'       => 'cvs',
			'method_ids'     => $cvs_titles,
			'handler'        => [ Operations\BatchPrint::class, 'cvs' ],
			'record_counter' => $counter,
			'record_lister'  => $lister,
			'record_deleter' => $deleter,
			'paper_modes'    => [ '1' ],
		];

		$home_titles                = [
			'moksafowo_smilepay_shipping_tcat'         => __( 'SmilePay T-Cat home delivery', 'moksa-for-woocommerce' ),
			'moksafowo_smilepay_shipping_tcat_normal'  => __( 'SmilePay T-Cat ambient', 'moksa-for-woocommerce' ),
			'moksafowo_smilepay_shipping_tcat_refrige' => __( 'SmilePay T-Cat chilled', 'moksa-for-woocommerce' ),
			'moksafowo_smilepay_shipping_tcat_freeze'  => __( 'SmilePay T-Cat frozen', 'moksa-for-woocommerce' ),
		];
		$temps                      = static function ( \WC_Order $o ): array {
			$out = [];
			foreach ( Operations\CreateOrder::get_records( $o ) as $r ) {
				$t = (int) ( $r['temp'] ?? 0 );
				if ( $t > 0 ) {
					$out[ $t ] = true;
				}
			}
			return array_keys( $out );
		};
		$providers['smilepay-home'] = [
			'label'          => __( 'SmilePay T-Cat labels', 'moksa-for-woocommerce' ),
			'category'       => 'home',
			'method_ids'     => $home_titles,
			'handler'        => [ Operations\BatchPrint::class, 'home' ],
			'record_counter' => $counter,
			'record_temps'   => $temps,
			'record_lister'  => $lister,
			'record_deleter' => $deleter,
			'paper_modes'    => [ '1' ],
		];

		return $providers;
	}

	public static function store_as_shipping_address( string $address, $raw_address, \WC_Order $order ): string {
		$store_id = (string) $order->get_meta( \Moksafowo\Order\Meta\Keys::SMILEPAY_SHIPPING_STORE_ID );
		if ( '' === $store_id ) {
			return $address;
		}
		foreach ( $order->get_shipping_methods() as $method ) {
			if ( ! str_contains( (string) $method->get_method_id(), 'moksafowo_smilepay_shipping_cvs_' ) ) {
				return $address;
			}
			break;
		}
		return \Moksafowo\Modules\Shipping\Frontend\CvsShippingAddress::render(
			$order,
			$store_id,
			(string) $order->get_meta( \Moksafowo\Order\Meta\Keys::SMILEPAY_SHIPPING_STORE_NAME ),
			(string) $order->get_meta( \Moksafowo\Order\Meta\Keys::SMILEPAY_SHIPPING_STORE_ADDR )
		);
	}
}
