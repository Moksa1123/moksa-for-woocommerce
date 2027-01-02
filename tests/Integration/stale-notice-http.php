<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：沒付成的付款通知、物流貨態重送或晚到，真的 POST 到通知網址。
 *
 * 1. 八家金流：較早一次付款的失敗、逾期、取號不改訂單；訂單取消或退款後才到的也不改；同一則只留一次備註；目前這次的照常處理。
 * 2. 貨態：重送的到店通知不會把訂單拉回、不會再寄一次信；退回途中晚到的到店不算；換了物流單號重新算。
 * 3. 速買配多件：最慢那一件送達才完成。
 * 4. 綠界信用卡面板：同一次退款送兩次只執行一次。
 *
 * 金鑰是這支測試自己編的，跑完還原設定；不會連到金流商。測試站網址不是 localhost 就不跑。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Ecpay\Admin\CreditLifecycleBox;
use Moksafowo\Modules\Ecpay\Api\Helper as Ecpay;
use Moksafowo\Modules\EcpayShipping\Webhook\StatusMapper as EcpayStatus;
use Moksafowo\Modules\Newebpay\Api\Helper as Newebpay;
use Moksafowo\Modules\NewebpayShipping\Operations\StatusMapper as NewebpayStatus;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Smilepay\Api\Helper as Smilepay;
use Moksafowo\Modules\SmilepayShipping\Api\Helper as SmilepayShipping;
use Moksafowo\Modules\Tappay\Api\Helper as Tappay;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Refund\Guard;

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
	'moksafowo_tappay_enabled'                    => 'yes',
	'moksafowo_tappay_sandbox_enabled'            => 'no',
	'moksafowo_tappay_partner_key'                => 'LOCALTEST',
	'moksafowo_tappay_merchant_id'                => 'LOCALTEST',
	'moksafowo_paynow_enabled'                    => 'yes',
	'moksafowo_paynow_sandbox_enabled'            => 'no',
	'moksafowo_paynow_web_no'                     => '12345678',
	'moksafowo_paynow_trade_password'             => 'localtest',
	'moksafowo_pchomepay_enabled'                 => 'yes',
	'moksafowo_pchomepay_sandbox_enabled'         => 'no',
	'moksafowo_pchomepay_app_id'                  => 'LOCALTEST',
	'moksafowo_pchomepay_secret'                  => 'LOCALTEST',
	'moksafowo_smilepay_enabled'                  => 'yes',
	'moksafowo_smilepay_sandbox_enabled'          => 'no',
	'moksafowo_smilepay_mid'                      => '1234',
	'moksafowo_smilepay_shipping_enabled'         => 'yes',
	'moksafowo_test_tappay_number'                => '',
);
$keep = array();
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}
set_transient( 'moksafowo_pchomepay_token_' . md5( 'LOCALTEST' ), 'localtoken', 600 );

// TapPay、支付連的通知要回頭查單，站台端由這個檔案回覆「沒付成」。
$stub = WPMU_PLUGIN_DIR . '/moksafowo-test-stale.php';
file_put_contents(
	$stub,
	<<<'PHP'
<?php
add_filter( 'moksafowo_pchomepay_notify_ips', static fn() => array( $_SERVER['REMOTE_ADDR'] ?? '' ) );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( str_contains( $url, 'tappaysdk.com' ) ) {
			$rec  = json_decode( (string) $args['body'], true )['filters']['rec_trade_id'] ?? '';
			$body = array( 'status' => 2, 'msg' => '', 'trade_records' => array( array( 'rec_trade_id' => $rec, 'order_number' => get_option( 'moksafowo_test_tappay_number' ), 'amount' => 100, 'record_status' => -1 ) ) );
		} elseif ( str_contains( $url, 'pchomepay' ) ) {
			$body = array( 'status' => 'W', 'trade_amount' => '100' );
		} else {
			return $pre;
		}
		return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => wp_json_encode( $body ) );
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
$post = static function ( string $api, $data, array $more = array() ) use ( $base, $head ): int {
	// 直接用 Requests：本機站會擋 wp_remote_* 對外連線。
	return (int) WpOrg\Requests\Requests::post( $base . $api, $head + $more, $data, array( 'timeout' => 60, 'follow_redirects' => false ) )->status_code;
};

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
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$notes = static fn( int $id, string $word = '' ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => '' === $word || str_contains( $n->content, $word ) ) );

