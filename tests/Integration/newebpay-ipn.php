<?php
/**
 * 整合測試（測試站 wp eval-file）：藍新通知商店代號比對、已付款訂單的各種通知、入帳前 filter。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Newebpay\Api\Helper;
use Moksafowo\Modules\Newebpay\Api\IpnHandler;
use Moksafowo\Order\Meta\Keys;

$fail  = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fail ): void {
	if ( $ok ) {
		WP_CLI::log( "OK  {$label}" );
	} else {
		++$fail;
		WP_CLI::warning( "NG  {$label} {$detail}" );
	}
};
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$notes = static function ( int $id ): int {
	wp_cache_flush();
	return count( wc_get_order_notes( [ 'order_id' => $id ] ) );
};
$send  = static function ( array $result, string $status = 'SUCCESS' ): array {
	$plain  = wp_json_encode(
		[
			'Status'  => $status,
			'Message' => 'test',
			'Result'  => $result,
		]
	);
	$pad    = 32 - ( strlen( $plain ) % 32 );
	$cipher = openssl_encrypt( $plain . str_repeat( chr( $pad ), $pad ), 'aes-256-cbc', Helper::hash_key(), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, Helper::hash_iv() );
	$hex    = bin2hex( $cipher );
	$res    = wp_remote_post(
		add_query_arg( 'wc-api', 'moksafowo_newebpay_payment', home_url( '/' ) ),
		[
			'timeout'   => 30,
			'sslverify' => false,
			'body'      => [
				'Status'     => $status,
				'MerchantID' => Helper::merchant_id(),
				'TradeInfo'  => $hex,
				'TradeSha'   => Helper::generate_trade_sha( $hex ),
			],
		]
	);
	return [ wp_remote_retrieve_response_code( $res ), trim( wp_remote_retrieve_body( $res ) ) ];
};

WP_CLI::log( 'sandbox=' . ( Helper::is_sandbox() ? 'yes' : 'no' ) . ' merchant=' . ( '' !== Helper::merchant_id() ? 'set' : 'empty' ) );

// 已付款的測試單：交易 T1、金額 500。
$order = wc_create_order();
$order->set_payment_method( 'moksafowo_newebpay_credit' );
$order->set_total( 500 );
$order->update_meta_data( '_moksafowo_test', 'yes' );
$mtn = 'MT' . $order->get_id() . 'R' . wp_rand( 1000, 9999 );
$order->update_meta_data( Keys::NEWEBPAY_MERCHANT_ORDER_NO, $mtn );
$order->save();
$order->payment_complete( 'T1' );
$order->update_meta_data( Keys::NEWEBPAY_PAID_AMT, 500 );
$order->save();
$id = $order->get_id();
WP_CLI::log( "test order {$id} {$mtn}" );

$base = [
	'MerchantID'      => Helper::merchant_id(),
	'MerchantOrderNo' => $mtn,
	'TradeNo'         => 'T1',
	'Amt'             => 500,
	'PaymentType'     => 'CREDIT',
	'PayTime'         => '2026-12-12 10:00:00',
];

// 1. 商店代號不符：拒收，訂單不動。
$n0        = $notes( $id );
[ $c, $b ] = $send( array_merge( $base, [ 'MerchantID' => 'MS000000000' ] ) );
$check( 'merchant mismatch rejected', 400 === $c && 'Merchant mismatch' === $b, "{$c} {$b}" );
$check( 'merchant mismatch leaves no note', $notes( $id ) === $n0 );

// 2. 同一筆交易、金額不同：不改狀態、不覆寫實付金額，寫一則備註並記下。
$before    = $fresh( $id )->get_status();
[ $c, $b ] = $send( array_merge( $base, [ 'Amt' => 1 ] ) );
$o         = $fresh( $id );
$check( 'amount mismatch answered OK', 200 === $c && '1|OK' === $b, "{$c} {$b}" );
$check( 'amount mismatch keeps status', $o->get_status() === $before, $o->get_status() );
$check( 'amount mismatch keeps paid amount', 500 === (int) $o->get_meta( Keys::NEWEBPAY_PAID_AMT ), (string) $o->get_meta( Keys::NEWEBPAY_PAID_AMT ) );
$check( 'amount mismatch recorded', 'T1:1' === $o->get_meta( Keys::AMOUNT_MISMATCH_ALERTED ), (string) $o->get_meta( Keys::AMOUNT_MISMATCH_ALERTED ) );
$n1 = $notes( $id );
$check( 'amount mismatch adds a note', $n1 === $n0 + 1, "{$n0}->{$n1}" );
$send( array_merge( $base, [ 'Amt' => 1 ] ) );
$check( 'resent mismatch adds no second note', $notes( $id ) === $n1 );

// 3. 同一則成功通知重送：狀態、交易編號都不變。
[ $c, $b ] = $send( $base );
$o         = $fresh( $id );
$check( 'resent success keeps order', 200 === $c && $o->get_status() === $before && 'T1' === $o->get_transaction_id(), "{$c} {$o->get_status()} {$o->get_transaction_id()}" );

// 4. 另一筆交易也付款成功：記成可能重複扣款，交易編號不變。
$send( array_merge( $base, [ 'TradeNo' => 'T2' ] ) );
$o = $fresh( $id );
$check( 'other trade flagged', str_contains( (string) $o->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ), 'T2' ) || Helper::is_sandbox(), (string) $o->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) );
$check( 'other trade keeps transaction', 'T1' === $o->get_transaction_id() && $o->get_status() === $before );

// 5. 取號封包（沒有 PayTime）送到通知網址：訂單不動。
$send(
	array_merge(
		$base,
		[
			'PayTime'     => '',
			'TradeNo'     => 'T3',
			'PaymentType' => 'VACC',
			'CodeNo'      => '123',
		]
	)
);
$o = $fresh( $id );
$check( 'issued packet keeps order', 'T1' === $o->get_transaction_id() && $o->get_status() === $before && '' === (string) $o->get_meta( Keys::NEWEBPAY_ATM_CODE_NO ) );
$n2     = $notes( $id );
$packet = array_merge(
	$base,
	[
		'PayTime'     => '',
		'TradeNo'     => 'T3',
		'PaymentType' => 'VACC',
		'CodeNo'      => '123',
	]
);
$send( $packet );
$send( $packet );
$check( 'resent issued packet adds no more notes', $notes( $id ) === $n2, "{$n2}->" . $notes( $id ) );

// 5a. 保留中（已取號 T5）的另一張單收到舊的失敗封包：仍是保留中，備註只一則。
$hold = wc_create_order();
$hold->set_payment_method( 'moksafowo_newebpay_atm' );
$hold->set_total( 300 );
$hold->update_meta_data( '_moksafowo_test', 'yes' );
$hmtn = 'MT' . $hold->get_id() . 'R' . wp_rand( 1000, 9999 );
$hold->update_meta_data( Keys::NEWEBPAY_MERCHANT_ORDER_NO, $hmtn );
$hold->set_transaction_id( 'T5' );
$hold->set_status( 'on-hold' );
$hold->save();
$hid  = $hold->get_id();
$hn0  = $notes( $hid );
$fail_packet = [
	'MerchantID'      => Helper::merchant_id(),
	'MerchantOrderNo' => $hmtn,
	'TradeNo'         => 'T4',
	'Amt'             => 300,
	'PaymentType'     => 'CREDIT',
];
$send( $fail_packet, 'MPG03009' );
$send( $fail_packet, 'MPG03009' );
$h = $fresh( $hid );
$check( 'stale failure keeps on-hold order', 'on-hold' === $h->get_status() && 'T5' === $h->get_transaction_id(), $h->get_status() . ' ' . $h->get_transaction_id() );
$check( 'stale failure noted once', $notes( $hid ) === $hn0 + 1, "{$hn0}->" . $notes( $hid ) );
$h->delete( true );

// 5b. 已記下的付款，訂單改成已取消後再送一次：仍是已取消，不轉保留。
$o->update_meta_data( Keys::NEWEBPAY_PAY_TIME, $base['PayTime'] );
$o->set_status( 'cancelled' );
$o->save();
[ $c, $b ] = $send( $base );
$o         = $fresh( $id );
$check( 'recorded payment resent to cancelled order is not processed', 200 === $c && 'cancelled' === $o->get_status() && 'yes' !== $o->get_meta( Keys::PAID_AFTER_CANCEL ), "{$c} {$o->get_status()}" );

// 6. 入帳前 filter：回 false、WP_Error 擋下，回 true 放行（在本行程內呼叫）。
$m = new ReflectionMethod( IpnHandler::class, 'rejected_by_filter' );
add_filter( IpnHandler::ACCEPT_FILTER, '__return_false' );
$check( 'filter false declines', true === $m->invoke( null, [], $o, 'notify' ) );
remove_filter( IpnHandler::ACCEPT_FILTER, '__return_false' );
$wp_error = static fn() => new WP_Error( 'test_decline', 'test' );
add_filter( IpnHandler::ACCEPT_FILTER, $wp_error );
$check( 'filter WP_Error declines', true === $m->invoke( null, [], $o, 'notify' ) );
remove_filter( IpnHandler::ACCEPT_FILTER, $wp_error );
$check( 'no filter accepts', false === $m->invoke( null, [], $o, 'notify' ) );

$o->delete( true );
WP_CLI::log( "test order {$id} deleted" );
WP_CLI::log( 0 === $fail ? 'ALL PASSED' : "{$fail} FAILED" );
