<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：驗證沒過的通知，各家回應的狀態碼和內容，以及有沒有列入彙總信。
 *
 * 真的 POST 到通知網址，每家三次。回應是固定值，換版本跑都要一樣；沒有彙總信的版本只比回應。
 * 支付連只收自家主機來的通知，其他來源回 403。TapPay 的通知沒有簽章，是回頭向 TapPay 查單；本機擋掉對外連線，所以查不到，請對方重送。
 * 這兩家都不列入彙總信。
 * 綠界金流、藍新金流、PAYUNi 金流、Shopline 在 notice-digest-http。
 *
 * 金鑰是這支測試自己編的，跑完還原設定。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Tappay\Api\Helper as Tappay;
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
$digest = 'moksafowo_notice_digest';
$has    = class_exists( 'Moksafowo\Modules\Shared\Gateways\NoticeDigest' );
$k32    = str_repeat( 'k', 32 );
$i16    = str_repeat( 'i', 16 );
$set    = array(
	'moksafowo_paynow_enabled'                      => 'yes',
	'moksafowo_paynow_web_no'                       => 'TEST',
	'moksafowo_paynow_trade_password'               => 'fake',
	'moksafowo_pchomepay_enabled'                   => 'yes',
	'moksafowo_smilepay_enabled'                    => 'yes',
	'moksafowo_smilepay_mid'                        => '1234',
	'moksafowo_smilepay_shipping_enabled'           => 'yes',
	'moksafowo_tappay_enabled'                      => 'yes',
	'moksafowo_tappay_partner_key'                  => 'fake',
	'moksafowo_sf_enabled'                          => 'yes',
	'moksafowo_sf_push_key'                         => 'fake',
	'moksafowo_ecpay_shipping_enabled'              => 'yes',
	'moksafowo_ecpay_shipping_c2c_hash_key'         => str_repeat( 'k', 16 ),
	'moksafowo_ecpay_shipping_c2c_hash_iv'          => $i16,
	'moksafowo_newebpay_shipping_enabled'           => 'yes',
	'moksafowo_newebpay_shipping_merchant_id'       => 'MS1',
	'moksafowo_newebpay_shipping_hash_key'          => $k32,
	'moksafowo_newebpay_shipping_hash_iv'           => $i16,
	'moksafowo_payuni_shipping_enabled'             => 'yes',
	'moksafowo_payuni_payment_merchant_id'          => 'T',
	'moksafowo_payuni_payment_hashkey'              => $k32,
	'moksafowo_payuni_payment_hashiv'               => $i16,
);
$keep   = array( $digest => get_option( $digest, null ) );
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}

