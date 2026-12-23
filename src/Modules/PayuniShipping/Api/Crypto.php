<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping\Api;

use Moksafowo\Modules\Payuni\Credentials;

defined( 'ABSPATH' ) || exit;

// PAYUNi 格式：bin2hex(密文 . ':::' . base64(tag))。
final class Crypto {

	public static function encrypt( array $encrypt_info ): string {
		$tag = '';
		$key = Credentials::hashkey();
		$iv  = Credentials::hashiv();
		// 金鑰沒填或解不開回空字串，PAYUNi 會拒收。
		if ( '' === $key || '' === $iv ) {
			return '';
		}
		$encrypted = openssl_encrypt( http_build_query( $encrypt_info ), 'aes-256-gcm', $key, 0, $iv, $tag );
		if ( false === $encrypted ) {
			throw new \RuntimeException( 'PAYUNi shipping AES-256-GCM encrypt failed' );
		}
		return trim( bin2hex( $encrypted . ':::' . base64_encode( $tag ) ) );
	}

	public static function decrypt( string $encrypt_str = '' ): array {
		$key = Credentials::hashkey();
		$iv  = Credentials::hashiv();
		if ( '' === $key || '' === $iv ) {
			return [];
		}
		$blob = \Moksafowo\Http\Decode::hex( $encrypt_str );
		if ( false === $blob ) {
			return [];
		}
		$sep_pos = strrpos( $blob, ':::' ); // 從右找：密文本身可能含 ':::'。
		if ( false === $sep_pos ) {
			return [];
		}
		$encrypt_data = substr( $blob, 0, $sep_pos );
		$tag          = base64_decode( substr( $blob, $sep_pos + 3 ), true );
		if ( false === $tag || \Moksafowo\Crypto\Aes::TAG_BYTES !== strlen( $tag ) ) {
			return [];
		}
		$encrypt_info = openssl_decrypt( $encrypt_data, 'aes-256-gcm', $key, 0, $iv, $tag );
		if ( false === $encrypt_info ) {
			return [];
		}
		parse_str( $encrypt_info, $encrypt_arr );
		return $encrypt_arr;
	}

	public static function hash_info( string $encrypt_str = '' ): string {
		// 金鑰沒填時任何人都算得出雜湊，回傳不可能相符的值。
		if ( '' === Credentials::hashkey() || '' === Credentials::hashiv() ) {
			return 'NO-CREDENTIALS-' . wp_generate_password( 32, false );
		}
		return strtoupper( hash( 'sha256', Credentials::hashkey() . $encrypt_str . Credentials::hashiv() ) );
	}
}
