<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 綠界金流模組的付款方式清單用字串寫 ID（讀類別常數會載入付款方式類別），
 * 這裡確認有 GATEWAY_ID 常數的類別，常數值跟清單裡的字串一致。
 */
final class EcpayGatewayMapTest extends TestCase {

	private const DIR = __DIR__ . '/../../src/Modules/Ecpay/';

	public function test_literal_ids_match_gateway_constants(): void {
		$module = (string) file_get_contents( self::DIR . 'Module.php' );
		preg_match_all( "/'(moksafowo_ecpay_[a-z0-9_]+)'\s*=>\s*Gateways\\\\([A-Za-z0-9]+)::class/", $module, $m, PREG_SET_ORDER );
		$this->assertGreaterThanOrEqual( 17, count( $m ) );
		$checked = 0;
		foreach ( $m as [ , $id, $class ] ) {
			$src = (string) file_get_contents( self::DIR . 'Gateways/' . $class . '.php' );
			if ( preg_match( "/const GATEWAY_ID = '([^']+)'/", $src, $c ) ) {
				$this->assertSame( $c[1], $id, $class . '::GATEWAY_ID 跟清單字串不一致' );
				++$checked;
			}
		}
		$this->assertGreaterThanOrEqual( 2, $checked );
	}

	public function test_unified_and_bind_literals(): void {
		$module = (string) file_get_contents( self::DIR . 'Module.php' );
		$this->assertStringContainsString( "return 'moksafowo_ecpay_unified';", $module );
		$this->assertStringContainsString( "if ( 'moksafowo_ecpay_credit_bind' === \$id ) {", $module );
	}
}
