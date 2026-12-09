<?php

declare( strict_types=1 );

namespace Moksafowo\Crypto;

use Moksafowo\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * 金鑰 option 的加密存放（AES-256-GCM）。主金鑰取 MOKSAFOWO_VAULT_KEY，沒有就用 wp-config 的 AUTH_KEY、SECURE_AUTH_KEY。
 *
 * 主金鑰變了（換主機、重產 salt）存著的密文就解不開：讀取回空字串，讓各金流「金鑰沒填就拒絕」的檢查擋下，
 * 並把 option 名稱記進 UNREADABLE，後台通知只讀這份清單，不必每次載入頁面都把欄位解一遍。
 */
final class Vault {

	private const PREFIX  = 'MOWPv1:';
	private const IV_LEN  = 12;
	private const TAG_LEN = 16;

	/** 解不開的金鑰 option 名稱清單。 */
	public const UNREADABLE = 'moksafowo_vault_unreadable';

	private static array $wrapped = [];

	// 同一請求重複讀同一個金鑰（PAYUNi 結帳到感謝頁會讀幾十次），解一次就好。
	private static array $decrypted_cache = [];

	/** @var array<string,true> 這個請求已經確定解不開的密文。 */
	private static array $failed_cache = [];

	/** @var array<string,true> 這個請求已經記過 log 的 option。 */
	private static array $logged = [];

	public static function wrap_option( string $option_name ): void {
		if ( isset( self::$wrapped[ $option_name ] ) ) {
			return;
		}
		self::$wrapped[ $option_name ] = true;

		add_filter( "pre_update_option_{$option_name}", [ self::class, 'on_update' ], 10, 3 );
		add_filter( "option_{$option_name}", [ self::class, 'on_read' ], 10, 2 );
	}

	/**
	 * 存檔時加密。主金鑰不存在（wp-config 沒有任何 salt）時存明文並記 log：金鑰還是能用，只是沒加密。
	 *
	 * @param mixed  $value     新值。
	 * @param mixed  $old_value 舊值。
	 * @param string $option    option 名稱。
	 * @return mixed
	 */
	public static function on_update( $value, $old_value = null, $option = '' ) {
		$option = (string) $option;
		if ( ! is_string( $value ) || '' === $value ) {
			// 解不開時讀到的舊值也是空字串，核心會當成「沒變」不寫入：清除要自己刪，密文才不會留著。
			if ( '' !== $option && in_array( $option, self::listed(), true ) ) {
				delete_option( $option );
			}
			self::set_unreadable( $option, false );
			return $value;
		}
		if ( self::looks_encrypted( $value ) ) {
			return $value;
		}
		self::set_unreadable( $option, false );
		try {
			return self::encrypt( $value );
		} catch ( \RuntimeException $e ) {
			Logger::warning( 'vault', 'A credential was saved without encryption because no site key is defined in wp-config.php.', [ 'option' => $option ] );
			return $value;
		}
	}

	/**
	 * 讀取時解密。解不開回空字串（不回密文：密文會被當成金鑰拿去驗簽），記一次 log，並記進 UNREADABLE。
	 *
	 * @param mixed  $value  存著的值。
	 * @param string $option option 名稱。
	 * @return mixed
	 */
	public static function on_read( $value, $option = '' ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( ! self::looks_encrypted( $value ) ) {
			return $value;
		}
		if ( isset( self::$decrypted_cache[ $value ] ) ) {
			return self::$decrypted_cache[ $value ];
		}
		$option = (string) $option;
		if ( isset( self::$failed_cache[ $value ] ) ) {
			self::set_unreadable( $option, true );
			return '';
		}
		try {
			$pt                              = self::decrypt( $value );
			self::$decrypted_cache[ $value ] = $pt;
			self::set_unreadable( $option, false );
			return $pt;
		} catch ( \RuntimeException $e ) {
			self::$failed_cache[ $value ] = true;
			$added                        = self::set_unreadable( $option, true );
			if ( '' !== $option && ! isset( self::$logged[ $option ] ) && self::should_log( $option, $added ) ) {
				self::$logged[ $option ] = true;
				Logger::error( 'vault', 'A stored credential could not be decrypted, so it is treated as empty. The site keys in wp-config.php may have changed (for example after moving hosts). Enter the credential again in the settings.', [ 'option' => $option ] );
			}
			return '';
		}
	}

