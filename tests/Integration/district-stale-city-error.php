<?php
/**
 * 鄉鎮下拉取代城市欄後能不能下單的佈置（只在本機測試站）。
 * 先跑 cvs-store-button.php <payuni|ecpay>，再 wp eval-file district-stale-city-error.php [nodistrict]，搭配 district-stale-city-error.cjs。
 * nodistrict：不開鄉鎮下拉。
 * 超商排在第一個，新訪客一進結帳頁就是選超商；綠界另加郵局宅配；另建一個虛擬商品。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
}
foreach (
	array(
		'moksafowo_tw_address_dropdown_enabled'  => 'nodistrict' === ( $args[0] ?? '' ) ? 'no' : 'yes',
		'moksafowo_advanced_tw_address_enabled'  => 'yes',
		'moksafowo_tw_address_postcode_autofill' => 'yes',
		'woocommerce_default_country'            => 'TW',
		'woocommerce_default_customer_address'   => 'base',
		'woocommerce_currency'                   => 'TWD',
		'woocommerce_coming_soon'                => 'no',
		'woocommerce_enable_guest_checkout'      => 'yes',
		'woocommerce_allowed_countries'          => 'all',
		'woocommerce_ship_to_countries'          => '',
	) as $name => $value
) {
	update_option( $name, $value );
}
// 國外地址要有運送方式才能下單。
$world = new WC_Shipping_Zone( 0 );
if ( ! $world->get_shipping_methods() ) {
	$world->add_shipping_method( 'flat_rate' );
}
$zones = WC_Shipping_Zones::get_zones();
$zone  = new WC_Shipping_Zone( (int) array_key_first( $zones ) );
$ids   = wp_list_pluck( $zone->get_shipping_methods(), 'id' );
$post  = in_array( 'moksafowo_ecpay_shipping_home_tcat', $ids, true ) ? 'moksafowo_ecpay_shipping_home_post:' . $zone->add_shipping_method( 'moksafowo_ecpay_shipping_home_post' ) : '';
global $wpdb;
foreach ( $zone->get_shipping_methods() as $method ) {
	$cvs = 1 === preg_match( '/_(711|cvs)/', $method->id );
	$wpdb->update( $wpdb->prefix . 'woocommerce_shipping_zone_methods', array( 'method_order' => $cvs ? 1 : 2 ), array( 'instance_id' => $method->get_instance_id() ) );
}
WC_Cache_Helper::get_transient_version( 'shipping', true );

$virtual = wc_get_product_id_by_sku( 'district-virtual' );
if ( ! $virtual ) {
	$p = new WC_Product_Simple();
	$p->set_name( '虛擬測試商品' );
	$p->set_sku( 'district-virtual' );
	$p->set_regular_price( '100' );
	$p->set_virtual( true );
	$virtual = $p->save();
}
echo 'DISTRICTJSON' . wp_json_encode( array( 'version' => MOKSAFOWO_VERSION, 'virtual' => $virtual, 'post' => $post ) ) . PHP_EOL;
