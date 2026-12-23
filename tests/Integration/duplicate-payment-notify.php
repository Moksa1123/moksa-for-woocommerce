<?php
/**
 * 整合測試（只在本機測試站 wp eval-file <檔> <ecpay|newebpay|tappay|shopline>）：同一張訂單的第二筆付款，真的打到付款通知網址。
 *
 * 金流設定、TapPay 查單的回應、信件都由暫時放進 mu-plugins 的檔案處理，不改網站設定，不連金流商，跑完刪除。
 * 四家各跑一次，可以同時跑（各用自己的模擬檔和狀態）。
 * 容器裡用環境變數 MOKSAFOWO_TEST_HOST 指定網站的內部主機名稱（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Ecpay\Api\Helper as Ecpay;
use Moksafowo\Modules\Newebpay\Api\Helper as Newebpay;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Tappay\Api\Helper as Tappay;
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

$part = sanitize_key( $args[0] ?? '' );
if ( ! in_array( $part, array( 'ecpay', 'newebpay', 'tappay', 'shopline' ), true ) ) {
	WP_CLI::error( '請指定 ecpay、newebpay、tappay 或 shopline' );
}
define( 'MOKSAFOWO_TEST_PART', $part );
$stub = WPMU_PLUGIN_DIR . '/moksafowo-test-notify-' . $part . '.php';
file_put_contents(
	$stub,
	str_replace(
		'@part@',
		$part,
		<<<'PHP'
<?php
if ( '@part@' === ( $_SERVER['HTTP_X_MOKSAFOWO_TEST'] ?? ( defined( 'MOKSAFOWO_TEST_PART' ) ? MOKSAFOWO_TEST_PART : '' ) ) ) {
function moksafowo_test_get( $name, $default = '' ) {
	global $wpdb;
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'moksafowo_test_@part@_' . $name ) );
	return null === $value ? $default : $value;
}
function moksafowo_test_set( $name, $value ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", 'moksafowo_test_@part@_' . $name, $value ) );
}
foreach ( array( 'ecpay', 'newebpay', 'tappay', 'shopline_payments' ) as $module ) {
	$prefix = 'pre_option_moksafowo_' . $module . '_';
	add_filter( $prefix . 'enabled', static fn() => 'yes' );
	add_filter( $prefix . 'sandbox_enabled', static fn() => moksafowo_test_get( 'sandbox', 'no' ) );
	foreach ( array( '', 'sandbox_' ) as $mode ) {
		add_filter( $prefix . $mode . 'merchant_id', static fn() => 'LOCALTEST' );
		add_filter( $prefix . $mode . 'hash_key', static fn() => 'newebpay' === $module ? str_repeat( 'k', 32 ) : str_repeat( 'k', 16 ) );
		add_filter( $prefix . $mode . 'hash_iv', static fn() => str_repeat( 'i', 16 ) );
		add_filter( $prefix . $mode . 'partner_key', static fn() => 'LOCALTEST' );
		add_filter( $prefix . $mode . 'sign_key', static fn() => 'LOCALTEST' );
		add_filter( $prefix . $mode . 'api_key', static fn() => 'LOCALTEST' );
	}
}
add_filter( 'moksafowo_newebpay_accept_notification', static fn( $accept ) => 'yes' === moksafowo_test_get( 'reject' ) ? false : $accept );
add_filter(
	'pre_wp_mail',
	static function ( $pre, $atts ) {
		if ( preg_match( '/#(\d+)/', (string) $atts['subject'], $m ) && preg_match( '/核對|重複扣款|check the payment|charged twice/', (string) $atts['subject'] ) ) {
			moksafowo_test_set( 'mail_' . $m[1] . '_' . wp_rand(), $atts['subject'] );
		}
		return true;
	},
	10,
	2
);
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! str_contains( $url, 'tappaysdk.com' ) ) {
			return $pre;
		}
		$filter = json_decode( (string) $args['body'], true )['filters'] ?? array();
		$found  = moksafowo_test_get( 'tp_' . ( $filter['rec_trade_id'] ?? $filter['order_number'] ?? '' ) );
		$record = '' === $found ? array() : array( json_decode( $found, true ) );
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => (string) wp_json_encode( array( 'status' => $record ? 0 : 2, 'msg' => 'test', 'trade_records' => $record ) ),
		);
	},
	99999,
	3
);
}
PHP
	)
);
$clean = static function () use ( $stub, $part ): void {
	global $wpdb;
	if ( file_exists( $stub ) ) {
		unlink( $stub );
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafowo_test_' . $part . '_' ) . '%' ) );
};
register_shutdown_function( $clean );
require $stub;

$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$host = 'http://' . ( $host ? $host : 'wp' );
$head = array(
	'Host'             => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ),
	'X-Moksafowo-Test' => $part,
);
$post = static fn( string $api, $data, array $more = array() ): array => array(
	'url'     => $host . '/?wc-api=' . $api,
	'type'    => 'POST',
	'headers' => $more + $head,
	'data'    => $data,
);
$send = static function ( array ...$requests ): array {
	$responses = WpOrg\Requests\Requests::request_multiple(
		$requests,
		array(
			'timeout'          => 60,
			'follow_redirects' => false,
		)
	);
	ksort( $responses );
	return array_values( $responses );
};

$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};

/*
 * 每一家：gateway 付款方式、name 備註裡的名稱、key 記交易編號的欄位、refs 送出兩次付款各自的編號、
 * notify 產生一則通知（$state：paid 付款成功、failed 失敗、code 只取號；$forged：簽章或來源不對）。
 */
