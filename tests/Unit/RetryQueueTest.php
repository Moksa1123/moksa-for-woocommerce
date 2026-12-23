<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Shared\RetryQueue;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * 重試要能一直排到上限，而且同一件事最多一筆在等。
 */
final class RetryQueueTest extends TestCase {

	private const DELAYS = [ 3, 10, 30 ];

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_running_action_does_not_block_the_next_one(): void {
		self::load();
		$before = time();
		$this->assertTrue( RetryQueue::next( 'h', [ 5, 'T' ], 1, self::DELAYS ) );
		$this->assertSame( [ 5, 'T', 1 ], \ActionScheduler_Store::$rows[0]['args'] );
		$this->assertGreaterThanOrEqual( $before + 180, \ActionScheduler_Store::$rows[0]['time'] );

		// 還在等：不多排，也不算用完。
		$this->assertTrue( RetryQueue::next( 'h', [ 5, 'T' ], 1, self::DELAYS ) );
		$this->assertTrue( RetryQueue::next( 'h', [ 5, 'T' ], 4, self::DELAYS ) );
		$this->assertCount( 1, \ActionScheduler_Store::$rows );

		// 正在執行的那筆不算在等。
		\ActionScheduler_Store::$rows[0]['status'] = \ActionScheduler_Store::STATUS_RUNNING;
		$this->assertTrue( RetryQueue::next( 'h', [ 5, 'T' ], 2, self::DELAYS ) );
		$this->assertSame( [ 5, 'T', 2 ], \ActionScheduler_Store::$rows[1]['args'] );
		$this->assertGreaterThanOrEqual( $before + 600, \ActionScheduler_Store::$rows[1]['time'] );

		// 別張單、別筆交易各排各的。
		$this->assertTrue( RetryQueue::next( 'h', [ 5, 'U' ], 1, self::DELAYS ) );
		$this->assertCount( 3, \ActionScheduler_Store::$rows );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_limit_and_actions_without_attempt(): void {
		self::load();
		$this->assertTrue( RetryQueue::next( 'h', [ 5, 'T' ], 3, self::DELAYS ) );
		\ActionScheduler_Store::$rows = [];
		$this->assertFalse( RetryQueue::next( 'h', [ 5, 'T' ], 4, self::DELAYS ) );
		$this->assertSame( [], \ActionScheduler_Store::$rows );

		// 沒帶次數的排程也算同一件事。
		as_schedule_single_action( time(), 'h', [ 5, 'T' ], '' );
		$this->assertTrue( RetryQueue::next( 'h', [ 5, 'T' ], 1, self::DELAYS ) );
		$this->assertCount( 1, \ActionScheduler_Store::$rows );
	}

	private static function load(): void {
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
		require __DIR__ . '/../Stubs/action-scheduler.php';
	}
}
