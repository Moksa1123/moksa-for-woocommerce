<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Newebpay\PeriodMath;
use PHPUnit\Framework\TestCase;

/**
 * 訂閱單獨結帳：加入購物車的衝突判斷，以及「其他金流全被隱藏」的判斷。
 */
final class NewebpaySubscriptionCartTest extends TestCase {

	private const PERIOD = 'moksafowo_newebpay_credit_period';

	private static function sub_line( int $product_id, int $variation_id = 0 ): array {
		return [
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'subscription' => [ 'type' => 'months' ],
		];
	}

	private static function normal_line( int $product_id ): array {
		return [
			'product_id'   => $product_id,
			'variation_id' => 0,
		];
	}

	public function test_empty_cart_has_no_conflict(): void {
		$this->assertNull( PeriodMath::cart_conflict( [], true, 10, 0 ) );
		$this->assertNull( PeriodMath::cart_conflict( [], false, 20, 0 ) );
	}

	public function test_normal_products_together_are_fine(): void {
		$this->assertNull( PeriodMath::cart_conflict( [ self::normal_line( 20 ) ], false, 21, 0 ) );
	}

	public function test_product_after_subscription_is_blocked(): void {
		$this->assertSame( 'subscription_in_cart', PeriodMath::cart_conflict( [ self::sub_line( 10 ) ], false, 20, 0 ) );
	}

	public function test_subscription_after_product_is_blocked(): void {
		$this->assertSame( 'products_in_cart', PeriodMath::cart_conflict( [ self::normal_line( 20 ) ], true, 10, 0 ) );
	}

	public function test_second_subscription_is_blocked(): void {
		$this->assertSame( 'another_subscription', PeriodMath::cart_conflict( [ self::sub_line( 10 ) ], true, 11, 0 ) );
		// 同一個商品的另一個款式也是另一個訂閱。
		$this->assertSame( 'another_subscription', PeriodMath::cart_conflict( [ self::sub_line( 10, 5 ) ], true, 10, 6 ) );
	}

	public function test_same_subscription_again_merges(): void {
		$this->assertNull( PeriodMath::cart_conflict( [ self::sub_line( 10, 5 ) ], true, 10, 5 ) );
	}

	public function test_others_all_hidden(): void {
		$enabled = [ self::PERIOD, 'bacs', 'moksafowo_newebpay_credit' ];
		$this->assertTrue( PeriodMath::others_all_hidden( $enabled, [ 'bacs', 'moksafowo_newebpay_credit' ], self::PERIOD ) );
		$this->assertFalse( PeriodMath::others_all_hidden( $enabled, [ 'bacs' ], self::PERIOD ) );
	}

	public function test_empty_hidden_list_never_counts_as_all_hidden(): void {
		$this->assertFalse( PeriodMath::others_all_hidden( [ self::PERIOD, 'bacs' ], [], self::PERIOD ) );
	}
}
