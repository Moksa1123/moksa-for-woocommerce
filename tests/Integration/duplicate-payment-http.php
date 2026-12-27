<?php
/**
 * 整合測試（只在本機測試站 wp eval-file <檔> [line|wait|lost|auth|redo|deny|payuni]）：LINE Pay、PAYUNi 同一張訂單的第二筆付款，真的打到通知和導回網址。
 *
 * LINE Pay 的回應、付款設定、信件都由暫時放進 mu-plugins 的檔案處理，不改網站設定，不連金流商，跑完刪除。
 * 模擬端記住每筆交易的狀態，沒經過顧客同意的不能確認，確認過的不能再確認。
 * 分七段，可以同時跑（各段用自己的模擬檔和狀態）；沒指定就依序全跑。
 * 容器裡用環境變數 MOKSAFOWO_TEST_HOST 指定網站的內部主機名稱（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Linepay\Api\PaymentRequest;
use Moksafowo\Modules\Linepay\Gateways\Credit;
use Moksafowo\Modules\Linepay\LinePay;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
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

$part = sanitize_key( $args[0] ?? 'all' );
if ( ! in_array( $part, array( 'all', 'line', 'wait', 'lost', 'auth', 'redo', 'deny', 'payuni' ), true ) ) {
	WP_CLI::error( '沒有這一段：' . $part );
}
define( 'MOKSAFOWO_TEST_PART', $part );
$stub = WPMU_PLUGIN_DIR . '/moksafowo-test-duplicate-' . $part . '.php';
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
foreach (
	array(
		'moksafowo_linepay_enabled'                 => 'yes',
		'moksafowo_linepay_sandboxmode_enabled'     => 'no',
		'moksafowo_linepay_channel_id'              => 'LOCALTEST',
		'moksafowo_linepay_channel_secret'          => 'LOCALTEST',
		'moksafowo_payuni_enabled'                  => 'yes',
		'moksafowo_payuni_payment_testmode_enabled' => 'no',
		'moksafowo_payuni_payment_merchant_id'      => 'LOCALTEST',
		'moksafowo_payuni_payment_hashkey'          => str_repeat( 'k', 32 ),
		'moksafowo_payuni_payment_hashiv'           => str_repeat( 'i', 16 ),
	) as $name => $value
) {
	add_filter( 'pre_option_' . $name, static fn() => str_contains( $name, 'mode_enabled' ) ? moksafowo_test_get( 'sandbox', 'no' ) : $value );
}
add_filter( 'moksafowo_linepay_payment_capture', static fn() => 'no' !== moksafowo_test_get( 'capture', 'yes' ) );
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
if ( isset( $_GET['moksafowo_test_wait'] ) ) {
	usleep( 1000 * (int) $_GET['moksafowo_test_wait'] );
}
add_action(
	'wp_loaded',
	static function () {
		if ( ! isset( $_GET['moksafowo_test_request'] ) ) {
			return;
		}
		$request = new Moksafowo\Modules\Linepay\Api\PaymentRequest( new Moksafowo\Modules\Linepay\Gateways\Credit() );
		echo wp_json_encode( $request->request( (int) $_GET['moksafowo_test_request'] ) );
		exit;
	}
);
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! str_contains( $url, 'pay.line.me' ) ) {
			return $pre;
		}
		$body  = json_decode( (string) ( $args['body'] ?? '' ), true );
		$id    = preg_match( '#(\d{12,})#', $url, $m ) ? $m[1] : '';
		$state = '' === $id ? '' : moksafowo_test_get( 'lp_' . $id );
		$mode  = moksafowo_test_get( 'mode' );
		$auth  = 'no' === moksafowo_test_get( 'capture', 'yes' );
		// 指定某一筆出狀況：沒扣款就斷線、扣了才斷線、扣了程式就中斷；查詢回指定的代碼。
		$odd   = moksafowo_test_get( 'odd_' . $id );
		$query = moksafowo_test_get( 'check_' . $id );
		$code  = '0000';
		$info  = array();
		$act   = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		switch ( $act ) {
			case 'request':
				$id = (string) random_int( 202600000000000000, 202699999999999999 );
				moksafowo_test_set( 'lp_' . $id, 'new' );
				$info = array( 'paymentUrl' => array( 'web' => 'https://example.test/' . $id ) );
				break;
			case 'confirm':
				usleep( 1000 * (int) moksafowo_test_get( 'slow', '0' ) );
				if ( 'die-early' === $odd ) {
					exit;
				}
				if ( 'lost' === $odd ) {
					return new WP_Error( 'http_request_failed', 'timeout' );
				}
				if ( 'approved' === $state && 'decline' === $mode ) {
					$code = '1142';
					moksafowo_test_set( 'lp_' . $id, 'failed' );
				} elseif ( 'approved' === $state ) {
					moksafowo_test_set( 'lp_' . $id, $auth ? 'authorized' : 'captured' );
					$info = array( 'payInfo' => array( array( 'method' => 'BALANCE', 'amount' => $body['amount'] ) ) );
				} else {
					$code = in_array( $state, array( 'captured', 'authorized' ), true ) ? '1172' : '1169';
				}
				if ( 'die' === $odd ) {
					exit;
				}
				if ( 'charged-lost' === $odd || in_array( $mode, array( 'confirm-lost', 'all-lost' ), true ) ) {
					return new WP_Error( 'http_request_failed', 'timeout' );
				}
				break;
			case 'check':
				if ( 'all-lost' === $mode || 'lost' === $query ) {
					return new WP_Error( 'http_request_failed', 'timeout' );
				}
				$code = array( 'new' => '0000', 'approved' => '0110', 'captured' => '0123', 'authorized' => '0123', 'failed' => '0122' )[ $state ] ?? '0121';
				$code = '' === $query ? $code : $query;
				break;
			case 'capture':
			case 'void':
				if ( 'authorized' === $state ) {
					moksafowo_test_set( 'lp_' . $id, 'void' === $act ? 'voided' : 'captured' );
				} else {
					$code = '1150';
				}
				break;
			case 'refund':
				if ( 'captured' === $state ) {
					moksafowo_test_set( 'lp_' . $id, 'refunded' );
				} else {
					$code = '1150';
				}
				break;
		}
		$json = (string) wp_json_encode( array( 'returnCode' => $code, 'returnMessage' => 'test', 'info' => $info + array( 'transactionId' => 0, 'refundTransactionId' => 0 ) ) );
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => str_replace( 'ransactionId":0', 'ransactionId":' . ( '' === $id ? '1' : $id ), $json ),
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
if ( empty( LinePay::$allowed_payments ) ) {
	LinePay::init();
}

$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$host = 'http://' . ( $host ? $host : 'wp' );
$head = array(
	'Host'             => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ),
	'X-Moksafowo-Test' => $part,
);
$get  = static fn( string $query ): array => array(
	'url'     => $host . '/?' . $query,
	'type'    => 'GET',
	'headers' => $head,
	'data'    => array(),
);
// 一起送出；回各自的回應。
$send   = static function ( array ...$requests ): array {
	$responses = WpOrg\Requests\Requests::request_multiple(
		$requests,
		array(
			'timeout'          => 60,
			'follow_redirects' => false,
		)
	);
	// 回傳的順序是誰先完成，改回送出的順序。
	ksort( $responses );
	return array_values( $responses );
};
$back   = static fn( int $id, string $txn, int $wait = 0 ): array => $get(
	http_build_query(
		array(
			'wc-api'              => 'moksafowo_linepay_payment',
			'request_type'        => 'confirm',
			'order_id'            => $id,
			'moksafowo_token'     => PaymentRequest::callback_token( $id, 'confirm' ),
			'transactionId'       => $txn,
			'orderId'             => $id,
			'moksafowo_test_wait' => $wait,
		)
	)
);
$payuni = static function ( string $trade, string $no, string $status = '1', string $api = 'moksafowo_payuni_payment', array $more = array(), int $wait = 0 ) use ( $host, $head ): array {
	$enc = PayuniPayment::encrypt(
		$more + array(
			'MerTradeNo'  => $trade,
			'TradeNo'     => $no,
			'TradeStatus' => $status,
			'TradeAmt'    => '100',
			'PaymentType' => '1',
			'Status'      => 'SUCCESS',
			'Message'     => 'test',
		)
	);
	return array(
		'url'     => $host . '/?wc-api=' . $api . '&moksafowo_test_wait=' . $wait,
		'type'    => 'POST',
		'headers' => $head,
		'data'    => array(
			'MerID'       => 'LOCALTEST',
			'EncryptInfo' => $enc,
			'HashInfo'    => PayuniPayment::hash_info( $enc ),
		),
	);
};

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
$fresh  = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$lp     = new PaymentRequest( new Credit() );
$ask    = static function ( int $id ) use ( $lp ): string {
	wp_cache_flush();
	return basename( (string) $lp->request( $id )['redirect'] );
};
$agree  = static function ( string ...$txns ): void {
	foreach ( $txns as $txn ) {
		moksafowo_test_set( 'lp_' . $txn, 'approved' );
	}
};
$line   = static fn( string ...$txns ): array => array_map( static fn( $txn ) => moksafowo_test_get( 'lp_' . $txn ), $txns );
$notes  = static fn( int $id ): array => wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
$noted  = static fn( int $id, string $txn ): int => count( array_filter( $notes( $id ), static fn( $n ) => str_contains( $n, $txn ) ) );
$mails  = static function ( int $id ) use ( $part ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafowo_test_' . $part . '_mail_' . $id . '_' ) . '%' ) );
};
$paid   = static fn( int $id, string $txn ): bool => $fresh( $id )->is_paid() && $fresh( $id )->get_transaction_id() === $txn;
$to     = static fn( $response ): string => (string) ( $response->headers['location'] ?? '' );
$other  = static function ( int $id, string $gateway, string $txn ) use ( $fresh ): void {
	$order = $fresh( $id );
	$order->set_payment_method( $gateway );
	$order->payment_complete( $txn );
};

if ( in_array( $part, array( 'all', 'deny' ), true ) ) {
WP_CLI::log( '— LINE Pay 確認沒成功' );
$unclear_txn = static fn( int $id ): string => (string) $fresh( $id )->get_meta( Keys::LINEPAY_UNCLEAR_TXN );
$by_store    = static function ( int $id ) use ( $lp, $fresh ): bool {
	$fresh( $id );
	try {
		$lp->confirm( $id, false );
		return false;
	} catch ( Exception $e ) {
		return true;
	} finally {
		PaidOrder::let_go( $fresh( $id ) );
	}
};
foreach ( array( '0000' => '顧客還沒同意', '0121' => '取消或過期', '0122' => '付款失敗', '0110' => '同意了但沒扣' ) as $code => $what ) {
	$code = str_pad( (string) $code, 4, '0', STR_PAD_LEFT );
	moksafowo_test_set( 'mode', 'decline' );
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	moksafowo_test_set( 'check_' . $a, $code );
	$ok( $by_store( $id ) && '' === $unclear_txn( $id ), "店家按確認被拒絕、查到{$what}：不留「結果不明」 " . $unclear_txn( $id ) );
	moksafowo_test_set( 'mode', '' );
	moksafowo_test_set( 'check_' . $a, 'lost' );
	$b = $ask( $id );
	$agree( $b );
	$send( $back( $id, $b ) );
	$ok( $paid( $id, $b ) && 0 === $mails( $id ), "同上（{$what}），之後查不到舊的那筆：顧客照常付新的 " . $fresh( $id )->get_status() );
}
foreach ( array( 'lost' => '查不到', '9000' => '不認得的代碼', '0123' => '其實扣了' ) as $code => $what ) {
	moksafowo_test_set( 'mode', 'decline' );
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	moksafowo_test_set( 'check_' . $a, (string) $code );
	$ok( $by_store( $id ) && $a === $unclear_txn( $id ), "店家按確認沒成功、{$what}：保留「結果不明」，下次先查這筆 " . $unclear_txn( $id ) );
}
moksafowo_test_set( 'mode', 'decline' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
moksafowo_test_set( 'check_' . $a, '0000' );
$r = $send( $back( $id, $a ) );
$ok( '' === $unclear_txn( $id ) && 'pending' === $fresh( $id )->get_status() && 0 === $mails( $id ) && ! str_contains( $to( $r[0] ), 'moksafowo_linepay_result' ), '顧客導回、查到還沒同意：沒扣款，不轉保留、不寄信 ' . wp_json_encode( array( $unclear_txn( $id ), $fresh( $id )->get_status(), $mails( $id ), $to( $r[0] ) ) ) );
moksafowo_test_set( 'mode', '' );
moksafowo_test_set( 'check_' . $a, 'lost' );
$b = $ask( $id );
$agree( $b );
$send( $back( $id, $b ) );
$ok( $paid( $id, $b ), '同上，之後重新付款：照常付清 ' . $fresh( $id )->get_status() );
}

if ( in_array( $part, array( 'all', 'line' ), true ) ) {
WP_CLI::log( '— LINE Pay' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$b  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ) );
$ok( $paid( $id, $a ) && array( 'captured', 'new' ) === $line( $a, $b ), '兩個分頁各取號：確認的是顧客付的那筆' );
$n = count( $notes( $id ) );
$r = $send( $back( $id, $a ) );
$ok( count( $notes( $id ) ) === $n && 302 === $r[0]->status_code && ! str_contains( $to( $r[0] ), 'moksafowo_linepay_result' ), '同一筆重送：不動，回訂單頁' );
$agree( $b );
$r = $send( $back( $id, $b ) );
$ok( $paid( $id, $a ) && array( 'captured', 'approved' ) === $line( $a, $b ), '先後兩筆：第二筆沒有扣款，原交易編號不變' );
$ok( 1 === $noted( $id, $b ) && str_contains( $to( $r[0] ), 'already_paid' ), '先後兩筆：有備註，帶顧客回訂單頁' );
$send( $back( $id, $b ) );
$ok( 1 === $noted( $id, $b ), '第二筆重新整理：備註不重複' );
$page = $send( array( 'url' => str_replace( home_url(), $host, $to( $r[0] ) ) ) + $get( '' ) );
$ok( str_contains( $page[0]->body, esc_html__( 'This order is already paid, so LINE Pay did not charge you again.', 'moksa-for-woocommerce' ) ), '訂單頁告訴顧客沒有再扣款' );
$r = $lp->request( $id );
$ok( str_contains( $r['redirect'], 'already_paid' ) && $fresh( $id )->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) === $a, '已付款的訂單不再取號' );
$ok( true === $lp->refund( $id, 100 ) && array( 'refunded', 'approved' ) === $line( $a, $b ), '退款打到付款成功那筆' );

$bad = array();
for ( $i = 0; $i < 5; $i++ ) {
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$b  = $ask( $id );
	$agree( $a, $b );
	$send( $back( $id, $a ), $back( $id, $b ) );
	$state = array_count_values( $line( $a, $b ) );
	$won   = 'captured' === $line( $a )[0] ? $a : $b;
	if ( 1 !== ( $state['captured'] ?? 0 ) || ! $paid( $id, $won ) || 1 !== $noted( $id, $won === $a ? $b : $a ) ) {
		$bad[] = wp_json_encode( array( $state, $fresh( $id )->get_status() ) );
	}
}
$ok( ! $bad, '同時兩筆 5 輪：只扣一筆，另一筆有備註 ' . implode( ' ', $bad ) );

$bad = array();
for ( $i = 0; $i < 5; $i++ ) {
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	$send( $back( $id, $a ), $back( $id, $a ) );
	if ( ! $paid( $id, $a ) || 0 !== $mails( $id ) || '' !== $fresh( $id )->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) ) {
		$bad[] = $fresh( $id )->get_status();
	}
}
$ok( ! $bad, '同一筆同時導回兩次 5 輪：入帳一次，不誤報 ' . implode( ' ', $bad ) );

$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$b  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ) );
moksafowo_test_set( 'lp_' . $b, 'failed' );
$send( $back( $id, $b ) );
$ok( $paid( $id, $a ) && 0 === $mails( $id ), '第二筆失敗：已付款的訂單不動，不寄信' );

$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$other( $id, 'moksafowo_payuni_credit', 'OTHER1' );
$r = $send( $back( $id, $a ) );
$ok( $paid( $id, 'OTHER1' ) && array( 'approved' ) === $line( $a ) && 1 === $noted( $id, $a ) && str_contains( $to( $r[0] ), 'already_paid' ), '先由別家付清：LINE Pay 不扣款' );

foreach ( array( 'bacs' => 'on-hold', 'cod' => 'processing' ) as $method => $status ) {
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	$order = $fresh( $id );
	$order->set_payment_method( $method );
	$order->save();
	$order->update_status( $status );
	$r = $send( $back( $id, $a ) );
	$ok( array( 'approved' ) === $line( $a ) && $status === $fresh( $id )->get_status() && 1 === $noted( $id, $a ) && 0 === $mails( $id ) && str_contains( $to( $r[0] ), 'not_charged' ), "換成 {$method} 後又在舊的 LINE Pay 頁付款：不扣款，訂單不動，有備註" );
}

$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ) );
$fresh( $id );
wc_create_refund(
	array(
		'order_id' => $id,
		'amount'   => 40,
	)
);
$fresh( $id );
$r = $lp->request( $id );
$ok( $paid( $id, $a ) && str_contains( $r['redirect'], 'already_paid' ) && $fresh( $id )->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) === $a, '只退一部分、訂單維持已付款：不再取號' );

moksafowo_test_set( 'slow', '1500' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$r = $send( $back( $id, $a ), $get( 'moksafowo_test_request=' . $id . '&moksafowo_test_wait=700' ) );
$ok( $paid( $id, $a ) && str_contains( $r[1]->body, 'already_paid' ) && $fresh( $id )->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) === $a, '確認途中另一分頁取號：不蓋掉正在付的那筆' );

}

if ( in_array( $part, array( 'all', 'wait' ), true ) ) {
moksafowo_test_set( 'slow', '14000' );
$id    = $make( 'moksafowo-linepay' );
$trade = PayuniPayment::build_payuni_order_no( $id );
$a     = $ask( $id );
$b     = $ask( $id );
$agree( $a, $b );
$r = $send( $back( $id, $a ), $payuni( $trade, 'PU1', '1', 'moksafowo_payuni_payment', array(), 1000 ), $back( $id, $b, 1000 ) );
moksafowo_test_set( 'slow', '0' );
$ok( array( 'captured', 'approved' ) === $line( $a, $b ) && 1 === $noted( $id, $b ) && str_contains( $to( $r[2] ), 'checking' ), '等不到鎖：查過狀態，沒有扣第二筆，有備註' );
$ok( $paid( $id, $a ) && 1 === $noted( $id, 'PU1' ) && 1 === $mails( $id ), '確認 LINE Pay 途中，先前開的 PAYUNi 頁也付款成功：只記 LINE Pay，PAYUNi 備註加信' );

$id = $make( 'moksafowo_payuni_credit' );
\Moksafowo\Modules\Shared\Lock::acquire( 'moksafowo_paid_' . $id, 120 );
PaidOrder::complete( $fresh( $id ), 'PU1' );
\Moksafowo\Modules\Shared\Lock::release( 'moksafowo_paid_' . $id );
$fresh( $id )->payment_complete( 'T1' );
$wait = as_get_scheduled_actions(
	array(
		'hook'   => PaidOrder::RETRY_HOOK,
		'args'   => array( $id, 'PU1', 'moksafowo_payuni_credit', 1, '100' ),
		'status' => 'pending',
	),
	'ids'
);
PaidOrder::retry( $id, 'PU1' );
$ok( 1 === count( $wait ) && $paid( $id, 'T1' ) && 1 === count( array_filter( $notes( $id ), static fn( $n ) => str_starts_with( $n, 'PAYUNi ' ) && str_contains( $n, 'PU1' ) && str_contains( $n, 'T1' ) ) ), '入帳時等不到鎖、重試時已由另一筆付清：通知店家，交易編號不變' );
as_unschedule_all_actions( PaidOrder::RETRY_HOOK, array( $id, 'PU1', 'moksafowo_payuni_credit', 1, '100' ) );

// 等重試的期間顧客換了付款方式並付清。
$id = $make( 'moksafowo_payuni_credit' );
\Moksafowo\Modules\Shared\Lock::acquire( 'moksafowo_paid_' . $id, 120 );
PaidOrder::complete( $fresh( $id ), 'PU2' );
\Moksafowo\Modules\Shared\Lock::release( 'moksafowo_paid_' . $id );
$other( $id, 'moksafowo_ecpay_credit', 'EC1' );
$wait = as_get_scheduled_actions(
	array(
		'hook'     => PaidOrder::RETRY_HOOK,
		'status'   => 'pending',
		'per_page' => 50,
	)
);
$wait = array_values( array_filter( $wait, static fn( $a ) => (int) $a->get_args()[0] === $id ) );
do_action_ref_array( PaidOrder::RETRY_HOOK, $wait[0]->get_args() );
$ok( $paid( $id, 'EC1' ) && 1 === count( array_filter( $notes( $id ), static fn( $n ) => str_starts_with( $n, 'PAYUNi ' ) && str_contains( $n, 'PU2' ) && str_contains( $n, 'EC1' ) ) ), '重試前顧客換了付款方式並付清：備註寫的是當初收款的 PAYUNi' );
as_unschedule_all_actions( PaidOrder::RETRY_HOOK, $wait[0]->get_args() );

}

if ( in_array( $part, array( 'all', 'lost' ), true ) ) {
// 先開的付款頁是舊金額：訂單改了金額、又取了一個新編號之後，顧客才從舊頁面導回。
foreach ( array( 'yes', 'no' ) as $capture ) {
	moksafowo_test_set( 'capture', $capture );
	$mode  = 'yes' === $capture ? '直接請款' : '先授權後請款';
	$id    = $make( 'moksafowo-linepay' );
	$a     = $ask( $id );
	$order = $fresh( $id );
	$order->set_total( 200 );
	$order->save();
	$b = $ask( $id );
	$agree( $a );
	$r = $send( $back( $id, $a ) );
	$ok( array( 'approved', 'new' ) === $line( $a, $b ) && 'pending' === $fresh( $id )->get_status() && 0 === $mails( $id ), "{$mode}：舊金額的付款頁導回 → 不扣款，訂單狀態不動，不寄信 " . $fresh( $id )->get_status() . ' 信 ' . $mails( $id ) );
	$ok( 1 === $noted( $id, $a ) && 0 === $noted( $id, $b ) && str_contains( $to( $r[0] ), 'amount_changed' ), "{$mode}：同上，備註寫舊的那筆，帶顧客回訂單頁" );
	$page = $send( array( 'url' => str_replace( home_url(), $host, $to( $r[0] ) ) ) + $get( '' ) );
	$ok( str_contains( $page[0]->body, esc_html__( 'LINE Pay did not charge you, because the order total changed after you opened that payment page. Please pay again for the current total.', 'moksa-for-woocommerce' ) ), "{$mode}：同上，顧客看得到沒付成的原因" );
	$agree( $b );
	$send( $back( $id, $b ) );
	$ok( 'approved' === $line( $a )[0] && ( 'yes' === $capture ? $paid( $id, $b ) : 'authorized' === $line( $b )[0] ), "{$mode}：同上，再付新金額那筆 → 照常付款" );
}
moksafowo_test_set( 'capture', 'yes' );

moksafowo_test_set( 'mode', 'confirm-lost' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ) );
$ok( $paid( $id, $a ) && array( 'captured' ) === $line( $a ), '確認時斷線、查詢說已完成：照查詢結果入帳' );
moksafowo_test_set( 'mode', 'all-lost' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$r = $send( $back( $id, $a ) );
$ok( 'on-hold' === $fresh( $id )->get_status() && 1 === $noted( $id, $a ) && 1 === $mails( $id ) && str_contains( $to( $r[0] ), 'checking' ), '確認和查詢都沒回應：轉保留，備註並寄信' );
moksafowo_test_set( 'mode', '' );
$send( $back( $id, $a ) );
$ok( $paid( $id, $a ) && array( 'captured' ) === $line( $a ), '之後查得到：補記同一筆' );
moksafowo_test_set( 'mode', 'all-lost' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$other( $id, 'moksafowo_payuni_credit', 'OTHER1' );
$r = $send( $back( $id, $a ) );
$ok( array( 'approved' ) === $line( $a ) && 1 === $mails( $id ) && str_contains( $to( $r[0] ), 'checking' ), '已付清但查不到這筆狀態：不說沒扣款，請店家核對' );

moksafowo_test_set( 'mode', '' );
// 第一筆 A 結果不明，顧客再從另一筆 B 導回。$odd：A 確認時發生什麼；$first／$later：當下和 B 導回時，查 A 得到什麼（空的＝照實回）。
$unclear = static function ( string $odd, string $first, string $later ) use ( $make, $ask, $agree, $send, $back ): array {
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$b  = $ask( $id );
	$agree( $a, $b );
	moksafowo_test_set( 'odd_' . $a, $odd );
	moksafowo_test_set( 'check_' . $a, $first );
	$send( $back( $id, $a ) );
	moksafowo_test_set( 'check_' . $a, $later );
	$r = $send( $back( $id, $b ) );
	return array( $id, $a, $b, $r[0] );
};
foreach ( array( 'yes', 'no' ) as $capture ) {
	moksafowo_test_set( 'capture', $capture );
	$mode = 'yes' === $capture ? '直接請款' : '先授權後請款';
	$done = 'yes' === $capture ? 'captured' : 'authorized';
	$good = static fn( int $id, string $txn ): bool => 'yes' === $capture ? $paid( $id, $txn ) : 'on-hold' === $fresh( $id )->get_status() && $txn === $fresh( $id )->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) && PaymentRequest::is_authorized_not_captured( $fresh( $id ) );

	[ $id, $a, $b ] = $unclear( 'charged-lost', 'lost', '' );
	$ok( array( $done, 'approved' ) === $line( $a, $b ) && $good( $id, $a ), "{$mode}：A 逾時但其實已扣 → 記 A，不確認 B" );
	[ $id, $a, $b ] = $unclear( 'lost', 'lost', '' );
	$ok( array( 'approved', $done ) === $line( $a, $b ) && $good( $id, $b ), "{$mode}：A 逾時、確定沒扣 → B 照常付" );
	foreach ( array(
		'查詢逾時'       => 'lost',
		'不認得的代碼 9000' => '9000',
	) as $what => $answer ) {
		[ $id, $a, $b, $r ] = $unclear( 'charged-lost', $answer, $answer );
		$ok( array( $done, 'approved' ) === $line( $a, $b ) && 'on-hold' === $fresh( $id )->get_status() && 1 === $mails( $id ) && 1 === $noted( $id, $b ) && str_contains( $to( $r ), 'checking' ), "{$mode}：A 一直不明（{$what}）→ 不確認 B，備註加信，請顧客別再付" );
	}
	[ $id, $a, $b ] = $unclear( 'die', '', '' );
	$ok( array( $done, 'approved' ) === $line( $a, $b ) && $good( $id, $a ), "{$mode}：確認 A 到一半程式中斷、其實已扣 → 記 A，不確認 B" );
	[ $id, $a, $b ] = $unclear( 'die', 'lost', 'lost' );
	$ok( array( $done, 'approved' ) === $line( $a, $b ) && 'on-hold' === $fresh( $id )->get_status() && 1 === $mails( $id ), "{$mode}：程式中斷、查不到 → 不確認 B，轉保留並寄信" );

	$id   = $make( 'moksafowo-linepay' );
	$a   = $ask( $id );
	$agree( $a );
	moksafowo_test_set( 'odd_' . $a, 'die' );
	$send( $back( $id, $a ) );
	$b = $ask( $id );
	$agree( $b );
	try {
		$lp->confirm( $id, false );
		$refused = false;
	} catch ( Exception $e ) {
		$refused = true;
	}
	PaidOrder::let_go( $fresh( $id ) );
	$ok( $refused && array( $done, 'approved' ) === $line( $a, $b ) && $good( $id, $a ), "{$mode}：店家在後台確認 B，其實 A 已扣 → 記 A，不確認 B，A 的狀態沒被洗掉" );
	foreach ( array(
		'die'       => '其實已扣',
		'die-early' => '確定沒扣',
	) as $odd => $what ) {
		$id = $make( 'moksafowo-linepay' );
		$a  = $ask( $id );
		$b  = $ask( $id );
		$agree( $a, $b );
		moksafowo_test_set( 'odd_' . $a, $odd );
		$send( $back( $id, $a ) );
		$fresh( $id )->update_status( 'cancelled' );
		$r     = $send( $back( $id, $b ) );
		$order = $fresh( $id );
		if ( 'die' === $odd ) {
			$ok( array( $done, 'approved' ) === $line( $a, $b ) && 'on-hold' === $order->get_status() && $noted( $id, $a ) > 0 && 1 === $noted( $id, $b ) && str_contains( $to( $r[0] ), 'checking' ), "{$mode}：A 中斷、{$what}，訂單取消後 B 導回 → 不確認 B，保留，備註有 A 的編號" );
			$send( $back( $id, $b ) );
			$ok( 'approved' === $line( $b )[0] && 1 === $noted( $id, $b ), "{$mode}：同上，B 再導回一次 → 還是不確認，備註不重複" );
		} else {
			// 已取消的訂單照樣確認，錢收到後轉保留請店家處理。
			$ok( array( 'approved', $done ) === $line( $a, $b ) && 'on-hold' === $order->get_status() && $b === $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) && ! $order->is_paid(), "{$mode}：A 中斷、{$what}，訂單取消後 B 導回 → 確認 B，轉保留" );
		}
	}
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	$fresh( $id )->update_status( 'cancelled' );
	PaidOrder::complete( $fresh( $id ), 'OTHER9' );
	PaidOrder::let_go( $fresh( $id ) );
	$r = $send( $back( $id, $a ) );
	$ok( array( 'approved' ) === $line( $a ) && 'on-hold' === $fresh( $id )->get_status() && 'OTHER9' === $fresh( $id )->get_transaction_id() && 1 === $noted( $id, $a ) && str_contains( $to( $r[0] ), 'checking' ), "{$mode}：取消後由別筆付款轉保留，舊的 LINE Pay 頁導回 → 不確認" );

	[ $id, $a, $b ] = $unclear( 'die', 'lost', 'lost' );
	// 顧客自己讓狀態變回待付款不算核對過。
	wp_set_current_user( 0 );
	$fresh( $id )->update_status( 'pending' );
	$c = $ask( $id );
	$agree( $c );
	$send( $back( $id, $c ) );
	$ok( array( 'approved' ) === $line( $c ), "{$mode}：不是店家改回待付款 → 新取的號還是不確認" );
	wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$fresh( $id )->update_status( 'pending' );
	wp_set_current_user( 0 );
	$c = $ask( $id );
	$agree( $c );
	$send( $back( $id, $c ) );
	$ok( array( $done ) === $line( $c ) && $good( $id, $c ), "{$mode}：店家核對後改回待付款 → 新取的號可以付" );
}
moksafowo_test_set( 'capture', 'yes' );

moksafowo_test_set( 'mode', 'decline' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ) );
$ok( ! $fresh( $id )->is_paid() && array( 'failed' ) === $line( $a ) && 0 === $mails( $id ), 'LINE Pay 拒絕：不入帳、不寄信' );
moksafowo_test_set( 'mode', '' );

$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$x  = $ask( $make( 'moksafowo-linepay' ) );
$agree( $a, $x );
$send( $back( $id, $x ) );
$ok( array( 'approved', 'approved' ) === $line( $a, $x ) && ! $fresh( $id )->is_paid(), '別張單的交易編號：不確認' );

$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$order = $fresh( $id );
$order->delete_meta_data( Keys::LINEPAY_SENT_TXNS );
$order->save();
$send( $back( $id, '' ) );
$ok( $paid( $id, $a ), '沒有取號清單的舊訂單、網址沒帶編號：照訂單上那筆確認' );

}

if ( in_array( $part, array( 'all', 'auth' ), true ) ) {
moksafowo_test_set( 'capture', 'no' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$b  = $ask( $id );
$agree( $a, $b );
$send( $back( $id, $a ), $back( $id, $b ) );
$state = array_count_values( $line( $a, $b ) );
$won   = 'authorized' === $line( $a )[0] ? $a : $b;
$ok( 1 === ( $state['authorized'] ?? 0 ) && 'on-hold' === $fresh( $id )->get_status(), '先授權後請款、同時兩筆：只授權一筆，保留' );
$ok( true === $lp->capture( $fresh( $id ) ) && $paid( $id, $won ) && 'captured' === $line( $won )[0], '請款打到授權成功那筆' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ), $back( $id, $a ) );
$ok( 'on-hold' === $fresh( $id )->get_status() && array( 'authorized' ) === $line( $a ), '先授權後請款、同一筆同時導回：不會變成已付款' );
$order = $fresh( $id );
$order->delete_meta_data( Keys::LINEPAY_SENT_TXNS );
$order->save();
wc_create_refund(
	array(
		'order_id' => $id,
		'amount'   => 100,
	)
);
$fresh( $id );
$ok( true === $lp->refund( $id, 100 ) && array( 'voided' ) === $line( $a ), '沒有取號清單的舊訂單：取消授權照樣能用' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ) );
$order = $fresh( $id );
$order->delete_meta_data( Keys::LINEPAY_SENT_TXNS );
$order->save();
$ok( true === $lp->capture( $fresh( $id ) ) && $paid( $id, $a ), '沒有取號清單的舊訂單：請款照樣能用' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$other( $id, 'moksafowo_payuni_credit', 'OTHER1' );
$send( $back( $id, $a ) );
$ok( $paid( $id, 'OTHER1' ) && array( 'approved' ) === $line( $a ), '先授權後請款、已由別家付清：不授權，不改回保留' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ) );
$fresh( $id )->payment_complete( 'OTHER1' );
$why = '';
try {
	$lp->capture( $fresh( $id ) );
} catch ( Exception $e ) {
	$why = $e->getMessage();
}
$ok( '' !== $why && array( 'authorized' ) === $line( $a ), '授權後訂單由別筆付清：不請款' );
$id = $make( 'moksafowo-linepay' );
$a  = $ask( $id );
$agree( $a );
$send( $back( $id, $a ) );
$fresh( $id )->update_status( 'processing' );
$ok( true === $lp->capture( $fresh( $id ) ) && array( 'captured' ) === $line( $a ) && $fresh( $id )->is_paid(), '授權後店家手動改成處理中：照樣能請款' );
moksafowo_test_set( 'capture', 'yes' );

}

if ( in_array( $part, array( 'all', 'redo' ), true ) ) {
WP_CLI::log( '— LINE Pay 退款後重付' );
$leave = static fn( int $id ): array => $get(
	http_build_query(
		array(
			'wc-api'          => 'moksafowo_linepay_payment',
			'request_type'    => 'cancel',
			'order_id'        => $id,
			'moksafowo_token' => PaymentRequest::callback_token( $id, 'cancel' ),
		)
	)
);
foreach ( array( 'yes', 'no' ) as $capture ) {
	moksafowo_test_set( 'capture', $capture );
	$mode = 'yes' === $capture ? '直接請款' : '先授權後請款';
	$done = 'yes' === $capture ? 'captured' : 'authorized';
	// 只看訂單上的紀錄有沒有認到對的那筆。
	$good = static fn( int $id, string $txn ): bool => 'yes' === $capture ? $paid( $id, $txn ) : 'on-hold' === $fresh( $id )->get_status() && $txn === $fresh( $id )->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) && PaymentRequest::is_authorized_not_captured( $fresh( $id ) );
	$now  = static fn( int $id ): string => $fresh( $id )->get_status() . ' ' . $fresh( $id )->get_meta( Keys::LINEPAY_PAYMENT_STATUS ) . ' 信 ' . $mails( $id );
	// 付款 → 退款（plugin：外掛退；store：只在 LINE Pay 後台退，WooCommerce 手動記退款）→ 改回待付款。
	$undo = static function ( int $id, string $txn, string $how = 'plugin' ) use ( $fresh, $lp ): void {
		foreach ( $fresh( $id )->get_refunds() as $old ) {
			$old->delete( true );
		}
		$fresh( $id );
		wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 100,
			)
		);
		$fresh( $id );
		if ( 'plugin' === $how ) {
			$lp->refund( $id, 100 );
		} else {
			moksafowo_test_set( 'lp_' . $txn, 'refunded' );
		}
		$fresh( $id )->update_status( 'pending' );
	};
	$first = static function ( string $how = 'plugin' ) use ( $make, $ask, $agree, $send, $back, $undo ): array {
		$id = $make( 'moksafowo-linepay' );
		$a  = $ask( $id );
		$agree( $a );
		$send( $back( $id, $a ) );
		$undo( $id, $a, $how );
		return array( $id, $a );
	};

	// 第一筆的舊返回頁在三個時間點打開；LINE Pay 查詢第一筆，不管回什麼都不能影響訂單。
	foreach ( array( '0000', '0110', '0121', '0122', '0123', 'lost' ) as $code ) {
		foreach ( array( 'plugin' => '外掛退款', 'store' => '只在 LINE Pay 後台退款' ) as $how => $what ) {
			[ $id, $a ] = $first( $how );
			moksafowo_test_set( 'check_' . $a, $code );
			$gone  = moksafowo_test_get( 'lp_' . $a );
			$n     = count( $notes( $id ) );
			$send( $back( $id, $a ) );
			$one   = 'pending' === $fresh( $id )->get_status() && count( $notes( $id ) ) === $n;
			$b     = $ask( $id );
			$fresh( $id );
			$n     = count( $notes( $id ) );
			$send( $back( $id, $a ) );
			$order = $fresh( $id );
			$two   = 'pending' === $order->get_status() && $b === $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) && 'reserved' === $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS ) && count( $notes( $id ) ) === $n;
			$agree( $b );
			$send( $back( $id, $b ) );
			$pay   = $good( $id, $b ) && 0 === $mails( $id );
			$n     = count( $notes( $id ) );
			$send( $back( $id, $a ), $back( $id, $b ) );
			$three = $good( $id, $b ) && 0 === $mails( $id ) && count( $notes( $id ) ) === $n && array( $gone, $done ) === $line( $a, $b );
			$ok( $one && $two && $pay && $three, "{$mode}、{$what}、查第一筆回 {$code}：舊返回頁在重新取號前／取號後／付完後打開都不動，新的那筆正常入帳 " . wp_json_encode( array( $one, $two, $pay, $three ) ) . ' ' . $now( $id ) );
		}
	}

	[ $id, $a ] = $first();
	$b = $ask( $id );
	$send( $leave( $id ) );
	$order = $fresh( $id );
	$kept  = 'pending' === $order->get_status() && $b === $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
	$agree( $b );
	$send( $back( $id, $b ) );
	$ok( $kept && $good( $id, $b ), "{$mode}：重新取號後打開舊的取消返回頁 → 不影響新的那筆 " . $now( $id ) );

	[ $id, $a ] = $first();
	$b = $ask( $id );
	$agree( $b );
	$send( $back( $id, $b ) );
	$undo( $id, $b );
	moksafowo_test_set( 'check_' . $a, '0123' );
	moksafowo_test_set( 'check_' . $b, '0123' );
	$send( $back( $id, $a ) );
	$send( $back( $id, $b ) );
	$c = $ask( $id );
	$send( $back( $id, $a ) );
	$send( $back( $id, $b ) );
	$kept = 'pending' === $fresh( $id )->get_status() && $c === $fresh( $id )->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
	$agree( $c );
	$send( $back( $id, $c ) );
	$send( $back( $id, $a ) );
	$send( $back( $id, $b ) );
	$ok( $kept && $good( $id, $c ) && 0 === $mails( $id ), "{$mode}：退款重付兩次後打開前兩筆的舊返回頁 → 不動，第三筆正常入帳 " . $now( $id ) );

	[ $id, $a ] = $first();
	moksafowo_test_set( 'check_' . $a, '0123' );
	$b = $ask( $id );
	$agree( $b );
	$fresh( $id );
	$lp->confirm( $id, false );
	PaidOrder::let_go( $fresh( $id ) );
	$ok( $good( $id, $b ) && 0 === $mails( $id ), "{$mode}：重付後店家在後台按確認 → 確認新的那筆 " . $now( $id ) );

	// 店家在後台按「確認請款」：真的走 AJAX 處理函式，回傳 success 和訊息。
	$press = static function ( int $id ) use ( $fresh ): array {
		$die = static fn() => static function (): void {
			throw new Error( 'ajax-end' );
		};
		wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
		$_POST['post_id']     = (string) $id;
		$_REQUEST['security'] = wp_create_nonce( 'moksafowo-linepay-confirm' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die );
		$fresh( $id );
		ob_start();
		try {
			LinePay::get_instance()->ajax_confirm_payment();
		} catch ( Error $e ) {
			if ( 'ajax-end' !== $e->getMessage() ) {
				ob_end_clean();
				throw $e;
			}
		}
		$json = (array) json_decode( (string) ob_get_clean(), true );
		remove_filter( 'wp_die_ajax_handler', $die );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		wp_set_current_user( 0 );
		PaidOrder::let_go( $fresh( $id ) );
		return array( $json['success'] ?? null, (string) ( $json['message'] ?? $json['data']['message'] ?? '' ) );
	};
	$said    = static fn( int $id ): int => count( array_filter( $notes( $id ), static fn( $n ) => $n === __( 'LINE Pay confirmed the payment', 'moksa-for-woocommerce' ) ) );
	$refused = static function ( int $id, string $what, string $was ) use ( $press, $fresh, $said, $mails, $ok, $mode, $now ): void {
		[ $success, $message ] = $press( $id );
		$ok( false === $success && '' !== $message && 0 === $said( $id ) && $was === $fresh( $id )->get_status() && 0 === $mails( $id ), "{$mode}：{$what} → 告訴店家沒有收款，訂單狀態不動，不寄信 " . wp_json_encode( array( $success, $message ), JSON_UNESCAPED_UNICODE ) . ' ' . $now( $id ) );
	};

	[ $id, $a ] = $first();
	$fresh( $id )->update_status( 'refunded' );
	$refused( $id, '全額退款（或取消授權）後按確認請款', 'refunded' );
	[ $id, $a ] = $first();
	$refused( $id, '退款後改回待付款、還沒重新取號就按確認請款', 'pending' );
	[ $id, $a ] = $first();
	$b = $ask( $id );
	$refused( $id, '退款後已重新取號、顧客還沒付就按確認請款', 'pending' );
	$agree( $b );
	$send( $back( $id, $b ) );
	$ok( $good( $id, $b ), "{$mode}：同上，顧客之後付了新的那筆 → 正常入帳 " . $now( $id ) );

	// 收過錢、店家沒退款就改回待付款：不能說收款成功，也不能說已退款。
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	$send( $back( $id, $a ) );
	$fresh( $id )->update_status( 'pending' );
	[ $success, $message ] = $press( $id );
	// 只授權、還沒請款的，按下去是真的請款。
	$ok( 'no' === $capture ? true === $success && $paid( $id, $a ) : false === $success && __( 'This LINE Pay transaction was already processed earlier, so it was not charged again. The order is not marked as paid. Check the transaction in the LINE Pay merchant center.', 'moksa-for-woocommerce' ) === $message && 'pending' === $fresh( $id )->get_status(), "{$mode}：沒退款就改回待付款後按確認請款 → 說之前已經處理過，請店家核對 " . $message );

	// 等鎖的時候，另一個分頁取消了授權或退了款。
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	$late = static function ( $sql ) use ( &$late, $id, $a ) {
		if ( str_contains( (string) $sql, 'moksafowo_paid_' . $id ) ) {
			remove_filter( 'query', $late );
			$order = wc_get_order( $id );
			$order->update_meta_data( Keys::LINEPAY_CONFIRMED, true );
			$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, 'cancelled' );
			$order->save();
			moksafowo_test_set( 'lp_' . $a, 'voided' );
			wp_cache_flush();
		}
		return $sql;
	};
	add_filter( 'query', $late );
	$refused( $id, '等鎖的時候那筆被取消，才輪到確認請款', 'pending' );
	remove_filter( 'query', $late );

	// 已正常收款：重複按維持原樣。
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	$send( $back( $id, $a ) );
	if ( 'no' === $capture ) {
		$press( $id );
	}
	$had                 = $said( $id );
	[ $success ]         = $press( $id );
	$ok( true === $success && $paid( $id, $a ) && array( 'captured' ) === $line( $a ) && $had + 1 === $said( $id ) && 0 === $mails( $id ), "{$mode}：已收款後重複按確認請款 → 和以前一樣，不再扣款 " . $now( $id ) );

	// 更新前付款、退款的訂單：沒有取號清單，也沒有已處理清單。
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$agree( $a );
	$send( $back( $id, $a ) );
	$order = $fresh( $id );
	$order->delete_meta_data( Keys::LINEPAY_SENT_TXNS );
	$order->save();
	$undo( $id, $a );
	moksafowo_test_set( 'check_' . $a, '0123' );
	$send( $back( $id, $a ) );
	$b = $ask( $id );
	$send( $back( $id, $a ) );
	$kept = 'pending' === $fresh( $id )->get_status() && $b === $fresh( $id )->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
	$agree( $b );
	$send( $back( $id, $b ) );
	$send( $back( $id, $a ) );
	$ok( $kept && $good( $id, $b ) && 0 === $mails( $id ), "{$mode}：更新前付款的訂單，退款後重付 → 舊返回頁不動，新的那筆正常入帳 " . $now( $id ) );

	// 第一筆根本沒付過：查到沒扣款時，新的那筆要能照常付。
	foreach ( array( '0000', '0110', '0121', '0122' ) as $code ) {
		$id = $make( 'moksafowo-linepay' );
		$a  = $ask( $id );
		$b  = $ask( $id );
		moksafowo_test_set( 'check_' . $a, $code );
		$send( $back( $id, $a ) );
		$order = $fresh( $id );
		$kept  = 'pending' === $order->get_status() && $b === $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) && 'reserved' === $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS );
		$agree( $b );
		$send( $back( $id, $b ) );
		$ok( $kept && $good( $id, $b ) && 0 === $mails( $id ), "{$mode}：先前開的付款頁沒付成（查詢回 {$code}），已重新取號 → 訂單狀態不動，新的那筆正常入帳 " . $now( $id ) );
	}

	// 目前這筆自己失敗，照常改訂單。
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	moksafowo_test_set( 'check_' . $a, '0122' );
	$send( $back( $id, $a ) );
	$ok( 'failed' === $fresh( $id )->get_status(), "{$mode}：目前這筆付款失敗 → 照常改成失敗 " . $now( $id ) );

	// 第一筆付清、還有另一個先前開的付款頁，之後訂單變動，兩個舊頁才打開。
	foreach ( array( 'refunded' => '訂單已退款', 'cancelled' => '店家取消訂單', 'bacs' => '退款後改用銀行轉帳', 'total' => '退款後改金額重付' ) as $case => $what ) {
		$id = $make( 'moksafowo-linepay' );
		$a  = $ask( $id );
		$b  = $ask( $id );
		$agree( $a, $b );
		$send( $back( $id, $a ) );
		moksafowo_test_set( 'check_' . $a, '0123' );
		if ( 'cancelled' === $case ) {
			$fresh( $id )->update_status( 'cancelled' );
		} else {
			$undo( $id, $a );
			$order = $fresh( $id );
			if ( 'refunded' === $case ) {
				$order->update_status( 'refunded' );
			} elseif ( 'bacs' === $case ) {
				$order->set_payment_method( 'bacs' );
				$order->save();
			} else {
				$order->set_total( 200 );
				$order->save();
			}
		}
		$was = $fresh( $id )->get_status();
		$c   = 'total' === $case ? $ask( $id ) : '';
		$send( $back( $id, $a ) );
		$send( $back( $id, $b ) );
		$kept = $was === $fresh( $id )->get_status() && 'approved' === $line( $b )[0] && 0 === $mails( $id );
		if ( '' !== $c ) {
			$agree( $c );
			$send( $back( $id, $c ) );
			$kept = $kept && $good( $id, $c );
		}
		$ok( $kept, "{$mode}：{$what}，兩個舊返回頁才打開 → 不扣款、訂單狀態不動、不寄信 " . $now( $id ) );
	}

	// 第一筆沒退款就改回待付款，另一筆又付了：第一筆的錢還在。
	$id = $make( 'moksafowo-linepay' );
	$a  = $ask( $id );
	$b  = $ask( $id );
	$agree( $a, $b );
	$send( $back( $id, $a ) );
	$r = $send( $back( $id, $b ) );
	$ok( $good( $id, $a ) && array( $done, 'approved' ) === $line( $a, $b ) && 1 === $noted( $id, $b ), "{$mode}：第一筆沒退款、又付第二筆 → 第二筆不扣款，有備註 " . $now( $id ) );
}
moksafowo_test_set( 'capture', 'yes' );

}

if ( in_array( $part, array( 'all', 'payuni' ), true ) ) {
WP_CLI::log( '— PAYUNi' );
$id  = $make( 'moksafowo_payuni_credit' );
$one = PayuniPayment::build_payuni_order_no( $id );
$two = PayuniPayment::build_payuni_order_no( $id );
$send( $payuni( $one, 'T1' ) );
$n = count( $notes( $id ) );
$send( $payuni( $one, 'T1' ), $payuni( $one, 'T1', '1', 'moksafowo_payuni_return' ) );
$ok( $paid( $id, 'T1' ) && count( $notes( $id ) ) === $n && 0 === $mails( $id ), '同一筆重送、Notify 加 Return：不動' );
$send( $payuni( $two, 'T2', '2' ), $payuni( $two, 'T2', '0' ), $payuni( $two, 'T2', '1', 'moksafowo_payuni_payment', array( 'InvoiceNo' => 'AB12345678', 'InvoiceStatus' => '1' ) ) );
$ok( $paid( $id, 'T1' ) && 0 === $mails( $id ) && '' === $fresh( $id )->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ), '第二筆失敗、取號、發票通知：不提醒' );
$send( $payuni( $two, 'T2' ) );
$ok( $paid( $id, 'T1' ) && 'T1' === $fresh( $id )->get_meta( Keys::PAYUNI_TRADE_NO ) && 1 === $noted( $id, 'T2' ) && 1 === $mails( $id ), '先後兩筆：備註加信，原交易資料不變' );
$send( $payuni( $two, 'T2' ), $payuni( $two, 'T2', '1', 'moksafowo_payuni_return' ) );
$ok( 1 === $noted( $id, 'T2' ) && 1 === $mails( $id ), '第二筆 Notify 加 Return：只提醒一次' );

$bad = array();
for ( $i = 0; $i < 5; $i++ ) {
	$id   = $make( 'moksafowo_payuni_credit' );
	$one  = PayuniPayment::build_payuni_order_no( $id );
	$two  = PayuniPayment::build_payuni_order_no( $id );
	$type = $i % 2 ? 'moksafowo_payuni_return' : 'moksafowo_payuni_payment';
	$send( $payuni( $one, 'A' . $id ), $payuni( $two, 'B' . $id, '1', $type ) );
	$order = $fresh( $id );
	$won   = (string) $order->get_transaction_id();
	$lost  = 'A' . $id === $won ? 'B' . $id : 'A' . $id;
	if ( ! $order->is_paid() || $won !== $order->get_meta( Keys::PAYUNI_TRADE_NO ) || 1 !== $noted( $id, $lost ) || 1 !== $mails( $id ) ) {
		$bad[] = wp_json_encode( array( $won, $order->get_meta( Keys::PAYUNI_TRADE_NO ), $noted( $id, $lost ), $mails( $id ) ) );
	}
}
$ok( ! $bad, '同時兩筆 5 輪：只記一筆，另一筆備註加信 ' . implode( ' ', $bad ) );

// 第一筆的錢已收到，但訂單在保留：訂單取消後才收到，或金額和訂單不符。
foreach ( array(
	'cancel' => '取消後才收到第一筆',
	'amount' => '第一筆金額不符',
) as $case => $what ) {
	$first = 'amount' === $case ? array( 'TradeAmt' => '90' ) : array();
	$hold  = static function () use ( $make, $fresh, $case ): array {
		$id = $make( 'moksafowo_payuni_credit' );
		if ( 'cancel' === $case ) {
			$fresh( $id )->update_status( 'cancelled' );
		}
		return array( $id, PayuniPayment::build_payuni_order_no( $id ), PayuniPayment::build_payuni_order_no( $id ) );
	};
	$held  = static fn( int $id, string $txn ): bool => 'on-hold' === $fresh( $id )->get_status() && $txn === $fresh( $id )->get_meta( Keys::PAYUNI_TRADE_NO ) && in_array( $fresh( $id )->get_transaction_id(), array( '', $txn ), true );

	[ $id, $one, $two ] = $hold();
	$send( $payuni( $one, 'T1', '1', 'moksafowo_payuni_payment', $first ) );
	$n = count( $notes( $id ) );
	$send( $payuni( $one, 'T1', '1', 'moksafowo_payuni_payment', $first ), $payuni( $one, 'T1', '1', 'moksafowo_payuni_return', $first ) );
	$ok( $held( $id, 'T1' ) && count( $notes( $id ) ) === $n && 0 === $mails( $id ), "{$what}：同一筆重送、Notify 加 Return → 保留，不提醒" );
	$send( $payuni( $two, 'T2', '2' ), $payuni( $two, 'T2', '0' ) );
	$ok( $held( $id, 'T1' ) && 0 === $noted( $id, 'T2' ) && 0 === $mails( $id ), "{$what}：第二筆失敗、取號 → 不提醒" );
	$send( $payuni( $two, 'T2' ) );
	$ok( $held( $id, 'T1' ) && 1 === $noted( $id, 'T2' ) && 1 === $mails( $id ), "{$what}：先後兩筆 → 保留第一筆，備註加信" );
	$ok( (bool) array_filter( $notes( $id ), static fn( $n ) => str_starts_with( $n, 'PAYUNi ' ) && str_contains( $n, 'T1' ) && str_contains( $n, 'T2' ) && ! str_contains( $n, '付清' ) && ! str_contains( $n, 'already paid' ) ), "{$what}：備註寫明兩筆編號，不說已付清" );
	$fresh( $id )->update_status( 'processing' );
	$send( $payuni( $two, 'T2' ), $payuni( $two, 'T2', '1', 'moksafowo_payuni_return' ) );
	$ok( 1 === $noted( $id, 'T2' ) && 1 === $mails( $id ), "{$what}：店家改成處理中之後，第二筆重送 → 只提醒一次" );

	$bad = array();
	for ( $i = 0; $i < 5; $i++ ) {
		[ $id, $one, $two ] = $hold();
		$type               = $i % 2 ? 'moksafowo_payuni_return' : 'moksafowo_payuni_payment';
		$send( $payuni( $one, 'A' . $id, '1', 'moksafowo_payuni_payment', $first ), $payuni( $two, 'B' . $id, '1', $type, $first ) );
		$won  = (string) $fresh( $id )->get_meta( Keys::PAYUNI_TRADE_NO );
		$lost = 'A' . $id === $won ? 'B' . $id : 'A' . $id;
		if ( ! $held( $id, $won ) || 1 !== $noted( $id, $lost ) || 1 !== $mails( $id ) ) {
			$bad[] = wp_json_encode( array( $fresh( $id )->get_status(), $won, $noted( $id, $lost ), $mails( $id ) ) );
		}
	}
	$ok( ! $bad, "{$what}：同時兩筆 5 輪 → 只記一筆，另一筆備註加信 " . implode( ' ', $bad ) );
}

// 幕後結果（站內刷卡、續扣）直接交給處理函式；$source 空字串是續扣。
$sync  = static function ( int $id, string $trade, string $no, string $source = '站內刷卡', array $more = array() ) use ( $fresh ): void {
	\Moksafowo\Modules\Payuni\Api\PaymentResponse::apply_backend_result(
		$fresh( $id ),
		$more + array(
			'MerTradeNo'  => $trade,
			'TradeNo'     => $no,
			'TradeStatus' => '1',
			'TradeAmt'    => '100',
			'PaymentType' => '1',
			'Status'      => 'SUCCESS',
			'Message'     => 'test',
		),
		$source
	);
};
$give  = static function ( string $how, int $id, string $trade, string $no, string $source = '站內刷卡' ) use ( $send, $payuni, $sync ): void {
	if ( 'sync' === $how ) {
		$sync( $id, $trade, $no, $source );
	} else {
		$send( $payuni( $trade, $no, '1', 'notify' === $how ? 'moksafowo_payuni_payment' : 'moksafowo_payuni_return' ) );
	}
};
$refund = static function ( int $id, int $amount = 100, string $status = 'pending' ) use ( $fresh ): void {
	foreach ( $fresh( $id )->get_refunds() as $old ) {
		$old->delete( true );
	}
	$fresh( $id );
	wc_create_refund(
		array(
			'order_id' => $id,
			'amount'   => $amount,
		)
	);
	if ( '' !== $status ) {
		$fresh( $id )->update_status( $status );
	}
};
$now   = static fn( int $id ): string => implode( ' ', array( $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id(), $fresh( $id )->get_meta( Keys::PAYUNI_TRADE_NO ), $mails( $id ) ) );
$start = static function () use ( $make, $send, $payuni ): array {
	$id  = $make( 'moksafowo_payuni_credit' );
	$one = PayuniPayment::build_payuni_order_no( $id );
	$send( $payuni( $one, 'T1' ) );
	return array( $id, $one );
};
$ways  = array(
	'notify' => 'Notify',
	'return' => 'Return',
	'sync'   => '站內刷卡',
);

foreach ( $ways as $how => $what ) {
	[ $id, $one ] = $start();
	$refund( $id );
	$give( 'notify', $id, $one, 'T1' );
	$give( 'return', $id, $one, 'T1' );
	$give( 'sync', $id, $one, 'T1' );
	$ok( 'pending T1 T1 0' === $now( $id ), "全額退款、改回待付款後，第一筆重送（重付前，{$what}）：不再入帳 " . $now( $id ) );
	$two = PayuniPayment::build_payuni_order_no( $id );
	$give( $how, $id, $two, 'T2' );
	$ok( 'completed T2 T2 0' === $now( $id ), "全額退款、改回待付款後重付（{$what}）：正常入帳，不提醒 " . $now( $id ) );
	$give( 'notify', $id, $two, 'T2' );
	$give( 'return', $id, $one, 'T1' );
	$give( 'notify', $id, $one, 'T1' );
	$ok( 'completed T2 T2 0' === $now( $id ), "重付後兩筆的通知都重送（{$what}）：不動，不提醒 " . $now( $id ) );
	$three = PayuniPayment::build_payuni_order_no( $id );
	$give( 'notify', $id, $three, 'T3' );
	$ok( 'completed T2 T2 1' === $now( $id ) && 1 === $noted( $id, 'T3' ), "重付後又收到另一筆（{$what}）：保留重付那筆，備註加信 " . $now( $id ) );

	[ $id, $one ] = $start();
	$refund( $id );
	$send( $payuni( PayuniPayment::build_payuni_order_no( $id ), 'T2', '1', 'moksafowo_payuni_payment', array( 'TradeAmt' => '90' ) ) );
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T3' );
	$ok( 'on-hold T1 T2 1' === $now( $id ), "重付金額不符而保留，又收到另一筆（{$what}）：保留重付那筆，備註加信 " . $now( $id ) );

	[ $id, $one ] = $start();
	$refund( $id );
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T2' );
	$refund( $id );
	$give( 'notify', $id, $one, 'T1' );
	$again = $now( $id );
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T3' );
	$ok( 'pending T2 T2 0' === $again && 'completed T3 T3 0' === $now( $id ), "退款重付兩次（{$what}）：最早那筆重送不入帳，第三筆正常入帳 {$again} / " . $now( $id ) );

	[ $id, $one ] = $start();
	$refund( $id, 40, 'on-hold' );
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T2' );
	$ok( 'on-hold T1 T1 1' === $now( $id ), "只退一部分、訂單保留，又收到第二筆（{$what}）：備註加信，不入帳 " . $now( $id ) );

	[ $id, $one ] = $start();
	$refund( $id, 100, '' );
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T2' );
	$ok( 'refunded T1 T1 1' === $now( $id ), "訂單是已退款，又收到第二筆（{$what}）：備註加信，不入帳 " . $now( $id ) );

	[ $id, $one ] = $start();
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T2' );
	$ok( 'completed T1 T1 1' === $now( $id ) && $noted( $id, 'T2' ) >= 1, "第一筆沒退款、真的付了兩次（{$what}）：備註加信，不入帳 " . $now( $id ) );

	[ $id, $one ] = $start();
	$fresh( $id )->update_status( 'pending' );
	$give( $how, $id, $one, 'T1' );
	$again = $now( $id );
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T2' );
	$ok( 'pending T1 T1 0' === $again && 'pending T1 T1 1' === $now( $id ), "沒退款就改回待付款（{$what}）：第一筆重送不入帳，第二筆備註加信 {$again} / " . $now( $id ) );

	// 更新前付款的訂單沒有交易清單。
	[ $id, $one ] = $start();
	$order        = $fresh( $id );
	$order->delete_meta_data( '_moksafowo_payuni_recorded_trades' );
	$order->save();
	$refund( $id );
	$give( $how, $id, $one, 'T1' );
	$again = $now( $id );
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T2' );
	$send( $payuni( $one, 'T1' ) );
	$ok( 'pending T1 T1 0' === $again && 'completed T2 T2 0' === $now( $id ), "更新前付款的訂單，退款後重付（{$what}）：第一筆重送不入帳，第二筆正常入帳 {$again} / " . $now( $id ) );

	[ $id, $one ] = $start();
	$order        = $fresh( $id );
	$order->delete_meta_data( '_moksafowo_payuni_recorded_trades' );
	$order->save();
	$refund( $id );
	$send( $payuni( PayuniPayment::build_payuni_order_no( $id ), 'T2', '2' ) );
	$give( $how, $id, $one, 'T1' );
	$again = $now( $id );
	$give( $how, $id, PayuniPayment::build_payuni_order_no( $id ), 'T3' );
	$ok( 'failed T1 T2 0' === $again && 'completed T3 T3 0' === $now( $id ), "更新前付款的訂單，退款後重付失敗（{$what}）：第一筆重送不入帳，再付一次正常入帳 {$again} / " . $now( $id ) );

	// 續扣單帶著從訂閱複製來的欄位。
	foreach ( array( '舊版留下的欄位', '含交易清單' ) as $n => $copied ) {
		$id    = $make( 'moksafowo_payuni_credit' );
		$order = $fresh( $id );
		$order->update_meta_data( Keys::PAYUNI_ORDER_NO, '1-1' );
		$order->update_meta_data( Keys::PAYUNI_TRADE_NO, 'OLD' );
		$order->update_meta_data( Keys::PAYUNI_TRADE_STATUS, '1' );
		$order->update_meta_data( Keys::PAYUNI_TRADE_AMOUNT, '100' );
		if ( $n ) {
			$order->update_meta_data(
				'_moksafowo_payuni_recorded_trades',
				array(
					'order'  => 1,
					'trades' => array( 'OLD' => array( 'amount' => 100, 'refunds' => array() ) ),
				)
			);
		}
		$order->save();
		$one = PayuniPayment::build_payuni_order_no( $id );
		$give( $how, $id, $one, 'R1', '' );
		$first = $now( $id );
		foreach ( array_keys( $ways ) as $next ) {
			$give( $next, $id, $one, 'R1', '' );
		}
		$ok( 'completed R1 R1 0' === $first && $first === $now( $id ), "續扣單帶著複製來的欄位（{$copied}），{$what}先到：正常入帳，不提醒 {$first} / " . $now( $id ) );
	}
}

// 訂單變動之後，第一筆的通知才重送、先前的付款才失敗。
foreach ( array( 'refunded' => '訂單已退款', 'cancelled' => '店家取消訂單', 'bacs' => '退款後改用銀行轉帳', 'total' => '退款後改金額重付' ) as $case => $what ) {
	[ $id, $one ] = $start();
	if ( 'cancelled' === $case ) {
		$fresh( $id )->update_status( 'cancelled' );
	} else {
		$refund( $id, 100, 'refunded' === $case ? '' : 'pending' );
		$order = $fresh( $id );
		if ( 'bacs' === $case ) {
			$order->set_payment_method( 'bacs' );
			$order->save();
		} elseif ( 'total' === $case ) {
			$order->set_total( 200 );
			$order->save();
		}
	}
	$was = $now( $id );
	$n   = count( $notes( $id ) );
	$send( $payuni( $one, 'T1' ) );
	$send( $payuni( $one, 'T1', '1', 'moksafowo_payuni_return' ) );
	$kept = $was === $now( $id ) && count( $notes( $id ) ) === $n;
	if ( 'total' === $case ) {
		$two = PayuniPayment::build_payuni_order_no( $id );
		$send( $payuni( $one, 'T1' ) );
		$send( $payuni( $two, 'T2', '1', 'moksafowo_payuni_payment', array( 'TradeAmt' => '200' ) ) );
		$kept = $kept && 'completed T2 T2 0' === $now( $id );
	}
	$ok( $kept, "{$what}，第一筆的 Notify、Return 才重送 → 不動、不寄信 {$was} / " . $now( $id ) );
}
$id  = $make( 'moksafowo_payuni_credit' );
$one = PayuniPayment::build_payuni_order_no( $id );
$two = PayuniPayment::build_payuni_order_no( $id );
$send( $payuni( $one, 'T1', '2' ), $payuni( $one, 'T1', '4', 'moksafowo_payuni_return' ) );
$kept = 'pending' === $fresh( $id )->get_status() && $two === $fresh( $id )->get_meta( Keys::PAYUNI_ORDER_NO );
$send( $payuni( $two, 'T2' ) );
$ok( $kept && 'completed T2 T2 0' === $now( $id ), '先前開的付款頁失敗、逾期的通知晚到 → 訂單狀態不動，新的那筆正常入帳 ' . $now( $id ) );

// 續扣送出前就讀好的訂單，等到回應時通知已經入帳。
$id    = $make( 'moksafowo_payuni_credit' );
$one   = PayuniPayment::build_payuni_order_no( $id );
$stale = $fresh( $id );
$send( $payuni( $one, 'R1' ) );
\Moksafowo\Modules\Payuni\Api\PaymentResponse::apply_backend_result(
	$stale,
	array(
		'MerTradeNo'  => $one,
		'TradeNo'     => 'R1',
		'TradeStatus' => '1',
		'TradeAmt'    => '100',
		'PaymentType' => '1',
		'Status'      => 'SUCCESS',
	)
);
$ok( 'completed R1 R1 0' === $now( $id ), '續扣等回應時通知已入帳：不動，不提醒 ' . $now( $id ) );

[ $id, $one ] = $start();
$refund( $id );
$other( $id, 'moksafowo_ecpay_credit', 'OTHER1' );
$send( $payuni( $one, 'T1' ) );
$ok( 'completed OTHER1 T1 0' === $now( $id ), '全額退款後改用別家付清，第一筆重送：不提醒 ' . $now( $id ) );

[ $id, $one ] = $start();
$fresh( $id )->update_status( 'pending' );
$other( $id, 'moksafowo_ecpay_credit', 'OTHER1' );
$send( $payuni( $one, 'T1' ) );
$ok( 'completed OTHER1 T1 1' === $now( $id ), '沒退款又用別家付清，第一筆重送：備註加信 ' . $now( $id ) );

// 更新前入帳（沒有清單）並退款；更新後重付先失敗，第一筆又重送。
[ $id, $one ] = $start();
$refund( $id );
$order = $fresh( $id );
$order->delete_meta_data( '_moksafowo_payuni_recorded_trades' );
$order->delete_meta_data( '_moksafowo_paid_trades' );
$order->save();
$two = PayuniPayment::build_payuni_order_no( $id );
$send( $payuni( $two, 'T2', '2' ) );
$send( $payuni( $one, 'T1' ) );
$ok( 'failed' === $fresh( $id )->get_status() && 0 === $mails( $id ), '更新前入帳並退款，更新後重付失敗，第一筆重送：不入帳 ' . $now( $id ) );
$three = PayuniPayment::build_payuni_order_no( $id );
$send( $payuni( $three, 'T3' ) );
$ok( 'completed T3 T3 0' === $now( $id ), '同上，再重付成功：正常入帳 ' . $now( $id ) );

// 更新前取消後才收到、沒存交易編號的訂單，更新後同樣先付款失敗。
$id  = $make( 'moksafowo_payuni_credit' );
$one = PayuniPayment::build_payuni_order_no( $id );
$fresh( $id )->update_status( 'cancelled' );
$send( $payuni( $one, 'T1' ) );
$order = $fresh( $id );
$order->delete_meta_data( '_moksafowo_payuni_recorded_trades' );
$order->delete_meta_data( '_moksafowo_paid_trades' );
$order->set_transaction_id( '' );
$order->save();
$refund( $id );
$two = PayuniPayment::build_payuni_order_no( $id );
$send( $payuni( $two, 'T2', '2' ) );
$send( $payuni( $one, 'T1' ) );
$ok( 'failed' === $fresh( $id )->get_status() && 0 === $mails( $id ), '更新前取消後才收到並退款，更新後重付失敗，第一筆重送：不入帳 ' . $now( $id ) );

// 取消後才收到、退款、改回待付款，再用 ATM 或超商代碼重付：取號讓訂單變保留，繳費後要入帳。
foreach ( array( '2' => 'ATM', '3' => '超商代碼' ) as $type => $what ) {
	$id  = $make( 'moksafowo_payuni_credit' );
	$one = PayuniPayment::build_payuni_order_no( $id );
	$fresh( $id )->update_status( 'cancelled' );
	$send( $payuni( $one, 'T1' ) );
	$held = $fresh( $id )->get_status();
	$refund( $id );
	$two  = PayuniPayment::build_payuni_order_no( $id );
	$more = array( 'PaymentType' => (string) $type, 'PayNo' => '1234567890', 'BankType' => '004', 'ExpireDate' => '2027-12-31 23:59:59' );
	$send( $payuni( $two, 'T2', '0', 'moksafowo_payuni_payment', $more ) );
	$fresh( $id )->update_status( 'on-hold' );
	$send( $payuni( $two, 'T2', '1', 'moksafowo_payuni_payment', $more ) );
	$ok( 'on-hold' === $held && 'completed T2 T2 0' === $now( $id ), "取消後才收到的那筆退款後，用{$what}重付：正常入帳 " . $now( $id ) );
	$send( $payuni( $one, 'T1' ) );
	$ok( 'completed T2 T2 0' === $now( $id ), "同上，第一筆再重送：不動，不提醒 " . $now( $id ) );
	$send( $payuni( PayuniPayment::build_payuni_order_no( $id ), 'T3' ) );
	$ok( 'completed T2 T2 1' === $now( $id ), "同上，又來第三筆：備註加信 " . $now( $id ) );
}

$id  = $make( 'moksafowo_payuni_credit' );
$one = PayuniPayment::build_payuni_order_no( $id );
$other( $id, 'moksafowo_ecpay_credit', 'OTHER1' );
$r = $send( $payuni( $one, 'T1' ) );
$ok( $paid( $id, 'OTHER1' ) && 200 === $r[0]->status_code && 1 === $noted( $id, 'T1' ) && 1 === $mails( $id ), '先由別家付清：備註加信，訂單不動' );
$ok( (bool) array_filter( $notes( $id ), static fn( $n ) => str_starts_with( $n, 'PAYUNi ' ) && str_contains( $n, 'T1' ) ), '備註寫的是實際收款的 PAYUNi' );
$send( $payuni( $one, 'T1', '1', 'moksafowo_payuni_return' ) );
$ok( 1 === $noted( $id, 'T1' ), '同一筆再導回：只提醒一次' );

$id  = $make( 'moksafowo_payuni_credit' );
$one = PayuniPayment::build_payuni_order_no( $id );
$order = $fresh( $id );
$order->set_payment_method( 'bacs' );
$order->set_payment_method_title( '銀行轉帳' );
$order->save();
$forged                     = $payuni( $one, 'T9' );
$forged['data']['HashInfo'] = str_repeat( 'A', 64 );
$send( $forged, $payuni( $one, 'T8', '2' ) );
$ok( 0 === $noted( $id, 'T9' ) && 0 === $noted( $id, 'T8' ) && 0 === $mails( $id ), '換了付款方式：簽章不符或沒付成功的不提醒' );
$r = $send( $payuni( $one, 'T1' ), $payuni( $one, 'T1', '1', 'moksafowo_payuni_return' ) );
$ok( 'pending' === $fresh( $id )->get_status() && '' === $fresh( $id )->get_transaction_id() && 1 === $noted( $id, 'T1' ) && 1 === $mails( $id ), '換了付款方式、還沒付清：備註加信一次，訂單狀態不動' );
$ok( 200 === $r[0]->status_code && 302 === $r[1]->status_code, '通知回 200、顧客回訂單頁' );

$id  = $make( 'moksafowo_payuni_credit' );
$one = PayuniPayment::build_payuni_order_no( $id );
$other( $id, 'moksafowo_ecpay_credit', 'OTHER1' );
moksafowo_test_set( 'sandbox', 'yes' );
$send( $payuni( $one, 'T1' ) );
moksafowo_test_set( 'sandbox', 'no' );
$ok( 0 === $noted( $id, 'T1' ) && 0 === $mails( $id ), 'PAYUNi 是測試模式：只記 log' );

}

global $wpdb;
$left = 0;
foreach ( $ids as $id ) {
	$left += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN ( %s, %s )", "moksafowo_notice_{$id}.lock", "moksafowo_paid_{$id}.lock" ) );
}
$ok( 0 === $left, '請求結束後鎖都有釋放' );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