$drivers = array(
	'ecpay'    => array(
		'gateway' => 'moksafowo_ecpay_credit',
		'name'    => 'ECPay ',
		'key'     => Keys::ECPAY_TRADE_NO,
		'refs'    => static function ( WC_Order $order ): array {
			$refs = array( Ecpay::generate_merchant_trade_no( $order->get_id() ), Ecpay::generate_merchant_trade_no( $order->get_id() ) );
			$order->update_meta_data( Keys::ECPAY_MTN_HISTORY, $refs );
			$order->update_meta_data( Keys::ECPAY_MERCHANT_TRADE_NO, $refs[1] );
			return $refs;
		},
		'notify'  => static function ( string $ref, string $txn, string $state, bool $forged ) use ( $post ): array {
			$data                  = array(
				'MerchantID'      => 'LOCALTEST',
				'MerchantTradeNo' => $ref,
				'RtnCode'         => array( 'paid' => '1', 'failed' => '10100058', 'code' => '2' )[ $state ],
				'RtnMsg'          => 'test',
				'TradeNo'         => $txn,
				'TradeAmt'        => '100',
				'PaymentType'     => 'code' === $state ? 'ATM_TAISHIN' : 'Credit_CreditCard',
				'SimulatePaid'    => '0',
			);
			$data['CheckMacValue'] = $forged ? str_repeat( 'A', 64 ) : Ecpay::generate_check_mac_value( $data );
			return $post( 'moksafowo_ecpay_payment', $data );
		},
	),
	'newebpay' => array(
		'gateway' => 'moksafowo_newebpay_credit',
		'name'    => 'NewebPay ',
		'key'     => Keys::NEWEBPAY_TRADE_NO,
		'refs'    => static function ( WC_Order $order ): array {
			$refs = array( Newebpay::generate_merchant_order_no( $order->get_id() ), Newebpay::generate_merchant_order_no( $order->get_id() ) );
			$order->update_meta_data( Keys::NEWEBPAY_MTN_HISTORY, $refs );
			$order->update_meta_data( Keys::NEWEBPAY_MERCHANT_ORDER_NO, $refs[1] );
			return $refs;
		},
		'notify'  => static function ( string $ref, string $txn, string $state, bool $forged ) use ( $post ): array {
			$result = array(
				'MerchantID'      => 'LOCALTEST',
				'MerchantOrderNo' => $ref,
				'TradeNo'         => $txn,
				'Amt'             => '100',
				'PaymentType'     => 'code' === $state ? 'VACC' : 'CREDIT',
			);
			if ( 'paid' === $state ) {
				// 每筆有自己的付款時間，同一筆重送時相同。
				$result['PayTime'] = gmdate( 'Y-m-d H:i:s', 1798000000 + crc32( $txn ) % 86400 );
			}
			$info = Newebpay::encrypt_trade_info(
				array(
					'Status'  => 'failed' === $state ? 'MPG03009' : 'SUCCESS',
					'Message' => 'test',
					'Result'  => $result,
				)
			);
			return $post(
				'moksafowo_newebpay_payment',
				array(
					'TradeInfo' => $info,
					'TradeSha'  => $forged ? str_repeat( 'A', 64 ) : Newebpay::generate_trade_sha( $info ),
				)
			);
		},
	),
	'tappay'   => array(
		'gateway' => 'moksafowo_tappay_credit',
		'name'    => 'TapPay ',
		'key'     => Keys::TAPPAY_REC_TRADE_ID,
		'refs'    => static function ( WC_Order $order ): array {
			$refs = array( $order->get_id() . 'T1', $order->get_id() . 'T2' );
			Tappay::remember_order_number( $order, $refs[0] );
			Tappay::remember_order_number( $order, $refs[1] );
			return $refs;
		},
		'notify'  => static function ( string $ref, string $txn, string $state, bool $forged ) use ( $post ): array {
			if ( ! $forged ) {
				$record = (string) wp_json_encode(
					array(
						'rec_trade_id'  => $txn,
						'order_number'  => $ref,
						'amount'        => 'no-amount' === $state ? null : 100,
						'record_status' => array( 'paid' => 1, 'no-amount' => 1, 'failed' => -1, 'code' => 4, 'refund' => 3 )[ $state ],
					)
				);
				moksafowo_test_set( 'tp_' . $txn, $record );
				moksafowo_test_set( 'tp_' . $ref, $record );
			}
			return $post(
				'moksafowo_tappay_notify',
				(string) wp_json_encode(
					array(
						'rec_trade_id' => $txn,
						'order_number' => $ref,
						'status'       => 'paid' === $state ? 0 : 1,
						'amount'       => 100,
					)
				),
				array( 'Content-Type' => 'application/json' )
			);
		},
	),
	'shopline' => array(
		'gateway' => 'moksafowo_shopline_payments',
		'name'    => 'Shopline Payments ',
		'key'     => Keys::SLP_TRADE_ORDER_ID,
		'refs'    => static function ( WC_Order $order ): array {
			$refs = array( $order->get_id() . '-1', $order->get_id() . '-2' );
			$order->update_meta_data( Keys::SLP_REFERENCE_ID, $refs[1] );
			$order->update_meta_data( '_moksafowo_slp_sent_refs', $refs );
			return $refs;
		},
		'notify'  => static function ( string $ref, string $txn, string $state, bool $forged ) use ( $post ): array {
			$body = (string) wp_json_encode(
				array(
					'id'   => 'ev' . wp_rand(),
					'type' => array( 'paid' => 'trade.succeeded', 'failed' => 'trade.failed', 'code' => 'trade.processing', 'refund' => 'trade.refund.succeeded' )[ $state ],
					'data' => array(
						'referenceOrderId' => $ref,
						'tradeOrderId'     => $txn,
						'status'           => 'paid' === $state ? 'SUCCEEDED' : 'FAILED',
						'payment'          => array(
							'paymentMethod' => 'CreditCard',
							'paidAmount'    => array( 'value' => 10000 ),
						),
					) + ( 'refund' === $state ? array( 'refundOrderId' => 'R' . $txn ) : array() ),
				)
			);
			$time = (string) (int) round( microtime( true ) * 1000 );
			return $post(
				'moksafowo_shopline_payments',
				$body,
				array(
					'Content-Type' => 'application/json',
					'timestamp'    => $time,
					'sign'         => $forged ? str_repeat( 'a', 64 ) : hash_hmac( 'sha256', $time . '.' . $body, 'LOCALTEST' ),
				)
			);
		},
	),
);
$it   = $drivers[ $part ];
$call = static fn( string $ref, string $txn, string $state = 'paid', bool $forged = false ): array => $it['notify']( $ref, $txn, $state, $forged );

