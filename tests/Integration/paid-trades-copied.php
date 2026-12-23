<?php
/**
 * 整合測試（測試站 wp eval-file）：收款清單被複製到續扣單、複製出來的新單時，新單照常入帳。
 *
 * 訂單帶 _moksafowo_test=yes，信不寄出，只存在測試站。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\PaidOrder;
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
$mails = 0;
add_filter(
	'pre_wp_mail',
	static function ( $pre, $atts ) use ( &$mails ) {
		$mails += preg_match( '/核對|重複扣款|check the payment|charged twice/', (string) $atts['subject'] );
		return true;
	},
	10,
	2
);
foreach ( array( 'newebpay', 'ecpay', 'tappay', 'shopline_payments' ) as $module ) {
	add_filter( 'pre_option_moksafowo_' . $module . '_sandbox_enabled', static fn() => 'no' );
}

$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$ids   = array();
$make  = static function ( string $gateway, array $copy = array() ) use ( &$ids ): int {
	$order = wc_create_order();
	foreach ( $copy as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $gateway );
	$order->set_total( 100 );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};

foreach ( array( 'moksafowo_newebpay_credit_period', 'moksafowo_ecpay_credit', 'moksafowo_tappay_credit', 'moksafowo_shopline_payments' ) as $gateway ) {
	$from = $make( $gateway );
	PaidOrder::complete( $fresh( $from ), 'P1' );
	$list = $fresh( $from )->get_meta( Keys::PAID_TRADES );
	$ok( $fresh( $from )->is_paid() && array( 'P1' ) === ( $list['trades'] ?? array() ), "{$gateway} 首期入帳，記進清單" );

	$last = $list;
	foreach ( array( 'P2', 'P3' ) as $txn ) {
		$id = $make( $gateway, array( Keys::PAID_TRADES => $last ) );
		PaidOrder::complete( $fresh( $id ), $txn );
		PaidOrder::complete( $fresh( $id ), $txn );
		$last = $fresh( $id )->get_meta( Keys::PAID_TRADES );
		$ok( $fresh( $id )->is_paid() && $fresh( $id )->get_transaction_id() === $txn && array( $txn ) === $last['trades'] && $id === $last['order'], "{$gateway} 續扣 {$txn}：複製來的清單不影響，正常入帳" );
	}

	// 複製出來的新單連交易編號都一樣時，也不能當成這張單收過。
	$id = $make( $gateway, array( Keys::PAID_TRADES => $list ) );
	$ok( ! PaidOrder::is_closed( $fresh( $id ), 'P1' ), "{$gateway} 複製的新單：原單的交易不算這張收過" );
}
$ok( 0 === $mails, '沒有誤寄提醒' );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( $fail . ' 項失敗' );
}
WP_CLI::success( '全部通過' );