$ids  = array();
$make = static function ( string $gateway, callable $more = null ) use ( &$ids ): WC_Order {
	$order = wc_create_order();
	$order->set_payment_method( $gateway );
	$order->set_total( '100' );
	if ( $more ) {
		$more( $order );
	}
	$order->save();
	$ids[] = $order->get_id();
	return $order;
};
$paynow = $make( 'moksafowo_paynow_credit' )->get_id();
$pchome = $make( 'moksafowo_pchomepay' )->get_id();
$smile  = $make( 'moksafowo_smilepay_atm', static fn( $o ) => $o->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' ) )->get_id();
$ship   = $make( 'cod', static fn( $o ) => $o->update_meta_data( Keys::SMILEPAY_SHIPPING_KEYED, 'yes' ) )->get_id();
$tap    = $make( 'moksafowo_tappay_credit' );
$number = $tap->get_id() . 'TA';
Tappay::remember_order_number( $tap, $number );
$tap->save();

$reason = static fn( string $text ): string => '<Roturlstatus>' . esc_html( $text ) . '</Roturlstatus>';
// 名稱 => [ 網址, 內容, 標頭, 狀態碼, 回應內容（null 只看狀態碼）, 彙總信裡的名稱（空字串＝不列入） ]。
$cases = array(
	'PayNow'      => array( 'moksafowo_paynow_payment', array( 'OrderNo' => $paynow . 'R1', 'TotalPrice' => '100', 'PayType' => '01', 'TranStatus' => 'S', 'PassCode' => 'BAD' ), array(), 400, 'PASSCODE_MISMATCH', 'PayNow' ),
	'支付連'         => array( 'moksafowo_pchomepay_payment', array( 'notify_type' => 'order_confirm', 'notify_message' => wp_json_encode( array( 'order_id' => $pchome . 'T1' ) ) ), array(), 403, 'forbidden', '' ),
	'速買配金流'       => array( 'moksafowo_smilepay_roturl', array( 'Classif' => 'B', 'Data_id' => $smile, 'Amount' => '100', 'Smseid' => 'S1', 'Mid_smilepay' => '1', 'mfk' => 'BAD' ), array(), 200, $reason( __( 'Mid_smilepay does not match', 'moksa-for-woocommerce' ) ), 'SmilePay' ),
	'TapPay'      => array( 'moksafowo_tappay_notify', wp_json_encode( array( 'order_number' => $number, 'rec_trade_id' => 'X1', 'status' => 0 ) ), array( 'Content-Type' => 'application/json' ), 503, 'retry', '' ),
	'順豐'          => array( 'moksafowo_sf_route', '[]', array( 'Content-Type' => 'application/json', 'Sign' => 'BAD' ), 401, null, 'SF Express' ),
	'綠界物流'        => array( 'moksafowo_ecpay_shipping_status', array( 'LogisticsSubType' => 'UNIMARTC2C', 'RtnCode' => '1', 'CheckMacValue' => 'BAD' ), array(), 400, 'CheckMacValue mismatch', 'ECPay' ),
	'PAYUNi 7-11' => array( 'moksafowo_payuni_shipping_711_notify', array( 'EncryptInfo' => 'aa', 'HashInfo' => 'BAD' ), array(), 403, null, 'PAYUNi' ),
	'PAYUNi 黑貓'   => array( 'moksafowo_payuni_shipping_tcat_notify', array( 'EncryptInfo' => 'aa', 'HashInfo' => 'BAD' ), array(), 403, null, 'PAYUNi' ),
	'藍新物流'        => array( 'moksafowo_newebpay_shipping_status', array( 'EncryptData_' => 'aa', 'HashData_' => 'BAD' ), array(), 400, '0|BadHash', 'NewebPay' ),
	'速買配物流'       => array( 'moksafowo_smilepay_shipping_status', array( 'Data_id' => $ship, 'Smseid' => 'S1', 'mfk' => 'BAD' ), array(), 200, '<Roturlstatus>key mismatch</Roturlstatus>', 'SmilePay' ),
);
$host  = getenv( 'MOKSAFOWO_TEST_HOST' );
$base  = 'http://' . ( $host ? $host : 'wp' ) . '/?wc-api=';
$head  = array( 'Host' => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ) );
$clear = static function () use ( $digest ): void {
	delete_option( $digest );
	foreach ( array( 'PayNow', 'SmilePay', 'SF Express', 'ECPay', 'PAYUNi', 'NewebPay' ) as $name ) {
		delete_transient( 'moksafowo_notice_bad_' . md5( $name ) );
		delete_transient( 'moksafowo_notice_mailed_' . md5( $name ) );
	}
	as_unschedule_all_actions( 'moksafowo_notice_digest_send' );
};
foreach ( $cases as $label => list( $api, $data, $more, $code, $body, $listed ) ) {
	$clear();
	$got = array();
	for ( $i = 0; $i < 3; $i++ ) {
		$r            = WpOrg\Requests\Requests::post( $base . $api, $head + $more, $data, array( 'timeout' => 30, 'follow_redirects' => false ) );
		$text         = trim( $r->body );
		$got[ $code . '|' . ( $body ?? $text ) === $r->status_code . '|' . $text ? 'same' : $r->status_code . '|' . substr( $text, 0, 160 ) ] = $text;
	}
	wp_cache_flush();
	$rows = (array) ( get_option( $digest, array() )['rejected'] ?? array() );
	$ok( array( 'same' ) === array_keys( $got ), "{$label}：三次都回 {$code}" . ( null === $body ? '（內容：' . substr( (string) reset( $got ), 0, 80 ) . '）' : '，內容相同' ), array_keys( $got ) );
	if ( $has ) {
		$ok( ( '' === $listed ? array() : array( $listed ) ) === array_keys( $rows ), "{$label}：" . ( '' === $listed ? '不列入彙總信' : '列入彙總信' ), $rows );
	}
}

$clear();
foreach ( $ids as $id ) {
	wc_get_order( $id )->delete( true );
}
foreach ( $keep as $name => $value ) {
	null === $value ? delete_option( $name ) : update_option( $name, $value );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