$ids   = array();
$make  = static function () use ( &$ids, $it, $fresh ): array {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $it['gateway'] );
	$order->set_total( 100 );
	$order->save();
	$refs = $it['refs']( $order );
	$order->save();
	$ids[] = $order->get_id();
	return array( $order->get_id(), $refs[0], $refs[1] );
};
$notes = static fn( int $id ): array => wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
$noted = static fn( int $id, string $txn ): int => count( array_filter( $notes( $id ), static fn( $n ) => str_contains( $n, $txn ) ) );
$mails = static function ( int $id ) use ( $part ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafowo_test_' . $part . '_mail_' . $id . '_' ) . '%' ) );
};
$paid  = static fn( int $id, string $txn ): bool => $fresh( $id )->is_paid() && $fresh( $id )->get_transaction_id() === $txn;
$kept  = static fn( int $id, string $txn ): bool => $paid( $id, $txn ) && $fresh( $id )->get_meta( $it['key'] ) === $txn;
$move  = static function ( int $id, string $gateway, string $title ) use ( $fresh ): WC_Order {
	$order = $fresh( $id );
	$order->set_payment_method( $gateway );
	$order->set_payment_method_title( $title );
	$order->save();
	return $order;
};
$codes = static fn( array $responses ): array => array_map( static fn( $r ) => $r->status_code, $responses );

WP_CLI::log( '— ' . $part );

[ $id, $one, $two ] = $make();
$t1                 = 'TA' . $id;
$t2                 = 'TB' . $id;
$send( $call( $one, $t1 ), $call( $one, $t1 ) );
$ok( $kept( $id, $t1 ) && 0 === $mails( $id ), '同一筆的通知同時到兩次：入帳一次，不誤報' );
$n = count( $notes( $id ) );
$send( $call( $one, $t1 ) );
$ok( $kept( $id, $t1 ) && 0 === $mails( $id ) && count( $notes( $id ) ) === $n, '同一筆重送：不動' );
$send( $call( $two, $t2, 'failed' ), $call( $two, $t2, 'code' ) );
$ok( $kept( $id, $t1 ) && 0 === $mails( $id ), '第二筆失敗、取號：交易編號不變，不寄信' );
$before = $noted( $id, $t2 );
$r      = $send( $call( $two, $t2 ) );
$ok( array( 200 ) === $codes( $r ) && $kept( $id, $t1 ) && $before + 1 === $noted( $id, $t2 ) && 1 === $mails( $id ), '先後兩筆：備註加信，原交易編號不變' );
$send( $call( $two, $t2 ), $call( $two, $t2 ) );
$ok( $kept( $id, $t1 ) && $before + 1 === $noted( $id, $t2 ) && 1 === $mails( $id ), '第二筆重送：只提醒一次' );
$ok( (bool) array_filter( $notes( $id ), static fn( $n ) => str_starts_with( $n, $it['name'] ) && str_contains( $n, $t2 ) && str_contains( $n, $t1 ) ), '備註寫明哪一家、哪兩筆' );

if ( 'shopline' === $part ) {
	$send( $call( $two, $t2, 'refund' ) );
	$ok( $kept( $id, $t1 ) && $noted( $id, 'R' . $t2 ) > 0, '多付那筆退款的通知：不蓋掉原交易編號' );
}
if ( 'tappay' === $part ) {
	$back = static fn( int $id, string $ref, string $txn ): array => array(
		'url'     => $host . '/?' . http_build_query(
			array(
				'wc-api'       => 'moksafowo_tappay_result',
				'order_number' => $ref,
				'rec_trade_id' => $txn,
				'k'            => Tappay::result_token( $fresh( $id ) ),
			)
		),
		'type'    => 'GET',
		'headers' => $head,
		'data'    => array(),
	);
	[ $id, $one, $two ] = $make();
	$notice             = $call( $two, 'TA' . $id );
	$send( $notice, $back( $id, $two, 'TA' . $id ) );
	$ok( $kept( $id, 'TA' . $id ) && 0 === $mails( $id ), '通知和顧客導回同時到：入帳一次，不誤報' );
}

