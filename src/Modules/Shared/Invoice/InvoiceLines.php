<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

defined( 'ABSPATH' ) || exit;

/** 發票明細：含稅、扣掉已退的，加總一定等於發票總額。五家發票都用這一份，各家只轉成自己的欄位。 */
final class InvoiceLines {

	/**
	 * @param \WC_Order $order 訂單。
	 * @param int       $total 發票總額（含稅、已扣退款）。
	 * @return list<array{type:string,name:string,title:string,qty:float,amount:int}> name 的運費固定寫「運費」，title 是項目原本的名稱；amount 是整行含稅小計；0 元贈品也會列。
	 */
	public static function of( \WC_Order $order, int $total ): array {
		$lines = [];
		$sum   = 0.0;
		foreach ( $order->get_items( [ 'line_item', 'shipping', 'fee' ] ) as $item ) {
			$type     = $item->get_type();
			$refunded = self::refunded( $order, $item );
			$amount   = (float) $item->get_total() + (float) $item->get_total_tax() - $refunded;
			$sum     += $amount;
			$rounded  = (int) round( $amount );
			$qty      = 'line_item' === $type ? (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $item->get_id() ) : 1.0;
			// 金額退完的不列；運費和費用 0 元也不列。
			if ( 0 === $rounded && ( 'line_item' !== $type || $refunded > 0 || $qty <= 0 ) ) {
				continue;
			}
			$lines[] = [
				'type'   => $type,
				'name'   => 'shipping' === $type ? __( 'Shipping', 'moksa-for-woocommerce' ) : (string) $item->get_name(),
				'title'  => (string) $item->get_name(),
				// 件數退完但還留著錢的，當成一件。
				'qty'    => $qty > 0 ? $qty : 1.0,
				'amount' => $rounded,
			];
		}

		// 沒有對到項目的金額（只填金額的退款等）自成一行。
		$loose = (float) $order->get_total() - (float) $order->get_total_refunded() - $sum;
		$diff  = $total - array_sum( array_column( $lines, 'amount' ) );
		if ( 0 !== $diff && ( abs( $loose ) >= 0.5 || ! $lines ) ) {
			$lines[] = [
				'type'   => 'adjustment',
				'name'   => self::adjustment_name( $order, $diff ),
				'title'  => self::adjustment_name( $order, $diff ),
				'qty'    => 1.0,
				'amount' => $diff,
			];
			return $lines;
		}
		return self::settle( $lines, $diff );
	}

	/**
	 * 換成未稅小計，加總等於未稅銷售額。
	 *
	 * @param array $lines of() 的含稅明細。
	 * @param int   $sales 未稅銷售額。
	 * @return list<array{type:string,name:string,title:string,qty:float,amount:int}>
	 */
	public static function untaxed( array $lines, int $sales ): array {
		foreach ( $lines as $i => $line ) {
			$lines[ $i ]['amount'] = (int) round( $line['amount'] / 1.05 );
		}
		return self::settle( $lines, $sales - array_sum( array_column( $lines, 'amount' ) ) );
	}

	/** 單價，最多幾位小數由各家決定。 */
	public static function price( array $line, int $decimals ): float {
		return round( $line['amount'] / $line['qty'], $decimals );
	}

	/** 四捨五入的差額併進金額最大的一行。 */
	private static function settle( array $lines, int $diff ): array {
		if ( 0 === $diff || ! $lines ) {
			return $lines;
		}
		$amounts = array_column( $lines, 'amount' );
		$lines[ (int) array_search( max( $amounts ), $amounts, true ) ]['amount'] += $diff;
		return $lines;
	}

	/** 這個項目已退的含稅金額。 */
	private static function refunded( \WC_Order $order, \WC_Order_Item $item ): float {
		$type = $item->get_type();
		$sum  = (float) $order->get_total_refunded_for_item( $item->get_id(), $type );
		foreach ( array_keys( (array) ( $item->get_taxes()['total'] ?? [] ) ) as $rate_id ) {
			$sum += (float) $order->get_tax_refunded_for_item( $item->get_id(), (int) $rate_id, $type );
		}
		return $sum;
	}

	private static function adjustment_name( \WC_Order $order, int $diff ): string {
		if ( $diff > 0 ) {
			return __( 'Tax and discount adjustments', 'moksa-for-woocommerce' );
		}
		return (float) $order->get_total_refunded() > 0 ? __( 'Refund', 'moksa-for-woocommerce' ) : __( 'Discount adjustment', 'moksa-for-woocommerce' );
	}

	private function __construct() {}
}
