<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：通知異常彙總信。
 *
 * 1. 綠界、藍新、PAYUNi、Shopline：真的 POST 簽章錯的通知，第 3 次才列入，之後不再寫資料庫。
 * 2. 同四家：已付款的訂單收到失敗通知（簽章正確）會列入，訂單不變；測試模式不列入。
 * 3. 寄信：合成一封、寄完清空、同一家一天只提醒一次、排程只排一筆、沒有東西就不寄。
 *
 * 金鑰是這支測試自己編的，跑完還原設定；信只攔下來看，不寄出。測試站網址不是 localhost 就不跑。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Ecpay\Api\Helper as Ecpay;
use Moksafowo\Modules\Newebpay\Api\Helper as Newebpay;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Shared\Gateways\NoticeDigest;
use Moksafowo\Order\Meta\Keys;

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

$key  = str_repeat( 'k', 32 );
$iv   = str_repeat( 'i', 16 );
$set  = array(
	'moksafowo_payuni_enabled'                    => 'yes',
	'moksafowo_payuni_payment_testmode_enabled'   => 'no',
	'moksafowo_payuni_payment_merchant_id'        => 'LOCALTEST',
	'moksafowo_payuni_payment_hashkey'            => $key,
	'moksafowo_payuni_payment_hashiv'             => $iv,
	'moksafowo_shopline_payments_enabled'         => 'yes',
	'moksafowo_shopline_payments_sandbox_enabled' => 'no',
	'moksafowo_shopline_payments_sign_key'        => $key,
	'moksafowo_ecpay_enabled'                     => 'yes',
	'moksafowo_ecpay_sandbox_enabled'             => 'no',
	'moksafowo_ecpay_merchant_id'                 => '1234567',
	'moksafowo_ecpay_hash_key'                    => str_repeat( 'k', 16 ),
	'moksafowo_ecpay_hash_iv'                     => $iv,
	'moksafowo_newebpay_enabled'                  => 'yes',
	'moksafowo_newebpay_sandbox_enabled'          => 'no',
	'moksafowo_newebpay_merchant_id'              => 'MS1234567',
	'moksafowo_newebpay_hash_key'                 => $key,
	'moksafowo_newebpay_hash_iv'                  => $iv,
);
$keep = array( NoticeDigest::OPTION => get_option( NoticeDigest::OPTION, null ) );
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}
$names = array( 'ECPay', 'NewebPay', 'PAYUNi', 'Shopline Payments' );
$reset = static function () use ( $names ): void {
	delete_option( NoticeDigest::OPTION );
	foreach ( $names as $name ) {
		delete_transient( 'moksafowo_notice_bad_' . md5( $name ) );
		delete_transient( 'moksafowo_notice_mailed_' . md5( $name ) );
	}
	as_unschedule_all_actions( NoticeDigest::HOOK );
};
$reset();

$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$base = 'http://' . ( $host ? $host : 'wp' ) . '/?wc-api=';
$head = array( 'Host' => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ) );
$post = static fn( string $api, $data, array $more = array() ): array => array(
	'url'     => $base . $api,
	'type'    => 'POST',
	'headers' => $head + $more,
	'data'    => $data,
);

