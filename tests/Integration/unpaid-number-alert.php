<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：訂單先付清一筆、改回待付款後又向別家取號，交易編號已經換成還沒收錢的那筆。
 *
 * 1. 藍新、PayNow、Shopline：取號、付款失敗後店家手動改成處理中，不能說付了兩次；那筆真的付款成功才提醒，而且只提醒一次。
 * 2. 只付一次的訂單，取號後付清，沒有任何重複付款的提醒。
 * 3. 收到錢或授權成功後才寫交易編號的（速買配刷卡、Shopline 沒附金額的成功通知），照舊提醒。
 * 4. LINE Pay、TapPay 續扣有記進收款清單。
 * 5. 沒有收款清單的舊訂單切換狀態：不提醒，也不改清單；成功通知重送：不提醒，補記這一筆。
 * 6. 藍新定期定額金額不符、訂閱已取消還扣到款：記進收款清單，同一筆通知再來不變（要啟用 WPSubscription 或 WooCommerce Subscriptions，沒有就略過）。
 * 7. 取號或失敗的是一筆，後來付成功的是另一筆：只收過一次就不提醒；兩筆都收到、或看不出前一筆有沒有付的，照舊提醒。
 * 8. 同上，但改成處理中之後訂單金額改過：不說付了兩次，要提醒金額不符一次；沒附金額的通知不誤報，付清後才改金額的重送也不誤報。
 *
 * 金鑰是這支測試自己編的，跑完還原；不會連到金流商。通知真的 POST 到本站，站台內部主機名稱用 MOKSAFOWO_TEST_HOST 指定（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\Linepay\SubscriptionRenewal as LinepayRenewal;
use Moksafowo\Modules\Newebpay\Api\Helper as Newebpay;
use Moksafowo\Modules\Newebpay\Api\PeriodHandler;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\Gateways\TradeLog;
use Moksafowo\Modules\Tappay\SubscriptionRenewal as TappayRenewal;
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
	'moksafowo_smilepay_sandbox_enabled'          => 'no',
	'moksafowo_tappay_sandbox_enabled'            => 'no',
	'moksafowo_tappay_partner_key'                => 'LOCALTEST',
	'moksafowo_tappay_merchant_id'                => 'LOCALTEST',
	'moksafowo_linepay_sandboxmode_enabled'       => 'no',
	'woocommerce_price_num_decimals'              => '2',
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

