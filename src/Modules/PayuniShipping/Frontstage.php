<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping;

use Moksafowo\Modules\PayuniShipping\Api\ShippingResponse;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\B2CUnified;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\C2CUnified;
use Moksafowo\Modules\PayuniShipping\Providers\TCat\HDUnified;
use Moksafowo\Modules\PayuniShipping\Utils\GoodsType;
use Moksafowo\Modules\PayuniShipping\Utils\LgsType;
use Moksafowo\Modules\PayuniShipping\Utils\MethodIdPredicates;
use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;
use Moksafowo\Modules\PayuniShipping\Utils\ShipType;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;

defined( 'ABSPATH' ) || exit;

/** 幕前建單：付款頁一起建物流單、選店；付款通知帶回的單號與門市存回訂單。 */
final class Frontstage {

	/** 訂單是用付款頁一起建單（不再呼叫舊的建單 API）。 */
	public const ORDER_FLAG = '_moksafowo_payuni_shipping_upp';

	/** 這張訂單在付款頁選了取貨付款／宅配到付。 */
	public const PAY_ON_DELIVERY_FLAG = '_moksafowo_payuni_shipping_pay_on_delivery';

	/** 已提醒過沒收到物流單。 */
	private const MISSING_NOTED = '_moksafowo_payuni_shipping_missing_noted';

	/** 已提醒過的未知物流單，同一批不重複寫備註。 */
	private const UNKNOWN_NOTED = '_moksafowo_payuni_shipping_unknown_noted';

	/** 允許在付款頁選取貨付款。 */
	public const COD_OPTION = 'moksafowo_payuni_shipping_upp_cod';

	public static function init(): void {
		add_action( 'moksafowo_payuni_payment_logistics_notify', array( __CLASS__, 'route_logistics_notify' ) );
		add_action( 'moksafowo_payuni_payment_result', array( __CLASS__, 'store_shipment_from_payment' ), 10, 2 );
		add_filter( 'moksafowo_invoice_order_is_pay_on_delivery', array( __CLASS__, 'is_pay_on_delivery' ), 10, 2 );

		if ( ! CreateMode::is_frontend() ) {
			return;
		}
		add_filter( 'moksafowo_payuni_transaction_args_data', array( __CLASS__, 'add_shipping_args' ), 20, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'only_payuni_payment' ), 50 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'validate_classic' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_block' ), 25, 2 );
	}

	public static function order_method_id( \WC_Order $order ): string {
		foreach ( $order->get_shipping_methods() as $item ) {
			$mid = (string) $item->get_method_id();
			if ( MethodIdPredicates::is_payuni_shipping( $mid ) ) {
				return $mid;
			}
		}
		return '';
	}

	/** 溫層：多種溫層混在一起時回傳空字串（付款頁一筆只能一種）。 */
	public static function goods_type( string $method_id, array $temps ): string {
		if ( str_ends_with( $method_id, '_frozen' ) ) {
			return GoodsType::FROZEN;
		}
		if ( str_ends_with( $method_id, '_refrigerated' ) ) {
			return GoodsType::REFRIGERATED;
		}
		if ( str_ends_with( $method_id, '_normal' ) ) {
			return GoodsType::NORMAL;
		}
		$class = array(
			B2CUnified::ID => B2CUnified::class,
			C2CUnified::ID => C2CUnified::class,
			HDUnified::ID  => HDUnified::class,
		)[ $method_id ] ?? null;
		if ( null === $class ) {
			return GoodsType::NORMAL;
		}
		$types = array();
		foreach ( ( $temps ? $temps : array( ProductTemp::NORMAL ) ) as $temp ) {
			$types[ (string) $class::moksafowo_payuni_goods_type_for_temp( (int) $temp ) ] = true;
		}
		return 1 === count( $types ) ? (string) array_key_first( $types ) : '';
	}

