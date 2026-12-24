<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：同一張訂單的兩筆交易，真的 POST 到付款通知網址。
 *
 * 1. PAYUNi：已付款後又來另一筆成功通知（背景通知、顧客返回）會通知店家；同一筆重送不動。
 * 2. PAYUNi、Shopline、綠界、藍新、TapPay：兩筆不同交易同時送到，訂單只記一筆，交易序號和退款用的資料是同一筆，另一筆列入核對。
 *
 * 3. 綠界、藍新、TapPay、Shopline：第一筆沒退款就改回待付款、又用別家付清，第一筆的通知再來要提醒；付清當下就提醒，重送不再提醒，全額退款的不提醒。
 *
 * 金鑰是這支測試自己編的，跑完還原設定；不會連到金流商，TapPay 查單由暫時放進 mu-plugins 的檔案回覆，跑完刪除。
 * 測試站網址不是 localhost 就不跑。
 * 容器裡用環境變數 MOKSAFOWO_TEST_HOST 指定網站的內部主機名稱（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Ecpay\Api\Helper as Ecpay;
use Moksafowo\Modules\Newebpay\Api\Helper as Newebpay;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Tappay\Api\Helper as Tappay;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

$fail = 0;
// 別的測試中斷時留下的鎖不算。
$locks     = "SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE 'moksafowo\\_notice\\_%.lock'";
$old_locks = $GLOBALS['wpdb']->get_col( $locks );
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

$key  = str_repeat( 'k', 32 );
$set  = array(
	'moksafowo_payuni_enabled'                    => 'yes',
	'moksafowo_payuni_payment_testmode_enabled'   => 'no',
	'moksafowo_payuni_payment_merchant_id'        => 'LOCALTEST',
	'moksafowo_payuni_payment_hashkey'            => $key,
	'moksafowo_payuni_payment_hashiv'             => str_repeat( 'i', 16 ),
	'moksafowo_shopline_payments_enabled'         => 'yes',
	'moksafowo_shopline_payments_sandbox_enabled' => 'no',
	'moksafowo_shopline_payments_sign_key'        => $key,
	'moksafowo_ecpay_enabled'                     => 'yes',
	'moksafowo_ecpay_sandbox_enabled'             => 'no',
	'moksafowo_ecpay_merchant_id'                 => '1234567',
	'moksafowo_ecpay_hash_key'                    => str_repeat( 'k', 16 ),
	'moksafowo_ecpay_hash_iv'                     => str_repeat( 'i', 16 ),
	'moksafowo_newebpay_enabled'                  => 'yes',
	'moksafowo_newebpay_sandbox_enabled'          => 'no',
	'moksafowo_newebpay_merchant_id'              => 'MS1234567',
	'moksafowo_newebpay_hash_key'                 => $key,
	'moksafowo_newebpay_hash_iv'                  => str_repeat( 'i', 16 ),
	'moksafowo_tappay_enabled'                    => 'yes',
	'moksafowo_tappay_sandbox_enabled'            => 'no',
	'moksafowo_tappay_partner_key'                => 'LOCALTEST',
	'moksafowo_tappay_merchant_id'                => 'LOCALTEST',
	'moksafowo_test_tappay_records'               => array(),
);
$keep = array( PaymentReview::OPTION => get_option( PaymentReview::OPTION, null ) );
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}
delete_option( PaymentReview::OPTION );

// TapPay 的通知要向 TapPay 查單，站台端由這個檔案回覆。
$stub = WPMU_PLUGIN_DIR . '/moksafowo-test-tappay.php';
file_put_contents(
	$stub,
	<<<'PHP'
<?php
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! str_contains( $url, 'tappaysdk.com' ) ) {
			return $pre;
		}
		$body = json_decode( (string) $args['body'], true );
		$row  = get_option( 'moksafowo_test_tappay_records', array() )[ $body['filters']['rec_trade_id'] ?? '' ] ?? null;
		usleep( 200000 );
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => wp_json_encode( array( 'status' => 2, 'msg' => '', 'trade_records' => $row ? array( $row ) : array() ) ),
		);
	},
	99999,
	3
);
PHP
);
register_shutdown_function( static fn() => file_exists( $stub ) && unlink( $stub ) );

$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$base = 'http://' . ( $host ? $host : 'wp' ) . '/?wc-api=';
$head = array( 'Host' => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ) );

