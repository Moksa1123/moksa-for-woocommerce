<?php

declare( strict_types=1 );

namespace Moksafowo\Crypto;

use Moksafowo\Modules\Shared\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * 外掛自己的站台密鑰（存在 option），給要長期有效的回呼網址簽 key 用。
 *
 * 回呼網址送出去後，金流商可能隔好幾天才打回來（ATM、超商繳費、貨態）。用 wp-config 的 salt 簽，
 * 中間換主機或重產 salt 就對不上；這把密鑰跟著資料庫走，搬站不會變。
 * 取捨：只拿到資料庫（加上訂單的 order_key）就算得出回呼 key。
 */
final class SiteSecret {

	private const OPTION = 'moksafowo_site_secret';
	private const LOCK   = 'moksafowo_site_secret_init';

	/**
	 * 第一次用時產生。產生時上鎖並從資料庫重讀，兩個請求同時進來也只會留下同一把。
	 *
	 * @return string 密鑰；搶不到鎖又讀不到時回空字串（呼叫端改用 wp-config salt）。
	 */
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
