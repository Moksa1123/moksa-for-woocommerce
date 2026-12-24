<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要先啟用 WooCommerce Subscriptions 和 PAYUNi 信用卡）：
 * 訂閱的訂單改用 PAYUNi 付清後，訂閱之後用哪一家扣款。
 *
 * 要和 WooCommerce Subscriptions 自己的做法一致：
 * - 續扣失敗後改付：訂閱換成新的付款方式，由訂閱外掛自己換。
 * - 還沒失敗的續訂單改付：訂閱不換。
 * - 手動續訂的訂閱：續訂單付清不換。
 *
 * 首次付款和重新訂閱的訂單在「請完成付款」頁改付，訂閱外掛會導回結帳頁重建訂閱，不會直接付這一張；
 * 網站自己關掉導回時才會碰到，這兩題只記錄現在的結果（訂閱拿到卡，付款方式不變）。
 *
 * 不連線。做完刪掉自己建的訂單和訂閱。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Payuni\Api\PaymentResponse;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;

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

// 原本那家要真的登記、支援訂閱，不然訂閱外掛會當成手動續訂。
final class Moksafowo_Test_Old_Gateway extends WC_Payment_Gateway {
	public function __construct() {
		$this->id       = 'moksafowo_test_old';
		$this->title    = '原本那家';
		$this->enabled  = 'yes';
		$this->supports = array( 'products', 'subscriptions', 'subscription_cancellation', 'subscription_suspension', 'subscription_reactivation', 'subscription_date_changes', 'subscription_amount_changes' );
	}
}
add_filter( 'woocommerce_payment_gateways', static fn( $all ) => array_merge( $all, array( Moksafowo_Test_Old_Gateway::class ) ) );
WC()->payment_gateways()->init();

$gateway = WC()->payment_gateways()->payment_gateways()[ Credit::GATEWAY_ID ] ?? null;
if ( ! $gateway || ! $gateway->supports( 'subscriptions' ) ) {
	WP_CLI::error( '測試站沒有啟用支援訂閱的 PAYUNi 信用卡' );
}

const OLD_GATEWAY = 'moksafowo_test_old';
$made = array();
$user = get_user_by( 'login', 'wcs-renewal-test' );
$user = $user ? $user->ID : wp_insert_user(
	array(
		'user_login' => 'wcs-renewal-test',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'wcs-renewal@example.com',
	)
);

$order = static function () use ( $user, &$made ): WC_Order {
	$one = wc_create_order( array( 'customer_id' => $user ) );
	$one->set_payment_method( OLD_GATEWAY );
	$one->set_total( '100' );
	$one->save();
	$made[] = $one->get_id();
	return $one;
};
$subscribe = static function ( WC_Order $parent, string $status, bool $manual = false ) use ( $user, &$made ): int {
	$sub = wcs_create_subscription(
		array(
			'order_id'         => $parent->get_id(),
			'customer_id'      => $user,
			'billing_period'   => 'month',
			'billing_interval' => 1,
			'start_date'       => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
		)
	);
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( '月費' );
	$fee->set_total( '100' );
	$sub->add_item( $fee );
	$sub->calculate_totals();
	$sub->set_payment_method( OLD_GATEWAY );
	$sub->set_requires_manual_renewal( $manual );
	$sub->save();
	if ( 'pending' !== $status ) {
		$sub->update_status( $status );
	}
	$made[] = $sub->get_id();
	return $sub->get_id();
};
$renewal = static function ( int $sub, string $status ) use ( &$made ): WC_Order {
	$one    = wcs_create_renewal_order( wcs_get_subscription( $sub ) );
	$made[] = $one->get_id();
	$one->set_payment_method( OLD_GATEWAY );
	$one->save();
	if ( 'pending' !== $status ) {
		$one->update_status( $status );
	}
	return wc_get_order( $one->get_id() );
};
/** 顧客在付款頁改選 PAYUNi：WooCommerce 先把訂單換成新的付款方式，之後收到付款結果。 */
$pay = static function ( int $id, string $hash ): WC_Order {
	$one = wc_get_order( $id );
	$one->set_payment_method( Credit::GATEWAY_ID );
	$one->save();
	PaymentResponse::apply_backend_result(
		wc_get_order( $id ),
		array(
			'Status'      => 'SUCCESS',
			'TradeStatus' => '1',
			'TradeNo'     => 'T' . $id,
			'TradeAmt'    => '100',
			'PaymentType' => '1',
			'CreditHash'  => $hash,
			'Card4No'     => '4242',
		)
	);
	return wc_get_order( $id );
};
$see = static function ( int $id ): array {
	$sub = wcs_get_subscription( $id );
	return array(
		'method' => $sub->get_payment_method(),
		'manual' => $sub->is_manual(),
		'card'   => (string) $sub->get_meta( OrderMeta::CREDIT_TOKEN_ID ),
		'status' => $sub->get_status(),
	);
};