$payuni = static function ( string $trade, string $no, string $api = 'moksafowo_payuni_payment' ) use ( $base, $head ): array {
	$enc = PayuniPayment::encrypt(
		array(
			'MerTradeNo'  => $trade,
			'TradeNo'     => $no,
			'TradeStatus' => '1',
			'TradeAmt'    => '100',
			'PaymentType' => '1',
			'Status'      => 'SUCCESS',
			'Message'     => 'test',
		)
	);
	return array(
		'url'     => $base . $api,
		'type'    => 'POST',
		'headers' => $head,
		'data'    => array(
			'MerID'       => 'LOCALTEST',
			'EncryptInfo' => $enc,
			'HashInfo'    => PayuniPayment::hash_info( $enc ),
		),
	);
};
$slp    = static function ( string $ref, string $no ) use ( $base, $head, $key ): array {
	$body = (string) wp_json_encode(
		array(
			'id'   => 'evt-' . $no,
			'type' => 'trade.succeeded',
			'data' => array(
				'referenceOrderId' => $ref,
				'tradeOrderId'     => $no,
				'status'           => 'SUCCEEDED',
				'paidAmount'       => array( 'value' => 10000 ),
			),
		)
	);
	$time = (string) (int) ( microtime( true ) * 1000 );
	return array(
		'url'     => $base . 'moksafowo_shopline_payments',
		'type'    => 'POST',
		'headers' => $head + array(
			'Content-Type' => 'application/json',
			'timestamp'    => $time,
			'sign'         => hash_hmac( 'sha256', $time . '.' . $body, $key ),
		),
		'data'    => $body,
	);
};
$ecpay  = static function ( string $mtn, string $no ) use ( $base, $head ): array {
	$data                  = array(
		'MerchantID'      => '1234567',
		'MerchantTradeNo' => $mtn,
		'RtnCode'         => '1',
		'RtnMsg'          => 'paid',
		'TradeNo'         => $no,
		'TradeAmt'        => '100',
		'PaymentType'     => 'Credit_CreditCard',
		'PaymentDate'     => '2026/01/01 10:00:00',
		'SimulatePaid'    => '0',
	);
	$data['CheckMacValue'] = Ecpay::generate_check_mac_value( $data );
	return array(
		'url'     => $base . 'moksafowo_ecpay_payment',
		'type'    => 'POST',
		'headers' => $head,
		'data'    => $data,
	);
};
$neweb  = static function ( string $mtn, string $no ) use ( $base, $head ): array {
	$info = Newebpay::encrypt_trade_info(
		array(
			'Status'  => 'SUCCESS',
			'Message' => 'paid',
			'Result'  => array(
				'MerchantID'      => 'MS1234567',
				'MerchantOrderNo' => $mtn,
				'TradeNo'         => $no,
				'Amt'             => 100,
				'PaymentType'     => 'CREDIT',
				'PayTime'         => '2026-01-01 10:00:00',
			),
		)
	);
	return array(
		'url'     => $base . 'moksafowo_newebpay_payment',
		'type'    => 'POST',
		'headers' => $head,
		'data'    => array(
			'Status'     => 'SUCCESS',
			'MerchantID' => 'MS1234567',
			'TradeInfo'  => $info,
			'TradeSha'   => Newebpay::generate_trade_sha( $info ),
		),
	);
};
$tappay = static fn( string $number, string $no ): array => array(
	'url'     => $base . 'moksafowo_tappay_notify',
	'type'    => 'POST',
	'headers' => $head + array( 'Content-Type' => 'application/json' ),
	'data'    => (string) wp_json_encode(
		array(
			'order_number' => $number,
			'rec_trade_id' => $no,
			'status'       => 0,
			'amount'       => 100,
		)
	),
);
// 一起送出，回各自的 HTTP 狀態。
$send = static fn( array ...$requests ): array => array_map(
	static fn( $r ): int => $r instanceof WpOrg\Requests\Response ? (int) $r->status_code : 0,
	WpOrg\Requests\Requests::request_multiple(
		$requests,
		array(
			'timeout'          => 60,
			'follow_redirects' => false,
		)
	)
);

$ids   = array();
$make  = static function ( string $gateway ) use ( &$ids ): WC_Order {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $gateway );
	$order->set_total( 100 );
	$order->save();
	$ids[] = $order->get_id();
	return $order;
};
$fresh = static function ( int $id ) {
	wp_cache_flush();
	return wc_get_order( $id );
};
$extra = static function ( int $id ): string {
	wp_cache_flush();
	return (string) ( get_option( PaymentReview::OPTION, array() )[ $id ]['duplicate'] ?? '' );
};

