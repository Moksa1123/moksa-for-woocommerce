<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay;

defined( 'ABSPATH' ) || exit;

/**
 * 定期定額的金額與期數判斷（不碰 WordPress，方便單元測試）。
 */
final class PeriodMath {

	public const MAX_TIMES = 99;

	/** WPSubscription 用固定英文加開辦費、不經翻譯，任何語系都是這個值。 */
	public const SIGNUP_FEE_NAME = 'Signup Fee';

	/**
	 * 其他費用不能當開辦費只收一次，有的話回 null。
	 *
	 * @param array<int, array{name:string, amount:float}> $fees 名稱與含稅金額。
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

	/** 首期多出的金額要剛好等於開辦費，對不上（運費、只折首期的優惠）回 null。 */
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

	/** 不限次數用上限 99 期；只扣 1 次的一般委託不用建，先收首期時剩 1 次仍要建。 */
	public static function mandate_times( int $max_payments, bool $upfront ): ?int {
		if ( $max_payments <= 0 ) {
			return self::MAX_TIMES;
		}
		$times = $upfront ? $max_payments - 1 : $max_payments;
		return $times < ( $upfront ? 1 : 2 ) || $times > self::MAX_TIMES ? null : $times;
	}

	/**
	 * 同商品同款式再加一次不算衝突（WooCommerce 會合併數量）；換方案的兩行由結帳前的檢查擋。
	 *
	 * @param array<mixed> $lines               購物車內容。
	 * @param bool         $adding_subscription 要加入的是不是訂閱。
	 * @param int          $product_id          要加入的商品。
	 * @param int          $variation_id        要加入的款式，沒有是 0。
	 * @return string|null subscription_in_cart、another_subscription、products_in_cart。
	 */
	public static function cart_conflict( array $lines, bool $adding_subscription, int $product_id, int $variation_id ): ?string {
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			if ( isset( $line['subscription'] ) ) {
				if ( ! $adding_subscription ) {
					return 'subscription_in_cart';
				}
				if ( (int) ( $line['product_id'] ?? 0 ) !== $product_id || (int) ( $line['variation_id'] ?? 0 ) !== $variation_id ) {
					return 'another_subscription';
				}
			} elseif ( $adding_subscription ) {
				return 'products_in_cart';
			}
		}
		return null;
	}

	public static function others_all_hidden( array $enabled_ids, array $hidden, string $keep ): bool {
		if ( [] === $hidden ) {
			return false;
		}
		foreach ( $enabled_ids as $id ) {
			if ( $keep !== $id && ! in_array( $id, $hidden, true ) ) {
				return false;
			}
		}
		return true;
	}
}
