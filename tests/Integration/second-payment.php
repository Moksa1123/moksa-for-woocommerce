<?php
/**
 * 整合測試（wp eval-file）：已付款的訂單又收到付款成功通知，以及後台的付款核對清單。
 *
 * 1. 序號不同：寫備註、寄信、列入核對；狀態、原交易序號、退款用的序號不變。同一筆再送不重複。
 * 2. 序號相同，或訂單原本沒有交易序號：不動。
 * 3. 已退款的訂單也會通知。
 * 4. 測試模式：只記 log，不寫備註、不寄信、不列入核對。
 * 5. 藍新定期定額：第一期扣款通知比建立委託先到、首期另外刷卡付清後才收到建立委託，都不算重複付款。
 * 6. 核對清單：後來入帳和已刪除的訂單會移除，重複付款的留著；解除安裝會刪掉這個設定。
 *
 * 訂單帶 _moksafowo_test=yes。會攔下所有信件，並在結束時還原核對清單。
 *
 * @package Moksafowo
 */

namespace SpringDevs\Subscription\Illuminate {
	if ( ! class_exists( Helper::class ) ) {
		// WPSubscription 的替身：只給「有開辦費的訂閱」那一段用。
		final class Helper {
			public static array $rows = array();

			public static function get_subscriptions_from_order( $order_id ): array {
				return self::$rows[ $order_id ] ?? array();
			}
		}
		final class Action {}
	}
}

namespace {

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Ecpay\Api\BindHandler;
use Moksafowo\Modules\Newebpay\Api\Helper as NewebpayHelper;
use Moksafowo\Modules\Newebpay\Api\PeriodHandler;
use Moksafowo\Modules\Newebpay\Api\SignupMandate;
use Moksafowo\Modules\Newebpay\PeriodMath;
use Moksafowo\Modules\Payuni\Api\PaymentResponse;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Settings\Memo;
use Moksafowo\Settings\OptionRegistry;

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

$mails = 0;
add_filter(
	'pre_wp_mail',
	static function () use ( &$mails ) {
		++$mails;
		return true;
	}
);
add_filter( 'pre_option_moksafowo_ecpay_sandbox_enabled', static fn() => 'no' );
// 核對清單整站只有一份；這支測試改用自己的，和別的測試同時跑才不會互相清掉。
$review = 'moksafowo_test_review_' . getmypid();
add_filter( 'pre_option_' . PaymentReview::OPTION, static fn() => get_option( $review, array() ) );
add_filter(
	'pre_update_option_' . PaymentReview::OPTION,
	static function ( $value, $old ) use ( $review ) {
		update_option( $review, $value );
		return $old;
	},
	10,
	2
);

$make  = static function ( string $gateway, ?string $paid_with ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $gateway );
	$order->set_payment_method_title( 'TEST' );
	$order->set_total( 100 );
	$order->update_meta_data( Keys::PAYUNI_TRADE_NO, 'TRADE-A' );
	$order->update_meta_data( Keys::ECPAY_TRADE_NO, 'TRADE-A' );
	$order->save();
	if ( null !== $paid_with ) {
		$order->payment_complete( $paid_with );
	}
	return $order->get_id();
};
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$notes  = static fn( int $id ): int => count( wc_get_order_notes( array( 'order_id' => $id ) ) );
$listed = static function ( int $id ): array {
	wp_cache_flush();
	return array_keys( get_option( PaymentReview::OPTION, array() )[ $id ] ?? array() );
};

require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

$paths = array(
	'LINE Pay 等共用入帳' => array( 'moksafowo-linepay', '', static fn( int $id, string $no ) => PaidOrder::complete( wc_get_order( $id ), $no ) ),
	'PAYUNi'         => array(
		'moksafowo_payuni_credit',
		Keys::PAYUNI_TRADE_NO,
		static fn( int $id, string $no ) => PaymentResponse::apply_backend_result(
			wc_get_order( $id ),
			array(
				'Status'      => 'SUCCESS',
				'TradeStatus' => '1',
				'TradeNo'     => $no,
				'MerTradeNo'  => $id . 'X',
				'TradeAmt'    => '100',
				'PaymentType' => '1',
			)
		),
	),
	'綠界站內付'          => array(
		'moksafowo_ecpay_credit',
		Keys::ECPAY_TRADE_NO,
		static fn( int $id, string $no ) => BindHandler::apply_result(
			wc_get_order( $id ),
			array(
				'RtnCode'   => 1,
				'OrderInfo' => array(
					'TradeStatus' => '1',
					'TradeNo'     => $no,
					'TradeAmt'    => 100,
				),
			)
		),
	),
);

