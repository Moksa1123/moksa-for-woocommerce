<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 速買配付款通知：沒有追蹤碼（Smseid）的通知不入帳，檢查要在寫入交易資料之前。
 */
final class SmilepayNotifyTrackingNumberTest extends TestCase {

	private static function method_body( string $src, string $name ): string {
		$start = strpos( $src, 'function ' . $name . '(' );
		self::assertNotFalse( $start, $name );
		$next = strpos( $src, "\n\tpublic static function ", $start + 1 );
		$next = false === $next ? strpos( $src, "\n\tprivate static function ", $start + 1 ) : $next;
		return substr( $src, $start, false === $next ? null : $next - $start );
	}

	public function test_roturl_rejects_empty_smseid_before_marking_paid(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Smilepay/Api/IpnHandler.php' );
		$body = self::method_body( $src, 'handle_roturl' );
		$gate = strpos( $body, "'' === \$smseid" );
		$paid = strpos( $body, 'PaidOrder::complete' );
		$this->assertNotFalse( $gate );
		$this->assertNotFalse( $paid );
		$this->assertLessThan( $paid, $gate );
		$this->assertLessThan( $paid, (int) strpos( $body, 'reject_without_smseid' ) );
	}

	public function test_credit_roturl_rejects_empty_smseid_before_marking_paid(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Smilepay/Api/IpnHandler.php' );
		$body = self::method_body( $src, 'handle_credit_roturl' );
		$gate = strpos( $body, 'reject_without_smseid' );
		$paid = strpos( $body, 'set_transaction_id' );
		$this->assertNotFalse( $gate );
		$this->assertNotFalse( $paid );
		$this->assertLessThan( $paid, $gate );
	}

	public function test_roturl_requires_issued_tracking_number(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Smilepay/Api/IpnHandler.php' );
		$body = self::method_body( $src, 'handle_roturl' );
		$this->assertStringNotContainsString( '! $keyed', $body );
		$gate = strpos( $body, "if ( '' === \$issued_no ) {" );
		$this->assertNotFalse( $gate );
		$this->assertLessThan( (int) strpos( $body, 'PaidOrder::complete' ), $gate );
		$this->assertStringContainsString( "[ '1', '11' ]", $body );
	}

	public function test_roturl_rejects_card_gateways_without_pay_zg(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Smilepay/Api/IpnHandler.php' );
		$body = self::method_body( $src, 'handle_roturl' );
		$gate = strpos( $body, 'in_array( (string) $order->get_payment_method(), $card_gateways, true )' );
		$this->assertNotFalse( $gate );
		$this->assertStringContainsString( 'Gateways\Credit::GATEWAY_ID', $body );
		$this->assertStringContainsString( 'Gateways\Unionpay::GATEWAY_ID', $body );
		$this->assertLessThan( (int) strpos( $body, 'PaidOrder::complete' ), $gate );
	}

	public function test_credit_roturl_stores_tracking_number_only_on_success(): void {
		$src     = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Smilepay/Api/IpnHandler.php' );
		$body    = self::method_body( $src, 'handle_credit_roturl' );
		$success = strpos( $body, "if ( 'A' === \$classif && '1' === \$response_id ) {" );
		$store   = strpos( $body, 'SMILEPAY_PAY_SMILEPAY_NO, $smseid' );
		$this->assertNotFalse( $success );
		$this->assertNotFalse( $store );
		$this->assertGreaterThan( $success, $store );
		$this->assertSame( 1, substr_count( $body, 'SMILEPAY_PAY_SMILEPAY_NO, $smseid' ) );
	}
}
