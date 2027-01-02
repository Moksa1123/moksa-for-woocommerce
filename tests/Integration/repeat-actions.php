<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：同一個動作重送、中斷後再做，不會做兩次。
 *
 * 1. 統一舊式運送方式建單：逾時後再按不送第二張；明確退件可以再建。
 * 2. 手動開折讓：同金額連按只開一張；失敗的可以馬上再試。
 * 3. 藍新先享後付請款：訂單物件是舊的也不會再請一次。
 * 4. Shopline 退款：同一秒建的兩筆退款，單號用最新那筆。
 * 5. 訂閱用的鎖：拿著時別人拿不到、放掉後拿得到、逾時可以接手。
 *
 * 6. 速買配黑貓：上次逾時留下的序號被退回，先停下來讓店家查，放行後才換新序號。
 * 7. 不支援折讓的發票服務，開票待確認的按鈕也要能用。
 *
 * 不連外部服務。結束時刪除測試訂單。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Newebpay\Admin\BnplSettle;
use Moksafowo\Modules\PayuniShipping\Api\ShippingRequest;
use Moksafowo\Modules\Shared\Invoice\AllowanceGuard;
use Moksafowo\Modules\ShoplinePayments\Gateways\CardGateway;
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
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
foreach ( array(
	'newebpay_sandbox_enabled'          => 'no',
	'newebpay_merchant_id'              => 'MS1234567',
	'newebpay_hash_key'                 => str_repeat( 'k', 32 ),
	'newebpay_hash_iv'                  => str_repeat( 'i', 16 ),
	'shopline_payments_sandbox_enabled' => 'no',
	'shopline_payments_merchant_id'     => 'LOCALTEST',
	'shopline_payments_api_key'         => 'LOCALTEST',
	'smilepay_shipping_sender_name'      => '寄件人',
	'smilepay_shipping_sender_phone'     => '0912345678',
	'smilepay_shipping_sender_cellphone' => '0912345678',
) as $name => $value ) {
	add_filter( 'pre_option_moksafowo_' . $name, static fn() => $value );
}
$sent  = array();
$reply = static fn() => array( 200, '{}' );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent, &$reply ) {
		$sent[] = is_string( $args['body'] ?? null ) ? $args['body'] : (string) wp_json_encode( $args['body'] ?? '' );
		$got    = $reply();
		return is_wp_error( $got ) ? $got : array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => $got[0], 'message' => '' ), 'body' => $got[1] );
	},
	99999,
	3
);
$ids  = array();
$make = static function ( string $gateway, string $shipping = '' ) use ( &$ids ): WC_Order {
	$order = wc_create_order();
	$fee   = new WC_Order_Item_Fee();
	$fee->set_name( 'x' );
	$fee->set_total( '300' );
	$order->add_item( $fee );
	if ( '' !== $shipping ) {
		$item = new WC_Order_Item_Shipping();
		$item->set_method_id( $shipping );
		$order->add_item( $item );
	}
	$order->set_payment_method( $gateway );
	$order->set_address( array( 'first_name' => '王', 'last_name' => '小明', 'phone' => '0912345678', 'country' => 'TW', 'address_1' => '一路 1 號' ), 'billing' );
	$order->calculate_totals( false );
	$order->save();
	$ids[] = $order->get_id();
	return $order;
};
$get = static fn( int $id ): WC_Order => wc_get_order( $id );

// 1.
$order = $make( 'cod', 'moksafowo_payuni_shipping_711_c2c_normal' );
$id    = $order->get_id();
$order->update_meta_data( \Moksafowo\Modules\PayuniShipping\Utils\OrderMeta::ShipType, '1' );
$order->save();
$reply = static fn() => new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
ShippingRequest::get_instance()->moksafowo_payuni_create_shipping( $get( $id ) );
ShippingRequest::get_instance()->moksafowo_payuni_create_shipping( $get( $id ) );
$ok( 1 === count( $sent ), '統一舊式建單逾時後再按：只送一次', count( $sent ) );
$order = $get( $id );
$order->delete_meta_data( Keys::SHIPMENT_PENDING );
$order->save();
$sent  = array();
$reply = static fn() => array( 200, '{"Status":"ERR","Message":"測試退件"}' );
ShippingRequest::get_instance()->moksafowo_payuni_create_shipping( $get( $id ) );
ShippingRequest::get_instance()->moksafowo_payuni_create_shipping( $get( $id ) );
$ok( 2 === count( $sent ), '統一舊式建單明確退件：可以再建', count( $sent ) );

// 2.
$order = $make( 'cod' );
$order->update_meta_data( Keys::ECPAY_INVOICE_NUMBER, 'AB12345678' );
$order->save();
$done = 0;
$work = static function () use ( &$done ): array {
	++$done;
	return array( 'ok' => true );
};
$run  = method_exists( AllowanceGuard::class, 'run_manual' ) ? 'run_manual' : 'run';
$got  = array( AllowanceGuard::$run( $order, 'ecpay', 50, $work ), AllowanceGuard::$run( $order, 'ecpay', 50, $work ) );
$ok( 1 === $done && $got[0]['ok'] && ! $got[1]['ok'], '同金額折讓連按兩次：只開一張', array( $done, $got ) );
$bad = 0;
$try = static function () use ( &$bad ): array {
	++$bad;
	return array( 'ok' => false, 'message' => 'x' );
};
AllowanceGuard::$run( $order, 'ecpay', 60, $try );
AllowanceGuard::$run( $order, 'ecpay', 60, $try );
$ok( 2 === $bad, '折讓失敗：可以馬上再試', $bad );