	public static function add_shipping_args( $args, $order ) {
		if ( ! is_array( $args ) || ! $order instanceof \WC_Order ) {
			return $args;
		}
		$method_id = self::order_method_id( $order );
		if ( '' === $method_id ) {
			return $args;
		}
		$goods_type = self::goods_type( $method_id, array_keys( ProductTemp::group_order_items( $order ) ) );
		// 溫層寫在方式名稱裡的不用看商品；其他的有商品已刪除就不能猜。
		$unknown = ! preg_match( '/_(?:frozen|refrigerated|normal)$/', $method_id ) ? ProductTemp::unknown_items( $order ) : [];
		if ( $unknown ) {
			self::note_unknown_temp( $order, $unknown );
		}
		if ( '' === $goods_type || $unknown ) {
			return $args; // 結帳已擋，這裡保險：不帶物流，付款照常。
		}

		$name  = trim( $order->get_shipping_last_name() . $order->get_shipping_first_name() );
		$name  = '' !== $name ? $name : trim( $order->get_billing_last_name() . $order->get_billing_first_name() );
		$phone = preg_replace( '/\D+/', '', (string) ( $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone() ) );

		$args['ShipTag']         = 1;
		$args['GoodsType']       = $goods_type;
		$args['Consignee']       = $name;
		$args['ConsigneeMobile'] = $phone;
		// 不符合 PAYUNi 規則就不鎖，讓顧客在付款頁改，不然整筆被退。
		if ( preg_match( '/^(\p{Han}{2,5}|[A-Za-z ]{4,})$/u', $name ) ) {
			$args['ConsigneeFix'] = 1;
		}
		if ( preg_match( '/^09\d{8}$/', (string) $phone ) ) {
			$args['ConsigneeMobileFix'] = 1;
		}

		if ( MethodIdPredicates::needs_cvs( $method_id ) ) {
			$args['ShipType'] = ShipType::SEVEN;
			$args['LgsType']  = false !== strpos( $method_id, '_b2c' ) ? LgsType::B2C : LgsType::C2C;
		} else {
			$args['ShipType']            = ShipType::TCAT;
			$args['LgsType']             = LgsType::HOME;
			$args['ConsigneeAddress']    = \Moksafowo\Modules\Address\ChineseAddress::shipping( $order );
			$args['ConsigneeAddressFix'] = 1;
		}

		// 取貨付款只在單一入口付款頁提供。
		if ( 'yes' === get_option( self::COD_OPTION, 'no' ) && \Moksafowo\Modules\Payuni\Gateways\Unified::GATEWAY_ID === $order->get_payment_method() ) {
			$args['Ship'] = 1;
		}
		// 只帶 Ship、不帶 ShipTag，付款頁就只剩取貨付款。
		if ( \Moksafowo\Modules\Payuni\Gateways\PickupPay::GATEWAY_ID === $order->get_payment_method() && MethodIdPredicates::needs_cvs( $method_id ) ) {
			$args['Ship'] = 1;
			unset( $args['ShipTag'] );
		}

		$order->update_meta_data( OrderMeta::LgsType, $args['LgsType'] );
		$order->update_meta_data( OrderMeta::GoodsType, $goods_type );
		$order->update_meta_data( OrderMeta::ShipType, (string) $args['ShipType'] );
		$order->save();
		return $args;
	}

