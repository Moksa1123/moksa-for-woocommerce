<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要先啟用 WooCommerce Subscriptions 和 PAYUNi 信用卡）：
 * 顧客重新訂閱時，訂單同時關聯「新的訂閱」和「原本那個訂閱」。付款只能影響新的。
 *
 * 關聯照 WooCommerce Subscriptions 結帳時的做法建立。不連線，對外的要求只記網址。
 * 做完刪掉自己建的訂單和訂閱。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\CardRevocation;
use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Newebpay\Api\PeriodHandler;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Modules\Payuni\Api\PaymentResponse;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! function_exists( 'wcs_create_renewal_order' ) ) {
	WP_CLI::error( '只在本機、啟用 WooCommerce Subscriptions 的測試站跑' );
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
$sent = array();
add_filter( 'pre_wp_mail', '__return_true' );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent ) {
		$sent[] = $url;
		return new WP_Error( 'test', 'no network' );
	},
	PHP_INT_MAX,
	3
);

/** 執行排好的那個撤銷排程，等於過了一天；回傳它的參數，沒有排程回 null。 */
$day = static function ( int $id ): ?array {
	$found = as_get_scheduled_actions( array( 'hook' => CardRevocation::HOOK, 'args' => array( $id ), 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 5 ) );
	if ( 1 !== count( $found ) ) {
		return null;
	}
	ActionScheduler::runner()->process_action( array_key_first( $found ), 'test' );
	return reset( $found )->get_args();
};

$made = array();
$user = get_user_by( 'login', 'wcs-renewal-test' );
$user = $user ? $user->ID : wp_insert_user(
	array(
		'user_login' => 'wcs-renewal-test',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'wcs-renewal@example.com',
	)
);

$order = static function ( string $gateway ) use ( $user, &$made ): WC_Order {
	$one = wc_create_order( array( 'customer_id' => $user ) );
	$one->set_payment_method( $gateway );
	$one->set_total( '100' );
	$one->save();
	$made[] = $one->get_id();
	return $one;
};
$subscribe = static function ( WC_Order $parent, string $gateway, string $card = '' ) use ( $user, &$made ): int {
	$sub = wcs_create_subscription(
		array(
			'order_id'         => $parent->get_id(),
			'customer_id'      => $user,
			'billing_period'   => 'month',
			'billing_interval' => 1,
			'start_date'       => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
		)
	);
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( '月費' );
	$fee->set_total( '100' );
	$sub->add_item( $fee );
	$sub->calculate_totals();
	$sub->set_payment_method( $gateway );
	$sub->set_requires_manual_renewal( false );
	if ( '' !== $card ) {
		$sub->update_meta_data( OrderMeta::CREDIT_TOKEN_ID, $card );
	}
	$sub->save();
	$made[] = $sub->get_id();
	return $sub->get_id();
};
/** 重新訂閱的訂單：先建新訂閱，再把訂單和新訂閱都關聯到原本那個。 */
$resubscribe = static function ( int $old, string $gateway ) use ( $order, $subscribe ): array {
	$again = $order( $gateway );
	$new   = $subscribe( $again, $gateway );
	WCS_Related_Order_Store::instance()->add_relation( $again, wcs_get_subscription( $old ), 'resubscribe' );
	WCS_Related_Order_Store::instance()->add_relation( wcs_get_subscription( $new ), wcs_get_subscription( $old ), 'resubscribe' );
	return array( $again->get_id(), $new );
};

// 1. 藍新定期定額：第一次訂閱可以用，同樣內容的重新訂閱也要可以用。
$first = $order( CreditPeriod::GATEWAY_ID );
$old   = $subscribe( $first, CreditPeriod::GATEWAY_ID );
$plan  = CreditPeriod::schedule_for_order( wc_get_order( $first->get_id() ) );
$ok( is_array( $plan ), '藍新定期定額：第一次訂閱可以用', $plan );
wcs_get_subscription( $old )->update_status( 'cancelled' );
list( $again ) = $resubscribe( $old, CreditPeriod::GATEWAY_ID );
$plan          = CreditPeriod::schedule_for_order( wc_get_order( $again ) );
$ok( is_array( $plan ), '藍新定期定額：重新訂閱可以用', $plan );

