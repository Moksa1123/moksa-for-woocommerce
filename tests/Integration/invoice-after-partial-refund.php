<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：部分退款後才開的綠界發票只列剩下的商品；光貿發票的申報期用台灣時間判斷。
 *
 * 不連發票商。結束時刪除測試訂單。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\EcpayInvoice\Operations\Issue;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Refund\InvoiceSync;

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
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', '不連出去' ) );

$order = wc_create_order();
$lines = array();
foreach ( array( '茶葉' => 2, '杯子' => 1 ) as $name => $qty ) {
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => $name, 'quantity' => $qty, 'subtotal' => 300 * $qty, 'total' => 300 * $qty ) );
	$order->add_item( $item );
	$lines[ $name ] = $item;
}
$ship = new WC_Order_Item_Shipping();
$ship->set_props( array( 'method_title' => '宅配', 'total' => 100 ) );
$order->add_item( $ship );
$order->calculate_totals( false );
$order->save();

$items = static function () use ( $order ): array {
	$o    = wc_get_order( $order->get_id() );
	$rows = ( new ReflectionMethod( Issue::class, 'build_items' ) )->invoke( null, $o, Issue::amount( $o ) );
	return array_map( static fn( $r ) => $r['ItemName'] . ':' . $r['ItemCount'] . ':' . $r['ItemAmount'], $rows );
};
$refund = static function ( int $amount, array $rows ) use ( $order ): void {
	$r = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $amount, 'line_items' => $rows ) );
	if ( is_wp_error( $r ) ) {
		WP_CLI::error( $r->get_error_message() );
	}
};
$ok( array( '茶葉:2:600', '杯子:1:300', '宅配:1:100' ) === $items(), '沒退款：照原樣', $items() );
$refund( 300, array( $lines['茶葉']->get_id() => array( 'qty' => 1, 'refund_total' => 300 ) ) );
$ok( array( '茶葉:1:300', '杯子:1:300', '宅配:1:100' ) === $items(), '退一件茶葉：剩一件 300', $items() );
$refund( 300, array( $lines['杯子']->get_id() => array( 'qty' => 1, 'refund_total' => 300 ) ) );
$ok( array( '茶葉:1:300', '宅配:1:100' ) === $items(), '杯子整項退掉：不列', $items() );
$refund( 50, array( $ship->get_id() => array( 'qty' => 0, 'refund_total' => 50 ) ) );
$ok( array( '茶葉:1:300', '宅配:1:50' ) === $items(), '退一半運費：剩 50', $items() );
$refund( 30, array() );
$rows = $items();
$ok( 3 === count( $rows ) && str_ends_with( $rows[2], ':1:-30' ), '只填金額的退款：補一行 -30', $rows );

$tz = new DateTimeZone( 'Asia/Taipei' );
$at = ( new ReflectionMethod( InvoiceSync::class, 'issued_at' ) );
foreach ( array( array( '2027-03-01 02:00:00', '2027-03-02 10:00:00', true ), array( '2027-02-28 23:00:00', '2027-03-01 01:00:00', false ), array( '2027-01-05 12:00:00', '2027-02-27 12:00:00', true ) ) as list( $issued, $now, $same ) ) {
	$stamp = ( new DateTimeImmutable( $issued, $tz ) )->getTimestamp();
	$order->update_meta_data( Keys::AMEGO_INVOICE_ISSUED_AT, gmdate( 'Y-m-d H:i:s', $stamp ) );
	$got = InvoiceSync::same_period( $at->invoke( null, $order, 'amego' ), ( new DateTimeImmutable( $now, $tz ) )->getTimestamp() );
	$ok( $same === $got, "光貿 台灣時間 {$issued} 開、{$now} 退：" . ( $same ? '同一期' : '不同期' ), $got );
	$order->update_meta_data( Keys::ECPAY_INVOICE_ISSUED_AT, $issued );
	$got = InvoiceSync::same_period( $at->invoke( null, $order, 'ecpay' ), ( new DateTimeImmutable( $now, $tz ) )->getTimestamp() );
	$ok( $same === $got, "綠界 台灣時間 {$issued} 開、{$now} 退：" . ( $same ? '同一期' : '不同期' ), $got );
}

// 排隊重試時已作廢的發票：退款流程記成完成，不寄失敗信。
foreach ( array( 'ecpay', 'ezpay', 'smilepay', 'paynow' ) as $slug ) {
	add_filter( "pre_option_moksafowo_{$slug}_invoice_enabled", static fn() => 'no' );
}
add_filter( 'pre_option_moksafowo_amego_invoice_enabled', static fn() => 'yes' );
$paid = wc_create_order();
$item = new WC_Order_Item_Product();
$item->set_props( array( 'name' => '茶葉', 'quantity' => 1, 'subtotal' => 300, 'total' => 300 ) );
$paid->add_item( $item );
$paid->calculate_totals( false );
$paid->update_meta_data( Keys::INVOICE_PROVIDER, 'amego' );
$paid->update_meta_data( Keys::AMEGO_INVOICE_NUMBER, 'AB12345678' );
$paid->update_meta_data( Keys::AMEGO_INVOICE_ISSUED_AT, gmdate( 'Y-m-d H:i:s' ) );
$paid->save();
$void = wc_create_refund( array( 'order_id' => $paid->get_id(), 'amount' => 300 ) );
$ok( 'todo_void' === wc_get_order( $void->get_id() )->get_meta( Keys::REFUND_INVOICE_STATE ), '同一期全額退：排作廢', wc_get_order( $void->get_id() )->get_meta( Keys::REFUND_INVOICE_STATE ) );
$late = wc_get_order( $paid->get_id() );
$late->update_meta_data( Keys::AMEGO_INVOICE_INVALID_AT, current_time( 'mysql' ) );
$late->save();
InvoiceSync::run( $void->get_id() );
$ok( 'done' === wc_get_order( $void->get_id() )->get_meta( Keys::REFUND_INVOICE_STATE ), '已經作廢的：記成完成', wc_get_order( $void->get_id() )->get_meta( Keys::REFUND_INVOICE_STATE ) );
wc_get_order( $paid->get_id() )->delete( true );

wc_get_order( $order->get_id() )->delete( true );
if ( $fail ) {
	WP_CLI::error( "{$fail} 項未通過" );
}
WP_CLI::success( '全部通過' );
