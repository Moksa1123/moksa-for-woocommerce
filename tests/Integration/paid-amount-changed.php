<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：送出付款之後訂單金額改過，較晚才確認收到的錢不能當成付清。
 *
 * 1. LINE Pay 較早那筆查到已完成：和當時送出的金額比。
 * 2. LINE Pay 續扣結果不明、之後查到已扣款：和當時送出的金額比（要啟用 WooCommerce Subscriptions）。
 * 3. 入帳時等不到鎖、改由背景補記：和通知當下核對過的金額比；升級前排的重試沒有金額，照舊補記。
 *
 * 金額沒改的都要照常付清。對外連線全部攔下，付款設定只在這個行程裡生效。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Linepay\Api\PaymentRequest;
use Moksafowo\Modules\Linepay\Constants;
use Moksafowo\Modules\Linepay\Gateways\Credit;
use Moksafowo\Modules\Linepay\LinePay;
use Moksafowo\Modules\Linepay\SubscriptionRenewal;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\TradeLog;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

foreach ( array(
	'moksafowo_linepay_enabled'             => 'yes',
	'moksafowo_linepay_sandboxmode_enabled' => 'no',
	'moksafowo_linepay_channel_id'          => 'LOCALTEST',
	'moksafowo_linepay_channel_secret'      => 'LOCALTEST',
	'moksafowo_payuni_payment_testmode_enabled' => 'no',
) as $name => $value ) {
	add_filter( 'pre_option_' . $name, static fn() => $value, PHP_INT_MAX );
}
add_filter( 'pre_wp_mail', '__return_true' );
// 測試站沒開 LINE Pay 時，這裡補上付款方式。
add_filter( 'woocommerce_payment_gateways', static fn( $list ) => array_merge( $list, array( Credit::class ) ), PHP_INT_MAX );
null === LinePay::$currency_scales && LinePay::init();
WC()->payment_gateways()->init();

// LINE Pay：扣款斷線；依單號查明細時回已扣款。
$sent_amount = '';
$found_txn   = '';
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent_amount, &$found_txn ) {
		if ( ! str_contains( (string) $url, 'pay.line.me' ) || str_contains( (string) $url, 'preapproved' ) ) {
			$body        = json_decode( (string) ( $args['body'] ?? '' ), true );
			$sent_amount = (string) ( $body['amount'] ?? '' );
			return new WP_Error( 'test', 'no network' );
		}
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$ref = (string) ( $query['orderId'] ?? ( is_array( $query['orderId'] ?? null ) ? reset( $query['orderId'] ) : '' ) );
		return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => wp_json_encode( array( 'returnCode' => '0000', 'returnMessage' => 'ok', 'info' => array( array( 'transactionId' => $found_txn, 'transactionType' => 'PAYMENT', 'orderId' => $ref ) ) ) ) );
	},
	PHP_INT_MAX,
	3
);

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$ids  = array();
$make = static function ( string $method, array $meta = array(), string $status = 'pending' ) use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $method );
	$order->set_billing_email( 'test@example.com' );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->set_total( '100' );
	$order->set_status( $status );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$raise = static function ( int $id ) use ( $fresh ): void {
	$order = $fresh( $id );
	$order->set_total( '150' );
	$order->save();
};
$amounts = static fn( int $id ): array => array_map( static fn( $row ) => $row['amount'] ?? null, TradeLog::all( $fresh( $id ) ) );
$checks  = static fn( int $id ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => (bool) preg_match( '/請核對訂單 #|Check the payment amount of order #/u', $n->content ) ) );
$held    = static fn( int $id, string $txn ): bool => $fresh( $id )->has_status( 'on-hold' ) && $txn === $fresh( $id )->get_transaction_id() && array( $txn => 100.0 ) == $amounts( $id ) && 1 === $checks( $id );
$paid    = static fn( int $id, string $txn ): bool => $fresh( $id )->is_paid() && $txn === $fresh( $id )->get_transaction_id() && 0 === $checks( $id );
$show    = static fn( int $id ): array => array( $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id(), $amounts( $id ), $checks( $id ) );

