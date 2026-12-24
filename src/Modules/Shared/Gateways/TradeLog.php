<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 這張單收過哪些錢（Keys::PAID_TRADES）。
 *
 * - order：訂單 ID。續扣單、複製的訂單會帶到別張的清單，ID 不同就不算。
 * - trades：入過帳的交易編號。
 * - detail：交易編號 => via 金流、amount 實收金額、refunds 收到這筆時已有的退款單、paid=false 沒收到錢就結束、test 測試模式、listed 列入過核對清單。
 *   還沒入帳的也可能在這裡，所以要看有沒有入帳只能看 trades。
 *
 * PAYUNi、LINE Pay 另有自己的欄位，讀的時候合併。只讀訂單上已載入的資料，算退款時才查退款單。
 */
final class TradeLog {

	public const KEPT     = 'kept';     // 錢還在這張單上.
	public const RETURNED = 'returned'; // 退完了.
	public const UNSURE   = 'unsure';   // 退過款，但看不出退的是不是這筆.
	public const UNPAID   = 'unpaid';   // 沒收到錢就結束了.

	private const PAYUNI  = 'PAYUNi';
	private const LINEPAY = 'LINE Pay';
	private const LIMIT   = 20;

	/** @return string[]|null 入過帳的交易編號；null 代表這張單還沒有清單。 */
	public static function booked( \WC_Order $order ): ?array {
		$log = $order->get_meta( Keys::PAID_TRADES );
		if ( ! is_array( $log ) ) {
			return null;
		}
		if ( $order->get_id() !== (int) ( $log['order'] ?? 0 ) ) {
			return [];
		}
		return isset( $log['trades'] ) ? array_map( 'strval', array_values( (array) $log['trades'] ) ) : null;
	}

	/**
	 * 這張單知道的每一筆，依先後排列。
	 *
	 * @return array<int|string,array{via?:string,amount?:float,refunds?:int[],paid?:bool,test?:bool,listed?:bool}>
	 */
	public static function all( \WC_Order $order ): array {
		$shared = self::own( $order, Keys::PAID_TRADES );
		$detail = (array) ( $shared['detail'] ?? [] );
		$payuni = [];
		foreach ( (array) ( self::own( $order, Keys::PAYUNI_RECORDED_TRADES )['trades'] ?? [] ) as $id => $row ) {
			$payuni[ $id ] = [ 'via' => self::PAYUNI ] + (array) $row;
		}
		$list = [];
		foreach ( (array) ( $shared['trades'] ?? [] ) as $id ) {
			if ( ! isset( $detail[ $id ] ) ) {
				$list[ (string) $id ] = $payuni[ $id ] ?? [];
			}
		}
		// 鍵可能是整數（全數字的編號），用 + 才不會重新編號；只有 PAYUNi 自己記得的排最前面。
		$list = array_diff_key( $payuni, $list, $detail ) + $list + $detail;
		foreach ( (array) ( self::own( $order, Keys::LINEPAY_CLOSED_TXNS )['txns'] ?? [] ) as $id ) {
			$list += [
				(string) $id => [
					'via'  => self::LINEPAY,
					'paid' => false,
				],
			];
		}
		$current = (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
		if ( isset( $list[ $current ] ) && \Moksafowo\Modules\Linepay\Constants::PAYMENT_STATUS_CANCELLED === $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS ) ) {
			$list[ $current ]['paid'] = false;
		}
		return $list;
	}

	/** @return array<int|string,array{via?:string,amount?:float,refunds?:int[],paid?:bool,test?:bool}> 只要某一家的。 */
	public static function of( \WC_Order $order, string $via ): array {
		return array_filter( self::all( $order ), static fn( array $row ): bool => $via === ( $row['via'] ?? '' ) );
	}

	/**
	 * 記下一筆，還不算入帳；由呼叫端儲存訂單。已經有的只補缺的資料。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string    $id    交易編號。
	 * @param array     $row   這筆的 via、amount、refunds、paid、test、listed。
	 */
	public static function note( \WC_Order $order, string $id, array $row ): void {
		self::write( $order, $id, $row, self::booked( $order ), $order );
	}

	/**
	 * 記下一筆已入帳的；由呼叫端儲存訂單。
	 *
	 * @param \WC_Order $order  要寫入的訂單。
	 * @param string    $id     交易編號。
	 * @param array     $row    這筆的 via、amount、test。
	 * @param string[]  $booked 之前入過帳的，不含這筆。
	 * @param \WC_Order $from   從哪一份訂單讀既有的清單，可能比 $order 新。
	 */
	public static function book( \WC_Order $order, string $id, array $row, array $booked, \WC_Order $from ): void {
		$booked[] = $id;
		self::write( $order, $id, $row, $booked, $from );
	}

