<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Statuses;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 記下物流通知把訂單帶到過哪些狀態。
 * 通知會重送，也會晚到：同一批包裹走過的狀態不再重來，訂單不倒退，顧客也不會再收到一次到店信。
 */
final class StatusHistory {

	private const TRACKED = [ 'moksa-shipped', 'moksa-cvs-arrived', 'moksa-unclaimed', 'completed' ];

	/** 開始退回後，晚到的出貨、到店通知不算。 */
	private const BEFORE_RETURN = [ 'moksa-shipped', 'moksa-cvs-arrived' ];

	public static function is_past( \WC_Order $order, string $target ): bool {
		$passed = self::passed( $order );
		return ( in_array( $target, self::TRACKED, true ) && in_array( $target, $passed, true ) )
			|| ( in_array( $target, self::BEFORE_RETURN, true ) && in_array( 'moksa-unclaimed', $passed, true ) );
	}

	/** 在改訂單狀態之前呼叫，跟著狀態一起存檔。 */
	public static function record( \WC_Order $order, string $target ): void {
		if ( 'moksa-store-closed' === $target ) {
			// 門市關轉後會重新出貨、再到店一次，從頭記。
			$passed = [];
		} elseif ( in_array( $target, self::TRACKED, true ) ) {
			$passed   = self::passed( $order );
			$passed[] = $target;
		} else {
			return;
		}
		$order->update_meta_data(
			Keys::SHIPMENT_STATUS_PASSED,
			[
				'of'   => self::shipments( $order ),
				'list' => array_values( array_unique( $passed ) ),
			]
		);
	}

	/** @return string[] 換了物流單號就是新的包裹，之前的不算。 */
	private static function passed( \WC_Order $order ): array {
		$row = $order->get_meta( Keys::SHIPMENT_STATUS_PASSED );
		return is_array( $row ) && is_array( $row['list'] ?? null ) && self::shipments( $order ) === ( $row['of'] ?? '' ) ? $row['list'] : [];
	}

	/** 訂單上所有物流單號合成的識別碼。 */
	private static function shipments( \WC_Order $order ): string {
		$ids = [];
		foreach ( [
			[ Keys::ECPAY_LOGISTIC_RECORDS, 'id', Keys::ECPAY_LOGISTIC_ID ],
			[ Keys::PAYUNI_SHIPPING_RECORDS, 'ship_trade_no', Keys::PAYUNI_SHIPPING_TRADE_NO ],
			[ Keys::SMILEPAY_SHIPPING_RECORDS, 'smseid', Keys::SMILEPAY_SHIPPING_NO ],
		] as [ $list, $field, $single ] ) {
			$records = $order->get_meta( $list );
			$found   = is_array( $records ) ? array_filter( array_column( $records, $field ) ) : [];
			$ids     = array_merge( $ids, $found ? $found : [ $order->get_meta( $single ) ] );
		}
		foreach ( [ Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO, Keys::KTJ_BLN, Keys::SF_WAYBILL ] as $single ) {
			$ids[] = $order->get_meta( $single );
		}
		$ids = array_filter( array_map( static fn( $id ): string => is_scalar( $id ) ? (string) $id : '', $ids ) );
		sort( $ids );
		return md5( implode( '|', $ids ) );
	}

	private function __construct() {}
}