$bad = array();
for ( $i = 0; $i < 5; $i++ ) {
	[ $id, $one, $two ] = $make();
	$send( $call( $one, 'TA' . $id ), $call( $two, 'TB' . $id ) );
	$won  = (string) $fresh( $id )->get_transaction_id();
	$lost = 'TA' . $id === $won ? 'TB' . $id : 'TA' . $id;
	if ( ! $kept( $id, $won ) || 1 !== $noted( $id, $lost ) || 1 !== $mails( $id ) ) {
		$bad[] = wp_json_encode( array( $won, $fresh( $id )->get_meta( $it['key'] ), $noted( $id, $lost ), $mails( $id ) ) );
	}
}
$ok( ! $bad, '同時兩筆 5 輪：只記一筆，另一筆備註加信 ' . implode( ' ', $bad ) );

// 退款後改回待付款，顧客重付；第一筆的通知在重付前、重付後又來。
$state = static fn( int $id ): string => implode( ' ', array( $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id(), $fresh( $id )->get_meta( $it['key'] ), $mails( $id ) ) );
$undo  = static function ( int $id ) use ( $fresh ): void {
	$fresh( $id );
	wc_create_refund(
		array(
			'order_id' => $id,
			'amount'   => 100,
		)
	);
	$fresh( $id )->update_status( 'pending' );
};
[ $id, $one, $two ] = $make();
$t1                 = 'TA' . $id;
$t2                 = 'TB' . $id;
$send( $call( $one, $t1 ) );
$undo( $id );
$n = count( $notes( $id ) );
$send( $call( $one, $t1 ) );
$ok( "pending {$t1} {$t1} 0" === $state( $id ) && count( $notes( $id ) ) === $n, '退款後改回待付款，第一筆重送：不再入帳 ' . $state( $id ) );

[ $id, $one, $two ] = $make();
$t1                 = 'TA' . $id;
$t2                 = 'TB' . $id;
$send( $call( $one, $t1 ) );
$undo( $id );
if ( 'tappay' === $part ) {
	// TapPay 重付會換新的訂單編號，並清掉前一筆的交易編號。
	$two = $id . 'T3';
	Tappay::remember_order_number( $fresh( $id ), $two );
}
$send( $call( $one, $t1, 'failed' ) );
$ok( str_starts_with( $state( $id ), "pending {$t1} " ), '重付前，退掉的那筆又來失敗通知：訂單不動 ' . $state( $id ) );
$send( $call( $two, $t2 ) );
$ok( "completed {$t2} {$t2} 0" === $state( $id ), '退款後改回待付款，重付：正常入帳，不提醒 ' . $state( $id ) );
$n = count( $notes( $id ) );
$send( $call( $one, $t1 ) );
$send( $call( $two, $t2 ) );
$ok( "completed {$t2} {$t2} 0" === $state( $id ) && count( $notes( $id ) ) === $n, '重付後兩筆的通知都重送：不動，不提醒 ' . $state( $id ) );
$send( $call( $two, 'TC' . $id ) );
$ok( "completed {$t2} {$t2} 1" === $state( $id ), '重付後真的又收到另一筆：備註加信 ' . $state( $id ) );

// 取消後才收到、保留中的那筆，店家退款後改回待付款：重送也不入帳，重付正常。
[ $id, $one, $two ] = $make();
$t1                 = 'TA' . $id;
$t2                 = 'TB' . $id;
$fresh( $id )->update_status( 'cancelled' );
$send( $call( $one, $t1 ) );
$held = $fresh( $id )->get_status();
$undo( $id );
$send( $call( $one, $t1 ) );
$ok( 'on-hold' === $held && "pending {$t1} {$t1} 0" === $state( $id ), '取消後才收到的那筆退款、改回待付款，再重送：不入帳 ' . $state( $id ) );
if ( 'tappay' === $part ) {
	$two = $id . 'T3';
	Tappay::remember_order_number( $fresh( $id ), $two );
}
$send( $call( $two, $t2 ) );
$ok( "completed {$t2} {$t2} 0" === $state( $id ), '同上，重付：正常入帳 ' . $state( $id ) );

// 退款後改用貨到付款，第一筆又重送。
[ $id, $one ] = $make();
$t1           = 'TA' . $id;
$send( $call( $one, $t1 ) );
$undo( $id );
$move( $id, 'cod', 'NEWMETHOD' )->update_status( 'processing' );
$n = count( $notes( $id ) );
$send( $call( $one, $t1 ) );
$ok( 'processing' === $fresh( $id )->get_status() && 0 === $mails( $id ) && count( $notes( $id ) ) === $n, '退款後改用貨到付款，第一筆重送：不提醒，訂單不動 ' . $state( $id ) );

// 更新前就入帳的訂單沒有清單。
[ $id, $one, $two ] = $make();
$t1                 = 'TA' . $id;
$t2                 = 'TB' . $id;
$send( $call( $one, $t1 ) );
$undo( $id );
$old = $fresh( $id );
$old->delete_meta_data( '_moksafowo_paid_trades' );
$old->save();
if ( 'shopline' !== $part ) {
	$send( $call( $one, $t1 ) );
	$ok( str_starts_with( $state( $id ), "pending {$t1} " ), '更新前入帳並退款的訂單，第一筆重送：不入帳 ' . $state( $id ) );
}
if ( 'tappay' === $part ) {
	$two = $id . 'T3';
	Tappay::remember_order_number( $fresh( $id ), $two );
}
if ( in_array( $part, array( 'ecpay', 'newebpay' ), true ) ) {
	// 更新前已為重付取號：編號已寫進訂單，繳費後要照常入帳。
	$send( $call( $two, $t2, 'code' ) );
	$old = $fresh( $id );
	$old->delete_meta_data( '_moksafowo_paid_trades' );
	$old->save();
}
$send( $call( $two, $t2 ) );
$ok( "completed {$t2} {$t2} 0" === $state( $id ), '更新前入帳並退款的訂單，重付：正常入帳 ' . $state( $id ) );

