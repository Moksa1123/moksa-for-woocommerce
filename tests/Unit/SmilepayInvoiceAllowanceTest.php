<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Modules\SmilepayInvoice\Operations\Allowance;
use Moksafowo\Modules\SmilepayInvoice\Operations\AllowanceInvalid;
use Moksafowo\Refund\InvoiceSync;
use PHPUnit\Framework\TestCase;

/**
 * 速買配折讓：欄位照規格（未稅＋稅額、日期格式、單號長度）、回應解讀、作廢折讓欄位、接線。
 */
final class SmilepayInvoiceAllowanceTest extends TestCase {

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	public function test_args_split_tax_and_format_dates(): void {
		$now  = new \DateTimeImmutable( '2026-12-21 10:00:00', new \DateTimeZone( 'Asia/Taipei' ) );
		$args = Allowance::build_args( 'AB12345678', '2026-12-05 14:30:00', 500, 'Tea | 100g', 'A6390123456', $now, 476 );

		$this->assertSame( 'AB12345678', $args['InvoiceNumber'] );
		$this->assertSame( '2026/12/05', $args['InvoiceDate'] );
		$this->assertSame( '2026-12-21', $args['AllowanceDate'] );
		$this->assertSame( '2', $args['AllowanceType'] );
		$this->assertSame( '476', $args['UnitPrice'] );
		$this->assertSame( '476', $args['Amount'] );
		$this->assertSame( '24', $args['Tax'] );
		$this->assertSame( 500, (int) $args['Amount'] + (int) $args['Tax'] );
		$this->assertSame( '1', $args['Quantity'] );
		$this->assertSame( '1', $args['TaxType'] );
		$this->assertStringNotContainsString( '|', $args['Description'] );
	}

	public function test_allowance_date_never_before_invoice_date(): void {
		$now  = new \DateTimeImmutable( '2026-12-01 08:00:00', new \DateTimeZone( 'Asia/Taipei' ) );
		$args = Allowance::build_args( 'AB12345678', '2026-12-03 09:00:00', 100, 'x', 'A1', $now, 95 );
		$this->assertSame( '2026-12-03', $args['AllowanceDate'] );
	}

	public function test_amounts_always_add_up(): void {
		$now = new \DateTimeImmutable( '2026-12-21', new \DateTimeZone( 'Asia/Taipei' ) );
		foreach ( [ 1, 2, 21, 99, 105, 1000, 12345 ] as $amount ) {
			$args = Allowance::build_args( 'AB12345678', '2026-12-01 00:00:00', $amount, 'x', 'A1', $now, Allowance::untaxed( $amount, [] ) );
			$this->assertSame( $amount, (int) $args['Amount'] + (int) $args['Tax'], (string) $amount );
			$this->assertGreaterThanOrEqual( 0, (int) $args['Tax'] );
		}
	}

	/** 同一張發票分幾次折讓，未稅加總永遠等於累計金額換算的未稅，不會超過發票。 */
	public function test_split_allowances_never_exceed_invoice_untaxed(): void {
		for ( $total = 20; $total <= 1000; $total += 7 ) {
			for ( $parts = 2; $parts <= 10; $parts++ ) {
				$list = [];
				$left = $total;
				for ( $i = $parts; $i > 0; $i-- ) {
					$amount  = 1 === $i ? $left : intdiv( $left, $i );
					$untaxed = Allowance::untaxed( $amount, $list );
					$this->assertTrue( $untaxed >= 0 && $untaxed <= $amount );
					$list[] = [ 'amount' => $amount, 'untaxed' => $untaxed, 'voided' => false ];
					$left  -= $amount;
				}
				$this->assertSame( (int) round( $total / 1.05 ), array_sum( array_column( $list, 'untaxed' ) ), "$total / $parts" );
			}
		}
	}

	public function test_untaxed_ignores_voided_and_reads_rows_without_it(): void {
		$this->assertSame( 48, Allowance::untaxed( 50, [ [ 'amount' => 50, 'untaxed' => 48, 'voided' => true ] ] ) );
		$this->assertSame( 47, Allowance::untaxed( 50, [ [ 'amount' => 50, 'untaxed' => 48, 'voided' => false ] ] ) );
		$this->assertSame( 47, Allowance::untaxed( 50, [ [ 'amount' => 50, 'voided' => false ] ] ) );
	}

	public function test_allowance_number_is_short_alnum(): void {
		foreach ( [ 1, 6390, 123456789012 ] as $id ) {
			$no = Allowance::allowance_number( $id, 1797827356 );
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{1,15}$/', $no );
		}
	}

	public function test_description_has_no_symbols(): void {
		$this->assertSame( 'Tea 100g', Allowance::description( 'Tea | 100g!' ) );
		$this->assertSame( '商品折讓', Allowance::description( '|||' ) );
		$this->assertSame( '烏龍茶 禮盒', Allowance::description( '烏龍茶（禮盒）' ) );
	}

