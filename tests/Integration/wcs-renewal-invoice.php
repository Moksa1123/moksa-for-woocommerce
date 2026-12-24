<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要先啟用 WooCommerce Subscriptions）：續扣單的發票買受人資料。
 *
 * 用訂閱外掛自己的函式把訂單欄位複製到訂閱、再建續扣單，看送給 PAYUNi 的發票參數。只組參數，不連線。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Payuni\Api\PaymentInvoice;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! function_exists( 'wcs_create_renewal_order' ) ) {
	WP_CLI::error( '只在本機、啟用 WooCommerce Subscriptions 的測試站跑' );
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
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'test', 'no network' ), PHP_INT_MAX );
$had                             = PayuniPayment::$einvoice_enabled;
PayuniPayment::$einvoice_enabled = true;
$user                            = get_user_by( 'login', 'wcs-renewal-test' );
$user                            = $user ? $user->ID : wp_insert_user(
	array(
		'user_login' => 'wcs-renewal-test',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'wcs-renewal@example.com',
	)
);

$renew = static function ( array $meta ) use ( $user ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $user ) );
	$order->set_payment_method( 'moksafowo_payuni_credit' );
	$order->set_billing_first_name( '測試' );
	$order->set_total( '100' );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->save();
	$sub = wcs_create_subscription(
		array(
			'order_id'         => $order->get_id(),
			'customer_id'      => $user,
			'billing_period'   => 'month',
			'billing_interval' => 1,
		)
	);
	wcs_copy_order_meta( $order, $sub, 'subscription' );
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( '月費' );
	$fee->set_total( '100' );
	$sub->add_item( $fee );
	$sub->calculate_totals();
	$sub->save();
	return wc_get_order( wcs_create_renewal_order( wc_get_order( $sub->get_id() ) )->get_id() );
};
$pick = static function ( WC_Order $order ): string {
	$args = PaymentInvoice::direct_args( $order );
	return trim( ( $args['CarrierType'] ?? '沒請開票' ) . ' ' . ( $args['CarrierInfo'] ?? '' ) );
};

$used = array(
	Keys::ECPAY_INVOICE_NUMBER => 'AB12345678',
	Keys::PAYUNI_EINVOICE_NO   => 'CD12345678',
	Keys::INVOICE_LAST_ERROR   => array( 'message' => 'x' ),
);
$rows = array(
	'結帳選統編'        => array(
		array(
			Keys::INVOICE_TYPE      => 'b2b',
			Keys::INVOICE_BUYER_UBN => '12345675',
		),
		'Company 12345675',
		false,
	),
	'結帳選捐贈'        => array(
		array(
			Keys::INVOICE_TYPE      => 'b2c_donate',
			Keys::INVOICE_LOVE_CODE => '919',
		),
		'Donate 919',
		false,
	),
	'RY Tools 統編'  => array(
		array(
			'_invoice_type' => 'company',
			'_invoice_no'   => '12345675',
		),
		'沒請開票',
		true,
	),
	'woomp 捐贈'     => array(
		array(
			'_ecpay_invoice_data' => array(
				'_invoice_type'   => 'donate',
				'_invoice_donate' => '919',
			),
		),
		'沒請開票',
		true,
	),
	'RY Tools 雲端發票' => array(
		array(
			'_invoice_type'         => 'personal',
			'_invoice_carruer_type' => 'ecpay_host',
		),
		'amego',
		false,
	),
	'沒有任何發票資料'     => array( array(), 'amego', false ),
);
foreach ( $rows as $name => [ $meta, $want, $listed ] ) {
	$renewal = $renew( $meta + $used );
	$got     = $pick( $renewal );
	$ok( $want === $got, "{$name}：{$want}", $got );
	$ok( $listed === array_key_exists( $renewal->get_id(), (array) get_option( PaymentReview::OPTION, array() ) ), "{$name}：" . ( $listed ? '列入核對' : '不列入核對' ) );
	$ok( array() === array_filter( array_keys( $used ), static fn( $key ) => '' !== $renewal->get_meta( $key ) ), "{$name}：發票號碼和錯誤沒帶過去" );
}

PayuniPayment::$einvoice_enabled = $had;
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