	/**
	 * 目前登記為解不開、而且這個請求有啟用（有 wrap）的金鑰 option。
	 *
	 * @return list<string>
	 */
	public static function unreadable(): array {
		return array_values( array_filter( self::listed(), static fn( string $o ): bool => isset( self::$wrapped[ $o ] ) ) );
	}

	/** @return list<string> 清單原樣。 */
	private static function listed(): array {
		$list = get_option( self::UNREADABLE, [] );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : [];
	}

	/** 剛記進清單時記 log；之後同一個 option 一天最多記一次，付款通知、每個頁面都會讀金鑰，不能每次都記。 */
	private static function should_log( string $option, bool $added ): bool {
		$key = 'moksafowo_vault_log_' . md5( $option );
		if ( ! $added && false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		return true;
	}

	/**
	 * 只重讀清單上的 option：主金鑰改回來（例如補上 MOKSAFOWO_VAULT_KEY）時，清單自己會清掉。
	 *
	 * @return list<string> 重讀後還是解不開的 option。
	 */
	public static function recheck(): array {
		foreach ( self::unreadable() as $option ) {
			get_option( $option );
		}
		return self::unreadable();
	}

	public static function encrypt( string $plaintext ): string {
		$key = self::master_key();
		$iv  = random_bytes( self::IV_LEN );
		$tag = '';
		$ct  = openssl_encrypt(
			$plaintext,
			'aes-256-gcm',
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag
		);
		if ( false === $ct ) {
			throw new \RuntimeException( 'Vault encrypt failed.' );
		}
		return self::PREFIX . base64_encode( $iv . $tag . $ct );
	}

	public static function decrypt( string $encoded ): string {
		if ( ! self::looks_encrypted( $encoded ) ) {
			throw new \RuntimeException( 'Vault: not an encrypted payload.' );
		}
		$blob = base64_decode( substr( $encoded, strlen( self::PREFIX ) ), true );
		if ( false === $blob || strlen( $blob ) < self::IV_LEN + self::TAG_LEN + 1 ) {
			throw new \RuntimeException( 'Vault: payload too short.' );
		}
		$iv  = substr( $blob, 0, self::IV_LEN );
		$tag = substr( $blob, self::IV_LEN, self::TAG_LEN );
		$ct  = substr( $blob, self::IV_LEN + self::TAG_LEN );
		$pt  = openssl_decrypt(
			$ct,
			'aes-256-gcm',
			self::master_key(),
			OPENSSL_RAW_DATA,
			$iv,
			$tag
		);
		if ( false === $pt ) {
			throw new \RuntimeException( 'Vault: decrypt failed (tampered or wrong key).' );
		}
		return $pt;
	}

	private static function looks_encrypted( string $value ): bool {
		return str_starts_with( $value, self::PREFIX );
	}

	/**
	 * 清單有變才寫入，平常讀取不會寫資料庫。
	 *
	 * @return bool 清單這次有沒有變。
	 */
	private static function set_unreadable( string $option, bool $unreadable ): bool {
		if ( '' === $option || self::UNREADABLE === $option ) {
			return false;
		}
		$list = self::listed();
		if ( in_array( $option, $list, true ) === $unreadable ) {
			return false;
		}
		$list = $unreadable ? array_merge( $list, [ $option ] ) : array_values( array_diff( $list, [ $option ] ) );
		if ( [] === $list ) {
			delete_option( self::UNREADABLE );
			return true;
		}
		update_option( self::UNREADABLE, $list, true );
		return true;
	}

	/**
	 * 清掉這個請求內的快取與 log 紀錄（單元測試用）。
	 *
	 * @internal
	 */
	public static function reset_request_state(): void {
		self::$decrypted_cache = [];
		self::$failed_cache    = [];
		self::$logged          = [];
	}

	private static function master_key(): string {
		$source = defined( 'MOKSAFOWO_VAULT_KEY' ) ? (string) MOKSAFOWO_VAULT_KEY
			: ( defined( 'AUTH_KEY' ) ? (string) AUTH_KEY
			: ( defined( 'SECURE_AUTH_KEY' ) ? (string) SECURE_AUTH_KEY
			: '' ) );
		if ( '' === $source ) {
			throw new \RuntimeException( 'Vault: no master key (define AUTH_KEY in wp-config.php).' );
		}
		return hash( 'sha256', $source, true );
	}
}
