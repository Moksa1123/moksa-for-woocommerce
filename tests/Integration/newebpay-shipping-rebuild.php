<?php
/**
 * 整合測試（測試站 wp eval-file）：藍新物流重建物流單、退款與零元的說明、通知找訂單、列印前檢查。
 *
 * 攔截 HTTP，用測試金鑰加密簽章假的藍新回應，不會連到藍新。會建測試訂單，結束時刪除並還原設定。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\NewebpayShipping\Api\Helper;
use Moksafowo\Modules\NewebpayShipping\Operations\CreateShipment;
use Moksafowo\Modules\NewebpayShipping\Operations\PrintLabel;
use Moksafowo\Order\Meta\Keys;

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};

$options = [
	'moksafowo_newebpay_shipping_sandbox_enabled' => 'no',
	'moksafowo_newebpay_shipping_merchant_id'     => 'MS1234567',
	'moksafowo_newebpay_shipping_hash_key'        => str_repeat( 'k', 32 ),
	'moksafowo_newebpay_shipping_hash_iv'         => str_repeat( 'i', 16 ),
	'moksafowo_newebpay_shipping_sender_name'     => '寄件人',
	'moksafowo_newebpay_shipping_sender_cellphone' => '0912345678',
	'moksafowo_newebpay_shipping_order_prefix'    => '',
	'moksafowo_newebpay_order_prefix'             => '',
];
foreach ( $options as $name => $value ) {
	add_filter( 'pre_option_' . $name, static fn() => $value );
}

$ids   = [];
$calls = [];
$reply = [];
$http  = static function ( $pre, $args, $url ) use ( &$calls, &$reply ) {
	if ( ! str_contains( $url, 'newebpay.com' ) ) {
		return $pre;
	}
	$path    = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	$calls[] = $path;
	$row     = $reply[ $path ] ?? [ '1101', [] ];
	if ( $row instanceof WP_Error ) {
		return $row;
	}
	$body = [
		'Status'  => $row[0],
		'Message' => 'msg-' . $row[0],
	];
	if ( $row[1] ) {
		$body['EncryptData'] = \Moksafowo\Crypto\Aes::encrypt_cbc_hex( wp_json_encode( $row[1] ), Helper::hash_key(), Helper::hash_iv() );
		$body['HashData']    = strtoupper( hash( 'sha256', 'HashKey=' . Helper::hash_key() . '&' . $body['EncryptData'] . '&HashIV=' . Helper::hash_iv() ) );
	}
	return [
		'headers'  => [],
		'cookies'  => [],
		'filename' => null,
		'response' => [
			'code'    => 200,
			'message' => 'OK',
		],
		'body'     => wp_json_encode( $body ),
	];
};
add_filter( 'pre_http_request', $http, 10, 3 );

$make  = static function ( string $payment, float $total, array $meta = [], string $method = 'moksafowo_newebpay_shipping_cvs' ) use ( &$ids ): WC_Order {
	$order = wc_create_order();
	$fee   = new WC_Order_Item_Fee();
	$fee->set_name( 'test' );
	$fee->set_total( (string) $total );
	$order->add_item( $fee );
	$ship = new WC_Order_Item_Shipping();
	$ship->set_method_id( $method );
	$ship->set_method_title( 'test' );
	$order->add_item( $ship );
	$order->set_billing_first_name( '小明' );
	$order->set_billing_last_name( '王' );
	$order->set_billing_phone( '0912345678' );
	$order->set_payment_method( $payment );
	$order->set_total( (string) $total );
	$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_ID, '123456' );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->set_status( 'processing' );
	$order->save();
	$ids[] = $order->get_id();
	return $order;
};
$paid  = static function ( array $more = [] ) use ( $make ): array {
	$order = $make( 'moksafowo_newebpay_credit', 300 );
	$mtn   = $order->get_id() . 'Rabc123';
	foreach ( [
		Keys::NEWEBPAY_PAY_TIME          => '2026-01-01 00:00:00',
		Keys::NEWEBPAY_PAID_AMT          => '300',
		Keys::NEWEBPAY_PAID_MTN          => $mtn,
		Keys::NEWEBPAY_MERCHANT_ORDER_NO => $mtn,
	] + $more as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->save();
	return [ $order, $mtn ];
};
$run   = static function ( WC_Order $order ) use ( &$calls ): array {
	$calls = [];
	return CreateShipment::run( wc_get_order( $order->get_id() ) );
};
$t     = static fn( string $s ): string => translate( $s, 'moksa-for-woocommerce' );

// 1. 重建物流單。
[ $order, $mtn ]          = $paid();
$reply['createShipment'] = [ 'SUCCESS', [ 'TradeNo' => 'T100', 'LgsType' => 'C2C', 'ShipType' => '1', 'TradeType' => '3' ] ];
$r                        = $run( $order );
$ok( $r['ok'] && [ 'createShipment' ] === $calls, '第一次建立：成功', [ $r, $calls ] );
$r = $run( $order );
$ok( ! $r['ok'] && [] === $calls && str_contains( $r['message'], 'T100' ), '已有物流單：不送出，訊息附單號', [ $r, $calls ] );

foreach ( [ '1103', '1116' ] as $code ) {
	[ $order, $mtn ]          = $paid();
	$reply['createShipment'] = [ $code, [] ];
	$reply['queryShipment']  = [ 'SUCCESS', [ 'MerchantOrderNo' => $mtn, 'TradeNo' => 'T200', 'LgsNo' => 'L200', 'LgsType' => 'C2C', 'ShipType' => '2', 'TradeType' => 3 ] ];
	$r                        = $run( $order );
	$fresh                    = wc_get_order( $order->get_id() );
	$ok( ! $r['ok'] && str_contains( $r['message'], 'L200' ) && 'L200' === $fresh->get_meta( Keys::NEWEBPAY_SHIPPING_LGS_NO ) && $mtn === $fresh->get_meta( Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO ) && '2' === (string) $fresh->get_meta( Keys::NEWEBPAY_SHIPPING_SHIP_TYPE ), $code . '：查回原本那張接回訂單', [ $r, $calls ] );
}
[ $order, $mtn ]         = $paid();
$reply['queryShipment'] = [ 'SUCCESS', [ 'MerchantOrderNo' => '999Rffffff', 'TradeNo' => 'T300' ] ];
$r                       = $run( $order );
$ok( ! $r['ok'] && '' === (string) wc_get_order( $order->get_id() )->get_meta( Keys::NEWEBPAY_SHIPPING_LGS_NO ) && ! str_contains( $r['message'], 'T300' ), '查回來的是別的單號：不接', $r );
$reply['queryShipment'] = new WP_Error( 'x', 'timeout' );
$r                       = $run( $order );
$ok( ! $r['ok'] && str_contains( $r['message'], $t( 'NewebPay already has a shipment for this payment and accepts only one per payment. Check it, or change its store, in the NewebPay merchant dashboard.' ) ), '查不回來：請店家到藍新後台看', $r );

$cod                     = $make( 'cod', 300 );
$reply['createShipment'] = [ 'SUCCESS', [ 'TradeNo' => 'T400', 'LgsType' => 'C2C' ] ];
$run( $cod );
$reply['createShipment'] = [ 'SUCCESS', [ 'TradeNo' => 'T401', 'LgsType' => 'C2C' ] ];
$r                       = $run( $cod );
$ok( ! $r['ok'] && [] === $calls && str_contains( $r['message'], 'T400' ), '取貨付款：已有物流單又按一次，不送出', [ $r, $calls ] );
$again = wc_get_order( $cod->get_id() );
$again->delete_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_NO );
$again->save();
$r = $run( $cod );
$ok( $r['ok'] && 'T401' === $r['lgs_no'], '取貨付款：刪掉紀錄後可以重建，用新單號', $r );

// 2. 沒有錢要收時的說明。
$free = $make( 'cod', 0 );
$r    = $run( $free );
$ok( [] === $calls && $t( 'This order has nothing to pay. NewebPay only ships orders paid through NewebPay or paid at pickup, so use another shipping service.' ) === $r['message'], '零元貨到付款', $r );
$back = $make( 'cod', 300 );
wc_create_refund(
	[
		'order_id' => $back->get_id(),
		'amount'   => 300,
	]
);
$r = $run( $back );
$ok( [] === $calls && $t( 'This order has been fully refunded, so there is nothing to collect at pickup and NewebPay cannot create a shipment for it.' ) === $r['message'], '全額退款', $r );
$other = $make( 'bacs', 300 );
$r     = $run( $other );
$ok( $t( 'NewebPay only creates pickup-without-payment shipments for orders paid through NewebPay. This order was paid another way, so use cash on pickup or another shipping service.' ) === $r['message'], '別種付款：原本的說明不變', $r );

// 3. 通知找訂單：沒有存單號時的退路。藍新金流也啟用時結果要一樣。
'yes' === get_option( 'moksafowo_newebpay_enabled' ) || ( new \Moksafowo\Modules\Newebpay\Module() )->boot();
$ok( 0 === Helper::parse_order_id( 'NOSUCH' ) && 0 === Helper::parse_order_id( '999999999Rabcdef' ), '找不到訂單的單號：回 0，不中斷' );
$a = $make( 'cod', 300 );
$ok( $a->get_id() === Helper::parse_order_id( $a->get_id() . 'Rabcdef' ), '沒存單號：用訂單編號找到', Helper::parse_order_id( $a->get_id() . 'Rabcdef' ) );
$b = $make( 'cod', 300, [], 'flat_rate' );
$ok( 0 === Helper::parse_order_id( $b->get_id() . 'Rabcdef' ), '不是用藍新物流的訂單：不採用', Helper::parse_order_id( $b->get_id() . 'Rabcdef' ) );
$c = $make( 'cod', 300, [ Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO => 'OTHERR1' ] );
$ok( 0 === Helper::parse_order_id( $c->get_id() . 'Rabcdef' ), '訂單記著另一張物流單：不採用', Helper::parse_order_id( $c->get_id() . 'Rabcdef' ) );
// 金流前綴是純數字時，「前綴＋訂單編號」可能剛好等於另一張訂單的編號。
$wrong      = $make( 'cod', 300 );
[ $source ] = $paid();
$mtn        = $wrong->get_id() . 'Rabc999';
$source->update_meta_data( Keys::NEWEBPAY_MERCHANT_ORDER_NO, $mtn );
$source->save();
$ok( $source->get_id() === Helper::parse_order_id( $mtn ), '純數字前綴：找真的送過這個單號的訂單', Helper::parse_order_id( $mtn ) );

// 4. 列印前檢查。
[ $order, $mtn ] = $paid( [ Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO => 'X' ] );
$check           = static function ( $answer ) use ( &$reply, &$calls, $order ): array {
	$reply['queryShipment'] = $answer;
	$calls                  = [];
	return PrintLabel::problems( [ $order->get_id(), $order->get_id() ] );
};
$ok( [] === $check( [ 'SUCCESS', [ 'MerchantOrderNo' => 'X' ] ] ), '查得到：照常列印' );
$p = $check( [ '1109', [] ] );
$ok( 2 === count( $p ) && str_contains( $p[0], '#' . $order->get_order_number() ), '查無物流單：列出訂單編號', $p );
$p = $check( [ '4104', [] ] );
$ok( 1 === count( $p ) && 1 === count( $calls ) && str_contains( $p[0], '4104' ), '金鑰不對：查一次就停', [ $p, $calls ] );
$ok( [] === $check( [ '4101', [] ] ) && [] === $check( new WP_Error( 'x', 'timeout' ) ), '主機 IP 受限或連線失敗：不擋列印' );

remove_filter( 'pre_http_request', $http, 10 );
foreach ( $ids as $id ) {
	$o = wc_get_order( $id );
	if ( $o ) {
		$o->delete( true );
	}
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