$which = 'BB'; // 通知裡是哪一筆交易.
$neweb  = static function ( int $id, string $status, string $paid_at, int $amount = 100 ) use ( $post, $fresh, &$which ): int {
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
		'TradeNo'         => $which . $id,
		'Amt'             => $amount,
		'PaymentType'     => 'VACC',
	);
	if ( '' !== $paid_at ) {
		$result['PayTime'] = $paid_at;
	}
	$info = Newebpay::encrypt_trade_info( array( 'Status' => $status, 'Message' => 'test', 'Result' => $result ) );
	return $post( 'moksafowo_newebpay_payment', array( 'Status' => $status, 'MerchantID' => 'MS1234567', 'TradeInfo' => $info, 'TradeSha' => Newebpay::generate_trade_sha( $info ) ) );
};
$paynow = static function ( int $id, string $tran, array $more = array(), int $amount = 100 ) use ( $post, &$which ): int {
	$no   = $id . 'Rabcd';
	$pass = 'LOCALTEST' . $no . $amount . 'LOCALTEST' . $tran;
	return $post( 'moksafowo_paynow_payment', $more + array( 'OrderNo' => $no, 'TotalPrice' => (string) $amount, 'PayType' => '03', 'TranStatus' => $tran, 'BuysafeNo' => $which . $id, 'PassCode' => strtoupper( sha1( $pass ) ) ) );
};
$slp    = static function ( int $id, string $type, string $event, $amount = 10000, array $more = array() ) use ( $post, $key, $fresh, &$which ): int {
	$order = $fresh( $id );
	if ( '' === (string) $order->get_meta( Keys::SLP_REFERENCE_ID ) ) {
		$order->update_meta_data( Keys::SLP_REFERENCE_ID, 'REFTEST' . $id );
		$order->save();
	}
	$data = array( 'referenceOrderId' => 'REFTEST' . $id, 'tradeOrderId' => $which . $id, 'status' => 'trade.succeeded' === $type ? 'SUCCEEDED' : 'CREATED' );
	if ( 'trade.succeeded' === $type && null !== $amount ) {
		$data['paidAmount'] = array( 'value' => $amount );
	}
	$data = $more + $data;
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
foreach ( $cases as $who => list( $gateway, $number, $failed, $paid ) ) {
	foreach ( array( '取號' => $number, '付款失敗' => $failed ) as $how => $notice ) {
		$id   = $again( $gateway );
		$code = $notice( $id );
		$ok( 200 === $code && "BB{$id}" === $fresh( $id )->get_transaction_id() && ! $fresh( $id )->is_paid(), "{$who}{$how}：交易編號換成還沒收錢的那筆", array( $code, $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id() ) );
		$got = $told( $id, static fn() => $fresh( $id )->update_status( 'processing' ) );
		$ok( $none === $got && $fresh( $id )->is_paid(), "{$who}{$how}後店家改成處理中：不說付了兩次", $got );
		$got = $told( $id, static fn() => $paid( $id, '1' ) );
		$ok( $once === $got && array( "AA{$id}", "BB{$id}" ) === $booked( $id ), "{$who}{$how}、改成處理中，之後真的付款成功：提醒一次", array( $got, $booked( $id ) ) );
		$log = $fresh( $id )->get_meta( Keys::PAID_TRADES );
		$ok( 100.0 === (float) ( $log['detail'][ "BB{$id}" ]['amount'] ?? 0 ), "{$who}{$how}：後來收到的金額有記下", $log );
		$got = $told( $id, static fn() => array( $paid( $id, '1' ), $paid( $id, '2' ) ) );
		$ok( array( false, 0, true ) === $got && array( "AA{$id}", "BB{$id}" ) === $booked( $id ), "{$who}{$how}：成功通知重送，不再提醒", $got );
	}
	// 前一筆已全額退款：不提醒。
	$id = $again( $gateway );
	wc_create_refund( array( 'order_id' => $id, 'amount' => 100 ) );
	$fresh( $id )->update_status( 'pending' );
	$number( $id );
	$got = $told(
		$id,
		static function () use ( $fresh, $id, $paid ): void {
			$fresh( $id )->update_status( 'processing' );
			$paid( $id, '1' );
		}
	);
	$ok( $none === $got, "{$who}：前一筆已全額退款，改成處理中後才付款成功，不提醒", $got );
	// 正常順序：取號後付款成功。
	$id = $again( $gateway );
	$number( $id );
	$got = $told( $id, static fn() => $paid( $id, '1' ) );
	$ok( $once === $got && $fresh( $id )->is_paid(), "{$who}：取號後直接付款成功，前一筆沒退，提醒一次", $got );

	// 2. 只付一次。
	foreach ( array( '取號後付清' => false, '取號、店家先改成處理中、之後付清' => true ) as $how => $manual ) {
		$id  = $make( $gateway );
		$got = $told(
			$id,
			static function () use ( $fresh, $id, $number, $paid, $manual ): void {
				$number( $id );
				if ( $manual ) {
					$fresh( $id )->update_status( 'processing' );
				}
				$paid( $id, '1' );
				$paid( $id, '2' );
			}
		);
		$ok( $none === $got && 0 === $count( $id ) && $fresh( $id )->is_paid(), "{$who}只付一次、{$how}：沒有重複付款的備註、信、核對", $got );
	}

	// 7. 取號或失敗的是一筆，後來付成功的是另一筆。
	foreach ( array( '取號' => $number, '付款失敗' => $failed ) as $how => $notice ) {
		$id = $make( $gateway );
		$notice( $id );
		$fresh( $id )->update_status( 'processing' );
		$which = 'DD';
		$got   = $told( $id, static fn() => array( $paid( $id, 'd1' ), $paid( $id, 'd2' ) ), "BB{$id}" );
		$log   = $fresh( $id )->get_meta( Keys::PAID_TRADES );
		$ok( $none === $got && 0 === $count( $id ), "{$who}{$how}、改成處理中，另一筆付款成功：只收過一次，不提醒", $got );
		$ok( "DD{$id}" === $fresh( $id )->get_transaction_id() && array( "DD{$id}" ) === $booked( $id ) && 100.0 === (float) ( $log['detail'][ "DD{$id}" ]['amount'] ?? 0 ), "{$who}{$how}、改成處理中，另一筆付款成功：記的是收到錢的那筆", array( $fresh( $id )->get_transaction_id(), $log ) );
		$which = 'BB';
		$got   = $told( $id, static fn() => $paid( $id, 'late' ), "BB{$id}" );
		$ok( $once === $got && "DD{$id}" === $fresh( $id )->get_transaction_id(), "{$who}{$how}：原本取號那筆之後也付成功，真的收兩次，提醒一次", array( $got, $fresh( $id )->get_transaction_id() ) );
	}
	$id = $again( $gateway );
	$number( $id );
	$fresh( $id )->update_status( 'processing' );
	$which = 'DD';
	$got   = $told( $id, static fn() => $paid( $id, 'd1' ) );
	$ok( $once === $got && array( "AA{$id}", "DD{$id}" ) === $booked( $id ), "{$who}：更早有一筆沒退，取號後另一筆付款成功，提醒那一筆", array( $got, $booked( $id ) ) );
	$which = 'BB';
	// 沒有收款清單、確實付過的舊訂單，又收到另一筆：一定要提醒。
	foreach ( array( '有付款紀錄' => true, '看不出有沒有付' => false ) as $how => $proof ) {
		$id    = $make( $gateway );
		$order = $fresh( $id );
		$order->set_transaction_id( "BB{$id}" );
		$order->set_date_paid( time() );
		$order->set_status( 'processing' );
		if ( $proof ) {
			foreach ( array( Keys::NEWEBPAY_TRADE_NO => "BB{$id}", Keys::NEWEBPAY_PAY_TIME => '2026-01-01 09:00:00', Keys::PAYNOW_BUYSAFE_NO => "BB{$id}", Keys::PAYNOW_TRAN_STATUS => 'S', Keys::SLP_TRADE_ORDER_ID => "BB{$id}", Keys::SLP_STATUS => 'SUCCEEDED' ) as $name => $value ) {
				$order->update_meta_data( $name, $value );
			}
		}
		$order->save();
		$which = 'DD';
		$got   = $told( $id, static fn() => $paid( $id, 'd1' ), "BB{$id}" );
		$which = 'BB';
		$ok( $once === $got && "BB{$id}" === $fresh( $id )->get_transaction_id(), "{$who}：舊訂單（{$how}）又收到另一筆，照舊提醒", array( $got, $fresh( $id )->get_transaction_id() ) );
	}

	// 5. 沒有收款清單的舊訂單。
	$id    = $make( $gateway );
	$order = $fresh( $id );
	$order->set_transaction_id( "BB{$id}" );
	$order->set_date_paid( time() );
	$order->set_status( 'processing' );
	if ( '藍新' === $who ) {
		$order->update_meta_data( Keys::NEWEBPAY_TRADE_NO, "BB{$id}" );
		$order->update_meta_data( Keys::NEWEBPAY_PAY_TIME, '2026-01-01 10:00:00' );
	}
	$order->save();
	$got = $told(
		$id,
		static function () use ( $fresh, $id ): void {
			foreach ( array( 'on-hold', 'processing', 'completed', 'pending', 'processing' ) as $status ) {
				$fresh( $id )->update_status( $status );
			}
		},
		"BB{$id}"
	);
	$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ) && null === TradeLog::booked( $fresh( $id ) ), "{$who}：沒有收款清單的舊訂單切換狀態，不提醒、不改清單", array( $got, TradeLog::booked( $fresh( $id ) ) ) );
	$got = $told( $id, static fn() => array( $paid( $id, '1' ), $paid( $id, '2' ) ), "BB{$id}" );
	$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ) && array( "BB{$id}" ) === $booked( $id ), "{$who}：沒有收款清單的舊訂單，成功通知重送，不提醒、只補記這一筆", array( $got, $booked( $id ) ) );
}