// 每家一則「付款失敗」通知；$good 為 false 時簽章是錯的。
$build = array(
	'ECPay'             => static function ( string $ref, bool $good ) use ( $post ): array {
		$data                  = array(
			'MerchantID'      => '1234567',
			'MerchantTradeNo' => $ref,
			'RtnCode'         => '10100058',
			'RtnMsg'          => 'fail',
			'TradeNo'         => 'F1',
			'TradeAmt'        => '100',
			'PaymentType'     => 'Credit_CreditCard',
			'SimulatePaid'    => '0',
		);
		$data['CheckMacValue'] = $good ? Ecpay::generate_check_mac_value( $data ) : 'BAD';
		return $post( 'moksafowo_ecpay_payment', $data );
	},
	'NewebPay'          => static function ( string $ref, bool $good ) use ( $post ): array {
		$info = Newebpay::encrypt_trade_info(
			array(
				'Status'  => 'MPG03009',
				'Message' => 'fail',
				'Result'  => array(
					'MerchantID'      => 'MS1234567',
					'MerchantOrderNo' => $ref,
					'TradeNo'         => 'F1',
					'Amt'             => 100,
					'PaymentType'     => 'CREDIT',
				),
			)
		);
		return $post(
			'moksafowo_newebpay_payment',
			array(
				'TradeInfo' => $info,
				'TradeSha'  => $good ? Newebpay::generate_trade_sha( $info ) : 'BAD',
			)
		);
	},
	'PAYUNi'            => static function ( string $ref, bool $good ) use ( $post ): array {
		$enc = PayuniPayment::encrypt(
			array(
				'MerTradeNo'  => $ref,
				'TradeNo'     => 'F1',
				'TradeStatus' => '2',
				'TradeAmt'    => '100',
				'PaymentType' => '1',
				'Status'      => 'FAIL',
				'Message'     => 'fail',
			)
		);
		return $post(
			'moksafowo_payuni_payment',
			array(
				'MerID'       => 'LOCALTEST',
				'EncryptInfo' => $enc,
				'HashInfo'    => $good ? PayuniPayment::hash_info( $enc ) : 'BAD',
			)
		);
	},
	'Shopline Payments' => static function ( string $ref, bool $good ) use ( $post, $key ): array {
		$body = (string) wp_json_encode(
			array(
				'id'   => 'evt-' . $ref . wp_rand(),
				'type' => 'trade.failed',
				'data' => array(
					'referenceOrderId' => $ref,
					'tradeOrderId'     => 'F1',
					'status'           => 'FAILED',
				),
			)
		);
		$time = (string) (int) ( microtime( true ) * 1000 );
		return $post(
			'moksafowo_shopline_payments',
			$body,
			array(
				'Content-Type' => 'application/json',
				'timestamp'    => $time,
				'sign'         => $good ? hash_hmac( 'sha256', $time . '.' . $body, $key ) : 'BAD',
			)
		);
	},
);
// 四家一起送，回各自的 HTTP 狀態。
$send = static fn( array $requests ): array => array_map(
	static fn( $r ): int => $r instanceof WpOrg\Requests\Response ? (int) $r->status_code : 0,
	WpOrg\Requests\Requests::request_multiple(
		$requests,
		array(
			'timeout'          => 60,
			'follow_redirects' => false,
		)
	)
);
$rows = static function (): array {
	wp_cache_flush();
	return (array) get_option( NoticeDigest::OPTION, array() );
};
$jobs = static fn(): int => count(
	as_get_scheduled_actions(
		array(
			'hook'     => NoticeDigest::HOOK,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 20,
		),
		'ids'
	)
);

// 1. 簽章錯的通知。
$bad = static fn(): array => array_map( static fn( callable $b ): array => $b( 'NOPE1', false ), $build );
// 四家同時新增計數時，資料庫可能因死結少寫一筆，那家會晚一則才列入；前兩次一家一家送，第三次才同時送。
$each = static fn( array $requests ): array => array_merge( ...array_values( array_map( static fn( array $one ): array => $send( array( $one ) ), $requests ) ) );
$ok( array() === array_diff( $each( $bad() ), array( 400, 401, 403 ) ), '簽章錯：四家都拒絕' );
$each( $bad() );
$ok( array() === $rows() && 0 === $jobs(), '簽章錯兩次：還不通知', $rows() );
$send( $bad() );
$got = array_keys( $rows()['rejected'] ?? array() );
sort( $got );
$ok( $names === $got && 1 === $jobs(), '簽章錯三次：四家都列入，只排一次寄信', array( $got, $jobs() ) );
delete_option( NoticeDigest::OPTION );
$send( $bad() );
$ok( array() === $rows(), '第四次以後：不再寫資料庫', $rows() );

// 計數第一次寫入失敗。
$reset();
$broken = 0;
$break  = static function ( $sql ) use ( &$broken ) {
	if ( 0 === $broken && str_starts_with( ltrim( $sql ), 'INSERT' ) && str_contains( $sql, "'_transient_moksafowo_notice_bad_" ) ) {
		++$broken;
		return '';
	}
	return $sql;
};
add_filter( 'query', $break );
for ( $i = 0; $i < 3; $i++ ) {
	NoticeDigest::rejected( 'ECPay' );
}
remove_filter( 'query', $break );
$ok( 1 === $broken && array( 'ECPay' ) === array_keys( $rows()['rejected'] ?? array() ), '計數有一次寫不進去：還是第三次就列入', array( $broken, $rows() ) );
$reset();

