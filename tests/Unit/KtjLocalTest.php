<?php
declare( strict_types=1 );

namespace {
	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $str ) {
			return trim( (string) $str );
		}
	}
}

namespace Moksafowo\Tests\Unit {

	use Moksafowo\Modules\Ktj\Api\Client;
	use Moksafowo\Modules\Ktj\Local\Waybill;
	use Moksafowo\Modules\Ktj\Support\Range;
	use Moksafowo\Modules\Ktj\Tracking\Parser;
	use Moksafowo\Modules\Ktj\Tracking\StatusMapper;
	use PHPUnit\Framework\TestCase;

	final class KtjLocalTest extends TestCase {

		private const RECEIVER = [
			'name'    => '王小明',
			'post'    => '100',
			'address' => '臺北市中正區中正路1號',
			'phone'   => '0912345678',
		];

		private const SENDER = [
			'customer_no' => '12345678',
			'name'        => '測試商店',
			'post'        => '104',
			'address'     => '臺北市中山區南京東路二段50號',
			'phone'       => '0223456789',
		];

		private const INPUT = [
			'temperature' => '1',
			'pieces'      => 1,
			'remark'      => '請白天配送',
			'ship_date'   => '20261215',
		];

		public function test_range_starts_at_first_number(): void {
			$s = Range::evaluate( '45100014900', '45100014999', '', Range::AMBIENT );
			self::assertTrue( $s['ok'] );
			self::assertSame( '45100014900', $s['next'] );
			self::assertSame( 100, $s['remaining'] );
		}

		public function test_range_continues_from_stored_next(): void {
			$s = Range::evaluate( '45100014900', '45100014999', '45100014950', Range::AMBIENT );
			self::assertSame( '45100014950', $s['next'] );
			self::assertSame( 50, $s['remaining'] );
		}

		public function test_range_used_up(): void {
			$s = Range::evaluate( '45100014900', '45100014999', '45100015000', Range::AMBIENT );
			self::assertFalse( $s['ok'] );
			self::assertSame( 'used_up', $s['error'] );
		}

		public function test_new_range_ignores_old_pointer(): void {
			// 換成新區間（舊的「下一號」不在新區間裡）就從新區間第一號開始。
			$s = Range::evaluate( '45200000000', '45200000999', '45100015000', Range::AMBIENT );
			self::assertSame( '45200000000', $s['next'] );
			$lower = Range::evaluate( '45000000000', '45000000999', '45100015000', Range::AMBIENT );
			self::assertSame( '45000000000', $lower['next'] );
		}

		public function test_range_rejects_bad_settings(): void {
			self::assertSame( 'missing', Range::evaluate( '', '45100014999', '', Range::AMBIENT )['error'] );
			self::assertSame( 'format', Range::evaluate( '4510001490', '45100014999', '', Range::AMBIENT )['error'] );
			self::assertSame( 'order', Range::evaluate( '45100014999', '45100014900', '', Range::AMBIENT )['error'] );
			self::assertSame( 'format', Range::evaluate( '6670000002', '6670000099', '', Range::COLD )['error'] );
			self::assertTrue( Range::evaluate( '667000000', '667000099', '', Range::COLD )['ok'] );
		}

		public function test_range_number_format(): void {
			self::assertTrue( Range::is_valid_number( '45100014900', Range::AMBIENT ) );
			self::assertFalse( Range::is_valid_number( '667000000', Range::AMBIENT ) );
			self::assertTrue( Range::is_valid_number( '667000000', Range::COLD ) );
			self::assertSame( Range::COLD, Range::kind_for( '3' ) );
			self::assertSame( Range::AMBIENT, Range::kind_for( '1' ) );
		}

		public function test_upload_result_success_and_duplicate(): void {
			// 測試環境 12-11 開單成功的真實回應（站所欄位是空的）。
			$ok = Client::shipment_result(
				200,
				[
					'Result'   => '01',
					'Count'    => 1,
					'Data'     => [],
					'AreaData' => [
						[
							'Id'          => '45100014000',
							'Address'     => '臺北市中正區中正路1號',
							'StationCode' => '',
						],
					],
				]
			);
			self::assertTrue( $ok['ok'] );

			$dup = Client::shipment_result(
				200,
				[
					'Result' => '03',
					'Count'  => 0,
					'Data'   => [
						[
							'BLN'   => '45100014000',
							'Error' => '託運單號重複',
						],
					],
				]
			);
			self::assertFalse( $dup['ok'] );
			self::assertTrue( $dup['duplicate'] );
			self::assertSame( '託運單號重複', $dup['error'] );
		}