	private static function write( \WC_Order $order, string $id, array $row, ?array $booked, \WC_Order $from ): void {
		$list = self::all( $from ) + self::all( $order );
		$mine = $list[ $id ] ?? [];
		if ( isset( $row['amount'] ) && ! isset( $mine['amount'] ) && ! isset( $row['refunds'] ) ) {
			// 沒付過款的訂單不會有退款單，不必查。
			$row['refunds'] = $list || $from->get_date_paid() ? array_map( static fn( $refund ) => $refund->get_id(), $from->get_refunds() ) : [];
		}
		foreach ( (array) $booked as $trade ) {
			$list += $trade === $id ? [] : [ $trade => [] ];
		}
		// 是不是收到錢以新的為準，其他已經記下的不改。
		$list[ $id ] = array_intersect_key( $row, [ 'paid' => 1 ] ) + $mine + $row;

		$list = array_slice( $list, -self::LIMIT, null, true );
		$log  = [ 'order' => $order->get_id() ];
		if ( null !== $booked ) {
			$log['trades'] = array_values( array_filter( $booked, static fn( string $trade ): bool => isset( $list[ $trade ] ) ) );
		}
		$log['detail'] = $list;
		$order->update_meta_data( Keys::PAID_TRADES, $log );

		// PAYUNi、LINE Pay 自己的欄位照樣寫，較早的版本才讀得到。
		$payuni = array_filter( $list, static fn( array $one ): bool => self::PAYUNI === ( $one['via'] ?? '' ) && isset( $one['amount'] ) );
		if ( self::PAYUNI === ( $list[ $id ]['via'] ?? '' ) && $payuni ) {
			$order->update_meta_data(
				Keys::PAYUNI_RECORDED_TRADES,
				[
					'order'  => $order->get_id(),
					'trades' => array_map(
						static fn( array $one ): array => [
							'amount'  => (int) $one['amount'],
							'refunds' => (array) ( $one['refunds'] ?? [] ),
						],
						$payuni
					),
				]
			);
		}
	}

	/**
	 * 這筆錢現在怎麼了。
	 *
	 * @param \WC_Order  $order 訂單。
	 * @param string     $id    交易編號。
	 * @param array|null $row   清單沒有這筆時，用這份資料判斷。
	 * @return array{0:string,1:float|null} 狀態、還沒退的金額（不知道就是 null）；清單沒有這筆回空字串。
	 */
	public static function state( \WC_Order $order, string $id, ?array $row = null ): array {
		$list = self::all( $order );
		if ( null !== $row ) {
			$list += [ $id => $row ];
		}
		if ( ! isset( $list[ $id ] ) ) {
			return [ '', null ];
		}
		$row = $list[ $id ];
		if ( false === ( $row['paid'] ?? true ) ) {
			return [ self::UNPAID, null ];
		}
		$known  = isset( $row['amount'] );
		$before = (array) ( $row['refunds'] ?? [] );
		$until  = null;
		$passed = false;
		foreach ( $list as $key => $other ) {
			if ( $passed && isset( $other['refunds'] ) ) {
				$until = $other['refunds'];
				break;
			}
			$passed = $passed || (string) $key === $id;
		}
		// 收到這筆之後、下一筆之前開的退款單，退的是這筆。
		$back = 0.0;
		$have = [];
		foreach ( $order->get_refunds() as $refund ) {
			$have[] = $refund->get_id();
			if ( ! in_array( $refund->get_id(), $before, true ) && ( null === $until || in_array( $refund->get_id(), $until, true ) ) ) {
				$back += (float) $refund->get_amount();
			}
		}
		$back = round( $back, 2 );
		if ( $known ) {
			$left = round( (float) $row['amount'] - $back, 2 );
			// 金流只收整數，訂單有小數時實收可能比可退的多不到 1 元。
			if ( $back > 0 && $left < 1 ) {
				return [ self::RETURNED, 0.0 ];
			}
			// 退這筆的退款單後來被刪掉了，不能說它沒退。
			return array_diff( (array) $until, $before, $have ) ? [ self::UNSURE, null ] : [ self::KEPT, $left ];
		}
		if ( $back <= 0 ) {
			return [ self::KEPT, null ];
		}
		$unknown = array_filter( $list, static fn( array $one ): bool => ! isset( $one['amount'] ) && false !== ( $one['paid'] ?? true ) );
		return [ 1 === count( $unknown ) && $back >= round( (float) $order->get_total(), 2 ) ? self::RETURNED : self::UNSURE, null ];
	}

	/** 欄位可能是從別張單複製來的，訂單 ID 不同就不算。 */
	private static function own( \WC_Order $order, string $key ): array {
		$log = $order->get_meta( $key );
		return is_array( $log ) && $order->get_id() === (int) ( $log['order'] ?? 0 ) ? $log : [];
	}

	private function __construct() {}
}
