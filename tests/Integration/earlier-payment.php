<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：訂單付清的當下，前面收過的錢還沒退，要提醒店家。
 *
 * 1. 各家當第一筆，沒退、退一部分、全退，再用另一家付清：前兩種當下提醒一次，全退不提醒。
 * 2. 付了好幾輪、第二筆由別人的金流付清、店家核對過的、LINE Pay 取消授權的。
 * 3. 舊格式的清單：不亂寄信，也不當成已退。
 * 4. 新版寫的清單，舊版讀得懂；兩格一起截到 20 筆。
 * 5. 正常付一次：不多查資料庫、不寄信。
 *
 * 不連線。訂單帶 _moksafowo_test=yes，核對清單結束時還原。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Payuni\Api\PaymentResponse;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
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
add_filter( 'pre_http_request', static fn() => new WP_Error( 'test', 'no network' ), PHP_INT_MAX );
$sandbox = 'no';
foreach ( array( 'ecpay_sandbox', 'newebpay_sandbox', 'tappay_sandbox', 'shopline_payments_sandbox', 'linepay_sandboxmode', 'payuni_payment_testmode' ) as $option ) {
	add_filter(
		"pre_option_moksafowo_{$option}_enabled",
		static function () use ( &$sandbox ) {
			return $sandbox;
		}
	);
}
$kept_review = get_option( PaymentReview::OPTION, null );
delete_option( PaymentReview::OPTION );

$ids   = array();
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$make  = static function ( string $gateway, array $meta = array(), string $status = 'pending' ) use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $gateway );
	$order->set_total( '100' );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->set_status( $status );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$pay    = static function ( int $id, string $gateway, string $txn ) use ( $fresh ): void {
	$order = $fresh( $id );
	if ( $order->is_paid() || $order->has_status( 'refunded' ) ) {
		$order->update_status( 'pending' );
	}
	$order = $fresh( $id );
	$order->set_payment_method( $gateway );
	$order->save();
	if ( str_starts_with( $gateway, 'moksafowo_payuni' ) ) {
		PaymentResponse::apply_backend_result(
			$fresh( $id ),
			array(
				'Status'      => 'SUCCESS',
				'TradeStatus' => '1',
				'TradeNo'     => $txn,
				'MerTradeNo'  => $id . 'X',
				'TradeAmt'    => '100',
				'PaymentType' => '1',
			)
		);
		return;
	}
	PaidOrder::complete( $fresh( $id ), $txn );
};
$refund = static function ( int $id, int $amount ): void {
	wc_create_refund(
		array(
			'order_id' => $id,
			'amount'   => $amount,
		)
	);
};
$notes  = static fn( int $id, string $txn ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => str_contains( $n->content, "$txn" ) && preg_match( '/退款|refund/', $n->content ) ) );
$listed = static function ( int $id ): bool {
	wp_cache_flush();
	return isset( get_option( PaymentReview::OPTION, array() )[ $id ]['duplicate'] );
};
/** 提醒狀況：寄信數、那筆的備註數、有沒有列入核對。寄信每張單每小時只寄一封，先清掉記號。 */
$told = static function ( int $id, string $txn, callable $act ) use ( &$mails, $notes, $listed ): array {
	delete_transient( 'moksafowo_dup_mail_' . $id );
	$had  = array( $mails, $notes( $id, $txn ) );
	$act();
	return array( $mails - $had[0], $notes( $id, $txn ) - $had[1], $listed( $id ) );
};

