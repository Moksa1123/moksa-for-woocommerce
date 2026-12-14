<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use Moksafowo\Modules\Ktj\Emails\EmailTrackingProvider;
use Moksafowo\Modules\Ktj\Rest\OrderField;
use Moksafowo\Modules\Ktj\Shipment;
use Moksafowo\Modules\Ktj\Support\Bln;
use Moksafowo\Modules\Ktj\Support\View;
use Moksafowo\Modules\Ktj\Tracking\Parser;
use PHPUnit\Framework\TestCase;

final class KtjTest extends TestCase {

	private const NOW = 1765434600;

	private const NONE = [
		'bln'         => '',
		'temperature' => '',
		'status'      => '',
		'created_at'  => '',
	];

	private const ACTIVE = [
		'bln'         => '89000000001',
		'temperature' => '1',
		'status'      => 'created',
		'created_at'  => '2026-12-11T06:30:00Z',
	];

	public function test_ambient_number_is_eleven_digits(): void {
		self::assertTrue( Bln::is_valid( '89000000000', '1' ) );
		self::assertFalse( Bln::is_valid( '8900000000', '1' ) );
		self::assertFalse( Bln::is_valid( '890000000001', '1' ) );
		self::assertFalse( Bln::is_valid( '8900000000A', '1' ) );
	}

	public function test_cold_number_uses_mod_7_check_digit(): void {
		// 規格書 1.3.1 的例子：667000000 / 7 餘 2。
		self::assertSame( '2', Bln::cold_check_digit( '667000000' ) );
		self::assertTrue( Bln::is_valid( '6670000002', '2' ) );
		self::assertTrue( Bln::is_valid( '6670000002', '3' ) );
		self::assertFalse( Bln::is_valid( '6670000003', '3' ) );
		self::assertFalse( Bln::is_valid( '66700000021', '3' ) );
		// 規格書低溫貨況範例的單號。
		self::assertTrue( Bln::is_valid( '6972260341', '2' ) );
	}

	public function test_unknown_temperature_is_rejected(): void {
		self::assertFalse( Bln::is_valid( '89000000000', '4' ) );
		self::assertFalse( Bln::is_valid( '89000000000', '' ) );
	}

	public function test_create_with_all_fields(): void {
		$r = Shipment::validate(
			[
				'bln'         => '89000000001',
				'temperature' => '1',
				'status'      => 'created',
				'created_at'  => '2026-12-11T14:30:00+08:00',
				'ship_date'   => '20261211',
				'con'         => 'SO2612110001',
				'pieces'      => 2,
			],
			self::NONE,
			self::NOW
		);
		self::assertTrue( $r['ok'] );
		self::assertSame( 'create', $r['action'] );
		self::assertSame( '2026-12-11T06:30:00Z', $r['data']['created_at'] );
		self::assertSame( '20261211', $r['data']['ship_date'] );
		self::assertSame( 2, $r['data']['pieces'] );
	}

	public function test_created_at_defaults_to_now(): void {
		$r = Shipment::validate(
			[
				'bln'         => '6670000002',
				'temperature' => '3',
				'status'      => 'created',
			],
			self::NONE,
			self::NOW
		);
		self::assertTrue( $r['ok'] );
		self::assertSame( gmdate( 'Y-m-d\TH:i:s\Z', self::NOW ), $r['data']['created_at'] );
	}

	public function test_created_at_without_time_zone_is_rejected(): void {
		$r = Shipment::validate(
			[
				'bln'         => '89000000001',
				'temperature' => '1',
				'status'      => 'created',
				'created_at'  => '2026-12-11 14:30:00',
			],
			self::NONE,
			self::NOW
		);
		self::assertFalse( $r['ok'] );
		self::assertSame( 'moksafowo_ktj_invalid_created_at', $r['code'] );
	}

	public function test_bad_fields_are_rejected(): void {
		$base  = [
			'bln'         => '89000000001',
			'temperature' => '1',
			'status'      => 'created',
		];
		$cases = [
			'moksafowo_ktj_invalid_status'      => [ 'status' => 'done' ],
			'moksafowo_ktj_invalid_temperature' => [ 'temperature' => 1 ],
			'moksafowo_ktj_invalid_bln'         => [ 'bln' => '123' ],
			'moksafowo_ktj_invalid_ship_date'   => [ 'ship_date' => '20261340' ],
			'moksafowo_ktj_invalid_con'         => [ 'con' => 'SO20261211001' ],
			'moksafowo_ktj_invalid_pieces'      => [ 'pieces' => 1000 ],
		];
		foreach ( $cases as $code => $override ) {
			$r = Shipment::validate( array_merge( $base, $override ), self::NONE, self::NOW );
			self::assertFalse( $r['ok'], $code );
			self::assertSame( $code, $r['code'] );
		}
		self::assertFalse( Shipment::validate( 'x', self::NONE, self::NOW )['ok'] );
	}

