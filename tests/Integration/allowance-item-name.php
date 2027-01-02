<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：退款開折讓時，明細名稱是退的商品。攔下送出的要求，不會連出去。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\AmegoInvoice\Operations\Allowance as Amego;
use Moksafowo\Modules\Shared\Invoice\AllowanceItem;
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
foreach ( array( 'sandbox_enabled' => 'no', 'invoice_id' => '12345678', 'app_key' => 'LOCALTEST' ) as $name => $value ) {
	add_filter( 'pre_option_moksafowo_amego_invoice_' . $name, static fn() => $value );
}
$sent = '';
add_filter(
	'pre_http_request',
	static function ( $pre, $args ) use ( &$sent ) {
		$sent = is_array( $args['body'] ?? null ) ? (string) ( $args['body']['data'] ?? '' ) : (string) ( $args['body'] ?? '' );
		return array( 'headers' => array(), 'body' => '{"code":0,"msg":""}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
	},
	1,
	2
);

$order = wc_create_order();
$lines = array();
foreach ( array( '第一項茶葉' => 500, '第二項杯子' => 300 ) as $name => $price ) {
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => $name, 'quantity' => 1, 'subtotal' => $price, 'total' => $price ) );
	$order->add_item( $item );
	$lines[ $name ] = $item;
}
$ship = new WC_Order_Item_Shipping();
$ship->set_props( array( 'method_title' => '宅配', 'total' => 100 ) );
$order->add_item( $ship );
$order->calculate_totals( false );
$order->update_meta_data( Keys::AMEGO_INVOICE_NUMBER, 'AB12345678' );
$order->update_meta_data( Keys::AMEGO_INVOICE_ISSUED_AT, gmdate( 'Y-m-d H:i:s' ) );
$order->save();

$refund = static function ( int $amount, array $items ) use ( $order ): int {
	$r = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $amount, 'line_items' => $items ) );
	if ( is_wp_error( $r ) ) {
		WP_CLI::error( $r->get_error_message() );
	}
	return $r->get_id();
};
$cup  = $lines['第二項杯子']->get_id();
$tea  = $lines['第一項茶葉']->get_id();
$one  = $refund( 100, array( $cup => array( 'qty' => 1, 'refund_total' => 100 ) ) );
$two  = $refund( 200, array( $tea => array( 'qty' => 0, 'refund_total' => 100 ), $cup => array( 'qty' => 0, 'refund_total' => 100 ) ) );
$post = $refund( 50, array( $ship->get_id() => array( 'qty' => 0, 'refund_total' => 50 ) ) );
$bare = $refund( 30, array() );
$order = wc_get_order( $order->get_id() );

$ok( '第二項杯子' === AllowanceItem::name( $order, $one ), '只退第二項：品名是第二項', AllowanceItem::name( $order, $one ) );
$ok( '第一項茶葉、第二項杯子' === AllowanceItem::name( $order, $two ), '退兩項：兩個都寫', AllowanceItem::name( $order, $two ) );
$ok( __( 'Shipping', 'moksa-for-woocommerce' ) === AllowanceItem::name( $order, $post ), '只退運費：品名是運費', AllowanceItem::name( $order, $post ) );
$ok( '第一項茶葉' === AllowanceItem::name( $order, $bare ), '只填金額：用訂單第一項', AllowanceItem::name( $order, $bare ) );
$ok( '第一項茶葉' === AllowanceItem::name( $order, 0 ), '手動開折讓：用訂單第一項', AllowanceItem::name( $order, 0 ) );

$result = Amego::run( $order, 100, $one );
$row    = json_decode( $sent, true )[0]['ProductItem'][0] ?? array();
$ok( '第二項杯子' === ( $row['OriginalDescription'] ?? '' ) && 100 === ( $row['Amount'] ?? 0 ) + ( $row['Tax'] ?? 0 ), '光貿送出的品名和含稅金額', array( $result, $row, $sent ) );

$order->delete( true );
if ( $fail ) {
	WP_CLI::error( "{$fail} 項未通過" );
}
WP_CLI::success( '全部通過' );
