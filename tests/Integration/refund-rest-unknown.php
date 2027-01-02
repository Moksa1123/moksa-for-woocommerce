<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：從 REST API 用 LINE Pay 退款時連線中斷，要記成結果未知、擋住再退一次。
 *
 * 攔下送往 LINE Pay 的要求，不會連出去。結束時刪除測試訂單。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Linepay\Gateways\Credit;
use Moksafowo\Refund\Guard;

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
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $admin->ID );
$gateway = new Credit();
add_filter( 'woocommerce_available_payment_gateways', static fn( $list ) => $list + array( $gateway->id => $gateway ) );
WC()->payment_gateways()->payment_gateways[ $gateway->id ] = $gateway;

// timeout：連線中斷；ok：退款成功；fail：LINE Pay 明確拒絕。
$mode = 'timeout';
$sent = 0;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$mode, &$sent ) {
		if ( ! str_contains( $url, 'line' ) ) {
			return new WP_Error( 'blocked', '不連出去' );
		}
		if ( ! str_contains( $url, '/refund' ) ) {
			return array( 'headers' => array(), 'body' => '{"returnCode":"0000","returnMessage":"OK","info":[]}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
		}
		++$sent;
		$body = 'ok' === $mode ? '{"returnCode":"0000","returnMessage":"OK","info":{"refundTransactionId":9}}' : '{"returnCode":"1165","returnMessage":"refused"}';
		$out  = 'timeout' === $mode ? new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) : array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
		// pre_http_request 短路時 WordPress 不觸發這個，真的連線時會。
		do_action( 'http_api_debug', $out, 'response', 'WpOrg\Requests\Requests', $args, $url );
		return $out;
	},
	1,
	3
);
$ids   = array();
$order = static function () use ( &$ids, $gateway ): WC_Order {
	$o    = wc_create_order();
	$item = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => 'T', 'quantity' => 1, 'subtotal' => 1000, 'total' => 1000 ) );
	$o->add_item( $item );
	$o->calculate_totals( false );
	$o->set_payment_method( $gateway );
	$o->set_transaction_id( '2027010200001' );
	$o->set_status( 'processing' );
	$o->save();
	$ids[] = $o->get_id();
	return $o;
};
$refund = static function ( int $id ): WP_REST_Response {
	$r = new WP_REST_Request( 'POST', "/wc/v3/orders/{$id}/refunds" );
	$r->set_body_params( array( 'amount' => '300', 'api_refund' => true ) );
	return rest_do_request( $r );
};

$a = $order()->get_id();
$b = $order()->get_id();
$c = $order()->get_id();

$r1 = $refund( $a );
$ok( $r1->get_status() >= 400 && 1 === $sent && ! wc_get_order( $a )->get_refunds(), '連線中斷：WooCommerce 沒留退款紀錄', array( $r1->get_status(), $r1->get_data(), $sent ) );
// 同一個請求接著退另一張（批次）。
$mode = 'ok';
$r2   = $refund( $b );
$ok( 201 === $r2->get_status() && 1 === count( wc_get_order( $b )->get_refunds() ), '另一張訂單照常退款', $r2->get_data() );
$mode = 'fail';
$refund( $c );
if ( method_exists( Guard::class, 'finish' ) ) {
	Guard::finish();
}
$ok( 1 === count( Guard::unknown_list( wc_get_order( $a ) ) ), '連線中斷的那張：記成結果未知', Guard::unknown_list( wc_get_order( $a ) ) );
$ok( array() === Guard::unknown_list( wc_get_order( $b ) ), '退款成功的：不記' );
$ok( array() === Guard::unknown_list( wc_get_order( $c ) ), 'LINE Pay 明確拒絕的：不記' );
$mode = 'ok';
$sent = 0;
$r3   = $refund( $a );
$ok( $r3->get_status() >= 400 && 0 === $sent, '連線中斷後再退一次：擋下、沒有送出', array( $r3->get_status(), $sent ) );

foreach ( $ids as $id ) {
	wc_get_order( $id )->delete( true );
}
if ( $fail ) {
	WP_CLI::error( "{$fail} 項未通過" );
}
WP_CLI::success( '全部通過' );
