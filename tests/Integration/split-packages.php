<?php
/**
 * 一張單拆成兩個包裹的佈置（只在本機測試站）：先跑 cvs-store-button.php <物流> [classic]，再跑這支。
 * wp eval-file split-packages.php          → 放一支 mu-plugin，把購物車拆成兩個包裹
 * wp eval-file split-packages.php <訂單…>  → 印出訂單的運送方式和地址
 * wp eval-file split-packages.php off      → 移除 mu-plugin
 * 搭配 split-packages.cjs、split-packages-button.cjs。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
}
$file = WPMU_PLUGIN_DIR . '/split-packages-test.php';
if ( 'off' === ( $args[0] ?? '' ) ) {
	wp_delete_file( $file );
	return;
}
if ( ! empty( $args[0] ) ) {
	$out = array();
	foreach ( $args as $id ) {
		$order      = wc_get_order( (int) $id );
		$out[ $id ] = array(
			'methods'  => array_values( array_map( static fn( $s ) => $s->get_method_id(), $order->get_shipping_methods() ) ),
			'shipping' => $order->get_shipping_city() . $order->get_shipping_address_1(),
			'store'    => str_contains( (string) wp_json_encode( array_map( static fn( $m ) => $m->value, $order->get_meta_data() ) ), '"123456"' ),
		);
	}
	echo 'SPLITJSON' . wp_json_encode( $out, JSON_UNESCAPED_UNICODE ) . PHP_EOL;
	return;
}
file_put_contents(
	$file,
	<<<'PHP'
<?php
add_filter( 'woocommerce_cart_shipping_packages', static function ( $packages ) {
	return 1 === count( $packages ) ? array( $packages[0], array( 'split_no' => 2 ) + $packages[0] ) : $packages;
} );
// 藍新、統一的地圖回傳是加密的，用網址代替「顧客選好門市回來」。
add_action( 'template_redirect', static function () {
	if ( empty( $_GET['split_store'] ) ) {
		return;
	}
	$store = array( 'id' => '123456', 'name' => '測試門市', 'address' => '台北市一路 2 號' );
	WC()->session->set( 'moksafowo_payuni_selected_store_data', $store );
	WC()->session->set( 'moksafowo_newebpay_shipping_store', $store );
	exit( 'ok' );
} );
PHP
);
