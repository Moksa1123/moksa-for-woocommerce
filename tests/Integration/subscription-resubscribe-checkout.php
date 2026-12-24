<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要先啟用 WooCommerce Subscriptions）：
 * 顧客按「重新訂閱」，走訂閱外掛的購物車和 WooCommerce 結帳的處理程式，再模擬付款結果。
 *
 * 傳統結帳走 WC_Checkout::process_checkout，區塊結帳走 Store API 的 /wc/store/v1/checkout。
 * 付款方式：內建銀行轉帳（對照）、PAYUNi、藍新定期定額。
 * 原本的訂閱：已取消、待取消（已付的期間還沒過完）、待取消而且購物車多一件一般商品。
 * 驗：付款結果只寫進新的訂閱。新訂閱最後的狀態只記錄，拿內建付款方式對照。
 * 不連線。做完刪掉自己建的訂單、訂閱、商品。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\CardRevocation;
use Moksafowo\Modules\Newebpay\Api\PeriodHandler;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Modules\Payuni\Api\PaymentResponse;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! class_exists( 'WCS_Cart_Resubscribe' ) ) {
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
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'test', 'no network' ), PHP_INT_MAX );
add_filter( 'pre_option_woocommerce_subscriptions_accept_manual_renewals', static fn() => 'yes' );
add_filter( 'pre_option_woocommerce_bacs_settings', static fn() => array( 'enabled' => 'yes', 'title' => 'BACS' ) );
add_filter( 'pre_option_moksafowo_payuni_payment_sandbox_enabled', static fn() => 'no' );
add_filter( 'pre_option_woocommerce_' . CreditPeriod::GATEWAY_ID . '_settings', static fn() => array( 'enabled' => 'yes', 'title' => 'period' ) );
add_filter( 'woocommerce_payment_gateways', static fn( $all ) => in_array( CreditPeriod::class, $all, true ) ? $all : array_merge( $all, array( CreditPeriod::class ) ) );
// 沒填憑證的付款方式不會出現在結帳頁；這裡只是假值。
foreach ( array( 'payuni_payment_merchant_id', 'payuni_payment_hashkey', 'payuni_payment_hashiv', 'newebpay_merchant_id', 'newebpay_hash_key', 'newebpay_hash_iv' ) as $one ) {
	add_filter( "pre_option_moksafowo_{$one}", static fn() => str_pad( 'LOCALTEST', str_contains( $one, 'key' ) ? 32 : 16, '0' ) );
}
add_filter( 'pre_option_moksafowo_newebpay_sandbox_enabled', static fn() => 'no' );
\Moksafowo\Settings\Memo::flush();
// 結帳完成會轉址然後結束程式；丟出 Error 才不會被結帳程式當成付款失敗接走。
remove_all_filters( 'wp_redirect' );
add_filter(
	'wp_redirect',
	static function ( $url ) {
		throw new Error( 'redirect:' . $url );
	}
);
WC()->payment_gateways()->init();

$made = array();
$user = wp_insert_user( array( 'user_login' => 'wcs-checkout-' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'c' . wp_rand() . '@example.com', 'role' => 'customer' ) );
wp_set_current_user( $user );
wc_load_cart();

$plan = new WC_Product_Subscription();
$plan->set_name( '測試月費' );
$plan->set_virtual( true );
$plan->set_regular_price( '100' );
$plan->set_price( '100' );
foreach ( array( '_subscription_price' => '100', '_subscription_period' => 'month', '_subscription_period_interval' => '1', '_subscription_length' => '0', '_subscription_sign_up_fee' => '0', '_subscription_trial_length' => '0', '_subscription_trial_period' => 'day' ) as $key => $value ) {
	$plan->update_meta_data( $key, $value );
}
$plan->save();
$extra = new WC_Product_Simple();
$extra->set_name( '測試商品' );
$extra->set_virtual( true );
$extra->set_regular_price( '50' );
$extra->save();

$cart_class = null;
foreach ( $GLOBALS['wp_filter']['woocommerce_order_status_changed']->callbacks as $list ) {
	foreach ( $list as $one ) {
		if ( is_array( $one['function'] ) && $one['function'][0] instanceof WCS_Cart_Resubscribe ) {
			$cart_class = $one['function'][0];
		}
	}
}

