<?php
/**
 * 打包時由 .mo 產生的 .l10n.php：WordPress 優先讀它，內容必須和 .mo 完全相同。
 *
 * @package Moksafowo
 */

declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../scripts/make-l10n-php.php';

final class BundledPhpTranslationsTest extends TestCase {

	private const DIR  = __DIR__ . '/../../languages';
	private const NAME = 'moksa-for-woocommerce-zh_TW';

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/moksafowo-l10n-' . getmypid();
		mkdir( $this->dir );
		copy( self::DIR . '/' . self::NAME . '.mo', $this->dir . '/' . self::NAME . '.mo' );
		moksafowo_write_l10n_php( $this->dir, 'moksa-for-woocommerce' );
	}

	protected function tearDown(): void {
		array_map( 'unlink', glob( $this->dir . '/*' ) );
		rmdir( $this->dir );
	}

	public function test_generated_file_equals_mo_and_is_stable(): void {
		$file = $this->dir . '/' . self::NAME . '.l10n.php';
		$this->assertSame( array(), moksafowo_l10n_php_diff( $this->dir ) );
		$this->assertGreaterThan( 3000, count( ( include $file )['messages'] ) );
		$first = sha1_file( $file );
		moksafowo_write_l10n_php( $this->dir, 'moksa-for-woocommerce' );
		$this->assertSame( $first, sha1_file( $file ) );
	}

	public function test_covers_context_and_plural(): void {
		$php = include $this->dir . '/' . self::NAME . '.l10n.php';
		$this->assertSame( 'zh_TW', $php['language'] );
		$this->assertSame( 'nplurals=1; plural=0;', $php['plural-forms'] );
		$po = str_replace( "\"\n\"", '', (string) file_get_contents( self::DIR . '/' . self::NAME . '.po' ) );

		$this->assertGreaterThan( 0, preg_match_all( '/^msgid "(.+)"\nmsgid_plural ".+"\nmsgstr\[0\] "(.+)"$/m', $po, $plural, PREG_SET_ORDER ) );
		foreach ( $plural as [ , $id, $text ] ) {
			$this->assertSame( stripcslashes( $text ), $php['messages'][ stripcslashes( $id ) ] ?? null );
		}
		$this->assertGreaterThan( 0, preg_match_all( '/^msgctxt "(.+)"\nmsgid "(.+)"\nmsgstr "(.+)"$/m', $po, $context, PREG_SET_ORDER ) );
		foreach ( $context as [ , $ctx, $id, $text ] ) {
			$this->assertSame( stripcslashes( $text ), $php['messages'][ stripcslashes( $ctx ) . "\4" . stripcslashes( $id ) ] ?? null );
		}
	}

	public function test_detects_difference(): void {
		$file = $this->dir . '/' . self::NAME . '.l10n.php';
		$php  = include $file;
		$key  = array_key_first( $php['messages'] );
		$php['messages'][ $key ] .= '舊';
		file_put_contents( $file, '<?php return ' . var_export( $php, true ) . ';' );
		$this->assertCount( 1, moksafowo_l10n_php_diff( $this->dir ) );
		unlink( $file );
		$this->assertSame( array( self::NAME . '.l10n.php 不存在' ), moksafowo_l10n_php_diff( $this->dir ) );
	}
}
