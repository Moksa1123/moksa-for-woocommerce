<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * PAYUNi 的金流、物流清單用字串寫 ID（不讀類別常數，才不會為了拿 ID 載入整個類別檔），
 * 這裡確認每個字串都跟對應類別的常數一致。類別本身繼承 WooCommerce 類別，單元測試載不進來，所以讀原始碼比對。
 */
final class PayuniIdListTest extends TestCase {

	private const SRC = __DIR__ . '/../../src/Modules/';

	/**
	 * 某資料夾底下每個類別的 ID 常數值。
	 *
	 * @return array<string,string> 類別短名 => ID
	 */
	private static function constants( string $folder, string $const ): array {
		$out = [];
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::SRC . $folder ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			if ( preg_match( '/const ' . $const . " = '([^']+)'/", (string) file_get_contents( $file->getPathname() ), $m ) ) {
				$out[ $file->getBasename( '.php' ) ] = $m[1];
			}
		}
		return $out;
	}

	/**
	 * 一段原始碼裡「'ID' => 類別」的配對。
	 *
	 * @return array<string,string> ID => 類別短名
	 */
	private static function pairs( string $code ): array {
		preg_match_all( "/'(moksafowo_payuni_[a-z0-9_]+)'\s*(?:\]\s*=|=>)\s*'?\\\\?(?:[A-Za-z]+\\\\)*([A-Za-z0-9]+)(?:::class|')/", $code, $m, PREG_SET_ORDER );
		$out = [];
		foreach ( $m as $row ) {
			$out[ $row[1] ] = $row[2];
		}
		return $out;
	}

	public function test_payment_ids_match_gateway_constants(): void {
		$consts = self::constants( 'Payuni/Gateways', 'GATEWAY_ID' );
		$pairs  = self::pairs( (string) file_get_contents( self::SRC . 'Payuni/PayuniPayment.php' ) );
		$this->assertCount( 22, $pairs );
		foreach ( $pairs as $id => $class ) {
			$this->assertSame( $consts[ $class ] ?? null, $id, $class );
		}
	}

	public function test_shipping_ids_match_provider_constants(): void {
		$consts = self::constants( 'PayuniShipping/Providers', 'ID' );
		$alias  = [
			'Seven711C2CUnified' => 'C2CUnified',
			'Seven711B2CUnified' => 'B2CUnified',
		];
		$pairs  = self::pairs( (string) file_get_contents( self::SRC . 'PayuniShipping/PayuniShipping.php' ) );
		$this->assertCount( 10, $pairs );
		foreach ( $pairs as $id => $class ) {
			$this->assertSame( $consts[ $alias[ $class ] ?? $class ] ?? null, $id, $class );
		}
	}
}
