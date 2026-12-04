<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

defined( 'ABSPATH' ) || exit;

/**
 * 台灣地址的縣市、鄉鎮市區、郵遞區號是否對得上（不碰 WordPress，單元測試直接測）。
 */
final class DistrictRule {

	/**
	 * 鄉鎮市區不屬於所選縣市回 'district'；郵遞區號開頭不是該鄉鎮市區的三碼回 'postcode'；其餘回 null。
	 * 縣市不在清單（國外地址、其他格式）或鄉鎮市區沒填時不判斷：要不要必填由各自的檢查決定。
	 *
	 * @param array<string,array<int,mixed>> $cities   各縣市代碼對應的鄉鎮市區清單（[名稱, 郵遞區號] 或名稱）。
	 * @param string                         $state    縣市代碼。
	 * @param string                         $city     鄉鎮市區名稱。
	 * @param string                         $postcode 郵遞區號。
	 */
	public static function issue( array $cities, string $state, string $city, string $postcode ): ?string {
		$city = trim( $city );
		if ( '' === $city || ! isset( $cities[ $state ] ) || ! is_array( $cities[ $state ] ) ) {
			return null;
		}
		$code = self::postcode_of( $cities[ $state ], $city );
		if ( null === $code ) {
			return 'district';
		}
		$digits = (string) preg_replace( '/\D/', '', $postcode );
		if ( '' !== $digits && '' !== $code && ! str_starts_with( $digits, $code ) ) {
			return 'postcode';
		}
		return null;
	}

	/**
	 * 鄉鎮市區在清單裡的郵遞區號；不在清單回 null，清單沒附郵遞區號回空字串。
	 *
	 * @param array<int,mixed> $districts 一個縣市的鄉鎮市區清單。
	 * @param string           $city 鄉鎮市區名稱。
	 */
	private static function postcode_of( array $districts, string $city ): ?string {
		foreach ( $districts as $item ) {
			if ( is_array( $item ) ) {
				if ( (string) ( $item[0] ?? '' ) === $city ) {
					return (string) ( $item[1] ?? '' );
				}
			} elseif ( (string) $item === $city ) {
				return '';
			}
		}
		return null;
	}
}
