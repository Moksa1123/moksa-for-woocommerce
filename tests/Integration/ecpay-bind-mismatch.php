<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：綠界站內付、綁卡、續扣，實收金額和訂單不同。
 *
 * 1. 轉保留並記下實收金額；同一筆重送，訂單和備註都不變。
 * 2. 店家核對後改成處理中，重送不動；核對前又用別家付清，提醒一次。
 * 3. 金額不符、還在保留時又收到另一筆（金額相符、不符、處理中、失敗）：原本那筆的編號都不變，收到錢的才提醒，退款打原本那筆。
 * 4. 金額相符照常付清一次。測試模式只轉保留，不記成收過；續扣用已綁的卡，測試模式也照記。
 *
 * 不連綠界，信只攔下來計數。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Ecpay\Api\BindHandler;
use Moksafowo\Modules\Ecpay\Api\Helper as Ecpay;
use Moksafowo\Modules\Ecpay\Gateways\CreditBind;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\Gateways\TradeLog;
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

$sandbox = 'no';
add_filter(
	'pre_option_moksafowo_ecpay_sandbox_enabled',
	static function () use ( &$sandbox ) {
		return $sandbox;
	},
	PHP_INT_MAX
);
$sent = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent ) {
		$sent[ $url ] = $args['body'] ?? '';
		return new WP_Error( 'test', 'no network' );
	},
	PHP_INT_MAX,
	3
);
$alerts = array();
add_filter(
	'pre_wp_mail',
	static function ( $pre, $mail ) use ( &$alerts ) {
		if ( preg_match( '/重複扣款|又收到|核對|charged twice|check the payment/ui', (string) $mail['subject'] ) ) {
			$alerts[] = $mail['subject'];
		}
		return true;
	},
	PHP_INT_MAX,
	2
);

$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$ids   = array();
$make  = static function () use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( 'moksafowo_ecpay_credit' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_total( '100' );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$pay   = static fn( int $id, int $amount, bool $renewal = false ) => BindHandler::apply_result( $fresh( $id ), array( 'RtnCode' => 1, 'OrderInfo' => array( 'TradeStatus' => '1', 'TradeNo' => 'EC' . $id, 'TradeAmt' => $amount ) ), false, $renewal );
$notes = static fn( int $id ): array => array_map( static fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $id ) ) );
$wrong = static fn( int $id ): int => count( preg_grep( '/與訂單金額 .* 不符|does not match the order total/u', $notes( $id ) ) );
$log   = static fn( int $id ): array => array( array_map( static fn( $r ) => $r['amount'] ?? null, TradeLog::all( $fresh( $id ) ) ), TradeLog::booked( $fresh( $id ) ) );
$state = static fn( int $id ): array => array( $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id(), $log( $id ), $notes( $id ) );

foreach ( array( '站內付、綁卡' => false, '續扣' => true ) as $name => $renewal ) {
	$id = $make();
	$pay( $id, 70, $renewal );
	$ok( $fresh( $id )->has_status( 'on-hold' ) && 1 === $wrong( $id ), "{$name}：金額不符，保留、備註一則", $state( $id ) );
	$ok( array( array( "EC{$id}" => 70.0 ), array( "EC{$id}" ) ) == $log( $id ), "{$name}：金額不符，記下實收 70 元", $log( $id ) );
	$was = $state( $id );
	$pay( $id, 70, $renewal );
	$ok( $was === $state( $id ), "{$name}：金額不符，重送什麼都不變", $state( $id ) );
	$fresh( $id )->update_status( 'processing' );
	$was = $state( $id );
	$pay( $id, 70, $renewal );
	$ok( $was === $state( $id ), "{$name}：店家核對後重送，什麼都不變", $state( $id ) );

	$id = $make();
	$pay( $id, 70, $renewal );
	$alerts = array();
	$order  = $fresh( $id );
	$order->set_payment_method( 'other_gateway' );
	$order->set_payment_method_title( '別家' );
	$order->save();
	$fresh( $id )->payment_complete( 'OTHER' . $id );
	$ok( 1 === count( $alerts ), "{$name}：核對前又用別家付清，提醒一次", array( $alerts, $state( $id ) ) );

	$id = $make();
	$pay( $id, 100, $renewal );
	$pay( $id, 100, $renewal );
	$ok( $fresh( $id )->is_paid() && array( array( "EC{$id}" => 100.0 ), array( "EC{$id}" ) ) == $log( $id ) && 0 === $wrong( $id ), "{$name}：金額相符，付清一次", $state( $id ) );
}

