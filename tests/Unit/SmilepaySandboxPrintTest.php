<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\SmilepayShipping\Operations\PrintProxy;
use PHPUnit\Framework\TestCase;

final class SmilepaySandboxPrintTest extends TestCase {

	public function test_sandbox_blocks_tcat_and_711(): void {
		$this->assertTrue( PrintProxy::sandbox_cannot_print( true, 'tcat', '' ) );
		$this->assertTrue( PrintProxy::sandbox_cannot_print( true, 'c2c', '7NET' ) );
		$this->assertTrue( PrintProxy::sandbox_cannot_print( true, 'c2cu', '7NET' ) );
	}

	public function test_sandbox_allows_familymart(): void {
		$this->assertFalse( PrintProxy::sandbox_cannot_print( true, 'c2cu', 'FAMI' ) );
		$this->assertFalse( PrintProxy::sandbox_cannot_print( true, 'b2c', '' ) );
	}

	public function test_live_never_blocks(): void {
		$this->assertFalse( PrintProxy::sandbox_cannot_print( false, 'tcat', '' ) );
		$this->assertFalse( PrintProxy::sandbox_cannot_print( false, 'c2c', '7NET' ) );
	}
}