/*
 * 每家：付款方式、目前單號的欄位、記下兩次嘗試並回 [舊單號, 新單號]、
 * 送失敗通知、送取號通知（沒有就 null）、目前這次失敗後的訂單狀態。
 */
$ecpay = static function ( string $no, string $code, string $type ) use ( $post ): int {
	$data                  = array(
		'MerchantID'      => '1234567',
		'MerchantTradeNo' => $no,
		'RtnCode'         => $code,
		'RtnMsg'          => 'x',
		'TradeNo'         => 'T' . $no,
		'TradeAmt'        => '100',
		'PaymentType'     => $type,
	);
	$data['CheckMacValue'] = Ecpay::generate_check_mac_value( $data );
	return $post( 'moksafowo_ecpay_payment', $data );
};
$neweb = static function ( string $no, string $status, string $type ) use ( $post ): int {
	$info = Newebpay::encrypt_trade_info(
		array(
			'Status'  => $status,
			'Message' => 'x',
			'Result'  => array(
				'MerchantID'      => 'MS1234567',
				'MerchantOrderNo' => $no,
				'TradeNo'         => 'T' . $no,
				'Amt'             => 100,
				'PaymentType'     => $type,
			),
		)
	);
	return $post( 'moksafowo_newebpay_payment', array( 'Status' => $status, 'MerchantID' => 'MS1234567', 'TradeInfo' => $info, 'TradeSha' => Newebpay::generate_trade_sha( $info ) ) );
};
$payuni = static function ( string $no, string $status, string $type ) use ( $post ): int {
	$enc = PayuniPayment::encrypt( array( 'MerTradeNo' => $no, 'TradeNo' => 'T' . $no, 'TradeStatus' => $status, 'TradeAmt' => '100', 'PaymentType' => $type, 'Status' => 'SUCCESS', 'Message' => 'x' ) );
	return $post( 'moksafowo_payuni_payment', array( 'MerID' => 'LOCALTEST', 'EncryptInfo' => $enc, 'HashInfo' => PayuniPayment::hash_info( $enc ) ) );
};
$slp    = static function ( string $no, string $type ) use ( $post, $key ): int {
	$body = (string) wp_json_encode( array( 'id' => 'evt-' . wp_generate_password( 8, false ), 'type' => $type, 'data' => array( 'referenceOrderId' => $no, 'tradeOrderId' => 'T' . $no, 'status' => 'X' ) ) );
	$time = (string) (int) ( microtime( true ) * 1000 );
	return $post( 'moksafowo_shopline_payments', $body, array( 'Content-Type' => 'application/json', 'timestamp' => $time, 'sign' => hash_hmac( 'sha256', $time . '.' . $body, $key ) ) );
};
$paynow = static fn( string $no, string $err ): int => $post(
	'moksafowo_paynow_payment',
	array( 'OrderNo' => $no, 'TotalPrice' => '100', 'PayType' => '10', 'TranStatus' => '' === $err ? '' : 'F', 'ErrDesc' => $err, 'BuysafeNo' => 'T' . $no, 'PassCode' => strtoupper( sha1( '12345678' . $no . '100localtest' ) ) )
);
$pchome = static fn( string $no, string $type ): int => $post( 'moksafowo_pchomepay_payment', array( 'notify_type' => $type, 'notify_message' => (string) wp_json_encode( array( 'order_id' => $no, 'pay_type' => 'ATM' ) ) ) );