/** 原本的訂閱：付過一期，然後取消。 */
$original = static function ( string $gateway, string $status ) use ( $user, $plan, &$made ): int {
	$order = wc_create_order( array( 'customer_id' => $user ) );
	$order->add_product( $plan, 1 );
	$order->set_payment_method( $gateway );
	$order->calculate_totals();
	$order->save();
	$sub = wcs_create_subscription( array( 'order_id' => $order->get_id(), 'customer_id' => $user, 'billing_period' => 'month', 'billing_interval' => 1, 'start_date' => gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS ) ) );
	$sub->add_product( $plan, 1 );
	$sub->calculate_totals();
	$sub->set_payment_method( $gateway );
	$sub->update_dates( array( 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS ) ) );
	$sub->update_meta_data( OrderMeta::CREDIT_TOKEN_ID, 'OLDCARD' );
	$sub->update_meta_data( Keys::NEWEBPAY_PERIOD_NO, 'PERIODOLD' );
	$sub->save();
	$order->payment_complete( 'T0' );
	$sub = wcs_get_subscription( $sub->get_id() );
	sleep( 2 );
	$sub->update_status( 'pending-cancel' );
	'cancelled' === $status && $sub->update_status( 'cancelled' );
	array_push( $made, $order->get_id(), $sub->get_id() );
	return $sub->get_id();
};

$situations = array( '已取消' => array( 'cancelled', false ), '待取消' => array( 'pending-cancel', false ), '待取消＋一般商品' => array( 'pending-cancel', true ) );
$ways       = array( 'bacs' => array( '內建銀行轉帳', array( '先保留', '區塊結帳，先保留' ) ), Credit::GATEWAY_ID => array( 'PAYUNi', array( '直接付清', '先保留', '區塊結帳，直接付清', '區塊結帳，先保留' ) ), CreditPeriod::GATEWAY_ID => array( '藍新定期定額', array( '直接付清', '區塊結帳，直接付清' ) ) );

foreach ( $ways as $gateway => list( $name, $flows ) ) {
	foreach ( $situations as $word => list( $status, $more ) ) {
		foreach ( $flows as $flow ) {
			$tag = "{$name}，原本的訂閱{$word}，{$flow}：";
			$old = $original( $gateway, $status );
			wc_clear_notices();
			$_GET = array( 'resubscribe' => $old, '_wpnonce' => wp_create_nonce( WCS_Cart_Resubscribe::get_nonce_action( $old ) ) );
			try {
				$cart_class->maybe_setup_cart();
			} catch ( Error $e ) {
				$to = $e->getMessage();
			}
			$_GET = array();
			$more && WC()->cart->add_to_cart( $extra->get_id() );
			WC()->cart->calculate_totals();
			$total = WC()->cart->get_total( 'edit' );
			if ( WC()->cart->is_empty() ) {
				$ok( false, $tag . '重新訂閱放進購物車', wc_get_notices() );
				continue;
			}
			if ( ! isset( WC()->payment_gateways()->get_available_payment_gateways()[ $gateway ] ) ) {
				WP_CLI::log( "--  {$tag}結帳金額 {$total}，結帳頁沒有這個付款方式，走不到" );
				continue;
			}
			$_POST = array( 'payment_method' => $gateway, 'terms' => '1', 'billing_first_name' => '測', 'billing_last_name' => '試', 'billing_country' => 'TW', 'billing_address_1' => '一路 1 號', 'billing_city' => '台北', 'billing_state' => (string) array_key_first( (array) WC()->countries->get_states( 'TW' ) ), 'billing_postcode' => '100', 'billing_phone' => '0912345678', 'billing_email' => 'c@example.com', 'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ) );
			$_REQUEST = $_POST;
			WC()->session->set( 'order_awaiting_payment', null );
			wc_clear_notices();
			$to = '';
			if ( str_starts_with( $flow, '區塊' ) ) {
				$address = array( 'first_name' => '測', 'last_name' => '試', 'company' => '', 'address_1' => $_POST['billing_address_1'], 'address_2' => '', 'city' => $_POST['billing_city'], 'state' => $_POST['billing_state'], 'postcode' => '100', 'country' => 'TW', 'phone' => $_POST['billing_phone'] );
				$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
				$request->set_header( 'Content-Type', 'application/json' );
				$request->set_body( wp_json_encode( array( 'billing_address' => $address + array( 'email' => 'c@example.com' ), 'shipping_address' => $address, 'payment_method' => $gateway, 'payment_data' => array() ) ) );
				// 付款方式清單在登記路由時就定下來，每次重新登記。
				$GLOBALS['wp_rest_server'] = null;
				$answer                    = rest_do_request( $request );
				$to     = 200 === $answer->get_status() ? 'redirect:' : wp_json_encode( $answer->get_data(), JSON_UNESCAPED_UNICODE );
			} else {
				try {
					WC()->checkout()->process_checkout();
				} catch ( Error $e ) {
					$to = $e->getMessage();
				}
			}
			$orders = wc_get_orders( array( 'customer_id' => $user, 'type' => 'shop_order', 'limit' => 1, 'orderby' => 'id', 'order' => 'DESC' ) );
			$order  = $orders[0] ?? null;
			$subs   = $order ? array_values( wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) ) ) : array();
			if ( ! str_starts_with( $to, 'redirect:' ) || 1 !== count( $subs ) || $subs[0]->get_id() === $old ) {
				$ok( false, $tag . '結帳建立訂單和新的訂閱', array( $to, wc_get_notices( 'error' ) ) );
				continue;
			}
			$new = $subs[0]->get_id();
			array_push( $made, $order->get_id(), $new );
			$see  = static fn(): string => wc_get_order( $order->get_id() )->get_status() . '／新 ' . wcs_get_subscription( $new )->get_status() . '／舊 ' . wcs_get_subscription( $old )->get_status();
			$path = array( $see() );
			if ( 'bacs' !== $gateway && str_ends_with( $flow, '先保留' ) ) {
				wc_get_order( $order->get_id() )->update_status( 'on-hold' );
				$path[] = $see();
			}
			$now  = wc_get_order( $order->get_id() );
			$link = wcs_order_contains_resubscribe( $now ) && array( $old ) === array_values( wcs_get_subscription_ids_for_order( $now, 'resubscribe' ) );
			$wait = ( new ReflectionMethod( CardRevocation::class, 'awaiting_payment' ) )->invoke( null, wcs_get_subscription( $old ) );
			$ok( $link && $wait === ! $now->is_paid(), $tag . '訂單有重新訂閱的關聯，等付款時認得出來', array( $link, $wait, $now->get_status() ) );
			if ( Credit::GATEWAY_ID === $gateway ) {
				PaymentResponse::apply_backend_result( $now, array( 'Status' => 'SUCCESS', 'TradeStatus' => '1', 'TradeNo' => 'T' . $now->get_id(), 'TradeAmt' => (string) (int) $now->get_total(), 'PaymentType' => '1', 'CreditHash' => 'NEWCARD', 'Card4No' => '4242' ) );
				$cards = array( wcs_get_subscription( $old )->get_meta( OrderMeta::CREDIT_TOKEN_ID ), wcs_get_subscription( $new )->get_meta( OrderMeta::CREDIT_TOKEN_ID ) );
				$ok( array( 'OLDCARD', 'NEWCARD' ) === $cards, $tag . '新卡只寫進新的訂閱', $cards );
			} elseif ( CreditPeriod::GATEWAY_ID === $gateway ) {
				( new ReflectionMethod( PeriodHandler::class, 'bind_mandate' ) )->invoke( null, $now, 'PERIODNEW', 'ORDERNEW', '' );
				$now->payment_complete( 'T' . $now->get_id() );
				$nos = array( wcs_get_subscription( $old )->get_meta( Keys::NEWEBPAY_PERIOD_NO ), wcs_get_subscription( $new )->get_meta( Keys::NEWEBPAY_PERIOD_NO ) );
				$ok( array( 'PERIODOLD', 'PERIODNEW' ) === $nos, $tag . '新的委託單號只寫進新的訂閱', $nos );
			} else {
				$now->payment_complete( 'T' . $now->get_id() );
			}
			$path[] = $see();
			WP_CLI::log( "--  {$tag}金額 {$total}；" . implode( ' → ', $path ) );
			$ok( wc_get_order( $order->get_id() )->is_paid(), $tag . '訂單付清', $path );
		}
	}
}

