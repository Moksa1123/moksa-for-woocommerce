<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：速買配 ATM 付款通知，真的打到通知網址。
 *
 * 金流設定、信件由暫時放進 mu-plugins 的檔案處理，不改網站設定，不連金流商，跑完刪除。
 * 容器裡用環境變數 MOKSAFOWO_TEST_HOST 指定網站的內部主機名稱（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\TradeLog;
use Moksafowo\Modules\Smilepay\Api\Helper;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

define( 'MOKSAFOWO_TEST_SMILEPAY', true );
$stub = WPMU_PLUGIN_DIR . '/moksafowo-test-smilepay.php';
file_put_contents(
	$stub,
	<<<'PHP'
<?php
if ( isset( $_SERVER['HTTP_X_MOKSAFOWO_TEST_SMILEPAY'] ) || defined( 'MOKSAFOWO_TEST_SMILEPAY' ) ) {
	add_filter( 'pre_option_moksafowo_smilepay_enabled', static fn() => 'yes' );
	add_filter( 'pre_option_moksafowo_smilepay_sandbox_enabled', static fn() => 'no' );
	add_filter( 'pre_option_moksafowo_smilepay_mid', static fn() => '1234' );
	add_filter(
		'pre_wp_mail',
		static function ( $pre, $atts ) {
			if ( preg_match( '/核對|重複扣款|check the payment|charged twice/', (string) $atts['subject'] ) ) {
				add_option( 'moksafowo_test_smilepay_mail_' . wp_rand(), $atts['subject'], '', false );
			}
			return true;
		},
		10,
		2
	);
}
PHP
);
$count = static function (): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafowo_test_smilepay_mail_' ) . '%' ) );
};
register_shutdown_function(
	static function () use ( $stub ): void {
		global $wpdb;
		if ( file_exists( $stub ) ) {
			unlink( $stub );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafowo_test_smilepay_mail_' ) . '%' ) );
	}
);
require $stub;

$host   = getenv( 'MOKSAFOWO_TEST_HOST' );
$host   = 'http://' . ( $host ? $host : 'wp' );
$notice = static function ( WC_Order $order, string $txn, string $mid = '', string $amount = '100' ) use ( $host ): array {
	return array(
		'url'     => Helper::keyed_roturl( $host . '/?wc-api=moksafowo_smilepay_roturl', $order ),
		'type'    => 'POST',
		'headers' => array(
			'Host'                      => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ),
			'X-Moksafowo-Test-Smilepay' => '1',
		),
		'data'    => array(
			'Classif'      => 'B',
			'Data_id'      => $order->get_id(),
			'Amount'       => $amount,
			'Smseid'       => $txn,
			'Mid_smilepay' => '' === $mid ? Helper::calc_mid_smilepay( '1234', $amount, $txn ) : $mid,
			'Process_date' => '2026/12/23',
			'Process_time' => '10:00:00',
		),
	);
};
$send   = static fn( array ...$requests ): array => WpOrg\Requests\Requests::request_multiple(
	$requests,
	array(
		'timeout'          => 60,
		'follow_redirects' => false,
	)
);
$ids    = array();
$make   = static function () use ( &$ids ): WC_Order {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( 'moksafowo_smilepay_atm' );
	$order->set_total( 100 );
	$order->set_status( 'on-hold' );
	$order->save();
	$order->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' );
	$order->update_meta_data( Keys::SMILEPAY_PAY_SMILEPAY_NO, 'SP' . $order->get_id() );
	$order->save();
	$ids[] = $order->get_id();
	return $order;
};
$fresh  = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$paid   = static fn( WC_Order $order ): bool => $fresh( $order->get_id() )->is_paid() && 'SP' . $order->get_id() === $fresh( $order->get_id() )->get_transaction_id();
$notes  = static fn( WC_Order $order ): int => count( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );

$order = $make();
$txn   = 'SP' . $order->get_id();
$send( $notice( $order, $txn, '9' ) );
$ok( 'on-hold' === $fresh( $order->get_id() )->get_status(), '驗證碼不對：不入帳' );
$send( $notice( $order, $txn ) );
$ok( $paid( $order ), '一般付款：入帳，交易編號正確' );
$n = $notes( $order );
$send( $notice( $order, $txn ) );
$ok( $paid( $order ) && $notes( $order ) === $n && 0 === $count() && '' === $fresh( $order->get_id() )->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ), '同一筆重送：不動，不誤報' );

$bad = 0;
for ( $i = 0; $i < 5; $i++ ) {
	$order = $make();
	$txn   = 'SP' . $order->get_id();
	$send( $notice( $order, $txn ), $notice( $order, $txn ) );
	$bad += $paid( $order ) && '' === $fresh( $order->get_id() )->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) ? 0 : 1;
}
$ok( 0 === $bad && 0 === $count(), '同一筆同時到兩次 5 輪：入帳，不誤報' );

$got = static fn( WC_Order $order ): array => array( $fresh( $order->get_id() )->get_status(), TradeLog::all( $fresh( $order->get_id() ) ) );
foreach ( array( '金額不符' => array( '', '70' ), '追蹤碼不是取號那個' => array( 'X', '100' ) ) as $how => list( $more, $amount ) ) {
	$order = $make();
	$txn   = 'SP' . $order->get_id() . $more;
	$send( $notice( $order, $txn, '', $amount ) );
	$now = $got( $order );
	$ok( 'on-hold' === $now[0] && (float) $amount === (float) ( $now[1][ $txn ]['amount'] ?? 0 ), "{$how}：轉保留，記下實收 {$amount} 元 " . wp_json_encode( $now ) );
}

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
