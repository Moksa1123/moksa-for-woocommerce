<?php
/**
 * 整合測試（wp eval-file）：payment-robustness.php 裡跟訂單儲存方式有關的部分，給文章表儲存（HPOS 關閉）的站跑。
 *
 * 1. 多筆同 key 的 meta 反查：編號拆不出訂單 ID 時，用清單裡任一個編號都找得到訂單（Lookup 在文章表的 meta_query）。
 * 2. resolve_order 用舊編號找得到訂單；沒記下的編號找不到（負向對照）。
 * 3. 補查（check_pending）：最新編號失敗、舊編號成功時，採用舊編號那筆。
 * 4. 入帳上鎖：鎖內清快取重讀，同一張單兩份物件只入帳一次。
 *
 * 只建帶 _moksafowo_test=yes 的測試單；對 TapPay 的請求用 pre_http_request 攔下，不打任何金流。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Tappay\Api\Helper;
use Moksafowo\Modules\Tappay\Api\IpnHandler;
use Moksafowo\Order\Meta\Keys;

$hpos = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' );
WP_CLI::log( '訂單儲存：' . ( $hpos ? 'HPOS' : '文章表' ) );

$fail  = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fail ): void {
	if ( $ok ) {
		WP_CLI::log( "OK  {$label}" );
	} else {
		++$fail;
		WP_CLI::warning( "NG  {$label} {$detail}" );
	}
};
$fresh = static function ( int $id ): \WC_Order {
	clean_post_cache( $id );
	wp_cache_flush();
	return wc_get_order( $id );
};
$make_order = static function (): \WC_Order {
	$order = wc_create_order();
	$order->set_payment_method( 'moksafowo_tappay_credit' );
	$order->set_billing_email( 'robustness-test@example.com' );
	$fee = new \WC_Order_Item_Fee();
	$fee->set_name( 'robustness test' );
	$fee->set_total( '1000' );
	$order->add_item( $fee );
	$order->calculate_totals( false );
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_status( 'pending' );
	$order->save();
	return $order;
};
$resolve = new \ReflectionMethod( IpnHandler::class, 'resolve_order' );

// 1、2. 編號開頭不是數字，拆不出訂單 ID，只能靠反查。
$o   = $make_order();
$tag = 'QA' . $o->get_id() . 'X' . wp_rand( 1000, 9999 );
Helper::remember_order_number( $o, $tag . 'A' );
Helper::remember_order_number( $o, $tag . 'B' );
$o = $fresh( $o->get_id() );
$check( '清單有兩個編號', [ $tag . 'B', $tag . 'A' ] === Helper::sent_order_numbers( $o ), implode( ',', Helper::sent_order_numbers( $o ) ) );
foreach ( [ 'A', 'B' ] as $suffix ) {
	$found = $resolve->invoke( null, $tag . $suffix );
	$check( "反查編號 {$suffix} 找得到訂單", $found instanceof \WC_Order && $found->get_id() === $o->get_id() );
}
$check( '負向對照：沒記下的編號找不到', null === $resolve->invoke( null, $tag . 'C' ) );

// 用訂單號開頭的一般編號（走拆 ID 再比清單）。
$n = $make_order();
$a = Helper::build_order_number( $n );
Helper::remember_order_number( $n, $a );
Helper::remember_order_number( $n, Helper::build_order_number( $n, true ) . 'B' );
$found = $resolve->invoke( null, $a );
$check( '舊編號（拆 ID）找得到訂單', $found instanceof \WC_Order && $found->get_id() === $n->get_id() );

// 3. 補查：最新編號 B 失敗、舊編號 A 成功。
update_option( 'moksafowo_tappay_sandbox_enabled', 'yes' );
if ( '' === Helper::partner_key() ) {
	update_option( 'moksafowo_tappay_sandbox_partner_key', 'local-test-partner-key' );
}
$c  = $make_order();
$ca = Helper::build_order_number( $c );
Helper::remember_order_number( $c, $ca );
$cb = Helper::build_order_number( $c, true ) . 'B';
Helper::remember_order_number( $c, $cb );
$c->set_status( 'on-hold' );
$c->save();
$fake = static function ( $pre, $args, $url ) use ( $ca, $cb ) {
	if ( ! str_contains( (string) $url, 'tappaysdk.com' ) ) {
		return $pre;
	}
	$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
	$number = (string) ( $body['filters']['order_number'] ?? '' );
	$record = $number === $ca
		? [ 'record_status' => 1, 'order_number' => $ca, 'amount' => 1000, 'rec_trade_id' => 'RC-A' ]
		: [ 'record_status' => -1, 'order_number' => $cb, 'amount' => 1000, 'rec_trade_id' => 'RC-B' ];
	return [
		'headers'  => [],
		'body'     => (string) wp_json_encode( [ 'status' => 0, 'trade_records' => [ $record ] ] ),
		'response' => [
			'code'    => 200,
			'message' => 'OK',
		],
		'cookies'  => [],
	];
};
add_filter( 'pre_http_request', $fake, 10, 3 );
IpnHandler::check_pending( $c->get_id(), 3 );
remove_filter( 'pre_http_request', $fake, 10 );
$c = $fresh( $c->get_id() );
$check( '補查採用舊編號的成功交易', 'RC-A' === $c->get_meta( Keys::TAPPAY_REC_TRADE_ID ), (string) $c->get_meta( Keys::TAPPAY_REC_TRADE_ID ) );
$check( '補查後入帳（或測試模式轉保留）', $c->is_paid() || 'yes' === $c->get_meta( Keys::SANDBOX_PAYMENT_HELD ), $c->get_status() );

// 4. 入帳上鎖與重讀。
$count = 0;
$cb2   = static function () use ( &$count ): void {
	++$count;
};
add_action( 'woocommerce_payment_complete', $cb2 );
$l     = $make_order();
$copy1 = wc_get_order( $l->get_id() );
$copy2 = wc_get_order( $l->get_id() );
$r1    = PaidOrder::complete( $copy1, 'LOCK-1' );
$r2    = PaidOrder::complete( $copy2, 'LOCK-2' );
remove_action( 'woocommerce_payment_complete', $cb2 );
$check( '兩份物件只入帳一次', true === $r1 && false === $r2 && 1 === $count, 'r1=' . wp_json_encode( $r1 ) . ' r2=' . wp_json_encode( $r2 ) . " count={$count}" );
$check( '交易編號是第一次的', 'LOCK-1' === $fresh( $l->get_id() )->get_transaction_id() );

WP_CLI::log( 0 === $fail ? '全部通過' : "{$fail} 項失敗" );
