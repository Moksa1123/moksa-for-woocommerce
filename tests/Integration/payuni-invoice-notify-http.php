<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：把簽好的發票通知真的 POST 到付款通知網址。
 *
 * 金鑰是這支測試自己編的，跑完還原設定。測試站網址不是 localhost 就不跑。
 * 容器裡連不到網站的對外網址，用環境變數 MOKSAFOWO_TEST_HOST 指定內部主機名稱（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

$set  = array(
	'moksafowo_payuni_enabled'                  => 'yes',
	'moksafowo_payuni_payment_testmode_enabled' => 'yes',
	'moksafowo_payuni_payment_merchant_id_test' => 'LOCALTEST',
	'moksafowo_payuni_payment_hashkey_test'     => str_repeat( 'k', 32 ),
	'moksafowo_payuni_payment_hashiv_test'      => str_repeat( 'i', 16 ),
);
$keep = array();
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}

$order = wc_create_order();
$order->update_meta_data( '_moksafowo_test', 'yes' );
$order->set_payment_method( 'moksafowo_payuni_credit' );
$order->set_total( 100 );
$order->save();
$trade = PayuniPayment::build_payuni_order_no( $order->get_id() );

$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$url  = 'http://' . ( $host ? $host : 'wp' ) . '/?wc-api=moksafowo_payuni_payment';
// 測試環境可能擋掉所有對外連線，只放行本機這個網址。
add_filter( 'pre_http_request', static fn( $pre, $args, $to ) => $to === $url ? false : $pre, PHP_INT_MAX, 3 );
$send = static function ( array $info, string $hash = '' ) use ( $url ): array {
	$enc = PayuniPayment::encrypt( $info );
	$r   = wp_remote_post(
		$url,
		array(
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => array( 'Host' => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ) ),
			'body'        => array(
				'MerID'       => 'LOCALTEST',
				'Version'     => '1.0',
				'EncryptInfo' => $enc,
				'HashInfo'    => '' !== $hash ? $hash : PayuniPayment::hash_info( $enc ),
			),
		)
	);
	return is_wp_error( $r ) ? array( 0, $r->get_error_message() ) : array( (int) wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ) );
};
$read = static function () use ( $order ) {
	wp_cache_flush();
	return wc_get_order( $order->get_id() );
};
$info = array(
	'MerTradeNo'        => $trade,
	'TradeAmt'          => '100',
	'InvoiceNo'         => 'PU12345678',
	'InvoiceTime'       => '2026-12-23 10:00:00',
	'InvoiceNotifyType' => 'C0401',
	'InvoiceInfo'       => 'amego',
	'InvoiceStatus'     => '1',
);

$bad = $send( $info, str_repeat( 'A', 64 ) );
$ok( 403 === $bad[0] && '' === (string) $read()->get_meta( Keys::PAYUNI_EINVOICE_NO ), '簽章不對：403，不存' );

$res = $send( $info );
$ok( array( 200, 'OK' ) === $res, '開立通知：HTTP ' . $res[0] . '，內容「' . mb_substr( $res[1], 0, 60 ) . '」' );
$now = $read();
$ok(
	'PU12345678' === $now->get_meta( Keys::PAYUNI_EINVOICE_NO )
	&& '1' === $now->get_meta( Keys::PAYUNI_EINVOICE_STATUS )
	&& '2026-12-23 10:00:00' === $now->get_meta( Keys::PAYUNI_EINVOICE_TIME ),
	'訂單有存發票號碼、狀態、時間'
);
$n   = count( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
$res = $send( $info );
$ok( array( 200, 'OK' ) === $res && count( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) === $n, '重送：一樣回 200 OK，不重複寫備註' );
$res = $send(
	array(
		'InvoiceNotifyType' => 'C0501',
		'InvoiceStatus'     => '5',
	) + $info
);
$ok( array( 200, 'OK' ) === $res && '5' === $read()->get_meta( Keys::PAYUNI_EINVOICE_STATUS ), '作廢通知：200 OK，訂單記成作廢' );

foreach ( $keep as $name => $value ) {
	if ( null === $value ) {
		delete_option( $name );
	} else {
		update_option( $name, $value );
	}
}

WP_CLI::log( "測試單 #{$order->get_id()}（帶 _moksafowo_test）" );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