// 1. 先後送到。
$order = $make( 'moksafowo_payuni_credit' );
$id    = $order->get_id();
$one   = PayuniPayment::build_payuni_order_no( $id );
$two   = PayuniPayment::build_payuni_order_no( $id );
$ok( array( 200 ) === $send( $payuni( $one, 'T1' ) ) && $fresh( $id )->is_paid() && 'T1' === $fresh( $id )->get_transaction_id(), 'PAYUNi 第一筆：入帳' );
$n = count( wc_get_order_notes( array( 'order_id' => $id ) ) );
$send( $payuni( $one, 'T1' ) );
$ok( '' === $extra( $id ) && count( wc_get_order_notes( array( 'order_id' => $id ) ) ) === $n, 'PAYUNi 同一筆重送：不動' );
$ok( array( 200 ) === $send( $payuni( $two, 'T2' ) ) && 'T2' === $extra( $id ), 'PAYUNi 背景通知另一筆：列入核對' );
$ok( 'T1' === $fresh( $id )->get_transaction_id() && 'T1' === $fresh( $id )->get_meta( Keys::PAYUNI_TRADE_NO ), 'PAYUNi 另一筆：原交易資料不變' );
$ok( array( 302 ) === $send( $payuni( $two, 'T3', 'moksafowo_payuni_return' ) ) && array( 'T2', 'T3' ) === explode( PHP_EOL, $extra( $id ) ), 'PAYUNi 顧客返回帶另一筆：列入核對' );

