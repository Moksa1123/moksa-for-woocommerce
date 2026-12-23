<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Api;

use Moksafowo\Modules\Shared\Api\AbstractCredentialHelper;

defined( 'ABSPATH' ) || exit;

final class Helper extends AbstractCredentialHelper {

	public const BASE_SANDBOX = 'https://ccore.newebpay.com';
	public const BASE_PROD    = 'https://core.newebpay.com';

	public const PATH_MPG   = '/MPG/mpg_gateway';
	public const PATH_QUERY = '/API/QueryTradeInfo';
	public const PATH_CLOSE = '/API/CreditCard/Close';

	protected static function option_prefix(): string {
		return 'moksafowo_newebpay';
	}

	protected static function log_source(): string {
		return 'newebpay-payment';
	}

	/** 憑證沒填就不顯示，免得顧客選了才失敗。 */
	public static function has_credentials(): bool {
		return '' !== self::merchant_id() && '' !== self::hash_key() && '' !== self::hash_iv();
	}

	public static function merchant_id(): string {
		if ( self::is_sandbox() ) {
			return (string) get_option( 'moksafowo_newebpay_sandbox_merchant_id', '' );
		}
		return (string) get_option( 'moksafowo_newebpay_merchant_id', '' );
	}

	public static function hash_key(): string {
		if ( self::is_sandbox() ) {
			return (string) get_option( 'moksafowo_newebpay_sandbox_hash_key', '' );
		}
		return (string) get_option( 'moksafowo_newebpay_hash_key', '' );
	}

	public static function hash_iv(): string {
		if ( self::is_sandbox() ) {
			return (string) get_option( 'moksafowo_newebpay_sandbox_hash_iv', '' );
		}
		return (string) get_option( 'moksafowo_newebpay_hash_iv', '' );
	}

	public static function base_url(): string {
		return self::is_sandbox() ? self::BASE_SANDBOX : self::BASE_PROD;
	}

	public static function mpg_url(): string {
		return self::base_url() . self::PATH_MPG;
	}

	public static function query_url(): string {
		return self::base_url() . self::PATH_QUERY;
	}

	public static function close_url(): string {
		return self::base_url() . self::PATH_CLOSE;
	}

	public static function order_prefix(): string {
		$raw = (string) get_option( 'moksafowo_newebpay_order_prefix', '' );
		$raw = preg_replace( '/[^A-Za-z0-9]/', '', $raw ) ?? '';
		return substr( $raw, 0, 5 );
	}

	public static function generate_merchant_order_no( int $order_id ): string {
		$prefix = self::order_prefix();
		$rand   = bin2hex( random_bytes( 2 ) );
		return substr( $prefix . $order_id . 'R' . $rand, 0, 20 );
	}

