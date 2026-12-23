<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Shared;

defined( 'ABSPATH' ) || exit;

// 用核心 WP_Upgrader::create_lock()（INSERT IGNORE 佔一列）才是原子的，add_option 或 transient 不行。
final class Lock {

	// 接手過期鎖時用的第二把鎖，最多佔幾秒。
	private const TAKEOVER = 60;

	/** @var array<string,int> 這個請求拿到的鎖 => 到期時間。 */
	private static array $held = [];

	public static function acquire( string $name, int $timeout ): bool {
		self::load();
		$timeout = max( 1, $timeout );
		$until   = time() + $timeout;
		if ( self::create( $name ) ) {
			self::$held[ $name ] = $until;
			return true;
		}
		$since = self::since( $name );
		if ( 0 === $since || $since > time() - $timeout ) {
			return false;
		}
		$until = time() + $timeout;
		if ( ! self::take_over( $name, $since ) ) {
			return false;
		}
		self::$held[ $name ] = $until;
		return true;
	}

	/** 核心遇到過期的鎖會直接刪掉重建，幾個請求同時做會都以為自己拿到；給很長的期限，讓它只負責佔位。 */
	private static function create( string $name ): bool {
		self::forget( $name . '.lock' );
		return (bool) \WP_Upgrader::create_lock( $name, YEAR_IN_SECONDS );
	}

	/** 同時只讓一個請求接手；拿到後重讀，時間變了就是別人已經接手。 */
	private static function take_over( string $name, int $since ): bool {
		$guard = $name . '_takeover';
		self::forget( $guard . '.lock' );
		if ( ! \WP_Upgrader::create_lock( $guard, self::TAKEOVER ) ) {
			return false;
		}
		try {
			if ( self::since( $name ) !== $since ) {
				return false;
			}
			\WP_Upgrader::release_lock( $name );
			return self::create( $name );
		} finally {
			\WP_Upgrader::release_lock( $guard );
		}
	}

	/** 鎖是什麼時候拿的；0 代表沒有鎖。先清快取再讀，才是資料庫現在的值。 */
	private static function since( string $name ): int {
		self::forget( $name . '.lock' );
		return (int) get_option( $name . '.lock', 0 );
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

	/** 只放這個請求拿到、而且還沒到期的鎖；到期後可能已經是別人的，留給下一個請求接手。 */
	public static function release( string $name ): void {
		$until = self::$held[ $name ] ?? 0;
		unset( self::$held[ $name ] );
		if ( time() < $until ) {
			self::clear( $name );
		}
	}

	/** 不管是誰拿的都刪掉，只給定時清理用；呼叫前要自己確認已經過期。 */
	public static function clear( string $name ): void {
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