[ $id, $one ] = $make();
$t1           = 'TA' . $id;
$fresh( $id )->payment_complete( 'OTHER1' );
$r = $send( $call( $one, $t1 ) );
$ok( array( 200 ) === $codes( $r ) && $paid( $id, 'OTHER1' ) && $t1 !== $fresh( $id )->get_meta( $it['key'] ) && 1 === $noted( $id, $t1 ) && 1 === $mails( $id ), '訂單已由另一筆交易付清（付款方式沒變）：備註加信，交易編號不變' );

[ $id, $one ] = $make();
$t1           = 'TA' . $id;
$move( $id, 'moksafowo_payuni_credit', 'PAYUNi' )->payment_complete( 'OTHER2' );
$r = $send( $call( $one, $t1 ), $call( $one, $t1 ) );
$ok( array( 200, 200 ) === $codes( $r ) && $paid( $id, 'OTHER2' ) && 1 === $noted( $id, $t1 ) && 1 === $mails( $id ), '先由別家付清：備註加信一次，訂單不動' );
$ok( (bool) array_filter( $notes( $id ), static fn( $n ) => str_starts_with( $n, $it['name'] ) && str_contains( $n, 'OTHER2' ) ), '備註寫的是實際收款那家' );

foreach ( array(
	'bacs' => 'on-hold',
	'cod'  => 'processing',
) as $method => $status ) {
	[ $id, $one, $two ] = $make();
	$t1                 = 'TA' . $id;
	$move( $id, $method, 'NEWMETHOD' )->update_status( $status );
	$send( $call( $one, $t1, 'paid', true ), $call( $two, 'TB' . $id, 'failed' ) );
	$ok( $status === $fresh( $id )->get_status() && 0 === $noted( $id, $t1 ) && 0 === $noted( $id, 'TB' . $id ) && 0 === $mails( $id ), "換成 {$method}：來源不對、沒付成功的不提醒，訂單不動" );
	$r = $send( $call( $one, $t1 ), $call( $one, $t1 ) );
	$ok( array( 200, 200 ) === $codes( $r ) && $status === $fresh( $id )->get_status() && '' === $fresh( $id )->get_transaction_id() && 1 === $noted( $id, $t1 ) && 1 === $mails( $id ), "換成 {$method} 後又在舊頁面付款：備註加信一次，訂單狀態不動" );
}

if ( in_array( $part, array( 'ecpay', 'newebpay' ), true ) ) {
	// 取號時藍新就會寫入交易編號，之後換付款方式、又去繳費，編號相同也要提醒。
	[ $id, $one ] = $make();
	$t1           = 'TA' . $id;
	$send( $call( $one, $t1, 'code' ) );
	$move( $id, 'cod', 'NEWMETHOD' )->update_status( 'processing' );
	$had = $noted( $id, $t1 );
	$send( $call( $one, $t1 ), $call( $one, $t1 ) );
	$ok( 'processing' === $fresh( $id )->get_status() && $had + 1 === $noted( $id, $t1 ) && 1 === $mails( $id ), '取號後換付款方式、又去繳費：備註加信一次' );
}

[ $id, $one, $two ] = $make();
$fresh( $id )->update_status( 'cancelled' );
$send( $call( $one, 'TA' . $id ) );
$n = count( $notes( $id ) );
$send( $call( $one, 'TA' . $id ) );
$ok( 'on-hold' === $fresh( $id )->get_status() && 'TA' . $id === $fresh( $id )->get_transaction_id() && 0 === $mails( $id ), '取消後才收到付款、同一筆重送：保留，不提醒' );
$send( $call( $two, 'TC' . $id, 'failed' ) );
$ok( 'on-hold' === $fresh( $id )->get_status() && 'TA' . $id === $fresh( $id )->get_transaction_id() && 'TA' . $id === $fresh( $id )->get_meta( $it['key'] ) && 0 === $mails( $id ), '取消後才收到付款、另一筆付款失敗：狀態和編號不變，不提醒' );
$send( $call( $two, 'TB' . $id ), $call( $two, 'TB' . $id ) );
$ok( 'on-hold' === $fresh( $id )->get_status() && 'TA' . $id === $fresh( $id )->get_transaction_id() && 'TA' . $id === $fresh( $id )->get_meta( $it['key'] ) && 1 === $mails( $id )
	&& 1 === count( array_filter( $notes( $id ), static fn( $n ) => str_starts_with( $n, $it['name'] ) && str_contains( $n, 'TA' . $id ) && str_contains( $n, 'TB' . $id ) ) ), '取消後才收到付款、又收到第二筆：保留第一筆的編號，備註加信一次' );