// 金額不符、還在等店家核對，又收到另一筆。
$first = static fn( int $id ): array => array( $fresh( $id )->get_transaction_id(), $fresh( $id )->get_meta( Keys::ECPAY_TRADE_NO ), $fresh( $id )->get_meta( Keys::ECPAY_MERCHANT_TRADE_NO ), $fresh( $id )->get_meta( Keys::ECPAY_CARD_LAST4 ), $fresh( $id )->get_status() );
$trade = static function ( int $id, string $no, int $amount, int $code = 1 ) use ( $fresh ): void {
	BindHandler::apply_result(
		$fresh( $id ),
		array(
			'RtnCode'   => $code,
			'RtnMsg'    => 'test',
			'OrderInfo' => array( 'TradeStatus' => 1 === $code ? '1' : '0', 'TradeNo' => $no . $id, 'MerchantTradeNo' => 'M' . $no . $id, 'TradeAmt' => $amount ),
			'CardInfo'  => array( 'Card4No' => 'T1' === $no ? '1111' : '2222' ),
		)
	);
};
foreach ( array( '金額相符' => array( 100, 1, 1 ), '金額也不符' => array( 80, 1, 1 ), '還在處理中' => array( 100, 10300066, 0 ), '付款失敗' => array( 100, 10100058, 0 ) ) as $how => list( $amount, $code, $told ) ) {
	$id = $make();
	$trade( $id, 'T1', 70 );
	$want = array( "T1{$id}", "T1{$id}", "MT1{$id}", '1111', 'on-hold' );
	$ok( $want === $first( $id ), "保留中：第一筆記好（{$how}）", $first( $id ) );
	$alerts = array();
	$trade( $id, 'T2', $amount, $code );
	$ok( $want === $first( $id ), "保留中又收到第二筆、{$how}：第一筆的編號都不變", $first( $id ) );
	$ok( $told === count( $alerts ), "保留中又收到第二筆、{$how}：提醒 {$told} 次", $alerts );
	$trade( $id, 'T2', $amount, $code );
	$ok( $want === $first( $id ) && $told === count( $alerts ), "保留中第二筆重送、{$how}：不變、不再提醒", array( $first( $id ), $alerts ) );
	$sent = array();
	( new CreditBind() )->process_refund( $id, 70 );
	$asked = '';
	foreach ( $sent as $body ) {
		$asked .= urldecode( (string) openssl_decrypt( (string) ( json_decode( (string) $body, true )['Data'] ?? '' ), 'aes-128-cbc', Ecpay::hash_key(), 0, Ecpay::hash_iv() ) );
	}
	$ok( str_contains( $asked, "\"T1{$id}" ) && str_contains( $asked, "MT1{$id}" ) && ! str_contains( $asked, "T2{$id}" ), "保留中又收到第二筆、{$how}：退款送出的是第一筆", $asked );
}

// 付清後全額退款，又收到另一筆。
$id = $make();
$trade( $id, 'T1', 100 );
wc_create_refund( array( 'order_id' => $id, 'amount' => 100 ) );
$want   = array( "T1{$id}", "T1{$id}", "MT1{$id}", '1111', 'refunded' );
$was    = $first( $id );
$alerts = array();
$trade( $id, 'T2', 100 );
$ok( $want === $was && $want === $first( $id ) && 1 === count( $alerts ), '全額退款後又收到第二筆：第一筆的編號都不變，提醒一次', array( $was, $first( $id ), $alerts ) );

$sandbox = 'yes';
$id      = $make();
$pay( $id, 70 );
$ok( $fresh( $id )->has_status( 'on-hold' ) && array() === $log( $id )[0], '測試模式：只轉保留，不記成收過', $state( $id ) );
$id = $make();
$pay( $id, 70, true );
$ok( $fresh( $id )->has_status( 'on-hold' ) && array( "EC{$id}" ) === array_keys( $log( $id )[0] ), '測試模式的續扣：照常記下', $state( $id ) );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