// 2. 已付款的訂單收到失敗通知。
$ids  = array();
$make = static function ( string $name ) use ( &$ids ): string {
	$order = wc_create_order();
	$id    = $order->get_id();
	$ids[] = $id;
	$order->set_total( '100' );
	switch ( $name ) {
		case 'ECPay':
			$order->set_payment_method( 'moksafowo_ecpay_credit' );
			$ref = Ecpay::generate_merchant_trade_no( $id );
			Ecpay::remember_mtn( $order, $ref );
			break;
		case 'NewebPay':
			$order->set_payment_method( 'moksafowo_newebpay_credit' );
			$ref = Newebpay::generate_merchant_order_no( $id );
			Newebpay::remember_mtn( $order, $ref );
			break;
		case 'PAYUNi':
			$order->set_payment_method( 'moksafowo_payuni_credit' );
			$order->save();
			$ref   = PayuniPayment::build_payuni_order_no( $id );
			$order = wc_get_order( $id );
			break;
		default:
			$order->set_payment_method( 'moksafowo_shopline_payments' );
			$ref = 'REFDIGEST' . $id;
			$order->update_meta_data( Keys::SLP_REFERENCE_ID, $ref );
	}
	$order->save();
	$order->payment_complete( 'PAID' . $id );
	return $ref;
};
$run  = static function () use ( $build, $make, $send, &$ids ): array {
	$ids      = array();
	$requests = array();
	foreach ( $build as $name => $b ) {
		$requests[ $name ] = $b( $make( $name ), true );
	}
	$codes = $send( $requests );
	$send( $requests );
	return $codes;
};
$all  = array();
$code = $run();
$all  = array_merge( $all, $ids );
// 名稱後面接著這次登記的代碼，這裡只看名稱。
$late = array_map( static fn( string $value ): string => (string) strtok( $value, "\t" ), $rows()['late'] ?? array() );
ksort( $late );
$ok( array_combine( $ids, $names ) === $late, '已付款收到失敗通知：四家都列入，重送不重複', array( $code, $late ) );
$now = array_map( static fn( int $id ): string => wc_get_order( $id )->get_status() . ' ' . wc_get_order( $id )->get_transaction_id(), $ids );
// 沒有商品的訂單付款後直接是已完成。
$ok( array_map( static fn( int $id ): string => 'completed PAID' . $id, $ids ) === $now, '訂單狀態和交易序號都不變', $now );

// 3. 寄信。
$mails   = array();
$mail_ok = true;
add_filter(
	'pre_wp_mail',
	static function ( $pre, $mail ) use ( &$mails, &$mail_ok ) {
		$mails[] = $mail;
		return $mail_ok;
	},
	99,
	2
);
$both             = $rows();
$both['rejected'] = array_combine( $names, $names );
update_option( NoticeDigest::OPTION, $both, false );
// 寄不出去：清單留著、不算提醒過，再試兩次就停。
$mail_ok = false;
$next    = static function (): array {
	$ids = as_get_scheduled_actions( array( 'hook' => NoticeDigest::HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING ) );
	return array_values( array_map( static fn( $a ) => $a->get_args(), $ids ) );
};
$tries   = array();
foreach ( array( 1, 2, 3 ) as $attempt ) {
	as_unschedule_all_actions( NoticeDigest::HOOK );
	do_action( NoticeDigest::HOOK, $attempt );
	$tries[] = $next();
}
$ok( array( array( array( 2 ) ), array( array( 3 ) ), array() ) === $tries && 3 === count( $mails ), '寄失敗：再試兩次就停', $tries );
$ok( $both === $rows() && false === get_transient( 'moksafowo_notice_mailed_' . md5( 'ECPay' ) ), '寄失敗：清單還在，也沒記成提醒過', $rows() );
$mails   = array();
$mail_ok = true;
do_action( NoticeDigest::HOOK, 1 );
$html = (string) ( $mails[0]['message'] ?? '' );
$ok( 1 === count( $mails ) && get_option( 'admin_email' ) === $mails[0]['to'], '合成一封寄給站長', count( $mails ) );
$ok( str_contains( $html, 'ECPay, NewebPay, PAYUNi, Shopline Payments' ) && 4 === count( array_filter( $ids, static fn( int $id ): bool => str_contains( $html, '#' . $id . '<' ) ) ), '信裡有四家名稱和四張訂單', wp_strip_all_tags( $html ) );
$ok( array() === $rows(), '寄完清空' );
do_action( NoticeDigest::HOOK, 1 );
$ok( 1 === count( $mails ), '沒有東西就不寄' );
foreach ( $names as $name ) {
	delete_transient( 'moksafowo_notice_bad_' . md5( $name ) );
}
for ( $i = 0; $i < 3; $i++ ) {
	$each( $bad() );
}
$ok( array() === $rows(), '一天內同一家不再提醒', $rows() );

// 測試模式。
$reset();
foreach ( array( 'payuni_payment_testmode', 'shopline_payments_sandbox', 'ecpay_sandbox', 'newebpay_sandbox' ) as $mode ) {
	update_option( "moksafowo_{$mode}_enabled", 'yes' );
}
$order = wc_get_order( $ids[0] );
delete_transient( 'moksafowo_notice_late_' . $ids[0] );
NoticeDigest::late_failure( $order, 'ECPay', Ecpay::is_sandbox() );
$ok( Ecpay::is_sandbox() && array() === $rows(), '測試模式：不列入' );

$reset();
foreach ( $all as $id ) {
	delete_transient( 'moksafowo_notice_late_' . $id );
	wc_get_order( $id )->delete( true );
}
foreach ( $keep as $name => $value ) {
	null === $value ? delete_option( $name ) : update_option( $name, $value );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
