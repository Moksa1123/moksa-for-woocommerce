<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Sf\Api\Crypto;
use Moksafowo\Modules\Sf\Api\RouteCodes;
use Moksafowo\Modules\Sf\Tracking\Routes;
use Moksafowo\Modules\Sf\Tracking\StatusMapper;
use Moksafowo\Modules\Sf\Webhook\RoutePush;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SfApiTest.php';

/**
 * 順豐路由推送：驗簽、測試 key 不寫入、解析、狀態對應。
 */
final class SfRoutesTest extends TestCase {

	private const KEY  = 'prod-key';
	private const TEST = 'test-key';

	/** @var array<int,array<int,array<string,mixed>>> */
	private array $applied = [];

	/** @var array<int,array<int,mixed>> */
	private array $logged = [];

	private function body(): string {
		return (string) json_encode(
			[
				[
					'sfWaybillNo'    => 'SF1234567890123',
					'opCode'         => 50,
					'localTm'        => '2026-12-16 10:00:00',
					'gmt'            => 'GMT+08:00',
					'trackUniqueId'  => 'u1',
					'trackOutRemark' => '已收件',
					'trackAddr'      => '台中',
				],
				[
					'sfWaybillNo'   => 'SF1234567890123',
					'opCode'        => '80',
					'localTm'       => '2026-12-17 09:30:00',
					'trackUniqueId' => 'u2',
				],
				[ 'opCode' => '80' ],
			],
			JSON_UNESCAPED_UNICODE
		);
	}

	private function run_push( string $raw, string $sign, string $key = self::KEY, string $test_key = self::TEST ): array {
		$this->applied = [];
		$this->logged  = [];
		return RoutePush::process(
			$raw,
			$sign,
			$key,
			$test_key,
			function ( array $events ): array {
				$this->applied[] = $events;
				return [
					'updated' => 1,
					'unknown' => 0,
				];
			},
			function ( ...$args ): void {
				$this->logged[] = $args;
			}
		);
	}

	public function test_production_key_applies_events(): void {
		$raw = $this->body();
		$out = $this->run_push( $raw, Crypto::push_sign( $raw, self::KEY ) );
		$this->assertSame( 200, $out['status'] );
		$this->assertSame( 'production', $out['mode'] );
		$this->assertCount( 1, $this->applied );
		$this->assertCount( 2, $this->applied[0] );
		$this->assertSame( [ '0', '0', '1' ], array_column( $out['body']['data'], 'code' ) );
		$this->assertSame( [ 'u1', 'u2', '' ], array_column( $out['body']['data'], 'trackUniqueId' ) );
		$this->assertSame( '0', $out['body']['code'] );
	}

	public function test_test_key_is_logged_only(): void {
		$raw = $this->body();
		$out = $this->run_push( $raw, Crypto::push_sign( $raw, self::TEST ) );
		$this->assertSame( 200, $out['status'] );
		$this->assertSame( 'test', $out['mode'] );
		$this->assertSame( [], $this->applied );
	}

	public function test_bad_or_missing_sign_is_rejected_before_parsing(): void {
		$raw = $this->body();
		foreach ( [ '', 'nope', Crypto::push_sign( $raw . ' ', self::KEY ), Crypto::push_sign( $raw, 'other' ) ] as $sign ) {
			$out = $this->run_push( $raw, $sign );
			$this->assertSame( 401, $out['status'] );
			$this->assertSame( [], $this->applied );
			$this->assertTrue( (bool) ( $this->logged[0][2] ?? false ), 'rejections are logged as warnings' );
			$this->assertStringNotContainsString( 'SF1234567890123', (string) json_encode( $this->logged ), 'the body is not logged' );
		}
	}

	public function test_no_keys_configured_rejects_everything(): void {
		$raw = $this->body();
		$out = $this->run_push( $raw, Crypto::push_sign( $raw, '' ), '', '' );
		$this->assertSame( 401, $out['status'] );
		$this->assertSame( [], $this->applied );
	}

	public function test_rejections_look_the_same_whatever_the_reason(): void {
		$raw    = $this->body();
		$bodies = [
			$this->run_push( $raw, 'nope' )['body'],
			$this->run_push( $raw, Crypto::push_sign( $raw, '' ), '', '' )['body'],
			$this->run_push( '', 'nope' )['body'],
			$this->run_push( str_repeat( 'x', 300000 ), 'nope' )['body'],
		];
		foreach ( $bodies as $body ) {
			$this->assertSame( $bodies[0], $body );
		}
	}

	public function test_blocked_source_still_accepts_correctly_signed_push(): void {
		$raw           = $this->body();
		$this->applied = [];
		$this->logged  = [];
		$apply         = function ( array $events ): array {
			$this->applied[] = $events;
			return [
				'updated' => 1,
				'unknown' => 0,
			];
		};
		$log           = function ( ...$args ): void {
			$this->logged[] = $args;
		};

		$ok = RoutePush::process( $raw, Crypto::push_sign( $raw, self::KEY ), self::KEY, self::TEST, $apply, $log, true );
		$this->assertSame( 200, $ok['status'] );
		$this->assertSame( 'production', $ok['mode'] );
		$this->assertCount( 1, $this->applied, '已被鎖的來源，簽章正確的推送照樣寫進訂單' );
		$this->assertCount( 2, $this->applied[0] );

		$this->logged = [];
		$bad          = RoutePush::process( $raw, 'nope', self::KEY, self::TEST, $apply, $log, true );
		$this->assertSame( 429, $bad['status'] );
		$this->assertSame( 'rejected', $bad['mode'] );
		$this->assertCount( 1, $this->applied, '簽章錯的不寫' );
		$this->assertSame( [], $this->logged, '被鎖時拒收不記紀錄' );

		$this->assertSame( 401, RoutePush::process( $raw, 'nope', self::KEY, self::TEST, $apply, $log, false )['status'] );
	}

