<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Newebpay\Api\IpnHandler;
use PHPUnit\Framework\TestCase;

/**
 * 藍新通知：商店代號比對，以及已付款訂單收到各種通知時的處理方式。
 */
final class NewebpayIpnDecisionTest extends TestCase {

	public function test_merchant_id_must_match_when_sent(): void {
		self::assertTrue( IpnHandler::merchant_matches( [ 'MerchantID' => 'MS123' ], 'MS123' ) );
		self::assertFalse( IpnHandler::merchant_matches( [ 'MerchantID' => 'MS999' ], 'MS123' ) );
		self::assertFalse( IpnHandler::merchant_matches( [ 'MerchantID' => 'MS123' ], '' ) );
		// 大小寫、前後空白不影響比對。
		self::assertTrue( IpnHandler::merchant_matches( [ 'MerchantID' => 'ms123' ], 'MS123' ) );
		self::assertTrue( IpnHandler::merchant_matches( [ 'MerchantID' => 'MS123 ' ], ' ms123' ) );
	}

	public function test_failure_for_another_trade_keeps_on_hold_order(): void {
		// 已取號（T1）等繳費的保留中訂單，收到舊的失敗封包（另一筆交易或沒有交易編號）。
		self::assertSame( 'stale_failure', IpnHandler::paid_order_action( false, 'MPG03009', '', 'T1', 'T0', false, '', true ) );
		self::assertSame( 'stale_failure', IpnHandler::paid_order_action( false, 'MPG03009', '', 'T1', '', false, '', true ) );
		// 同一筆交易的失敗、待付款訂單、還沒取號的保留單都照常處理。
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'MPG03009', '', 'T1', 'T1', false, '', true ) );
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'MPG03009', '', 'T1', 'T0', false, '', false ) );
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'MPG03009', '', '', 'T0', false, '', true ) );
	}

	public function test_recorded_payment_resent_to_unpaid_order_is_not_processed(): void {
		// 已取消或已退款的單，再收到訂單上已記下的那筆付款（同交易編號、同付款時間）。
		self::assertSame( 'recorded', IpnHandler::paid_order_action( false, 'SUCCESS', '2026-12-12 10:00:00', 'T1', 'T1', true, '2026-12-12 10:00:00' ) );
		// 逾時取消後才去繳費：取號時記下了交易編號，但還沒有付款時間，要照常處理（轉保留由商家確認）。
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'SUCCESS', '2026-12-12 10:00:00', 'T1', 'T1', true, '' ) );
		// 付款時間不同、交易編號不同、非成功通知都照常處理。
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'SUCCESS', '2026-12-12 11:00:00', 'T1', 'T1', true, '2026-12-12 10:00:00' ) );
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'SUCCESS', '2026-12-12 10:00:00', 'T1', 'T2', true, '2026-12-12 10:00:00' ) );
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'MPG03009', '', 'T1', 'T1', true, '2026-12-12 10:00:00' ) );
	}

	public function test_missing_merchant_id_is_not_rejected(): void {
		self::assertTrue( IpnHandler::merchant_matches( [], 'MS123' ) );
		self::assertTrue( IpnHandler::merchant_matches( [ 'MerchantID' => '  ' ], 'MS123' ) );
	}

	public function test_unpaid_order_is_processed(): void {
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'SUCCESS', '2026-12-12 10:00:00', '', 'T1', false ) );
		self::assertSame( 'process', IpnHandler::paid_order_action( false, 'MPG03009', '', '', '', true ) );
	}

	public function test_resent_success_for_the_same_trade_is_processed(): void {
		// 同一則成功通知重送：照常走到成功分支，訂單已付款所以不會重複入帳。
		self::assertSame( 'process', IpnHandler::paid_order_action( true, 'SUCCESS', '2026-12-12 10:00:00', 'T1', 'T1', true ) );
	}

	public function test_failure_notice_for_paid_order_only_adds_a_note(): void {
		self::assertSame( 'not_success', IpnHandler::paid_order_action( true, 'MPG03009', '', 'T1', 'T1', true ) );
	}

	public function test_another_trade_paid_is_a_duplicate_payment(): void {
		self::assertSame( 'duplicate', IpnHandler::paid_order_action( true, 'SUCCESS', '2026-12-12 10:00:00', 'T1', 'T2', true ) );
		self::assertSame( 'duplicate', IpnHandler::paid_order_action( true, 'SUCCESS', '2026-12-12 10:00:00', 'T1', 'T2', false ) );
	}

	public function test_issued_details_resent_to_notify_url_are_ignored(): void {
		// 取號封包沒有 PayTime。
		self::assertSame( 'ignore', IpnHandler::paid_order_action( true, 'SUCCESS', '', 'T1', 'T1', true ) );
		self::assertSame( 'ignore', IpnHandler::paid_order_action( true, 'SUCCESS', '', 'T1', 'T2', false ) );
	}

	public function test_same_trade_with_a_different_amount_does_not_change_the_order(): void {
		self::assertSame( 'amount_mismatch', IpnHandler::paid_order_action( true, 'SUCCESS', '2026-12-12 10:00:00', 'T1', 'T1', false ) );
		self::assertSame( 'amount_mismatch', IpnHandler::paid_order_action( true, 'SUCCESS', '2026-12-12 10:00:00', '', 'T1', false ) );
	}
}