$cases = array(
	'綠界'       => array(
		'moksafowo_ecpay_atm',
		Keys::ECPAY_MERCHANT_TRADE_NO,
		static function ( WC_Order $o ): array {
			$sent = array( Ecpay::generate_merchant_trade_no( $o->get_id() ) . 'A', Ecpay::generate_merchant_trade_no( $o->get_id() ) . 'B' );
			array_map( static fn( $n ) => Ecpay::remember_mtn( $o, $n ), $sent );
			return $sent;
		},
		static fn( string $no ): int => $ecpay( $no, '10100058', 'Credit_CreditCard' ),
		static fn( string $no ): int => $ecpay( $no, '2', 'ATM_TAISHIN' ),
		'failed',
	),
	'藍新'       => array(
		'moksafowo_newebpay_atm',
		Keys::NEWEBPAY_MERCHANT_ORDER_NO,
		static function ( WC_Order $o ): array {
			$sent = array( Newebpay::generate_merchant_order_no( $o->get_id() ), Newebpay::generate_merchant_order_no( $o->get_id() ) );
			array_map( static fn( $n ) => Newebpay::remember_mtn( $o, $n ), $sent );
			return $sent;
		},
		static fn( string $no ): int => $neweb( $no, 'MPG03009', 'CREDIT' ),
		static fn( string $no ): int => $neweb( $no, 'SUCCESS', 'VACC' ),
		'failed',
	),
	'PAYUNi'   => array(
		'moksafowo_payuni_credit',
		Keys::PAYUNI_ORDER_NO,
		static fn( WC_Order $o ): array => array( PayuniPayment::build_payuni_order_no( $o->get_id() ), PayuniPayment::build_payuni_order_no( $o->get_id() ) ),
		static fn( string $no ): int => $payuni( $no, '2', '1' ),
		static fn( string $no ): int => $payuni( $no, '0', '2' ),
		'failed',
	),
	'Shopline' => array(
		'moksafowo_shopline_payments',
		Keys::SLP_REFERENCE_ID,
		static function ( WC_Order $o ): array {
			$sent = array( $o->get_id() . '-A', $o->get_id() . '-B' );
			$o->update_meta_data( Keys::SLP_SENT_REFS, $sent );
			return $sent;
		},
		static fn( string $no ): int => $slp( $no, 'trade.failed' ),
		static fn( string $no ): int => $slp( $no, 'session.expired' ),
		'failed',
	),
	'PayNow'   => array(
		'moksafowo_paynow_cvs',
		Keys::PAYNOW_ORDER_NO,
		static fn( WC_Order $o ): array => array( $o->get_id() . 'R0001', $o->get_id() . 'R0002' ),
		static fn( string $no ): int => $paynow( $no, 'declined' ),
		static fn( string $no ): int => $paynow( $no, '' ),
		'failed',
	),
	'支付連失敗'    => array(
		'moksafowo_pchomepay_atm',
		Keys::PCHOMEPAY_ORDER_ID,
		static fn( WC_Order $o ): array => array( (string) $o->get_id(), $o->get_id() . 'T' . time() ),
		static fn( string $no ): int => $pchome( $no, 'order_failed' ),
		static fn( string $no ): int => $pchome( $no, 'order_audit' ),
		'failed',
	),
	'支付連逾期'    => array(
		'moksafowo_pchomepay_atm',
		Keys::PCHOMEPAY_ORDER_ID,
		static fn( WC_Order $o ): array => array( (string) $o->get_id(), $o->get_id() . 'T' . time() ),
		static fn( string $no ): int => $pchome( $no, 'order_expired' ),
		static fn( string $no ): int => $pchome( $no, 'order_audit' ),
		'cancelled',
	),
);
foreach ( $cases as $who => list( $gateway, $meta, $numbers, $failed, $issued, $want ) ) {
	$order          = $make( $gateway );
	$id             = $order->get_id();
	list( $a, $b )  = $numbers( $order );
	$order->update_meta_data( $meta, $b );
	$order->save();
	$n     = $notes( $id );
	$codes = array( $failed( $a ), $failed( $a ) );
	$now   = $fresh( $id );
	$ok( array( 200, 200 ) === $codes && 'pending' === $now->get_status() && $b === $now->get_meta( $meta ) && '' === $now->get_transaction_id() && 1 === $notes( $id ) - $n, "{$who} 舊的那次失敗送兩次：訂單不變、備註一次", array( $codes, $now->get_status(), $now->get_meta( $meta ), $b, $now->get_transaction_id(), $notes( $id ) - $n ) );
	$issued( $a );
	$ok( 'pending' === $fresh( $id )->get_status(), "{$who} 舊的那次取號或逾期：訂單不變", $fresh( $id )->get_status() );
	$failed( $b );
	$ok( $want === $fresh( $id )->get_status(), "{$who} 目前這次失敗：照常處理", $fresh( $id )->get_status() );
	foreach ( array( 'cancelled', 'refunded' ) as $closed ) {
		$fresh( $id )->update_status( 'pending' );
		$fresh( $id )->update_status( $closed );
		$n = $notes( $id );
		$issued( $b );
		$issued( $b );
		$failed( $b );
		$failed( $b );
		$ok( $closed === $fresh( $id )->get_status() && $notes( $id ) - $n <= 2, "{$who} 訂單 {$closed} 後通知才到：不改、不重複備註", array( $fresh( $id )->get_status(), $notes( $id ) - $n ) );
	}
}
// 較早那次付款成功會把單號欄位改成較早的；訂單改回待付款後，較晚那次的取號仍算目前這次。
foreach ( array( '綠界', 'PAYUNi', 'PayNow', '支付連失敗' ) as $who ) {
	list( $gateway, $meta, $numbers, , $issued ) = $cases[ $who ];
	$order                                       = $make( $gateway );
	list( $a, $b )                               = $numbers( $order );
	\Moksafowo\Modules\Shared\Gateways\UnpaidNotice::started( $order, $b );
	$order->update_meta_data( $meta, $a );
	$order->save();
	$issued( $b );
	$ok( 'on-hold' === $fresh( $order->get_id() )->get_status(), "{$who} 單號欄位是較早那次的：較晚那次取號照常處理", $fresh( $order->get_id() )->get_status() );
}
// 目前這次的取號仍要轉保留。
foreach ( array( '綠界', '藍新', 'PAYUNi', 'PayNow', '支付連失敗' ) as $who ) {
	list( $gateway, $meta, $numbers, , $issued ) = $cases[ $who ];
	$order                                       = $make( $gateway );
	$b = $numbers( $order )[1];
	$order->update_meta_data( $meta, $b );
	$order->save();
	$issued( $b );
	$ok( 'on-hold' === $fresh( $order->get_id() )->get_status(), "{$who} 目前這次取號：轉保留", $fresh( $order->get_id() )->get_status() );
}