// 8. 改成處理中之後，訂單金額改過。
$total  = static function ( int $id, string $amount ) use ( $fresh ): void {
	$order = $fresh( $id );
	$order->set_total( $amount );
	$order->save();
};
$differ = static function ( int $id ) use ( $fresh ): array {
	$notes = array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => (bool) preg_match( '/but an amount of|金額卻是/u', $n->content ) );
	return array( count( $notes ), (string) $fresh( $id )->get_meta( Keys::AMOUNT_MISMATCH_ALERTED ) );
};
foreach ( $cases as $who => list( $gateway, $number, $failed, $paid ) ) {
	foreach ( array( '取號' => $number, '付款失敗' => $failed ) as $how => $notice ) {
		foreach ( array( '另一筆' => 'DD', '同一筆' => 'BB' ) as $trade => $prefix ) {
			foreach ( array( '改高' => '120', '改低' => '80' ) as $way => $new ) {
				$id = $make( $gateway );
				$notice( $id );
				$fresh( $id )->update_status( 'processing' );
				$total( $id, $new );
				$which = $prefix;
				$got   = $told( $id, static fn() => array( $paid( $id, 'm1' ), $paid( $id, 'm2' ) ), 'DD' === $prefix ? "BB{$id}" : "AA{$id}" );
				$which = 'BB';
				$log   = $fresh( $id )->get_meta( Keys::PAID_TRADES );
				$seen  = $differ( $id );
				$ok( array( 1, "{$prefix}{$id}:100" ) === $seen, "{$who}{$how}、處理中、金額{$way}，{$trade}付成功：提醒金額不符一次", $seen );
				$ok( ! $got[0] && 0 === $count( $id ) && "{$prefix}{$id}" === $fresh( $id )->get_transaction_id() && $fresh( $id )->has_status( 'processing' ) && 100.0 === (float) ( $log['detail'][ "{$prefix}{$id}" ]['amount'] ?? 0 ), "{$who}{$how}、處理中、金額{$way}，{$trade}付成功：不說付了兩次，記的是收到錢的那筆", array( $got, $fresh( $id )->get_transaction_id(), $log ) );
			}
		}
	}
}
foreach ( array( 'PayNow', 'Shopline' ) as $who ) {
	list( $gateway, $number, , $paid ) = $cases[ $who ];
	$id = $make( $gateway );
	$number( $id );
	$fresh( $id )->update_status( 'processing' );
	$which = 'DD';
	$paid( $id, 'n1' );
	$total( $id, '80' );
	$paid( $id, 'n2' );
	$which = 'BB';
	$ok( array( 0, '' ) === $differ( $id ), "{$who}：金額相符付清之後才改訂單金額，通知重送不誤報", $differ( $id ) );
}
$id    = $make( 'moksafowo_paynow_atm' );
$which = 'DD';
$paynow( $id, '', array( 'ATMNo' => '123456' ), 101 );
$total( $id, '100.4' );
$fresh( $id )->update_status( 'processing' );
$paynow( $id, 'S', array(), 101 );
$ok( array( 0, '' ) === $differ( $id ) && 100.4 === (float) $fresh( $id )->get_total() && 'DD' . $id === $fresh( $id )->get_transaction_id(), 'PayNow：訂單有小數、收的是進位後的金額，不誤報', $differ( $id ) );
$id    = $make( 'moksafowo_shopline_payments' );
$which = 'BB';
$slp( $id, 'session.created', 'new' );
$fresh( $id )->update_status( 'processing' );
$total( $id, '120' );
$which = 'DD';
$slp( $id, 'trade.succeeded', 'none', null );
$ok( array( 0, '' ) === $differ( $id ), 'Shopline：成功通知沒附金額，不誤報金額不符', $differ( $id ) );
$slp( $id, 'trade.succeeded', 'later' );
$slp( $id, 'trade.succeeded', 'again' );
$which = 'BB';
$ok( array( 1, "DD{$id}:100" ) === $differ( $id ), 'Shopline：後面的通知附了金額又不符，提醒一次', $differ( $id ) );
$id = $make( 'moksafowo_shopline_payments' );
$slp( $id, 'session.created', 'new' );
$total( $id, '0' );
$fresh( $id )->update_status( 'processing' );
$which = 'DD';
$slp( $id, 'trade.succeeded', 'bind', 100, array( 'payment' => array( 'paymentBehavior' => 'CardBind' ) ) );
$which = 'BB';
$ok( array( 0, '' ) === $differ( $id ), 'Shopline：0 元訂單以 1 元驗卡，不誤報金額不符', $differ( $id ) );

