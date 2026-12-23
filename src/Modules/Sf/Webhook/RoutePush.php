<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Webhook;

use Moksafowo\Modules\CustomerService\RateLimit;
use Moksafowo\Modules\Sf\Api\Crypto;
use Moksafowo\Modules\Sf\Config;
use Moksafowo\Modules\Sf\Tracking\Routes;

defined( 'ABSPATH' ) || exit;

/**
 * 順豐路由推送接收端：`/?wc-api=moksafowo_sf_route`。
 *
 * 商家自己向順豐登記這個網址，或由前面的系統把順豐的推送整包原樣（含 header sign）轉過來，處理方式一樣。
 * 一律先驗 sign（Base64(MD5(key + 原始 body + key))），驗過才解析內容、才碰訂單：
 * 生產 key 對 → 寫進訂單；測試 key 對 → 只記紀錄、回成功，不寫貨況；都不對 → 401，只記時間與原因。
 */
final class RoutePush {

	public const API = \Moksafowo\Modules\Sf\Module::PUSH_API;

	private const MAX_BYTES = 262144;
	private const MAX_ITEMS = 50;

	/**
	 * 同一個 IP 驗簽失敗達上限後，這段時間內驗簽失敗的請求直接回 429、不再記紀錄。
	 * 驗簽正確的照樣處理：主機前面有代理時 REMOTE_ADDR 可能大家共用，不能讓亂打的請求把順豐的推送鎖住。
	 */
	private const FAIL_LIMIT  = 20;
	private const FAIL_WINDOW = 600;