// TapPay：舊單號本來就不理會，只測取消後。
$order = $make( 'moksafowo_tappay_credit' );
$id    = $order->get_id();
Tappay::remember_order_number( $order, $id . 'TA' );
$order->update_meta_data( Keys::TAPPAY_ORDER_NUMBER, $id . 'TA' );
$order->save();
update_option( 'moksafowo_test_tappay_number', $id . 'TA' );
$order->update_status( 'cancelled' );
$code = $post( 'moksafowo_tappay_notify', (string) wp_json_encode( array( 'order_number' => $id . 'TA', 'rec_trade_id' => 'R' . $id, 'status' => 10003, 'amount' => 100 ) ), array( 'Content-Type' => 'application/json' ) );
$ok( 200 === $code && 'cancelled' === $fresh( $id )->get_status(), 'TapPay 取消後失敗通知才到：不改', array( $code, $fresh( $id )->get_status() ) );

// 速買配刷卡：顧客重新整理授權結果頁。
$order = $make( 'moksafowo_smilepay_credit' );
$id    = $order->get_id();
$order->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' );
$order->save();
$card = static fn( string $no, string $res ): int => $post(
	'moksafowo_smilepay_credit_roturl',
	array( 'Classif' => 'A', 'Response_id' => $res, 'Data_id' => $id, 'Smseid' => $no, 'Amount' => '100', 'Process_date' => '2026/01/01', 'Process_time' => '10:00:00', 'Mid_smilepay' => Smilepay::calc_mid_smilepay( '1234', '100', $no ), 'mfk' => Smilepay::callback_key( $order, 'credit' ) )
);
$card( '90001111', '1' );
$ok( 'on-hold' === $fresh( $id )->get_status(), '速買配刷卡授權：轉保留', $fresh( $id )->get_status() );
foreach ( array( 'cancelled', 'refunded' ) as $closed ) {
	$fresh( $id )->update_status( $closed );
	$card( '90001111', '1' );
	$card( '90001111', '0' );
	$ok( $closed === $fresh( $id )->get_status(), "速買配訂單 {$closed} 後重送同一結果：不改", $fresh( $id )->get_status() );
}

