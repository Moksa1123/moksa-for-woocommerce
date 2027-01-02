<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：同一張訂單不會建出兩張物流單。
 *
 * 綠界、藍新、統一、速買配各測：連線逾時後再按一次、兩個請求同時建、明確退件後可以再建、店家放行後可以再建。
 * 不連物流商。結束時刪除測試訂單和商品。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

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
	'ecpay_shipping_sandbox_enabled'     => 'yes',
	'ecpay_shipping_sandbox_merchant_id' => '',
	'newebpay_shipping_sandbox_enabled'  => 'no',
	'newebpay_shipping_merchant_id'      => 'MS1234567',
	'newebpay_shipping_hash_key'         => str_repeat( 'k', 32 ),
	'newebpay_shipping_hash_iv'          => str_repeat( 'i', 16 ),
	'newebpay_shipping_sender_name'      => '寄件人',
	'newebpay_shipping_sender_cellphone' => '0912345678',
	'smilepay_shipping_sender_name'      => '寄件人',
	'smilepay_shipping_sender_phone'     => '0912345678',
	'smilepay_shipping_sender_cellphone' => '0912345678',
) as $name => $value ) {
	add_filter( 'pre_option_moksafowo_' . $name, static fn() => $value );
}

$product = new WC_Product_Simple();
$product->set_name( '測試茶葉' );
$product->set_regular_price( '300' );
$product->save();