$ids = array();
foreach ( $paths as $name => [ $gateway, $trade_key, $send ] ) {
	$id     = $make( $gateway, 'TRADE-A' );
	$ids[]  = $id;
	$status = $fresh( $id )->get_status();
	$mails  = 0;

	$send( $id, 'TRADE-A' );
	$ok( 0 === $mails && array() === $listed( $id ), "{$name}：序號相同不通知" );

	$send( $id, 'TRADE-B' );
	$order = $fresh( $id );
	$ok( 1 === $mails && array( 'duplicate' ) === $listed( $id ), "{$name}：序號不同會寄信並列入核對" );
	$ok( $order->get_status() === $status && 'TRADE-A' === $order->get_transaction_id(), "{$name}：狀態與原交易序號不變" );
	if ( '' !== $trade_key ) {
		$ok( 'TRADE-A' === $order->get_meta( $trade_key ), "{$name}：退款用的序號不變" );
	}
	$alerted = (string) $order->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED );

	$send( $id, 'TRADE-B' );
	$ok( 1 === $mails && $fresh( $id )->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) === $alerted, "{$name}：同一筆再送不重複通知" );
}

$blank  = $make( 'moksafowo-linepay', '' );
$ids[]  = $blank;
$before = $notes( $blank );
PaidOrder::complete( wc_get_order( $blank ), 'TRADE-B' );
$ok( $notes( $blank ) === $before && array() === $listed( $blank ), '訂單沒有交易序號：不通知' );

$refunded = $make( 'moksafowo-linepay', 'TRADE-A' );
$ids[]    = $refunded;
wc_get_order( $refunded )->update_status( 'refunded' );
PaidOrder::complete( wc_get_order( $refunded ), 'TRADE-B' );
$ok( array( 'duplicate' ) === $listed( $refunded ) && 'refunded' === $fresh( $refunded )->get_status(), '已退款的訂單：通知，狀態不變' );

// 測試模式。
foreach (
	array(
		'moksafowo-linepay'       => array( 'moksafowo_linepay_sandboxmode_enabled', $paths['LINE Pay 等共用入帳'][2] ),
		'moksafowo_newebpay_atm'  => array( 'moksafowo_newebpay_sandbox_enabled', $paths['LINE Pay 等共用入帳'][2] ),
		'moksafowo_shopline_card' => array( 'moksafowo_shopline_payments_sandbox_enabled', $paths['LINE Pay 等共用入帳'][2] ),
		'moksafowo_payuni_credit' => array( 'moksafowo_payuni_payment_testmode_enabled', $paths['PAYUNi'][2] ),
	) as $gateway => [ $option, $send ]
) {
	$id    = $make( $gateway, 'TRADE-A' );
	$ids[] = $id;
	$mails = 0;
	$had   = get_option( $option, null );
	update_option( $option, 'yes' );
	Memo::flush();
	$line = Moksafowo\Modules\Linepay\LinePay::env_status();
	// LINE Pay 的設定一個請求只讀一次，直接換。
	Moksafowo\Modules\Linepay\LinePay::$env_status = 'sandbox';
	$send( $id, 'TRADE-B' );
	Moksafowo\Modules\Linepay\LinePay::$env_status = $line;
	null === $had ? delete_option( $option ) : update_option( $option, $had );
	Memo::flush();
	$ok( 0 === $mails && array() === $listed( $id ) && '' === (string) $fresh( $id )->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) && 'TRADE-A' === $fresh( $id )->get_transaction_id(), "{$gateway} 測試模式：只記 log" );
}