	public function test_cold_con_is_at_most_ten(): void {
		$r = Shipment::validate(
			[
				'bln'         => '6670000002',
				'temperature' => '2',
				'status'      => 'created',
				'con'         => 'ABCDEFGHIJK',
			],
			self::NONE,
			self::NOW
		);
		self::assertSame( 'moksafowo_ktj_invalid_con', $r['code'] );
	}

	public function test_same_number_again_is_an_update(): void {
		$r = Shipment::validate(
			[
				'bln'         => '89000000001',
				'temperature' => '1',
				'status'      => 'created',
				'pieces'      => '3',
			],
			self::ACTIVE,
			self::NOW
		);
		self::assertTrue( $r['ok'] );
		self::assertSame( 'update', $r['action'] );
		self::assertArrayNotHasKey( 'created_at', $r['data'] );
		self::assertSame( 3, $r['data']['pieces'] );
	}

	public function test_different_number_needs_void_first(): void {
		$r = Shipment::validate(
			[
				'bln'         => '89000000002',
				'temperature' => '1',
				'status'      => 'created',
			],
			self::ACTIVE,
			self::NOW
		);
		self::assertFalse( $r['ok'] );
		self::assertSame( 'moksafowo_ktj_bln_exists', $r['code'] );
		self::assertSame( 409, $r['http'] );
	}

	public function test_void_without_number_is_rejected(): void {
		foreach ( [ self::ACTIVE, self::NONE ] as $current ) {
			$r = Shipment::validate( [ 'status' => 'voided' ], $current, self::NOW );
			self::assertFalse( $r['ok'] );
			self::assertSame( 'moksafowo_ktj_invalid_bln', $r['code'] );
			self::assertSame( 400, $r['http'] );
		}
	}

	public function test_void(): void {
		self::assertSame(
			'void',
			Shipment::validate(
				[
					'status' => 'voided',
					'bln'    => '89000000001',
				],
				self::ACTIVE,
				self::NOW
			)['action']
		);
		// 已作廢（沒有有效單號）時再收到同一張的作廢：重送的請求，什麼都不做。
		self::assertSame(
			'noop',
			Shipment::validate(
				[
					'status' => 'voided',
					'bln'    => '89000000001',
				],
				self::NONE,
				self::NOW
			)['action']
		);
		$r = Shipment::validate(
			[
				'status' => 'voided',
				'bln'    => '89000000009',
			],
			self::ACTIVE,
			self::NOW
		);
		self::assertSame( 'moksafowo_ktj_bln_mismatch', $r['code'] );
		self::assertSame( 409, $r['http'] );
	}

	public function test_meta_data_with_module_keys_is_blocked(): void {
		self::assertSame(
			'_moksafowo_ktj_bln',
			OrderField::blocked_meta_key(
				[
					[
						'key'   => '_moksafowo_ktj_bln',
						'value' => '1',
					],
				]
			)
		);
		self::assertSame(
			'_MOKSAFOWO_KTJ_status',
			OrderField::blocked_meta_key(
				[
					[
						'key'   => 'erp_ref',
						'value' => '1',
					],
					[
						'key'   => '_MOKSAFOWO_KTJ_status',
						'value' => 'x',
					],
				]
			)
		);
		self::assertSame(
			'',
			OrderField::blocked_meta_key(
				[
					[
						'key'   => 'erp_ref',
						'value' => '1',
					],
				]
			)
		);
		self::assertSame( '', OrderField::blocked_meta_key( null ) );
	}