// 兩個網站共用同一個金流帳號：別站的編號剛好解析成這裡的訂單，但這張單從沒送過這家金流。
foreach ( array( 'bacs', 'moksafowo_payuni_credit' ) as $method ) {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $method );
	$order->set_total( 100 );
	$order->save();
	$id    = $order->get_id();
	$ids[] = $id;
	$ref   = array(
		'ecpay'    => static fn() => Ecpay::generate_merchant_trade_no( $id ),
		'newebpay' => static fn() => $id . 'R' . wp_rand( 100000, 999999 ),
		'tappay'   => static fn() => (string) $id,
		'shopline' => static fn() => (string) $id,
	)[ $part ]();
	$fresh( $id )->update_status( 'on-hold' );
	$n = count( $notes( $id ) );
	$send( $call( $ref, 'TA' . $id ), $call( $ref, 'TB' . $id, 'failed' ) );
	if ( 'shopline' === $part ) {
		$send( $call( $ref, 'TC' . $id, 'refund' ) );
	}
	$ok( 'on-hold' === $fresh( $id )->get_status() && '' === $fresh( $id )->get_transaction_id() && '' === $fresh( $id )->get_meta( $it['key'] ) && count( $notes( $id ) ) === $n && 0 === $mails( $id ), "{$method} 訂單從沒送過這家金流、編號剛好對得上：不寫備註、不寄信、狀態不動" );
}

if ( 'newebpay' === $part ) {
	[ $id, $one ] = $make();
	$move( $id, 'bacs', 'NEWMETHOD' )->update_status( 'on-hold' );
	$n = count( $notes( $id ) );
	moksafowo_test_set( 'reject', 'yes' );
	$r = $send( $call( $one, 'TA' . $id ) );
	moksafowo_test_set( 'reject', 'no' );
	$ok( array( 400 ) === $codes( $r ) && count( $notes( $id ) ) === $n && 0 === $mails( $id ), '網站用過濾器拒收的通知：不提醒' );
}
if ( 'shopline' === $part ) {
	// 退款通知帶的是退款編號「訂單號-R退款號」，不是付款編號。
	[ $id, $one ] = $make();
	$send( $call( $one, 'TA' . $id ) );
	$refund = wc_create_refund( array( 'order_id' => $id, 'amount' => 10 ) );
	foreach ( array( '沒帶付款編號' => '', '帶的付款編號不是訂單上那筆' => 'TX' . $id, '帶訂單上的付款編號' => 'TA' . $id ) as $label => $txn ) {
		$n = count( $notes( $id ) );
		$send( $call( $id . '-R' . $refund->get_id(), $txn, 'refund' ) );
		$ok( $fresh( $id )->get_transaction_id() === 'TA' . $id && $n + 1 === count( $notes( $id ) ), "退款通知{$label}：找得到訂單，寫備註，交易編號不變" );
	}
	[ $other ] = $make();
	$n         = count( $notes( $other ) );
	$send( $call( $other . '-R' . $refund->get_id(), '', 'refund' ), $call( $other . '-R99999999', '', 'refund' ), $call( $other . '-R' . $id, '', 'refund' ) );
	$fresh( $other );
	$ok( $n === count( $notes( $other ) ), '退款號不是這張單的退款：不寫備註' );

	// 送退款時連線失敗，WooCommerce 會刪掉那張退款單，但金流可能已經收到。
	[ $id, $one ] = $make();
	$send( $call( $one, 'TA' . $id ) );
	$body = '';
	$cut  = static function ( $pre, $args ) use ( &$body ) {
		$body = (string) $args['body'];
		return new WP_Error( 'http_request_failed', 'timeout' );
	};
	add_filter( 'pre_http_request', $cut, 99, 2 );
	$gone = wc_create_refund( array( 'order_id' => $id, 'amount' => 10 ) );
	( new \Moksafowo\Modules\ShoplinePayments\Gateways\SessionGateway() )->process_refund( $id, 10, '' );
	remove_filter( 'pre_http_request', $cut, 99 );
	$ref = (string) ( json_decode( $body, true )['referenceOrderId'] ?? '' );
	$gone->delete( true );
	$n = count( $notes( $id ) );
	$send( $call( $ref, '', 'refund' ) );
	$fresh( $id );
	$ok( '' !== $ref && $n + 1 === count( $notes( $id ) ), '送出退款後連線失敗、退款單已刪除：之後的退款通知仍找得到訂單' );

	[ $id, $one ] = $make();
	$order        = $fresh( $id );
	$order->delete_meta_data( '_moksafowo_slp_sent_refs' );
	$order->save();
	$send( $call( $one, 'TA' . $id ) );
	$ok( $kept( $id, 'TA' . $id ), '沒有編號清單的舊訂單，付了前一次送出的編號：照樣入帳' );
	[ $id, $one ] = $make();
	$order        = $fresh( $id );
	$order->delete_meta_data( '_moksafowo_slp_sent_refs' );
	$order->save();
	\Moksafowo\Modules\ShoplinePayments\Api\Helper::remember_reference( $order, $id . '-3' );
	$send( $call( $one, 'TA' . $id ) );
	$ok( $kept( $id, 'TA' . $id ), '沒有編號清單的舊訂單又送出一次，顧客付的是更早那個編號：照樣入帳' );
	[ $id, $one ] = $make();
	\Moksafowo\Modules\ShoplinePayments\Api\Helper::remember_reference( $fresh( $id ), $id . '-3' );
	$send( $call( $id . '-3', 'TA' . $id ) );
	$ok( $kept( $id, 'TA' . $id ), '剛送出、還沒收到回應的編號：通知先到也會入帳' );
	[ $id, $one ] = $make();
	$order        = $fresh( $id );
	$order->delete_meta_data( '_moksafowo_slp_sent_refs' );
	$order->delete_meta_data( Keys::SLP_REFERENCE_ID );
	$order->save();
	$send( $call( $one, 'TA' . $id ) );
	$ok( 'pending' === $fresh( $id )->get_status() && '' === $fresh( $id )->get_transaction_id(), '付款方式是 Shopline、但還沒送出過：別站的通知不會入帳' );
	[ $id ] = $make();
	$send( $call( $id . '-9', 'TA' . $id ) );
	$ok( 'pending' === $fresh( $id )->get_status() && '' === $fresh( $id )->get_transaction_id(), '有編號清單、通知的編號不在裡面：不會入帳' );
}

