<?php
/**
 * 整合測試（測試站 wp eval-file）：付款結果不明、重付換編號、入帳上鎖、重複扣款、運費公式。
 *
 * 1. TapPay 重付換編號：3D 驗證沒走完就重付（編號 A → B），A 之後才付款成功的通知要找得到訂單。
 *    負向對照：只記最新編號的訂單（舊資料的樣子），A 的通知找不到（舊行為）。
 * 2. 已用 B 付款的訂單又收到 A 的成功通知：寫「可能重複扣款」標記，同一筆重送只記一次。
 * 3. 結果不明時查單：查到成功、確定失敗、查不到，各自回 paid／failed／unknown；編號或金額對不上算 unknown。
 *    連線失敗時 Client 回 unknown=true。
 * 4. 確定失敗回補庫存：保留時扣過的才補，補過一次不再補。
 * 5. 入帳上鎖：同一張單兩份記憶體物件各呼叫一次 PaidOrder::complete，只入帳一次；鎖被佔用時不入帳。
 * 6. 運費公式用真的 WC_Eval_Math：四則運算、自家短代碼、壞公式回 null。
 *
 * 0. 付款通知沒有簽章：查不到、編號不同、連不上、紀錄說失敗、金額不同，都不入帳。
 *
 * 只建帶 _moksafowo_test=yes 的測試單與一個測試商品（SKU moksafowo-test-stock），不打任何金流：
 * 對 TapPay 的請求都用 pre_http_request 攔下。付款通知直接交給 IpnHandler::process_notify。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shipping\Helpers\EvaluateCost;
use Moksafowo\Modules\Tappay\Api\Client;
use Moksafowo\Modules\Tappay\Api\Helper;
use Moksafowo\Modules\Tappay\Api\IpnHandler;
use Moksafowo\Order\Meta\Keys;

$fail  = 0;
$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$fail ): void {
	if ( $ok ) {
		WP_CLI::log( "OK  {$label}" );
	} else {
		++$fail;
		WP_CLI::warning( "NG  {$label} {$detail}" );
	}
};
$fresh = static function ( int $id ): \WC_Order {
	clean_post_cache( $id );
	if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
		wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
	}
	wp_cache_flush();
	return wc_get_order( $id );
};
$make_order = static function ( ?\WC_Product $product = null ): \WC_Order {
	$order = wc_create_order();
	$order->set_payment_method( 'moksafowo_tappay_credit' );
	$order->set_billing_email( 'robustness-test@example.com' );
	if ( $product ) {
		$order->add_product( $product, 1, [ 'total' => '1000', 'subtotal' => '1000' ] );
	} else {
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'robustness test' );
		$fee->set_total( '1000' );
		$order->add_item( $fee );
	}
	$order->calculate_totals( false );
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_status( 'pending' );
	$order->save();
	return $order;
};
$fake_tappay = static function ( $response ) {
	return static function ( $pre, $args, $url ) use ( $response ) {
		if ( ! str_contains( (string) $url, 'tappaysdk.com' ) ) {
			return $pre;
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return [
			'headers'  => [],
			'body'     => (string) wp_json_encode( $response ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	};
};

// 通知直接交給 process_notify；查單時 TapPay 回 $record（預設照通知內容回一筆相符的紀錄）。
$notify = static function ( array $payload, $record = null ) use ( $fake_tappay ): string {
	if ( null === $record ) {
		$record = [
			'status'        => 2, // TapPay 查到最後一頁時回 2。
			'trade_records' => [
				[
					'rec_trade_id'  => $payload['rec_trade_id'] ?? '',
					'order_number'  => $payload['order_number'] ?? '',
					'amount'        => $payload['amount'] ?? 0,
					'record_status' => 0 === (int) ( $payload['status'] ?? -1 ) ? 1 : -1,
				],
			],
		];
	}
	$f = $fake_tappay( $record );
	add_filter( 'pre_http_request', $f, 10, 3 );
	[ $code, $text ] = IpnHandler::process_notify( $payload );
	remove_filter( 'pre_http_request', $f, 10 );
	return $code . ' ' . $text;
};

if ( '' === Helper::partner_key() ) {
	WP_CLI::error( 'TapPay 沒設 partner key，測不了。' );
}

// 0. 通知沒有簽章，要向 TapPay 查回相符的交易紀錄才採用。
$v  = $make_order();
$vn = Helper::build_order_number( $v );
Helper::remember_order_number( $v, $vn );
$v->save();
$vp  = [
	'rec_trade_id' => 'RV' . time(),
	'order_number' => $vn,
	'status'       => 0,
	'amount'       => 1000,
];
$res = $notify( $vp, [ 'status' => 2, 'msg' => 'no data' ] );
$check( '0 查不到交易紀錄的通知拒收', str_starts_with( $res, '400' ) && $fresh( $v->get_id() )->has_status( 'pending' ), $res );
$other = [ 'status' => 0, 'trade_records' => [ [ 'rec_trade_id' => $vp['rec_trade_id'], 'order_number' => $vn . 'X', 'amount' => 1000, 'record_status' => 1 ] ] ];
$res   = $notify( $vp, $other );
$check( '0 紀錄的訂單編號不同時拒收', str_starts_with( $res, '400' ) && $fresh( $v->get_id() )->has_status( 'pending' ), $res );
$res = $notify( $vp, new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
$check( '0 查單連不上回 503 讓 TapPay 重送', str_starts_with( $res, '503' ) && $fresh( $v->get_id() )->has_status( 'pending' ), $res );
$res = $notify( $vp, [ 'status' => 4, 'msg' => 'system busy' ] );
$check( '0 查單回錯誤碼也回 503', str_starts_with( $res, '503' ) && $fresh( $v->get_id() )->has_status( 'pending' ), $res );
$failed_record = [ 'status' => 2, 'trade_records' => [ [ 'rec_trade_id' => $vp['rec_trade_id'], 'order_number' => $vn, 'amount' => 1000, 'record_status' => -1 ] ] ];
$res           = $notify(
	[
		'rec_trade_id'  => $vp['rec_trade_id'],
		'order_number'  => $vn,
		'record_status' => 1,
		'amount'        => 1000,
	],
	$failed_record
);
$v = $fresh( $v->get_id() );
$check( '0 通知不帶 status、自填 record_status=1，紀錄是失敗時不入帳', ! $v->is_paid() && 'yes' !== $v->get_meta( Keys::SANDBOX_PAYMENT_HELD ), $res . ' ' . $v->get_status() );
$v->set_status( 'pending' );
$v->save();
$unpaid = [ 'status' => 0, 'trade_records' => [ [ 'rec_trade_id' => $vp['rec_trade_id'], 'order_number' => $vn, 'amount' => 1000, 'record_status' => -1 ] ] ];
$res    = $notify( $vp, $unpaid );
$v      = $fresh( $v->get_id() );
$check( '0 通知說成功、紀錄說失敗時不入帳', str_starts_with( $res, '200' ) && ! $v->is_paid(), $res . ' ' . $v->get_status() );
$w  = $make_order();
$wn = Helper::build_order_number( $w );
Helper::remember_order_number( $w, $wn );
$w->save();
$wp_ = [
	'rec_trade_id' => 'RW' . time(),
	'order_number' => $wn,
	'status'       => 0,
	'amount'       => 1000,
];
$res = $notify( $wp_, [ 'status' => 0, 'trade_records' => [ [ 'rec_trade_id' => $wp_['rec_trade_id'], 'order_number' => $wn, 'amount' => 1, 'record_status' => 1 ] ] ] );
$w   = $fresh( $w->get_id() );
$check( '0 紀錄金額跟訂單不同時轉保留', str_starts_with( $res, '200' ) && ! $w->is_paid() && $w->has_status( 'on-hold' ), $res . ' ' . $w->get_status() );
$res = $notify( $wp_ + [ 'auth_code' => 'FAKE01' ], [ 'status' => 2, 'trade_records' => [ [ 'rec_trade_id' => $wp_['rec_trade_id'], 'order_number' => $wn, 'amount' => 1000, 'record_status' => 1, 'auth_code' => 'REAL01' ] ] ] );
$w   = $fresh( $w->get_id() );
$check( '0 授權碼取自查回的紀錄，不取通知', 'REAL01' === (string) $w->get_meta( Keys::TAPPAY_AUTH_CODE ), (string) $w->get_meta( Keys::TAPPAY_AUTH_CODE ) );
$rf  = $make_order();
$rfn = Helper::build_order_number( $rf );
Helper::remember_order_number( $rf, $rfn );
$rf->set_status( 'refunded' );
$rf->save();
$res = $notify(
	[
		'rec_trade_id' => 'RR' . time(),
		'order_number' => $rfn,
		'status'       => 0,
		'amount'       => 1000,
	]
);
$check( '0 已退款訂單收到成功通知不改狀態', str_starts_with( $res, '200' ) && $fresh( $rf->get_id() )->has_status( 'refunded' ), $res . ' ' . $fresh( $rf->get_id() )->get_status() );
$check( '0 紀錄相符的成功通知有處理（入帳，或測試模式轉保留）', str_starts_with( $res, '200' ) && ( $w->is_paid() || 'yes' === $w->get_meta( Keys::SANDBOX_PAYMENT_HELD ) ), $res . ' ' . $w->get_status() );

// 1. 重付換編號後，舊編號的成功通知。
$o = $make_order();
$a = Helper::build_order_number( $o );
Helper::remember_order_number( $o, $a );
$o->update_meta_data( Keys::TAPPAY_REC_TRADE_ID, 'RA' . time() );
$o->save();
$b = Helper::build_order_number( $o, true ) . 'B';
Helper::remember_order_number( $o, $b );
$o->update_meta_data( Keys::TAPPAY_REC_TRADE_ID, 'RB' . time() );
$o->save();
$res = $notify(
	[
		'rec_trade_id' => 'RA' . time(),
		'order_number' => $a,
		'status'       => 0,
		'amount'       => 1000,
		'msg'          => 'Success',
	]
);
$o = $fresh( $o->get_id() );
$check( '1 舊編號的成功通知找得到訂單', str_starts_with( $res, '200' ), $res );
$check( '1 舊編號的成功通知有處理（入帳，或測試模式轉保留）', $o->is_paid() || 'yes' === $o->get_meta( Keys::SANDBOX_PAYMENT_HELD ), $o->get_status() );

$legacy = $make_order();
$la     = Helper::build_order_number( $legacy );
$lb     = Helper::build_order_number( $legacy, true ) . 'B';
$legacy->update_meta_data( Keys::TAPPAY_ORDER_NUMBER, $lb );
$legacy->save();
$res = $notify(
	[
		'rec_trade_id' => 'RL' . time(),
		'order_number' => $la . 'X',
		'status'       => 0,
		'amount'       => 1000,
	]
);
$check( '1 負向對照：沒記下的編號找不到訂單', str_starts_with( $res, '404' ), $res );

// 升級前送出的單（只有 TAPPAY_ORDER_NUMBER）重付後，舊編號一樣找得到。
$u  = $make_order();
$ua = Helper::build_order_number( $u );
$u->update_meta_data( Keys::TAPPAY_ORDER_NUMBER, $ua );
$u->save();
Helper::remember_order_number( $u, Helper::build_order_number( $u, true ) . 'B' );
$resolve = new \ReflectionMethod( IpnHandler::class, 'resolve_order' );
$found   = $resolve->invoke( null, $ua );
$check( '1 升級前的舊編號重付後仍找得到', $found instanceof \WC_Order && $found->get_id() === $u->get_id() );

// 2. 已付款（B）又收到 A 的成功通知。
$p = $make_order();
$pa = Helper::build_order_number( $p );
Helper::remember_order_number( $p, $pa );
$pb = Helper::build_order_number( $p, true ) . 'B';
Helper::remember_order_number( $p, $pb );
$p->set_transaction_id( 'RB-PAID' );
$p->update_meta_data( Keys::TAPPAY_REC_TRADE_ID, 'RB-PAID' );
$p->set_date_paid( time() );
$p->set_status( 'processing' );
$p->save();
$dup = [
	'rec_trade_id' => 'RA-EXTRA',
	'order_number' => $pa,
	'status'       => 0,
	'amount'       => 1000,
];
$res = $notify( $dup );
$p   = $fresh( $p->get_id() );
$check( '2 通知回 200', str_starts_with( $res, '200' ), $res );
if ( Helper::is_sandbox() ) {
	$check( '2 測試模式只記 log，不寫標記', '' === (string) $p->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) );
}
$check( '2 原本的交易編號沒被覆蓋', 'RB-PAID' === $p->get_meta( Keys::TAPPAY_REC_TRADE_ID ) );
// 正式模式的寫法直接呼叫：同一筆兩次只記一次、寄信一小時一封。
$mails     = 0;
$count_cb  = static function () use ( &$mails ) {
	++$mails;
	return true; // 不真的寄出。
};
add_filter( 'pre_wp_mail', $count_cb );
\Moksafowo\Modules\Shared\Gateways\PaidOrder::duplicate_payment( $p, 'TapPay', 'RA-EXTRA' );
\Moksafowo\Modules\Shared\Gateways\PaidOrder::duplicate_payment( $p, 'TapPay', 'RA-EXTRA' );
\Moksafowo\Modules\Shared\Gateways\PaidOrder::duplicate_payment( $p, 'TapPay', 'RA-EXTRA-2' );
remove_filter( 'pre_wp_mail', $count_cb );
$p     = $fresh( $p->get_id() );
$notes = array_filter( wc_get_order_notes( [ 'order_id' => $p->get_id() ] ), static fn( $n ) => str_contains( $n->content, 'RA-EXTRA' ) );
$check( '2 兩筆多出來的付款都記下', 'RA-EXTRA,RA-EXTRA-2' === $p->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ), (string) $p->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) );
$check( '2 同一筆重送只寫一次備註', 2 === count( $notes ), (string) count( $notes ) );
$check( '2 寄信一小時只一封', 1 === $mails, (string) $mails );

// 舊編號的失敗通知不動訂單（顧客已用新編號重付）。
$h  = $make_order();
$ha = Helper::build_order_number( $h );
Helper::remember_order_number( $h, $ha );
$hb = Helper::build_order_number( $h, true ) . 'B';
Helper::remember_order_number( $h, $hb );
$h->update_meta_data( Keys::TAPPAY_REC_TRADE_ID, 'RH-B' );
$h->save();
$res = $notify(
	[
		'rec_trade_id' => 'RH-A',
		'order_number' => $ha,
		'status'       => 10003,
		'amount'       => 1000,
		'msg'          => 'declined',
	]
);
$h = $fresh( $h->get_id() );
$check( '1 舊編號的失敗通知回 200 且不改狀態', str_starts_with( $res, '200' ) && $h->has_status( 'pending' ), $res . ' ' . $h->get_status() );
$check( '1 舊編號的失敗通知不換交易編號', 'RH-B' === $h->get_meta( Keys::TAPPAY_REC_TRADE_ID ) );

// 換新編號時清掉上一次的交易編號。
$t = $make_order();
Helper::remember_order_number( $t, Helper::build_order_number( $t ) );
$t->update_meta_data( Keys::TAPPAY_REC_TRADE_ID, 'RT-1' );
$t->save();
Helper::remember_order_number( $t, Helper::build_order_number( $t, true ) . 'B' );
$check( '1 換新編號清掉上一次的交易編號', '' === (string) $fresh( $t->get_id() )->get_meta( Keys::TAPPAY_REC_TRADE_ID ) );

// 3. 結果不明時查單。
$cases = [
	'paid'    => [ 'status' => 0, 'trade_records' => [ [ 'record_status' => 1, 'order_number' => 'Q1', 'amount' => 1000, 'rec_trade_id' => 'RQ1' ] ] ],
	'paid '   => [ 'status' => 2, 'trade_records' => [ [ 'record_status' => 0, 'order_number' => 'Q1', 'amount' => 1000, 'rec_trade_id' => 'RQ1' ] ] ],
	'failed'  => [ 'status' => 0, 'trade_records' => [ [ 'record_status' => -1, 'order_number' => 'Q1', 'amount' => 1000, 'rec_trade_id' => 'RQ1' ] ] ],
	'unknown' => [ 'status' => 0, 'trade_records' => [] ],
];
foreach ( $cases as $want => $body ) {
	$f = $fake_tappay( $body );
	add_filter( 'pre_http_request', $f, 10, 3 );
	$got = IpnHandler::resolve_unknown_charge( 'Q1', 1000 )['state'];
	remove_filter( 'pre_http_request', $f, 10 );
	$check( "3 查單 {$want}（status {$body['status']}）", trim( $want ) === $got, $got );
}
$f = $fake_tappay( $cases['paid'] );
add_filter( 'pre_http_request', $f, 10, 3 );
$check( '3 金額對不上算不明', 'unknown' === IpnHandler::resolve_unknown_charge( 'Q1', 999 )['state'] );
$check( '3 編號對不上算不明', 'unknown' === IpnHandler::resolve_unknown_charge( 'Q2', 1000 )['state'] );
remove_filter( 'pre_http_request', $f, 10 );
$f = $fake_tappay( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
add_filter( 'pre_http_request', $f, 10, 3 );
$r = Client::query_by_order_number( 'Q1' );
remove_filter( 'pre_http_request', $f, 10 );
$check( '3 連線逾時回 unknown', ! empty( $r['unknown'] ) && empty( $r['ok'] ) );

// 4. 確定失敗回補庫存。
$pid = wc_get_product_id_by_sku( 'moksafowo-test-stock' );
if ( ! $pid ) {
	$prod = new \WC_Product_Simple();
	$prod->set_name( 'Moksa test stock item' );
	$prod->set_sku( 'moksafowo-test-stock' );
	$prod->set_status( 'private' );
	$prod->set_regular_price( '1000' );
	$prod->update_meta_data( '_moksafowo_test', 'yes' );
	$prod->save();
	$pid = $prod->get_id();
}
$prod = wc_get_product( $pid );
$prod->set_manage_stock( true );
$prod->set_stock_quantity( 10 );
$prod->save();
$s = $make_order( $prod );
$s->update_status( 'on-hold', 'robustness test: unknown result' );
$check( '4 保留時扣庫存', 9 === (int) wc_get_product( $pid )->get_stock_quantity(), (string) wc_get_product( $pid )->get_stock_quantity() );
$apply = new \ReflectionMethod( IpnHandler::class, 'apply_status' );
$s     = $fresh( $s->get_id() );
$apply->invoke( null, $s, [ 'record_status' => -1, 'rec_trade_id' => 'RS1' ] );
$s->save();
$check( '4 確定失敗補回庫存', 10 === (int) wc_get_product( $pid )->get_stock_quantity(), (string) wc_get_product( $pid )->get_stock_quantity() );
$s = $fresh( $s->get_id() );
$apply->invoke( null, $s, [ 'record_status' => -1, 'rec_trade_id' => 'RS1' ] );
$check( '4 再失敗一次不多補', 10 === (int) wc_get_product( $pid )->get_stock_quantity(), (string) wc_get_product( $pid )->get_stock_quantity() );

// 5. 入帳上鎖與重讀。
$count = 0;
$cb    = static function () use ( &$count ): void {
	++$count;
};
add_action( 'woocommerce_payment_complete', $cb );
$l     = $make_order();
$copy1 = wc_get_order( $l->get_id() );
$copy2 = wc_get_order( $l->get_id() );
$r1    = PaidOrder::complete( $copy1, 'LOCK-1' );
$r2    = PaidOrder::complete( $copy2, 'LOCK-2' );
$check( '5 兩份物件只入帳一次', true === $r1 && false === $r2 && 1 === $count, "r1={$r1} r2={$r2} count={$count}" );
$check( '5 交易編號是第一次的', 'LOCK-1' === $fresh( $l->get_id() )->get_transaction_id() );
$held = $make_order();
\Moksafowo\Modules\Shared\Lock::acquire( 'moksafowo_paid_' . $held->get_id(), 120 );
$t0 = microtime( true );
$r3 = PaidOrder::complete( $held, 'LOCK-3' );
\Moksafowo\Modules\Shared\Lock::release( 'moksafowo_paid_' . $held->get_id() );
$check( '5 鎖被佔用時不入帳', false === $r3 && ! $fresh( $held->get_id() )->is_paid(), sprintf( '等了 %.1f 秒', microtime( true ) - $t0 ) );
$retry_args = [ $held->get_id(), 'LOCK-3', 'moksafowo_tappay_credit', 1, '1000' ];
$check( '5 鎖被佔用時排了重試', as_has_scheduled_action( PaidOrder::RETRY_HOOK, $retry_args, 'moksa-for-woocommerce' ) );
PaidOrder::retry( $held->get_id(), 'LOCK-3' );
$held = $fresh( $held->get_id() );
$check( '5 重試時入帳', $held->is_paid() && 'LOCK-3' === $held->get_transaction_id(), $held->get_status() );
as_unschedule_all_actions( PaidOrder::RETRY_HOOK, $retry_args, 'moksa-for-woocommerce' );
remove_action( 'woocommerce_payment_complete', $cb );

// 6. 運費公式（真的 WC_Eval_Math）。
$formulas = [
	[ '100 + 2 * 3', [], 106.0 ],
	[ '60 + [moksafowo_addfee qty="10"]', [ 'qty' => 3 ], 90.0 ],
	[ '100 + 2 * [qty]', [ 'qty' => 3 ], null ],
	[ '[moksafowo_addfee temp_2="150"] + 10', [ 'temps' => [ 2 ] ], 160.0 ],
	[ '[ry_addfee temp_2="150"]', [ 'temps' => [ 2 ] ], 150.0 ],
	[ '( 50 + 30 ) / 2', [], 40.0 ],
	[ '0', [], 0.0 ],
	[ '100 +', [], null ],
	[ '100 + [unknown_code]', [], null ],
	[ '[moksafowo_addfee temp_2="150"] [gallery]', [ 'temps' => [ 2 ] ], null ],
];
foreach ( $formulas as [ $formula, $args, $want ] ) {
	$got = EvaluateCost::try_evaluate( $formula, $args );
	$check( '6 公式 ' . $formula, $want === $got, var_export( $got, true ) );
}

WP_CLI::log( 0 === $fail ? '全部通過' : "{$fail} 項失敗" );