// 藍新：取號一筆，另一筆付款成功但金額不同；超商取貨付款的那筆取貨時還會收錢，另一筆付款成功要提醒。
$id = $make( 'moksafowo_newebpay_atm' );
$neweb( $id, 'SUCCESS', '' );
$fresh( $id )->update_status( 'processing' );
$which = 'DD';
$got   = $told( $id, static fn() => $neweb( $id, 'SUCCESS', '2026-01-01 10:00:00', 70 ), "BB{$id}" );
$log   = $fresh( $id )->get_meta( Keys::PAID_TRADES );
$ok( $none === $got && "DD{$id}" === $fresh( $id )->get_transaction_id() && 70.0 === (float) ( $log['detail'][ "DD{$id}" ]['amount'] ?? 0 ), '藍新：取號後另一筆付款成功、金額不同，不說付了兩次，記實收金額', array( $got, $fresh( $id )->get_transaction_id(), $log ) );
$id    = $make( 'moksafowo_newebpay_atm' );
$order = $fresh( $id );
$order->set_transaction_id( "BB{$id}" );
$order->update_meta_data( Keys::NEWEBPAY_TRADE_NO, "BB{$id}" );
$order->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, 'CVSCOM' );
$order->set_status( 'processing' );
$order->save();
$got   = $told( $id, static fn() => $neweb( $id, 'SUCCESS', '2026-01-01 10:00:00' ), "BB{$id}" );
$which = 'BB';
$ok( $once === $got, '藍新：超商取貨付款的訂單又收到另一筆付款，照舊提醒', $got );

