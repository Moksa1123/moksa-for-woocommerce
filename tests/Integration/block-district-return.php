<?php
/**
 * 整合測試（測試站 wp eval-file）：區塊結帳帶回顧客存的地址時，鄉鎮選項照縣市和 city 帶出。
 *
 * 會建一個測試會員和一張測試訂單，結束時刪除。要開啟台灣地址下拉。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Moksafowo\Modules\Address\BlockField;

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};
if ( 'yes' !== get_option( 'moksafowo_tw_address_dropdown_enabled' ) ) {
	WP_CLI::error( '請先開啟台灣地址下拉。' );
}

BlockField::register_field();
$fields = Package::container()->get( CheckoutFields::class );
$field  = 'moksafowo/district';
$meta   = '_wc_shipping/' . $field;
$uid    = wp_create_user( 'moksafowo_district_' . wp_generate_password( 6, false ), wp_generate_password(), wp_generate_password( 8, false ) . '@example.com' );

// 存地址後重新讀一次，模擬下次進結帳頁。
$save = static function ( array $address, ?string $district ) use ( $uid, $meta ): WC_Customer {
	$c = new WC_Customer( $uid );
	foreach ( $address as $prop => $value ) {
		$c->{"set_shipping_{$prop}"}( $value );
		$c->{"set_billing_{$prop}"}( $value );
	}
	null === $district ? $c->delete_meta_data( $meta ) : $c->update_meta_data( $meta, $district );
	$c->save();
	return new WC_Customer( $uid );
};
$read = static fn( WC_Data $o, string $group = 'shipping' ): string => (string) ( $fields->get_all_fields_from_object( $o, $group )[ $field ] ?? '' );
$tw   = static fn( string $state, string $city ): array => [ 'country' => 'TW', 'state' => $state, 'city' => $city ];

$c = $save( $tw( 'TAIPEI CITY', '信義區' ), null );
$ok( '信義區' === $read( $c ), '只存了 city：收件帶出鄉鎮', $read( $c ) );
$ok( '信義區' === $read( $c, 'billing' ), '只存了 city：帳單帶出鄉鎮', $read( $c, 'billing' ) );
$c = $save( $tw( 'KEELUNG CITY', '中正區' ), null );
$ok( '中正區|KEELUNG CITY' === $read( $c ), '同名鄉鎮：帶出所選縣市的那一個', $read( $c ) );
$c = $save( $tw( 'KEELUNG CITY', '板橋區' ), null );
$ok( '' === $read( $c ), '鄉鎮不屬於縣市：留空讓顧客選', $read( $c ) );
$c = $save( $tw( 'TAIPEI CITY', '' ), null );
$ok( '' === $read( $c ), '沒有 city：留空', $read( $c ) );
$c = $save( [ 'country' => 'JP', 'state' => 'TAIPEI CITY', 'city' => '信義區' ], null );
$ok( '' === $read( $c ), '國外地址：不帶', $read( $c ) );
$c = $save( $tw( 'TAIPEI CITY', '信義區' ), '大安區' );
$ok( '大安區' === $read( $c ), '已有鄉鎮欄位：不覆蓋', $read( $c ) );

// 進結帳頁時的整理。
wp_set_current_user( $uid );
add_filter( 'woocommerce_is_checkout', '__return_true' );
BlockField::drop_invalid_saved_district();
$ok( '信義區' === $read( new WC_Customer( $uid ) ), 'city 改過、鄉鎮欄位還是舊的：用 city', $read( new WC_Customer( $uid ) ) );
$save( $tw( 'TAIPEI CITY', '信義區' ), '信義區' );
BlockField::drop_invalid_saved_district();
$ok( '信義區' === ( new WC_Customer( $uid ) )->get_meta( $meta ), '兩邊一致：不動', ( new WC_Customer( $uid ) )->get_meta( $meta ) );
$save( $tw( 'KEELUNG CITY', '板橋區' ), '信義區' );
BlockField::drop_invalid_saved_district();
$ok( '信義區' === ( new WC_Customer( $uid ) )->get_meta( $meta ), 'city 對不上縣市：不拿它清掉鄉鎮欄位', ( new WC_Customer( $uid ) )->get_meta( $meta ) );
remove_filter( 'woocommerce_is_checkout', '__return_true' );

$order = wc_create_order();
$order->set_shipping_country( 'TW' );
$order->set_shipping_state( 'TAIPEI CITY' );
$order->set_shipping_city( '信義區' );
$ok( '' === $read( $order ), '訂單：不補，免得地址多一行鄉鎮', $read( $order ) );
$order->delete( true );

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_set_current_user( 0 );
wp_delete_user( $uid );

0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
