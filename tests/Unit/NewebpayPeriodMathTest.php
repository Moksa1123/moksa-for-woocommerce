<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Newebpay\PeriodMath;
use PHPUnit\Framework\TestCase;

/**
 * 藍新定期定額：開辦費（首期多收的一次性金額）與委託期數。
 */
final class NewebpayPeriodMathTest extends TestCase {

	public function test_no_fee_first_equals_per_payment(): void {
		$this->assertSame( 0, PeriodMath::upfront_amount( 899.0, 899.0, 0.0 ) );
	}

	public function test_signup_fee_is_upfront(): void {
		$this->assertSame( 3000, PeriodMath::upfront_amount( 3899.0, 899.0, 3000.0 ) );
	}

	public function test_difference_not_matching_fees_is_rejected(): void {
		// 運費或其他非費用造成的差額。
		$this->assertNull( PeriodMath::upfront_amount( 3959.0, 899.0, 3000.0 ) );
		// 有差額但沒有費用。
		$this->assertNull( PeriodMath::upfront_amount( 959.0, 899.0, 0.0 ) );
	}

	public function test_first_payment_discount_is_rejected(): void {
		// 只折首期：首期比每期少。
		$this->assertNull( PeriodMath::upfront_amount( 799.0, 899.0, 0.0 ) );
		// 開辦費被優惠券折掉，首期剛好等於每期，但費用還在。
		$this->assertNull( PeriodMath::upfront_amount( 899.0, 899.0, 3000.0 ) );
	}

	public function test_signup_fee_total_accepts_only_the_signup_fee(): void {
		$this->assertSame( 0.0, PeriodMath::signup_fee_total( [] ) );
		$this->assertSame(
			3000.0,
			PeriodMath::signup_fee_total(
				[
					[
						'name'   => 'Signup Fee',
						'amount' => 3000.0,
					],
				]
			)
		);
	}

	public function test_signup_fee_total_rejects_other_fees(): void {
		// 金流手續費之類的費用不能當開辦費只收一次。
		$this->assertNull(
			PeriodMath::signup_fee_total(
				[
					[
						'name'   => 'Payment fee',
						'amount' => 30.0,
					],
				]
			)
		);
		// 開辦費以外還有別的費用。
		$this->assertNull(
			PeriodMath::signup_fee_total(
				[
					[
						'name'   => 'Signup Fee',
						'amount' => 3000.0,
					],
					[
						'name'   => 'Packing fee',
						'amount' => 50.0,
					],
				]
			)
		);
		// 名稱被改過（不是 WPSubscription 加的那筆）。
		$this->assertNull(
			PeriodMath::signup_fee_total(
				[
					[
						'name'   => '開辦費',
						'amount' => 3000.0,
					],
				]
			)
		);
	}

	public function test_mandate_times_without_upfront(): void {
		$this->assertSame( 24, PeriodMath::mandate_times( 24, false ) );
		$this->assertNull( PeriodMath::mandate_times( 1, false ) );
		$this->assertSame( 99, PeriodMath::mandate_times( 0, false ) );
		$this->assertNull( PeriodMath::mandate_times( 100, false ) );
	}

	public function test_mandate_times_with_upfront_skips_first_payment(): void {
		$this->assertSame( 23, PeriodMath::mandate_times( 24, true ) );
		$this->assertSame( 1, PeriodMath::mandate_times( 2, true ) );
		$this->assertNull( PeriodMath::mandate_times( 1, true ) );
		$this->assertSame( 99, PeriodMath::mandate_times( 100, true ) );
		$this->assertNull( PeriodMath::mandate_times( 101, true ) );
		$this->assertSame( 99, PeriodMath::mandate_times( 0, true ) );
	}
}