// 藍新定期定額。
$opts = array(
	'moksafowo_newebpay_sandbox_enabled' => 'no',
	'moksafowo_newebpay_merchant_id'     => 'MS1',
	'moksafowo_newebpay_hash_key'        => str_repeat( 'k', 32 ),
	'moksafowo_newebpay_hash_iv'         => str_repeat( 'i', 16 ),
);
foreach ( $opts as $name => $value ) {
	add_filter( "pre_option_{$name}", static fn() => $value );
}
add_filter(
	'pre_http_request',
	static fn( $r, $a, $url ) => false === strpos( $url, 'period/query' ) ? $r : array(
		'headers'  => array(),
		'cookies'  => array(),
		'filename' => '',
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'body'     => wp_json_encode(
			array(
				// 查詢回應是 JSON 加密，跟送出時的格式不同。
				'period' => bin2hex( openssl_encrypt( '{"Status":"SUCCESS","Message":"OK","Result":{"Status":1,"AlreadyTimes":1}}', 'aes-256-cbc', str_repeat( 'k', 32 ), OPENSSL_RAW_DATA, str_repeat( 'i', 16 ) ) ),
			)
		),
	),
	PHP_INT_MAX,
	3
);
$route    = ( new ReflectionClass( PeriodHandler::class ) )->getMethod( 'route' );
$notice   = static function ( int $id, array $result ) use ( $route ): void {
	wp_cache_flush();
	$route->invoke(
		null,
		array(
			'Status'  => 'SUCCESS',
			'Message' => 'OK',
			'Result'  => $result + array(
				'MerchantID'      => 'MS1',
				'MerchantOrderNo' => (string) wc_get_order( $id )->get_meta( Keys::NEWEBPAY_PERIOD_ORDER_NO ),
				'PeriodNo'        => 'P' . $id,
				'RespondCode'     => '00',
				'PeriodAmt'       => 100,
				'AuthTimes'       => 12,
				'DateArray'       => wp_date( 'Y-m-d', time() + 40 * DAY_IN_SECONDS ),
			),
		)
	);
};
$prepare  = static function ( ?string $paid_with ) use ( $make ): int {
	$id    = $make( 'moksafowo_newebpay_credit_period', $paid_with );
	$order = wc_get_order( $id );
	$mtn   = NewebpayHelper::generate_merchant_order_no( $id );
	NewebpayHelper::remember_related_mtn( $order, $mtn );
	$order->update_meta_data( Keys::NEWEBPAY_PERIOD_ORDER_NO, $mtn );
	$order->save();
	return $id;
};
$creation = array(
	'TradeNo'  => 'CREATE-1',
	'AuthTime' => '20261223101010',
);

$id    = $prepare( null );
$ids[] = $id;
$notice(
	$id,
	array(
		'TradeNo'      => 'CHARGE-1',
		'AlreadyTimes' => 1,
		'AuthAmt'      => 100,
		'TotalTimes'   => 12,
		'OrderNo'      => wc_get_order( $id )->get_meta( Keys::NEWEBPAY_PERIOD_ORDER_NO ) . '_1',
	)
);
$ok( $fresh( $id )->is_paid() && 'CHARGE-1' === $fresh( $id )->get_transaction_id(), '藍新定期定額：第一期扣款通知先到，入帳' );
$mails = 0;
$notice( $id, $creation );
$ok( 0 === $mails && array() === $listed( $id ) && 'CHARGE-1' === $fresh( $id )->get_transaction_id(), '藍新定期定額：建立委託後到，不算重複付款' );

