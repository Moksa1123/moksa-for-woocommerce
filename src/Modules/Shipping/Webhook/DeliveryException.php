<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Webhook;

defined( 'ABSPATH' ) || exit;

/** 配送異常（延誤、遺失、判賠、拒收、銷毀）：貨不在賣家手上，不改訂單狀態，備註請商家處理。 */
final class DeliveryException {

	/** @return array<string,string> 接在貨態備註後面的欄位。 */
	public static function note_row(): array {
		return [
			__( 'Action needed', 'moksa-for-woocommerce' ) => __( 'There is a problem with the delivery, and the parcel is not confirmed to be back with you. The order status and stock were not changed. Please check with the carrier, then contact the customer.', 'moksa-for-woocommerce' ),
		];
	}

	private function __construct() {}
}
