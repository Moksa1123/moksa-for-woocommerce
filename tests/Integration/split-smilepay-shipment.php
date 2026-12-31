<?php
/**
 * 一張單兩個包裹、速買配超商不排第一包時，後台要能建出超商物流單（只在本機測試站，不連線）。
 * wp eval-file split-smilepay-shipment.php，先開速買配物流。
 *
 * @package Moksafowo
 */

use Moksafowo\Modules\SmilepayShipping\Operations\CreateOrder;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
}
foreach ( array( 'dcvc', 'rvg2c', 'verify_key', 'sender_name', 'sender_phone' ) as $key ) {
	foreach ( array( '', 'sandbox_' ) as $prefix ) {
		add_filter( "pre_option_moksafowo_smilepay_shipping_{$prefix}{$key}", static fn() => 'sender_phone' === $key ? '0912345678' : 'test' );
	}
}
$sent = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent ) {
		parse_str( (string) ( $args['body'] ?? '' ), $body );
		$sent[] = $body;
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => '<?xml version="1.0" encoding="UTF-8"?><SmilePay><Status>1</Status><Desc>ok</Desc><SmilePayNO>S' . count( $sent ) . '</SmilePayNO><paymentno>P1</paymentno><validationno>V1</validationno></SmilePay>',
		);
	},
	10,
	3
);
$bad = 0;
foreach ( array(
	'單一運費＋超商' => array( 'flat_rate', 'moksafowo_smilepay_shipping_cvs_711' ),
	'超商＋單一運費' => array( 'moksafowo_smilepay_shipping_cvs_711', 'flat_rate' ),
	'只有單一運費'   => array( 'flat_rate' ),
) as $label => $methods ) {
	$order = wc_create_order();
	$order->add_product( wc_get_product( wc_get_product_id_by_sku( 'cvs-button' ) ), 1 );
	foreach ( $methods as $method ) {
		$line = new WC_Order_Item_Shipping();
		$line->set_method_id( $method );
		$line->set_method_title( $method );
		$order->add_item( $line );
	}
	$order->set_billing_phone( '0912345678' );
	$order->set_shipping_first_name( '小明' );
	$order->set_shipping_last_name( '測' );
	$order->update_meta_data( Keys::SMILEPAY_SHIPPING_STORE_ID, '123456' );
	$order->update_meta_data( Keys::SMILEPAY_SHIPPING_STORE_NAME, '測試門市' );
	$order->calculate_totals();
	$order->save();
	$sent   = array();
	$result = CreateOrder::run( $order );
	$want   = 1 < count( $methods );
	$pass   = $want === (bool) $result['ok'] && $want === str_starts_with( (string) ( $sent[0]['Logistics_store'] ?? '' ), '123456/' );
	$bad   += $pass ? 0 : 1;
	echo ( $pass ? 'OK  ' : 'NG  ' ) . "速買配建單 {$label}：" . ( $result['ok'] ? '建單成功' : $result['message'] ) . PHP_EOL;
	$order->delete( true );
}
echo $bad ? "{$bad} 項沒過" . PHP_EOL : '速買配建單全部通過' . PHP_EOL;
