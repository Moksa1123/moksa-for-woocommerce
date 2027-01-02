<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：同一張續扣單不會扣兩次。
 *
 * 五家各測：兩個請求同時扣、扣到一半中斷後重跑、明確失敗後可以再扣、扣款成功只入帳一次。
 * 金流回應由測試產生，不連出去。結束時刪除測試訂單。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Linepay\LinePay;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
}
$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
		return;
	}
	++$fail;
	WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
};
add_filter( 'pre_wp_mail', '__return_true' );
foreach ( array(
	'ecpay_sandbox_enabled'                => 'yes',
	'ecpay_sandbox_merchant_id'            => '',
	'ecpay_sandbox_hash_key'               => '',
	'ecpay_sandbox_hash_iv'                => '',
	'payuni_payment_testmode_enabled'      => 'no',
	'payuni_payment_merchant_id'           => 'LOCALTEST',
	'payuni_payment_hashkey'               => str_repeat( 'k', 32 ),
	'payuni_payment_hashiv'                => str_repeat( 'i', 16 ),
	'tappay_sandbox_enabled'               => 'no',
	'tappay_partner_key'                   => 'pk',
	'tappay_merchant_id'                   => 'mid',
	'shopline_payments_sandbox_enabled'    => 'no',
	'shopline_payments_merchant_id'        => 'mid',
	'shopline_payments_api_key'            => 'key',
) as $name => $value ) {
	add_filter( 'pre_option_moksafowo_' . $name, static fn() => $value );
}
if ( empty( LinePay::$channel_info ) ) {
	LinePay::$channel_info = array();
}
foreach ( array( 'real', 'sandbox', 'production' ) as $env ) {
	LinePay::$channel_info[ $env ] = array( 'channel_id' => 'id', 'channel_secret' => 'secret' );
}
$line = 'Moksafowo\\Modules\\Linepay\\Gateways\\Credit';
$line = new $line();
WC()->payment_gateways()->payment_gateways[ $line->id ] = $line;

