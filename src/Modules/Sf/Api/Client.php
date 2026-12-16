<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Api;

use Moksafowo\Http\Request;

defined( 'ABSPATH' ) || exit;

/**
 * 順豐開放平台 HTTP client：取 token、呼叫業務介面、下載面單。
 *
 * 業務介面一律 POST /openapi/api/dispatch，header 帶 appKey、token、timestamp（毫秒）、nonce、signature、msgType、lang，
 * body 是加密後的報文。回應外層 apiResultCode 是 0 才解密 apiResultData，內層 success=false 是業務退件。
 *
 * 同一組 appKey 換新 token 後舊的就失效，所以 token 整站共用一份（transient），提早 5 分鐘換；
 * 遇到 token 失效就清掉重換一次。
 */
final class Client {

	private const TIMEOUT        = 20;
	private const TOKEN_MARGIN   = 300;
	private const TOKEN_FALLBACK = 7200;
	private const PDF_MAX_BYTES  = 5242880;

	/** @var callable(string,string,array<string,string>,string,int):array{status:int,body:string} */
	private $transport;

	/** @var callable(string):(string|false) */
	private $token_get;

	/** @var callable(string,string,int):void */
	private $token_set;

	/** @var callable(string):void */
	private $token_delete;

	/** @var callable():int 毫秒時間（測試用）。 */
	private $clock_ms;