// 1. 每一家當第一筆。
$gateways = array(
	'綠界'       => 'moksafowo_ecpay_credit',
	'藍新'       => 'moksafowo_newebpay_credit',
	'TapPay'   => 'moksafowo_tappay_credit',
	'Shopline' => 'moksafowo_shopline_payments',
	'PAYUNi'   => 'moksafowo_payuni_credit',
	'LINE Pay' => 'moksafowo-linepay',
);
foreach ( $gateways as $name => $gateway ) {
	$next = 'moksafowo-linepay' === $gateway ? 'moksafowo_ecpay_credit' : 'moksafowo-linepay';
	foreach ( array( '沒退' => 0, '退一部分' => 30, '全退' => 100 ) as $how => $amount ) {
		$id = $make( $gateway );
		$a  = "AA{$id}";
		$pay( $id, $gateway, $a );
		if ( $amount ) {
			$refund( $id, $amount );
		}
		$got  = $told( $id, $a, static fn() => $pay( $id, $next, "BB{$id}" ) );
		$want = 100 === $amount ? array( 0, 0, false ) : array( 1, 1, true );
		$paid = $fresh( $id );
		$ok( $want === $got && $paid->is_paid() && "BB{$id}" === $paid->get_transaction_id(), "{$name} 第一筆{$how}，換一家付清：" . ( $want[0] ? '當下提醒一次' : '不提醒' ), $got );
		if ( 100 !== $amount ) {
			$got = $told( $id, $a, static fn() => PaidOrder::other_method_payment( $fresh( $id ), $name, $a, false, 'PAYUNi' === $name ? false : null ) );
			$ok( array( 0, 0, true ) === $got, "{$name} 第一筆{$how}：它的通知之後再來，不再提醒", $got );
		}
	}
}

// 2. 好幾輪。
$id = $make( 'moksafowo_ecpay_credit' );
$pay( $id, 'moksafowo_ecpay_credit', "R1{$id}" );
$refund( $id, 100 );
$pay( $id, 'moksafowo_tappay_credit', "R2{$id}" );
$got = $told( $id, "R2{$id}", static fn() => $pay( $id, 'moksafowo-linepay', "R3{$id}" ) );
$ok( array( 1, 1, true ) === $got && 0 === $notes( $id, "R1{$id}" ), '付、全退、付、沒退、再付：只提醒第二筆', $got );

// 刪掉第一筆的退款單，才開得了第二筆的退款單。
$id = $make( 'moksafowo_ecpay_credit' );
$pay( $id, 'moksafowo_ecpay_credit', "R1{$id}" );
$refund( $id, 100 );
$pay( $id, 'moksafowo_tappay_credit', "R2{$id}" );
foreach ( $fresh( $id )->get_refunds() as $old_refund ) {
	$old_refund->delete( true );
}
$fresh( $id );
$refund( $id, 100 );
$got = $told( $id, "R1{$id}", static fn() => $pay( $id, 'moksafowo-linepay', "R3{$id}" ) );
$ok( array( 0, 1, true ) === $got && 0 === $notes( $id, "R2{$id}" ), '第一筆的退款單被刪掉：寫備註、列入核對，不寄信；第二筆已退，不提醒', $got );

// 別人的金流：狀態和交易編號一起寫。
$id = $make( 'moksafowo_ecpay_credit' );
$pay( $id, 'moksafowo_ecpay_credit', "AA{$id}" );
$fresh( $id )->update_status( 'pending' );
$got = $told(
	$id,
	"AA{$id}",
	static function () use ( $fresh, $id ): void {
		$order = $fresh( $id );
		$order->set_payment_method( 'other_gateway' );
		$order->payment_complete( 'OTHER' . $id );
	}
);
$ok( array( 1, 1, true ) === $got, '第二筆由別人的金流付清：提醒', $got );
// 先改狀態、後寫交易編號：至少不能誤報。
$id = $make( 'moksafowo_ecpay_credit' );
$pay( $id, 'moksafowo_ecpay_credit', "AA{$id}" );
$refund( $id, 100 );
$fresh( $id )->update_status( 'pending' );
$got = $told(
	$id,
	"AA{$id}",
	static function () use ( $fresh, $id ): void {
		$order = $fresh( $id );
		$order->set_payment_method( 'other_gateway' );
		$order->update_status( 'processing' );
		$order->set_transaction_id( 'LATE' . $id );
		$order->save();
	}
);
$ok( array( 0, 0, false ) === $got && 'LATE' . $id === $fresh( $id )->get_transaction_id(), '別人的金流先改狀態、後寫交易編號：不誤報', $got );