	/** 物流單只能跟統一金流一起建，所以只留統一金流。 */
	public static function only_payuni_payment( $gateways ) {
		if ( ! is_array( $gateways ) || ( is_admin() && ! wp_doing_ajax() ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return $gateways;
		}
		// 看訂單而不看工作階段：工作階段可能是顧客之前結帳選的。
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			if ( ! self::order_pay_needs_payuni() ) {
				return $gateways;
			}
		} elseif ( ( function_exists( 'is_add_payment_method_page' ) && is_add_payment_method_page() ) || ! self::chosen_is_payuni_shipping() ) {
			return $gateways;
		}
		return array_filter(
			$gateways,
			static fn ( $id ): bool => 0 === strpos( (string) $id, 'moksafowo_payuni_' ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/** 「訂單付款」頁：訂單用統一物流時一樣只能用統一金流。 */
	private static function order_pay_needs_payuni(): bool {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return false;
		}
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		return $order instanceof \WC_Order && '' !== self::order_method_id( $order );
	}

	private static function chosen_method_id(): string {
		foreach ( (array) WC()->session->get( 'chosen_shipping_methods', array() ) as $chosen ) {
			$mid = strstr( (string) $chosen, ':', true );
			$mid = false === $mid ? (string) $chosen : $mid;
			if ( MethodIdPredicates::is_payuni_shipping( $mid ) ) {
				return $mid;
			}
		}
		return '';
	}

	private static function chosen_is_payuni_shipping(): bool {
		foreach ( (array) WC()->session->get( 'chosen_shipping_methods', array() ) as $chosen ) {
			$mid = strstr( (string) $chosen, ':', true );
			if ( MethodIdPredicates::is_payuni_shipping( false === $mid ? (string) $chosen : $mid ) ) {
				return true;
			}
		}
		return false;
	}

	/** 付款頁一筆只能一種溫層。 */
	private static function checkout_error( string $payment_method, string $method_id ): string {
		if ( '' === $method_id ) {
			return '';
		}
		if ( 0 !== strpos( $payment_method, 'moksafowo_payuni_' ) ) {
			return __( 'PAYUNi shipping is booked together with the PAYUNi payment, so please choose a PAYUNi payment method.', 'moksa-for-woocommerce' );
		}
		if ( '' === self::goods_type( $method_id, ProductTemp::temps_in_cart() ) ) {
			return __( 'PAYUNi can only ship one temperature type per payment. Please place separate orders for ambient and chilled or frozen items.', 'moksa-for-woocommerce' );
		}
		return '';
	}

	public static function validate_classic(): void {
		if ( ! isset( $_POST['woocommerce-process-checkout-nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['woocommerce-process-checkout-nonce'] ) ), 'woocommerce-process_checkout' ) ) {
			return;
		}
		$method_id = '';
		foreach ( isset( $_POST['shipping_method'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['shipping_method'] ) ) : array() as $chosen ) {
			$mid = strstr( $chosen, ':', true );
			$mid = false === $mid ? $chosen : $mid;
			if ( MethodIdPredicates::is_payuni_shipping( $mid ) ) {
				$method_id = $mid;
			}
		}
		if ( '' === $method_id && function_exists( 'WC' ) && WC()->session && self::chosen_is_payuni_shipping() ) {
			$method_id = self::chosen_method_id();
		}
		$payment = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : '';
		$error   = self::checkout_error( $payment, $method_id );
		if ( '' !== $error ) {
			wc_add_notice( $error, 'error' );
		}
	}

	public static function validate_block( $order, $request = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( $request && method_exists( $request, 'get_param' ) && $request->get_param( '__experimental_calc_totals' ) ) {
			return;
		}
		$payment = (string) $order->get_payment_method();
		if ( '' === $payment && $request && method_exists( $request, 'get_param' ) ) {
			$payment = (string) $request->get_param( 'payment_method' );
		}
		$error = self::checkout_error( $payment, self::order_method_id( $order ) );
		if ( '' !== $error ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'moksafowo_payuni_upp_shipping', esc_html( $error ), 400 );
		}
	}

	public static function store_shipment_from_payment( $order, $info ): void {
		if ( ! $order instanceof \WC_Order || ! is_array( $info ) || 'SUCCESS' !== (string) ( $info['Status'] ?? '' ) ) {
			return;
		}
		if ( '' === (string) ( $info['ShipTradeNo'] ?? '' ) ) {
			self::note_missing_shipment( $order, $info );
			return;
		}
		// 伺服器通知與瀏覽器返回各來一次，同一物流序號只處理一次。
		if ( (string) $order->get_meta( OrderMeta::ShipTradeNo ) === (string) $info['ShipTradeNo'] ) {
			return;
		}
		$order->update_meta_data( self::ORDER_FLAG, 'yes' );
		$order->update_meta_data( OrderMeta::ShipTradeNo, (string) $info['ShipTradeNo'] );
		foreach ( array(
			OrderMeta::LgsType     => 'LgsType',
			OrderMeta::GoodsType   => 'GoodsType',
			OrderMeta::ShipType    => 'ShipType',
			OrderMeta::ServiceType => 'ServiceType',
			OrderMeta::TradeAmt    => 'ShipAmt',
			OrderMeta::PartnerId   => 'PartnerId',
		) as $meta => $field ) {
			if ( '' !== (string) ( $info[ $field ] ?? '' ) ) {
				$order->update_meta_data( $meta, (string) $info[ $field ] );
			}
		}
		if ( '' !== (string) ( $info['StoreID'] ?? '' ) ) {
			$store = array(
				'id'      => (string) $info['StoreID'],
				'name'    => (string) ( $info['StoreName'] ?? '' ),
				'address' => (string) ( $info['StoreAddr'] ?? '' ),
			);
			$order->update_meta_data( OrderMeta::StoreId, $store['id'] );
			$order->update_meta_data( OrderMeta::StoreName, $store['name'] );
			$order->update_meta_data( OrderMeta::StoreAddr, $store['address'] );
			$order->update_meta_data( OrderMeta::STORE_DATA_JSON, wp_json_encode( $store ) );
			$order->update_meta_data( \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ID, $store['id'] );
			$order->update_meta_data( \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_NAME, $store['name'] );
			$order->update_meta_data( \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ADDRESS, $store['address'] );
		}
		$pay_on_delivery = in_array( (int) ( $info['PaymentType'] ?? 0 ), array( 5, 10 ), true ) && '0' === (string) ( $info['TradeStatus'] ?? '' );
		if ( $pay_on_delivery ) {
			$order->update_meta_data( self::PAY_ON_DELIVERY_FLAG, 'yes' );
		}
		$order->save();

		$order->add_order_note(
			\Moksafowo\Order\Note::build(
				__( 'PAYUNi created the shipment with the payment.', 'moksa-for-woocommerce' ),
				array(
					__( 'Shipping transaction ID', 'moksa-for-woocommerce' ) => (string) $info['ShipTradeNo'],
					__( 'Pickup store', 'moksa-for-woocommerce' )            => trim( (string) ( $info['StoreName'] ?? '' ) . ' ' . (string) ( $info['StoreID'] ?? '' ) ),
				)
			)
		);

		if ( $pay_on_delivery && $order->has_status( 'pending' ) ) {
			// 代收金額跟訂單總額不符就不放行出貨，留給店家確認。
			$amount = (int) ( $info['TradeAmt'] ?? 0 );
			$total  = (float) $order->get_total();
			if ( $amount !== (int) round( $total ) && $amount !== (int) ceil( $total ) ) {
				$order->update_status(
					'on-hold',
					sprintf(
						/* translators: 1: amount collected on pickup, 2: order total */
						__( 'PAYUNi will collect %1$s on pickup, which does not match the order total of %2$s. Please check before shipping.', 'moksa-for-woocommerce' ),
						$amount,
						$order->get_total()
					)
				);
				return;
			}
			$order->update_status( 'processing', __( 'The customer will pay on pickup. The order is ready to ship.', 'moksa-for-woocommerce' ) );
		}
	}

	/**
	 * 付款頁沒帶物流時留備註，顧客重複進付款頁只留一次；品項變了才再留。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string[]  $names 查不到溫層的品項名稱。
	 */
	private static function note_unknown_temp( \WC_Order $order, array $names ): void {
		$list = implode( ', ', $names );
		if ( $list === (string) $order->get_meta( self::UNKNOWN_NOTED ) ) {
			return;
		}
		$order->update_meta_data( self::UNKNOWN_NOTED, $list );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: %s: product names */
				__( 'The PAYUNi payment page was opened without a shipment, because these items have no matching product (it was deleted, or the item was added by hand) and their temperature zone is unknown: %s. After the customer pays, create the shipment in the PAYUNi merchant dashboard.', 'moksa-for-woocommerce' ),
				$list
			)
		);
	}

	/** 付款成功卻沒帶回物流序號：留備註提醒店家。 */
	private static function note_missing_shipment( \WC_Order $order, array $info ): void {
		if ( ! CreateMode::is_frontend() || '1' !== (string) ( $info['TradeStatus'] ?? '' ) || '' === self::order_method_id( $order ) ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( OrderMeta::ShipTradeNo ) || 'yes' === $order->get_meta( self::MISSING_NOTED ) ) {
			return;
		}
		$order->update_meta_data( self::MISSING_NOTED, 'yes' );
		$order->save();
		$order->add_order_note( __( 'The payment went through, but PAYUNi did not return a shipment for this order. Please create the shipment in the PAYUNi merchant dashboard.', 'moksa-for-woocommerce' ) );
	}

	/** 取貨付款訂單跟貨到付款一樣，等完成才開發票。 */
	public static function is_pay_on_delivery( $is, $order ): bool {
		return (bool) $is || ( $order instanceof \WC_Order && 'yes' === $order->get_meta( self::PAY_ON_DELIVERY_FLAG ) );
	}

	public static function route_logistics_notify( $info ): void {
		if ( ! is_array( $info ) ) {
			return;
		}
		if ( LgsType::HOME === (string) ( $info['LgsType'] ?? '' ) || isset( $info['OBTNumber'] ) || isset( $info['JsonData'] ) ) {
			ShippingResponse::handle_tcat( $info );
			return;
		}
		ShippingResponse::handle_711( $info );
	}
}
