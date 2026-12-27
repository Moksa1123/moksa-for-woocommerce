<?php
/**
 * 手機走完結帳的佈置（只在本機測試站）：先跑 cvs-store-button.php ecpay，再跑這支。
 * wp eval-file phone-checkout.php          → 綠界信用卡用假金鑰的正式模式，建實體和虛擬商品，印出 JSON
 * wp eval-file phone-checkout.php <訂單>   → 印出訂單現況
 * 搭配 phone-checkout.cjs。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
}
if ( ! empty( $args[0] ) ) {
	$order = wc_get_order( (int) $args[0] );
	echo 'PHONEJSON' . wp_json_encode(
		array(
			'status'   => $order->get_status(),
			'paid'     => $order->is_paid(),
			'trade'    => $order->get_transaction_id(),
			'total'    => (int) $order->get_total(),
			'shipping' => array_values( array_map( static fn( $s ) => $s->get_method_id(), $order->get_shipping_methods() ) ),
			'city'     => $order->get_shipping_city(),
			'store'    => str_contains( (string) wp_json_encode( array_map( static fn( $m ) => $m->value, $order->get_meta_data() ) ), '123456' ),
			'thanks'   => $order->get_checkout_order_received_url(),
		),
		JSON_UNESCAPED_UNICODE
	) . PHP_EOL;
	return;
}
$keys = array( 'merchant_id' => '9999999', 'hash_key' => 'phonefakekey0001', 'hash_iv' => 'phonefakeiv00001' );
update_option( 'moksafowo_ecpay_enabled', 'yes' );
update_option( 'moksafowo_ecpay_enabled_methods', array( 'moksafowo_ecpay_credit' ) );
update_option( 'moksafowo_ecpay_sandbox_enabled', 'no' );
foreach ( $keys as $key => $value ) {
	update_option( 'moksafowo_ecpay_' . $key, $value );
}
update_option( 'woocommerce_moksafowo_ecpay_credit_settings', array( 'enabled' => 'yes' ) );

$virtual = wc_get_product_id_by_sku( 'phone-virtual' );
if ( ! $virtual ) {
	$p = new WC_Product_Simple();
	$p->set_name( '手機測試虛擬商品' );
	$p->set_sku( 'phone-virtual' );
	$p->set_regular_price( '100' );
	$p->set_virtual( true );
	$p->save();
	$virtual = $p->get_id();
}
echo 'PHONEJSON' . wp_json_encode( array( 'home' => home_url(), 'product' => wc_get_product_id_by_sku( 'cvs-button' ), 'virtual' => $virtual, 'checkout' => wc_get_checkout_url(), 'keys' => $keys ) ) . PHP_EOL;