// 金額不符保留時已提醒過，店家核對後改成另一筆付清。
$id = $make( 'moksafowo_ecpay_credit' );
PaidOrder::hold_mismatch( $fresh( $id ), "AA{$id}", 'test', false );
$got = $told( $id, "BB{$id}", static fn() => PaidOrder::second_payment( $fresh( $id ), 'ECPay', "BB{$id}" ) );
$ok( 1 === $got[0] && $got[2], '金額不符保留後又收到另一筆：提醒一次', $got );
$got = $told(
	$id,
	"AA{$id}",
	static function () use ( $fresh, $id ): void {
		$order = $fresh( $id );
		$order->set_transaction_id( "BB{$id}" );
		$order->set_status( 'processing' );
		$order->save();
	}
);
$ok( array( 0, 0, true ) === $got, '店家核對後把訂單改成另一筆付清：不再提醒同一組', $got );
// 核對後就用保留的那筆。
$id = $make( 'moksafowo_ecpay_credit' );
PaidOrder::hold_mismatch( $fresh( $id ), "AA{$id}", 'test', false );
$got = $told( $id, "AA{$id}", static fn() => $fresh( $id )->update_status( 'processing' ) );
$ok( array( 0, 0, false ) === $got, '金額不符保留、店家核對後標成已付款：不提醒', $got );

// LINE Pay 取消授權。
$id    = $make( 'moksafowo-linepay' );
$order = $fresh( $id );
$pay( $id, 'moksafowo-linepay', "LP{$id}" );
$order = $fresh( $id );
$order->update_meta_data( Keys::LINEPAY_RESERVED_TXN_ID, "LP{$id}" );
$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, 'cancelled' );
$order->save();
$got = $told( $id, "LP{$id}", static fn() => $pay( $id, 'moksafowo_ecpay_credit', "BB{$id}" ) );
$ok( array( 0, 0, false ) === $got, 'LINE Pay 授權已取消，換一家付清：不提醒', $got );
$id    = $make( 'moksafowo-linepay', array( Keys::LINEPAY_RESERVED_TXN_ID => 'V1', Keys::LINEPAY_PAYMENT_STATUS => 'cancelled', Keys::LINEPAY_CONFIRMED => 'yes' ) );
$close = new ReflectionMethod( \Moksafowo\Modules\Linepay\Api\PaymentRequest::class, 'close_current' );
$order = $fresh( $id );
$close->invoke( null, $order );
$order->update_meta_data( Keys::LINEPAY_RESERVED_TXN_ID, 'V2' );
$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, 'reserved' );
$order->save();
$closed = new ReflectionMethod( \Moksafowo\Modules\Linepay\Api\PaymentRequest::class, 'is_closed' );
$log    = $fresh( $id )->get_meta( Keys::PAID_TRADES );
$ok( $closed->invoke( null, $fresh( $id ), 'V1' ) && ! $closed->invoke( null, $fresh( $id ), 'V2' ), 'LINE Pay 取消授權後重新取號：舊的那筆不再確認，新的可以' );
$ok( ! in_array( 'V1', (array) ( $log['trades'] ?? array() ), true ) && false === ( $log['detail']['V1']['paid'] ?? null ), 'LINE Pay 沒收到錢的那筆不放進收過的清單', $log );
$got = $told( $id, 'V1', static fn() => $pay( $id, 'moksafowo-linepay', 'V2' ) );
$ok( array( 0, 0, false ) === $got && $fresh( $id )->is_paid(), 'LINE Pay 取消授權後重新付清：不提醒', $got );