	public function test_parse_mock_success_uses_returned_number(): void {
		$ok = Allowance::parse_result(
			[
				'ok'     => true,
				'status' => '0',
				'data'   => [
					'Status'          => '0',
					'InvoiceNumber'   => 'AB12345678',
					'AllowanceNumber' => 'SMEE0000001',
				],
			],
			'A6390123456'
		);
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( 'SMEE0000001', $ok['allowance_no'] );

		$fallback = Allowance::parse_result( [ 'ok' => true, 'data' => [] ], 'A6390123456' );
		$this->assertSame( 'A6390123456', $fallback['allowance_no'] );
	}

	public function test_parse_mock_errors_keep_code(): void {
		foreach ( [ '-10031' => '超過可折讓金額', '-10032' => '折讓單號碼不可重複', '-1003' => '查無此筆發票' ] as $code => $desc ) {
			$res = Allowance::parse_result(
				[
					'ok'      => false,
					'status'  => (string) $code,
					'message' => $desc,
				],
				'A1'
			);
			$this->assertFalse( $res['ok'] );
			$this->assertStringContainsString( (string) $code, $res['message'] );
			$this->assertStringContainsString( $desc, $res['message'] );
		}
	}

	public function test_which_results_are_unclear(): void {
		foreach ( [ 'HTTP_ERROR', 'PARSE_FAIL', 'HTTP_408', 'HTTP_500', 'HTTP_502', 'HTTP_504', 'HTTP_302', '' ] as $status ) {
			$this->assertTrue( PendingAllowance::is_unclear( [ 'ok' => false, 'status' => $status ] ), $status );
		}
		foreach ( [ '-10031', '-10032', '-1003', 'HTTP_400', 'HTTP_404' ] as $status ) {
			$this->assertFalse( PendingAllowance::is_unclear( [ 'ok' => false, 'status' => $status ] ), $status );
		}
		$this->assertFalse( PendingAllowance::is_unclear( [ 'ok' => true, 'status' => '0' ] ) );
	}

	public function test_refund_never_sends_smilepay_allowance_automatically(): void {
		$manual = ( new \ReflectionClassConstant( InvoiceSync::class, 'MANUAL_ALLOWANCE' ) )->getValue();
		$this->assertSame( [ 'smilepay' ], $manual );
	}

	public function test_cancel_allowance_args(): void {
		$args = AllowanceInvalid::build_args( 'SMEE0000001', '2026-12-21', str_repeat( '退', 30 ) );
		$this->assertSame( 'CancelAllowance', $args['types'] );
		$this->assertSame( 'SMEE0000001', $args['AllowanceNumber'] );
		$this->assertSame( '2026/12/21', $args['AllowanceDate'] );
		$this->assertSame( 20, mb_strlen( $args['CancelReason'] ) );
		$this->assertArrayNotHasKey( 'InvoiceNumber', $args );
		$this->assertNotSame( '', AllowanceInvalid::build_args( 'X', '2026-12-21', ' ' )['CancelReason'] );
	}

	public function test_wiring(): void {
		$ops = (string) file_get_contents( self::root() . '/src/Modules/OrderLookup/InvoiceOps.php' );
		$this->assertStringContainsString( "'SmilePay', 'moksa-for-woocommerce' ), SmilepayAllowance::class", $ops );

		$guard = (string) file_get_contents( self::root() . '/src/Modules/Shared/Invoice/AllowanceGuard.php' );
		$this->assertStringContainsString( 'SmilepayAllowances::allowances( $order )', $guard );

		$box = (string) file_get_contents( self::root() . '/src/Modules/SmilepayInvoice/Admin/OrderMetaBox.php' );
		$this->assertStringContainsString( '[ Allowance::class, \'run\' ]', $box );

		// 作廢發票前先作廢折讓。
		$inv  = (string) file_get_contents( self::root() . '/src/Modules/SmilepayInvoice/Operations/Invalid.php' );
		$void = strpos( $inv, 'AllowanceInvalid::void_all' );
		$post = strpos( $inv, 'Helper::post( Helper::PATH_INVALID' );
		$this->assertNotFalse( $void );
		$this->assertLessThan( $post, $void );
	}

	/** 剛開立就操作會回「查無」，訊息要告訴店家可以晚點再試；其他代碼照原文。 */
	public function test_not_found_codes_suggest_trying_later(): void {
		foreach ( [ '-1003', '-2010' ] as $code ) {
			$this->assertStringStartsWith( '查無此筆發票 ', \Moksafowo\Modules\SmilepayInvoice\Api\Helper::explain( $code, '查無此筆發票' ) );
			$this->assertStringContainsString( 'about an hour', \Moksafowo\Modules\SmilepayInvoice\Api\Helper::explain( $code, '' ) );
		}
		$this->assertSame( 'x', \Moksafowo\Modules\SmilepayInvoice\Api\Helper::explain( '-10011', 'x' ) );
		$this->assertSame( '', \Moksafowo\Modules\SmilepayInvoice\Api\Helper::explain( '0', '' ) );
	}
}
