<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

defined( 'ABSPATH' ) || exit;

/** 不碰 WordPress，單元測試直接測。 */
final class DistrictRule {

	/** 回 'district'、'postcode' 或 null；縣市不在清單或鄉鎮沒填時不判斷，必填由各自的檢查決定。 */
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

	/** 不在清單回 null，清單沒附郵遞區號回空字串。 */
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
