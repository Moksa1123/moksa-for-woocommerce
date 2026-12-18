<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Api;

use Moksafowo\Order\Meta\Keys;

use Moksafowo\Modules\Shared\Api\AbstractCredentialHelper;

defined( 'ABSPATH' ) || exit;


final class Helper extends AbstractCredentialHelper {

	protected static function option_prefix(): string {
		return 'moksafowo_newebpay_shipping';
	}

	protected static function log_source(): string {
		return 'newebpay-shipping';
	}

	/** 設定欄位與所有讀取點共用，沒存過設定時才一致。 */
	public const LGS_TYPE_DEFAULT = 'C2C';

	public static function lgs_type(): string {
		return 'B2C' === (string) get_option( 'moksafowo_newebpay_shipping_lgs_type', self::LGS_TYPE_DEFAULT ) ? 'B2C' : 'C2C';
	}

	public static function is_sandbox(): bool {
		$raw = get_option( 'moksafowo_newebpay_shipping_sandbox_enabled', null );
		if ( null === $raw ) {
			// 物流設定沒存過：跟隨藍新金流的測試模式。
			return 'yes' === get_option( 'moksafowo_newebpay_sandbox_enabled', 'no' );
		}
		return 'yes' === $raw;
	}

	public static function merchant_id(): string {
		return self::cred( 'merchant_id' );
	}

	public static function hash_key(): string {
		return self::cred( 'hash_key' );
	}

	public static function hash_iv(): string {
		return self::cred( 'hash_iv' );
	}

	/** 物流憑證沒填就沿用金流的；兩邊依物流的測試開關挑同一組，網址與憑證才一致。 */
	private static function cred( string $field ): string {
		$sandbox = self::is_sandbox() ? 'sandbox_' : '';
		$val     = (string) get_option( 'moksafowo_newebpay_shipping_' . $sandbox . $field, '' );
		if ( '' !== $val ) {
			return $val;
		}
		return (string) get_option( 'moksafowo_newebpay_' . $sandbox . $field, '' );
	}

	public static function verify_trade_sha( string $trade_info, string $trade_sha ): bool {
		// 空金鑰也算得出簽章。
		if ( '' === self::hash_key() || '' === self::hash_iv() ) {
			return false;
		}
		$expected = strtoupper( hash( 'sha256', 'HashKey=' . self::hash_key() . '&' . $trade_info . '&HashIV=' . self::hash_iv() ) );
		return hash_equals( $expected, strtoupper( $trade_sha ) );
	}

	public static function decrypt_trade_info( string $trade_info ): ?array {
		if ( '' === self::hash_key() || '' === self::hash_iv() ) {
			return null;
		}
		$bin = \Moksafowo\Http\Decode::hex( $trade_info );
		if ( false === $bin ) {
			return null;
		}
		$plain = openssl_decrypt( $bin, 'aes-256-cbc', self::hash_key(), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, self::hash_iv() );
		if ( false === $plain ) {
			return null;
		}
		// 藍新物流的回傳與通知以 32 位元組為區塊補齊（補齊值可到 32），不是 AES 的 16。
		$pad = ord( substr( $plain, -1 ) );
		if ( $pad > 0 && $pad <= 32 && strlen( $plain ) >= $pad && substr( $plain, -$pad ) === str_repeat( chr( $pad ), $pad ) ) {
			$plain = substr( $plain, 0, -$pad );
		}
		$json = json_decode( $plain, true );
		if ( is_array( $json ) ) {
			return $json;
		}
		if ( str_starts_with( ltrim( $plain ), '{' ) ) {
			return null;
		}
		// 藍新物流的回傳與通知是 JSON；萬一收到 query string 格式也照樣讀。
		parse_str( $plain, $pairs );
		return ! empty( $pairs ) ? $pairs : null;
	}


	public static function parse_order_id( string $merchant_order_no ): int {
		// 用建單時存的 MerchantOrderNo 找最準；解析字串會受前綴與位數影響。
		$ids = \Moksafowo\Order\Lookup::orders(
			[
				'limit'                            => 1,
				'return'                           => 'ids',
				'type'                             => 'shop_order',
				'status'                           => 'all',
				\Moksafowo\Order\Lookup::QUERY_VAR => [
					'key'   => Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO,
					'value' => $merchant_order_no,
				],
			]
		);
		if ( ! empty( $ids ) ) {
			return (int) $ids[0];
		}
		// 物流單號是「物流前綴＋訂單號＋R＋6 碼亂數」，跟金流前綴無關。
		$prefix = preg_replace( '/[^A-Za-z0-9]/', '', (string) get_option( 'moksafowo_newebpay_shipping_order_prefix', '' ) ) ?? '';
		$rest   = ( '' !== $prefix && str_starts_with( $merchant_order_no, $prefix ) ) ? substr( $merchant_order_no, strlen( $prefix ) ) : $merchant_order_no;
		if ( preg_match( '/^(\d+)R[0-9a-f]+$/i', $rest, $m ) ) {
			return (int) $m[1];
		}
		$external = apply_filters( 'moksafowo_newebpay_shipping_parse_order_id', null, $merchant_order_no );
		if ( null !== $external ) {
			return (int) $external;
		}
		if ( preg_match( '/(\d{6})R[a-f0-9]+/i', $merchant_order_no, $m ) ) {
			$id = (int) ltrim( $m[1], '0' );
			return $id > 0 ? $id : 0;
		}
		return 0;
	}
}
