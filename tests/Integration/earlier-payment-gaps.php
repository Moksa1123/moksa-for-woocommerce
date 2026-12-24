<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：收款清單漏記前一筆，之後又付一次就不會提醒的四種情況。
 *
 * 1. 速買配刷卡由店家核對後改成已付款，再用別家付清。
 * 2. 藍新定期定額首期金額不符，再用別家付清；第 1 期通知另外送來時也不能當成付清。
 * 3. 訂單一直被佔用，背景重試到最後還是記不上，由店家核對。
 * 4. 藍新、PayNow、Shopline 只取過號，店家先改成處理中，之後才收到錢。
 *
 * 每種都確認只付一次、已退款、看不出有沒有收到錢的不會誤報。
 * 金鑰是這支測試自己編的，跑完還原；不會連到金流商。通知真的 POST 到本站，站台內部主機名稱用 MOKSAFOWO_TEST_HOST 指定（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Newebpay\Api\Helper as Newebpay;
use Moksafowo\Modules\Newebpay\Api\PeriodHandler;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\Gateways\TradeLog;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Modules\Smilepay\Api\Helper as Smilepay;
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
add_filter( 'pre_wp_mail', '__return_true' );

$key  = str_repeat( 'k', 32 );
$set  = array(
	'moksafowo_ecpay_enabled'                     => 'yes',
	'moksafowo_ecpay_sandbox_enabled'             => 'no',
	'moksafowo_newebpay_enabled'                  => 'yes',
	'moksafowo_newebpay_sandbox_enabled'          => 'no',
	'moksafowo_newebpay_merchant_id'              => 'MS1234567',
	'moksafowo_newebpay_hash_key'                 => $key,
	'moksafowo_newebpay_hash_iv'                  => str_repeat( 'i', 16 ),
	'moksafowo_paynow_enabled'                    => 'yes',
	'moksafowo_paynow_sandbox_enabled'            => 'no',
	'moksafowo_paynow_web_no'                     => 'LOCALTEST',
	'moksafowo_paynow_trade_password'             => 'LOCALTEST',
	'moksafowo_shopline_payments_enabled'         => 'yes',
	'moksafowo_shopline_payments_sandbox_enabled' => 'no',
	'moksafowo_shopline_payments_sign_key'        => $key,
	'moksafowo_smilepay_enabled'                  => 'yes',
	'moksafowo_smilepay_sandbox_enabled'          => 'no',
	'moksafowo_smilepay_mid'                      => '1234',
	'moksafowo_payuni_payment_testmode_enabled'   => 'no',
	'moksafowo_tappay_sandbox_enabled'            => 'no',
	'moksafowo_tappay_partner_key'                => 'LOCALTEST',
	'moksafowo_tappay_merchant_id'                => 'LOCALTEST',
	'moksafowo_linepay_sandboxmode_enabled'       => 'no',
);
$keep = array( PaymentReview::OPTION => get_option( PaymentReview::OPTION, null ) );
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}
// 中途當掉也要還原，否則會影響後面的測試。
register_shutdown_function(
	static function () use ( $keep ): void {
		foreach ( $keep as $name => $value ) {
			null === $value ? delete_option( $name ) : update_option( $name, $value );
		}
	}
);
delete_option( PaymentReview::OPTION );
\Moksafowo\Modules\Linepay\LinePay::load_settings();
\Moksafowo\Modules\Linepay\LinePay::$currency_scales ??= array( 'TWD' => 0 );
\Moksafowo\Modules\Linepay\LinePay::$env_status = \Moksafowo\Modules\Linepay\Constants::ENV_REAL;

$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$base = 'http://' . ( $host ? $host : 'wp' ) . '/?wc-api=';
$head = array( 'Host' => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ) );
$post = static function ( string $api, $body, array $headers = array() ) use ( $base, $head ): int {
	return (int) WpOrg\Requests\Requests::post( $base . $api, $head + $headers, $body, array( 'timeout' => 60, 'follow_redirects' => false ) )->status_code;
};