// 3.
$order = $make( 'moksafowo_newebpay_bnpl' );
$order->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, 'AFTEE' );
$order->update_meta_data( Keys::NEWEBPAY_MERCHANT_ORDER_NO, $order->get_id() . 'Rabc1' );
$order->set_status( 'processing' );
$order->save();
$stale = clone $order;
$sent  = array();
$reply = static fn() => array( 200, '{"Status":"SUCCESS","Message":"ok","Result":{}}' );
BnplSettle::settle( $get( $order->get_id() ) );
$first = count( $sent );
BnplSettle::settle( $stale );
$ok( 1 === $first && 1 === count( $sent ), '先享後付請款送兩次：只請一次', array( $first, count( $sent ) ) );

// 4.
$order = $make( 'moksafowo_shopline_payments' );
$order->update_meta_data( Keys::SLP_TRADE_ORDER_ID, 'T1' );
$order->save();
$at = time();
foreach ( array( 10, 20 ) as $amount ) {
	$refund = new WC_Order_Refund();
	$refund->set_parent_id( $order->get_id() );
	$refund->set_amount( (string) $amount );
	$refund->set_date_created( $at );
	$refund->save();
	$last = $refund->get_id();
}
$sent = array();
( new ReflectionMethod( CardGateway::class, 'slp_refund' ) )->invoke( new CardGateway(), $order->get_id(), '20', '' );
$ok( 1 === count( $sent ) && str_contains( $sent[0], '-R' . $last . '"' ), 'Shopline 同一秒兩筆退款：單號用最新那筆', array( $sent, $last ) );

// 5.
$name = 'test-' . wp_generate_password( 8, false );
$ok( Subscriptions::lock( $name ) && ! Subscriptions::lock( $name ), '訂閱鎖：拿著時別人拿不到' );
Subscriptions::unlock( $name );
$ok( Subscriptions::lock( $name ), '訂閱鎖：放掉後拿得到' );
update_option( 'moksafowo_lock_' . md5( $name ) . '.lock', time() - 120 );
$ok( Subscriptions::lock( $name ) && ! Subscriptions::lock( $name ), '訂閱鎖：逾時只有一個接手' );
Subscriptions::unlock( $name );

// 6.
$product = new WC_Product_Simple();
$product->set_name( '測試茶葉' );
$product->set_regular_price( '300' );
$product->save();
$order = $make( 'cod' );
$order->add_product( $product, 1 );
$item = new WC_Order_Item_Shipping();
$item->set_method_id( 'moksafowo_smilepay_shipping_tcat' );
$order->add_item( $item );
$addr = array( 'first_name' => '王', 'last_name' => '小明', 'phone' => '0912345678', 'country' => 'TW', 'state' => 'TPE', 'city' => '中正區', 'postcode' => '100', 'address_1' => '一路 1 號' );
$order->set_address( $addr, 'billing' );
$order->set_address( $addr, 'shipping' );
$order->calculate_totals( false );
$order->save();
$id   = $order->get_id();
$urls = array();
$mode = 'timeout';
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$urls, &$mode ) {
		$step   = str_contains( $url, 'SPPayment' ) ? 'serial' : 'waybill';
		$urls[] = $step;
		if ( 'waybill' === $step && 'timeout' === $mode ) {
			return new WP_Error( 'http_request_failed', 'timed out' );
		}
		$body = 'serial' === $step ? '<R><Status>1</Status><SmilePayNO>S' . count( $urls ) . '</SmilePayNO></R>' : '<R><Status>-1</Status><Desc>x</Desc></R>';
		return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => '' ), 'body' => '<?xml version="1.0"?>' . $body );
	},
	100000,
	3
);
$smile = \Moksafowo\Modules\SmilepayShipping\Operations\CreateOrder::class;
$smile::run( $get( $id ) );
$mode = 'reject';
$smile::run( $get( $id ) );
$smile::run( $get( $id ) );
$ok( array( 'serial', 'waybill', 'waybill' ) === $urls, '黑貓沿用的序號被退回：不換新序號再開', $urls );
\Moksafowo\Modules\Shipping\Order\BookingGuard::init();
do_action( 'woocommerce_order_action_moksafowo_shipment_not_booked', $get( $id ) );
$smile::run( $get( $id ) );
$ok( array( 'serial', 'waybill' ) === array_slice( $urls, 3 ), '黑貓店家放行後：取新序號再開', $urls );
$product->delete( true );

// 7.
\Moksafowo\Modules\PaynowInvoice\Admin\OrderMetaBox::init();
$ok( false !== has_action( 'wp_ajax_moksafowo_paynow_invoice_allowance_resolve' ), 'PayNow 開票待確認：按鈕有接上' );

foreach ( $ids as $one ) {
	$get( $one )->delete( true );
}
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
