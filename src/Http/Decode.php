<?php

declare( strict_types=1 );

namespace Moksafowo\Http;

defined( 'ABSPATH' ) || exit;

/** 格式壞掉回 false，不丟 PHP 警告。 */
final class Decode {

	public static function xml( string $xml ) {
		if ( '' === $xml ) {
			return false;
		}
		$previous = libxml_use_internal_errors( true );
		$result   = simplexml_load_string( $xml, \SimpleXMLElement::class, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $result;
	}

	public static function xml_dom( \DOMDocument $doc, string $xml ): bool {
		if ( '' === $xml ) {
			return false;
		}
		$previous = libxml_use_internal_errors( true );
		$loaded   = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return (bool) $loaded;
	}

	/** hex2bin 對奇數長度或非 hex 字元會丟警告，先驗。 */
	public static function hex( string $hex ) {
		if ( '' === $hex || 0 !== strlen( $hex ) % 2 || ! ctype_xdigit( $hex ) ) {
			return false;
		}
		return hex2bin( $hex );
	}

	private function __construct() {}
}