$e_enc = ( new ReflectionMethod( 'Moksafowo\\Modules\\Ecpay\\Api\\Ecpg', 'encrypt' ) );
$e_dec = ( new ReflectionMethod( 'Moksafowo\\Modules\\Ecpay\\Api\\Ecpg', 'decrypt' ) );
/* 每家：扣款網址、續扣單要有的欄位、成功和明確失敗的回應。 */
$all = array(
	'Ecpay'            => array(
		'url'  => 'CreatePaymentWithCardID',
		'id'   => 'moksafowo_ecpay_credit_bind',
		'meta' => array( Keys::ECPAY_BIND_CARD_ID => 'C1', Keys::ECPAY_BIND_MEMBER_ID => 'M1' ),
		'say'  => static function ( bool $paid, array $args ) use ( $e_enc, $e_dec ): array {
			$no = $e_dec->invoke( null, json_decode( $args['body'], true )['Data'] )['OrderInfo']['MerchantTradeNo'];
			return array( 'TransCode' => 1, 'Data' => $e_enc->invoke( null, $paid ? array( 'RtnCode' => 1, 'RtnMsg' => 'ok', 'OrderInfo' => array( 'MerchantTradeNo' => $no, 'TradeNo' => 'E1', 'TradeAmt' => 300, 'TradeStatus' => '1' ) ) : array( 'RtnCode' => 999, 'RtnMsg' => '失敗' ) ) );
		},
	),
	'Payuni'           => array(
		'url'  => 'payuni.com.tw/api/credit',
		'id'   => 'moksafowo_payuni_credit',
		'meta' => array( Keys::PAYUNI_CREDIT_TOKEN_ID => 'H1' ),
		'say'  => static function ( bool $paid, array $args ): array {
			$info = PayuniPayment::decrypt( $args['body']['EncryptInfo'] );
			$enc  = PayuniPayment::encrypt( array( 'Status' => $paid ? 'SUCCESS' : 'CREDIT01', 'Message' => 'm', 'MerID' => 'LOCALTEST', 'MerTradeNo' => $info['MerTradeNo'], 'TradeNo' => 'P1', 'TradeAmt' => '300', 'TradeStatus' => $paid ? '1' : '2', 'PaymentType' => '1' ) );
			return array( 'Status' => $paid ? 'SUCCESS' : 'CREDIT01', 'MerID' => 'LOCALTEST', 'EncryptInfo' => $enc, 'HashInfo' => PayuniPayment::hash_info( $enc ) );
		},
	),
	'Tappay'           => array(
		'url'  => 'pay-by-token',
		'id'   => 'moksafowo_tappay_credit',
		'meta' => array( Keys::TAPPAY_CARD_KEY => 'K1', Keys::TAPPAY_CARD_TOKEN => 'T1' ),
		'say'  => static fn( bool $paid ): array => $paid ? array( 'status' => 0, 'msg' => 'ok', 'rec_trade_id' => 'T1' ) : array( 'status' => 10003, 'msg' => '失敗' ),
	),
	'ShoplinePayments' => array(
		'url'  => 'payment/create',
		'id'   => 'moksafowo_shopline_card',
		'meta' => array( Keys::SLP_CUSTOMER_ID => 'U1', Keys::SLP_INSTRUMENT_ID => 'I1' ),
		'say'  => static fn( bool $paid ): array => array( 'status' => $paid ? 'SUCCEEDED' : 'FAILED', 'tradeOrderId' => 'S1' ),
	),
	'Linepay'          => array(
		'url'  => 'preapprovedPay',
		'id'   => $line->id,
		'meta' => array( Keys::LINEPAY_REGKEY => 'R1' ),
		'say'  => static fn( bool $paid ): array => $paid ? array( 'returnCode' => '0000', 'returnMessage' => 'ok', 'info' => array( 'transactionId' => 'L1' ) ) : array( 'returnCode' => '1199', 'returnMessage' => '失敗' ),
	),
);
$now   = null;
$sent  = 0;
$reply = null;
$bodies = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$now, &$sent, &$reply, &$bodies ) {
		if ( ! str_contains( $url, $now['url'] ) && ! ( 'preapprovedPay' === $now['url'] && str_contains( strtolower( $url ), 'preapproved' ) ) ) {
			return new WP_Error( 'blocked', '不連出去' );
		}
		++$sent;
		$bodies[] = (string) ( is_string( $args['body'] ) ? $args['body'] : '' );
		$got = $reply( $args );
		return array( 'headers' => array(), 'body' => wp_json_encode( $got ), 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);
$orders = array();
$make   = static function () use ( &$now, &$orders ): int {
	$order = wc_create_order();
	$item  = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => '茶葉', 'quantity' => 1, 'subtotal' => 300, 'total' => 300 ) );
	$order->add_item( $item );
	$order->set_billing_first_name( '測試' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_billing_phone( '0912345678' );
	$order->set_payment_method( $now['id'] );
	foreach ( $now['meta'] as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->calculate_totals( false );
	$order->set_status( 'pending' );
	$order->save();
	$orders[] = $order->get_id();
	return $order->get_id();
};
$done = array();
add_action(
	'woocommerce_payment_complete',
	static function ( $id ) use ( &$done ): void {
		$done[] = (int) $id;
	}
);

foreach ( $all as $name => $now ) {
	$class  = "Moksafowo\\Modules\\{$name}\\SubscriptionRenewal";
	$charge = static fn( int $id ) => $class::charge( 300, wc_get_order( $id ) );
	$state  = static fn( int $id ): string => wc_get_order( $id )->get_status();

	// 成功；扣款途中另一個請求也來扣。
	$id     = $make();
	$sent   = 0;
	$done   = array();
	$nested = false;
	$reply  = static function ( array $args ) use ( $charge, $id, $now, &$nested ): array {
		if ( ! $nested ) {
			$nested = true;
			$charge( $id );
		}
		return $now['say']( true, $args );
	};
	$charge( $id );
	$ok( 1 === $sent, "{$name}：兩個請求同時扣，只扣一次", $sent );
	$ok( wc_get_order( $id )->is_paid() && 1 === count( $done ), "{$name}：扣款成功只入帳一次", array( $state( $id ), $done ) );
	$charge( $id );
	$ok( 1 === $sent, "{$name}：已付款的不再扣", $sent );

	// 明確失敗後可以再扣。
	$id    = $make();
	$sent  = 0;
	$reply = static fn( array $args ): array => $now['say']( false, $args );
	$charge( $id );
	$ok( 'failed' === $state( $id ), "{$name}：明確失敗", $state( $id ) );
	$reply = static fn( array $args ): array => $now['say']( true, $args );
	$charge( $id );
	$ok( 2 === $sent && wc_get_order( $id )->is_paid(), "{$name}：失敗後可以再扣", array( $sent, $state( $id ) ) );

	// 送出後程式中斷。
	$id    = $make();
	$sent  = 0;
	$reply = static function (): array {
		throw new Error( '中斷' );
	};
	try {
		$charge( $id );
	} catch ( Throwable $e ) {
		unset( $e );
	}
	$reply = static fn( array $args ): array => $now['say']( true, $args );
	$charge( $id );
	if ( 'Linepay' === $name ) {
		// LINE Pay 用同一個單號重送，對方會擋第二次扣款。
		$refs = array_unique( array_map( static fn( $b ) => json_decode( $b, true )['orderId'] ?? '', array_slice( $bodies, -2 ) ) );
		$ok( 2 === $sent && 1 === count( $refs ) && '' !== $refs[0], "{$name}：中斷後重跑沿用同一單號", $refs );
		continue;
	}
	$ok( 1 === $sent && 'on-hold' === $state( $id ), "{$name}：中斷後重跑不再扣，改成保留", array( $sent, $state( $id ) ) );
	// 店家查過沒扣到，改回待付款後可以再扣。
	wc_get_order( $id )->update_status( 'pending' );
	$charge( $id );
	$ok( 2 === $sent && wc_get_order( $id )->is_paid(), "{$name}：店家改回待付款後可以再扣", array( $sent, $state( $id ) ) );
}

foreach ( $orders as $id ) {
	wc_get_order( $id )->delete( true );
}
if ( $fail ) {
	WP_CLI::error( "{$fail} 項未通過" );
}
WP_CLI::success( '全部通過' );
