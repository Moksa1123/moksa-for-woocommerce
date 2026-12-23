<?php
/**
 * 整合測試（wp eval-file）：結帳時把溫層記在訂單品項。
 *
 * 1. 傳統結帳、區塊結帳（Store API）建立的品項都記下溫層；規格沿用主商品的也算。
 * 2. 之後商品改溫層、刪規格、刪商品，仍照記下的溫層分。
 * 3. 沒記的（後台建單）照商品；商品刪了或手動加的品項才列為查不到。
 * 4. 後台訂單品項不顯示這個欄位。
 *
 * 5. 訂閱不記；續扣訂單複製過來的會清掉（沒有訂閱外掛，用同名的替身類別測）。
 * 6. 商品改過溫層的訂單，出貨區塊有提示；單一溫層的方式、已完成的訂單不提示。
 *
 * 訂單帶 _moksafowo_test=yes；商品是這支測試自己建的，測完就刪。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shipping\Temp\ProductTemp;
use Moksafowo\Order\Meta\Keys;

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};
add_filter( 'pre_wp_mail', '__return_true' );

$simple = static function ( string $name, string $temp ): WC_Product_Simple {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( '100' );
	$p->update_meta_data( '_moksafowo_product_temp', $temp );
	$p->save();
	return $p;
};
$frozen = $simple( '測試冷凍', '3' );
$plain  = $simple( '測試常溫', '' );
$parent = new WC_Product_Variable();
$parent->set_name( '測試冷藏多規格' );
$attr = new WC_Product_Attribute();
$attr->set_name( 'size' );
$attr->set_options( array( 'S' ) );
$attr->set_variation( true );
$parent->set_attributes( array( $attr ) );
$parent->update_meta_data( '_moksafowo_product_temp', '2' );
$parent->save();
$child = new WC_Product_Variation();
$child->set_parent_id( $parent->get_id() );
$child->set_attributes( array( 'size' => 'S' ) );
$child->set_regular_price( '100' );
$child->save();

wc_load_cart();
WC()->cart->empty_cart();
WC()->cart->add_to_cart( $frozen->get_id() );
WC()->cart->add_to_cart( $plain->get_id() );
WC()->cart->add_to_cart( $parent->get_id(), 1, $child->get_id(), array( 'attribute_size' => 'S' ) );
$ok( 3 === count( WC()->cart->get_cart() ), '購物車有 3 項' );

$fresh = static function ( int $id ) {
	wp_cache_flush();
	return wc_get_order( $id );
};
$saved = static function ( $order ): array {
	$out = array();
	foreach ( $order->get_items() as $item ) {
		$out[] = (string) $item->get_meta( Keys::ITEM_TEMP );
	}
	return $out;
};
$ids   = array();

// 傳統結帳用的方法。
$order = new WC_Order();
$order->update_meta_data( '_moksafowo_test', 'yes' );
WC()->checkout()->create_order_line_items( $order, WC()->cart );
$order->save();
$classic = $order->get_id();
$ids[]   = $classic;
$ok( array( '3', '1', '2' ) === $saved( $fresh( $classic ) ), '傳統結帳：三項都記下溫層' );

// 區塊結帳用的方法。
$controller = new Automattic\WooCommerce\StoreApi\Utilities\OrderController();
$order      = $controller->create_order_from_cart();
$order->update_meta_data( '_moksafowo_test', 'yes' );
$order->save();
$block = $order->get_id();
$ids[] = $block;
$ok( array( '3', '1', '2' ) === $saved( $fresh( $block ) ), '區塊結帳：三項都記下溫層' );

// 後台建單，沒有經過結帳。
$order = wc_create_order();
$order->update_meta_data( '_moksafowo_test', 'yes' );
$order->add_product( wc_get_product( $frozen->get_id() ) );
$order->add_product( wc_get_product( $child->get_id() ) );
$order->save();
$manual = $order->get_id();
$ids[]  = $manual;
$groups = static fn( int $id ): array => array_keys( ProductTemp::group_order_items( $fresh( $id ) ) );
$ok( array( '', '' ) === $saved( $fresh( $manual ) ) && array( 2, 3 ) === $groups( $manual ), '後台建單：沒記，照商品分' );

$custom = wc_create_order();
$custom->update_meta_data( '_moksafowo_test', 'yes' );
$line = new WC_Order_Item_Product();
$line->set_name( '手動加的品項' );
$line->set_total( 50 );
$custom->add_item( $line );
$custom->save();
$ids[] = $custom->get_id();
$ok( array( '手動加的品項' ) === ProductTemp::unknown_items( $fresh( $custom->get_id() ) ), '手動加的品項：列為查不到溫層' );

// 訂閱與續扣。
if ( ! class_exists( 'WC_Subscription' ) ) {
	class WC_Subscription extends WC_Order {}
}
$sub = new WC_Subscription();
WC()->checkout()->create_order_line_items( $sub, WC()->cart );
$ok( array( '', '', '' ) === $saved( $sub ), '訂閱：不記溫層' );
foreach ( array( 'wcs_renewal_order_created', 'subscrpt_before_saving_renewal_order' ) as $hook ) {
	$order = new WC_Order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	WC()->checkout()->create_order_line_items( $order, WC()->cart );
	$order->save();
	$ids[] = $order->get_id();
	$had   = $saved( $order );
	$back  = apply_filters( $hook, $order, $order, 0 );
	$ok( array( '3', '1', '2' ) === $had && $back === $order && array( '', '', '' ) === $saved( $fresh( $order->get_id() ) ), $hook . '：續扣訂單清掉複製來的溫層' );
}

// 改溫層。
$frozen->update_meta_data( '_moksafowo_product_temp', '1' );
$frozen->save();
$ok( array( 1, 2, 3 ) === $groups( $classic ), '商品改成常溫：結帳單仍照冷凍' );
$ok( array( 1, 2 ) === $groups( $manual ), '商品改成常溫：後台建的單跟著改' );

// 出貨區塊的提示。
$cards = static function ( int $id, string $method, string $status = 'processing' ) use ( $fresh ): string {
	$order = $fresh( $id );
	foreach ( $order->get_items( 'shipping' ) as $key => $old ) {
		$order->remove_item( $key );
	}
	$ship = new WC_Order_Item_Shipping();
	$ship->set_method_id( $method );
	$order->add_item( $ship );
	$order->set_status( $status );
	$order->save();
	$out = Moksafowo\Modules\Shipping\Admin\TempChangeNotice::add( array( array( 'slot' => 'shipping', 'html' => '<i>card</i>' ) ), $fresh( $id ) );
	return 1 === count( $out ) ? $out[0]['html'] : '';
};
$tcat = new class() extends Moksafowo\Modules\Shipping\Methods\AbstractShippingMethod {
	public array $temps = array( 1 => 'a', 2 => 'b', 3 => 'c' );
	public function __construct() {
		$this->id = 'moksafowo_test_tcat';
	}
	public function supported_temperatures(): array {
		return $this->temps;
	}
};
WC()->shipping()->load_shipping_methods();
WC()->shipping()->shipping_methods['moksafowo_test_tcat'] = $tcat;

$text = $cards( $classic, 'moksafowo_test_tcat' );
$ok( str_contains( $text, '測試冷凍' ) && ! str_contains( $text, '測試常溫' ) && str_contains( $text, ProductTemp::label( 3 ) ) && str_ends_with( $text, '<i>card</i>' ), '改過溫層：出貨區塊只列改過的商品' );
$ok( '<i>card</i>' === $cards( $manual, 'moksafowo_test_tcat' ), '沒記溫層的單：不提示' );
$ok( '<i>card</i>' === $cards( $classic, 'moksafowo_test_tcat', 'completed' ), '已完成的單：不提示' );
$tcat->temps = array( 3 => 'c' );
$ok( '<i>card</i>' === $cards( $classic, 'moksafowo_test_tcat' ), '只有一種溫層的方式：不提示' );
$tcat->temps = array( 1 => 'a', 2 => 'b', 3 => 'c' );
$frozen->update_meta_data( '_moksafowo_product_temp', '3' );
$frozen->save();
$ok( '<i>card</i>' === $cards( $classic, 'moksafowo_test_tcat' ), '改回原本的溫層：不提示' );

// 刪除。
$child->delete( true );
$frozen->delete( true );
foreach ( array( $classic => '傳統結帳', $block => '區塊結帳' ) as $id => $label ) {
	$ok( array( 1, 2, 3 ) === $groups( $id ) && array() === ProductTemp::unknown_items( $fresh( $id ) ), $label . '：商品和規格刪了仍分得出溫層' );
	$order = $fresh( $id );
	$order->calculate_totals();
	$order->save();
	$ok( array( 1, 2, 3 ) === $groups( $id ), $label . '：後台重算後還在' );
}
$parent->update_meta_data( '_moksafowo_product_temp', '1' );
$parent->save();
$ok( '<i>card</i>' === $cards( $classic, 'moksafowo_test_tcat' ), '商品、規格刪了：不拿主商品的溫層來比' );
$ok( 2 === count( ProductTemp::unknown_items( $fresh( $manual ) ) ), '後台建的單：刪除後列為查不到溫層' );

// 顯示。
$item = current( $fresh( $classic )->get_items() );
$ok( array() === $item->get_formatted_meta_data(), '顧客看到的品項：不顯示' );
$ok( in_array( Keys::ITEM_TEMP, ProductTemp::hide_item_meta( array( '_qty' ) ), true ), '後台品項：列入不顯示清單' );

WC()->cart->empty_cart();
$plain->delete( true );
$parent->delete( true );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
