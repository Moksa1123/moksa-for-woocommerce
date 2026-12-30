<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：綠界 0 元不開發票、LINE Pay 沒填金鑰、支付連信用卡下限、支付連重送通知的備註、
 * 速買配超商退貨領回（真的打到通知網址）。不連任何服務商；訂單結束時刪除。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\EcpayInvoice\Module as EcpayInvoice;
use Moksafowo\Modules\EcpayInvoice\Operations\Issue;
use Moksafowo\Modules\SmilepayShipping\Api\Helper as ShippingHelper;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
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
$sent = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent ) {
		$sent[] = $url;
		return new WP_Error( 'blocked', 'test' );
	},
	10,
	3
);
$ids  = array();
$make = static function ( float $total, string $method = 'bacs' ) use ( &$ids ): WC_Order {
	$order = wc_create_order();
	$order->set_payment_method( $method );
	$order->set_total( $total );
	$order->update_meta_data( Keys::INVOICE_TYPE, 'b2c_carrier' );
	$order->save();
	$ids[] = $order->get_id();
	return $order;
};
$hook   = 'moksafowo_ecpay_invoice_deferred_issue';
$queued = static fn( WC_Order $o ): bool => (bool) as_next_scheduled_action( $hook, array( $o->get_id() ), 'moksa-for-woocommerce' );

// 1. 綠界發票。
foreach ( array( 'paid', 'completed' ) as $when ) {
	$old = static fn() => $when;
	add_filter( 'pre_option_moksafowo_ecpay_invoice_issue_when', $old );
	$zero = $make( 0 );
	EcpayInvoice::maybe_issue( $zero->get_id() );
	$paid = $make( 100 );
	EcpayInvoice::maybe_issue( $paid->get_id() );
	$ok( ! $queued( $zero ) && $queued( $paid ), "綠界（{$when}）：0 元不排開立，100 元照排", array( $queued( $zero ), $queued( $paid ) ) );
	as_unschedule_all_actions( $hook, array( $paid->get_id() ), 'moksa-for-woocommerce' );
	remove_filter( 'pre_option_moksafowo_ecpay_invoice_issue_when', $old );
}
$sent = array();
EcpayInvoice::deferred_issue( $zero->get_id() );
$result = Issue::run( wc_get_order( $zero->get_id() ) );
$fresh  = wc_get_order( $zero->get_id() );
$ok( false === $result['ok'] && array() === $sent && '' === (string) $fresh->get_meta( Keys::ECPAY_INVOICE_RELATE_NUMBER ) && '' === (string) $fresh->get_meta( Keys::INVOICE_LAST_ERROR ), '綠界：0 元手動開也不送出，不記成開立失敗', $result );
Issue::run( wc_get_order( $paid->get_id() ) );
$ok( 1 === count( $sent ), '綠界：100 元照常送出', $sent );

// 2. LINE Pay 沒填金鑰。
foreach ( array( 'channel_id', 'channel_secret', 'sandbox_channel_id', 'sandbox_channel_secret' ) as $name ) {
	delete_option( 'moksafowo_linepay_' . $name );
}
try {
	$request = ( new ReflectionClass( \Moksafowo\Modules\Linepay\Api\PaymentRequest::class ) )->newInstanceWithoutConstructor();
	$args2   = ( new ReflectionMethod( $request, 'build_execute_request_args' ) )->invoke( $request, 'https://example.com/v3/payments/1/confirm', array( 'amount' => 1 ) );
	$ok( '' === $args2['headers']['X-LINE-ChannelId'], 'LINE Pay 沒填金鑰：沒有致命錯誤' );
} catch ( Throwable $e ) {
	$ok( false, 'LINE Pay 沒填金鑰：沒有致命錯誤', $e->getMessage() );
}

