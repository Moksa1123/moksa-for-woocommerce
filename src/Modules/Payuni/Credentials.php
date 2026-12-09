<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Payuni;

defined( 'ABSPATH' ) || exit;

// 讀兼容 facade — 優先 `moksafowo_payuni_*`，fallback legacy `payuni_payment_*`
final class Credentials {

	public static function test_mode_enabled(): bool {
		return (bool) wc_string_to_bool( (string) get_option( 'moksafowo_payuni_payment_testmode_enabled', 'no' ) );
	}

	public static function hashkey(): string {
		$test = self::test_mode_enabled();
		return self::read_option(
			$test ? 'moksafowo_payuni_payment_hashkey_test' : 'moksafowo_payuni_payment_hashkey',
			$test ? 'moksafowo_payuni_payment_hashkey_test' : 'moksafowo_payuni_payment_hashkey'
		);
	}

	public static function hashiv(): string {
		$test = self::test_mode_enabled();
		return self::read_option(
			$test ? 'moksafowo_payuni_payment_hashiv_test' : 'moksafowo_payuni_payment_hashiv',
			$test ? 'moksafowo_payuni_payment_hashiv_test' : 'moksafowo_payuni_payment_hashiv'
		);
	}

	public static function merchant_id(): string {
		$test = self::test_mode_enabled();
		// 一律大寫、去空白：付款請求送大寫，通知回來比對、退款與查詢也要用同一個值。
		return strtoupper(
			trim(
				self::read_option(
					$test ? 'moksafowo_payuni_payment_merchant_id_test' : 'moksafowo_payuni_payment_merchant_id',
					$test ? 'moksafowo_payuni_payment_merchant_id_test' : 'moksafowo_payuni_payment_merchant_id'
				)
			)
		);
	}

	/** 商店代號、HashKey、HashIV 都有值（金鑰解不開時會讀到空字串）。 */
	public static function complete(): bool {
		return '' !== self::merchant_id() && '' !== self::hashkey() && '' !== self::hashiv();
	}

	private static function read_option( string $new_key, string $legacy_key ): string {
		$new = get_option( $new_key );
		if ( is_string( $new ) && '' !== $new ) {
			return trim( $new );
		}
		return trim( (string) get_option( $legacy_key, '' ) );
	}
}