$ids   = array();
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$make  = static function ( string $gateway, array $meta = array() ) use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $gateway );
	$order->set_billing_email( 'test@example.com' );
	$order->set_total( '100' );
	foreach ( $meta as $name => $value ) {
		$order->update_meta_data( $name, $value );
	}
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
/** 先用綠界付清一筆，再改回待付款、換成別的付款方式。 */
$again = static function ( string $gateway ) use ( $make, $fresh ): int {
	$id = $make( 'moksafowo_ecpay_credit' );
	PaidOrder::complete( $fresh( $id ), "AA{$id}" );
	$fresh( $id )->update_status( 'pending' );
	$order = $fresh( $id );
	$order->set_payment_method( $gateway );
	$order->save();
	return $id;
};
$count  = static fn( int $id ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => (bool) preg_match( '/重複扣款|重複付款|charged twice|paid again|再次付款|又用交易/u', $n->content ) ) );
$listed = static function ( int $id ): bool {
	wp_cache_flush();
	return isset( get_option( PaymentReview::OPTION, array() )[ $id ]['duplicate'] );
};
/** 做一件事之後：有沒有寄重複付款的信、提到前一筆的備註多幾則、有沒有列入核對。 */
$told = static function ( int $id, callable $act, string $txn = '' ) use ( $count, $listed ): array {
	$txn = '' !== $txn ? $txn : "AA{$id}";
	delete_transient( 'moksafowo_dup_mail_' . $id );
	$has = static fn(): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => str_contains( $n->content, $txn ) ) );
	$had = $has();
	$act();
	wp_cache_flush();
	return array( false !== get_transient( 'moksafowo_dup_mail_' . $id ), $has() - $had, $listed( $id ) );
};
$none   = array( false, 0, false );
$once   = array( true, 1, true );
$booked = static fn( int $id ): array => (array) TradeLog::booked( $fresh( $id ) );
$amount_of = static function ( int $id, string $txn ) use ( $fresh ): ?float {
	$row = TradeLog::all( $fresh( $id ) )[ $txn ] ?? array();
	return isset( $row['amount'] ) ? (float) $row['amount'] : null;
};

$neweb  = static function ( int $id, string $status, string $paid_at, int $amount = 100 ) use ( $post, $fresh ): int {
	$order = $fresh( $id );
	$mtn   = (string) $order->get_meta( '_test_mtn' );
	if ( '' === $mtn ) {
		$mtn = Newebpay::generate_merchant_order_no( $id );
		Newebpay::remember_mtn( $order, $mtn );
		$order->update_meta_data( '_test_mtn', $mtn );
		$order->save();
	}
	$result = array(
		'MerchantID'      => 'MS1234567',
		'MerchantOrderNo' => $mtn,
		'TradeNo'         => "BB{$id}",
		'Amt'             => $amount,
		'PaymentType'     => 'VACC',
	);
	if ( '' !== $paid_at ) {
		$result['PayTime'] = $paid_at;
	}
	$info = Newebpay::encrypt_trade_info( array( 'Status' => $status, 'Message' => 'test', 'Result' => $result ) );
	return $post( 'moksafowo_newebpay_payment', array( 'Status' => $status, 'MerchantID' => 'MS1234567', 'TradeInfo' => $info, 'TradeSha' => Newebpay::generate_trade_sha( $info ) ) );
};
$paynow = static function ( int $id, string $tran, array $more = array() ) use ( $post ): int {
	$no   = $id . 'Rabcd';
	$pass = 'LOCALTEST' . $no . '100LOCALTEST' . $tran;
	return $post( 'moksafowo_paynow_payment', $more + array( 'OrderNo' => $no, 'TotalPrice' => '100', 'PayType' => '03', 'TranStatus' => $tran, 'BuysafeNo' => "BB{$id}", 'PassCode' => strtoupper( sha1( $pass ) ) ) );
};
$slp    = static function ( int $id, string $type, string $event, $amount = 10000 ) use ( $post, $key, $fresh ): int {
	$order = $fresh( $id );
	if ( '' === (string) $order->get_meta( Keys::SLP_REFERENCE_ID ) ) {
		$order->update_meta_data( Keys::SLP_REFERENCE_ID, 'REFTEST' . $id );
		$order->save();
	}
	$data = array( 'referenceOrderId' => 'REFTEST' . $id, 'tradeOrderId' => "BB{$id}", 'status' => 'trade.succeeded' === $type ? 'SUCCEEDED' : 'CREATED' );
	if ( 'trade.succeeded' === $type && null !== $amount ) {
		$data['paidAmount'] = array( 'value' => $amount );
	}
	$body = (string) wp_json_encode( array( 'id' => "evt-{$event}-{$id}", 'type' => $type, 'data' => $data ) );
	$time = (string) (int) ( microtime( true ) * 1000 );
	return $post( 'moksafowo_shopline_payments', $body, array( 'Content-Type' => 'application/json', 'timestamp' => $time, 'sign' => hash_hmac( 'sha256', $time . '.' . $body, $key ) ) );
};

