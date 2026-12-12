<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

defined( 'ABSPATH' ) || exit;

// 加值中心只收數字；台灣國際格式（+886）轉回 0 開頭。
final class BuyerPhone {

	public static function digits( string $phone, int $max = 20 ): string {
		$phone  = trim( $phone );
		$digits = (string) preg_replace( '/\D/', '', $phone );
		if ( '' === $digits ) {
			return '';
		}
		if ( preg_match( '/^(?:\+|00)?\s*886/', $phone ) ) {
			$digits = '0' . ltrim( (string) preg_replace( '/^(?:00)?886/', '', $digits ), '0' );
		}
		return substr( $digits, 0, $max );
	}

	private function __construct() {}
}