		public function test_upload_result_partial_and_model_state(): void {
			$partial = Client::shipment_result(
				200,
				[
					'Result' => '02',
					'Data'   => [
						[
							'BLN'   => '12345678902',
							'Error' => '託運區間不在範圍內',
						],
					],
				]
			);
			self::assertFalse( $partial['ok'] );
			self::assertFalse( $partial['duplicate'] );

			$model = Client::shipment_result(
				400,
				[
					'Message'    => '要求無效。',
					'ModelState' => [ 'request.BLN' => [ '託運單號不可大於11 字元' ] ],
				]
			);
			self::assertFalse( $model['ok'] );
			self::assertStringContainsString( '託運單號不可大於11', $model['error'] );

			$auth = Client::shipment_result( 401, [] );
			self::assertFalse( $auth['ok'] );
			self::assertNotSame( '', $auth['error'] );
		}

		public function test_compose_builds_row(): void {
			$r = Waybill::compose( self::RECEIVER, self::SENDER, '45100014900', self::INPUT, 0, '6139' );
			self::assertTrue( $r['ok'] );
			$row = $r['row'];
			self::assertSame( '45100014900', $row['BLN'] );
			self::assertSame( '12345678', $row['CustomerNo'] );
			self::assertSame( '1', $row['Temperature'] );
			self::assertSame( '1', $row['Piece'] );
			self::assertSame( '6139', $row['CON'] );
			self::assertSame( '', $row['AC'] );
			self::assertSame( [], $r['warnings'] );
		}

		public function test_compose_cod_and_cold_con_length(): void {
			$input                = self::INPUT;
			$input['temperature'] = '3';
			$r                    = Waybill::compose( self::RECEIVER, self::SENDER, '6670000002', $input, 1500, 'ORD-2026-000123' );
			self::assertTrue( $r['ok'] );
			self::assertSame( '1500', $r['row']['AC'] );
			self::assertSame( 10, strlen( $r['row']['CON'] ) );
		}

		public function test_compose_rejects_bad_data(): void {
			$long           = self::INPUT;
			$long['remark'] = str_repeat( '字', 21 );
			self::assertFalse( Waybill::compose( self::RECEIVER, self::SENDER, '45100014900', $long, 0, '1' )['ok'] );

			$sender                = self::SENDER;
			$sender['customer_no'] = '';
			self::assertFalse( Waybill::compose( self::RECEIVER, $sender, '45100014900', self::INPUT, 0, '1' )['ok'] );

			$receiver         = self::RECEIVER;
			$receiver['post'] = '';
			self::assertFalse( Waybill::compose( $receiver, self::SENDER, '45100014900', self::INPUT, 0, '1' )['ok'] );

			self::assertFalse( Waybill::compose( self::RECEIVER, self::SENDER, '6670000002', self::INPUT, 0, '1' )['ok'] );
			self::assertFalse( Waybill::compose( self::RECEIVER, self::SENDER, '45100014900', self::INPUT, 50001, '1' )['ok'] );

			$date              = self::INPUT;
			$date['ship_date'] = '20261340';
			self::assertFalse( Waybill::compose( self::RECEIVER, self::SENDER, '45100014900', $date, 0, '1' )['ok'] );
		}

		public function test_compose_warns_when_label_truncates(): void {
			$receiver         = self::RECEIVER;
			$receiver['name'] = str_repeat( '名', 20 );
			$r                = Waybill::compose( $receiver, self::SENDER, '45100014900', self::INPUT, 0, '1' );
			self::assertTrue( $r['ok'] );
			self::assertCount( 1, $r['warnings'] );

			$label = Waybill::label_row( $r['row'] );
			self::assertSame( 16, mb_strlen( $label['Consignee'] ) );
			self::assertArrayNotHasKey( 'Weight', $label );
		}

		public function test_next_number_survives_range_change(): void {
			// 延長迄號：接著已發過的號碼。
			self::assertSame( '45100014905', Range::pick_next( [ '45100014905' ], '45100014900', '45100015999' ) );
			// 記過多個區間：取落在這個區間的最大值。
			self::assertSame( '45100014960', Range::pick_next( [ '45100014960', '45100020010', '45100014930' ], '45100014900', '45100014999' ) );
			// 全新區間：從起號開始。
			self::assertSame( '', Range::pick_next( [ '45100014960' ], '45100020000', '45100020099' ) );
		}

		public function test_used_numbers_are_never_issued_again(): void {
			$map = [ '45100014900-45100014999' => '45100014950' ];
			// 迄號改到已發號碼以下：整段都發過，算用完（迄號＋1）。
			$next = Range::resolve_next( $map, '45100014900', '45100014920' );
			self::assertSame( '45100014921', $next );
			self::assertSame( 'used_up', Range::evaluate( '45100014900', '45100014920', $next, Range::AMBIENT )['error'] ?? '' );
			// 迄號改小但還在已發號碼之後：接著下一號。
			self::assertSame( '45100014950', Range::resolve_next( $map, '45100014900', '45100014960' ) );
			// 起號改到已發號碼中間：跳過已發的。
			self::assertSame( '45100014950', Range::resolve_next( $map, '45100014930', '45100014999' ) );
			// 新區間和舊區間部分重疊，新區間自己也發過幾號：兩段都跳過。
			$map['45100014940-45100015100'] = '45100014942';
			self::assertSame( '45100014950', Range::resolve_next( $map, '45100014940', '45100015100' ) );
			// 完全沒碰到已發號碼：從起號開始。
			self::assertSame( '', Range::resolve_next( $map, '45100020000', '45100020099' ) );
		}

