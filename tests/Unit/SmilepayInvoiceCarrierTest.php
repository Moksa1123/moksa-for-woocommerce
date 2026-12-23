<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\SmilepayInvoice\Operations\Issue;
use PHPUnit\Framework\TestCase;

/**
 * 速買配發票載具：自然人憑證、手機條碼要同時帶 CarrierID 和 CarrierID2。
 */
final class SmilepayInvoiceCarrierTest extends TestCase {

	public function test_mobile_barcode_sends_both_ids(): void {
		$this->assertSame(
			[
				'CarrierType' => '3J0002',
				'CarrierID'   => '/ABC+123',
				'CarrierID2'  => '/ABC+123',
			],
			Issue::carrier_args( 'mobile', '/ABC+123' )
		);
	}

	public function test_certificate_sends_both_ids(): void {
		$this->assertSame(
			[
				'CarrierType' => 'CQ0001',
				'CarrierID'   => 'AB12345678901234',
				'CarrierID2'  => 'AB12345678901234',
			],
			Issue::carrier_args( 'cert', 'AB12345678901234' )
		);
	}

	public function test_member_carrier_has_no_id(): void {
		$this->assertSame( [ 'CarrierType' => 'EJ0113' ], Issue::carrier_args( 'member', 'ignored' ) );
	}

	public function test_paper_and_unknown_fall_back_to_address(): void {
		$this->assertSame( [], Issue::carrier_args( 'paper', '' ) );
		$this->assertSame( [], Issue::carrier_args( 'other', 'x' ) );
	}
}
