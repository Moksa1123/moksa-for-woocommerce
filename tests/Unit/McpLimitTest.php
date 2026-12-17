<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Mcp\Provider;
use PHPUnit\Framework\TestCase;

/**
 * 每小時上限的設定值：只有明確的 0 是不限，空白、負數、非數字回到預設。
 */
final class McpLimitTest extends TestCase {

	public function test_zero_means_no_limit(): void {
		self::assertSame( 0, Provider::sanitize_limit( '0' ) );
		self::assertSame( 0, Provider::sanitize_limit( 0 ) );
	}

	public function test_plain_numbers_kept(): void {
		self::assertSame( 5, Provider::sanitize_limit( '5' ) );
		self::assertSame( 30, Provider::sanitize_limit( ' 30 ' ) );
		self::assertSame( 7, Provider::sanitize_limit( 7 ) );
	}

	public function test_bad_values_fall_back_to_default(): void {
		foreach ( array( '', '-1', -1, 'abc', '2.5', null, false, array() ) as $value ) {
			self::assertSame( Provider::DEFAULT_LIMIT, Provider::sanitize_limit( $value ) );
		}
	}

	public function test_translation_with_extra_percent_is_skipped(): void {
		$english = 'This account has reached its limit of %d changes per hour over MCP. Please try again later.';
		$out     = Provider::strings( array( 'destructiveLimited' => $english ) );
		self::assertSame( 1, substr_count( $out['destructiveLimited'], '%d' ) );
		self::assertFalse( strpos( str_replace( '%d', '', $out['destructiveLimited'] ), '%' ) );
	}
}
