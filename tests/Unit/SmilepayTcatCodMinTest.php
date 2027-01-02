<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\SmilepayShipping\Support\TcatCod;
use PHPUnit\Framework\TestCase;

/**
 * 速買配黑貓代收下限 160：結帳不給貨到付款，後台建單擋下並說明原因。
 */
final class SmilepayTcatCodMinTest extends TestCase {

	public function test_threshold(): void {
		$this->assertSame( 160, TcatCod::MIN );
		$this->assertFalse( TcatCod::too_low( 0 ), '0 元不代收' );
		$this->assertTrue( TcatCod::too_low( 1 ) );
		$this->assertTrue( TcatCod::too_low( 100 ) );
		$this->assertTrue( TcatCod::too_low( 159 ) );
		$this->assertFalse( TcatCod::too_low( 160 ) );
		$this->assertFalse( TcatCod::too_low( 500 ) );
	}

	public function test_message_names_amounts(): void {
		$msg = TcatCod::too_low_message( 100 );
		$this->assertStringContainsString( 'NT$160', $msg );
		$this->assertStringContainsString( 'NT$100', $msg );
	}

	public function test_admin_create_blocks_before_requesting(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/SmilepayShipping/Operations/CreateOrder.php' );

		// 單一溫層：擋在取號之前。
		$gate = strpos( $src, 'TcatCod::too_low( $due )' );
		$step = strpos( $src, 'self::do_step1_request_smseid( $order, $is_cvs, $method_id, $share )' );
		$this->assertNotFalse( $gate );
		$this->assertLessThan( $step, $gate );

		// 多溫層：任何一包太低就整張不建，在第一次取號之前。
		$unified = substr( $src, (int) strpos( $src, 'function run_unified_tcat(' ) );
		$pkg     = strpos( $unified, "TcatCod::too_low( (int) \$pkg['amount'] )" );
		$req     = strpos( $unified, 'ShippingRequest::request_smseid(' );
		$this->assertNotFalse( $pkg );
		$this->assertLessThan( $req, $pkg );
	}

	public function test_checkout_filter_registered(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/SmilepayShipping/Module.php' );
		$this->assertStringContainsString( "add_filter( 'woocommerce_available_payment_gateways', [ __CLASS__, 'hide_cod_below_tcat_min' ] )", $src );
		$this->assertStringContainsString( "str_starts_with( \$method, 'moksafowo_smilepay_shipping_tcat' )", $src );
		$this->assertStringContainsString( "unset( \$gateways['cod'] )", $src );
	}
}
