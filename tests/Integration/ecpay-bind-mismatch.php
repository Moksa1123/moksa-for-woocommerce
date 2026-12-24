<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：綠界站內付、綁卡、續扣，實收金額和訂單不同。
 *
 * 1. 轉保留並記下實收金額；同一筆重送，訂單和備註都不變。
 * 2. 店家核對後改成處理中，重送不動；核對前又用別家付清，提醒一次。
 * 3. 金額相符照常付清一次。測試模式只轉保留，不記成收過；續扣用已綁的卡，測試模式也照記。
 *
 * 不連綠界，信只攔下來計數。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Ecpay\Api\BindHandler;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\Gateways\TradeLog;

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

$sandbox = 'no';
add_filter(
	'pre_option_moksafowo_ecpay_sandbox_enabled',
	static function () use ( &$sandbox ) {
		return $sandbox;
	},
	PHP_INT_MAX
);
add_filter( 'pre_http_request', static fn() => new WP_Error( 'test', 'no network' ), PHP_INT_MAX );
$alerts = array();
add_filter(
	'pre_wp_mail',
	static function ( $pre, $mail ) use ( &$alerts ) {
		if ( preg_match( '/重複扣款|又收到|核對|charged twice|check the payment/ui', (string) $mail['subject'] ) ) {
			$alerts[] = $mail['subject'];
		}
		return true;
	},
	PHP_INT_MAX,
	2
);

$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$ids   = array();
$make  = static function () use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( 'moksafowo_ecpay_credit' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_total( '100' );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$pay   = static fn( int $id, int $amount, bool $renewal = false ) => BindHandler::apply_result( $fresh( $id ), array( 'RtnCode' => 1, 'OrderInfo' => array( 'TradeStatus' => '1', 'TradeNo' => 'EC' . $id, 'TradeAmt' => $amount ) ), false, $renewal );
$notes = static fn( int $id ): array => array_map( static fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $id ) ) );
$wrong = static fn( int $id ): int => count( preg_grep( '/與訂單金額 .* 不符|does not match the order total/u', $notes( $id ) ) );
$log   = static fn( int $id ): array => array( array_map( static fn( $r ) => $r['amount'] ?? null, TradeLog::all( $fresh( $id ) ) ), TradeLog::booked( $fresh( $id ) ) );
$state = static fn( int $id ): array => array( $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id(), $log( $id ), $notes( $id ) );

foreach ( array( '站內付、綁卡' => false, '續扣' => true ) as $name => $renewal ) {
	$id = $make();
	$pay( $id, 70, $renewal );
	$ok( $fresh( $id )->has_status( 'on-hold' ) && 1 === $wrong( $id ), "{$name}：金額不符，保留、備註一則", $state( $id ) );
	$ok( array( array( "EC{$id}" => 70.0 ), array( "EC{$id}" ) ) == $log( $id ), "{$name}：金額不符，記下實收 70 元", $log( $id ) );
	$was = $state( $id );
	$pay( $id, 70, $renewal );
	$ok( $was === $state( $id ), "{$name}：金額不符，重送什麼都不變", $state( $id ) );
	$fresh( $id )->update_status( 'processing' );
	$was = $state( $id );
	$pay( $id, 70, $renewal );
	$ok( $was === $state( $id ), "{$name}：店家核對後重送，什麼都不變", $state( $id ) );

	$id = $make();
	$pay( $id, 70, $renewal );
	$alerts = array();
	$order  = $fresh( $id );
	$order->set_payment_method( 'other_gateway' );
	$order->set_payment_method_title( '別家' );
	$order->save();
	$fresh( $id )->payment_complete( 'OTHER' . $id );
	$ok( 1 === count( $alerts ), "{$name}：核對前又用別家付清，提醒一次", array( $alerts, $state( $id ) ) );

	$id = $make();
	$pay( $id, 100, $renewal );
	$pay( $id, 100, $renewal );
	$ok( $fresh( $id )->is_paid() && array( array( "EC{$id}" => 100.0 ), array( "EC{$id}" ) ) == $log( $id ) && 0 === $wrong( $id ), "{$name}：金額相符，付清一次", $state( $id ) );
}

$sandbox = 'yes';
$id      = $make();
$pay( $id, 70 );
$ok( $fresh( $id )->has_status( 'on-hold' ) && array() === $log( $id )[0], '測試模式：只轉保留，不記成收過', $state( $id ) );
$id = $make();
$pay( $id, 70, true );
$ok( $fresh( $id )->has_status( 'on-hold' ) && array( "EC{$id}" ) === array_keys( $log( $id )[0] ), '測試模式的續扣：照常記下', $state( $id ) );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
