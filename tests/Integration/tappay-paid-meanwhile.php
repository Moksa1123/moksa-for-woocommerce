<?php
/**
 * 整合測試（wp eval-file）：TapPay 扣款、查單的回應還沒回來，訂單就被另一筆交易付清；以及藍新退款用哪個單號。
 *
 * 1. 信用卡直接扣款、需要 3-D 驗證、扣款失敗、行動支付、跳轉錢包：原本那筆的交易編號、訂單編號不變；真的又扣到款才列入核對。
 * 2. 同一筆的通知比扣款回應先到：不當成重複付款。
 * 3. 查單回來時已由另一筆付清：不覆寫，列入核對。
 * 4. 藍新：退款、查詢用付款成功那筆的單號；從別張訂單複製來的單號不採用。
 *
 * TapPay 的回應由 pre_http_request 模擬，不會連到 TapPay。訂單帶 _moksafowo_test=yes。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Newebpay\Api\Helper as Newebpay;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Tappay\Api\Helper;
use Moksafowo\Modules\Tappay\Api\IpnHandler;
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
add_filter( 'pre_option_moksafowo_tappay_sandbox_enabled', static fn() => 'no' );
add_filter( 'pre_option_moksafowo_tappay_partner_key', static fn() => 'LOCALTEST' );
add_filter( 'pre_option_moksafowo_tappay_merchant_id', static fn() => 'LOCALTEST' );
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
wc_load_cart();

$ids    = array();
$make   = static function ( string $gateway ) use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $gateway );
	$order->set_total( 100 );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$fresh  = static function ( int $id ) {
	wp_cache_flush();
	return wc_get_order( $id );
};
$extra  = static function ( int $id ): string {
	wp_cache_flush();
	return (string) ( get_option( PaymentReview::OPTION, array() )[ $id ]['duplicate'] ?? '' );
};
// 另一個請求把訂單付清。
$settle = static function ( int $id, string $no ) use ( $fresh ): void {
	$order = $fresh( $id );
	$order->update_meta_data( Keys::TAPPAY_REC_TRADE_ID, $no );
	$order->update_meta_data( Keys::TAPPAY_ORDER_NUMBER, 'NO-' . $no );
	$order->payment_complete( $no );
};
// 下一次連 TapPay 時，先讓訂單被 $by 付清，再回 $reply。
$next = null;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$next, $settle ) {
		if ( ! str_contains( $url, 'tappaysdk.com' ) ) {
			return $pre;
		}
		list( $id, $by, $reply ) = $next;
		if ( '' !== $by ) {
			$settle( $id, $by );
		}
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => wp_json_encode( $reply ),
		);
	},
	99999,
	3
);
$pay = static function ( string $class, int $id ): array {
	$_POST = array(
		'woocommerce-pay-nonce'      => wp_create_nonce( 'woocommerce-pay' ),
		'moksafowo_tappay_prime'     => 'PRIME',
		'moksafowo_tappay_last_four' => '4242',
	);
	$out   = ( new $class() )->process_payment( $id );
	PaidOrder::end_turn( wc_get_order( $id ) );
	return $out;
};
$kept = static function ( int $id ) use ( $fresh ): bool {
	$order = $fresh( $id );
	return 'FIRST' === $order->get_transaction_id() && 'FIRST' === $order->get_meta( Keys::TAPPAY_REC_TRADE_ID ) && 'NO-FIRST' === $order->get_meta( Keys::TAPPAY_ORDER_NUMBER ) && $order->is_paid();
};
$paid = array(
	'status'       => 0,
	'msg'          => 'Success',
	'rec_trade_id' => 'SECOND',
);

$credit = \Moksafowo\Modules\Tappay\Gateways\Credit::class;
$device = \Moksafowo\Modules\Tappay\Gateways\GooglePay::class;
$wallet = \Moksafowo\Modules\Tappay\Gateways\LinePay::class;

foreach ( array( '信用卡' => $credit, '行動支付' => $device ) as $name => $class ) {
	$gateway = ( new $class() )->id;

	$id   = $make( $gateway );
	$next = array( $id, 'FIRST', $paid );
	$out  = $pay( $class, $id );
	$ok( 'success' === $out['result'] && $kept( $id ) && 'SECOND' === $extra( $id ), $name . '又扣到一筆：原交易不變，列入核對' );

	$id   = $make( $gateway );
	$next = array( $id, 'FIRST', array( 'payment_url' => 'https://example.test/3ds' ) + $paid );
	$out  = $pay( $class, $id );
	$ok( 'success' === $out['result'] && ! str_contains( $out['redirect'], '3ds' ) && $kept( $id ) && '' === $extra( $id ), $name . '還要 3-D 驗證：不帶顧客去再付一次' );

	$id   = $make( $gateway );
	$next = array( $id, 'FIRST', array( 'status' => 10003, 'msg' => 'Card Error' ) );
	$out  = $pay( $class, $id );
	$ok( 'success' === $out['result'] && $kept( $id ) && '' === $extra( $id ), $name . '這次扣款失敗：訂單仍是已付款' );

	$id   = $make( $gateway );
	$next = array( $id, 'SECOND', $paid );
	$out  = $pay( $class, $id );
	$ok( 'success' === $out['result'] && 'SECOND' === $fresh( $id )->get_transaction_id() && '' === $extra( $id ), $name . '同一筆的通知先到：不算重複' );
	if ( $credit === $class ) {
		$ok( '4242' === $fresh( $id )->get_meta( Keys::TAPPAY_CARD_LAST4 ), $name . '同一筆的通知先到：卡片資料照樣存' );
	}

	$id   = $make( $gateway );
	$next = array( $id, '', $paid );
	$out  = $pay( $class, $id );
	$ok( 'success' === $out['result'] && 'SECOND' === $fresh( $id )->get_transaction_id() && $fresh( $id )->is_paid(), $name . '一般扣款：照常入帳' );
}

$gateway = ( new $wallet() )->id;
$id      = $make( $gateway );
$next    = array( $id, 'FIRST', array( 'payment_url' => 'https://example.test/wallet' ) + $paid );
$out     = $pay( $wallet, $id );
$ok( ! str_contains( $out['redirect'], 'example.test' ) && $kept( $id ), '跳轉錢包：已付清就不去付款頁' );
$id   = $make( $gateway );
$next = array( $id, '', array( 'payment_url' => 'https://example.test/wallet' ) + $paid );
$out  = $pay( $wallet, $id );
$ok( str_contains( $out['redirect'], 'example.test' ), '跳轉錢包：還沒付清照常前往' );

// 補查。
$record = static fn( int $id ): array => array(
	'status'        => 2,
	'trade_records' => array(
		array(
			'rec_trade_id'  => 'SECOND',
			'order_number'  => $id . 'T2',
			'amount'        => 100,
			'record_status' => 0,
		),
	),
);
foreach ( array( 'FIRST', '' ) as $by ) {
	$id = $make( 'moksafowo_tappay_credit' );
	Helper::remember_order_number( $fresh( $id ), $id . 'T2' );
	$next = array( $id, $by, $record( $id ) );
	IpnHandler::check_pending( $id, 3 );
	if ( '' !== $by ) {
		$ok( $kept( $id ) && 'SECOND' === $extra( $id ), '補查回來時已付清：不覆寫，列入核對' );
	} else {
		$ok( 'SECOND' === $fresh( $id )->get_transaction_id() && $fresh( $id )->is_paid(), '補查查到付款：照常入帳' );
	}
}
wp_cache_flush();
$held = array_filter( $ids, static fn( $id ) => false !== get_option( 'moksafowo_notice_' . $id . '.lock' ) );
$ok( array() === $held, '處理完就釋放鎖' );

// 藍新。
$id    = $make( 'moksafowo_newebpay_credit' );
$order = $fresh( $id );
$first = Newebpay::generate_merchant_order_no( $id );
Newebpay::remember_mtn( $order, $first );
$ok( Newebpay::paid_mtn( $order ) === $first, '藍新還沒付款：用目前單號' );
$order->update_meta_data( Keys::NEWEBPAY_PAID_MTN, $first );
Newebpay::remember_mtn( $order, Newebpay::generate_merchant_order_no( $id ) );
$ok( Newebpay::paid_mtn( $order ) === $first, '藍新重開過付款頁：仍用付款成功那筆' );
$order->update_meta_data( Keys::NEWEBPAY_PAID_MTN, '99999999Rabcd' );
$ok( Newebpay::paid_mtn( $order ) === $order->get_meta( Keys::NEWEBPAY_MERCHANT_ORDER_NO ), '藍新複製自別張訂單的單號：不採用' );
$order->update_meta_data( Keys::NEWEBPAY_PAID_MTN, $first );
$order->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, 'CREDIT' );
$order->save();
$asked = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$asked ) {
		if ( str_contains( $url, 'newebpay.com' ) ) {
			$asked[] = is_array( $args['body'] ) ? ( $args['body']['MerchantOrderNo'] ?? '' ) : (string) $args['body'];
			return new WP_Error( 'test', 'stop' );
		}
		return $pre;
	},
	99999,
	3
);
( new \Moksafowo\Modules\Newebpay\Gateways\Credit() )->process_refund( $id, 100 );
$ok( $asked && str_contains( implode( '|', $asked ), $first ), '藍新退款：送出的是付款成功那筆' );

delete_option( $review );
WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