// 只建訂單、沒有新訂閱的重新訂閱單：付款頁要能導回結帳頁，購物車裡是同樣的訂閱。
$old    = $original( Credit::GATEWAY_ID, 'cancelled' );
$bare   = wcs_create_resubscribe_order( wcs_get_subscription( $old ) );
$made[] = $bare->get_id();
WC()->cart->empty_cart();
$_POST = array();
$_GET  = array( 'pay_for_order' => 'true', 'key' => $bare->get_order_key() );
$GLOBALS['wp']->query_vars['order-pay'] = $bare->get_id();
$to = '';
try {
	$cart_class->maybe_setup_cart();
} catch ( Error $e ) {
	$to = $e->getMessage();
}
unset( $GLOBALS['wp']->query_vars['order-pay'] );
$_GET = array();
$ok( 'redirect:' . wc_get_checkout_url() === $to && 1 === count( wcs_get_order_type_cart_items( 'resubscribe' ) ), '只建訂單的重新訂閱單：付款頁導回結帳頁', array( $to, wc_get_notices( 'error' ) ) );
PaymentResponse::apply_backend_result( wc_get_order( $bare->get_id() ), array( 'Status' => 'SUCCESS', 'TradeStatus' => '1', 'TradeNo' => 'T' . $bare->get_id(), 'TradeAmt' => (string) (int) $bare->get_total(), 'PaymentType' => '1', 'CreditHash' => 'NEWCARD', 'Card4No' => '4242' ) );
$ok( wc_get_order( $bare->get_id() )->is_paid() && 'OLDCARD' === wcs_get_subscription( $old )->get_meta( OrderMeta::CREDIT_TOKEN_ID ), '只建訂單的重新訂閱單：直接收到付款也不出錯，原本的訂閱不變' );

remove_all_filters( 'wp_redirect' );
foreach ( array_reverse( $made ) as $id ) {
	$one = wc_get_order( $id );
	$one && $one->delete( true );
}
$plan->delete( true );
$extra->delete( true );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $user );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