	public static function handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			self::reply( 405, self::error( 405, 'method not allowed', 'rejected' )['body'] );
		}
		$remote   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$fail_key = self::fail_key( self::client_ip( [ 'REMOTE_ADDR' => $remote ] ) );
		$length   = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : 0;
		if ( $length > self::MAX_BYTES ) {
			self::reply( 413, self::error( 413, 'request too large', 'rejected' )['body'] );
		}
		$blocked = (int) get_transient( $fail_key ) >= self::FAIL_LIMIT;
		$raw     = self::read_body();
		$sign    = isset( $_SERVER['HTTP_SIGN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SIGN'] ) ) : '';
		$out     = self::process( $raw, $sign, self::key( Config::OPT_PUSH_KEY ), self::key( Config::OPT_PUSH_TEST_KEY ), [ Routes::class, 'dispatch_to_orders' ], null, $blocked );
		if ( 'rejected' === $out['mode'] && ! $blocked ) {
			RateLimit::take( $fail_key, self::FAIL_LIMIT, self::FAIL_WINDOW );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'SF Express' );
		}
		self::reply( $out['status'], $out['body'] );
	}

	/** 最多讀 MAX_BYTES + 1 個位元組；沒有 Content-Length 的請求也不會整包讀進記憶體。 */
	private static function read_body(): string {
		$raw = file_get_contents( 'php://input', false, null, 0, self::MAX_BYTES + 1 );
		return is_string( $raw ) ? $raw : '';
	}

	/**
	 * 限流只認 REMOTE_ADDR。X-Forwarded-For 這類標頭請求方可以自己填，拿來算額度會被冒用別人的 IP；
	 * 站台在代理後面時，由主機或 WordPress 的設定把 REMOTE_ADDR 改成真實 IP。
	 *
	 * @param array<string,mixed> $server $_SERVER。
	 */
	public static function client_ip( array $server ): string {
		$ip = isset( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] ) ? trim( $server['REMOTE_ADDR'] ) : '';
		return ( '' !== $ip && filter_var( $ip, FILTER_VALIDATE_IP ) ) ? $ip : '0.0.0.0';
	}

	public static function fail_key( string $ip ): string {
		return 'moksafowo_sf_push_fail_' . md5( $ip );
	}

	/**
	 * 驗簽、解析、分派。不碰全域變數，單元測試直接測。
	 *
	 * @param string        $raw      原始 body。
	 * @param string        $sign     header sign。
	 * @param string        $key      生產 Sign key。
	 * @param string        $test_key 測試 Sign key。
	 * @param callable      $apply    (events) => stats，寫進訂單。
	 * @param callable|null $log      (message, context, warning) 記錄；預設 Config::log。
	 * @param bool          $blocked  來源已達驗簽失敗上限：失敗時回 429、不記紀錄；驗簽正確照常處理。
	 * @return array{status:int,body:array<string,mixed>,mode:string}
	 */
	public static function process( string $raw, string $sign, string $key, string $test_key, callable $apply, ?callable $log = null, bool $blocked = false ): array {
		$log    = $log ?? [ Config::class, 'log' ];
		$reject = static function ( string $reason, array $context ) use ( $log, $blocked ): array {
			if ( $blocked ) {
				return self::error( 429, 'too many requests', 'rejected' );
			}
			$log( $reason, $context, true );
			return self::error( 401, 'unauthorized', 'rejected' );
		};
		if ( '' === $key && '' === $test_key ) {
			return $reject( 'route push rejected: no sign key configured', [] );
		}
		if ( '' === $raw || strlen( $raw ) > self::MAX_BYTES || '' === $sign ) {
			return $reject( 'route push rejected: empty or oversized request', [ 'bytes' => strlen( $raw ) ] );
		}
		$mode = '';
		if ( '' !== $key && hash_equals( Crypto::push_sign( $raw, $key ), $sign ) ) {
			$mode = 'production';
		} elseif ( '' !== $test_key && hash_equals( Crypto::push_sign( $raw, $test_key ), $sign ) ) {
			$mode = 'test';
		}
		if ( '' === $mode ) {
			return $reject( 'route push rejected: sign mismatch', [ 'bytes' => strlen( $raw ) ] );
		}

		$items = json_decode( $raw, true );
		if ( ! is_array( $items ) || ! array_is_list( $items ) || count( $items ) > self::MAX_ITEMS ) {
			return self::error( 400, 'body must be a JSON array', $mode );
		}
		if ( count( $items ) > 20 ) {
			$log( 'route push has more than 20 items', [ 'count' => count( $items ) ], true );
		}

		$events = [];
		$data   = [];
		foreach ( $items as $item ) {
			$e      = Routes::normalize( $item );
			$data[] = [
				'code'          => null === $e ? '1' : '0',
				'msg'           => null === $e ? 'missing sfWaybillNo or opCode' : '',
				'trackUniqueId' => is_array( $item ) && is_scalar( $item['trackUniqueId'] ?? null ) ? sanitize_text_field( (string) $item['trackUniqueId'] ) : '',
				'sfWaybillNo'   => is_array( $item ) && is_scalar( $item['sfWaybillNo'] ?? null ) ? sanitize_text_field( (string) $item['sfWaybillNo'] ) : '',
			];
			if ( null !== $e ) {
				$events[] = $e;
			}
		}

		if ( 'test' === $mode ) {
			$log( 'route push signed with the test key: recorded only', [ 'count' => count( $events ) ] );
		} else {
			try {
				$stats = $apply( $events );
			} catch ( \Throwable $e ) {
				// 回失敗讓順豐重送；去重靠 trackUniqueId，重送不會重複寫。
				$log( 'route push could not be saved', [ 'error' => get_class( $e ) ], true );
				return self::error( 200, 'temporary failure', $mode );
			}
			$log(
				'route push',
				[
					'count'   => count( $events ),
					'updated' => (int) ( $stats['updated'] ?? 0 ),
					'unknown' => (int) ( $stats['unknown'] ?? 0 ),
				]
			);
		}
		return [
			'status' => 200,
			'body'   => [
				'code' => '0',
				'msg'  => '',
				'data' => $data,
			],
			'mode'   => $mode,
		];
	}

	private static function key( string $option ): string {
		$value = get_option( $option, '' );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * @return array{status:int,body:array<string,mixed>,mode:string}
	 */
	private static function error( int $status, string $msg, string $mode ): array {
		return [
			'status' => $status,
			'body'   => [
				'code' => '1',
				'msg'  => $msg,
				'data' => null,
			],
			'mode'   => $mode,
		];
	}

	/**
	 * @param int                 $status HTTP 狀態。
	 * @param array<string,mixed> $body   回應內容。
	 */
	private static function reply( int $status, array $body ): void {
		nocache_headers();
		wp_send_json( $body, $status );
	}

	private function __construct() {}
}