// 1. LINE Pay 較早那筆。
$record = new ReflectionMethod( PaymentRequest::class, 'record_completed' );
foreach ( array( false, true ) as $changed ) {
	$txn = (string) random_int( 202600000000000000, 202699999999999999 );
	$id  = $make( Constants::ID, array( Keys::LINEPAY_RESERVED_TXN_ID => $txn, Keys::LINEPAY_RESERVED_AMOUNT => '100', Keys::LINEPAY_SENT_TXNS => array( $txn => '100' ) ) );
	$changed && $raise( $id );
	$record->invoke( new PaymentRequest( new Credit() ), $fresh( $id ), $txn, '100' );
	$ok( $changed ? $held( $id, $txn ) : $paid( $id, $txn ), $changed ? 'LINE Pay 較早那筆 100 元查到已完成，訂單已改成 150 元：保留、記實收 100 元' : 'LINE Pay 較早那筆查到已完成，金額沒改：付清', $show( $id ) );
	if ( $changed ) {
		$was = $show( $id );
		$record->invoke( new PaymentRequest( new Credit() ), $fresh( $id ), $txn, '100' );
		$ok( $was === $show( $id ), 'LINE Pay 較早那筆再查一次：什麼都不變', $show( $id ) );
	}
}

// 2. LINE Pay 續扣。
if ( function_exists( 'wcs_get_subscription' ) ) {
	foreach ( array( false, true ) as $changed ) {
		$found_txn = (string) random_int( 202600000000000000, 202699999999999999 );
		$id        = $make( Constants::ID, array( Keys::LINEPAY_REGKEY => 'RKTEST' ) );
		SubscriptionRenewal::charge( 100, $fresh( $id ) );
		$ok( '100' === $sent_amount && $fresh( $id )->has_status( 'on-hold' ), 'LINE Pay 續扣送出 100 元、斷線：保留等查詢', array( $sent_amount, $fresh( $id )->get_status() ) );
		as_unschedule_all_actions( SubscriptionRenewal::CHECK_HOOK, array( $id, 1 ), 'moksa-for-woocommerce' );
		$changed && $raise( $id );
		SubscriptionRenewal::check( $id );
		$ok( $changed ? $held( $id, $found_txn ) : $paid( $id, $found_txn ), $changed ? 'LINE Pay 續扣查到已扣 100 元，訂單已改成 150 元：保留、記實收 100 元' : 'LINE Pay 續扣查到已扣款，金額沒改：付清', $show( $id ) );
		$ok( '100' === (string) $fresh( $id )->get_meta( Keys::LINEPAY_BALANCED_AMOUNT ), 'LINE Pay 續扣記下實際扣的 100 元，退款用得到', $fresh( $id )->get_meta( Keys::LINEPAY_BALANCED_AMOUNT ) );
	}
} else {
	WP_CLI::log( '沒有啟用 WooCommerce Subscriptions，略過 LINE Pay 續扣' );
}

// 3. 背景補記。
foreach ( array( '金額沒改' => false, '金額改過' => true ) as $how => $changed ) {
	$id  = $make( 'moksafowo_payuni_credit' );
	$txn = 'PU' . $id;
	Lock::acquire( 'moksafowo_paid_' . $id, 120 );
	PaidOrder::complete( $fresh( $id ), $txn );
	Lock::release( 'moksafowo_paid_' . $id );
	$wait = array_values( array_filter( as_get_scheduled_actions( array( 'hook' => PaidOrder::RETRY_HOOK, 'status' => 'pending', 'per_page' => 50, 'orderby' => 'action_id', 'order' => 'DESC' ) ), static fn( $a ) => (int) $a->get_args()[0] === $id ) );
	$changed && $raise( $id );
	do_action_ref_array( PaidOrder::RETRY_HOOK, $wait[0]->get_args() );
	$ok( $changed ? $held( $id, $txn ) : $paid( $id, $txn ), "背景補記，{$how}：" . ( $changed ? '保留、記實收 100 元' : '付清' ), $show( $id ) );
	if ( $changed ) {
		$was = $show( $id );
		do_action_ref_array( PaidOrder::RETRY_HOOK, $wait[0]->get_args() );
		$ok( $was === $show( $id ), '背景補記，金額改過，再跑一次：什麼都不變', $show( $id ) );
	}
	as_unschedule_all_actions( PaidOrder::RETRY_HOOK, $wait[0]->get_args() );
}
$id = $make( 'moksafowo_payuni_credit' );
do_action( PaidOrder::RETRY_HOOK, $id, 'PU' . $id, 'moksafowo_payuni_credit', 1 );
$ok( $paid( $id, 'PU' . $id ), '升級前排的重試沒有金額：照舊補記', $show( $id ) );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
