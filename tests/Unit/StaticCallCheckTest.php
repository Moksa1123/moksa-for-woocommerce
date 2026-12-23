<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** scripts/check-static-calls.php 要抓的都抓到、不該報的都不報。 */
final class StaticCallCheckTest extends TestCase {

	public function test_reports_exactly_the_marked_lines(): void {
		$root = dirname( __DIR__ );
		$want = [];
		foreach ( file( $root . '/Fixtures/static-calls/src/cases.php' ) as $i => $line ) {
			if ( preg_match( '/\/\/ NG (\w+)\s*$/', $line, $m ) ) {
				$want[] = 'src/cases.php:' . ( $i + 1 ) . ' ' . $m[1];
			}
		}
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( $root ) . '/scripts/check-static-calls.php' ) . ' ' . escapeshellarg( $root . '/Fixtures/static-calls' ), $out, $code );
		$got = [];
		foreach ( $out as $line ) {
			if ( preg_match( '/^(src\S+:\d+)\s+(\w+)/', $line, $m ) ) {
				$got[] = $m[1] . ' ' . $m[2];
			}
		}
		$this->assertCount( 21, $want );
		$this->assertSame( $want, $got );
		$this->assertSame( 1, $code );
	}
}
