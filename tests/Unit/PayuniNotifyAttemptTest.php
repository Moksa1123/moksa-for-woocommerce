<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * PAYUNi 付款結果：只有目前這次付款嘗試的編號能改訂單狀態；已付款結果要有交易序號才入帳。
 */
final class PayuniNotifyAttemptTest extends TestCase {

	private static function body(): string {
		$src   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Payuni/Api/PaymentResponse.php' );
		$start = strpos( $src, 'function update_order_meta_and_order_status(' );
		self::assertNotFalse( $start );
		$next = strpos( $src, "\n\tprivate static function ", $start + 1 );
		return substr( $src, $start, false === $next ? null : $next - $start );
	}

	public function test_earlier_attempt_cannot_change_status(): void {
		$body = self::body();
		$gate = strpos( $body, 'self::is_ignored( $order, $decrypted_info )' );
		$save = strpos( $body, 'self::save_payuni_order_data(' );
		$fail = strpos( $body, "update_status( 'failed' )" );
		$this->assertNotFalse( $gate );
		$this->assertLessThan( $save, $gate );
		$this->assertLessThan( $fail, $gate );
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Payuni/Api/PaymentResponse.php' );
		$this->assertStringContainsString( 'return TradeStatus::PAID !== $status', $src );
	}

	public function test_only_a_different_number_is_earlier(): void {
		$this->assertTrue( \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::is_earlier( '12-2', '12-1' ) );
		$this->assertFalse( \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::is_earlier( '12-2', '12-2' ) );
		$this->assertFalse( \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::is_earlier( '', '12-1' ) );
		$this->assertFalse( \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::is_earlier( '12-2', '' ) );
	}

	public function test_paid_result_needs_trade_no(): void {
		$body = self::body();
		$gate = strpos( $body, "'' === \$trade_no" );
		$paid = strpos( $body, 'PaidOrder::complete( $order, $trade_no )' );
		$this->assertNotFalse( $gate );
		$this->assertNotFalse( $paid );
		$this->assertLessThan( $paid, $gate );
	}
}
