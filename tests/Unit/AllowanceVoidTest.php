<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Shared\Invoice\AllowanceVoid;
use PHPUnit\Framework\TestCase;

/**
 * 作廢發票前先作廢折讓（綠界、光貿、速買配共用）：
 * 中途失敗就停、發票不作廢、備註記下已作廢和失敗的折讓單；作廢區塊提醒會一起作廢幾張。
 */
final class AllowanceVoidTest extends TestCase {

	private const ROWS = [
		[ 'no' => 'A1', 'amount' => 100, 'voided' => false ],
		[ 'no' => 'A2', 'amount' => 200, 'voided' => true ],
		[ 'no' => 'A3', 'amount' => 300, 'voided' => false ],
		[ 'no' => 'A4', 'amount' => 400, 'voided' => false ],
	];

	public function test_stops_at_first_failure_and_lists_done(): void {
		$called = [];
		$result = AllowanceVoid::run_all(
			self::ROWS,
			static function ( string $no ) use ( &$called ): array {
				$called[] = $no;
				return 'A3' === $no ? [ 'ok' => false, 'message' => '查無該筆折讓單 (-2010)' ] : [ 'ok' => true ];
			}
		);

		$this->assertFalse( $result['ok'] );
		$this->assertSame( [ 'A1' ], $result['done'] );
		$this->assertSame( 'A3', $result['failed'] );
		// 已作廢的 A2 不再送；A3 失敗後 A4 不送。
		$this->assertSame( [ 'A1', 'A3' ], $called );

		$note = AllowanceVoid::stop_note( $result );
		$this->assertStringContainsString( 'A3', $note );
		$this->assertStringContainsString( 'A1', $note );
		$this->assertStringContainsString( '-2010', $note );
		$this->assertStringContainsString( 'not voided', $note );
	}

	public function test_first_one_failing_reports_none_done(): void {
		$result = AllowanceVoid::run_all( self::ROWS, static fn(): array => [ 'ok' => false, 'message' => 'x' ] );
		$this->assertSame( [], $result['done'] );
		$this->assertStringContainsString( 'none', AllowanceVoid::stop_note( $result ) );
	}

	public function test_all_ok(): void {
		$result = AllowanceVoid::run_all( self::ROWS, static fn(): array => [ 'ok' => true ] );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( [ 'A1', 'A3', 'A4' ], $result['done'] );
	}

	public function test_retry_passes_through(): void {
		$result = AllowanceVoid::run_all( self::ROWS, static fn(): array => [ 'ok' => false, 'retry' => true, 'message' => 'queued' ] );
		$this->assertTrue( $result['retry'] );
	}

	public function test_warning_counts_open_allowances(): void {
		$this->assertSame( '', AllowanceVoid::warning( [] ) );
		$this->assertSame( '', AllowanceVoid::warning( [ [ 'no' => 'A2', 'voided' => true ] ] ) );

		$one = AllowanceVoid::warning( [ [ 'no' => 'A1', 'voided' => false ] ] );
		$this->assertStringContainsString( '1 allowance (A1)', $one );

		$many = AllowanceVoid::warning( self::ROWS );
		$this->assertStringContainsString( '3 allowances (A1, A3, A4)', $many );
	}

	/** 三家的 void_all 都走共用流程，失敗時寫備註；作廢發票的 API 一定在 void_all 之後。 */
	public function test_three_providers_share_the_flow(): void {
		$root = dirname( __DIR__, 2 ) . '/src/Modules/';
		$apis = [
			'Ecpay'    => 'Helper::post(',
			'Amego'    => "Request::post(\n\t\t\t'/json/f0501'",
			'Smilepay' => 'Helper::post( Helper::PATH_INVALID',
		];
		foreach ( $apis as $p => $api ) {
			$ai = (string) file_get_contents( $root . $p . 'Invoice/Operations/AllowanceInvalid.php' );
			$this->assertStringContainsString( 'AllowanceVoid::run_all(', $ai, $p );
			$this->assertStringContainsString( 'AllowanceVoid::stop_note( $result )', $ai, $p );

			$inv  = (string) file_get_contents( $root . $p . 'Invoice/Operations/Invalid.php' );
			$void = strpos( $inv, 'AllowanceInvalid::void_all(' );
			$call = strpos( $inv, $api, (int) $void );
			$this->assertNotFalse( $void, $p );
			$this->assertNotFalse( $call, $p . ' invoice void call after allowances' );
			$this->assertStringContainsString( "if ( ! \$voided['ok'] )", substr( $inv, (int) $void, (int) $call - (int) $void ), $p );
		}

		foreach ( [ 'Ecpay', 'Amego', 'Smilepay' ] as $p ) {
			$box = (string) file_get_contents( $root . $p . 'Invoice/Admin/OrderMetaBox.php' );
			$this->assertMatchesRegularExpression( '/AllowanceVoid::warning|AllowanceInvalid::allowances\( \$order \)/', $box, $p );
		}
	}
}
