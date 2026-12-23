<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：訂單被另一個行程改過之後，外掛重讀要拿到新的狀態、交易編號、自訂欄位和可退金額。
 *
 * WooCommerce「HPOS 資料快取」開、關各跑一次；用環境變數載入設定，不改網站設定。另一個行程用 WP-CLI 開。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\FreshOrder;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Invoice\IssueGuard;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

$fail  = 0;
$reads = array(
	'付款'   => array( PaidOrder::class, 'reload' ),
	'發票'   => array( IssueGuard::class, 'fresh' ),
	'退款'   => static function ( WC_Order $order ) {
		FreshOrder::forget( $order->get_id() );
		return wc_get_order( $order->get_id() );
	},
);
foreach ( array( 'yes', 'no' ) as $cache ) {
	add_filter( 'pre_option_woocommerce_hpos_datastore_caching_enabled', static fn() => $cache, 99999 );
	foreach ( $reads as $name => $read ) {
		$order = wc_create_order();
		$order->update_meta_data( '_moksafowo_test', 'yes' );
		$order->update_meta_data( '_moksafowo_test_value', 'old' );
		$order->set_total( 100 );
		$order->save();
		$id    = $order->get_id();
		$order = wc_get_order( $id );
		$order->get_meta( '_moksafowo_test_value' );
		$order->get_remaining_refund_amount();
		$order->get_refunds();
		$order->get_items( 'fee' );

		$code = "\$o = wc_get_order( {$id} ); \$o->update_meta_data( '_moksafowo_test_value', 'new' ); \$o->set_transaction_id( 'T{$id}' ); \$o->set_status( 'on-hold' ); \$o->save(); \$f = new WC_Order_Item_Fee(); \$f->set_name( 't' ); \$f->set_total( '20' ); \$o->add_item( \$f ); \$o->save(); wc_create_refund( array( 'order_id' => {$id}, 'amount' => 30 ) );";
		WP_CLI::launch_self( 'eval', array( $code ), array(), true, true );

		$now  = $read( $order );
		$got  = $now->get_status() . ' ' . $now->get_transaction_id() . ' ' . $now->get_meta( '_moksafowo_test_value' ) . ' 可退 ' . (float) $now->get_remaining_refund_amount() . ' 退款 ' . count( $now->get_refunds() ) . ' 項目 ' . count( $now->get_items( 'fee' ) );
		$pass = "on-hold T{$id} new 可退 70 退款 1 項目 1" === $got;
		$fail += $pass ? 0 : 1;
		WP_CLI::log( ( $pass ? 'OK  ' : 'NG  ' ) . "快取 {$cache}，{$name}：{$got}" );
	}
}

if ( $fail > 0 ) {
	WP_CLI::error( $fail . ' 項失敗' );
}
WP_CLI::success( '全部通過' );