// 每家：付款方式、取號、付款失敗、付款成功。
$cases = array(
	'藍新'       => array( 'moksafowo_newebpay_atm', static fn( int $id ) => $neweb( $id, 'SUCCESS', '' ), static fn( int $id ) => $neweb( $id, 'TRA10001', '' ), static fn( int $id, string $n ) => $neweb( $id, 'SUCCESS', '2026-01-01 10:00:00' ) ),
	'PayNow'   => array( 'moksafowo_paynow_atm', static fn( int $id ) => $paynow( $id, '', array( 'ATMNo' => '123456' ) ), static fn( int $id ) => $paynow( $id, '', array( 'ErrDesc' => 'fail' ) ), static fn( int $id, string $n ) => $paynow( $id, 'S' ) ),
	'Shopline' => array( 'moksafowo_shopline_payments', static fn( int $id ) => $slp( $id, 'session.created', 'new' ), static fn( int $id ) => $slp( $id, 'trade.failed', 'bad' ), static fn( int $id, string $n ) => $slp( $id, 'trade.succeeded', "ok{$n}" ) ),
);

// 1. 速買配刷卡：授權結果無法自動驗證，店家改成已付款才算確認過。
$card = static function ( int $id, string $txn ) use ( $base, $head, $fresh ): int {
	$url  = Smilepay::keyed_roturl( $base . 'moksafowo_smilepay_credit_roturl', $fresh( $id ), 'credit' );
	$data = array( 'Classif' => 'A', 'Response_id' => '1', 'Data_id' => $id, 'Amount' => '100', 'Smseid' => $txn, 'Mid_smilepay' => Smilepay::calc_mid_smilepay( '1234', '100', $txn ), 'Process_date' => '2026/12/23', 'Process_time' => '10:00:00' );
	return (int) WpOrg\Requests\Requests::post( $url, $head, $data, array( 'timeout' => 60, 'follow_redirects' => false ) )->status_code;
};
/** 改回待付款，再用綠界付清。 */
$repay = static function ( int $id ) use ( $fresh ): void {
	$fresh( $id )->update_status( 'pending' );
	$order = $fresh( $id );
	$order->set_payment_method( 'moksafowo_ecpay_credit' );
	$order->save();
	PaidOrder::complete( $fresh( $id ), "CC{$id}" );
};
foreach ( array( 'processing', 'completed' ) as $to ) {
	$id = $make( 'moksafowo_smilepay_credit' );
	$card( $id, "AA{$id}" );
	$ok( $fresh( $id )->has_status( 'on-hold' ) && "AA{$id}" === $fresh( $id )->get_transaction_id() && ! $booked( $id ), "速買配刷卡授權：保留，還不算收到（{$to}）", array( $fresh( $id )->get_status(), $booked( $id ) ) );
	$got = $told( $id, static fn() => $fresh( $id )->update_status( $to ) );
	$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ) && array( "AA{$id}" ) === $booked( $id ), "速買配店家核對後改成 {$to}：不提醒，記下這筆", array( $got, $booked( $id ) ) );
	$got = $told( $id, static fn() => $card( $id, "AA{$id}" ) );
	$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ), '速買配同一筆授權結果再來：不提醒', $got );
	$got = $told( $id, static fn() => $repay( $id ) );
	$ok( $once === $got && 100.0 === $amount_of( $id, "AA{$id}" ), '速買配核對過，又用別家付清：提醒一次', array( $got, $amount_of( $id, "AA{$id}" ) ) );
}
$id = $make( 'moksafowo_smilepay_credit' );
$card( $id, "AA{$id}" );
$got = $told( $id, static fn() => $repay( $id ) );
$ok( $none === $got && array( "CC{$id}" ) === $booked( $id ), '速買配刷卡沒核對過就改用別家付清：看不出有沒有扣款，不提醒', array( $got, $booked( $id ) ) );
$id = $make( 'moksafowo_smilepay_credit' );
$card( $id, "AA{$id}" );
$fresh( $id )->update_status( 'processing' );
wc_create_refund( array( 'order_id' => $id, 'amount' => 100 ) );
$got = $told( $id, static fn() => $repay( $id ) );
$ok( $none === $got, '速買配核對過、已全額退款，又用別家付清：不提醒', $got );
$id = $make( 'moksafowo_smilepay_atm' );
$fresh( $id )->update_status( 'on-hold' );
$got = $told(
	$id,
	static function () use ( $fresh, $id, $repay ): void {
		$fresh( $id )->update_status( 'processing' );
		$repay( $id );
	}
);
$ok( $none === $got, '速買配 ATM 沒收到繳費通知、店家自己改成處理中，又用別家付清：不提醒', $got );

