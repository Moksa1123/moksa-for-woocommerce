<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayInvoice\Api;

use Moksafowo\Modules\Shared\Api\AbstractCredentialHelper;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;

defined( 'ABSPATH' ) || exit;

final class Helper extends AbstractCredentialHelper {

	public const SANDBOX_MERCHANT_ID = '2000132';
	public const SANDBOX_HASH_KEY    = 'ejCk326UnaZWKisg';
	public const SANDBOX_HASH_IV     = 'q9jcZX8Ib9LM8wYk';

	public const BASE_SANDBOX = 'https://einvoice-stage.ecpay.com.tw';
	public const BASE_PROD    = 'https://einvoice.ecpay.com.tw';

	protected static function option_prefix(): string {
		return 'moksafowo_ecpay_invoice';
	}

	protected static function log_source(): string {
		return 'ecpay-invoice';
	}

	public static function merchant_id(): string {
		if ( self::is_sandbox() ) {
			$v = (string) get_option( 'moksafowo_ecpay_invoice_sandbox_merchant_id', '' );
			return '' !== $v ? $v : self::SANDBOX_MERCHANT_ID;
		}
		return (string) get_option( 'moksafowo_ecpay_invoice_merchant_id', '' );
	}

	public static function hash_key(): string {
		if ( self::is_sandbox() ) {
			$v = (string) get_option( 'moksafowo_ecpay_invoice_sandbox_hash_key', '' );
			return '' !== $v ? $v : self::SANDBOX_HASH_KEY;
		}
		return (string) get_option( 'moksafowo_ecpay_invoice_hash_key', '' );
	}

	public static function hash_iv(): string {
		if ( self::is_sandbox() ) {
			$v = (string) get_option( 'moksafowo_ecpay_invoice_sandbox_hash_iv', '' );
			return '' !== $v ? $v : self::SANDBOX_HASH_IV;
		}
		return (string) get_option( 'moksafowo_ecpay_invoice_hash_iv', '' );
	}

	public static function base_url(): string {
		return self::is_sandbox() ? self::BASE_SANDBOX : self::BASE_PROD;
	}

	public static function endpoint( string $path ): string {
		return self::base_url() . $path;
	}

	public static function encrypt( string $plaintext ): string {
		$key        = self::hash_key();
		$iv         = self::hash_iv();
		$urlencoded = urlencode( $plaintext );
		$cipher     = openssl_encrypt( $urlencoded, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			throw new \RuntimeException( 'ECPay invoice AES encrypt failed' );
		}
		return base64_encode( $cipher );
	}

	public static function decrypt( string $b64_cipher ): string {
		$key = self::hash_key();
		$iv  = self::hash_iv();
		$raw = base64_decode( $b64_cipher, true );
		if ( false === $raw ) {
			throw new \RuntimeException( 'ECPay invoice AES decrypt: bad base64' );
		}
		$plain = openssl_decrypt( $raw, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $plain ) {
			throw new \RuntimeException( 'ECPay invoice AES decrypt failed' );
		}
		return urldecode( $plain );
	}

	public static function generate_relate_number( int $order_id ): string {
		$user_prefix = preg_replace( '/[^A-Za-z0-9]/', '', (string) get_option( 'moksafowo_ecpay_invoice_prefix', '' ) );
		$user_prefix = substr( (string) $user_prefix, 0, 5 );
		$prefix      = '' !== $user_prefix ? $user_prefix . 'INV' : 'mowpINV';
		$random      = bin2hex( random_bytes( 4 ) );
		$base        = $prefix . str_pad( (string) $order_id, 6, '0', STR_PAD_LEFT ) . 'R' . $random;
		return substr( $base, 0, 30 );
	}

