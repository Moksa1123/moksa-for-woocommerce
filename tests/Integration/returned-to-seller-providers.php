<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：未取件包裹退回途中、賣家領回後，各家物流的訂單處理和「自動取消」勾選。
 *
 * 會建測試商品和訂單，結束時刪除。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\NewebpayShipping\Operations\StatusMapper as Newebpay;
use Moksafowo\Modules\PayuniShipping\Webhook\StatusMapper as Payuni;
use Moksafowo\Modules\EcpayShipping\Webhook\StatusMapper as Ecpay;
use Moksafowo\Modules\Shipping\Webhook\ReturnedToSeller;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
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

$product = new WC_Product_Simple();
$product->set_name( '退回測試商品' );
$product->set_regular_price( '100' );
$product->set_manage_stock( true );
$product->set_stock_quantity( 50 );
$product->save();
$made  = array();
$stock = static fn(): int => (int) wc_get_product( $product->get_id() )->get_stock_quantity();
$make  = static function ( string $gateway, int $packages = 1, string $status = 'processing' ) use ( $product, &$made ): WC_Order {
	$order = wc_create_order();
	$order->add_product( $product, 1 );
	for ( $i = 0; $i < $packages; $i++ ) {
		$item = new WC_Order_Item_Shipping();
		$item->set_method_id( 0 === $i ? 'test_cvs' : 'flat_rate' );
		$order->add_item( $item );
	}
	$order->set_payment_method( $gateway );
	$order->calculate_totals( false );
	$order->save();
	$order->update_status( $status );
	$made[] = $order->get_id();
	return wc_get_order( $order->get_id() );
};
$notes = static fn( WC_Order $o, string $a, string $b ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ), static fn( $n ) => str_contains( $n->content, $a ) || str_contains( $n->content, $b ) ) );
$again = static fn( WC_Order $o ): WC_Order => wc_get_order( $o->get_id() );

$cases = array(
	'綠界'   => array(
		static fn( $o ) => Ecpay::handle_legacy_action( $o, '2072', '包裹已退至原寄件門市' ),
		static fn( $o ) => Ecpay::handle_legacy_action( $o, '2070', '賣家已取退回包裹' ),
	),
	'統一金流' => array(
		static fn( $o ) => Payuni::handle_legacy_action( $o, '51', '退件商品已到寄件門市(RINTO)' ),
		static fn( $o ) => Payuni::handle_legacy_action( $o, '51', '退件商品已完成取件(RESPBCOL-BCOL)' ),
	),
	'藍新'   => array(
		static fn( $o ) => Newebpay::apply( $o, '-2' ),
		static fn( $o ) => Newebpay::apply( $o, '-1' ),
	),
	'共用規則' => array(
		static fn( $o ) => $o->update_status( 'moksa-unclaimed' ),
		static fn( $o ) => ReturnedToSeller::handle( $o, '6' ),
	),
);
$old = get_option( ReturnedToSeller::OPTION );
foreach ( array( 'yes', 'no' ) as $on ) {
	update_option( ReturnedToSeller::OPTION, $on );
	foreach ( $cases as $name => [ $returning, $returned ] ) {
		$before = $stock();
		$o      = $make( 'cod' );
		$returning( $o );
		$o = $again( $o );
		$ok( 'moksa-unclaimed' === $o->get_status() && $stock() === $before - 1, "{$name}（勾選 {$on}）退回途中：未取件、庫存不動", $o->get_status() );
		$returned( $o );
		$o = $again( $o );
		if ( 'yes' === $on ) {
			$ok( 'cancelled' === $o->get_status() && $stock() === $before, "{$name}（勾選）賣家領回：取消、庫存加回", array( $o->get_status(), $stock(), $before ) );
		} else {
			$returned( $o );
			$o = $again( $o );
			$n = $notes( $o, 'not cancelled automatically', '沒有自動取消' );
			$ok( 'moksa-unclaimed' === $o->get_status() && $stock() === $before - 1 && 1 === $n, "{$name}（沒勾）賣家領回：停在未取件、庫存不動、提醒一次", array( $o->get_status(), $n ) );
			$ok( ReturnedToSeller::is_settled( $o ), "{$name}（沒勾）之後不再補查" );
			$o->update_status( 'cancelled' );
			$ok( $stock() === $before, "{$name}（沒勾）自己改成取消：庫存加回", $stock() );
		}
	}
}
update_option( ReturnedToSeller::OPTION, 'yes' );
foreach ( $cases as $name => [ $returning, $returned ] ) {
	$o = $make( 'moksafowo_ecpay_credit' );
	$returning( $o );
	$returned( $again( $o ) );
	$o = $again( $o );
	$ok( 'moksa-unclaimed' === $o->get_status() && 1 === $notes( $o, 'already paid', '已付款' ), "{$name} 已付款：不取消、提醒一次", $o->get_status() );
	$o = $make( 'cod', 2 );
	$returning( $o );
	$returned( $again( $o ) );
	$ok( 'moksa-unclaimed' === $again( $o )->get_status(), "{$name} 另有宅配包裹：不取消", $again( $o )->get_status() );
}
// 沒有未取件記號的舊單：店家可能已自己加過庫存，只提醒、不取消，之後不再補查。
foreach ( $cases as $name => [ $returning, $returned ] ) {
	$o = $make( 'cod' );
	$returning( $o );
	$o = $again( $o );
	$ok( 'yes' === $o->get_meta( '_moksafowo_unclaimed_entered' ), "{$name} 進入未取件時有記號" );
	$o->delete_meta_data( '_moksafowo_unclaimed_entered' );
	$o->save();
	wc_update_product_stock( $product->get_id(), 1, 'increase' );
	$before = $stock();
	$returned( $again( $o ) );
	$returned( $again( $o ) );
	$o = $again( $o );
	$ok( 'moksa-unclaimed' === $o->get_status() && $stock() === $before, "{$name} 舊單賣家領回（通知兩次）：不取消、庫存不動", array( $o->get_status(), $before, $stock() ) );
	$ok( 1 === $notes( $o, 'not cancelled automatically', '沒有自動取消' ) && ReturnedToSeller::is_settled( $o ), "{$name} 舊單：提醒一次、之後不再補查" );
}
$o = $make( 'cod' );
$o->add_order_note( 'x' );
$o->save();
$ok( '' === (string) $again( $o )->get_meta( '_moksafowo_unclaimed_entered' ), '沒進未取件的訂單沒有記號' );

