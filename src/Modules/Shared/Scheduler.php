<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared;

defined( 'ABSPATH' ) || exit;

// Action Scheduler 到 init 優先序 1 才可用，did_action( 'init' ) 在 init 進行中就會誤判，所以看它自己的狀態。
final class Scheduler {

	public static function when_ready( callable $callback ): void {
		if ( class_exists( '\ActionScheduler', false ) && \ActionScheduler::is_initialized() ) {
			$callback();
			return;
		}
		add_action( 'action_scheduler_init', $callback );
	}

	private function __construct() {}
}