		public function test_reissued_waybill_gets_new_dispatch_reference(): void {
			$r = Waybill::compose( self::RECEIVER, self::SENDER, '45100014900', self::INPUT, 0, 'ABCDEFGHIJKLMN', 1 );
			self::assertSame( 'ABCDEFGHIJ-2', $r['row']['CON'] );
			$r = Waybill::compose( self::RECEIVER, self::SENDER, '45100014900', self::INPUT, 0, '1234', 0 );
			self::assertSame( '1234', $r['row']['CON'] );
		}

		public function test_only_waybill_number_duplicates_retry(): void {
			$con = Client::shipment_result( 200, [ 'Result' => '03', 'Data' => [ [ 'Error' => '出貨單號重複' ] ] ] );
			self::assertFalse( $con['duplicate'] );
			$bln = Client::shipment_result( 200, [ 'Result' => '03', 'Data' => [ [ 'Error' => '託運單號重複' ] ] ] );
			self::assertTrue( $bln['duplicate'] );
			self::assertFalse( $bln['uncertain'] );
			self::assertTrue( Client::shipment_result( 0, [] )['uncertain'] );
			self::assertTrue( Client::shipment_result( 502, [] )['uncertain'] );
		}

		public function test_status_map_ignores_statuses_outside_progress(): void {
			self::assertSame( [], StatusMapper::map( 'wc-processing', 'wc-on-hold' ) );
		}

		public function test_pickup_swaps_store_and_customer(): void {
			$r = Waybill::pickup_compose( self::RECEIVER, self::SENDER, '45100014900', 2, '退貨' );
			self::assertTrue( $r['ok'] );
			self::assertSame( self::SENDER['name'], $r['row']['Consignee'] );
			self::assertSame( self::RECEIVER['name'], $r['row']['Shipper'] );
			self::assertSame( self::RECEIVER['address'], $r['row']['ShipperAdd'] );
			self::assertSame( '2', $r['row']['Piece'] );
			self::assertSame( '', $r['row']['PickupNo'] );
		}

		public function test_pickup_rejects_cold_and_missing(): void {
			self::assertFalse( Waybill::pickup_compose( self::RECEIVER, self::SENDER, '1234567890', 1, '' )['ok'] );
			$store          = self::SENDER;
			$store['phone'] = '';
			self::assertFalse( Waybill::pickup_compose( self::RECEIVER, $store, '45100014900', 1, '' )['ok'] );
			self::assertFalse( Waybill::pickup_compose( self::RECEIVER, self::SENDER, '45100014900', 0, '' )['ok'] );
			self::assertFalse( Waybill::pickup_compose( self::RECEIVER, self::SENDER, '45100014900', 1, str_repeat( 'x', 101 ) )['ok'] );
		}

		public function test_status_map_defaults(): void {
			$map = StatusMapper::map( StatusMapper::DEFAULT_SHIPPED, StatusMapper::DEFAULT_DELIVERED );
			self::assertSame( 'moksa-shipped', $map[ Parser::PICKED_UP ] );
			self::assertSame( 'moksa-shipped', $map[ Parser::IN_TRANSIT ] );
			self::assertSame( 'moksa-shipped', $map[ Parser::OUT_FOR_DELIVERY ] );
			self::assertSame( 'completed', $map[ Parser::DELIVERED ] );
			self::assertArrayNotHasKey( Parser::EXCEPTION, $map );
			self::assertArrayNotHasKey( StatusMapper::RETURNING, $map );
			self::assertArrayNotHasKey( Parser::RETURNED, $map );
		}

		public function test_status_map_do_not_change(): void {
			$map = StatusMapper::map( '', 'wc-moksa-shipped' );
			self::assertArrayNotHasKey( Parser::PICKED_UP, $map );
			self::assertSame( 'moksa-shipped', $map[ Parser::DELIVERED ] );
			self::assertSame( [], StatusMapper::map( '', '' ) );
		}

		public function test_effective_status_when_returning(): void {
			self::assertSame(
				StatusMapper::RETURNING,
				StatusMapper::effective(
					[
						'status'    => Parser::DELIVERED,
						'returning' => true,
					]
				)
			);
			self::assertSame(
				Parser::RETURNED,
				StatusMapper::effective(
					[
						'status'    => Parser::RETURNED,
						'returning' => true,
					]
				)
			);
			self::assertSame( Parser::IN_TRANSIT, StatusMapper::effective( [ 'status' => Parser::IN_TRANSIT ] ) );
		}
	}
}