// 店家在後台改成未取件：有記號，領回時照常取消。
$before = $stock();
$o      = $make( 'cod' );
$o->set_status( 'moksa-unclaimed' );
$o->save();
Newebpay::apply( $again( $o ), '-1' );
$ok( 'cancelled' === $again( $o )->get_status() && $stock() === $before, '店家手動改未取件後賣家領回：取消、庫存加回', array( $again( $o )->get_status(), $before, $stock() ) );

// 停用自訂狀態：訂單留在原狀態、沒有記號，領回時照常取消。
$statuses = array( \Moksafowo\Modules\Shipping\Statuses\Registrar::class, 'add_to_wc_order_statuses' );
remove_filter( 'wc_order_statuses', $statuses );
foreach ( array_slice( $cases, 0, 3 ) as $name => [ $returning, $returned ] ) {
	$before = $stock();
	$o      = $make( 'cod' );
	$returning( $o );
	$o = $again( $o );
	$ok( 'processing' === $o->get_status() && '' === (string) $o->get_meta( '_moksafowo_unclaimed_entered' ), "{$name} 停用未取件狀態、退回途中：狀態不變、沒有記號", $o->get_status() );
	$returned( $o );
	$returned( $again( $o ) );
	$ok( 'cancelled' === $again( $o )->get_status() && $stock() === $before, "{$name} 停用未取件狀態、賣家領回（通知兩次）：取消、庫存加回一次", array( $again( $o )->get_status(), $before, $stock() ) );
}
add_filter( 'wc_order_statuses', $statuses );

$o = $make( 'cod', 1, 'completed' );
Newebpay::apply( $o, '-3' );
$ok( 'completed' === $again( $o )->get_status(), '藍新 已完成後才退貨：不改狀態', $again( $o )->get_status() );
Payuni::handle_legacy_action( $o, '51', '退件商品已完成取件(RESPBCOL-BCOL)' );
$ok( 'cancelled' !== $again( $o )->get_status(), '已完成的訂單不自動取消', $again( $o )->get_status() );

// 統一金流 56：已交給黑貓寄回、還沒送到賣家。
foreach ( array( 'cod' => array( 'It has not arrived yet', '還沒送到' ), 'moksafowo_ecpay_credit' => array( 'on its way back to you', '正由宅配寄回給你' ) ) as $gateway => $text ) {
	foreach ( array( '', '55' ) as $first ) {
		$before = $stock();
		$o      = $make( $gateway );
		if ( '' !== $first ) {
			Payuni::handle_legacy_action( $o, $first, '賣家未取' );
		}
		Payuni::handle_legacy_action( $again( $o ), '56', '已轉宅配退回' );
		Payuni::handle_legacy_action( $again( $o ), '56', '已轉宅配退回' );
		$o = $again( $o );
		$n = $notes( $o, $text[0], $text[1] );
		$ok( 'moksa-unclaimed' === $o->get_status() && $stock() === $before - 1 && 1 === $n && ReturnedToSeller::is_settled( $o ), "統一金流 56（{$gateway}，先收到「{$first}」，通知兩次）：未取件、庫存不動、提醒一次、不再補查", array( $o->get_status(), $n ) );
		$o->update_status( 'cancelled' );
		$ok( $stock() === $before, "統一金流 56（{$gateway}）店家收到後改取消：庫存加回", $stock() );
	}
}

false === $old ? delete_option( ReturnedToSeller::OPTION ) : update_option( ReturnedToSeller::OPTION, $old );
foreach ( $made as $id ) {
	wc_get_order( $id )->delete( true );
}
$product->delete( true );

0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