// 貨態。
$mails = 0;
add_action(
	'moksafowo_shipping_status_moksa-cvs-arrived_notification',
	static function () use ( &$mails ): void {
		++$mails;
	}
);
$ways = array(
	'綠界' => array( static fn( $o, $c ) => EcpayStatus::handle_legacy_action( $o, $c, 'x' ), '3024', '3018', '3020', Keys::ECPAY_LOGISTIC_ID ),
	'藍新' => array( static fn( $o, $c ) => NewebpayStatus::apply( $o, $c ), '4', '5', '-4', Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO ),
);
foreach ( $ways as $who => list( $send, $shipped, $arrived, $unclaimed, $no ) ) {
	$order = $make( 'moksafowo_ecpay_credit' );
	$id    = $order->get_id();
	$order->update_meta_data( $no, 'L1' );
	$order->update_status( 'processing' );
	$mails = 0;
	$send( $fresh( $id ), $shipped );
	$send( $fresh( $id ), $arrived );
	$ok( 'moksa-cvs-arrived' === $fresh( $id )->get_status() && 1 === $mails, "{$who} 出貨、到店：轉狀態、寄一次信", array( $fresh( $id )->get_status(), $mails ) );
	$fresh( $id )->update_status( 'processing' );
	$send( $fresh( $id ), $arrived );
	$ok( 'processing' === $fresh( $id )->get_status() && 1 === $mails, "{$who} 店家改回處理中後到店重送：不動、不重寄", array( $fresh( $id )->get_status(), $mails ) );
	$send( $fresh( $id ), $unclaimed );
	$ok( 'moksa-unclaimed' === $fresh( $id )->get_status(), "{$who} 未取退回：轉未取件", $fresh( $id )->get_status() );
	$send( $fresh( $id ), $arrived );
	$send( $fresh( $id ), $shipped );
	$ok( 'moksa-unclaimed' === $fresh( $id )->get_status() && 1 === $mails, "{$who} 退回後晚到的到店、出貨：不倒退", array( $fresh( $id )->get_status(), $mails ) );
	$order = $fresh( $id );
	$order->update_meta_data( $no, 'L2' );
	$order->save();
	$order->update_status( 'processing' );
	$send( $fresh( $id ), $shipped );
	$send( $fresh( $id ), $arrived );
	$ok( 'moksa-cvs-arrived' === $fresh( $id )->get_status() && 2 === $mails, "{$who} 重新建單寄出：重新走一次", array( $fresh( $id )->get_status(), $mails ) );
}

// 速買配多件。
foreach ( array(
	'黑貓' => array( 'moksafowo_smilepay_shipping_tcat', array( '1', '1' ), 'moksa-shipped' ),
	'超商' => array( 'moksafowo_smilepay_shipping_cvs_711', array( '2', '2' ), 'moksa-cvs-arrived' ),
) as $who => list( $method, $before, $mid ) ) {
	$order = $make( 'moksafowo_ecpay_credit' );
	$id    = $order->get_id();
	$item  = new WC_Order_Item_Shipping();
	$item->set_method_id( $method );
	$order->add_item( $item );
	$order->update_meta_data( Keys::SMILEPAY_SHIPPING_KEYED, 'yes' );
	$order->update_meta_data( Keys::SMILEPAY_SHIPPING_NO, 'P2' );
	$order->update_meta_data( Keys::SMILEPAY_SHIPPING_RECORDS, '黑貓' === $who ? array( array( 'smseid' => 'P1', 'ship_status' => 0 ), array( 'smseid' => 'P2', 'ship_status' => 0 ) ) : array( array( 'smseid' => 'P1' ), array( 'smseid' => 'P2' ) ) );
	$order->save();
	$order->update_status( 'processing' );
	$send = static fn( string $no, string $code ): int => $post( 'moksafowo_smilepay_shipping_status', array( 'Data_id' => $id, 'Smseid' => $no, 'Shipstatus' => $code, 'mfk' => SmilepayShipping::callback_key( $order ) ) );
	$send( 'P1', '3' );
	$ok( 'processing' === $fresh( $id )->get_status(), "速買配{$who}第一件送達、第二件還沒出貨：不完成", $fresh( $id )->get_status() );
	$send( 'P2', $before[1] );
	$ok( $mid === $fresh( $id )->get_status(), "速買配{$who}第二件在路上：照最慢那件", $fresh( $id )->get_status() );
	$send( 'P2', '3' );
	$ok( 'completed' === $fresh( $id )->get_status(), "速買配{$who}兩件都送達：完成", $fresh( $id )->get_status() );
}

