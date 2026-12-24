<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：後台訂單列表的查詢數，和畫出來的內容。
 *
 * 1. 傳統列表的運送方式、託運單號欄位：3 張和 12 張單的查詢數一樣，內容和逐張讀的相同。
 * 2. 建立全部付款方式物件時，設定只查一次；存過的設定讀得到正確的值，改過之後讀到新的。
 * 3. 列表通知的 transient 還是照常顯示一次。
 *
 * 不連線。訂單帶 _moksafowo_test=yes，跑完刪除。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Ecpay\Module as Ecpay;
use Moksafowo\Modules\Shipping\Admin\BatchPrintAdminUI;
use Moksafowo\Settings\Preload;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};
global $wpdb;
$log = null;
add_filter(
	'query',
	static function ( $sql ) use ( &$log ) {
		if ( is_array( $log ) ) {
			$log[] = $sql;
		}
		return $sql;
	}
);
$watch = static function ( callable $act ) use ( &$log ): array {
	$log = array();
	$act();
	$got = $log;
	$log = null;
	return $got;
};

// 1. 傳統列表。
$ids = array();
for ( $i = 0; $i < 12; $i++ ) {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	if ( 11 !== $i ) { // 最後一張沒有運送方式.
		$item = new WC_Order_Item_Shipping();
		$item->set_method_id( 'flat_rate' );
		$item->set_method_title( "運送{$i}" );
		$item->set_total( '60' );
		$order->add_item( $item );
	}
	$order->save();
	$ids[] = $order->get_id();
}
$hpos  = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
$done  = new ReflectionMethod( BatchPrintAdminUI::class, 'prime_classic_list' );
$list  = static function ( array $ids ): string {
	ob_start();
	foreach ( $ids as $id ) {
		BatchPrintAdminUI::render_column_classic( 'moksafowo_shipping_method', $id );
		BatchPrintAdminUI::render_column_classic( 'moksafowo_shipping_label_no', $id );
	}
	return (string) ob_get_clean();
};
$items = static fn( array $sql ): int => count( array_filter( $sql, static fn( $q ) => str_contains( $q, 'woocommerce_order_item' ) ) );
wp_cache_flush();
$plain = '';
$base  = $items(
	$watch(
		static function () use ( $list, $ids, &$plain ): void {
			$plain = $list( $ids );
		}
	)
);
$ok( str_contains( $plain, '運送0' ) && str_contains( $plain, '運送10' ), '不是在列表裡呼叫（沒有 WP_Query）：照常顯示', $plain );
if ( $hpos ) {
	WP_CLI::log( 'HPOS 開：列表由 WooCommerce 預載，傳統列表那段略過' );
} else {
	// 一個請求只預載一次，兩種張數各用一個新的行程跑。
	$run = static function ( int $n ) use ( $ids ): array {
		$code = 'global $wp_query; $ids = array_slice( ' . wp_json_encode( $ids ) . ", 0, {$n} );"
			. ' wp_set_current_user( 1 ); $wp_query = new WP_Query( array( "post_type" => "shop_order", "post__in" => $ids, "post_status" => "any", "orderby" => "post__in", "posts_per_page" => -1 ) );'
			. ' $n = 0; add_filter( "query", function ( $q ) use ( &$n ) { $n += str_contains( $q, "woocommerce_order_item" ) ? 1 : 0; return $q; } ); ob_start();'
			. ' foreach ( $ids as $id ) { \Moksafowo\Modules\Shipping\Admin\BatchPrintAdminUI::render_column_classic( "moksafowo_shipping_method", $id ); \Moksafowo\Modules\Shipping\Admin\BatchPrintAdminUI::render_column_classic( "moksafowo_shipping_label_no", $id ); }'
			. ' $html = ob_get_clean(); echo wp_json_encode( array( count( $wp_query->posts ), $n, $html ) );';
		$out  = WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ), array( 'return' => 'stdout', 'launch' => true, 'exit_error' => false ) );
		return (array) json_decode( (string) $out, true );
	};
	$few  = $run( 3 );
	$many = $run( 12 );
	$ok( 3 === ( $few[0] ?? 0 ) && 12 === ( $many[0] ?? 0 ) && $many[1] > 0 && $many[1] <= $few[1] + 2 && $many[1] < $base, "3 張 {$few[1]} 次、12 張 {$many[1]} 次（逐張讀 {$base} 次）：不會跟著張數增加", array( $few[0] ?? null, $many[0] ?? null ) );
	$methods = static function ( string $html ): array {
		preg_match_all( '/moksafowo-shipping-method" title="([^"]*)"/', $html, $m );
		return $m[1];
	};
	$ok( 12 === count( $methods( $plain ) ) && $methods( $plain ) === $methods( (string) ( $many[2] ?? '' ) ) && '—' === $methods( $plain )[11], '預載後每張單顯示的運送方式和逐張讀的相同', $methods( (string) ( $many[2] ?? '' ) ) );
}

