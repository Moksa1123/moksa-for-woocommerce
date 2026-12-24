<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要先啟用 WooCommerce Subscriptions）：
 * 重新訂閱付清時，訂閱外掛會把「待取消」的舊訂閱改成已取消，一天後才撤銷舊卡。
 * 新訂閱要用的卡不能被撤銷：PAYUNi、綠界綁卡、LINE Pay、TapPay（直接付款、3-D 驗證）、SLP。
 *
 * 每家四種：換新卡、同一張卡、先待確認再付清（換新卡、同一張卡）。最後取消新訂閱，一天後撤銷。
 * 「同一張卡」指金流給的識別碼和舊的相同；各家實際上會不會給相同的，這裡不判斷。
 * LINE Pay 只跑「存金鑰、付清」兩步，順序和確認付款的程式相同。不連線。做完刪掉自己建的訂單和訂閱。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\CardRevocation;
use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Ecpay\Api\BindHandler;
use Moksafowo\Modules\Payuni\Api\PaymentResponse;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\ShoplinePayments\Api\WebhookHandler;
use Moksafowo\Modules\Tappay\Api\IpnHandler;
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
add_filter( 'pre_wp_mail', '__return_true' );
foreach ( array( 'ecpay', 'tappay', 'shopline_payments', 'payuni_payment' ) as $one ) {
	add_filter( "pre_option_moksafowo_{$one}_sandbox_enabled", static fn() => 'no' );
}
add_filter( 'pre_option_moksafowo_linepay_subscriptions_enabled', static fn() => 'yes' );
add_filter( 'pre_option_moksafowo_shopline_payments_merchant_id', static fn() => 'LOCALTEST' );
add_filter( 'pre_option_moksafowo_shopline_payments_api_key', static fn() => 'LOCALTEST' );
add_filter( 'pre_option_moksafowo_tappay_partner_key', static fn() => 'LOCALTEST' );
add_filter( 'pre_option_moksafowo_tappay_merchant_id', static fn() => 'LOCALTEST' );

// 送出的內容多半加密，所以從呼叫 revoke() 時給的參數看撤銷哪張卡。
$revoked = array();
add_filter(
	'pre_http_request',
	static function () use ( &$revoked ) {
		foreach ( debug_backtrace() as $frame ) {
			if ( 'revoke' === $frame['function'] && str_ends_with( $frame['class'] ?? '', 'SubscriptionRenewal' ) ) {
				$revoked = array_merge( $revoked, array_filter( $frame['args'], 'is_string' ) );
			}
		}
		return new WP_Error( 'test', 'no network' );
	},
	PHP_INT_MAX
);