// 2. PAYUNi：原本的訂閱結束時已經撤銷過舊卡，重新訂閱付款時不再撤一次，也不寫新卡。
$old  = $subscribe( $order( Credit::GATEWAY_ID ), Credit::GATEWAY_ID, 'OLDCARD' );
$sent = array();
wcs_get_subscription( $old )->update_status( 'cancelled' );
$day( $old );
$ok( 1 === count( $sent ), 'PAYUNi：訂閱結束一天後撤銷舊卡一次', $sent );
list( $again, $new ) = $resubscribe( $old, Credit::GATEWAY_ID );
$notes               = count( wc_get_order_notes( array( 'order_id' => $old ) ) );
$sent                = array();
PaymentResponse::apply_backend_result(
	wc_get_order( $again ),
	array(
		'Status'      => 'SUCCESS',
		'TradeStatus' => '1',
		'TradeNo'     => 'T' . $again,
		'TradeAmt'    => '100',
		'PaymentType' => '1',
		'CreditHash'  => 'NEWCARD',
		'Card4No'     => '4242',
	)
);
$ok( wc_get_order( $again )->is_paid() && 'NEWCARD' === wcs_get_subscription( $new )->get_meta( OrderMeta::CREDIT_TOKEN_ID ), 'PAYUNi：重新訂閱付清，新的訂閱拿到新卡' );
$card = (string) wcs_get_subscription( $old )->get_meta( OrderMeta::CREDIT_TOKEN_ID );
$ok( 'OLDCARD' === $card, 'PAYUNi：原本的訂閱不寫新卡', $card );
$added = count( wc_get_order_notes( array( 'order_id' => $old ) ) ) - $notes;
$ok( array() === $sent && 0 === $added && null === $day( $old ), 'PAYUNi：付款時不再撤銷舊卡，也不再排，原本的訂閱沒有多出備註', array( $sent, $added ) );

// 3. 原本的訂閱是「待取消」時重新訂閱：一樣不寫新卡。
$soon = static function ( string $card ) use ( $order, $subscribe ): int {
	$id  = $subscribe( $order( Credit::GATEWAY_ID ), Credit::GATEWAY_ID, $card );
	$sub = wcs_get_subscription( $id );
	$sub->update_dates( array( 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS ) ) );
	$sub->update_status( 'active' );
	$sub->update_status( 'pending-cancel' );
	return $id;
};
$old = $soon( 'OLDCARD3' );
$ok( 'pending-cancel' === wcs_get_subscription( $old )->get_status(), '待取消：準備好', wcs_get_subscription( $old )->get_status() );
list( $again, $new ) = $resubscribe( $old, Credit::GATEWAY_ID );
Subscriptions::store_payment_meta( wc_get_order( $again ), array( OrderMeta::CREDIT_TOKEN_ID => 'NEWCARD3' ) );
$cards = array( wcs_get_subscription( $old )->get_meta( OrderMeta::CREDIT_TOKEN_ID ), wcs_get_subscription( $new )->get_meta( OrderMeta::CREDIT_TOKEN_ID ) );
$ok( array( 'OLDCARD3', 'NEWCARD3' ) === $cards, 'PAYUNi：待取消的原本訂閱不寫新卡，新的訂閱拿到', $cards );

// 4. 站上已有的資料：原本的訂閱和新的訂閱存著同一張卡。原本的結束或刪除時，新的還在用，不能撤銷。
$old = $soon( 'SAMECARD' );
$new = $subscribe( $order( Credit::GATEWAY_ID ), Credit::GATEWAY_ID, 'SAMECARD' );
wcs_get_subscription( $new )->update_status( 'active' );
$sent = array();
wcs_get_subscription( $old )->update_status( 'cancelled' );
$day( $old );
$ok( array() === $sent && 'cancelled' === wcs_get_subscription( $old )->get_status(), '同一張卡：原本的訂閱從待取消變已取消，一天後也不撤銷', $sent );
wcs_get_subscription( $old )->delete( false );
$ok( array() === $sent, '同一張卡：原本的訂閱丟回收筒，不撤銷', $sent );
$gone = wc_get_order( $old );
$gone && $gone->delete( true );
$ok( array() === $sent && ! wc_get_order( $old ), '同一張卡：原本的訂閱永久刪除，不撤銷', $sent );
wcs_get_subscription( $new )->update_status( 'cancelled' );
$day( $new );
$ok( 1 === count( $sent ), '同一張卡：最後一個訂閱取消，一天後撤銷一次', $sent );