	/**
	 * @param Credentials   $credentials 應用資料。
	 * @param callable|null $transport   (method, url, headers, body, timeout) => [status, body]；連線失敗丟 \RuntimeException。
	 * @param callable|null $token_get   讀快取的 token。
	 * @param callable|null $token_set   存 token（key, token, 秒數）。
	 * @param callable|null $token_delete 清掉 token。
	 * @param callable|null $clock_ms    目前時間（毫秒）。
	 */
	public function __construct(
		private readonly Credentials $credentials,
		?callable $transport = null,
		?callable $token_get = null,
		?callable $token_set = null,
		?callable $token_delete = null,
		?callable $clock_ms = null
	) {
		$this->transport    = $transport ?? [ self::class, 'wp_transport' ];
		$this->token_get    = $token_get ?? static fn( string $key ) => get_transient( $key );
		$this->token_set    = $token_set ?? static function ( string $key, string $token, int $ttl ): void {
			set_transient( $key, $token, $ttl );
		};
		$this->token_delete = $token_delete ?? static function ( string $key ): void {
			delete_transient( $key );
		};
		$this->clock_ms     = $clock_ms ?? static fn(): int => (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * 呼叫業務介面。
	 *
	 * @param string              $msg_type 報文名稱（例 IUOP_CREATE_ORDER）。
	 * @param array<string,mixed> $body     明文報文。
	 */
	public function dispatch( string $msg_type, array $body ): Result {
		return $this->dispatch_once( $msg_type, $body, false );
	}

	/**
	 * 下載面單 PDF。不是 PDF 就回 null，不把錯誤頁當面單。
	 *
	 * @param string $url 順豐回的面單網址。
	 */
	public function download_pdf( string $url ): ?string {
		if ( ! str_starts_with( $url, 'https://' ) && ! ( ! $this->credentials->production && str_starts_with( $url, 'http://' ) ) ) {
			return null;
		}
		try {
			$resp = ( $this->transport )( 'GET', $url, [], '', 30 );
		} catch ( \RuntimeException $e ) {
			return null;
		}
		$pdf = (string) $resp['body'];
		if ( 200 !== (int) $resp['status'] || ! str_starts_with( $pdf, '%PDF-' ) || strlen( $pdf ) > self::PDF_MAX_BYTES ) {
			return null;
		}
		return $pdf;
	}

	public function token_cache_key(): string {
		return 'moksafowo_sf_token_' . md5( $this->credentials->base_url() . '|' . $this->credentials->app_key );
	}

	/**
	 * @param string              $msg_type 報文名稱。
	 * @param array<string,mixed> $body     明文報文。
	 * @param bool                $retried  token 失效已重換過一次。
	 */
	private function dispatch_once( string $msg_type, array $body, bool $retried ): Result {
		if ( ! $this->credentials->is_complete() ) {
			return Result::refused( 'config', 'SF Express API credentials are incomplete.' );
		}
		$token = $this->token( $retried );
		if ( $token instanceof Result ) {
			return $token;
		}

		$plain = (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		try {
			$encrypted = Crypto::encrypt( $plain, $this->credentials->aes_key, $this->credentials->app_key );
		} catch ( \RuntimeException $e ) {
			return Result::refused( 'config', 'SF Express AES key is not valid.' );
		}
		$timestamp = (string) ( $this->clock_ms )();
		$nonce     = wp_generate_uuid4();
		$headers   = [
			'Content-Type' => 'application/json',
			'appKey'       => $this->credentials->app_key,
			'token'        => $token,
			'timestamp'    => $timestamp,
			'nonce'        => $nonce,
			'signature'    => Crypto::signature( $token, $timestamp, $nonce, $encrypted ),
			'msgType'      => $msg_type,
			'lang'         => 'zh-HK',
		];

		try {
			$resp = ( $this->transport )( 'POST', $this->credentials->base_url() . '/openapi/api/dispatch', $headers, $encrypted, self::TIMEOUT );
		} catch ( \RuntimeException $e ) {
			return Result::unsure( 'transport', 'Could not reach SF Express or the request timed out.' );
		}
		$status = (int) $resp['status'];
		if ( $status >= 500 ) {
			return Result::unsure( 'http_' . $status, 'SF Express returned a server error.' );
		}
		$outer = json_decode( (string) $resp['body'], true );
		if ( ! is_array( $outer ) || ! array_key_exists( 'apiResultCode', $outer ) ) {
			return Result::unsure( 'http_' . $status, 'SF Express returned a response that could not be read.' );
		}
		$code    = self::scalar( $outer['apiResultCode'] );
		$message = self::scalar( $outer['apiErrorMsg'] ?? '' );
		if ( '0' !== $code ) {
			if ( ! $retried && '500' === $code && 1 === preg_match( '/token/i', $message ) ) {
				( $this->token_delete )( $this->token_cache_key() );
				return $this->dispatch_once( $msg_type, $body, true );
			}
			if ( in_array( $code, [ '500', '504' ], true ) ) {
				return Result::unsure( $code, $message );
			}
			return Result::refused( $code, $message );
		}

		$data = $outer['apiResultData'] ?? null;
		if ( is_string( $data ) ) {
			try {
				$data = json_decode( Crypto::decrypt( $data, $this->credentials->aes_key, $this->credentials->app_key ), true );
			} catch ( \RuntimeException $e ) {
				return Result::unsure( 'decrypt', 'The SF Express response could not be decrypted.' );
			}
		}
		if ( ! is_array( $data ) || ! array_key_exists( 'success', $data ) ) {
			return Result::unsure( 'format', 'SF Express returned a response that could not be read.' );
		}
		$data = map_deep( $data, [ self::class, 'clean' ] );
		if ( true !== $data['success'] && 'true' !== $data['success'] ) {
			return Result::rejected( self::scalar( $data['code'] ?? '' ), self::scalar( $data['msg'] ?? '' ) );
		}
		return Result::ok( $data['data'] ?? null );
	}

	/**
	 * 取 token；失敗回 Result。
	 *
	 * @param bool $force 不用快取，重新換一個。
	 * @return string|Result
	 */
	private function token( bool $force ) {
		$key = $this->token_cache_key();
		if ( ! $force ) {
			$cached = ( $this->token_get )( $key );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}
		$url = $this->credentials->base_url() . '/openapi/api/token?appKey=' . rawurlencode( $this->credentials->app_key )
			. '&appSecret=' . rawurlencode( $this->credentials->app_secret );
		try {
			$resp = ( $this->transport )( 'GET', $url, [], '', self::TIMEOUT );
		} catch ( \RuntimeException $e ) {
			return Result::refused( 'transport', 'Could not reach SF Express to sign in.' );
		}
		$json  = json_decode( (string) $resp['body'], true );
		$code  = is_array( $json ) ? self::scalar( $json['apiResultCode'] ?? '' ) : '';
		$token = is_array( $json ) && is_array( $json['apiResultData'] ?? null ) ? self::scalar( $json['apiResultData']['accessToken'] ?? '' ) : '';
		if ( '0' !== $code || '' === $token ) {
			$message = is_array( $json ) ? self::scalar( $json['apiErrorMsg'] ?? '' ) : '';
			return Result::refused( '' !== $code ? $code : 'http_' . (int) $resp['status'], $message );
		}
		$ttl = (int) ( $json['apiResultData']['expireIn'] ?? self::TOKEN_FALLBACK );
		$ttl = $ttl > self::TOKEN_MARGIN * 2 ? $ttl - self::TOKEN_MARGIN : self::TOKEN_MARGIN;
		( $this->token_set )( $key, $token, $ttl );
		return $token;
	}

	/**
	 * 回應裡的字串一律清掉標籤與控制字元；面單網址只留 http(s)。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	public static function clean( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		if ( 1 === preg_match( '#^https?://#i', $value ) ) {
			return esc_url_raw( $value, [ 'http', 'https' ] );
		}
		return sanitize_text_field( $value );
	}

	/**
	 * @param mixed $value 數字或字串。
	 */
	private static function scalar( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * 預設傳輸：wp_safe_remote_request（面單網址來自順豐回應，不連內網位址）。
	 * 順豐測試環境的面單主機用非標準埠，主機屬於順豐網域時只對這一次請求放行該埠。
	 *
	 * @param string               $method  GET／POST。
	 * @param string               $url     網址。
	 * @param array<string,string> $headers header。
	 * @param string               $body    原始 body。
	 * @param int                  $timeout 秒數。
	 * @return array{status:int,body:string}
	 * @throws \RuntimeException 連線失敗.
	 */
	public static function wp_transport( string $method, string $url, array $headers, string $body, int $timeout ): array {
		$args = [
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array_merge( [ 'User-Agent' => Request::user_agent() ], $headers ),
		];
		if ( 'POST' === $method ) {
			$args['body'] = $body;
		} else {
			// GET 只用來取 token 和下載面單：超過面單上限的部分不讀進記憶體。
			$args['limit_response_size'] = self::PDF_MAX_BYTES + 1;
		}
		$port  = self::sf_extra_port( $url );
		$allow = static function ( $ports ) use ( $port ) {
			$ports   = is_array( $ports ) ? $ports : [];
			$ports[] = $port;
			return $ports;
		};
		if ( $port > 0 ) {
			add_filter( 'http_allowed_safe_ports', $allow );
		}
		try {
			$resp = wp_safe_remote_request( $url, $args );
		} finally {
			if ( $port > 0 ) {
				remove_filter( 'http_allowed_safe_ports', $allow );
			}
		}
		if ( is_wp_error( $resp ) ) {
			throw new \RuntimeException( esc_html( $resp->get_error_message() ) );
		}
		return [
			'status' => (int) wp_remote_retrieve_response_code( $resp ),
			'body'   => (string) wp_remote_retrieve_body( $resp ),
		];
	}

	/**
	 * 順豐網域的網址帶了非標準埠時回傳該埠，其他情況回 0（照 WordPress 預設的安全埠）。
	 *
	 * @param string $url 網址。
	 * @return int
	 */
	public static function sf_extra_port( string $url ): int {
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port  = (int) ( $parts['port'] ?? 0 );
		if ( $port <= 0 || in_array( $port, [ 80, 443, 8080 ], true ) ) {
			return 0;
		}
		foreach ( [ 'sf-express.com', 'sf.global' ] as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return $port;
			}
		}
		return 0;
	}
}