// 測試模式的交易。LINE Pay 的設定一個請求只讀一次，切換要直接改讀進來的值。
$mode = static function ( string $on ) use ( &$sandbox ): void {
	$sandbox = $on;
	\Moksafowo\Modules\Linepay\LinePay::load_settings();
	\Moksafowo\Modules\Linepay\LinePay::$env_status = 'yes' === $on ? \Moksafowo\Modules\Linepay\Constants::ENV_SANDBOX : \Moksafowo\Modules\Linepay\Constants::ENV_REAL;
};
foreach ( $gateways as $name => $gateway ) {
	$mode( 'yes' );
	$id   = $make( $gateway );
	$pay( $id, $gateway, "TT{$id}" );
	$mode( 'no' );
	$next = 'moksafowo-linepay' === $gateway ? 'moksafowo_ecpay_credit' : 'moksafowo-linepay';
	$got  = $told( $id, "TT{$id}", static fn() => $pay( $id, $next, "BB{$id}" ) );
	$ok( array( 0, 0, false ) === $got && $fresh( $id )->is_paid(), "{$name} 第一筆是測試模式的交易：不提醒", $got );
	$id = $make( $gateway );
	$pay( $id, $gateway, "AA{$id}" );
	$mode( 'yes' );
	$got  = $told( $id, "AA{$id}", static fn() => $pay( $id, $next, "TT{$id}" ) );
	$mode( 'no' );
	$ok( array( 0, 0, false ) === $got && $fresh( $id )->is_paid(), "{$name} 付清的這筆是測試模式的交易：不提醒", $got );
}

// 3. 舊格式。
$old = static fn( int $id, array $trades ): array => array( 'order' => $id, 'trades' => $trades );
$was = static function ( array $trades, string $gateway = 'moksafowo_ecpay_credit' ) use ( $make, $fresh, $old ): int {
	$id    = $make( $gateway );
	$order = $fresh( $id );
	$order->update_meta_data( Keys::PAID_TRADES, $old( $id, $trades ) );
	$order->set_transaction_id( (string) end( $trades ) );
	$order->set_date_paid( time() );
	$order->set_status( 'processing' );
	$order->save();
	return $id;
};
$next = static fn( int $id ) => static fn() => $pay( $id, 'moksafowo-linepay', "BB{$id}" );
$id   = $was( array( 'O1' ) );
$got  = $told( $id, 'O1', $next( $id ) );
$ok( array( 1, 1, true ) === $got, '舊清單沒有金額、沒退過款：提醒', $got );
$id = $was( array( 'O1' ) );
$refund( $id, 100 );
$got = $told( $id, 'O1', $next( $id ) );
$ok( array( 0, 0, false ) === $got, '舊清單只有一筆、已全額退款：不提醒', $got );
$id = $was( array( 'O1' ) );
$refund( $id, 30 );
$got = $told( $id, 'O1', $next( $id ) );
$ok( array( 0, 1, true ) === $got, '舊清單沒有金額、退過一部分：寫備註、列入核對，不寄信', $got );
$id = $was( array( 'O1', 'O2' ) );
$refund( $id, 100 );
$got = $told( $id, 'O2', $next( $id ) );
$ok( array( 0, 1, true ) === $got, '舊清單有兩筆、退過 100：分不出退哪筆，寫備註、列入核對，不寄信', $got );
$id    = $was( array( 'P1' ), 'moksafowo_payuni_credit' );
$order = $fresh( $id );
$order->update_meta_data( Keys::PAYUNI_RECORDED_TRADES, array( 'order' => $id, 'trades' => array( 'P1' => array( 'amount' => 100, 'refunds' => array() ) ) ) );
$order->save();
$refund( $id, 30 );
$got = $told( $id, 'P1', $next( $id ) );
$ok( array( 1, 1, true ) === $got, 'PAYUNi 舊清單有金額、退過一部分：提醒', $got );
$id = $make( 'moksafowo-linepay', array( Keys::LINEPAY_CLOSED_TXNS => 'x' ) );
$order = $fresh( $id );
$order->update_meta_data( Keys::LINEPAY_CLOSED_TXNS, array( 'order' => $id, 'txns' => array( 'L1' ) ) );
$order->save();
$got = $told( $id, 'L1', $next( $id ) );
$ok( array( 0, 0, false ) === $got && $closed->invoke( null, $fresh( $id ), 'L1' ), '只在 LINE Pay 舊清單的：不提醒，也不再確認', $got );
$id    = $make( 'moksafowo_ecpay_credit' );
$order = $fresh( $id );
$order->update_meta_data( Keys::PAID_TRADES, $old( $id + 9999, array( 'C1' ) ) + array( 'detail' => array( 'C1' => array( 'via' => 'ECPay', 'amount' => 100.0, 'refunds' => array() ) ) ) );
$order->save();
$got = $told( $id, 'C1', $next( $id ) );
$ok( array( 0, 0, false ) === $got && $fresh( $id )->is_paid(), '清單是從別張單複製來的：不提醒，照常入帳', $got );