[ $id, $one ] = $make();
$t1           = 'TA' . $id;
$send( $call( $one, $t1 ) );
$move( $id, 'cod', 'NEWMETHOD' );
$send( $call( $one, $t1 ) );
$ok( $paid( $id, $t1 ) && 0 === $mails( $id ), '付清後店家改了付款方式、同一筆重送：不誤報' );

[ $id, $one ] = $make();
$t1           = 'TA' . $id;
$move( $id, 'moksafowo_payuni_credit', 'PAYUNi' )->payment_complete( 'OTHER3' );
moksafowo_test_set( 'sandbox', 'yes' );
$send( $call( $one, $t1 ) );
moksafowo_test_set( 'sandbox', 'no' );
$ok( $paid( $id, 'OTHER3' ) && 0 === $noted( $id, $t1 ) && 0 === $mails( $id ), '測試模式：只記 log' );

// 第一筆金額不符而保留，又收到金額正確的第二筆：第一筆的錢還在，兩筆都要讓店家看到。
[ $id, $one, $two ] = $make();
$t1                 = 'TA' . $id;
$t2                 = 'TB' . $id;
$total              = static function ( int $id, int $amount ) use ( $fresh ): void {
	$order = $fresh( $id );
	$order->set_total( $amount );
	$order->save();
};
$total( $id, 120 );
$send( $call( $one, $t1 ) );
$n = count( $notes( $id ) );
$send( $call( $one, $t1 ) );
$ok( "on-hold {$t1} {$t1} 0" === $state( $id ) && $n === count( $notes( $id ) ) && 1 <= $n, '金額不符：保留、記下那筆，重送不重複寫備註 ' . $state( $id ) );
$total( $id, 100 );
$send( $call( $two, $t2 ) );
$ok( "on-hold {$t1} {$t1} 1" === $state( $id ) && $noted( $id, $t2 ) > 0, '金額不符保留後又收到第二筆：保留第一筆，備註加信 ' . $state( $id ) );
$fresh( $id )->update_status( 'processing' );
$send( $call( $one, $t1 ), $call( $two, $t2 ) );
$ok( "processing {$t1} {$t1} 1" === $state( $id ), '店家核對後改成處理中，兩筆都重送：不動，不再提醒 ' . $state( $id ) );

// 金額不符、店家退款後改回待付款，顧客重付。
[ $id, $one, $two ] = $make();
$t1                 = 'TA' . $id;
$t2                 = 'TB' . $id;
$total( $id, 120 );
$send( $call( $one, $t1 ) );
$total( $id, 100 );
$undo( $id );
if ( 'tappay' === $part ) {
	$two = $id . 'T3';
	Tappay::remember_order_number( $fresh( $id ), $two );
}
$send( $call( $one, $t1 ), $call( $two, $t2 ) );
$ok( "completed {$t2} {$t2} 0" === $state( $id ), '金額不符的那筆退款後重付：正常入帳，不提醒 ' . $state( $id ) );

if ( 'tappay' === $part ) {
	[ $id, $one, $two ] = $make();
	$t1                 = 'TA' . $id;
	$send( $call( $one, $t1, 'no-amount' ) );
	$ok( 'on-hold' === $fresh( $id )->get_status() && '' === (string) $fresh( $id )->get_meta( Keys::PAID_AFTER_CANCEL ) && ! is_array( $fresh( $id )->get_meta( Keys::PAID_TRADES ) ), '查回的紀錄沒帶金額：只轉保留，不記成收過 ' . $state( $id ) );
	$send( $call( $one, $t1 ) );
	$ok( "completed {$t1} {$t1} 0" === $state( $id ), '同一筆之後帶著正確金額再來：正常入帳 ' . $state( $id ) );

	[ $id, $one, $two ] = $make();
	$t1                 = 'TA' . $id;
	$t2                 = 'TB' . $id;
	$send( $call( $one, $t1 ) );
	$send( $call( $two, $t2 ) );
	$n = $noted( $id, $t2 );
	$send( $call( $two, $t2, 'refund' ) );
	$ok( $kept( $id, $t1 ) && $n + 1 === $noted( $id, $t2 ) && str_contains( $notes( $id )[0], $t2 ) && str_contains( $notes( $id )[0], $t1 ), '多付那筆在 TapPay 後台退款：備註寫明退的是哪筆、原付款不受影響' );
	$send( $call( $one, $t1, 'refund' ) );
	$ok( $kept( $id, $t1 ), '原付款的退款通知：訂單不動' );
}

