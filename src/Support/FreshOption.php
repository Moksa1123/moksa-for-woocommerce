<?php

declare( strict_types=1 );

namespace Moksafowo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 讀一次性旗標時不信「不存在」的快取：持久物件快取的 notoptions 會被同時的請求互相蓋掉，
 * 旗標讀成不存在會讓一次性工作重跑。同名每個請求最多重查一次。
 */
final class FreshOption {

	private static array $checked = array();

	public static function get( string $name, $fallback = false ) {
		$value = get_option( $name, null );
		if ( null !== $value ) {
			return $value;
		}
		if ( self::recheck( $name ) ) {
			$value = get_option( $name, null );
		}
		return null === $value ? $fallback : $value;
	}

	private static function recheck( string $name ): bool {
		if ( ! wp_using_ext_object_cache() || isset( self::$checked[ $name ] ) ) {
			return false;
		}
		self::$checked[ $name ] = true;
		$notoptions             = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
		wp_cache_delete( $name, 'options' );
		return true;
	}

	private function __construct() {}
}
