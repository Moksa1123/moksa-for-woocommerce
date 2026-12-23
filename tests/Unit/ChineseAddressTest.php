<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Address\ChineseAddress;
use Moksafowo\Modules\Address\LegacyStateMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * 送給物流商、發票商的地址：縣市固定中文、不會變空白、國外地址不動。
 */
final class ChineseAddressTest extends TestCase {

	private static function order( array $data, array $meta = [] ): \WC_Order {
		if ( ! class_exists( 'WC_Order', false ) ) {
			require __DIR__ . '/../Stubs/address-order.php';
		}
		return new \WC_Order( $data, $meta );
	}

	public function test_every_code_becomes_chinese(): void {
		foreach ( array_unique( LegacyStateMap::map() ) as $code ) {
			$this->assertMatchesRegularExpression( '/^\p{Han}{2}[市縣]$/u', ChineseAddress::state( $code ), $code );
		}
	}

	public function test_unknown_state_is_kept(): void {
		$this->assertSame( 'XX', ChineseAddress::state( 'XX' ) );
		$this->assertSame( '', ChineseAddress::state( '' ) );
	}

	/** 物流商的縣市用「台」；街名照顧客寫的。 */
	public function test_tai_is_written_one_way(): void {
		foreach ( [ '臺北市', '臺中市', '臺南市', '臺東縣' ] as $name ) {
			$this->assertSame( str_replace( '臺', '台', $name ), ChineseAddress::state( $name ) );
		}
		$this->assertSame( '台中市西屯區臺灣大道1號', ChineseAddress::compose( '臺中市', '西屯區', '臺灣大道1號' ) );
		$this->assertSame( '台中市西屯區臺灣大道1號', ChineseAddress::compose( 'TAICHUNG CITY', '西屯區', '臺中市西屯區臺灣大道1號' ) );
		$this->assertSame( '台中市西屯區臺灣大道1號', ChineseAddress::compose( '', '', '臺中市西屯區臺灣大道1號' ) );
		$this->assertSame( '臺灣大道1號', ChineseAddress::compose( '', '', '臺灣大道1號' ) );
		$this->assertSame( '雲林縣台西鄉中山路1號', ChineseAddress::compose( 'YUNLIN COUNTY', '臺西鄉', '臺西鄉中山路1號' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'order_cases' )]
	public function test_order_address( string $expected, array $address, array $meta = [] ): void {
		$data = [];
		foreach ( $address as $key => $value ) {
			$data[ 'billing_' . $key ]  = $value;
			$data[ 'shipping_' . $key ] = $value;
		}
		$order = self::order( $data, $meta );
		$this->assertSame( $expected, ChineseAddress::billing( $order ) );
		$this->assertSame( $expected, ChineseAddress::shipping( $order ) );
	}

	public static function order_cases(): array {
		$base = [
			'country'   => 'TW',
			'state'     => 'TAICHUNG CITY',
			'city'      => '西屯區',
			'address_1' => '文心路1號',
			'address_2' => '5樓',
		];
		return [
			'台灣'             => [ '台中市西屯區文心路1號5樓', $base ],
			'沒填國家'         => [ '台中市西屯區文心路1號5樓', [ 'country' => '' ] + $base ],
			'街名像鄉鎮'       => [ '新竹市東區東區街5號', [ 'state' => 'HSINCHU CITY', 'address_1' => '東區街5號', 'address_2' => '' ] + [ 'city' => '東區' ] + $base ],
			'鄉鎮只寫中正'     => [ '台中市中正中正路1號5樓', [ 'city' => '中正', 'address_1' => '中正路1號' ] + $base ],
			'縣市存中文'       => [ '台中市西屯區文心路1號5樓', [ 'state' => '臺中市' ] + $base ],
			'鄉鎮欄存成縣市'   => [ '台中市文心路1號5樓', [ 'city' => '臺中市' ] + $base ],
			'不認得的代碼'     => [ 'XX西屯區文心路1號5樓', [ 'state' => 'XX' ] + $base ],
			'鄉鎮在附加欄位'   => [ '台中市北屯區文心路1號5樓', [ 'city' => '' ] + $base, [ '_wc_billing/moksafowo/district' => '北屯區|TAICHUNG CITY', '_wc_shipping/moksafowo/district' => '北屯區|TAICHUNG CITY' ] ],
			'國外街名像城市名' => [ 'BEBerlinBerliner Str. 5', [ 'country' => 'DE', 'state' => 'BE', 'city' => 'Berlin', 'address_1' => 'Berliner Str. 5', 'address_2' => '' ] ],
			'國外州與城市同名' => [ 'New YorkNew York5th Ave', [ 'country' => 'US', 'state' => 'New York', 'city' => 'New York', 'address_1' => '5th Ave', 'address_2' => '' ] ],
		];
	}
}