$call = static function ( string $class, string $method, ...$args ): void {
	( new ReflectionMethod( $class, $method ) )->invoke( null, ...$args );
};
$tap  = static function ( WC_Order $order, string $card, bool $secure ) use ( $call ): void {
	$secret = array( Keys::TAPPAY_CARD_KEY => 'KEY' . $card, Keys::TAPPAY_CARD_TOKEN => $card );
	if ( $secure ) {
		$order->update_meta_data( Keys::TAPPAY_PENDING_CARD_KEY, 'KEY' . $card );
		$order->update_meta_data( Keys::TAPPAY_PENDING_CARD_TOKEN, $card );
		$order->save();
		$call( IpnHandler::class, 'apply_status', $order, array( 'status' => 0, 'rec_trade_id' => 'T' . $order->get_id() ) );
		return;
	}
	Subscriptions::store_payment_meta( $order, $secret );
	PaidOrder::complete( $order, 'T' . $order->get_id() );
};
$banks = array(
	'PAYUNi'          => array(
		'module' => 'Payuni',
		'id'     => \Moksafowo\Modules\Payuni\Gateways\Credit::GATEWAY_ID,
		'key'    => OrderMeta::CREDIT_TOKEN_ID,
		'more'   => array(),
		'pay'    => static fn( WC_Order $order, string $card ) => PaymentResponse::apply_backend_result( $order, array( 'Status' => 'SUCCESS', 'TradeStatus' => '1', 'TradeNo' => 'T' . $order->get_id(), 'TradeAmt' => '100', 'PaymentType' => '1', 'CreditHash' => $card, 'Card4No' => '4242' ) ),
	),
	'綠界綁卡'            => array(
		'module' => 'Ecpay',
		'id'     => \Moksafowo\Modules\Ecpay\Gateways\CreditBind::GATEWAY_ID,
		'key'    => Keys::ECPAY_BIND_CARD_ID,
		'more'   => array( Keys::ECPAY_BIND_MEMBER_ID => 'M1' ),
		'pay'    => static fn( WC_Order $order, string $card ) => BindHandler::apply_result( $order, array( 'RtnCode' => 1, 'BindCardID' => $card, 'MerchantMemberID' => 'M1', 'OrderInfo' => array( 'TradeStatus' => '1', 'TradeNo' => 'T' . $order->get_id(), 'TradeAmt' => 100 ) ), false ),
	),
	'LINE Pay'        => array(
		'module' => 'Linepay',
		'id'     => \Moksafowo\Modules\Linepay\Constants::ID,
		'key'    => Keys::LINEPAY_REGKEY,
		'more'   => array(),
		'pay'    => static function ( WC_Order $order, string $card ): void {
			Subscriptions::store_payment_meta( $order, array( Keys::LINEPAY_REGKEY => $card ) );
			PaidOrder::complete( $order, 'T' . $order->get_id() );
		},
	),
	'TapPay 直接付款'     => array(
		'module' => 'Tappay',
		'id'     => \Moksafowo\Modules\Tappay\Gateways\Credit::GATEWAY_ID,
		'key'    => Keys::TAPPAY_CARD_TOKEN,
		'more'   => array( Keys::TAPPAY_CARD_KEY => 'KEY' ),
		'pay'    => static fn( WC_Order $order, string $card ) => $tap( $order, $card, false ),
	),
	'TapPay 3-D 驗證'   => array(
		'module' => 'Tappay',
		'id'     => \Moksafowo\Modules\Tappay\Gateways\Credit::GATEWAY_ID,
		'key'    => Keys::TAPPAY_CARD_TOKEN,
		'more'   => array( Keys::TAPPAY_CARD_KEY => 'KEY' ),
		'pay'    => static fn( WC_Order $order, string $card ) => $tap( $order, $card, true ),
	),
	'SLP'             => array(
		'module' => 'ShoplinePayments',
		'id'     => \Moksafowo\Modules\ShoplinePayments\Gateways\CardGateway::GATEWAY_ID,
		'key'    => Keys::SLP_INSTRUMENT_ID,
		'more'   => array( Keys::SLP_CUSTOMER_ID => 'C1' ),
		'pay'    => static function ( WC_Order $order, string $card ) use ( $call ): void {
			$data = array(
				'tradeOrderId' => 'T' . $order->get_id(),
				'order'        => array( 'customer' => array( 'customerId' => 'C1' ) ),
				'payment'      => array( 'paymentInstrument' => array( 'paymentInstrumentId' => $card ), 'paidAmount' => array( 'value' => 10000 ) ),
			);
			$call( WebhookHandler::class, 'write_meta', $order, $data );
			$call( WebhookHandler::class, 'dispatch', $order, 'trade.succeeded', $data );
			$order->save();
		},
	),
);