	public function test_parse_ambient_example(): void {
		$body   = json_decode( '{"Status":"1","Result":[{"BLN":"40327603580","CargoTracing":[{"BLN":"40327603580","Station":"竹南","Date":"20260817","Time":"132341","StatusCode":"49","Status":"貨件已到發貨站所","StatusCodeType":1,"StationId":"7307"}]},{"BLN":"40338575106","CargoTracing":[]}],"Error":""}', true );
		$latest = Parser::latest( $body, false );
		self::assertSame( '49', $latest['40327603580']['code'] );
		self::assertSame( '竹南', $latest['40327603580']['station'] );
		self::assertSame( '2026-08-17T05:23:41Z', $latest['40327603580']['time'] );
		self::assertSame( Parser::TYPE_FORWARD, $latest['40327603580']['type'] );
		self::assertFalse( $latest['40327603580']['final'] );
		self::assertArrayHasKey( '40338575106', $latest );
		self::assertNull( $latest['40338575106'] );
	}

	public function test_parse_cold_example_picks_latest_and_final(): void {
		$body   = json_decode( '{"Status":"1","Result":[{"BLN":"6972260341","CargoTracing":[{"BLN":"6972260341","Station":"新竹","Date":"20260813","Time":"111722","StatusCode":"91","Status":"配達"},{"BLN":"6972260341","Station":"新竹","Date":"20260813","Time":"081030","StatusCode":"73","Status":"配貨攜出"},{"BLN":"6972260341","Station":"觀音","Date":"20260811","Time":"215159","StatusCode":"22","Status":"貨件發送受付"}]}],"Error":""}', true );
		$latest = Parser::latest( $body, true );
		self::assertSame( '91', $latest['6972260341']['code'] );
		self::assertSame( Parser::TYPE_COLD, $latest['6972260341']['type'] );
		self::assertTrue( $latest['6972260341']['final'] );
		self::assertTrue( $latest['6972260341']['delivered'] );
	}

	public function test_parse_reverse_logistics_type(): void {
		$body   = [
			'Status' => '1',
			'Result' => [
				[
					'BLN'          => '40557942720',
					'CargoTracing' => [
						[
							'Date'           => '20260801',
							'Time'           => '090000',
							'StatusCode'     => 'D1',
							'Status'         => '未派車',
							'StatusCodeType' => 2,
						],
						[
							'Date'           => '20260802',
							'Time'           => '090000',
							'StatusCode'     => 'C1',
							'Status'         => '配達結案',
							'StatusCodeType' => 2,
						],
					],
				],
			],
		];
		$latest = Parser::latest( $body, false );
		self::assertSame( Parser::TYPE_REVERSE, $latest['40557942720']['type'] );
		self::assertTrue( $latest['40557942720']['final'] );
	}

	public function test_status_tables(): void {
		self::assertSame( Parser::DELIVERED, Parser::status( Parser::TYPE_FORWARD, '02' ) );
		self::assertSame( Parser::RETURNED, Parser::status( Parser::TYPE_FORWARD, '77' ) );
		self::assertSame( Parser::RETURNING, Parser::status( Parser::TYPE_FORWARD, '53' ) );
		self::assertSame( Parser::EXCEPTION, Parser::status( Parser::TYPE_FORWARD, '05' ) );
		self::assertSame( Parser::OUT_FOR_DELIVERY, Parser::status( Parser::TYPE_FORWARD, 'f1' ) );
		self::assertNull( Parser::status( Parser::TYPE_FORWARD, 'A1' ) );
		self::assertTrue( Parser::is_known( Parser::TYPE_FORWARD, 'A1' ) );
		self::assertFalse( Parser::is_known( Parser::TYPE_FORWARD, 'ZZ' ) );
		// 同一個碼在低溫和常溫意思不同。
		self::assertSame( Parser::DELIVERED, Parser::status( Parser::TYPE_COLD, '91' ) );
		self::assertSame( Parser::IN_TRANSIT, Parser::status( Parser::TYPE_FORWARD, '91' ) );
		self::assertSame( Parser::IN_TRANSIT, Parser::status( Parser::TYPE_COLD, '53' ) );
		self::assertSame( Parser::RETURNED, Parser::status( Parser::TYPE_REVERSE, 'C1' ) );
		self::assertSame( Parser::EXCEPTION, Parser::status( Parser::TYPE_REVERSE, '01' ) );
	}