	public function test_rate_limit_ip_ignores_forwarded_headers(): void {
		$attacker = [
			'REMOTE_ADDR'           => '203.0.113.9',
			'HTTP_X_FORWARDED_FOR'  => '198.51.100.7',
			'HTTP_X_REAL_IP'        => '198.51.100.7',
			'HTTP_CF_CONNECTING_IP' => '198.51.100.7',
			'HTTP_CLIENT_IP'        => '198.51.100.7',
		];
		$carrier  = [ 'REMOTE_ADDR' => '198.51.100.7' ];
		$this->assertSame( '203.0.113.9', RoutePush::client_ip( $attacker ) );
		// 偽造的標頭寫誰的 IP，失敗都只算在請求方自己的 IP 上，不會用掉對方的額度。
		$this->assertNotSame( RoutePush::fail_key( RoutePush::client_ip( $attacker ) ), RoutePush::fail_key( RoutePush::client_ip( $carrier ) ) );
		$this->assertSame( '0.0.0.0', RoutePush::client_ip( [ 'HTTP_X_FORWARDED_FOR' => '198.51.100.7' ] ) );
		$this->assertSame( '0.0.0.0', RoutePush::client_ip( [ 'REMOTE_ADDR' => 'not-an-ip' ] ) );
	}

	public function test_sf_enable_flag_is_preloaded(): void {
		$this->assertContains( 'moksafowo_sf_enabled', \Moksafowo\Settings\Preload::NAMES );
	}

	public function test_signed_but_not_a_list_is_400(): void {
		$raw = '{"sfWaybillNo":"SF1"}';
		$out = $this->run_push( $raw, Crypto::push_sign( $raw, self::KEY ) );
		$this->assertSame( 400, $out['status'] );
		$this->assertSame( [], $this->applied );
	}

	public function test_apply_failure_asks_for_retry(): void {
		$raw = $this->body();
		$out = RoutePush::process(
			$raw,
			Crypto::push_sign( $raw, self::KEY ),
			self::KEY,
			'',
			static function (): array {
				throw new \RuntimeException( 'db' );
			},
			static function (): void {}
		);
		$this->assertSame( '1', $out['body']['code'] );
	}

	public function test_normalize(): void {
		$e = Routes::normalize(
			[
				'sfWaybillNo'    => 'SF1234567890123',
				'opCode'         => 50,
				'localTm'        => '2026-12-16 10:00:00',
				'gmt'            => 'GMT+08:00',
				'trackUniqueId'  => 'u1',
				'trackOutRemark' => '已收件',
			]
		);
		$this->assertNotNull( $e );
		$this->assertSame( '50', $e['code'] );
		$this->assertSame( RouteCodes::PICKED_UP, $e['status'] );
		$this->assertSame( '已收件', $e['text'] );
		$this->assertSame( strtotime( '2026-12-16T02:00:00Z' ), $e['time'] );
		$this->assertNull( Routes::normalize( [ 'opCode' => '80' ] ) );
		$this->assertNull(
			Routes::normalize(
				[
					'sfWaybillNo' => '../../x',
					'opCode'      => '80',
				]
			)
		);
		$this->assertNull( Routes::normalize( 'x' ) );
		$this->assertNull(
			Routes::normalize(
				[
					'sfWaybillNo' => 'SF1234567890123',
					'opCode'      => '<b>80</b>',
				]
			)
		);
		$this->assertNull(
			Routes::normalize(
				[
					'sfWaybillNo' => 'SF1234567890123',
					'opCode'      => '12345678901',
				]
			)
		);
		$tagged = Routes::normalize(
			[
				'sfWaybillNo'   => 'SF1234567890123',
				'opCode'        => '80',
				'trackUniqueId' => "  u2 \n",
			]
		);
		$this->assertSame( 'u2', $tagged['id'] );
	}

	public function test_time_parsing(): void {
		$this->assertSame( strtotime( '2026-12-16T10:00:00+00:00' ), Routes::time( '2026-12-16 10:00:00', 'GMT+0:00' ) );
		$this->assertSame( strtotime( '2026-12-16T10:00:00+08:00' ), Routes::time( '2026-12-16 10:00:00', '' ) );
		$this->assertSame( 0, Routes::time( 'yesterday', '' ) );
	}

	public function test_status_map(): void {
		$this->assertSame(
			[
				RouteCodes::PICKED_UP        => 'moksa-shipped',
				RouteCodes::IN_TRANSIT       => 'moksa-shipped',
				RouteCodes::OUT_FOR_DELIVERY => 'moksa-shipped',
				RouteCodes::DELIVERED        => 'completed',
			],
			StatusMapper::map( 'wc-moksa-shipped', 'wc-completed' )
		);
		$this->assertSame( [], StatusMapper::map( '', 'wc-processing' ) );
	}
}
