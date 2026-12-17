<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Mcp\Provider;
use PHPUnit\Framework\TestCase;

/**
 * Provider::strings() 替共用層的英文預設訊息換上翻譯：
 * 只換還是預設值的鍵，別的外掛換過的不蓋掉，未知的鍵不新增。
 */
final class McpStringsTest extends TestCase {

	public function test_keeps_other_plugins_text_and_unknown_keys(): void {
		$in  = array(
			'stale'       => '別的外掛的譯文',
			'notAllowed'  => 'This tool is not enabled for MCP on this site.',
			'notOurs'     => 'x',
		);
		$out = Provider::strings( $in );
		self::assertSame( '別的外掛的譯文', $out['stale'] );
		self::assertSame( 'x', $out['notOurs'] );
		self::assertArrayHasKey( 'notAllowed', $out );
		self::assertArrayNotHasKey( 'applied', $out );
	}

	public function test_non_array_passes_through(): void {
		self::assertSame( 'oops', Provider::strings( 'oops' ) );
	}

	public function test_placeholder_kept(): void {
		$out = Provider::strings( array( 'destructiveLimited' => 'This account has reached its limit of %d changes per hour over MCP. Please try again later.' ) );
		self::assertSame( 1, substr_count( $out['destructiveLimited'], '%d' ) );
	}
}
