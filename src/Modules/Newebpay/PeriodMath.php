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

	/**
	 * 加入一件商品會和購物車哪一行衝突。購物車那一行有 subscription 鍵就是訂閱（WPSubscription 的判斷）；
	 * 同一個商品與款式再加一次不算衝突（WooCommerce 會合併數量）。不比方案：同一商品換另一個方案加入時
	 * 會變成兩行，由結帳前的檢查擋下（購物車不清空、提示照樣說明）。
	 *
	 * @param array<mixed> $lines               購物車內容。
	 * @param bool         $adding_subscription 要加入的是不是訂閱。
	 * @param int          $product_id          要加入的商品。
	 * @param int          $variation_id        要加入的款式，沒有是 0。
	 * @return string|null subscription_in_cart、another_subscription、products_in_cart；沒衝突回 null。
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

	/**
	 * 除了 $keep 以外的已啟用金流是不是全在隱藏清單裡；清單是空的回 false。
	 *
	 * @param array<int,string> $enabled_ids 已啟用的金流。
	 * @param array<mixed>      $hidden      WPSubscription 的隱藏清單。
	 * @param string            $keep        定期定額的金流代號。
	 */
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