// 2. 藍新定期定額首期。
$call = static function ( string $method, int $id, array $result ) use ( $fresh ): void {
	$plain = wp_json_encode( array( 'Status' => 'SUCCESS', 'Message' => 'test', 'Result' => array( 'Status' => 1, 'AlreadyTimes' => 1 ) ) );
	$pad   = 32 - ( strlen( $plain ) % 32 );
	$info  = bin2hex( openssl_encrypt( $plain . str_repeat( chr( $pad ), $pad ), 'aes-256-cbc', Newebpay::hash_key(), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, Newebpay::hash_iv() ) );
	$reply = static fn() => array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => wp_json_encode( array( 'period' => $info ) ) );
	add_filter( 'pre_http_request', $reply, PHP_INT_MAX );
	( new ReflectionMethod( PeriodHandler::class, $method ) )->invoke( null, $fresh( $id ), array( 'Status' => 'SUCCESS', 'Message' => 'test', 'Result' => $result + array( 'RespondCode' => '00', 'MerchantOrderNo' => "M{$id}", 'PeriodNo' => "P{$id}" ) ) );
	remove_filter( 'pre_http_request', $reply, PHP_INT_MAX );
};
$create = static fn( int $id, int $amount ) => $call( 'apply_creation', $id, array( 'TradeNo' => "AA{$id}", 'PeriodAmt' => $amount, 'AuthTimes' => 12, 'AuthTime' => '20260101100000', 'CardNo' => '400022******1111' ) );
$first  = static fn( int $id, int $amount, string $txn ) => $call( 'apply_period', $id, array( 'TradeNo' => $txn, 'AuthAmt' => $amount, 'AlreadyTimes' => 1, 'TotalTimes' => 12, 'OrderNo' => "M{$id}_1", 'AuthDate' => '2026-01-01 10:00:00' ) );
$notes  = static fn( int $id ): int => count( wc_get_order_notes( array( 'order_id' => $id ) ) );
$period = 'moksafowo_newebpay_credit_period';
foreach ( array( '同一個交易編號' => 'AA', '另一個交易編號' => 'DD' ) as $how => $prefix ) {
	$id = $make( $period );
	$create( $id, 70 );
	$ok( $fresh( $id )->has_status( 'on-hold' ) && array( "AA{$id}" ) === $booked( $id ) && 70.0 === $amount_of( $id, "AA{$id}" ), '藍新首期金額不符：保留，記下這筆和實收金額', array( $fresh( $id )->get_status(), $booked( $id ), $amount_of( $id, "AA{$id}" ) ) );
	$had = $notes( $id );
	$create( $id, 70 );
	$ok( $had === $notes( $id ) && $fresh( $id )->has_status( 'on-hold' ), '藍新首期金額不符的通知重送：什麼都不變', array( $had, $notes( $id ) ) );
	$got = $told( $id, static fn() => $first( $id, 70, $prefix . $id ) );
	$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ) && $fresh( $id )->has_status( 'on-hold' ), "藍新首期金額不符，再來第 1 期通知（{$how}）：還是等店家核對，不提醒重複付款", array( $got, $fresh( $id )->get_status() ) );
	$got = $told( $id, static fn() => $fresh( $id )->update_status( 'processing' ) );
	$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ), '藍新首期金額不符，店家核對後改成處理中：不提醒', $got );
	$got = $told( $id, static fn() => $repay( $id ) );
	$ok( $once === $got, '藍新首期金額不符，又用別家付清：提醒一次', $got );
}
$id = $make( $period );
$first( $id, 70, "AA{$id}" );
$ok( ! $fresh( $id )->is_paid() && $fresh( $id )->has_status( 'on-hold' ), '藍新只收到第 1 期通知、金額不符：不能當成付清', array( $fresh( $id )->get_status(), $booked( $id ), $amount_of( $id, "AA{$id}" ) ) );
foreach ( array( '先建立通知' => true, '只有第 1 期通知' => false ) as $how => $both ) {
	$id  = $make( $period );
	$got = $told(
		$id,
		static function () use ( $both, $create, $first, $id ): void {
			$both && $create( $id, 100 );
			$first( $id, 100, "AA{$id}" );
			$first( $id, 100, "AA{$id}" );
		}
	);
	$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ) && $fresh( $id )->is_paid() && array( "AA{$id}" ) === $booked( $id ), "藍新首期金額相符（{$how}）：照常付清一次", array( $got, $fresh( $id )->get_status(), $booked( $id ) ) );
}

