<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayShipping\Api;

use Moksafowo\Modules\Shared\Api\AbstractCredentialHelper;

defined( 'ABSPATH' ) || exit;

final class Helper extends AbstractCredentialHelper {

	// 測試與正式同一個 host，靠 Dcvc 區分。
	public const ENDPOINT_SP_API            = 'https://ssl.smse.com.tw/api/SPPayment.asp';        // 主 step 1 取序號
	public const ENDPOINT_C2C_API           = 'https://ssl.smse.com.tw/api/C2CPayment.asp';       // C2C 超商取貨付款 confirm
	public const ENDPOINT_C2CU_API          = 'https://ssl.smse.com.tw/api/C2CPaymentU.asp';      // C2C 超商純取貨 confirm
	public const ENDPOINT_B2C_API           = 'https://ssl.smse.com.tw/api/B2CPayment.asp';       // B2C 超商 confirm
	public const ENDPOINT_TCAT_GET_TRACKNUM = 'https://ssl.smse.com.tw/api/ezcatGetTrackNum.asp';
	public const ENDPOINT_TCAT_PRINT        = 'https://ssl.smse.com.tw/api/ezcatPrintDelivery.asp';
	public const ENDPOINT_B2C_PRINT         = 'https://ssl.smse.com.tw/api/B2C_MultiplePrint.asp';
	public const ENDPOINT_C2B_PRINT         = 'https://ssl.smse.com.tw/api/C2BPayment.asp';
	public const ENDPOINT_LOGISTIC_EMAP     = 'https://ssl.smse.com.tw/api/LogisticsEmap.asp';
	public const ENDPOINT_MTMK              = 'https://ssl.smse.com.tw/ezpos/mtmk_utf.asp';        // 不用，留作參考

	protected static function option_prefix(): string {
		return 'moksafowo_smilepay_shipping';
	}

	protected static function log_source(): string {
		return 'smilepay-shipping';
	}

	/** 共用基底預設是 yes，沒存過設定的站會被誤判成測試模式。 */
	public static function is_sandbox(): bool {
		return 'yes' === get_option( 'moksafowo_smilepay_shipping_sandbox_enabled', 'no' );
	}

	// 測試模式讀商家自己向速買配申請的測試帳號；沒有公開測試帳號。
	public static function dcvc(): string {
		return self::credential( 'dcvc' );
	}

	public static function rvg2c(): string {
		return self::credential( 'rvg2c' );
	}

	private static function credential( string $key ): string {
		$prefix = self::is_sandbox() ? 'moksafowo_smilepay_shipping_sandbox_' : 'moksafowo_smilepay_shipping_';
		return trim( (string) get_option( $prefix . $key, '' ) );
	}

	public static function has_credentials(): bool {
		return '' !== self::dcvc() && '' !== self::rvg2c() && '' !== self::verify_key();
	}

	/** 測試模式打開但測試帳號沒填齊：結帳頁不出現這家的物流方式、不建物流單，後台顯示提示。 */
	public static function sandbox_missing(): bool {
		return self::is_sandbox() && ! self::has_credentials();
	}

	/** 貨態通知不帶密鑰，只能靠回呼網址上的每單 key 驗來源。 */
	public static function callback_key( \WC_Order $order ): string {
		$secret = \Moksafowo\Crypto\SiteSecret::get();
		return self::sign( $order, '' !== $secret ? $secret : wp_salt( 'auth' ) );
	}

	/** 也接受 wp-config salt 簽的 key（較早建立的物流單用那種）。 */
	public static function key_matches( \WC_Order $order, string $key ): bool {
		if ( '' === $key ) {
			return false;
		}
		return hash_equals( self::callback_key( $order ), $key )
			|| hash_equals( self::sign( $order, wp_salt( 'auth' ) ), $key );
	}

	private static function sign( \WC_Order $order, string $secret ): string {
		return substr( hash_hmac( 'sha256', 'smilepay-shipping-roturl|' . $order->get_id() . '|' . $order->get_order_key(), $secret ), 0, 32 );
	}

	public static function keyed_roturl( \WC_Order $order ): string {
		return add_query_arg( 'mfk', self::callback_key( $order ), home_url( '/wc-api/moksafowo_smilepay_shipping_status' ) );
	}

	public static function verify_key(): string {
		return self::credential( 'verify_key' );
	}

	public static function smseid(): string {
		return (string) get_option( 'moksafowo_smilepay_shipping_smseid', '' );
	}

	public static function cvs_service_type(): string {
		return 'B2C' === get_option( 'moksafowo_smilepay_shipping_cvs_service_type', 'C2C' ) ? 'B2C' : 'C2C';
	}


	public static function sender_info(): array {
		return [
			'name'    => trim( (string) get_option( 'moksafowo_smilepay_shipping_sender_name', '' ) ),
			'phone'   => trim( (string) get_option( 'moksafowo_smilepay_shipping_sender_phone', '' ) ),
			'email'   => trim( (string) get_option( 'moksafowo_smilepay_shipping_sender_email', '' ) ),
			'address' => trim( (string) get_option( 'moksafowo_smilepay_shipping_sender_address', '' ) ),
		];
	}
}