	/**
	 * 綠界作廢、折讓、查詢的 InvoiceDate 只收 10 字元的 yyyy-MM-dd；存的開立時間可能帶時分秒或用斜線。
	 *
	 * @param string $issued_at 存的開立時間。
	 * @param string $fallback  讀不出日期時改用的 Y-m-d。
	 */
	public static function invoice_date( string $issued_at, string $fallback ): string {
		$date = substr( str_replace( '/', '-', trim( $issued_at ) ), 0, 10 );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return $date;
		}
		return $fallback;
	}

	public static function rq_header(): array {
		return [
			'Timestamp' => time(),
			'Revision'  => '3.0.0',
		];
	}


	public static function post( string $path, array $data ): array {
		try {
			$plain = wp_json_encode( $data );
			if ( false === $plain ) {
				return [
					'ok'      => false,
					'unclear' => false,
					'message' => 'json_encode failed',
				];
			}
			$cipher = self::encrypt( $plain );
		} catch ( \Throwable $e ) {
			self::log( 'invoice encrypt failed', [ 'message' => $e->getMessage() ] );
			return [
				'ok'      => false,
				'unclear' => false,
				'message' => $e->getMessage(),
			];
		}

		$payload = [
			'PlatformID' => '',
			'MerchantID' => self::merchant_id(),
			'RqHeader'   => self::rq_header(),
			'Data'       => $cipher,
		];

		$response = wp_safe_remote_post(
			self::endpoint( $path ),
			[
				'timeout' => 30,
				'headers' => [ 'Content-Type' => 'application/json' ],
				'body'    => wp_json_encode( $payload ),
			]
		);
		if ( is_wp_error( $response ) ) {
			self::log(
				'invoice POST wp_error',
				[
					'path' => $path,
					'msg'  => $response->get_error_message(),
				]
			);
			return [
				'ok'      => false,
				'unclear' => true,
				'message' => $response->get_error_message(),
			];
		}

		$raw = (string) wp_remote_retrieve_body( $response );
		self::log(
			'invoice POST response',
			[
				'path' => $path,
				// 回應含最多 200 張發票的買受人資料，不寫進 log。
				'raw'  => '/B2CInvoice/GetIssueList' === $path ? '(' . strlen( $raw ) . ' bytes, not logged)' : $raw,
			]
		);

		$json = json_decode( $raw, true );
		if ( ! is_array( $json ) || ! isset( $json['Data'] ) ) {
			// 外層有回 TransCode 又不是 1，或 4xx，是明確沒受理；其他的看不出有沒有處理。
			$refused = is_array( $json ) && isset( $json['TransCode'] ) && 1 !== (int) $json['TransCode'];
			$http    = (int) wp_remote_retrieve_response_code( $response );
			return [
				'ok'      => false,
				'unclear' => ! $refused && PendingAllowance::http_unclear( $http ),
				'message' => 'unexpected response shape',
				'raw'     => $raw,
			];
		}

		// 這支的 Data 實際回明文 JSON（文件寫加密）；仍要求外層 TransCode=1。
		if ( '/B2CInvoice/GetIssueList' === $path && is_array( $json['Data'] ) ) {
			$decoded = 1 === (int) ( $json['TransCode'] ?? 0 ) ? map_deep( $json['Data'], 'sanitize_text_field' ) : null;
			return [
				'ok'      => is_array( $decoded ) && 1 === (int) ( $decoded['RtnCode'] ?? 0 ),
				'message' => is_array( $decoded ) ? (string) ( $decoded['RtnMsg'] ?? '' ) : (string) ( $json['TransMsg'] ?? '' ),
				'data'    => is_array( $decoded ) ? $decoded : [],
			];
		}

		try {
			$plain_data = self::decrypt( (string) $json['Data'] );
		} catch ( \Throwable $e ) {
			return [
				'ok'      => false,
				'unclear' => true,
				'message' => $e->getMessage(),
				'raw'     => $raw,
			];
		}

		$decoded = json_decode( $plain_data, true );
		if ( ! is_array( $decoded ) ) {
			return [
				'ok'      => false,
				'unclear' => true,
				'message' => 'decoded data not array',
				'raw'     => $plain_data,
			];
		}

		$rtn_code = (int) ( $decoded['RtnCode'] ?? 0 );
		return [
			'ok'      => 1 === $rtn_code,
			'unclear' => ! isset( $decoded['RtnCode'] ),
			'message' => (string) ( $decoded['RtnMsg'] ?? '' ),
			'data'    => $decoded,
		];
	}


	public static function check_barcode( string $barcode ): array {
		if ( '' === $barcode ) {
			return [
				'ok'      => false,
				'exists'  => false,
				'code'    => '1040',
				'message' => __( 'Please enter a mobile barcode.', 'moksa-for-woocommerce' ),
			];
		}
		if ( ! preg_match( '#^/[0-9a-zA-Z+\-.]{7}$#', $barcode ) ) {
			return [
				'ok'      => false,
				'exists'  => false,
				'code'    => '1041',
				'message' => __( 'Invalid mobile barcode. It must start with / followed by 7 letters, digits, +, - or . characters.', 'moksa-for-woocommerce' ),
			];
		}

		$result = self::post(
			'/B2CInvoice/CheckBarcode',
			[
				'MerchantID' => self::merchant_id(),
				'BarCode'    => $barcode,
			]
		);

		// 9000001: MoF API under maintenance; pass through so orders are not blocked.
		$inner_code = (int) ( $result['data']['RtnCode'] ?? 0 );
		if ( 9000001 === $inner_code ) {
			self::log( 'CheckBarcode MoF under maintenance — skipping validation', [ 'barcode' => $barcode ] );
			return [
				'ok'      => true,
				'exists'  => true,
				'code'    => '1042',
				'message' => __( 'The Ministry of Finance system is under maintenance, so the carrier was not verified.', 'moksa-for-woocommerce' ),
			];
		}

		if ( ! $result['ok'] ) {
			return [
				'ok'      => false,
				'exists'  => false,
				'code'    => '1049',
				'message' => $result['message'] ?? __( 'Verification failed.', 'moksa-for-woocommerce' ),
			];
		}

		$is_exist = (string) ( $result['data']['IsExist'] ?? '' );
		if ( 'Y' !== $is_exist ) {
			return [
				'ok'      => true,
				'exists'  => false,
				'code'    => '1043',
				'message' => __( 'That mobile barcode does not exist. Please check it and try again.', 'moksa-for-woocommerce' ),
			];
		}

		return [
			'ok'      => true,
			'exists'  => true,
			'code'    => '1',
			'message' => '',
		];
	}


	public static function check_love_code( string $love_code ): array {
		if ( '' === $love_code ) {
			return [
				'ok'      => false,
				'exists'  => false,
				'code'    => '1020',
				'message' => __( 'Please enter a love code.', 'moksa-for-woocommerce' ),
			];
		}
		if ( ! preg_match( '#^([xX][0-9]{2,6}|[0-9]{3,7})$#', $love_code ) ) {
			return [
				'ok'      => false,
				'exists'  => false,
				'code'    => '1021',
				'message' => __( 'Invalid love code. It must be 3 to 7 digits, or an X followed by 2 to 6 digits.', 'moksa-for-woocommerce' ),
			];
		}

		$result = self::post(
			'/B2CInvoice/CheckLoveCode',
			[
				'MerchantID' => self::merchant_id(),
				'LoveCode'   => $love_code,
			]
		);

		$inner_code = (int) ( $result['data']['RtnCode'] ?? 0 );
		if ( 9000001 === $inner_code ) {
			self::log( 'CheckLoveCode MoF under maintenance — skipping validation', [ 'love_code' => $love_code ] );
			return [
				'ok'      => true,
				'exists'  => true,
				'code'    => '1022',
				'message' => __( 'The Ministry of Finance system is under maintenance, so the love code was not verified.', 'moksa-for-woocommerce' ),
			];
		}

		if ( ! $result['ok'] ) {
			return [
				'ok'      => false,
				'exists'  => false,
				'code'    => '1029',
				'message' => $result['message'] ?? __( 'Verification failed.', 'moksa-for-woocommerce' ),
			];
		}

		$is_exist = (string) ( $result['data']['IsExist'] ?? '' );
		if ( 'Y' !== $is_exist ) {
			return [
				'ok'      => true,
				'exists'  => false,
				'code'    => '1023',
				'message' => __( 'That love code does not exist. Please check it and try again.', 'moksa-for-woocommerce' ),
			];
		}

		return [
			'ok'      => true,
			'exists'  => true,
			'code'    => '1',
			'message' => '',
		];
	}
}
