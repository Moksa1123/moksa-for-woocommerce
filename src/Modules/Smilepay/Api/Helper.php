<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Smilepay\Api;

use Moksafowo\Modules\Shared\Api\AbstractCredentialHelper;

defined( 'ABSPATH' ) || exit;

final class Helper extends AbstractCredentialHelper {

	// SmilePay 金流 endpoint — sandbox / production 共用 host，由 Dcvc 區分測試/正式商家。
	public const ENDPOINT_SP_API = 'https://ssl.smse.com.tw/api/SPPayment.asp';   // 取號式（ATM / 條碼 / ibon / FamiPort）server POST。
	public const ENDPOINT_MTMK   = 'https://ssl.smse.com.tw/ezpos/mtmk_utf.asp';  // 跳轉式（信用卡 / 分期 / 銀聯）GET redirect。

	// 官方外掛內建公開測試商家（測試模式啟用時用）。可由 wp-config 常數覆寫。
	public const SANDBOX_DCVC       = '107';
	public const SANDBOX_RVG2C      = '1';
	public const SANDBOX_VERIFY_KEY = '174A02F97A95F72CE301137B3F98D128';
	public const SANDBOX_MID        = '1111';

	protected static function option_prefix(): string {
		return 'moksafowo_smilepay';
	}

	protected static function log_source(): string {
		return 'smilepay-payment';
	}

	public static function is_sandbox(): bool {
		return 'yes' === get_option( 'moksafowo_smilepay_sandbox_enabled', 'no' );
	}

	public static function dcvc(): string {
		if ( self::is_sandbox() ) {
			return defined( 'MO_SMILEPAY_SANDBOX_DCVC' ) ? (string) MO_SMILEPAY_SANDBOX_DCVC : self::SANDBOX_DCVC;
		}
		return (string) get_option( 'moksafowo_smilepay_dcvc', '' );
	}

	public static function rvg2c(): string {
		if ( self::is_sandbox() ) {
			return defined( 'MO_SMILEPAY_SANDBOX_RVG2C' ) ? (string) MO_SMILEPAY_SANDBOX_RVG2C : self::SANDBOX_RVG2C;
		}
		return (string) get_option( 'moksafowo_smilepay_rvg2c', '' );
	}

	public static function verify_key(): string {
		if ( self::is_sandbox() ) {
			return defined( 'MO_SMILEPAY_SANDBOX_VERIFY_KEY' ) ? (string) MO_SMILEPAY_SANDBOX_VERIFY_KEY : self::SANDBOX_VERIFY_KEY;
		}
		return (string) get_option( 'moksafowo_smilepay_verify_key', '' );
	}

	public static function mid(): string {
		if ( self::is_sandbox() ) {
			return defined( 'MO_SMILEPAY_SANDBOX_MID' ) ? (string) MO_SMILEPAY_SANDBOX_MID : self::SANDBOX_MID;
		}
		return (string) get_option( 'moksafowo_smilepay_mid', '' );
	}

	public static function has_credentials(): bool {
		return '' !== self::dcvc() && '' !== self::rvg2c() && '' !== self::verify_key();
	}

	/**
	 * 回呼網址上的訂單專屬 key。Mid_smilepay 只有 4 位參數碼，不足以單獨驗證來源；
	 * key 用站台密鑰簽，只知道 order_key 算不出來。
	 */
	/**
	 * 回呼網址上的訂單專屬 key。依端點分開簽：信用卡的 key 會出現在顧客看得到的轉址網址上，
	 * 不能拿去打取號類的 roturl 端點。
	 *
	 * @param \WC_Order $order    訂單。
	 * @param string    $endpoint 'roturl'（取號類，伺服器間）或 'credit'（信用卡瀏覽器返回）。
	 */
	public static function callback_key( \WC_Order $order, string $endpoint = 'roturl' ): string {
		$secret = \Moksafowo\Crypto\SiteSecret::get();
		return self::sign( $order, $endpoint, '' !== $secret ? $secret : wp_salt( 'auth' ) );
	}

	/**
	 * 回呼帶來的 key 對不對。用 wp-config salt 簽的 key 也接受：較早送出去的回呼網址帶的是那種 key。
	 */
	public static function key_matches( \WC_Order $order, string $key, string $endpoint = 'roturl' ): bool {
		if ( '' === $key ) {
			return false;
		}
		return hash_equals( self::callback_key( $order, $endpoint ), $key )
			|| hash_equals( self::sign( $order, $endpoint, wp_salt( 'auth' ) ), $key );
	}

	private static function sign( \WC_Order $order, string $endpoint, string $secret ): string {
		return substr( hash_hmac( 'sha256', 'smilepay-' . $endpoint . '|' . $order->get_id() . '|' . $order->get_order_key(), $secret ), 0, 32 );
	}

	public static function keyed_roturl( string $url, \WC_Order $order, string $endpoint = 'roturl' ): string {
		return add_query_arg( 'mfk', self::callback_key( $order, $endpoint ), $url );
	}

	public static function calc_mid_smilepay( string $mid, string $amount, string $smseid ): string {
		$r_all = substr( $smseid, -4, 4 );
		$r_all = str_pad( $r_all, 4, '9', STR_PAD_LEFT );
		$r     = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$ch = substr( $r_all, $i, 1 );
			$r .= is_numeric( $ch ) ? $ch : '9';
		}

		$str1 = str_pad( $amount, 8, '0', STR_PAD_LEFT );
		$str  = $mid . $str1 . $r;

		$odd  = 0;
		$even = 0;
		for ( $i = 0; $i < 16; $i++ ) {
			$digit = (int) substr( $str, $i, 1 );
			if ( 0 === $i % 2 ) {
				$even += $digit;
			} else {
				$odd += $digit;
			}
		}
		return (string) ( $even * 9 + $odd * 3 );
	}

	public static function big5_to_utf8( string $string ): string {
		if ( '' === $string ) {
			return '';
		}
		// SmilePay 的 UTF callback endpoint（與我方自帶的 Payment_title query param）已是 UTF-8，
		// 再丟進 Big5 解碼會雙重解碼成亂碼。只有非合法 UTF-8（= 真 Big5）才轉。
		if ( mb_check_encoding( $string, 'UTF-8' ) ) {
			return $string;
		}
		$converted = mb_convert_encoding( $string, 'UTF-8', 'BIG-5' );
		return is_string( $converted ) ? $converted : $string;
	}

	public static function build_products_summary( \WC_Order $order, int $max_len ): string {
		$parts = [];
		foreach ( $order->get_items() as $item ) {
			$parts[] = $item->get_name() . '*' . $item->get_quantity();
		}
		$joined = trim( implode( '｜', $parts ), '｜' );
		return mb_substr( $joined, 0, $max_len, 'UTF-8' );
	}
}
