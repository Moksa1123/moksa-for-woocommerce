<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\EcpayShipping\Webhook\StatusMapper as Ecpay;
use Moksafowo\Modules\NewebpayShipping\Operations\StatusMapper as Newebpay;
use Moksafowo\Modules\PayuniShipping\Webhook\StatusMapper as Payuni;
use Moksafowo\Order\Meta\Keys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** 出貨後收到配送異常：訂單狀態不變（庫存和信件都跟著狀態變更走），之後照常前進。 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class DeliveryExceptionTest extends TestCase {

	private const HINT = 'not confirmed to be back with you';

	protected function setUp(): void {
		require_once __DIR__ . '/../Stubs/shipping-order.php';
	}

	private static function send( string $carrier, \WC_Order $order, string $code, string $desc = '' ): void {
		match ( $carrier ) {
			'payuni'   => Payuni::handle_legacy_action( $order, $code, $desc ),
			'ecpay'    => Ecpay::handle_legacy_action( $order, $code, $desc ),
			'newebpay' => Newebpay::apply( $order, $code ),
		};
	}

	/** @return iterable<string,array{string,string,string,string}> */
	public static function codes(): iterable {
		$plans = [
			'payuni'   => [ [ '33', '43', '44', '46' ], '32', '11' ],
			'ecpay'    => [ [ '2033', '2034', '2042', '3303', '3305', '3306', '4004', '5001', '5002' ], '2073', '2067' ],
			'newebpay' => [ [ '-7', '-10', '-11', '15' ], '5', '6' ],
		];
		foreach ( $plans as $carrier => [ $codes, $arrived, $picked ] ) {
			foreach ( $codes as $code ) {
				yield "{$carrier} {$code}" => [ $carrier, $code, $arrived, $picked ];
			}
		}
	}

	#[DataProvider( 'codes' )]
	public function test_shipped_order_keeps_status_then_moves_on( string $carrier, string $code, string $arrived, string $picked ): void {
		$order = new \WC_Order();
		self::send( $carrier, $order, $code, '道路中斷(PPS-PPS014)' );
		self::send( $carrier, $order, $code, '道路中斷(PPS-PPS014)' );
		$this->assertSame( 'moksa-shipped', $order->status );
		$this->assertSame( [], $order->changes );

		self::send( $carrier, $order, $arrived );
		self::send( $carrier, $order, $code );
		self::send( $carrier, $order, $picked );
		$this->assertSame( [ 'moksa-cvs-arrived', 'completed' ], $order->changes );
	}

	#[DataProvider( 'codes' )]
	public function test_merchant_is_asked_to_handle_it( string $carrier, string $code ): void {
		if ( 'newebpay' === $carrier ) {
			$this->assertTrue( Newebpay::is_exception( $code ) );
			$this->assertFalse( Newebpay::is_exception( '5' ) );
			return;
		}
		$order = new \WC_Order();
		self::send( $carrier, $order, $code, '道路中斷' );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( '道路中斷', $order->notes[0] );
		$this->assertStringContainsString( self::HINT, $order->notes[0] );
		$this->assertTrue( Payuni::wrote_note( $order ) );
	}

	public function test_returned_parcel_still_cancels_unpaid_order_once(): void {
		foreach ( [
			'payuni'   => [ '33', '51', '退件商品已完成取件(RESPBCOL-BCOL)' ],
			'ecpay'    => [ '5001', '2070', '賣家已取退回包裹' ],
			'newebpay' => [ '-7', '-1', '' ],
		] as $carrier => [ $code, $returned, $desc ] ) {
			$order = new \WC_Order();
			self::send( $carrier, $order, $code );
			self::send( $carrier, $order, $returned, $desc );
			self::send( $carrier, $order, $returned, $desc );
			$this->assertSame( [ 'cancelled' ], $order->changes, $carrier );
		}
	}

	public function test_split_order_waits_for_the_parcel_with_a_problem(): void {
		$order = new \WC_Order();
		$order->meta[ Keys::PAYUNI_SHIPPING_RECORDS ] = [ [ 'ship_status' => '33' ], [ 'ship_status' => '11' ] ];
		self::send( 'payuni', $order, '11' );
		$this->assertSame( [], $order->changes );

		$order->meta[ Keys::PAYUNI_SHIPPING_RECORDS ][0]['ship_status'] = '11';
		self::send( 'payuni', $order, '11' );
		$this->assertSame( [ 'completed' ], $order->changes );
	}

	public function test_closed_orders_only_get_a_note(): void {
		foreach ( [ 'cancelled', 'refunded', 'failed', 'completed' ] as $status ) {
			$order         = new \WC_Order();
			$order->status = $status;
			self::send( 'payuni', $order, '33', '道路中斷' );
			$this->assertSame( [], $order->changes );
			$this->assertCount( 1, $order->notes );
		}
	}
}
