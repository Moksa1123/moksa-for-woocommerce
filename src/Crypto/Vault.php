<?php

declare( strict_types=1 );

namespace Moksafowo\Crypto;

use Moksafowo\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/** 金鑰 option 以 AES-256-GCM 加密。主金鑰變了就解不開：讀取回空字串，並記進 UNREADABLE 給後台通知用。 */
final class Vault {

	private const PREFIX  = 'MOWPv1:';
	private const IV_LEN  = 12;
	private const TAG_LEN = 16;

	public const UNREADABLE = 'moksafowo_vault_unreadable';

	private static array $wrapped = [];

	// 一次請求會讀同一金鑰幾十次，解一次就好。
	private static array $decrypted_cache = [];

	private static array $failed_cache = [];

	private static array $logged = [];

	public static function wrap_option( string $option_name ): void {
		if ( isset( self::$wrapped[ $option_name ] ) ) {
			return;
		}
		self::$wrapped[ $option_name ] = true;

		add_filter( "pre_update_option_{$option_name}", [ self::class, 'on_update' ], 10, 3 );
		add_filter( "option_{$option_name}", [ self::class, 'on_read' ], 10, 2 );
	}

	/** 沒有主金鑰時存明文並記 log。 */
	public static function on_update( $value, $old_value = null, $option = '' ) {
		$option = (string) $option;
		self::mark_wrapped( $option );
		if ( ! is_string( $value ) || '' === $value ) {
			// 解不開時舊值也是空字串，核心會當成沒變不寫入，所以清除要自己刪。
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
	 * 把以原文存放的值改成加密存放。
	 *
	 * @return bool 不用再處理（已加密、空白或這次加密成功）回 true；加密功能不能用或寫不進去回 false，原值不動。
	 */
	public static function seal( string $option ): bool {
		$value = self::stored( $option );
		if ( ! is_string( $value ) || '' === $value || self::looks_encrypted( $value ) ) {
			return true;
		}
		try {
			$sealed = self::encrypt( $value );
			if ( ! hash_equals( $value, self::decrypt( $sealed ) ) ) {
				return false;
			}
		} catch ( \RuntimeException $e ) {
			return false;
		}
		// 這段期間店家可能存了新的金鑰，值不同就不蓋掉。
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( $option, 'options' );
		if ( self::stored( $option ) !== $value ) {
			return false;
		}
		update_option( $option, $sealed );
		return self::stored( $option ) === $sealed;
	}

	/** 資料庫裡的原樣，不解密。 */
	private static function stored( string $option ) {
		$callback = [ self::class, 'on_read' ];
		$priority = has_filter( "option_{$option}", $callback );
		if ( false !== $priority ) {
			remove_filter( "option_{$option}", $callback, $priority );
		}
		$value = get_option( $option, '' );
		if ( false !== $priority ) {
			add_filter( "option_{$option}", $callback, $priority, 2 );
		}
		return $value;
	}

	/** 解不開回空字串（不回密文，免得被拿去驗簽）。 */
	public static function on_read( $value, $option = '' ) {
		self::mark_wrapped( (string) $option );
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
	 * 模組可以不呼叫 wrap_option，直接把 on_update／on_read 掛到 option 的 filter（這樣 hook 觸發前不必載入本類別）；
	 * 回呼跑過一次就記成有 wrap，unreadable() 才列得到。
	 */
	private static function mark_wrapped( string $option ): void {
		if ( '' !== $option ) {
			self::$wrapped[ $option ] = true;
		}
	}

	/** @return list<string> 解不開且這個請求有 wrap 的 option。 */
	public static function unreadable(): array {
		return array_values( array_filter( self::listed(), static fn( string $o ): bool => isset( self::$wrapped[ $o ] ) ) );
	}

	private static function listed(): array {
		$list = get_option( self::UNREADABLE, [] );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : [];
	}

	/** 同一 option 一天最多記一次 log。 */
	private static function should_log( string $option, bool $added ): bool {
		$key = 'moksafowo_vault_log_' . md5( $option );
		if ( ! $added && false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		return true;
	}

	/** 只重讀清單上的 option，主金鑰改回來時清單自己清掉。 */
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

	/** 清單有變才寫入；回傳有沒有變。 */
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

	/** @internal 單元測試用。 */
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
