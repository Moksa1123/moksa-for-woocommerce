<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Address\DistrictRule;
use PHPUnit\Framework\TestCase;

/**
 * 台灣地址：鄉鎮市區要屬於所選縣市，郵遞區號開頭要是該鄉鎮市區的三碼。
 */
final class AddressDistrictRuleTest extends TestCase {

	/** @return array<string,array<int,mixed>> */
	private function cities(): array {
		$data = include dirname( __DIR__, 2 ) . '/src/Modules/Address/Data/cities-tw.php';
		return $data['TW'];
	}

	public function test_district_in_state_passes(): void {
		$this->assertNull( DistrictRule::issue( $this->cities(), 'CHIAYI COUNTY', 'Minxiong Township', '621' ) );
	}

	public function test_district_of_another_state_is_rejected(): void {
		$this->assertSame( 'district', DistrictRule::issue( $this->cities(), 'CHIAYI COUNTY', 'Zhongzheng Dist', '100' ) );
	}

	public function test_unknown_district_is_rejected(): void {
		$this->assertSame( 'district', DistrictRule::issue( $this->cities(), 'TAIPEI CITY', 'Nowhere', '' ) );
	}

	public function test_postcode_of_another_district_is_rejected(): void {
		// 民雄鄉 621，番路鄉 602。
		$this->assertSame( 'postcode', DistrictRule::issue( $this->cities(), 'CHIAYI COUNTY', 'Minxiong Township', '602' ) );
	}

	public function test_longer_postcode_with_matching_prefix_passes(): void {
		$this->assertNull( DistrictRule::issue( $this->cities(), 'TAIPEI CITY', 'Zhongzheng Dist', '100-012' ) );
		$this->assertNull( DistrictRule::issue( $this->cities(), 'TAIPEI CITY', 'Zhongzheng Dist', '10001' ) );
	}

	public function test_empty_postcode_is_left_to_required_check(): void {
		$this->assertNull( DistrictRule::issue( $this->cities(), 'TAIPEI CITY', 'Zhongzheng Dist', '' ) );
	}

	public function test_empty_district_or_unknown_state_is_not_judged(): void {
		$this->assertNull( DistrictRule::issue( $this->cities(), 'TAIPEI CITY', '', '100' ) );
		$this->assertNull( DistrictRule::issue( $this->cities(), 'CA', 'Los Angeles', '90001' ) );
		$this->assertNull( DistrictRule::issue( $this->cities(), '', 'Zhongzheng Dist', '100' ) );
	}

	public function test_same_name_in_two_states_is_judged_by_state(): void {
		// 「東區」在新竹市、台中市、嘉義市、台南市都有，郵遞區號不同。
		$cities = [
			'HSINCHU CITY' => [ [ 'East Dist', '300' ] ],
			'TAINAN CITY'  => [ [ 'East Dist', '701' ] ],
		];
		$this->assertNull( DistrictRule::issue( $cities, 'TAINAN CITY', 'East Dist', '701' ) );
		$this->assertSame( 'postcode', DistrictRule::issue( $cities, 'TAINAN CITY', 'East Dist', '300' ) );
	}

	public function test_every_district_has_a_three_digit_postcode_and_unique_name(): void {
		foreach ( $this->cities() as $state => $list ) {
			$names = [];
			foreach ( $list as $item ) {
				$this->assertIsArray( $item, $state );
				$this->assertMatchesRegularExpression( '/^\d{3}$/', (string) $item[1], $state . ' ' . $item[0] );
				$this->assertArrayNotHasKey( $item[0], $names, $state . ' ' . $item[0] );
				$names[ $item[0] ] = true;
			}
		}
	}
}