// 1. 首次付款的訂單。
$parent = $order();
$sub    = $subscribe( $parent, 'pending' );
$paid   = $pay( $parent->get_id(), 'HASH1' );
$now    = $see( $sub );
$ok( $paid->is_paid() && 'HASH1' === $now['card'], '首次付款改用 PAYUNi：付清，訂閱拿到這張卡', $now );
WP_CLI::log( '--  首次付款改用 PAYUNi（要先關掉導回結帳頁）：訂閱的付款方式 ' . $now['method'] );

// 2. 訂單同時是另一個訂閱的重新訂閱：已結束的舊訂閱不能動。
$first = $order();
$old   = $subscribe( $first, 'pending' );
wcs_get_subscription( $old )->update_status( 'cancelled' );
$again = $order();
WCS_Related_Order_Store::instance()->add_relation( $again, wcs_get_subscription( $old ), 'resubscribe' );
$new  = $subscribe( $again, 'pending' );
$was  = $see( $old );
$paid = $pay( $again->get_id(), 'HASH2' );
$ok( $paid->is_paid() && 'HASH2' === $see( $new )['card'], '重新訂閱改用 PAYUNi：付清，新的訂閱拿到這張卡', $see( $new ) );
WP_CLI::log( '--  重新訂閱改用 PAYUNi（要先關掉導回結帳頁）：新訂閱的付款方式 ' . $see( $new )['method'] );
$ok( $was === $see( $old ), '重新訂閱改用 PAYUNi：已結束的舊訂閱什麼都不變', array( $was, $see( $old ) ) );

// 3. 續扣失敗後改付：訂閱外掛自己換。
$sub  = $subscribe( $order(), 'active' );
$bill = $renewal( $sub, 'failed' );
$was  = $see( $sub );
$paid = $pay( $bill->get_id(), 'HASH3' );
$now  = $see( $sub );
$ok( 'on-hold' === $was['status'] && $paid->is_paid() && Credit::GATEWAY_ID === $now['method'] && 'HASH3' === $now['card'] && 'active' === $now['status'], '續扣失敗後改用 PAYUNi：訂閱換成 PAYUNi 和這張卡', array( $was, $now ) );

// 4. 還沒失敗的續訂單改付：不換。
$sub  = $subscribe( $order(), 'active' );
wcs_get_subscription( $sub )->update_status( 'on-hold' );
$bill = $renewal( $sub, 'pending' );
$paid = $pay( $bill->get_id(), 'HASH4' );
$now  = $see( $sub );
$ok( $paid->is_paid() && OLD_GATEWAY === $now['method'] && ! $now['manual'], '還沒失敗的續訂單改用 PAYUNi：訂閱維持原本的付款方式', $now );

// 5. 手動續訂的訂閱：不換。
$sub  = $subscribe( $order(), 'active', true );
wcs_get_subscription( $sub )->update_status( 'on-hold' );
$bill = $renewal( $sub, 'failed' );
$paid = $pay( $bill->get_id(), 'HASH5' );
$now  = $see( $sub );
$ok( $paid->is_paid() && OLD_GATEWAY === $now['method'] && $now['manual'], '手動續訂的訂閱改用 PAYUNi 付續訂單：維持手動', $now );

foreach ( array_reverse( $made ) as $id ) {
	$one = wc_get_order( $id );
	$one && $one->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
