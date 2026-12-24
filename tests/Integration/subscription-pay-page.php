<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，不能裝 WooCommerce Subscriptions）：在「請完成付款」頁改用 PAYUNi 付清訂閱的訂單。
 *
 * 用替身模擬訂閱外掛，記錄目前的行為，還沒有改法：訂閱拿到 PAYUNi 的卡，付款方式卻還是原本那個。
 *
 * 什麼時候會碰到（對照 woocommerce-subscriptions-core 原始碼）：
 * - 母單待付款或失敗：WCS_Cart_Initial_Payment::maybe_setup_cart 會把顧客導回結帳頁，
 *   WC_Subscriptions_Checkout::process_checkout 刪掉舊訂閱，再用訂單的付款方式建立新的。不會碰到。
 * - 重新訂閱的訂單：WCS_Cart_Resubscribe::maybe_setup_cart 一樣導回結帳頁。不會碰到。
 * - 網站用 wcs_setup_cart_for_subscription_initial_payment 關掉導回：會停在付款頁，才會碰到。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Payuni\Api\PaymentResponse;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;

if ( class_exists( 'WC_Subscriptions' ) || 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機、沒裝訂閱外掛的測試站跑' );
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

// 替身：訂閱用一張帶標記的訂單代替，用訂單上的欄位記住是哪一張的訂閱。
class_alias( stdClass::class, 'WC_Subscriptions' );
function wcs_is_subscription( $order ): bool {
	return 'yes' === $order->get_meta( '_moksafowo_test_is_sub' );
}
function wcs_get_subscriptions_for_order( $order ): array {
	$sub = wc_get_order( absint( $order->get_meta( '_moksafowo_test_sub' ) ) );
	return $sub ? array( $sub->get_id() => $sub ) : array();
}
function wcs_order_contains_subscription( $order ): bool {
	return array() !== wcs_get_subscriptions_for_order( $order );
}

$sub = wc_create_order();
$sub->set_payment_method( 'moksafowo_ecpay_credit' );
$sub->update_meta_data( '_moksafowo_test_is_sub', 'yes' );
$sub->save();
$order = wc_create_order();
$order->set_payment_method( Credit::GATEWAY_ID ); // 付款頁送出時 WC 會把訂單換成新的付款方式。
$order->set_total( '100' );
$order->update_meta_data( '_moksafowo_test_sub', (string) $sub->get_id() );
$order->save();

$ok( Subscriptions::order_has_subscription( $order ), '替身：這張訂單有訂閱' );
PaymentResponse::apply_backend_result(
	$order,
	array(
		'Status'      => 'SUCCESS',
		'TradeStatus' => '1',
		'TradeNo'     => 'T1',
		'TradeAmt'    => '100',
		'PaymentType' => '1',
		'CreditHash'  => 'HASH1',
		'Card4No'     => '4242',
	)
);
$paid = wc_get_order( $order->get_id() );
$sub  = wc_get_order( $sub->get_id() );
$ok( $paid->is_paid(), '訂單付清', $paid->get_status() );
$ok( 'HASH1' === $sub->get_meta( OrderMeta::CREDIT_TOKEN_ID ), '訂閱拿到這張卡' );
$ok( 'moksafowo_ecpay_credit' === $sub->get_payment_method(), '現況：訂閱的付款方式沒有跟著換，下一期還是用原本的扣', $sub->get_payment_method() );

$paid->delete( true );
$sub->delete( true );
0 === $fail ? WP_CLI::success( '重現成功（記錄現況，還沒改）' ) : WP_CLI::error( "{$fail} 項失敗" );
