<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Api;

defined( 'ABSPATH' ) || exit;

/**
 * 台灣地址拆成縣市、鄉鎮市區（順豐 regionFirst／regionSecond 必填）。
 *
 * 開頭的郵遞區號、「台灣／臺灣」先拿掉；拆不出來回 null，請使用者補完整地址，不猜。
 * 市底下以「鎮、市」結尾的區（平鎮區、前鎮區、新市區）要把後面的「區」補進來；
 * 縣底下沒有區，所以「竹北市區運路」的「區」不能吃掉。
 */
final class Address {

	/**
	 * @param string $address 完整地址。
	 * @return array{city:string,district:string,rest:string}|null
	 */
	public static function split( string $address ): ?array {
		$s = (string) preg_replace( '/\s+/u', '', $address );
		$s = (string) preg_replace( '/^\d{3,6}/', '', $s );
		$s = (string) preg_replace( '/^(台灣|臺灣)/u', '', $s );
		if ( 1 !== preg_match( '/^(.{2}?[市縣])(.{1,3}?[區鄉鎮市])(.*)$/u', $s, $m ) ) {
			return null;
		}
		if ( str_ends_with( $m[1], '市' ) && 1 === preg_match( '/[鎮市]$/u', $m[2] ) && str_starts_with( $m[3], '區' ) ) {
			return [
				'city'     => $m[1],
				'district' => $m[2] . '區',
				'rest'     => mb_substr( $m[3], 1 ),
			];
		}
		return [
			'city'     => $m[1],
			'district' => $m[2],
			'rest'     => $m[3],
		];
	}
}
