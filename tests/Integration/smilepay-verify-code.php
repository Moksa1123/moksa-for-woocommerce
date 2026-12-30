<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：速買配 SmilePay_VerifyCode 只比對並記錄，不影響訂單和回應。
 *
 * 真的打到通知網址；金鑰是官方文件的範例，設定由暫時放進 mu-plugins 的檔案提供，跑完刪除。除錯記錄保持預設的關閉。
 * 容器裡用環境變數 MOKSAFOWO_TEST_HOST 指定網站的內部主機名稱（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Smilepay\Api\Helper;
use Moksafowo\Modules\Smilepay\Api\VerifyCode;
use Moksafowo\Modules\SmilepayShipping\Api\Helper as ShippingHelper;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};

const MOKSAFOWO_TEST_KEY  = 'DEMO1234567890ABCDEF1234567890AB';
const MOKSAFOWO_TEST_KEY2 = 'SHIP1234567890ABCDEF1234567890AB';

$stub = WPMU_PLUGIN_DIR . '/moksafowo-test-verify-code.php';
define( 'MOKSAFOWO_TEST_VERIFY_CODE', true );
file_put_contents(
	$stub,
	<<<'PHP'
<?php
if ( isset( $_SERVER['HTTP_X_MOKSAFOWO_TEST_VERIFY_CODE'] ) || defined( 'MOKSAFOWO_TEST_VERIFY_CODE' ) ) {
	$moksafowo_test_none = 'none' === ( $_SERVER['HTTP_X_MOKSAFOWO_TEST_VERIFY_CODE'] ?? '' );
	foreach ( [
		'smilepay_enabled'                  => 'yes',
		'smilepay_shipping_enabled'         => 'yes',
		'smilepay_sandbox_enabled'          => 'no',
		'smilepay_shipping_sandbox_enabled' => 'no',
		'smilepay_mid'                      => '1234',
		'smilepay_verify_key'               => $moksafowo_test_none ? '' : 'DEMO1234567890ABCDEF1234567890AB',
		'smilepay_shipping_verify_key'      => $moksafowo_test_none ? '' : 'SHIP1234567890ABCDEF1234567890AB',
	] as $name => $value ) {
		add_filter( 'pre_option_moksafowo_' . $name, static fn() => $value );
	}
	add_filter( 'pre_wp_mail', '__return_true' );
	add_filter(
		'woocommerce_logger_log_message',
		static function ( $message, $level, $context, $handler ) {
			// 每個紀錄處理器都會叫一次，只收第一個的。
			static $first = null;
			$first ??= $handler;
			if ( $first === $handler && isset( $context['source'] ) && str_starts_with( $context['source'], 'moksafowo-smilepay' ) ) {
				add_option( 'moksafowo_test_vc_' . str_replace( '.', '', uniqid( '', true ) ), $context['source'] . ' ' . $message, '', false );
			}
			return $message;
		},
		10,
		4
	);
	set_error_handler(
		static function ( $no, $text, $file ) {
			if ( str_contains( str_replace( '\\', '/', $file ), 'moksa-for-woocommerce/src' ) ) {
				add_option( 'moksafowo_test_vc_' . str_replace( '.', '', uniqid( '', true ) ), 'PHP ' . $text, '', false );
			}
			return false;
		}
	);
}
PHP
);
$take  = static function (): array {
	global $wpdb;
	$like = $wpdb->esc_like( 'moksafowo_test_vc_' ) . '%';
	$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $like ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
	return $rows;
};
$reset = static function (): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'moksafowo_smilepay_vc_' ) . '%' ) );
	wp_cache_flush();
};
register_shutdown_function(
	static function () use ( $stub, $take, $reset ): void {
		if ( file_exists( $stub ) ) {
			unlink( $stub );
		}
		$take();
		$reset();
	}
);
require $stub;
$reset();
$take();

// 1. 官方兩組範例，加上前導零。
$ok( 'A4180936A7D54917D79C238898A50F51' === VerifyCode::compute( MOKSAFOWO_TEST_KEY, '1234', '12_24_123', '532', '20261222' ), '官方範例 532' );
$ok( '57F647CABC65A773BCDEC24F30A08749' === VerifyCode::compute( MOKSAFOWO_TEST_KEY, '1234', '12_24_123', '5', '20261222' ), '官方範例 5' );
$ok( 'E106328AE0E7439A5696DC2E083D60DC' === VerifyCode::compute( MOKSAFOWO_TEST_KEY, '0045', '12_24_123', '0', '20261222' ), '驗證參數有前導零、金額 0' );

