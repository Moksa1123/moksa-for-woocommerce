<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\EcpayInvoice\Api\Helper;
use PHPUnit\Framework\TestCase;

/** 綠界作廢、折讓、查詢送出的 InvoiceDate 一律是 10 字元 Y-m-d。 */
final class EcpayInvoiceDateTest extends TestCase {

	public function test_strips_time_from_dash_format(): void {
		$this->assertSame( '2026-12-18', Helper::invoice_date( '2026-12-18 15:44:21', '2000-01-01' ) );
	}

	public function test_converts_slash_format(): void {
		$this->assertSame( '2026-12-18', Helper::invoice_date( '2026/12/18 15:44:21', '2000-01-01' ) );
	}

	public function test_keeps_plain_date(): void {
		$this->assertSame( '2026-12-18', Helper::invoice_date( '2026-12-18', '2000-01-01' ) );
		$this->assertSame( '2026-12-18', Helper::invoice_date( '2026/12/18', '2000-01-01' ) );
	}

	public function test_empty_uses_fallback(): void {
		$this->assertSame( '2000-01-01', Helper::invoice_date( '', '2000-01-01' ) );
	}

	public function test_unreadable_uses_fallback(): void {
		$this->assertSame( '2000-01-01', Helper::invoice_date( 'not a date', '2000-01-01' ) );
		$this->assertSame( '2000-01-01', Helper::invoice_date( '2026-13-40 00:00:00', '2000-01-01' ) );
	}

	public function test_output_is_ten_characters(): void {
		$this->assertSame( 10, strlen( Helper::invoice_date( '2026-12-18 15:44:21', '2000-01-01' ) ) );
	}
}