$sent  = array();
$reply = null; // callable( string $url, array $body )：回 WP_Error 或 [ HTTP 狀態, 內容 ]。
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent, &$reply ) {
		$body = is_array( $args['body'] ?? null ) ? $args['body'] : array();
		if ( is_string( $args['body'] ?? null ) ) {
			parse_str( $args['body'], $body );
		}
		$sent[] = $url;
		$got    = $reply( $url, $body );
		return is_wp_error( $got ) ? $got : array(
			'headers'  => array(),
			'body'     => $got[1],
			'response' => array( 'code' => $got[0], 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

// 訂單頁才會掛的動作，指令列要自己掛。
if ( class_exists( \Moksafowo\Modules\Shipping\Order\BookingGuard::class ) ) {
	\Moksafowo\Modules\Shipping\Order\BookingGuard::init();
}

$ops     = 'Moksafowo\\Modules\\%sShipping\\Operations\\%s';
$orders  = array();
$cases   = array(
	'綠界'   => array( 'moksafowo_ecpay_shipping_cvs_711', sprintf( $ops, 'Ecpay', 'CreateOrder' ), '0|測試退件' ),
	'藍新'   => array( 'moksafowo_newebpay_shipping_cvs', sprintf( $ops, 'Newebpay', 'CreateShipment' ), '{"Status":"1199","Message":"測試退件"}' ),
	'統一'   => array( 'moksafowo_payuni_shipping_tcat', sprintf( $ops, 'Payuni', 'CreateOrderUnified' ), '{"Status":"ERR","Message":"測試退件"}' ),
	'速買配' => array( 'moksafowo_smilepay_shipping_tcat', sprintf( $ops, 'Smilepay', 'CreateOrder' ), '<?xml version="1.0"?><R><Status>-1</Status><Desc>測試退件</Desc></R>' ),
);
$make    = static function ( string $method ) use ( $product, &$orders ): WC_Order {
	$order = wc_create_order();
	$order->add_product( $product, 1 );
	$ship = new WC_Order_Item_Shipping();
	$ship->set_props( array( 'method_id' => $method, 'method_title' => '測試運送', 'total' => 60 ) );
	$order->add_item( $ship );
	foreach ( array( 'billing', 'shipping' ) as $side ) {
		$order->{"set_{$side}_first_name"}( '小明' );
		$order->{"set_{$side}_last_name"}( '王' );
		$order->{"set_{$side}_country"}( 'TW' );
		$order->{"set_{$side}_state"}( '台北市' );
		$order->{"set_{$side}_city"}( '中正區' );
		$order->{"set_{$side}_postcode"}( '100' );
		$order->{"set_{$side}_address_1"}( '一路 1 號' );
		$order->{"set_{$side}_phone"}( '0912345678' );
	}
	$order->set_billing_email( 'test@example.com' );
	$order->set_payment_method( 'cod' );
	$order->update_meta_data( Keys::SHIPPING_CVS_STORE_ID, '131386' );
	$order->update_meta_data( Keys::SHIPPING_CVS_STORE_NAME, '測試門市' );
	$order->calculate_totals( false );
	$order->save();
	$orders[] = $order->get_id();
	return $order;
};
$timeout = static fn() => new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );

foreach ( $cases as $label => list( $method, $class, $reject ) ) {
	$smile = '速買配' === $label;
	// 速買配取號（SPPayment）不會成立託運單，只看開託運單那一步。
	$count = static function () use ( &$sent, $smile ): int {
		return count( $smile ? array_filter( $sent, static fn( $u ) => str_contains( $u, 'SPPayment' ) ) : $sent );
	};
	$serial = '<?xml version="1.0"?><R><Status>1</Status><SmilePayNO>S0001</SmilePayNO></R>';

	$order = $make( $method );
	$sent  = array();
	$reply = static fn( $url ) => $smile && str_contains( $url, 'SPPayment' ) ? array( 200, $serial ) : $timeout();
	$first = $class::run( $order );
	$n     = $count();
	$ok( 1 === $n && ! $first['ok'], "{$label}：第一次有送出、逾時", array( $sent, $first ) );
	$class::run( wc_get_order( $order->get_id() ) );
	$ok( 1 === $count(), "{$label}：逾時後再按一次，不再建第二張", $sent );

	if ( ! $smile ) {
		$fresh = wc_get_order( $order->get_id() );
		$menu  = apply_filters( 'woocommerce_order_actions', array(), $fresh );
		$ok( isset( $menu['moksafowo_shipment_not_booked'] ), "{$label}：訂單動作有放行選項", array_keys( $menu ) );
		do_action( 'woocommerce_order_action_moksafowo_shipment_not_booked', $fresh );
		$class::run( wc_get_order( $order->get_id() ) );
		$ok( 2 === $count(), "{$label}：店家放行後可以再建", $sent );
	}

	$order = $make( $method );
	$sent  = array();
	$inner = null;
	$reply = static function () use ( $class, $order, &$inner, $reject ) {
		if ( null === $inner ) {
			$inner = array();
			$inner = $class::run( wc_get_order( $order->get_id() ) );
		}
		return array( 200, $reject );
	};
	$class::run( $order );
	$ok( 1 === count( $sent ) && false === ( $inner['ok'] ?? null ), "{$label}：兩個請求同時建，只送出一次", array( $sent, $inner ) );
	$class::run( wc_get_order( $order->get_id() ) );
	$ok( 2 === count( $sent ), "{$label}：明確退件後可以再建", $sent );
}

/* 已有單號的藍新取貨付款、沒記溫層的綠界舊紀錄：都不再建。 */
$order = $make( 'moksafowo_newebpay_shipping_cvs' );
$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_NO, 'L0001' );
$order->save();
$sent  = array();
$reply = $timeout;
$cases['藍新'][1]::run( $order );
$ok( array() === $sent, '藍新取貨付款：已有單號就不再建', $sent );
$order = $make( 'moksafowo_ecpay_shipping_cvs_711' );
$order->update_meta_data( Keys::ECPAY_LOGISTIC_ID, '1234567' );
$order->save();
$cases['綠界'][1]::run( $order );
$ok( array() === $sent, '綠界：沒記溫層的舊紀錄也算已建', $sent );

foreach ( $orders as $id ) {
	wc_get_order( $id )->delete( true );
}
$product->delete( true );
if ( $fail ) {
	WP_CLI::error( "{$fail} 項未通過" );
}
WP_CLI::success( '全部通過' );