// 3. 訂單一直被佔用，背景重試到最後還是記不上。
$stuck = static function ( int $id ) use ( $fresh ): void {
	Lock::acquire( "moksafowo_paid_{$id}", 120 );
	PaidOrder::retry( $id, "AA{$id}", $fresh( $id )->get_payment_method(), 6 );
	Lock::release( "moksafowo_paid_{$id}" );
};
$id    = $make( 'moksafowo_payuni_credit' );
$got   = $told( $id, static fn() => $stuck( $id ) );
$ok( ! $got[0] && 1 === $got[1] && ! $got[2] && ! $fresh( $id )->is_paid() && isset( TradeLog::all( $fresh( $id ) )[ "AA{$id}" ] ) && ! $booked( $id ), '重試到最後記不上：列入核對，記下這筆，還不算入帳', array( $got, TradeLog::all( $fresh( $id ) ) ) );
$got = $told( $id, static fn() => $fresh( $id )->update_status( 'processing' ) );
$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ), '重試記不上，店家核對後改成處理中：不提醒', $got );
$got = $told( $id, static fn() => $repay( $id ) );
$ok( $once === $got, '重試記不上、店家核對過，又用別家付清：提醒一次', $got );
$id = $make( 'moksafowo_payuni_credit' );
$stuck( $id );
$got = $told( $id, static fn() => PaidOrder::complete( $fresh( $id ), "AA{$id}" ) );
$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ) && $fresh( $id )->is_paid() && array( "AA{$id}" ) === $booked( $id ), '重試記不上，同一筆後來還是入帳了：照常付清，不提醒', array( $got, $booked( $id ) ) );
$id = $make( 'moksafowo_payuni_credit' );
$fresh( $id )->update_status( 'cancelled' );
PaidOrder::retry( $id, "AA{$id}", 'moksafowo_payuni_credit', 1 );
$got = $told( $id, static fn() => $repay( $id ) );
$ok( $once === $got, '取消後重試才補到的付款列入核對，又用別家付清：提醒一次', $got );

// 訂單的交易編號還是前一筆，後一筆沒能入帳只列入核對：店家改成處理中時，前一筆退完了就不能反過來要店家退後一筆。
$late = array(
	'訂單已取消，背景補記' => static function ( int $id ) use ( $fresh ): void {
		$fresh( $id )->update_status( 'cancelled' );
		PaidOrder::retry( $id, "BB{$id}", 'moksafowo_payuni_credit', 1 );
	},
	'等待付款，重試到最後' => static function ( int $id ) use ( $fresh ): void {
		$fresh( $id )->update_status( 'pending' );
		Lock::acquire( "moksafowo_paid_{$id}", 120 );
		PaidOrder::retry( $id, "BB{$id}", 'moksafowo_payuni_credit', 6 );
		Lock::release( "moksafowo_paid_{$id}" );
	},
);
foreach ( $late as $how => $arrive ) {
	foreach ( array( '退完' => 100, '沒退' => 0, '只退 30 元' => 30 ) as $refunded => $amount ) {
		$id = $make( 'moksafowo_payuni_credit' );
		PaidOrder::complete( $fresh( $id ), "AA{$id}" );
		if ( $amount ) {
			wc_create_refund( array( 'order_id' => $id, 'amount' => $amount ) );
		}
		$arrive( $id );
		$list = array_map( 'strval', array_keys( TradeLog::all( $fresh( $id ) ) ) );
		$ok( array( "AA{$id}", "BB{$id}" ) === $list && "AA{$id}" === $fresh( $id )->get_transaction_id(), "{$how}、前一筆{$refunded}：後一筆只列入核對並記下", array( $list, $fresh( $id )->get_transaction_id(), $fresh( $id )->get_status() ) );
		$got  = $told( $id, static fn() => $fresh( $id )->update_status( 'processing' ), "BB{$id}" );
		$want = 100 === $amount ? ! $got[0] && 0 === $got[1] && ! $got[2] : $once === $got;
		$ok( $want, "{$how}、前一筆{$refunded}，店家改成處理中：" . ( 100 === $amount ? '不提醒' : '提醒一次' ), $got );
	}
}