// 藍新：改成處理中之後，付款成功但金額不同，前一筆也要提醒。
$id = $again( 'moksafowo_newebpay_atm' );
$neweb( $id, 'SUCCESS', '' );
$fresh( $id )->update_status( 'processing' );
$got = $told( $id, static fn() => $neweb( $id, 'SUCCESS', '2026-01-01 10:00:00', 70 ) );
$log = $fresh( $id )->get_meta( Keys::PAID_TRADES );
$ok( $once === $got && 70.0 === (float) ( $log['detail'][ "BB{$id}" ]['amount'] ?? 0 ), '藍新：改成處理中後收到金額不同的付款，前一筆照樣提醒，記的是實收金額', array( $got, $log ) );

// 3. 照舊提醒的。
$id    = $again( 'moksafowo_smilepay_credit' );
$order = $fresh( $id );
$order->set_transaction_id( "BB{$id}" );
$order->update_status( 'on-hold' );
$got = $told( $id, static fn() => $fresh( $id )->update_status( 'processing' ) );
$ok( $once === $got, '速買配刷卡由店家核對後改成處理中：提醒', $got );
$id = $again( 'moksafowo_shopline_payments' );
$slp( $id, 'trade.succeeded', 'noamount', null );
$ok( $fresh( $id )->has_status( 'on-hold' ), 'Shopline 成功通知沒附金額：轉保留', $fresh( $id )->get_status() );
$got = $told( $id, static fn() => $fresh( $id )->update_status( 'processing' ) );
$ok( $once === $got, 'Shopline 沒附金額、店家核對後改成處理中：提醒', $got );
$id = $make( 'moksafowo_shopline_payments' );
$slp( $id, 'trade.succeeded', 'noamount', null );
$got = $told( $id, static fn() => $slp( $id, 'trade.succeeded', 'withamount' ) );
$log = $fresh( $id )->get_meta( Keys::PAID_TRADES );
$ok( $none === $got && $fresh( $id )->is_paid() && 100.0 === (float) ( $log['detail'][ "BB{$id}" ]['amount'] ?? 0 ), 'Shopline 先沒附金額、後面的通知有附：照常付清', array( $got, $fresh( $id )->get_status(), $log ) );

