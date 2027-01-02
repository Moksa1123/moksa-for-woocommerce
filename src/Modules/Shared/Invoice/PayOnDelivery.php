<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

defined( 'ABSPATH' ) || exit;

// 取貨才付款的訂單一下單就是處理中，改等完成才開，客人沒取貨就不會有發票要作廢。
final class PayOnDelivery {

	public static function methods(): array {
		$methods = array(
			'cod',
			'moksafowo_pchomepay_cvs711',
			'moksafowo_pchomepay_cvsfamily',
			'moksafowo_pchomepay_cvshilife',
		);
		// Filter：取貨付款的付款方式 ID 清單（發票改在訂單完成時開）。
		$filtered = apply_filters( 'moksafowo_invoice_pay_on_delivery_methods', $methods );
		return is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : $methods;
	}

	public static function is_pay_on_delivery( \WC_Order $order ): bool {
		$is = in_array( (string) $order->get_payment_method(), self::methods(), true )
			|| 'yes' === $order->get_meta( \Moksafowo\Modules\PayuniShipping\Frontstage::PAY_ON_DELIVERY_FLAG );
		// Filter：這張訂單是不是取貨付款（例如在統一金流付款頁選了取貨付款，付款方式 ID 不是 cod）。
		return (bool) apply_filters( 'moksafowo_invoice_order_is_pay_on_delivery', $is, $order );
	}

	/** 整張訂單的錢由金流商在超商收（支付連、統一金流付款頁選的取貨付款），其他物流不能再代收。 */
	public static function is_collected_by_payment_service( \WC_Order $order ): bool {
		return str_starts_with( (string) $order->get_payment_method(), 'moksafowo_pchomepay_cvs' )
			|| 'yes' === $order->get_meta( \Moksafowo\Modules\PayuniShipping\Frontstage::PAY_ON_DELIVERY_FLAG );
	}

	public static function should_wait( \WC_Order $order, string $when ): bool {
		return 'paid' === $when && self::is_pay_on_delivery( $order ) && ! $order->has_status( 'completed' );
	}
}
