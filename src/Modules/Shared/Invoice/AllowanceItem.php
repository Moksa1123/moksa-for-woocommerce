<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

defined( 'ABSPATH' ) || exit;

/** 折讓單的明細名稱：用退款時選的商品；沒選商品或手動開折讓時，用訂單第一項。 */
final class AllowanceItem {

	public static function name( \WC_Order $order, int $refund_id, string $fallback = '其他' ): string {
		$refund = $refund_id > 0 ? wc_get_order( $refund_id ) : false;
		if ( $refund instanceof \WC_Order_Refund && $refund->get_parent_id() === $order->get_id() ) {
			$names = [];
			foreach ( $refund->get_items( [ 'line_item', 'fee', 'shipping' ] ) as $item ) {
				// 退款的金額是負數；沒退錢的項目不列。
				if ( 0.0 === (float) $item->get_total() + (float) $item->get_total_tax() ) {
					continue;
				}
				$names[] = 'shipping' === $item->get_type() ? __( 'Shipping', 'moksa-for-woocommerce' ) : (string) $item->get_name();
			}
			$names = array_unique( array_filter( $names, static fn( string $name ): bool => '' !== $name ) );
			if ( $names ) {
				return implode( '、', $names );
			}
		}
		foreach ( $order->get_items() as $item ) {
			return (string) $item->get_name();
		}
		return $fallback;
	}

	private function __construct() {}
}
