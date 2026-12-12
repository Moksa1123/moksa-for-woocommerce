<?php

declare( strict_types=1 );

namespace Moksafowo\Http;

defined( 'ABSPATH' ) || exit;

/**
 * 讀不可能帶 nonce 的請求（金流回呼、選店地圖、唯讀 GET）；回傳值不可信，由呼叫端驗證。
 * 讀的是原始請求，呼叫端不要再 wp_unslash（會吃掉簽章裡的反斜線）。結帳請用 CheckoutInput。
 */
final class Input {

	public static function get( string $key ): string {
		return self::scalar( filter_input( INPUT_GET, $key, FILTER_UNSAFE_RAW ) );
	}

	public static function post( string $key ): string {
		return self::scalar( filter_input( INPUT_POST, $key, FILTER_UNSAFE_RAW ) );
	}

	public static function cookie( string $key ): string {
		return self::scalar( filter_input( INPUT_COOKIE, $key, FILTER_UNSAFE_RAW ) );
	}

	/** 先 POST 再 GET（不含 cookie）。 */
	public static function request( string $key ): string {
		return self::has_post( $key ) ? self::post( $key ) : self::get( $key );
	}

	public static function has_get( string $key ): bool {
		return filter_has_var( INPUT_GET, $key );
	}

	public static function has_post( string $key ): bool {
		return filter_has_var( INPUT_POST, $key );
	}

	public static function all_post(): array {
		return self::all( INPUT_POST );
	}

	public static function all_get(): array {
		return self::all( INPUT_GET );
	}

	/** multipart 請求這裡是空的，要用 all_post()。 */
	public static function body(): string {
		$raw = file_get_contents( 'php://input' );
		return is_string( $raw ) ? $raw : '';
	}

	private static function all( int $type ): array {
		$data = filter_input_array( $type, FILTER_UNSAFE_RAW, false );
		if ( ! is_array( $data ) ) {
			return [];
		}
		// 缺的 key 不補 null；巢狀陣列原樣保留。
		return $data;
	}

	private static function scalar( $value ): string {
		return is_string( $value ) ? $value : '';
	}

	private function __construct() {}
}