// 4. 續扣。
$charge = array(
	'LINE Pay' => array(
		'moksafowo-linepay',
		static function ( int $id ) use ( $fresh ): void {
			( new ReflectionMethod( LinepayRenewal::class, 'complete' ) )->invoke( null, $fresh( $id ), "BB{$id}" );
		},
	),
	'TapPay'   => array(
		'moksafowo_tappay_credit',
		static function ( int $id ) use ( $fresh ): void {
			$reply = static fn() => array(
				'headers'  => array(),
				'cookies'  => array(),
				'filename' => null,
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'body'     => wp_json_encode( array( 'status' => 0, 'msg' => 'Success', 'rec_trade_id' => "BB{$id}" ) ),
			);
			add_filter( 'pre_http_request', $reply, PHP_INT_MAX );
			$order = $fresh( $id );
			$order->update_meta_data( Keys::TAPPAY_CARD_KEY, 'k' );
			$order->update_meta_data( Keys::TAPPAY_CARD_TOKEN, 't' );
			$order->save();
			TappayRenewal::charge( 100, $fresh( $id ) );
			remove_filter( 'pre_http_request', $reply, PHP_INT_MAX );
		},
	),
);
foreach ( $charge as $who => list( $gateway, $run ) ) {
	$id  = $again( $gateway );
	$got = $told( $id, static fn() => $run( $id ) );
	$ok( $once === $got && $fresh( $id )->is_paid() && array( "AA{$id}", "BB{$id}" ) === $booked( $id ), "{$who} 續扣：前一筆沒退，提醒一次，續扣有記進清單", array( $got, $booked( $id ), $fresh( $id )->get_status() ) );
	$id  = $make( $gateway );
	$got = $told( $id, static fn() => $run( $id ) );
	$log = $fresh( $id )->get_meta( Keys::PAID_TRADES );
	$ok( $none === $got && 0 === $count( $id ) && array( "BB{$id}" ) === $booked( $id ) && 100.0 === (float) ( $log['detail'][ "BB{$id}" ]['amount'] ?? 0 ), "{$who} 正常續扣一次：不提醒，清單記一筆", array( $got, $log ) );
	$fresh( $id )->update_status( 'pending' );
	$order = $fresh( $id );
	$order->set_payment_method( 'moksafowo_ecpay_credit' );
	$order->save();
	$got = $told( $id, static fn() => PaidOrder::complete( $fresh( $id ), "CC{$id}" ), "BB{$id}" );
	$ok( $once === $got, "{$who} 續扣沒退，又用別家付清：提醒一次", $got );
}

