<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Shipping\Emails\TrackingInfo;
use PHPUnit\Framework\TestCase;

final class EmailTrackingInfoTest extends TestCase {

	public function test_single_carrier(): void {
		$s = TrackingInfo::summarize(
			TrackingInfo::normalize(
				[
					[
						'carrier'     => 'SF Express home delivery',
						'tracking_no' => 'SF123',
						'url'         => 'https://sf.example/track',
						'mode'        => 'prefill-needed',
						'temp_label'  => '',
					],
				]
			)
		);
		$this->assertSame( 'SF123', $s['tracking_number'] );
		$this->assertSame( 'SF Express home delivery', $s['carrier'] );
		$this->assertSame( 'https://sf.example/track', $s['tracking_url'] );
	}

	public function test_multiple_packages_join_numbers_and_dedupe_carrier(): void {
		$s = TrackingInfo::summarize(
			TrackingInfo::normalize(
				[
					[
						'carrier'     => 'Kerry TJ home delivery',
						'tracking_no' => 'K1',
						'url'         => 'https://k.example',
					],
					[
						'carrier'     => 'Kerry TJ home delivery',
						'tracking_no' => 'K2',
						'url'         => 'https://k.example',
					],
				]
			)
		);
		$this->assertSame( 'K1, K2', $s['tracking_number'] );
		$this->assertSame( 'Kerry TJ home delivery', $s['carrier'] );
		$this->assertSame( 'https://k.example', $s['tracking_url'] );
	}

	public function test_non_scalar_values_become_empty(): void {
		$s = TrackingInfo::summarize(
			TrackingInfo::normalize(
				[
					[
						'carrier'     => new \stdClass(),
						'tracking_no' => [ 'x' ],
						'url'         => 'https://k.example',
					],
				]
			)
		);
		$this->assertSame( '', $s['tracking_number'] );
		$this->assertSame( '', $s['carrier'] );
		$this->assertSame( 'https://k.example', $s['tracking_url'] );
	}

	public function test_empty_and_malformed_entries(): void {
		$s = TrackingInfo::summarize( TrackingInfo::normalize( [ 'x', null, [] ] ) );
		$this->assertSame( '', $s['tracking_number'] );
		$this->assertSame( '', $s['carrier'] );
		$this->assertSame( '', $s['tracking_url'] );
	}
}
