<?php

declare( strict_types=1 );

namespace Moksafowo\Order;

defined( 'ABSPATH' ) || exit;

/** 訂單備註：第一行是事件，下面列查問題用的欄位（log 預設沒開，備註常是唯一線索）。 */
final class Note {

	public static function build( string $headline, array $details = [] ): string {
		$out = esc_html( $headline );
		foreach ( $details as $label => $value ) {
			$value = trim( (string) $value );
			if ( '' === $value ) {
				continue;
			}
			/* translators: 1: field label, 2: value */
			$out .= '<br>' . esc_html( sprintf( __( '%1$s: %2$s', 'moksa-for-woocommerce' ), $label, $value ) );
		}
		return $out;
	}

	private function __construct() {}
}
