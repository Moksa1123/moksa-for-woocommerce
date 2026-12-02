<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay;

defined( 'ABSPATH' ) || exit;

/**
 * 定期定額的金額與期數判斷（不碰 WordPress，單元測試直接測）。
 */
final class PeriodMath {

	/** 委託最多 99 期（PER10024）。 */
	public const MAX_TIMES = 99;

	/**
	 * WPSubscription 加開辦費用的費用名稱。它用固定英文字串加費用、不經翻譯，
	 * 自己也靠這個名稱認開辦費，所以任何語系下都是這個值。
	 */
	public const SIGNUP_FEE_NAME = 'Signup Fee';

	/**
	 * 費用只准有一筆而且是開辦費，回傳它的金額（含稅）；沒有費用回 0。
	 * 有其他費用（手續費、包裝費等）就回 null：那些不能當開辦費只收一次。
	 *
	 * @param array<int, array{name:string, amount:float}> $fees 每筆費用的名稱與含稅金額。
	 */
	public static function signup_fee_total( array $fees ): ?float {
		if ( array() === $fees ) {
			return 0.0;
		}
		if ( 1 !== count( $fees ) ) {
			return null;
		}
		$fee = reset( $fees );
		return self::SIGNUP_FEE_NAME === $fee['name'] ? (float) $fee['amount'] : null;
	}

	/**
	 * 首期比每期多出來的一次性金額（開辦費）。首期等於每期且沒有費用回 0；
	 * 多出來的跟費用合計對不上（運費、只折首期的優惠、費用被折掉）回 null。
	 */
	public static function upfront_amount( float $first, float $per_payment, float $fees ): ?int {
		$diff = $first - $per_payment;
		if ( abs( $diff ) <= 0.01 ) {
			return $fees > 0.01 ? null : 0;
		}
		if ( $diff < 0 || $fees <= 0.01 || abs( $diff - $fees ) > 0.01 ) {
			return null;
		}
		return (int) round( $diff );
	}

	/**
	 * 委託要扣幾次。不限次數（0）以上限 99 期建立；先收首期時第 1 次已付清，只扣剩下的。
	 * 只剩 1 次的一般委託不需要建（先收首期時剩 1 次仍要建）；超過 99 期藍新不收。
	 */
	public static function mandate_times( int $max_payments, bool $upfront ): ?int {
		if ( $max_payments <= 0 ) {
			return self::MAX_TIMES;
		}
		$times = $upfront ? $max_payments - 1 : $max_payments;
		return $times < ( $upfront ? 1 : 2 ) || $times > self::MAX_TIMES ? null : $times;
	}
}
