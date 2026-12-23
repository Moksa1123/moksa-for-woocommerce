<?php
/**
 * 整合測試（測試站 wp eval-file）：買受人資料只有舊外掛記得的訂單，不自動開票，改請店家處理。
 *
 * 會建測試訂單，結束時刪除並還原核對清單。對外連線全部攔下，不會真的開票。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Compat\LegacyOrderData;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Order\Meta\Keys;

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};

// 核對清單整站只有一份；這支測試改用自己的，和別的測試同時跑才不會互相清掉。
$review = 'moksafowo_test_review_' . getmypid();
add_filter( 'pre_option_' . PaymentReview::OPTION, static fn() => get_option( $review, array() ) );
add_filter(
	'pre_update_option_' . PaymentReview::OPTION,
	static function ( $value, $old ) use ( $review ) {
		update_option( $review, $value );
		return $old;
	},
	10,
	2
);
$ids    = [];
$http   = 0;
$block  = static function () use ( &$http ) {
	++$http;
	return new WP_Error( 'blocked', 'blocked by test' );
};
add_filter( 'pre_http_request', $block, 1 );

$make  = static function ( array $meta, float $total = 100 ) use ( &$ids ): WC_Order {
	$order = wc_create_order();
	$item  = new WC_Order_Item_Fee();
	$item->set_name( 'test' );
	$item->set_total( (string) $total );
	$order->add_item( $item );
	$order->set_billing_first_name( '小明' );
	$order->set_billing_company( '測試公司' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_total( (string) $total );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->set_status( 'processing' );
	$order->save();
	$ids[] = $order->get_id();
	return $order;
};
$rows  = static fn( WC_Order $o ): array => (array) ( get_option( PaymentReview::OPTION, [] )[ $o->get_id() ] ?? [] );
$notes = static fn( WC_Order $o, string $find ): int => count( array_filter( wc_get_order_notes( [ 'order_id' => $o->get_id() ] ), static fn( $n ): bool => str_contains( $n->content, $find ) ) );
$woomp = static fn( array $data ): array => [ '_ecpay_invoice_data' => $data ];

// 1. 哪些要請店家處理。
$cases = [
	[ 'woomp 公司', $woomp( [ '_invoice_type' => 'company', '_invoice_tax_id' => '12345675', '_invoice_company_name' => '測試公司' ] ), '12345675' ],
	[ 'woomp 捐贈', $woomp( [ '_invoice_type' => 'donate', '_invoice_donate' => '168001' ] ), '168001' ],
	[ 'woomp 手機條碼', $woomp( [ '_invoice_type' => 'individual', '_invoice_individual' => '手機條碼', '_invoice_carrier' => '/ABC1234' ] ), '/ABC1234' ],
	[ 'woomp 雲端發票', $woomp( [ '_invoice_type' => 'individual', '_invoice_individual' => '雲端發票' ] ), null ],
	[ 'RY 公司', [ '_invoice_type' => 'company', '_invoice_no' => '12345675' ], '12345675' ],
	[ 'RY 自然人憑證', [ '_invoice_type' => 'personal', '_invoice_carruer_type' => 'MOICA', '_invoice_carruer_no' => 'AB12345678901234' ], 'AB12345678901234' ],
	[ 'RY 紙本', [ '_invoice_type' => 'personal', '_invoice_carruer_type' => 'none' ], __( 'Paper invoice', 'moksa-for-woocommerce' ) ],
	[ 'RY 雲端發票', [ '_invoice_type' => 'personal', '_invoice_carruer_type' => 'smilepay_host' ], null ],
	[ '綠界官方 公司', [ '_wooecpay_invoice_type' => 'c', '_wooecpay_invoice_customer_identifier' => '12345675' ], '12345675' ],
	[ '綠界官方 紙本', [ '_wooecpay_invoice_type' => 'p', '_wooecpay_invoice_carruer_type' => '0' ], __( 'Paper invoice', 'moksa-for-woocommerce' ) ],
	[ '綠界官方 雲端發票', [ '_wooecpay_invoice_type' => 'p', '_wooecpay_invoice_carruer_type' => '1' ], null ],
	[ '沒有舊資料', [], null ],
	[ '這裡已選發票類型', [ Keys::INVOICE_TYPE => 'b2b', '_invoice_type' => 'company', '_invoice_no' => '12345675' ], null ],
];
foreach ( $cases as [ $label, $meta, $want ] ) {
	$got = LegacyOrderData::unread_buyer( $make( $meta ) );
	$ok( null === $want ? [] === $got : in_array( $want, $got, true ), $label . ( null === $want ? '：照舊自動開' : '：不自動開' ), $got );
}
$free = LegacyOrderData::unread_buyer( $make( [ '_invoice_type' => 'company', '_invoice_no' => '12345675' ], 0 ) );
$ok( [] === $free, '零元訂單：不列入', $free );

// 2. 五家自動開票的入口。
$entries = [
	'綠界'   => [ \Moksafowo\Modules\EcpayInvoice\Module::class, 'deferred_issue' ],
	'光貿'   => [ \Moksafowo\Modules\AmegoInvoice\Module::class, 'async_issue' ],
	'ezPay'  => [ \Moksafowo\Modules\EzpayInvoice\Module::class, 'async_issue' ],
	'PayNow' => [ \Moksafowo\Modules\PaynowInvoice\Module::class, 'async_issue' ],
	'速買配' => [ \Moksafowo\Modules\SmilepayInvoice\Module::class, 'async_issue' ],
];
foreach ( $entries as $name => $entry ) {
	$order = $make( [ '_invoice_type' => 'company', '_invoice_no' => '12345675' ] );
	$http  = 0;
	$entry( $order->get_id() );
	$entry( $order->get_id() );
	$fresh = wc_get_order( $order->get_id() );
	$ok( 0 === $http && '' === (string) $fresh->get_meta( Keys::INVOICE_LAST_ERROR ), $name . '：沒有送出開票', [ $http, $fresh->get_meta( Keys::INVOICE_LAST_ERROR ) ] );
	$ok( isset( $rows( $order )['legacy_buyer'] ) && 1 === $notes( $order, '12345675' ), $name . '：列入提醒，備註附統編而且只寫一次', [ $rows( $order ), $notes( $order, '12345675' ) ] );
}

// 3. 後台提醒：還沒開就列出，開好或取消就自動移出。
wp_set_current_user( (int) get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] );
$render = static function (): string {
	ob_start();
	PaymentReview::render();
	return (string) ob_get_clean();
};
update_option( PaymentReview::OPTION, [] );
$order = $make( [ '_invoice_type' => 'company', '_invoice_no' => '12345675' ] );
LegacyOrderData::skip_auto_issue( $order );
$ok( str_contains( $render(), '#' . $order->get_order_number() . '<' ), '還沒開票：後台有列出' );
$order->update_meta_data( Keys::ECPAY_INVOICE_NUMBER, 'AB12345678' );
$order->save();
$ok( ! str_contains( $render(), '#' . $order->get_order_number() . '<' ) && [] === $rows( $order ), '店家開好了：自動移出', $rows( $order ) );
$order = $make( [ '_invoice_type' => 'company', '_invoice_no' => '12345675' ] );
LegacyOrderData::skip_auto_issue( $order );
$order->update_status( 'cancelled' );
$render();
$ok( [] === $rows( $order ), '訂單取消：自動移出', $rows( $order ) );

remove_filter( 'pre_http_request', $block, 1 );
foreach ( $ids as $id ) {
	wc_get_order( $id )->delete( true );
}
delete_option( $review );

0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