// 更新前建的黑貓兩件沒記過貨態，第一件早就送達、不會再通知：第二件送達就完成。
$order = $make( 'moksafowo_ecpay_credit' );
$item  = new WC_Order_Item_Shipping();
$item->set_method_id( 'moksafowo_smilepay_shipping_tcat' );
$order->add_item( $item );
$order->update_meta_data( Keys::SMILEPAY_SHIPPING_KEYED, 'yes' );
$order->update_meta_data( Keys::SMILEPAY_SHIPPING_NO, 'P2' );
$order->update_meta_data( Keys::SMILEPAY_SHIPPING_RECORDS, array( array( 'smseid' => 'P1' ), array( 'smseid' => 'P2' ) ) );
$order->save();
$order->update_status( 'processing' );
$post( 'moksafowo_smilepay_shipping_status', array( 'Data_id' => $order->get_id(), 'Smseid' => 'P2', 'Shipstatus' => '3', 'mfk' => SmilepayShipping::callback_key( $order ) ) );
$ok( 'completed' === $fresh( $order->get_id() )->get_status(), '更新前建的黑貓兩件，後一件送達：完成', $fresh( $order->get_id() )->get_status() );

// 綠界信用卡面板。
$order = $make( 'moksafowo_ecpay_credit' );
$id    = $order->get_id();
$item  = new WC_Order_Item_Fee();
$item->set_name( 'x' );
$item->set_total( '100' );
$order->add_item( $item );
$order->update_meta_data( Keys::ECPAY_TRADE_NO, 'T' . $id );
$order->update_meta_data( Keys::ECPAY_MERCHANT_TRADE_NO, 'M' . $id );
$order->set_transaction_id( 'T' . $id );
$order->save();
$order->update_status( 'processing' );
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
// 綠界是這支測試才打開的，付款方式要自己放進清單。
WC()->payment_gateways()->payment_gateways['moksafowo_ecpay_credit'] = new Moksafowo\Modules\Ecpay\Gateways\Credit();
$calls = 0;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls ) {
		if ( ! str_contains( $url, 'ecpay.com.tw' ) ) {
			return $pre;
		}
		$is_action = str_contains( $url, 'DoAction' );
		$calls    += $is_action ? 1 : 0;
		return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => $is_action ? 'RtnCode=1&RtnMsg=OK' : '{}' );
	},
	99999,
	3
);
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static fn() => static function (): void { throw new RuntimeException( 'die' ); } );
$act = static function ( string $token ) use ( $id ): string {
	$_POST    = array( 'order_id' => $id, 'credit_action' => 'R', 'amount' => '30', 'token' => $token );
	$_REQUEST = $_POST + array( 'nonce' => wp_create_nonce( ( new ReflectionClassConstant( CreditLifecycleBox::class, 'NONCE_ACTION' ) )->getValue() ) );
	$_POST    = $_REQUEST;
	ob_start();
	try {
		CreditLifecycleBox::ajax_action();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	return (string) ob_get_clean();
};
$token = Guard::issue_token( $id );
$out   = array( $act( $token ), $act( $token ), $act( '' ) );
$ok( 30.0 === (float) $fresh( $id )->get_total_refunded() && 1 === count( $fresh( $id )->get_refunds() ), '信用卡面板同一次退款送兩次：只退一次', array( $fresh( $id )->get_total_refunded(), $calls, $out ) );
$act( Guard::issue_token( $id ) );
$ok( 60.0 === (float) $fresh( $id )->get_total_refunded(), '信用卡面板重新查詢後再退一筆：可以退', $fresh( $id )->get_total_refunded() );
remove_all_filters( 'wp_doing_ajax' );

foreach ( $keep as $name => $value ) {
	if ( null === $value ) {
		delete_option( $name );
	} else {
		update_option( $name, $value );
	}
}
delete_transient( 'moksafowo_pchomepay_token_' . md5( 'LOCALTEST' ) );
foreach ( $ids as $one ) {
	$fresh( $one )->delete( true );
}
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