// 5. 藍新定期定額：新的委託單號只寫進新的訂閱；原本的訂閱取消時，終止的是原本的委託。
$ended = array();
add_filter(
	'pre_http_request',
	static function ( $pre ) use ( &$ended ) {
		foreach ( debug_backtrace() as $frame ) {
			if ( 'alter_status' === $frame['function'] ) {
				$ended[] = array_slice( $frame['args'], 0, 3 );
			}
		}
		return $pre;
	},
	1
);
$old = $subscribe( $order( CreditPeriod::GATEWAY_ID ), CreditPeriod::GATEWAY_ID );
$sub = wcs_get_subscription( $old );
$sub->update_meta_data( Keys::NEWEBPAY_PERIOD_NO, 'PERIODOLD' );
$sub->update_meta_data( Keys::NEWEBPAY_PERIOD_ORDER_NO, 'ORDEROLD' );
$sub->update_dates( array( 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS ) ) );
$sub->save();
list( $again, $new ) = $resubscribe( $old, CreditPeriod::GATEWAY_ID );
( new ReflectionMethod( PeriodHandler::class, 'bind_mandate' ) )->invoke( null, wc_get_order( $again ), 'PERIODNEW', 'ORDERNEW', '' );
$nos = array_map( static fn( $id ) => wcs_get_subscription( $id )->get_meta( Keys::NEWEBPAY_PERIOD_NO ), array( $old, $new ) );
$ok( array( 'PERIODOLD', 'PERIODNEW' ) === $nos, '藍新定期定額：新的委託單號只寫進新的訂閱', $nos );
PeriodHandler::terminate( wcs_get_subscription( $old ) );
$ok( array( array( 'ORDEROLD', 'PERIODOLD', 'terminate' ) ) === $ended, '藍新定期定額：原本的訂閱取消，只終止原本的委託', $ended );

// 6. 其他關聯不變：續訂、換方案、一張單多個訂閱、變更付款方式（傳進來的就是訂閱）。
$ids   = static function ( WC_Order $one ): array {
	$found = array_map( static fn( $sub ) => $sub->get_id(), Subscriptions::subscriptions_for( wc_get_order( $one->get_id() ) ) );
	sort( $found );
	return $found;
};
$first = $order( Credit::GATEWAY_ID );
$one   = $subscribe( $first, Credit::GATEWAY_ID );
$two   = $subscribe( $first, Credit::GATEWAY_ID );
$ok( array( $one, $two ) === $ids( $first ), '一張單兩個訂閱：兩個都拿到', $ids( $first ) );
$bill   = wcs_create_renewal_order( wcs_get_subscription( $one ) );
$made[] = $bill->get_id();
$ok( array( $one ) === $ids( $bill ), '續訂單：拿到它的訂閱', $ids( $bill ) );
$swap = $order( Credit::GATEWAY_ID );
WCS_Related_Order_Store::instance()->add_relation( $swap, wcs_get_subscription( $two ), 'switch' );
$ok( array( $two ) === $ids( $swap ), '換方案的訂單：拿到被換的訂閱', $ids( $swap ) );
$ok( array( $one ) === $ids( wcs_get_subscription( $one ) ), '變更付款方式：就是這個訂閱', $ids( wcs_get_subscription( $one ) ) );

// 7. 只有訂單、還沒有新訂閱的重新訂閱單：不動原本的訂閱，仍算訂閱的訂單。
$bare   = wcs_create_resubscribe_order( wcs_get_subscription( $old ) );
$made[] = $bare->get_id();
$ok( array() === $ids( $bare ) && Subscriptions::order_has_subscription( wc_get_order( $bare->get_id() ) ), '手動建的重新訂閱單：沒有要寫的訂閱，仍算訂閱的訂單', $ids( $bare ) );

foreach ( array_reverse( $made ) as $id ) {
	$one = wc_get_order( $id );
	$one && $one->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