// 4. 舊版讀的是 order 和 trades 的值。
$id = $make( 'moksafowo_ecpay_credit' );
$pay( $id, 'moksafowo_ecpay_credit', '123456789' );
$refund( $id, 100 );
$pay( $id, 'moksafowo_payuni_credit', '987654321' );
$log = $fresh( $id )->get_meta( Keys::PAID_TRADES );
$ok( $id === $log['order'] && array( '123456789', '987654321' ) === $log['trades'], '清單的 order、trades 和舊版格式相同（全數字的編號也是字串）', $log );
$ok( array( '987654321' ) === array_map( 'strval', array_keys( $fresh( $id )->get_meta( Keys::PAYUNI_RECORDED_TRADES )['trades'] ) ), 'PAYUNi 舊欄位照樣有寫，只有 PAYUNi 的' );
// 舊版再寫入會丟掉 detail。
$order = $fresh( $id );
$order->update_meta_data( Keys::PAID_TRADES, $old( $id, $log['trades'] ) );
$order->save();
$ok( PaidOrder::is_closed( $fresh( $id ), '123456789' ) && ! PaidOrder::is_closed( $fresh( $id ), '987654321' ), '舊版寫過再回新版：收過的那筆不會再入帳' );
$order = $fresh( $id );
$list  = array_map( 'strval', range( 1001, 1025 ) );
$order->update_meta_data( Keys::PAID_TRADES, $old( $id, array_slice( $list, 0, 20 ) ) );
foreach ( array_slice( $list, 20 ) as $txn ) {
	PaidOrder::remember( $order, $txn );
}
$log = $order->get_meta( Keys::PAID_TRADES );
$ok( array_slice( $list, 5 ) === $log['trades'] && array() === array_diff( array_map( 'strval', array_keys( $log['detail'] ) ), $log['trades'] ), '超過 20 筆：兩格一起截，對得上', $log );

// 5. 正常付一次。
global $wpdb;
$mails   = 0;
$id      = $make( 'moksafowo_ecpay_credit' );
$order   = $fresh( $id );
$refunds = 0;
add_filter(
	'query',
	static function ( $sql ) use ( &$refunds ) {
		$refunds += str_contains( $sql, 'shop_order_refund' ) ? 1 : 0;
		return $sql;
	}
);
$from = $wpdb->num_queries;
PaidOrder::complete( $order, "AA{$id}" );
$used = $wpdb->num_queries - $from;
$ok( $order->is_paid() && 0 === $mails && ! $listed( $id ), '正常付一次：不寄信、不列入核對' );
WP_CLI::log( "查詢數 {$used}，其中查退款單 {$refunds}" ); // 和改之前比對用.

null === $kept_review ? delete_option( PaymentReview::OPTION ) : update_option( PaymentReview::OPTION, $kept_review );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
