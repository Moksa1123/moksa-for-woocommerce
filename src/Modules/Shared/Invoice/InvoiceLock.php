<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Refund\Guard;

defined( 'ABSPATH' ) || exit;

// 會改寫折讓清單的動作（作廢發票、開折讓、退款連動）共用的訂單鎖，就是 Guard 的 invoice 鎖。
// 要同時拿開立鎖（IssueGuard）時，固定先拿這把、再拿開立鎖。
final class InvoiceLock {

	// 等另一個發票動作放鎖的次數與間隔。
	private const TRIES   = 12;
	private const WAIT_MS = 250;

	/**
	 * 拿著鎖執行 $work；這個請求已經拿著鎖時直接執行，不重拿也不放。等不到鎖回 null。
	 *
	 * @param int      $order_id 訂單 ID。
	 * @param callable $work     不收參數；不可回 null。
	 * @return mixed $work 的回傳值，或 null。
	 */
	public static function with( int $order_id, callable $work ) {
		if ( Guard::holds( $order_id, 'invoice' ) ) {
			return $work();
		}
		for ( $i = 0; $i < self::TRIES; $i++ ) {
			if ( Guard::lock( $order_id, 'invoice' ) ) {
				try {
					return $work();
				} finally {
					Guard::unlock( $order_id, 'invoice' );
				}
			}
			usleep( self::WAIT_MS * 1000 );
		}
		return null;
	}

	public static function busy_message(): string {
		return __( 'Another invoice request for this order is still running. Please try again in a moment.', 'moksa-for-woocommerce' );
	}

	private function __construct() {}
}