// 6. 定期定額。
$times  = 2;
$period = static function ( WC_Order $order, int $amount, string $no ) use ( &$times ): void {
	$payload = array(
		'Status'  => 'SUCCESS',
		'Message' => 'test',
		'Result'  => array( 'RespondCode' => '00', 'AlreadyTimes' => $times, 'TotalTimes' => 12, 'OrderNo' => 'M' . $order->get_id() . '_' . $no, 'TradeNo' => $no, 'PeriodNo' => 'P' . $order->get_id(), 'AuthAmt' => $amount, 'AuthDate' => '2026-01-01 10:00:00', 'MerchantOrderNo' => 'M' . $order->get_id() ),
	);
	$plain   = wp_json_encode( array( 'Status' => 'SUCCESS', 'Message' => 'test', 'Result' => array( 'AlreadyTimes' => $times ) ) );
	$pad     = 32 - ( strlen( $plain ) % 32 );
	$info    = bin2hex( openssl_encrypt( $plain . str_repeat( chr( $pad ), $pad ), 'aes-256-cbc', Newebpay::hash_key(), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, Newebpay::hash_iv() ) );
	$reply   = static fn() => array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => wp_json_encode( array( 'period' => $info ) ) );
	add_filter( 'pre_http_request', $reply, PHP_INT_MAX );
	( new ReflectionMethod( PeriodHandler::class, 'apply_period' ) )->invoke( null, $order, $payload );
	remove_filter( 'pre_http_request', $reply, PHP_INT_MAX );
};
$gateway = 'moksafowo_newebpay_credit_period';
$product = new WC_Product_Simple();
$product->set_name( '定期定額測試' );
$product->set_regular_price( '100' );
$product->save();
$start = static function () use ( $make, $fresh, $gateway, $product ): int {
	$order = $fresh( $make( $gateway ) );
	$order->update_meta_data( Keys::NEWEBPAY_PERIOD_NO, 'P' . $order->get_id() );
	$order->update_meta_data( Keys::NEWEBPAY_PERIOD_ORDER_NO, 'M' . $order->get_id() );
	$order->add_product( $product, 1 );
	$order->calculate_totals();
	$order->set_status( 'completed' );
	$order->save();
	return $order->get_id();
};
$kinds = array();
if ( WpSubscription::active() ) {
	$kinds['WPSubscription'] = static function ( bool $ended ) use ( $start, $fresh, $product, $gateway ): array {
		$id   = $start();
		$item = current( $fresh( $id )->get_items() );
		wc_update_order_item_meta( $item->get_id(), '_subscrpt_meta', array( 'time' => 1, 'type' => 'months', 'trial' => null ) );
		$sub = \SpringDevs\Subscription\Illuminate\Helper::process_new_subscription_order( $item, 'active', wc_get_product( $product->get_id() ) );
		foreach ( array( '_subscrpt_order_id' => $id, '_subscrpt_order_item_id' => $item->get_id(), '_subscrpt_price' => 100, Keys::WPS_GATEWAY => $gateway, Keys::NEWEBPAY_PERIOD_NO => "P{$id}", Keys::NEWEBPAY_PERIOD_ORDER_NO => "M{$id}" ) as $name => $value ) {
			update_post_meta( $sub, $name, $value );
		}
		if ( $ended ) {
			\SpringDevs\Subscription\Illuminate\Action::status( 'cancelled', $sub );
		}
		return array( $id, static fn(): int => (int) get_post_meta( $sub, '_subscrpt_order_id', true ) );
	};
}
if ( function_exists( 'wcs_create_subscription' ) ) {
	$kinds['WooCommerce Subscriptions'] = static function ( bool $ended ) use ( $start, $fresh, $gateway, $product ): array {
		$id   = $start();
		$user = get_user_by( 'login', 'wcs-renewal-test' );
		$user = $user ? $user->ID : wp_insert_user( array( 'user_login' => 'wcs-renewal-test', 'user_pass' => wp_generate_password(), 'user_email' => 'wcs-renewal@example.com' ) );
		$sub  = wcs_create_subscription( array( 'order_id' => $id, 'customer_id' => $user, 'billing_period' => 'month', 'billing_interval' => 1 ) );
		$sub->add_product( $product, 1 );
		$sub->set_payment_method( $gateway );
		$sub->update_meta_data( Keys::NEWEBPAY_PERIOD_NO, "P{$id}" );
		$sub->update_meta_data( Keys::NEWEBPAY_PERIOD_ORDER_NO, "M{$id}" );
		$sub->calculate_totals();
		$sub->save();
		$sub->update_status( 'active' );
		if ( $ended ) {
			wcs_get_subscription( $sub->get_id() )->update_status( 'cancelled' );
		}
		return array(
			$id,
			static function () use ( $sub ): int {
				$renewals = wcs_get_subscription( $sub->get_id() )->get_related_orders( 'ids', 'renewal' );
				return $renewals ? (int) max( $renewals ) : 0;
			},
		);
	};
}
foreach ( $kinds as $kind => $build ) {
	foreach ( array( '金額不符' => array( false, 70 ), '訂閱已取消' => array( true, 100 ) ) as $how => list( $ended, $amount ) ) {
		list( $first, $latest ) = $build( $ended );
		$no                     = "BB{$first}";
		$period( $fresh( $first ), $amount, $no );
		$id   = $latest();
		$seen = $id ? $fresh( $id ) : null;
		$log  = $seen ? $seen->get_meta( Keys::PAID_TRADES ) : null;
		$ok( $id && $id !== $first && $seen->has_status( 'on-hold' ) && $no === $seen->get_transaction_id() && array( $no ) === $booked( $id ) && (float) $amount === (float) ( $log['detail'][ $no ]['amount'] ?? 0 ), "{$kind} 定期定額{$how}：轉保留，記進清單，金額是實收的", array( $id, $seen ? $seen->get_status() : '', $log ) );
		if ( ! $id ) {
			continue;
		}
		$ids[]  = $id;
		$before = array( $fresh( $id )->get_data(), count( wc_get_order_notes( array( 'order_id' => $id ) ) ) );
		$period( $fresh( $first ), $amount, $no );
		$ok( $id === $latest() && wp_json_encode( $before ) === wp_json_encode( array( $fresh( $id )->get_data(), count( wc_get_order_notes( array( 'order_id' => $id ) ) ) ) ), "{$kind} 定期定額{$how}：同一筆通知再來，什麼都不變" );
		$got = $told( $id, static fn() => $fresh( $id )->update_status( 'processing' ), $no );
		$ok( ! $got[0] && ! $got[2] && 0 === $count( $id ) && $fresh( $id )->is_paid(), "{$kind} 定期定額{$how}：店家核對後改成處理中，不提醒", $got );
	}
}
$kinds || WP_CLI::log( '沒有啟用訂閱外掛，略過定期定額' );

$product->delete( true );
WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