// 測試站只開了部分金流：沒開的在這裡登記付款方式和續扣。
add_filter( 'woocommerce_payment_gateways', static fn( $all ) => in_array( \Moksafowo\Modules\Linepay\Gateways\Credit::class, $all, true ) ? $all : array_merge( $all, array( \Moksafowo\Modules\Linepay\Gateways\Credit::class ) ) );
\Moksafowo\Modules\Linepay\LinePay::load_settings();
\Moksafowo\Modules\Linepay\LinePay::$env_status   = \Moksafowo\Modules\Linepay\Constants::ENV_REAL;
\Moksafowo\Modules\Linepay\LinePay::$channel_info = array( \Moksafowo\Modules\Linepay\Constants::ENV_REAL => array( 'channel_id' => 'LOCALTEST', 'channel_secret' => 'LOCALTEST' ) );
WC()->payment_gateways()->init();
foreach ( array_unique( array_column( $banks, 'module' ) ) as $module ) {
	$class = "Moksafowo\\Modules\\{$module}\\SubscriptionRenewal";
	if ( false === has_filter( 'moksafowo_subscription_card_revokers', array( $class, 'card_revoker' ) ) ) {
		$class::boot();
	}
}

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
$subscribe = static function ( array $bank, array $meta ) use ( $user, &$made ): array {
	$parent = wc_create_order( array( 'customer_id' => $user ) );
	$parent->set_payment_method( $bank['id'] );
	$parent->set_total( '100' );
	$parent->save();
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
	$sub->set_payment_method( $bank['id'] );
	$sub->set_requires_manual_renewal( false );
	foreach ( $meta as $key => $value ) {
		$sub->update_meta_data( $key, $value );
	}
	$sub->save();
	array_push( $made, $parent->get_id(), $sub->get_id() );
	return array( $parent->get_id(), $sub->get_id() );
};

foreach ( $banks as $name => $bank ) {
	foreach ( array( '換新卡' => array( false, false ), '同一張卡' => array( true, false ), '先待確認、換新卡' => array( false, true ), '先待確認、同一張卡' => array( true, true ) ) as $case => list( $same, $wait ) ) {
		$tag          = "{$name}，{$case}：";
		$was          = 'OLD' . wp_generate_password( 8, false );
		$card         = $same ? $was : 'NEW' . wp_generate_password( 8, false );
		list( , $old ) = $subscribe( $bank, array( $bank['key'] => $was ) + $bank['more'] );
		$one          = wcs_get_subscription( $old );
		$one->update_dates( array( 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS ) ) );
		$one->update_status( 'active' );
		$one->update_status( 'pending-cancel' );

		list( $again, $new ) = $subscribe( $bank, array() );
		WCS_Related_Order_Store::instance()->add_relation( wc_get_order( $again ), wcs_get_subscription( $old ), 'resubscribe' );
		WCS_Related_Order_Store::instance()->add_relation( wcs_get_subscription( $new ), wcs_get_subscription( $old ), 'resubscribe' );
		$ready   = 'pending-cancel' === wcs_get_subscription( $old )->get_status();
		$revoked = array();
		if ( $wait ) {
			wc_get_order( $again )->update_status( 'on-hold' );
		}
		$bank['pay']( wc_get_order( $again ), $card );

		$now = array(
			'order'   => wc_get_order( $again )->get_status(),
			'old'     => wcs_get_subscription( $old )->get_status(),
			'new'     => wcs_get_subscription( $new )->get_status(),
			'card'    => (string) wcs_get_subscription( $new )->get_meta( $bank['key'] ),
			'want'    => $card,
			'revoked' => $revoked,
		);
		$ok( $ready && wc_get_order( $again )->is_paid() && 'cancelled' === $now['old'] && $card === $now['card'], $tag . '付清，舊訂閱取消，新訂閱拿到卡', $now );
		$ok( array() === $revoked, $tag . '付清當下不撤銷任何卡', $now );
		$args = $day( $old );
		$ok( array( $old ) === $args && ! in_array( $card, $revoked, true ), $tag . '一天後，新訂閱要用的卡沒有被撤銷', array( $args, $revoked ) );
		$ok( $same || in_array( $was, $revoked, true ), $tag . '一天後，換掉的舊卡有撤銷', $revoked );

		$next   = wcs_create_renewal_order( wcs_get_subscription( $new ) );
		$made[] = $next->get_id();
		$ok( $card === (string) $next->get_meta( $bank['key'] ), $tag . '下一期的續訂單帶著這張卡', $next->get_meta( $bank['key'] ) );

		if ( $wait ) {
			// 訂閱外掛取消舊訂閱時，會把還在等付款的新訂閱一起取消，付清後變成待取消。不是這裡要驗的，只記下來。
			WP_CLI::log( '--  ' . $tag . '新訂閱的狀態 ' . $now['new'] );
			continue;
		}
		$ok( 'active' === $now['new'], $tag . '新訂閱啟用', $now );
		$revoked = array();
		// 取消時間要晚於上次付款時間。
		sleep( 2 );
		wcs_get_subscription( $new )->update_status( 'cancelled' );
		$none = array() === $revoked;
		$day( $new );
		$ok( $none && in_array( $card, $revoked, true ), $tag . '新訂閱取消，一天後才撤銷', $revoked );
	}
}

