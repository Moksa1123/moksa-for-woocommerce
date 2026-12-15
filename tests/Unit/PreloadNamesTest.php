<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 預載清單不能有 LINE Pay 的設定：較早安裝的站存的名稱大小寫不同，批次預載會把它們記成不存在。
 */
final class PreloadNamesTest extends TestCase {

	public function test_no_linepay_names(): void {
		$src = (string) file_get_contents( __DIR__ . '/../../src/Settings/Preload.php' );
		$this->assertSame( 0, preg_match( "/^\s*'moksafowo_linepay_/mi", $src ) );
	}

	public function test_names_are_lowercase(): void {
		$src = (string) file_get_contents( __DIR__ . '/../../src/Settings/Preload.php' );
		preg_match_all( "/^\s*'([^']+)',$/m", $src, $m );
		$this->assertNotEmpty( $m[1] );
		foreach ( $m[1] as $name ) {
			$this->assertSame( strtolower( $name ), $name );
		}
	}
}