$id      = $prepare( null );
$ids[]   = $id;
$order   = wc_get_order( $id );
$product = new WC_Order_Item_Product();
$product->set_props(
	array(
		'name'     => 'TEST',
		'quantity' => 1,
		'total'    => 100,
	)
);
$order->add_item( $product );
$fee = new WC_Order_Item_Fee();
$fee->set_props(
	array(
		'name'  => PeriodMath::SIGNUP_FEE_NAME,
		'total' => 50,
	)
);
$order->add_item( $fee );
$order->set_total( 150 );
$order->save();
$subscription = wp_insert_post(
	array(
		'post_title'  => 'TEST',
		'post_status' => 'draft',
	)
);
wc_update_order_item_meta(
	$product->get_id(),
	'_subscrpt_meta',
	array(
		'type' => 'months',
		'time' => 1,
	)
);
update_post_meta( $subscription, '_subscrpt_order_item_id', $product->get_id() );
update_post_meta( $subscription, '_subscrpt_price', 100 );
\SpringDevs\Subscription\Illuminate\Helper::$rows[ $id ] = array(
	(object) array(
		'type'            => 'new',
		'subscription_id' => $subscription,
	),
);
$order->payment_complete( 'CARD-1' );
$ok( SignupMandate::pending( $fresh( $id ) ), '藍新定期定額：首期另外刷卡付清，等建立委託（測試前提）' );
$mails = 0;
$notice( $id, $creation );
$ok( 'P' . $id === $fresh( $id )->get_meta( Keys::NEWEBPAY_PERIOD_NO ), '藍新定期定額：首期付清後記下委託' );
$ok( 0 === $mails && array() === $listed( $id ) && 'CARD-1' === $fresh( $id )->get_transaction_id(), '藍新定期定額：首期付清後才建立委託，不算重複付款' );
$notice( $id, $creation );
$ok( 0 === $mails && array() === $listed( $id ), '藍新定期定額：建立委託通知重送，不算重複付款' );
wp_delete_post( $subscription, true );

// 核對清單。
$waiting = $make( 'moksafowo-linepay', null );
$later   = $make( 'moksafowo-linepay', null );
$deleted = $make( 'moksafowo-linepay', null );
$ids     = array_merge( $ids, array( $waiting, $later ) );
foreach ( array( $waiting, $later, $deleted ) as $id ) {
	PaymentReview::add( wc_get_order( $id ), 'T' . $id );
}
PaymentReview::add_duplicate( wc_get_order( $later ), 'X' );
wc_get_order( $later )->payment_complete( 'Z' );
wc_get_order( $deleted )->delete( true );
wp_set_current_user( (int) ( get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
)[0] ?? 0 ) );
ob_start();
PaymentReview::render();
$html = (string) ob_get_clean();
$ok( array( 'unrecorded' ) === $listed( $waiting ) && false !== strpos( $html, '>#' . $waiting . '<' ), '還沒入帳的留在清單' );
$ok( array( 'unrecorded', 'duplicate' ) === $listed( $later ), '後來是別筆付清：沒能入帳的那筆和重複付款都留著' );
$ok( array() === $listed( $deleted ), '訂單已刪除：移出清單' );
// 清單在這支測試裡改存到 $review，所以看 $review 有沒有登記，再看正式名稱是不是也會登記。
$ok( in_array( $review, OptionRegistry::names(), true ) && OptionRegistry::ours( PaymentReview::OPTION ), '解除安裝會刪掉核對清單' );

// 清單的鎖一直被別的請求拿著，清單也寫不進去：訂單備註和通知信照樣要有。
$id    = $make( 'moksafowo-linepay', 'TRADE-A' );
$ids[] = $id;
$block = static fn( $value, $old ) => $old;
WP_Upgrader::create_lock( 'moksafowo_payment_review', 120 );
add_filter( 'pre_update_option_' . $review, $block, 10, 2 );
$before = array( $notes( $id ), $mails );
PaidOrder::complete( $fresh( $id ), 'TRADE-B' );
remove_filter( 'pre_update_option_' . $review, $block, 10 );
WP_Upgrader::release_lock( 'moksafowo_payment_review' );
$text = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
$ok( array() === $listed( $id ), '清單寫不進去：這筆不在清單（前提）' );
$ok( $before[0] + 1 === $notes( $id ) && str_contains( $text, 'TRADE-B' ), '清單寫不進去：訂單備註照樣寫' );
$ok( $before[1] + 1 === $mails, '清單寫不進去：通知信照樣寄' );

delete_option( $review );
WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );

}
