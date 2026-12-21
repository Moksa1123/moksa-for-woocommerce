<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 測試模式的付款結果也要先鎖、再從資料庫重讀訂單，前台返回和背景通知同時到才不會各寫一次。
 */
final class PaidOrderSandboxLockTest extends TestCase {

	public function test_sandbox_branch_locks_and_reloads(): void {
		$src   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Modules/Shared/Gateways/PaidOrder.php' );
		$start = strpos( $src, 'public static function complete(' );
		$this->assertNotFalse( $start );
		$branch = strpos( $src, 'if ( $sandbox )', $start );
		$lock   = strpos( $src, 'Lock::acquire_wait( $lock', $branch );
		$hold   = strpos( $src, 'self::hold_sandbox( self::reload( $order )', $branch );
		$this->assertNotFalse( $branch );
		$this->assertNotFalse( $lock );
		$this->assertNotFalse( $hold );
		$this->assertLessThan( $hold, $lock );
	}
}
