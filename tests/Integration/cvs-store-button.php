<?php
/**
 * 選擇門市按鈕瀏覽器測試的佈置（只在本機測試站，wp eval-file cvs-store-button.php <ecpay|newebpay|payuni|smilepay> [pickup|front|classic]）。
 * 只開一家物流，配一種宅配和一種超商；另放一支 mu-plugin，讓測試用網址把商品、地址、已選門市放進購物工作階段。
 * pickup：開「取貨」分頁。front：統一物流改成到付款頁才選門市，結帳頁只藏地址欄、沒有按鈕。
 * classic：用傳統結帳頁。
 * 搭配 cvs-store-button.cjs。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
}
$map  = array(
	'ecpay'    => array( 'moksafowo_ecpay_shipping_home_tcat', 'moksafowo_ecpay_shipping_cvs_711' ),
	'newebpay' => array( 'flat_rate', 'moksafowo_newebpay_shipping_cvs' ),
	'payuni'   => array( 'moksafowo_payuni_shipping_tcat_normal', 'moksafowo_payuni_shipping_711_c2c' ),
	'smilepay' => array( 'moksafowo_smilepay_shipping_tcat', 'moksafowo_smilepay_shipping_cvs_711' ),
);
$name = $args[0] ?? '';
if ( ! isset( $map[ $name ] ) ) {
	WP_CLI::error( '要寫物流名稱' );
}
$on = array_map( static fn( $key ) => get_option( "moksafowo_{$key}_shipping_enabled" ), array_combine( array_keys( $map ), array_keys( $map ) ) );
foreach ( array_keys( $map ) as $key ) {
	update_option( "moksafowo_{$key}_shipping_enabled", $key === $name ? 'yes' : 'no' );
}
if ( 'yes' !== $on[ $name ] || 1 !== count( array_keys( $on, 'yes', true ) ) ) {
	echo "AGAIN\n"; // 模組在載入時決定，換了要重跑一次才註冊得到運送方式。
	return;
}
update_option( 'woocommerce_ship_to_countries', '' );
update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => '貨到付款' ) );
update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => '轉帳' ) );
$front = 'front' === ( $args[1] ?? '' );
update_option( 'moksafowo_payuni_shipping_create_mode', $front ? 'frontend' : 'backend' );
$pickup = 'pickup' === ( $args[1] ?? '' );
update_option( 'woocommerce_pickup_location_settings', array( 'enabled' => $pickup ? 'yes' : 'no', 'title' => '自取' ) );
update_option( 'pickup_location_pickup_locations', $pickup ? array( array( 'name' => '門口', 'enabled' => true, 'details' => '', 'address' => array( 'address_1' => '一路 1 號', 'city' => '台北', 'state' => '', 'postcode' => '100', 'country' => 'TW' ) ) ) : array() );

foreach ( WC_Shipping_Zones::get_zones() as $old ) {
	WC_Shipping_Zones::delete_zone( $old['id'] );
}
$zone = new WC_Shipping_Zone();
$zone->set_zone_name( '台灣' );
$zone->add_location( 'TW', 'country' );
$zone->save();
$rates = array();
foreach ( $map[ $name ] as $id ) {
	$instance = $zone->add_shipping_method( $id );
	$rates[]  = $id . ':' . $instance;
	$all      = $zone->get_shipping_methods();
	$method   = $all[ $instance ];
	$settings = array();
	foreach ( $method->get_instance_form_fields() as $key => $field ) {
		$settings[ $key ] = $method->get_instance_option( $key );
	}
	foreach ( array_keys( $settings ) as $key ) {
		if ( preg_match( '/^(cost|fee|.*_cost|shipping_fee)$/', $key ) ) {
			$settings[ $key ] = '60';
		}
	}
	update_option( $method->get_instance_option_key(), $settings );
}
WC_Cache_Helper::get_transient_version( 'shipping', true );

$product = wc_get_product_id_by_sku( 'cvs-button' );
if ( ! $product ) {
	$p = new WC_Product_Simple();
	$p->set_name( '選門市測試商品' );
	$p->set_sku( 'cvs-button' );
	$p->set_regular_price( '100' );
	$p->save();
	$product = $p->get_id();
}

wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents(
	WPMU_PLUGIN_DIR . '/cvs-store-button-test.php',
	<<<'PHP'
<?php
// 沒填金鑰時統一的運送方式不會出現；給假的測試金鑰，不連線。
foreach ( array( 'testmode_enabled' => 'yes', 'merchant_id_test' => 'LOCALTEST', 'hashkey_test' => str_repeat( 'k', 32 ), 'hashiv_test' => str_repeat( 'i', 16 ) ) as $k => $v ) {
	add_filter( 'pre_option_moksafowo_payuni_payment_' . $k, static fn() => $v );
}
add_action( 'template_redirect', static function () {
	if ( empty( $_GET['cvs_button'] ) ) {
		return;
	}
	WC()->cart->empty_cart();
	foreach ( array( 'shipping', 'billing' ) as $t ) {
		foreach ( array( 'first_name' => '測', 'last_name' => '試', 'country' => 'TW', 'state' => 'TPE', 'city' => '中正區', 'postcode' => '100', 'address_1' => '一路 1 號', 'phone' => '0912345678' ) as $k => $v ) {
			WC()->customer->{"set_{$t}_{$k}"}( $v );
		}
	}
	WC()->customer->set_billing_email( 'c@example.com' );
	WC()->customer->save();
	WC()->cart->add_to_cart( absint( $_GET['cvs_button'] ) );
	$store = empty( $_GET['store'] ) ? null : array( 'id' => '123456', 'name' => '測試門市', 'address' => '台北市一路 2 號' );
	WC()->session->set( 'moksafowo_payuni_selected_store_data', $store );
	WC()->session->set( 'moksafowo_ecpay_shipping_store', $store ? $store + array( 'method_id' => sanitize_text_field( wp_unslash( $_GET['store'] ) ) ) : null );
	WC()->session->set( 'moksafowo_newebpay_shipping_store', $store );
	foreach ( array( 'id', 'name', 'address' ) as $k ) {
		WC()->session->set( 'moksafowo_smilepay_shipping_store_' . $k, $store[ $k ] ?? '' );
	}
	WC()->session->set( 'moksafowo_smilepay_shipping_store_method', $store ? strtok( sanitize_text_field( wp_unslash( $_GET['store'] ) ), ':' ) : '' );
	exit( 'ok' );
} );
PHP
);
$classic  = 'classic' === ( $args[1] ?? '' );
$checkout = wc_get_page_id( 'checkout' );
if ( $classic ) {
	$page     = get_page_by_path( 'cvs-button-classic' );
	$checkout = $page ? $page->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'cvs-button-classic', 'post_title' => '傳統結帳', 'post_content' => '[woocommerce_checkout]' ) );
}
echo 'CVSJSON' . wp_json_encode( array( 'name' => $name, 'product' => $product, 'home' => $rates[0], 'cvs' => $rates[1], 'pickup' => $pickup, 'front' => $front, 'classic' => $classic, 'checkout' => get_permalink( $checkout ), 'block' => has_block( 'woocommerce/checkout', $checkout ) ) ) . PHP_EOL;