// 前一筆退完、訂單編號還是它，之後又收到兩筆都沒能入帳：兩筆都要列入核對、都記下，不寄重複付款信（看不出店家要留哪一筆）。
foreach ( $late as $how => $arrive ) {
	$id = $make( 'moksafowo_payuni_credit' );
	PaidOrder::complete( $fresh( $id ), "AA{$id}" );
	wc_create_refund( array( 'order_id' => $id, 'amount' => 100 ) );
	$arrive( $id );
	if ( str_contains( $how, '取消' ) ) {
		PaidOrder::retry( $id, "CC{$id}", 'moksafowo_payuni_credit', 1 );
	} else {
		Lock::acquire( "moksafowo_paid_{$id}", 120 );
		PaidOrder::retry( $id, "CC{$id}", 'moksafowo_payuni_credit', 6 );
		Lock::release( "moksafowo_paid_{$id}" );
	}
	$list   = array_map( 'strval', array_keys( TradeLog::all( $fresh( $id ) ) ) );
	$review = (string) wp_json_encode( get_option( PaymentReview::OPTION, array() )[ $id ] ?? array() );
	$ok( array( "AA{$id}", "BB{$id}", "CC{$id}" ) === $list && "AA{$id}" === $fresh( $id )->get_transaction_id(), "{$how}、前一筆退完又來兩筆：三筆都記下，訂單編號不變", array( $list, $fresh( $id )->get_transaction_id() ) );
	$ok( str_contains( $review, "BB{$id}" ) && str_contains( $review, "CC{$id}" ), "{$how}、前一筆退完又來兩筆：核對清單兩筆都在", $review );
	$got = $told( $id, static fn() => $fresh( $id )->update_status( 'processing' ), "BB{$id}" );
	$ok( ! $got[0] && ! $got[2], "{$how}、前一筆退完又來兩筆，店家改成處理中：不寄重複付款信", $got );
}

// 4. 只取過號，店家先改成處理中，之後才收到錢，前面沒有別筆。
foreach ( $cases as $who => list( $gateway, $number, $failed, $paid ) ) {
	$id  = $make( $gateway );
	$got = $told(
		$id,
		static function () use ( $number, $fresh, $paid, $id ): void {
			$number( $id );
			$fresh( $id )->update_status( 'processing' );
			$paid( $id, '1' );
			$paid( $id, '2' );
		},
		"BB{$id}"
	);
	$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ) && array( "BB{$id}" ) === $booked( $id ) && 100.0 === $amount_of( $id, "BB{$id}" ), "{$who}先改處理中才收到錢：不提醒，記下這筆", array( $got, $booked( $id ) ) );
	$got = $told( $id, static fn() => $repay( $id ), "BB{$id}" );
	$ok( $once === $got, "{$who}先改處理中才收到錢，又用別家付清：提醒一次", $got );

	$id = $make( $gateway );
	$number( $id );
	$fresh( $id )->update_status( 'processing' );
	$got = $told( $id, static fn() => $repay( $id ), "BB{$id}" );
	$ok( $none === $got, "{$who}只取號、一直沒收到錢，店家改成處理中後用別家付清：不提醒", $got );

	// 收到通知前就開過退款單：看不出退的是不是這筆，清單維持原樣。
	$id = $make( $gateway );
	$number( $id );
	$fresh( $id )->update_status( 'processing' );
	wc_create_refund( array( 'order_id' => $id, 'amount' => 30 ) );
	$paid( $id, '1' );
	$ok( ! $booked( $id ), "{$who}收到通知前已經有退款單：不記", $booked( $id ) );
}

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
