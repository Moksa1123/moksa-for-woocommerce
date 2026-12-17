<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Shared;

defined( 'ABSPATH' ) || exit;

// 用核心 WP_Upgrader::create_lock()（INSERT IGNORE 佔一列）才是原子的，add_option 或 transient 不行。
final class Lock {

	public static function acquire( string $name, int $timeout ): bool {
		self::load();
		// 搶不到時核心會用 get_option 讀現有的鎖判斷過期；先清掉快取，才不會拿舊值誤判。
		self::forget( $name . '.lock' );
		return (bool) \WP_Upgrader::create_lock( $name, max( 1, $timeout ) );
	}

	private static function forget( string $option ): void {
		wp_cache_delete( $option, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			unset( $notoptions[ $option ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	public static function acquire_wait( string $name, int $timeout, int $tries, int $wait_ms ): bool {
		for ( $i = 0; $i < $tries; $i++ ) {
			if ( self::acquire( $name, $timeout ) ) {
				return true;
			}
			usleep( $wait_ms * 1000 );
		}
		return false;
	}

	public static function release( string $name ): void {
		self::load();
		\WP_Upgrader::release_lock( $name );
	}

	private static function load(): void {
		if ( ! class_exists( '\WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
	}

	private function __construct() {}
}
