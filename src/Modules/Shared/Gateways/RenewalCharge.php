<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Modules\Shared\FreshOrder;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 續扣的共用保護：同一張續扣單同時只有一個請求在扣，扣到一半中斷的不會再扣一次。
 * 送出前先記下單號，扣款程式處理完才清掉；重跑時還在，就是上次沒有跑完，改成保留並請店家或查單程式確認。
 */
final class RenewalCharge {

	// 比各家扣款加查單的逾時長。
	private const LOCK_TIMEOUT = 300;

	/**
	 * @param mixed         $renewal     訂閱外掛給的續扣單。
	 * @param callable      $charge      收到續扣單；送出前要呼叫 begin()。
	 * @param callable|null $interrupted 上次中斷時呼叫，收到續扣單和單號，用來安排查單。
	 */
	public static function run( $renewal, callable $charge, ?callable $interrupted = null ): void {
		if ( ! $renewal instanceof \WC_Order || ! $renewal->needs_payment() ) {
			return;
		}
		$lock = 'moksafowo_renewal_' . $renewal->get_id();
		if ( ! Lock::acquire( $lock, self::LOCK_TIMEOUT ) ) {
			return;
		}
		try {
			$fresh = FreshOrder::get( $renewal );
			if ( ! $fresh->needs_payment() ) {
				return;
			}
			$renewal->read_meta_data( true );
			$row = $renewal->get_meta( Keys::RENEWAL_CHARGE_SENT );
			if ( is_array( $row ) ) {
				$number = (string) ( $row['no'] ?? '' );
				self::end( $renewal );
				$renewal->update_status(
					'on-hold',
					sprintf(
						/* translators: %s: trade number sent to the payment provider */
						__( 'The last renewal charge (trade number %s) stopped before its result was saved, so the customer may already have been charged. It was not charged again. Check it in the payment provider\'s dashboard before charging again.', 'moksa-for-woocommerce' ),
						'' !== $number ? $number : '#' . $renewal->get_order_number()
					)
				);
				if ( null !== $interrupted ) {
					$interrupted( $renewal, $number );
				}
				return;
			}
			$charge( $renewal );
			self::end( $renewal );
		} finally {
			Lock::release( $lock );
		}
	}

	/** 送出扣款前呼叫。 */
	public static function begin( \WC_Order $renewal, string $number = '' ): void {
		$renewal->update_meta_data(
			Keys::RENEWAL_CHARGE_SENT,
			[
				'no' => $number,
				'at' => time(),
			]
		);
		$renewal->save_meta_data();
	}

	private static function end( \WC_Order $renewal ): void {
		$renewal->delete_meta_data( Keys::RENEWAL_CHARGE_SENT );
		$renewal->save_meta_data();
	}

	private function __construct() {}
}