// 等不到鎖而晚一點才補記：退款後重付的那筆要記得到，退掉的那筆不能再記。
[ $id, $one, $two ] = $make();
$t1                 = 'TA' . $id;
$t2                 = 'TB' . $id;
$send( $call( $one, $t1 ) );
$undo( $id );
$fresh( $id );
PaidOrder::retry( $id, $t1, $it['gateway'] );
$ok( 'pending' === $fresh( $id )->get_status() && 0 === $mails( $id ), '補記時，退掉的那筆：訂單不動 ' . $state( $id ) );
$order = $fresh( $id );
if ( 'newebpay' === $part ) {
	$order->set_transaction_id( $t2 );
	$order->save();
}
PaidOrder::retry( $id, $t2, $it['gateway'] );
$ok( $paid( $id, $t2 ) && 0 === $mails( $id ), '補記時，退款後重付的那筆：正常入帳 ' . $state( $id ) );

// 等待補記時顧客換了付款方式：藍新已先寫入交易編號，也要提醒店家。
[ $id, $one ] = $make();
$t1           = 'TA' . $id;
$order        = $fresh( $id );
if ( 'newebpay' === $part ) {
	$order->set_transaction_id( $t1 );
	$order->save();
}
$move( $id, 'cod', 'NEWMETHOD' )->update_status( 'processing' );
$had = $noted( $id, $t1 );
PaidOrder::retry( $id, $t1, $it['gateway'] );
$ok( 'processing' === $fresh( $id )->get_status() && $had + 1 === $noted( $id, $t1 ) && 1 === $mails( $id ), '補記時付款方式已換：備註加信，訂單不動 ' . $state( $id ) );

if ( in_array( $part, array( 'ecpay', 'newebpay' ), true ) ) {
	// 取消後才收到、退款、改回待付款，再用 ATM 重付：取號會讓訂單變保留，不能當成還在等店家核對。
	[ $id, $one, $two ] = $make();
	$t1                 = 'TA' . $id;
	$t2                 = 'TB' . $id;
	$fresh( $id )->update_status( 'cancelled' );
	$send( $call( $one, $t1 ) );
	$undo( $id );
	$send( $call( $two, $t2, 'code' ) );
	$held = $fresh( $id )->get_status();
	$send( $call( $two, $t2 ) );
	$ok( 'on-hold' === $held && $paid( $id, $t2 ) && 0 === $mails( $id ), '取消後才收到的那筆退款後，用 ATM 重付：正常入帳 ' . $state( $id ) );
	$send( $call( $one, $t1 ) );
	$ok( $paid( $id, $t2 ) && 0 === $mails( $id ), '同上，第一筆再重送：不動，不提醒 ' . $state( $id ) );
	$send( $call( $two, 'TC' . $id ) );
	$ok( $paid( $id, $t2 ) && 1 === $mails( $id ), '同上，又來第三筆：備註加信 ' . $state( $id ) );
}

if ( in_array( $part, array( 'newebpay', 'shopline' ), true ) ) {
	// 更新前就入帳（沒有清單）、更新後才從 WooCommerce 退款：退款成功就能確定那筆收過錢。
	[ $id, $one, $two ] = $make();
	$t1                 = 'TA' . $id;
	$t2                 = 'TB' . $id;
	$send( $call( $one, $t1 ) );
	$old = $fresh( $id );
	$old->delete_meta_data( '_moksafowo_paid_trades' );
	$old->save();
	$yes = static fn() => array(
		'headers'  => array(),
		'cookies'  => array(),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'body'     => (string) wp_json_encode(
			array(
				'Status'        => 'SUCCESS',
				'Message'       => 'ok',
				'Result'        => array(
					'CloseStatus' => '3',
					'Amt'         => 100,
				),
				'refundOrderId' => 'R' . $id,
			)
		),
	);
	$fresh( $id );
	add_filter( 'pre_http_request', $yes, 99 );
	$part_refund = wc_create_refund(
		array(
			'order_id' => $id,
			'amount'   => 10,
		)
	);
	$gateway     = 'newebpay' === $part ? new \Moksafowo\Modules\Newebpay\Gateways\Credit() : new \Moksafowo\Modules\ShoplinePayments\Gateways\SessionGateway();
	$first       = $gateway->process_refund( $id, 10, '' );
	$send( $call( $one, $t1 ) );
	$ok( true === $first && $kept( $id, $t1 ) && 0 === $mails( $id ), '更新前入帳的訂單只退一部分，第一筆重送：訂單不動 ' . $state( $id ) );
	$fresh( $id );
	wc_create_refund(
		array(
			'order_id' => $id,
			'amount'   => 90,
		)
	);
	$gateway->process_refund( $id, 90, '' );
	remove_filter( 'pre_http_request', $yes, 99 );
	$fresh( $id )->update_status( 'pending' );
	$send( $call( $one, $t1 ) );
	$ok( 'pending' === $fresh( $id )->get_status() && 0 === $mails( $id ), '更新前入帳、更新後退款，第一筆重送：不入帳 ' . $state( $id ) );
	$fresh( $id )->update_status( 'pending' );
	$send( $call( $two, $t2 ) );
	$send( $call( $one, $t1 ) );
	$ok( "completed {$t2} {$t2} 0" === $state( $id ), '同上，重付正常入帳，第一筆再重送也不誤報 ' . $state( $id ) );
}

global $wpdb;
$left = 0;
foreach ( $ids as $id ) {
	$left += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN ( %s, %s )", "moksafowo_notice_{$id}.lock", "moksafowo_paid_{$id}.lock" ) );
}
$ok( 0 === $left, '請求結束後鎖都有釋放' );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( $fail . ' 項失敗' );
}
WP_CLI::success( '全部通過' );