	/** 重試會換單號，舊的取號代碼付款時還要對得到這張訂單。 */
	public static function remember_mtn( \WC_Order $order, string $mtn ): void {
		$order->update_meta_data( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MERCHANT_ORDER_NO, $mtn );
		$history = $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MTN_HISTORY );
		$history = is_array( $history ) ? $history : [];
		if ( ! in_array( $mtn, $history, true ) ) {
			$history[] = $mtn;
			$order->update_meta_data( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MTN_HISTORY, array_slice( $history, -20 ) );
		}
	}

	/** 不換掉目前單號，退款與查詢仍用付款那筆。 */
	public static function remember_related_mtn( \WC_Order $order, string $mtn ): void {
		$history = $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MTN_HISTORY );
		$history = is_array( $history ) ? $history : [];
		if ( ! in_array( $mtn, $history, true ) ) {
			$history[] = $mtn;
			$order->update_meta_data( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MTN_HISTORY, array_slice( $history, -20 ) );
		}
	}

	/** 這張訂單有沒有送過這個單號；沒有紀錄就是沒送過。 */
	public static function order_sent_mtn( \WC_Order $order, string $mtn ): bool {
		$history = $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MTN_HISTORY );
		return '' !== $mtn
			&& ( $mtn === (string) $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MERCHANT_ORDER_NO ) || ( is_array( $history ) && in_array( $mtn, $history, true ) ) );
	}

	/** 解析出的編號要確認那張訂單真的送過這個單號，前綴改過時才不會對錯訂單。 */
	public static function resolve_order_id( string $mtn ): ?int {
		if ( '' === $mtn ) {
			return null;
		}
		$found = \Moksafowo\Order\Lookup::by_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MERCHANT_ORDER_NO, $mtn );
		if ( null !== $found ) {
			return $found;
		}
		// 單號 = 前綴（0～5 碼）＋訂單編號＋R＋亂數；前綴可能改過，每種剝法都試。
		$cut  = strrpos( $mtn, 'R' );
		$head = false !== $cut ? substr( $mtn, 0, $cut ) : '';
		$max  = min( 5, strlen( $head ) - 1 );
		for ( $strip = 0; $strip <= $max; $strip++ ) {
			$candidate = substr( $head, $strip );
			if ( ! ctype_digit( $candidate ) || '0' === $candidate[0] ) {
				continue;
			}
			$order   = wc_get_order( (int) $candidate );
			$history = $order instanceof \WC_Order ? $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MTN_HISTORY ) : null;
			if ( is_array( $history ) && in_array( $mtn, $history, true ) ) {
				return (int) $candidate;
			}
		}

		// 沒有單號清單的訂單用目前前綴解析。
		$parsed = self::parse_order_id( $mtn );
		$order  = null !== $parsed ? wc_get_order( $parsed ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$history = $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MTN_HISTORY );
		return is_array( $history ) && ! empty( $history ) ? null : $parsed;
	}

	/** 付款成功那筆的單號，退款、請款、查詢用；顧客換分頁重付時不一定是最後送出的那個。 */
	public static function paid_mtn( \WC_Order $order ): string {
		$paid = (string) $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_PAID_MTN );
		// 續訂單可能從原訂單複製到這個值，單號裡要有自己的訂單編號才算。
		return str_contains( $paid, $order->get_id() . 'R' ) ? $paid : (string) $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_MERCHANT_ORDER_NO );
	}

	/** 藍新交易金額：查詢與退款的 Amt 要等於當初付款的金額，訂單總額改過也一樣。 */
	public static function paid_amount( \WC_Order $order ): int {
		$paid = (int) $order->get_meta( \Moksafowo\Order\Meta\Keys::NEWEBPAY_PAID_AMT );
		return $paid > 0 ? $paid : (int) ceil( (float) $order->get_total() );
	}

	public static function parse_order_id( string $merchant_order_no ): ?int {
		$prefix  = self::order_prefix();
		$without = ( '' !== $prefix && str_starts_with( $merchant_order_no, $prefix ) )
			? substr( $merchant_order_no, strlen( $prefix ) )
			: $merchant_order_no;
		if ( ! preg_match( '/^(\d+)R/', $without, $m ) ) {
			return null;
		}
		$order_id = (int) $m[1];
		return $order_id > 0 ? $order_id : null;
	}

	public static function encrypt_trade_info( array $args ): string {
		ksort( $args );
		$plain  = http_build_query( $args );
		$cipher = openssl_encrypt(
			$plain,
			'aes-256-cbc',
			self::hash_key(),
			OPENSSL_RAW_DATA,
			self::hash_iv()
		);
		if ( false === $cipher ) {
			throw new \RuntimeException( 'NewebPay AES-256-CBC encrypt failed' );
		}
		return bin2hex( $cipher );
	}

	/** $strict 只接受正確 padding 與 JSON，沒附雜湊的密文要用。 */
	public static function decrypt_trade_info( string $hex, bool $strict = false ): ?array {
		// 空金鑰也解得開，不能當成來源證明。
		if ( '' === self::hash_key() || '' === self::hash_iv() ) {
			return null;
		}
		$bin = \Moksafowo\Http\Decode::hex( $hex );
		if ( false === $bin ) {
			return null;
		}
		$plain = openssl_decrypt(
			$bin,
			'aes-256-cbc',
			self::hash_key(),
			OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
			self::hash_iv()
		);
		if ( false === $plain ) {
			return null;
		}
		$slast  = ord( substr( $plain, -1 ) );
		$slastc = chr( $slast );
		if ( $slast > 0 && $slast <= 32 && preg_match( '/' . preg_quote( $slastc, '/' ) . '{' . $slast . '}$/', $plain ) ) {
			$plain = substr( $plain, 0, -$slast );
		} elseif ( $strict ) {
			return null;
		}
		$json = json_decode( $plain, true );
		if ( is_array( $json ) ) {
			return $json;
		}
		if ( $strict ) {
			return null;
		}
		parse_str( $plain, $out );
		return is_array( $out ) ? $out : null;
	}

	public static function generate_trade_sha( string $hex_trade_info ): string {
		return strtoupper(
			hash(
				'sha256',
				'HashKey=' . self::hash_key() . '&' . $hex_trade_info . '&HashIV=' . self::hash_iv()
			)
		);
	}

	public static function verify_trade_sha( string $trade_info_hex, string $trade_sha ): bool {
		// 空金鑰也算得出簽章，所以金鑰沒填時一律驗章失敗。
		if ( '' === self::hash_key() || '' === self::hash_iv() ) {
			return false;
		}
		$expected = self::generate_trade_sha( $trade_info_hex );
		return hash_equals( $expected, strtoupper( $trade_sha ) );
	}


	public static function generate_query_check_value( array $args ): string {
		$str = http_build_query(
			[
				'Amt'             => $args['Amt'],
				'MerchantID'      => $args['MerchantID'],
				'MerchantOrderNo' => $args['MerchantOrderNo'],
			]
		);
		return strtoupper(
			hash(
				'sha256',
				'IV=' . self::hash_iv() . '&' . $str . '&Key=' . self::hash_key()
			)
		);
	}


	public static function generate_notify_check_code( array $args ): string {
		$pick = [
			'Amt'             => $args['Amt'],
			'MerchantID'      => $args['MerchantID'],
			'MerchantOrderNo' => $args['MerchantOrderNo'],
			'TradeNo'         => $args['TradeNo'],
		];
		ksort( $pick );
		$str = http_build_query( $pick );
		return strtoupper(
			hash(
				'sha256',
				'HashIV=' . self::hash_iv() . '&' . $str . '&HashKey=' . self::hash_key()
			)
		);
	}

	public static function is_sandbox(): bool {
		return 'yes' === get_option( 'moksafowo_newebpay_sandbox_enabled', 'no' );
	}
}