// 2. 付款方式設定。
$names = array_map( static fn( string $id ): string => "woocommerce_{$id}_settings", array_keys( Ecpay::gateway_map() ) );
$keep  = array(
	'moksafowo_ecpay_enabled_methods' => get_option( 'moksafowo_ecpay_enabled_methods', null ),
	'moksafowo_ecpay_display_mode'    => get_option( 'moksafowo_ecpay_display_mode', null ),
);
foreach ( $names as $name ) {
	$keep[ $name ] = get_option( $name, null );
	delete_option( $name );
}
update_option( 'moksafowo_ecpay_display_mode', 'multi' );
update_option( 'moksafowo_ecpay_enabled_methods', array_keys( Ecpay::gateway_map() ) );
update_option( 'woocommerce_moksafowo_ecpay_atm_settings', array( 'enabled' => 'yes', 'title' => '測試標題' ), false );
$make = static function (): array {
	$all = array();
	foreach ( Preload::prime_gateways( Ecpay::register_gateways( array() ) ) as $class ) {
		$one             = new $class();
		$all[ $one->id ] = $one;
	}
	return $all;
};
wp_cache_flush();
$all = array();
$sql = $watch(
	static function () use ( $make, &$all ): void {
		$all = $make();
	}
);
$hit = array_filter( $sql, static fn( $q ) => (bool) preg_match( '/woocommerce_moksafowo_ecpay_[a-z0-9_]+_settings/', $q ) );
$ok( count( $all ) >= 15 && 1 === count( $hit ), count( $all ) . ' 個付款方式：設定只查一次', array_values( $hit ) );
$ok( '測試標題' === $all['moksafowo_ecpay_atm']->get_option( 'title' ) && 'yes' === $all['moksafowo_ecpay_atm']->enabled, '存過的設定讀得到', $all['moksafowo_ecpay_atm']->settings );
update_option( 'woocommerce_moksafowo_ecpay_atm_settings', array( 'enabled' => 'no', 'title' => '改過' ), false );
$new = $make();
$ok( '改過' === $new['moksafowo_ecpay_atm']->get_option( 'title' ) && 'no' === $new['moksafowo_ecpay_atm']->enabled, '同一個請求裡改過設定，讀到新的值' );
$ok( has_filter( 'woocommerce_payment_gateways', array( Preload::class, 'prime_gateways' ) ) === PHP_INT_MAX && array( 'x' ) === Preload::prime_gateways( array( 'x' ) ), '在付款方式都登記完之後才讀，清單原樣傳回' );
foreach ( $keep as $name => $value ) {
	null === $value ? delete_option( $name ) : update_option( $name, $value );
}

// 3. 列表通知。
wp_set_current_user( 1 );
set_transient( 'moksafowo_bp_problems_1', array( '測試通知內容' ), 60 );
wp_cache_flush();
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
set_current_screen( $hpos ? 'woocommerce_page_wc-orders' : 'edit-shop_order' );
$show = static function (): string {
	ob_start();
	BatchPrintAdminUI::bulk_notices();
	return (string) ob_get_clean();
};
$one  = $show();
$two  = $show();
$ok( str_contains( $one, '測試通知內容' ) && ! str_contains( $two, '測試通知內容' ), '列表通知顯示一次後就消失', array( $one, $two ) );

foreach ( $ids as $id ) {
	$order = wc_get_order( $id );
	$order && $order->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
