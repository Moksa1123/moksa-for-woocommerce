<?php

declare( strict_types=1 );

namespace Moksafowo\Crypto;

use Moksafowo\Modules\Shared\Lock;

defined( 'ABSPATH' ) || exit;

/** 長期有效回呼網址的簽章密鑰：存在資料庫，換主機或重產 salt 不會失效。 */
final class SiteSecret {

	private const OPTION = 'moksafowo_site_secret';
	private const LOCK   = 'moksafowo_site_secret_init';

	/** @return string 搶不到鎖又讀不到時回空字串（呼叫端改用 salt）。 */
	public static function get(): string {
		$secret = self::stored( false );
		if ( '' !== $secret ) {
			return $secret;
		}
		if ( ! Lock::acquire_wait( self::LOCK, 30, 40, 100 ) ) {
			return self::stored( true );
		}
		try {
			$secret = self::stored( true );
			if ( '' !== $secret ) {
				return $secret;
			}
			$secret = wp_generate_password( 64, false, false );
			update_option( self::OPTION, $secret, true );
			return $secret;
		} finally {
			Lock::release( self::LOCK );
		}
	}

	private static function stored( bool $fresh ): string {
		if ( $fresh ) {
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
		$secret = get_option( self::OPTION, '' );
		return is_string( $secret ) && strlen( $secret ) >= 32 ? $secret : '';
	}
}
