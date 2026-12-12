<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

defined( 'ABSPATH' ) || exit;

/** 只認手機（09 開頭 10 碼）：市話碼長不一，硬套同一條規則只會誤擋。 */
final class PhoneRule {

	private const OPTION = 'moksafowo_tw_address_phone_validate';

	public static function enabled(): bool {
		return 'yes' === get_option( self::OPTION, 'no' );
	}

	/** 洗不出合法格式時原樣回傳交給 is_valid() 擋，不把錯號碼硬掰成看起來對的。 */
	public static function normalize( string $raw ): string {
		$value = trim( $raw );
		if ( '' === $value ) {
			return '';
		}

		$value = strtr(
			$value,
			[
				'０' => '0',
				'１' => '1',
				'２' => '2',
				'３' => '3',
				'４' => '4',
				'５' => '5',
				'６' => '6',
				'７' => '7',
				'８' => '8',
				'９' => '9',
				'＋' => '+',
			]
		);

		$plus  = str_starts_with( $value, '+' );
		$value = preg_replace( '/\D+/', '', $value );
		if ( ! is_string( $value ) || '' === $value ) {
			return $raw;
		}

		if ( str_starts_with( $value, '886' ) && ( $plus || strlen( $value ) >= 12 ) ) {
			$value = '0' . substr( $value, 3 );
		}

		return $value;
	}

	public static function is_valid( string $normalized ): bool {
		return 1 === preg_match( '/^09\d{8}$/', $normalized );
	}

	/** 古典、區塊、我的帳號三條路徑共用同一句。 */
	public static function message(): string {
		return __( 'Enter a Taiwanese mobile number: 10 digits starting with 09 (for example 0912345678).', 'moksa-for-woocommerce' );
	}
}