// 2. 同時送到，各跑幾輪。每家回：付款方式、交易編號欄位、送出的兩則通知、退款用的單號該是什麼。
$cases = array(
	'PAYUNi'   => array(
		'moksafowo_payuni_credit',
		Keys::PAYUNI_TRADE_NO,
		static function ( WC_Order $order ) use ( $payuni ): array {
			$one = PayuniPayment::build_payuni_order_no( $order->get_id() );
			$two = PayuniPayment::build_payuni_order_no( $order->get_id() );
			return array( $payuni( $one, 'A' . $order->get_id() ), $payuni( $two, 'B' . $order->get_id() ), null );
		},
	),
	'Shopline' => array(
		'moksafowo_shopline_payments',
		Keys::SLP_TRADE_ORDER_ID,
		static function ( WC_Order $order ) use ( $slp ): array {
			$ref = 'REFTEST' . $order->get_id();
			$order->update_meta_data( Keys::SLP_REFERENCE_ID, $ref );
			$order->save();
			return array( $slp( $ref, 'A' . $order->get_id() ), $slp( $ref, 'B' . $order->get_id() ), null );
		},
	),
	'綠界'       => array(
		'moksafowo_ecpay_credit',
		Keys::ECPAY_TRADE_NO,
		static function ( WC_Order $order ) use ( $ecpay ): array {
			$sent = array();
			foreach ( array( 'A', 'B' ) as $k ) {
				$sent[ $k ] = Ecpay::generate_merchant_trade_no( $order->get_id() ) . $k;
				Ecpay::remember_mtn( $order, $sent[ $k ] );
			}
			$order->save();
			return array(
				$ecpay( $sent['A'], 'A' . $order->get_id() ),
				$ecpay( $sent['B'], 'B' . $order->get_id() ),
				static fn( WC_Order $o, string $k ): bool => $sent[ $k ] === $o->get_meta( Keys::ECPAY_MERCHANT_TRADE_NO ),
			);
		},
	),
	'藍新'       => array(
		'moksafowo_newebpay_credit',
		Keys::NEWEBPAY_TRADE_NO,
		static function ( WC_Order $order ) use ( $neweb ): array {
			$sent = array();
			foreach ( array( 'A', 'B' ) as $k ) {
				$sent[ $k ] = Newebpay::generate_merchant_order_no( $order->get_id() );
				Newebpay::remember_mtn( $order, $sent[ $k ] );
			}
			$order->save();
			return array(
				$neweb( $sent['A'], 'A' . $order->get_id() ),
				$neweb( $sent['B'], 'B' . $order->get_id() ),
				static fn( WC_Order $o, string $k ): bool => Newebpay::paid_mtn( $o ) === $sent[ $k ],
			);
		},
	),
	'TapPay'   => array(
		'moksafowo_tappay_credit',
		Keys::TAPPAY_REC_TRADE_ID,
		static function ( WC_Order $order ) use ( $tappay ): array {
			$rows = array();
			foreach ( array( 'A', 'B' ) as $k ) {
				$number = $order->get_id() . 'T' . $k;
				Tappay::remember_order_number( $order, $number );
				$rows[ $k . $order->get_id() ] = array(
					'rec_trade_id'  => $k . $order->get_id(),
					'order_number'  => $number,
					'amount'        => 100,
					'record_status' => 0,
				);
			}
			update_option( 'moksafowo_test_tappay_records', $rows );
			return array(
				$tappay( $order->get_id() . 'TA', 'A' . $order->get_id() ),
				$tappay( $order->get_id() . 'TB', 'B' . $order->get_id() ),
				null,
			);
		},
	),
);
foreach ( $cases as $who => list( $gateway, $meta, $build ) ) {
	$bad = array();
	for ( $i = 1; $i <= 5; $i++ ) {
		$order                 = $make( $gateway );
		$id                    = $order->get_id();
		list( $a, $b, $check ) = $build( $order );
		$codes                 = array_values( $send( $a, $b ) );
		$order                 = $fresh( $id );
		$paid                  = (string) $order->get_transaction_id();
		$other                 = 'A' . $id === $paid ? 'B' . $id : 'A' . $id;
		$state                 = array( $codes, $order->is_paid(), $paid, (string) $order->get_meta( $meta ), $extra( $id ), ! $check || $check( $order, $paid[0] ?? '' ) );
		if ( '' === $paid || array( array( 200, 200 ), true, $paid, $paid, $other, true ) !== $state ) {
			$bad[] = wp_json_encode( $state );
		}
	}
	$ok( ! $bad, $who . ' 兩筆同時送到 5 輪：只記一筆，另一筆列入核對 ' . implode( ' ', $bad ) );
}
// 3. 第一筆付款後改回待付款，再用別家付清。
$notes = static fn( int $id ): int => count( wc_get_order_notes( array( 'order_id' => $id ) ) );
foreach ( $cases as $who => list( $gateway, $meta, $build ) ) {
	foreach ( array( '沒退款' => 0, '只退一部分' => 30, '全額退款' => 100 ) as $how => $refund ) {
		$order     = $make( $gateway );
		$id        = $order->get_id();
		list( $a ) = $build( $order );
		$send( $a );
		$first = $fresh( $id )->is_paid() && 'A' . $id === $fresh( $id )->get_transaction_id();
		if ( $refund ) {
			wc_create_refund(
				array(
					'order_id' => $id,
					'amount'   => $refund,
				)
			);
		}
		$fresh( $id )->update_status( 'pending' );
		$order = $fresh( $id );
		$order->set_payment_method( 'moksafowo-linepay' );
		$order->set_payment_method_title( 'LINE Pay' );
		$order->save();
		$n = $notes( $id );
		$send( $a );
		$quiet = $n === $notes( $id ) && '' === $extra( $id );
		PaidOrder::complete( $fresh( $id ), 'OTHER' . $id );
		$quiet = $quiet && $fresh( $id )->is_paid();
		// 付清的當下就提醒過，之後第一筆的通知再來不會再寫。
		$n     = $notes( $id ) - ( $extra( $id ) ? 1 : 0 );
		$codes = array_values( array_merge( $send( $a ), $send( $a ) ) );
		$want  = 100 === $refund ? array( '', 0 ) : array( 'A' . $id, 1 );
		$got   = array( $extra( $id ), $notes( $id ) - $n );
		$same  = $fresh( $id )->is_paid() && 'OTHER' . $id === $fresh( $id )->get_transaction_id();
		$ok( $first && $quiet && $same && array( 200, 200 ) === $codes && $want === $got, "{$who} {$how}就用別家付清，第一筆重送兩次：" . ( $want[1] ? '提醒一次' : '不提醒' ) . ' ' . wp_json_encode( array( $first, $quiet, $same, $codes, $got ) ) );
	}
}
global $wpdb;
$left = array_diff( $wpdb->get_col( $locks ), $old_locks );
$ok( ! $left, '請求結束後鎖都有釋放' );

foreach ( $keep as $name => $value ) {
	if ( null === $value ) {
		delete_option( $name );
	} else {
		update_option( $name, $value );
	}
}

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
