<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * 一個請求裡會被讀很多次的設定，第一次讀完就記住結果。
 *
 * 只給「每次讀都一樣」的值用；本外掛的設定一新增、更新或刪除就整個清掉，存檔後同一請求再讀會拿到新值。
 */
final class Memo {

	/** @var array<string,mixed> */
	private static array $values = [];

	private static bool $hooked = false;

	/**
	 * @param string $name     設定名稱。
	 * @param mixed  $fallback get_option 的預設值；同一個名稱每次呼叫都要給一樣的。
	 * @return mixed
	 */
	public static function get( string $name, $fallback = false ) {
		if ( array_key_exists( $name, self::$values ) ) {
			return self::$values[ $name ];
		}
		if ( ! function_exists( 'add_action' ) ) {
			return get_option( $name, $fallback );
		}
		if ( ! self::$hooked ) {
			self::$hooked = true;
			// 切換站台或語系時，同名設定可能是別的值，一併清掉。
			foreach ( [ 'added_option', 'updated_option', 'deleted_option', 'switch_blog', 'switch_locale', 'restore_previous_locale' ] as $hook ) {
				add_action( $hook, [ self::class, 'flush' ] );
			}
		}
		self::$values[ $name ] = get_option( $name, $fallback );
		return self::$values[ $name ];
	}

	/** @param mixed $name 剛改動的設定名稱。 */
	public static function flush( $name = '' ): void {
		if ( ! is_string( $name ) || str_starts_with( $name, 'moksafowo_' ) ) {
			self::$values = [];
		}
	}

	private function __construct() {}
}
