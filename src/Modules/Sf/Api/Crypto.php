<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Api;

defined( 'ABSPATH' ) || exit;

/**
 * 順豐國際開放平台（IUOP）的報文加解密與簽章。
 *
 * 報文格式：16 字隨機英數 + 4 bytes 大端序報文長度 + 報文 + appKey，
 * PKCS7 補齊到 32 的倍數，AES-256-CBC（不再自動補齊），金鑰是 43 字 AES 密鑰補 "=" 後 Base64 解碼，
 * IV 是金鑰前 16 bytes，密文以 Base64 傳送。
 */
final class Crypto {

	private const BLOCK = 32;
	private const POOL  = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijklmnopqrstuvwxyz';

	public static function is_valid_aes_key( string $aes_key ): bool {
		if ( 43 !== strlen( $aes_key ) ) {
			return false;
		}
		$key = base64_decode( $aes_key . '=', true );
		return is_string( $key ) && 32 === strlen( $key );
	}

	/**
	 * 加密業務報文。
	 *
	 * @param string $plain   報文 JSON。
	 * @param string $aes_key 43 字 AES 密鑰。
	 * @param string $app_key appKey。
	 * @param string $random  16 字隨機前綴；空字串就自己產生（測試才指定）。
	 * @throws \RuntimeException 金鑰格式不對或加密失敗.
	 */
	public static function encrypt( string $plain, string $aes_key, string $app_key, string $random = '' ): string {
		$key  = self::key( $aes_key );
		$body = ( '' === $random ? self::random_prefix() : $random ) . pack( 'N', strlen( $plain ) ) . $plain . $app_key;
		$pad  = self::BLOCK - ( strlen( $body ) % self::BLOCK );
		$body = $body . str_repeat( chr( $pad ), $pad );

		$out = openssl_encrypt( $body, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr( $key, 0, 16 ) );
		if ( false === $out ) {
			throw new \RuntimeException( 'encrypt failed' );
		}
		return base64_encode( $out );
	}

	/**
	 * 解密回應。尾端不是自己的 appKey 就拒絕。
	 *
	 * @param string $encrypted Base64 密文。
	 * @param string $aes_key   43 字 AES 密鑰。
	 * @param string $app_key   appKey。
	 * @throws \RuntimeException 解不開或格式不對.
	 */
	public static function decrypt( string $encrypted, string $aes_key, string $app_key ): string {
		$key = self::key( $aes_key );
		$raw = base64_decode( $encrypted, true );
		if ( ! is_string( $raw ) || '' === $raw || 0 !== strlen( $raw ) % 16 ) {
			throw new \RuntimeException( 'bad ciphertext' );
		}
		$buf = openssl_decrypt( $raw, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr( $key, 0, 16 ) );
		if ( false === $buf || '' === $buf ) {
			throw new \RuntimeException( 'decrypt failed' );
		}
		$pad = ord( $buf[ strlen( $buf ) - 1 ] );
		if ( $pad < 1 || $pad > self::BLOCK || strlen( $buf ) < 20 + $pad ) {
			throw new \RuntimeException( 'bad padding' );
		}
		$body   = substr( $buf, 0, strlen( $buf ) - $pad );
		$length = unpack( 'N', substr( $body, 16, 4 ) );
		$length = is_array( $length ) ? (int) $length[1] : -1;
		if ( $length < 0 || 20 + $length > strlen( $body ) ) {
			throw new \RuntimeException( 'bad length' );
		}
		if ( ! hash_equals( $app_key, substr( $body, 20 + $length ) ) ) {
			throw new \RuntimeException( 'appKey mismatch' );
		}
		return substr( $body, 20, $length );
	}

	/** 請求簽章：四個字串照位元組排序後串起來，SHA-256 十六進位小寫。 */
	public static function signature( string $token, string $timestamp, string $nonce, string $encrypted ): string {
		$parts = [ $token, $timestamp, $nonce, $encrypted ];
		sort( $parts, SORT_STRING );
		return hash( 'sha256', implode( '', $parts ) );
	}

	/** 路由推送簽章：Base64(MD5(key + 原始 body + key))。 */
	public static function push_sign( string $raw_body, string $key ): string {
		return base64_encode( md5( $key . $raw_body . $key, true ) );
	}

	/**
	 * @throws \RuntimeException 金鑰格式不對.
	 */
	private static function key( string $aes_key ): string {
		if ( ! self::is_valid_aes_key( $aes_key ) ) {
			throw new \RuntimeException( 'bad aes key' );
		}
		return (string) base64_decode( $aes_key . '=', true );
	}

	private static function random_prefix(): string {
		$out = '';
		$max = strlen( self::POOL ) - 1;
		for ( $i = 0; $i < 16; $i++ ) {
			$out .= self::POOL[ random_int( 0, $max ) ];
		}
		return $out;
	}
}