// 3. 支付連信用卡。
$card  = new \Moksafowo\Modules\Pchomepay\Gateways\Card();
$call  = static fn( string $name, ...$a ) => ( new ReflectionMethod( $card, $name ) )->invoke( $card, ...$a );
$inst  = static fn() => '1,3,6';
add_filter( 'pre_option_moksafowo_pchomepay_card_installment', $inst );
$ok( 1 === $call( 'min_amount' ), '支付連信用卡：1 元起可用' );
$ok( array() === $call( 'extra_params', $make( 29 ) ) && array( 'card_installment' => '1,3,6' ) === $call( 'extra_params', $make( 30 ) ), '支付連信用卡：29 元不帶分期，30 元照帶' );
remove_filter( 'pre_option_moksafowo_pchomepay_card_installment', $inst );

// 4. 支付連重送的退款通知只寫一則備註。
$o     = $make( 100 );
$apply = new ReflectionMethod( \Moksafowo\Modules\Pchomepay\Api\IpnHandler::class, 'apply_notify' );
$count = static fn( WC_Order $o ): int => count( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ) );
$base  = $count( $o );
foreach ( array( 'R1', 'R1', 'R2' ) as $refund ) {
	$o = wc_get_order( $o->get_id() );
	$apply->invoke( null, $o, 'refund_success', array( 'refund_id' => $refund, 'trade_amount' => '50' ) );
	$o->save();
}
$ok( 2 === $count( $o ) - $base, '支付連：同一筆退款重送只寫一次，另一筆照寫', $count( $o ) - $base );

// 5. 速買配超商通知：貨態 5 退回途中、6 賣家領回。
$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$host = 'http://' . ( $host ? $host : 'wp' );
$old  = get_option( 'moksafowo_smilepay_shipping_enabled' );
update_option( 'moksafowo_smilepay_shipping_enabled', 'yes' );
$send = static function ( WC_Order $order, string $smseid, int $status ) use ( $host ): WC_Order {
	WpOrg\Requests\Requests::post(
		add_query_arg( 'mfk', ShippingHelper::callback_key( $order ), $host . '/?wc-api=moksafowo_smilepay_shipping_status' ),
		array( 'Host' => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ) ),
		array( 'Data_id' => $order->get_id(), 'Smseid' => $smseid, 'Shipstatus' => $status ),
		array( 'timeout' => 60 )
	);
	wp_cache_flush();
	return wc_get_order( $order->get_id() );
};
$cvs = static function ( array $smseids ) use ( $make ): WC_Order {
	$order = $make( 100, 'cod' );
	$item  = new WC_Order_Item_Shipping();
	$item->set_method_id( 'moksafowo_smilepay_shipping_cvs_711' );
	$order->add_item( $item );
	$order->update_meta_data( Keys::SMILEPAY_SHIPPING_KEYED, 'yes' );
	$order->update_meta_data( Keys::SMILEPAY_SHIPPING_NO, $smseids[0] );
	if ( count( $smseids ) > 1 ) {
		$order->update_meta_data( Keys::SMILEPAY_SHIPPING_RECORDS, array_map( static fn( $s ) => array( 'smseid' => $s ), $smseids ) );
	}
	$order->set_status( 'processing' );
	$order->save();
	return $order;
};
$o = $send( $cvs( array( 'A1' ) ), 'A1', 5 );
$ok( 'moksa-unclaimed' === $o->get_status(), '速買配 退回途中：未取件', $o->get_status() );
$o = $send( $o, 'A1', 6 );
$ok( 'cancelled' === $o->get_status(), '速買配 賣家領回：取消', $o->get_status() );
$o = $send( $cvs( array( 'B1', 'B2' ) ), 'B1', 6 );
$ok( 'moksa-unclaimed' === $o->get_status(), '速買配 兩包只領回一包：不取消', $o->get_status() );
$o = $send( $o, 'B2', 6 );
$ok( 'cancelled' === $o->get_status(), '速買配 兩包都領回：取消', $o->get_status() );
false === $old ? delete_option( 'moksafowo_smilepay_shipping_enabled' ) : update_option( 'moksafowo_smilepay_shipping_enabled', $old );

foreach ( $ids as $id ) {
	wc_get_order( $id )->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