$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$host = 'http://' . ( $host ? $host : 'wp' );
/** 送一則通知，回傳狀態碼、導向網址和內容。 */
$send = static function ( string $url, array $data, string $setup = 'yes' ): array {
	$response = WpOrg\Requests\Requests::post(
		$url,
		[
			'Host'                         => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ),
			'X-Moksafowo-Test-Verify-Code' => $setup,
		],
		$data,
		[
			'timeout'          => 60,
			'follow_redirects' => false,
		]
	);
	wp_cache_flush();
	return [ $response->status_code, isset( $response->headers['location'] ) ? 'redirect' : '', trim( $response->body ) ];
};
$ids  = [];
$make = static function ( string $method, string $shipping = '' ) use ( &$ids ): WC_Order {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $method );
	if ( '' !== $shipping ) {
		$item = new WC_Order_Item_Shipping();
		$item->set_method_id( $shipping );
		$order->add_item( $item );
		$order->update_meta_data( Keys::SMILEPAY_SHIPPING_KEYED, 'yes' );
		$order->update_meta_data( Keys::SMILEPAY_SHIPPING_NO, 'SHIP1' );
	}
	$order->set_total( 100 );
	$order->set_status( '' === $shipping ? 'on-hold' : 'processing' );
	$order->save();
	if ( '' === $shipping ) {
		$order->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' );
		if ( 'moksafowo_smilepay_atm' === $method ) {
			$order->update_meta_data( Keys::SMILEPAY_PAY_SMILEPAY_NO, 'SP' . $order->get_id() );
		}
		$order->save();
	}
	$ids[] = $order->get_id();
	return $order;
};
$atm   = static function ( WC_Order $order, array $more = [], string $setup = 'yes' ) use ( $host, $send ): array {
	$txn = 'SP' . $order->get_id();
	return $send(
		Helper::keyed_roturl( $host . '/?wc-api=moksafowo_smilepay_roturl', $order ),
		$more + [
			'Classif'      => 'B',
			'Data_id'      => $order->get_id(),
			'Amount'       => '100',
			'Smseid'       => $txn,
			'Mid_smilepay' => Helper::calc_mid_smilepay( '1234', '100', $txn ),
			'Process_date' => '2026/12/23',
			'Process_time' => '10:00:00',
		],
		$setup
	);
};
$ship  = static function ( WC_Order $order, array $more = [] ) use ( $host, $send ): array {
	return $send(
		add_query_arg( 'mfk', ShippingHelper::callback_key( $order ), $host . '/?wc-api=moksafowo_smilepay_shipping_status' ),
		$more + [
			'Data_id'    => $order->get_id(),
			'Smseid'     => 'SHIP1',
			'Shipstatus' => '1',
		]
	);
};
/** 訂單上會變的東西；編號不同的換掉再比。 */
$state = static function ( WC_Order $order ): string {
	$order = wc_get_order( $order->get_id() );
	$notes = array_map( static fn( $n ) => $n->content, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	sort( $notes );
	$json = (string) wp_json_encode( [ $order->get_status(), $order->get_transaction_id(), $order->get_meta( Keys::SMILEPAY_SHIPPING_STATUS ), $notes ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	// 新裝的站訂單編號很小，會跟日期、時間裡的數字一樣，那些不換。
	return (string) preg_replace( '~(?<![\d/:])' . $order->get_id() . '(?![\d/:])~', 'ID', $json );
};
$code  = static fn( string $smseid, string $amount, string $date, string $key = MOKSAFOWO_TEST_KEY ): string => VerifyCode::compute( $key, '1234', $smseid, $amount, $date );
$today = ( new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Taipei' ) ) )->format( 'Ymd' );
$eve   = ( new DateTimeImmutable( 'yesterday', new DateTimeZone( 'Asia/Taipei' ) ) )->format( 'Ymd' );
/** 只留驗證碼的紀錄，順便確認沒有洩漏。 */
$logs  = [];
$read  = static function () use ( $take, &$logs ): array {
	$rows = $take();
	$logs = array_merge( $logs, $rows );
	return array_values( array_filter( $rows, static fn( $row ) => str_contains( $row, 'smilepay-verify-code' ) ) );
};
$has   = static fn( array $rows, string ...$words ): bool => 1 === count( $rows ) && [] === array_filter( $words, static fn( $word ) => ! str_contains( $rows[0], $word ) );

// 2. 付款通知：四種結果，訂單和回應都一樣。
$order = $make( 'moksafowo_smilepay_atm' );
$base  = $atm( $order );
$want  = $state( $order );
$rows  = $read();
$ok( str_contains( $want, 'completed' ) && $has( $rows, '"result":"missing"', '"kind":"payment"' ), '付款沒帶驗證碼：照常入帳，記「沒帶」', [ $want, $rows ] );
$order = $make( 'moksafowo_smilepay_atm' );
$got   = $atm( $order, [ 'SmilePay_VerifyCode' => $code( 'SP' . $order->get_id(), '100', '20261223' ) ] );
$rows  = $read();
$ok( $got === $base && $state( $order ) === $want, '付款相符：訂單和回應不變', [ $got, $state( $order ) ] );
$ok( $has( $rows, '"result":"match"', '"amount":"notice=order"', '"date":"notice"', '"key_from":"payment"' ), '付款相符：記下對上哪一種金額、日期', $rows );
$order = $make( 'moksafowo_smilepay_atm' );
$got   = $atm( $order, [ 'SmilePay_VerifyCode' => str_repeat( 'A', 32 ) ] );
$rows  = $read();
$ok( $got === $base && $state( $order ) === $want && $has( $rows, '"result":"mismatch"' ), '付款不符：照常入帳，記「不符」', [ $got, $state( $order ), $rows ] );
$order = $make( 'moksafowo_smilepay_atm' );
$got   = $atm( $order, [ 'SmilePay_VerifyCode' => str_repeat( 'A', 32 ) ], 'none' );
$rows  = $read();
$ok( $got === $base && $state( $order ) === $want && $has( $rows, '"result":"unavailable"' ), '沒設定金鑰：照常入帳，記「算不出來」', [ $got, $state( $order ), $rows ] );
$order = $make( 'moksafowo_smilepay_atm' );
$got   = $atm( $order, [ 'SmilePay_VerifyCode' => [ 'x' ] ] );
$ok( $got === $base && $state( $order ) === $want, '驗證碼是陣列：不影響', [ $got, $state( $order ) ] );
$read();

// 3. 現有驗證沒過的不比對。
$reset();
$order = $make( 'moksafowo_smilepay_atm' );
$atm( $order, [ 'Mid_smilepay' => '9', 'SmilePay_VerifyCode' => str_repeat( 'B', 32 ) ] );
$atm( $order, [ 'Smseid' => 'OTHER', 'Mid_smilepay' => Helper::calc_mid_smilepay( '1234', '100', 'OTHER' ), 'SmilePay_VerifyCode' => str_repeat( 'B', 32 ) ] );
$ok( [] === $read(), '驗證沒過、追蹤碼不同：不記' );

// 4. 刷卡：成功照舊轉保留；失敗通知金額是 0。
$card  = static function ( WC_Order $order, string $response, string $amount, array $more = [] ) use ( $host, $send ): array {
	return $send(
		Helper::keyed_roturl( $host . '/?wc-api=moksafowo_smilepay_credit_roturl', $order, 'credit' ),
		$more + [
			'Classif'      => 'A',
			'Response_id'  => $response,
			'Data_id'      => $order->get_id(),
			'Amount'       => $amount,
			'Smseid'       => 'CARD1' . $order->get_id(),
			'Mid_smilepay' => Helper::calc_mid_smilepay( '1234', '100', 'CARD1' . $order->get_id() ),
			'Process_date' => '2026/12/23',
		]
	);
};
$order = $make( 'moksafowo_smilepay_credit' );
$got   = $card( $order, '1', '100', [ 'SmilePay_VerifyCode' => $code( 'CARD1' . $order->get_id(), '100', $today ) ] );
$rows  = $read();
$ok( 'redirect' === $got[1] && wc_get_order( $order->get_id() )->has_status( 'on-hold' ) && $has( $rows, '"kind":"card"', '"result":"match"', '"date":"today"' ), '刷卡相符：還是轉保留，不付清', [ $got, $rows ] );
$order = $make( 'moksafowo_smilepay_credit' );
$card( $order, '0', '0', [ 'SmilePay_VerifyCode' => $code( 'CARD1' . $order->get_id(), '0', '20261223' ) ] );
$rows = $read();
$ok( wc_get_order( $order->get_id() )->has_status( 'failed' ) && $has( $rows, '"kind":"card-failed"', '"result":"match"', 'zero' ), '刷卡失敗：照舊失敗，記下金額是 0', $rows );

// 5. 物流：黑貓、7-11；沒有金額和日期，兩組金鑰都試。
$order = $make( 'cod', 'moksafowo_smilepay_shipping_tcat_normal' );
$base  = $ship( $order );
$want  = $state( $order );
$read();
$order = $make( 'cod', 'moksafowo_smilepay_shipping_tcat_normal' );
$got   = $ship( $order, [ 'SmilePay_VerifyCode' => $code( 'SHIP1', '100', $today, MOKSAFOWO_TEST_KEY2 ) ] );
$rows  = $read();
$ok( $got === $base && $state( $order ) === $want && $has( $rows, '"kind":"tcat"', '"result":"match"', '"amount":"order"', '"date":"today"', '"key_from":"shipping"' ), '黑貓相符：貨態和回應不變，用的是物流的金鑰', [ $got, $state( $order ), $rows ] );
$order = $make( 'cod', 'moksafowo_smilepay_shipping_cvs_711' );
$ship( $order, [ 'SmilePay_VerifyCode' => $code( 'SHIP1', '0', $eve ) ] );
$rows = $read();
$ok( $has( $rows, '"kind":"711"', '"result":"match"', '"amount":"zero"', '"date":"yesterday"', '"key_from":"payment"' ), '7-11 相符：金額 0、前一天、金流的金鑰', $rows );
$order = $make( 'cod', 'moksafowo_smilepay_shipping_tcat_normal' );
$got   = $ship( $order, [ 'SmilePay_VerifyCode' => str_repeat( 'C', 32 ) ] );
$rows  = $read();
$ok( $got === $base && $state( $order ) === $want && $has( $rows, '"result":"mismatch"' ), '黑貓不符：貨態照舊更新', [ $got, $rows ] );

$order = $make( 'cod', 'moksafowo_smilepay_shipping_cvs_711' );
$order->update_meta_data( Keys::SMILEPAY_SHIPPING_SENT_AMT, '70' );
$order->save();
$ship( $order, [ 'SmilePay_VerifyCode' => $code( 'SHIP1', '70', $today, MOKSAFOWO_TEST_KEY2 ) ] );
$rows = $read();
$ok( $has( $rows, '"kind":"711"', '"result":"match"', '"amount":"shipment"' ), '退過部分款：用建立物流單時送出的金額', $rows );
$order = $make( 'cod', 'moksafowo_smilepay_shipping_tcat_normal' );
$order->update_meta_data( Keys::SMILEPAY_SHIPPING_RECORDS, [ [ 'smseid' => 'SHIP1', 'amount' => '60' ], [ 'smseid' => 'SHIP2', 'amount' => '0' ] ] );
$order->save();
$ship( $order, [ 'SmilePay_VerifyCode' => $code( 'SHIP1', '60', $today, MOKSAFOWO_TEST_KEY2 ) ] );
$rows = $read();
$ok( $has( $rows, '"result":"match"', '"amount":"shipment"' ), '黑貓分件：用那一件的金額', $rows );
$ship( $order, [ 'Smseid' => 'SHIP2', 'SmilePay_VerifyCode' => $code( 'SHIP2', '1', $today, MOKSAFOWO_TEST_KEY2 ) ] );
$rows = $read();
$ok( $has( $rows, '"result":"match"', '"amount":"shipment"' ), '黑貓分件 0 元：送出的是 1', $rows );

// 6. 同一種結果一天只記幾筆，別種照記。
$reset();
for ( $i = 0; $i < 5; $i++ ) {
	$atm( $make( 'moksafowo_smilepay_atm' ) );
}
$ok( 3 === count( $read() ), '同一種結果一天最多 3 筆' );
$atm( $make( 'moksafowo_smilepay_atm' ), [ 'SmilePay_VerifyCode' => str_repeat( 'D', 32 ) ] );
$ok( 1 === count( $read() ), '別種結果照記' );

// 7. 紀錄裡沒有不該有的，也沒有 PHP 警告。
$all = implode( "\n", $logs );
$ok( ! preg_match( '/DEMO1234|SHIP1234|1234|[0-9A-F]{32}|CARD1|SHIP1|SP\d/', $all ), '紀錄沒有金鑰、驗證參數、驗證碼、追蹤碼', $logs );
$ok( ! str_contains( $all, 'PHP ' ), '沒有 PHP 警告', array_values( array_filter( $logs, static fn( $row ) => str_starts_with( $row, 'PHP ' ) ) ) );
WP_CLI::log( '看  紀錄：' . ( array_values( array_filter( $logs, static fn( $row ) => str_contains( $row, '"match"' ) ) )[0] ?? '' ) );

foreach ( $ids as $id ) {
	wc_get_order( $id )->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
