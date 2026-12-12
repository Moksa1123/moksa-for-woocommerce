<?php

declare( strict_types=1 );

namespace Moksafowo\Http;

defined( 'ABSPATH' ) || exit;

/**
 * 讀結帳欄位。不能用 Input：區塊結帳時 WC 才把 payment_data 塞進 $_POST。
 * 每次讀都先驗該流程的 nonce，驗不過當作沒送。
 */
final class CheckoutInput {

	/** [ 欄位, nonce 動作 ]；部分第三方結帳外掛送 _wpnonce。 */
	private const FORM_NONCES = [
		[ 'woocommerce-process-checkout-nonce', 'woocommerce-process_checkout' ],
		[ '_wpnonce', 'woocommerce-process_checkout' ],
		[ 'woocommerce-pay-nonce', 'woocommerce-pay' ],
		[ '_wcsnonce', 'wcs_change_payment_method' ],
	];

	// 結帳途中 WC 建帳號並登入後舊 nonce 會失效，所以先在 prime() 驗過並記住。
	private static bool $verified = false;

	public static function prime(): void {
		self::read( '' );
	}

	public static function post( string $key ): string {
		$value = self::read( $key );
		return is_string( $value ) ? $value : '';
	}

	public static function has( string $key ): bool {
		return null !== self::read( $key );
	}

	public static function post_array( string $key ): array {
		$value = self::read( $key );
		return is_array( $value ) ? $value : [];
	}

	private static function read( string $key ) {
		$verified = self::$verified;
		if ( ! $verified ) {
			foreach ( self::FORM_NONCES as [ $field, $action ] ) {
				$nonce = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
				if ( '' !== $nonce && false !== wp_verify_nonce( $nonce, $action ) ) {
					$verified = true;
					break;
				}
			}
			// Store API 路由已驗過標頭 Nonce，這裡只確認是 Store API 請求。
			if ( ! $verified && self::is_store_api_request() ) {
				$verified = true;
			}
			self::$verified = $verified;
		}
		if ( ! $verified || '' === $key || ! isset( $_POST[ $key ] ) ) {
			return null;
		}
		return map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_text_field' );
	}

	private static function is_store_api_request(): bool {
		return StoreApi::is_request();
	}

	private function __construct() {}
}