	/**
	 * @param array<int,array{0:string,1:string,2:string}> $events [日期時間, 代碼, 文字]。
	 * @return array<string,mixed>
	 */
	private static function body( array $events ): array {
		$list = [];
		foreach ( $events as $e ) {
			$list[] = [
				'Date'       => substr( $e[0], 0, 8 ),
				'Time'       => substr( $e[0], 8, 6 ),
				'StatusCode' => $e[1],
				'Status'     => $e[2],
			];
		}
		return [
			'Result' => [
				[
					'BLN'          => '89000000001',
					'CargoTracing' => $list,
				],
			],
		];
	}

	public function test_same_second_prefers_higher_status(): void {
		// 同一秒有集貨和配達：取配達，不論在陣列裡的順序。
		foreach ( [ [ '01', '02' ], [ '02', '01' ] ] as $order ) {
			$latest = Parser::latest(
				self::body(
					[
						[ '20260801090000', $order[0], 'x' ],
						[ '20260801090000', $order[1], 'y' ],
					]
				),
				false
			)['89000000001'];
			self::assertSame( '02', $latest['code'] );
			self::assertTrue( $latest['final'] );
		}
		// 同一秒有退回和站止領回：退回排名較高。
		$latest = Parser::latest(
			self::body(
				[
					[ '20260801090000', '09', '站止領回' ],
					[ '20260801090000', '53', '退回原站' ],
				]
			),
			false
		)['89000000001'];
		self::assertSame( '53', $latest['code'] );
		self::assertFalse( $latest['final'] );
	}

	public function test_unknown_and_neutral_codes_are_ignored(): void {
		$latest = Parser::latest(
			self::body(
				[
					[ '20260801090000', '73', '配送' ],
					[ '20260801100000', '04', '訂正取消' ],
					[ '20260801110000', 'ZZ', '新代碼' ],
				]
			),
			false
		)['89000000001'];
		self::assertSame( '73', $latest['code'] );
		self::assertNull( Parser::latest( self::body( [ [ '20260801090000', 'A1', '發送登錄' ] ] ), false )['89000000001'] );
	}

	public function test_delivery_after_return_is_not_delivered(): void {
		$latest = Parser::latest(
			self::body(
				[
					[ '20260801090000', '01', '集貨' ],
					[ '20260802090000', '53', '退回原站' ],
					[ '20260803090000', '09', '站止領回' ],
				]
			),
			false
		)['89000000001'];
		self::assertSame( '09', $latest['code'] );
		self::assertFalse( $latest['delivered'] );
		self::assertFalse( $latest['final'] );
		self::assertTrue( $latest['returning'] );

		$closed = Parser::latest(
			self::body(
				[
					[ '20260802090000', '53', '退回原站' ],
					[ '20260804090000', '77', '送回寄件人' ],
				]
			),
			false
		)['89000000001'];
		self::assertTrue( $closed['final'] );
		self::assertFalse( $closed['returning'] );

		// 低溫的 53 是班車卸貨，不是退回。
		$cold = Parser::latest(
			self::body(
				[
					[ '20260802090000', '53', '班車卸貨' ],
					[ '20260803090000', '91', '配達' ],
				]
			),
			true
		)['89000000001'];
		self::assertTrue( $cold['delivered'] );
		self::assertFalse( $cold['returning'] );
	}

	public function test_returning_text_replaces_carrier_text(): void {
		$text = View::tracking_text(
			[
				'text'      => '站止領回',
				'station'   => '',
				'time'      => '',
				'returning' => true,
			]
		);
		self::assertSame( 'Being returned to the sender', $text );
	}

	public function test_response_text_is_stripped(): void {
		$body   = [
			'Result' => [
				[
					'BLN'          => '89000000001',
					'CargoTracing' => [
						[
							'Date'       => '20260801',
							'Time'       => '090000',
							'StatusCode' => '02',
							'Status'     => '<b>配達</b>',
						],
					],
				],
			],
		];
		$latest = Parser::latest( $body, false );
		self::assertSame( 'b配達/b', $latest['89000000001']['text'] );
	}

	public function test_email_entry_points_to_carrier_lookup_page(): void {
		$entry = EmailTrackingProvider::entry( '6972260341', '3' );
		self::assertSame( '6972260341', $entry['tracking_no'] );
		self::assertSame( 'prefill-needed', $entry['mode'] );
		self::assertSame( 'https://www.kerrytj.com/zh/checking', $entry['url'] );
		self::assertSame( 'Frozen', $entry['temp_label'] );
		self::assertSame( '', EmailTrackingProvider::entry( '89000000001', '' )['temp_label'] );
	}
}