// 撤銷途中出錯、沒填金鑰：不能中斷，訂閱要留備註讓店家處理。
$notes = static fn( int $id ): array => wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
$told  = __( 'A saved card that this subscription no longer uses could not be removed from the payment provider. Please remove it in the payment provider\'s dashboard. If the customer has just changed cards, make sure you remove the old one.', 'moksa-for-woocommerce' );
$ended = static function ( array $bank ) use ( $subscribe ): int {
	list( , $id ) = $subscribe( $bank, array( $bank['key'] => 'END' . wp_generate_password( 8, false ) ) + $bank['more'] );
	wcs_get_subscription( $id )->update_status( 'active' );
	wcs_get_subscription( $id )->update_status( 'cancelled' );
	return $id;
};
$break = static function () {
	throw new Error( 'test' );
};
foreach ( $banks as $name => $bank ) {
	$id = $ended( $bank );
	add_filter( 'pre_http_request', $break, 0 );
	$args = $day( $id );
	remove_filter( 'pre_http_request', $break, 0 );
	$ok( array( $id ) === $args && in_array( $told, $notes( $id ), true ), "{$name}：撤銷途中出錯，不中斷，留備註", $notes( $id ) );
}
$blank = static fn( $value, $option ) => preg_match( '/^moksafowo_(ecpay|tappay|shopline_payments|payuni_payment|linepay)_.*(merchant|partner|key|iv|secret)/', (string) $option ) ? '' : $value;
add_filter( 'pre_option', $blank, PHP_INT_MAX, 2 );
foreach ( array( 'shopline_payments_merchant_id', 'shopline_payments_api_key', 'tappay_partner_key', 'tappay_merchant_id' ) as $one ) {
	remove_all_filters( "pre_option_moksafowo_{$one}" );
}
\Moksafowo\Settings\Memo::flush();
\Moksafowo\Modules\Linepay\LinePay::$channel_info = array( \Moksafowo\Modules\Linepay\Constants::ENV_REAL => array( 'channel_id' => '', 'channel_secret' => '' ) );
foreach ( $banks as $name => $bank ) {
	$id      = $ended( $bank );
	$before  = $notes( $id );
	$revoked = array();
	$args    = $day( $id );
	$new     = array_values( array_diff( $notes( $id ), $before ) );
	$ok( array( $id ) === $args && 1 === count( $new ), "{$name}：沒填金鑰，不中斷，留一則備註", $new );
	WP_CLI::log( "--  {$name}，沒填金鑰：" . ( $revoked ? '有送出請求' : '沒有送出請求' ) . '；備註：' . implode( '｜', $new ) );
}
// 換卡後要刪的是舊卡：刪不掉時，新卡和訂閱都不能動。
$bank = $banks['LINE Pay'];
list( , $id ) = $subscribe( $bank, array( $bank['key'] => 'NEWKEY' ) + $bank['more'] );
wcs_get_subscription( $id )->update_status( 'active' );
$before  = $notes( $id );
$revoked = array();
\Moksafowo\Modules\Linepay\SubscriptionRenewal::revoke_replaced( wcs_get_subscription( $id ), array( $bank['key'] => 'OLDKEY' ) );
$now = wcs_get_subscription( $id );
$new = array_values( array_diff( $notes( $id ), $before ) );
$ok( array( $told ) === $new && ! $revoked && 'NEWKEY' === $now->get_meta( $bank['key'] ) && $now->has_status( 'active' ) && $bank['id'] === $now->get_payment_method(), 'LINE Pay 換卡、沒填金鑰：舊卡刪不掉只留備註，新卡、付款方式、訂閱狀態不變', array( $new, $now->get_status() ) );
remove_filter( 'pre_option', $blank, PHP_INT_MAX );

foreach ( array_reverse( $made ) as $id ) {
	$one = wc_get_order( $id );
	$one && $one->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
