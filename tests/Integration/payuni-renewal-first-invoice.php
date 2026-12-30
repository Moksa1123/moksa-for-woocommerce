<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，啟用 WooCommerce Subscriptions 或 WPSubscription 其中一個）：
 * 顧客第一次在 PAYUNi 付款頁填發票，訂單上沒有發票類型，之後自動續扣要怎麼開。
 *
 * 續扣單由訂閱外掛自己的函式建立。對外連線全部攔下，PAYUNi 的回應由測試產生，信只攔下來看。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\Payuni\Api\PaymentInvoice;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Payuni\SubscriptionRenewal;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;
use Moksafowo\Modules\Shared\Compat\LegacyOrderData;
use Moksafowo\Modules\Shared\Gateways\NoticeDigest;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;
use SpringDevs\Subscription\Illuminate\Action;
use SpringDevs\Subscription\Illuminate\Helper;

$wcs = function_exists( 'wcs_create_renewal_order' );
if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ( ! $wcs && ! WpSubscription::active() ) ) {
	WP_CLI::error( '只在本機、啟用訂閱外掛的測試站跑' );
}
WP_CLI::log( '訂閱外掛：' . ( $wcs ? 'WooCommerce Subscriptions' : 'WPSubscription' ) );

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};

// 對照原文，不受測試站語言影響。
add_filter( 'gettext', static fn( $text, $source ) => $source, PHP_INT_MAX, 2 );

$set  = [
	'moksafowo_payuni_enabled'                       => 'yes',
	'moksafowo_payuni_payment_testmode_enabled'      => 'no',
	'moksafowo_payuni_payment_merchant_id'           => 'LOCALTEST',
	'moksafowo_payuni_payment_hashkey'               => str_repeat( 'k', 32 ),
	'moksafowo_payuni_payment_hashiv'                => str_repeat( 'i', 16 ),
	'moksafowo_payuni_payment_subscriptions_enabled' => 'yes',
	'wp_subscription_renewal_process'                => 'auto',
	'subscrpt_renewal_process'                       => 'auto',
];
$keep = [];
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}
foreach ( [ PaymentReview::OPTION, NoticeDigest::OPTION ] as $name ) {
	$keep[ $name ] = get_option( $name, null );
	delete_option( $name );
}
$jobs = [ NoticeDigest::HOOK, NoticeDigest::RETRY_HOOK, NoticeDigest::CLEAR_HOOK, PaymentReview::RETRY_HOOK ];
array_map( 'as_unschedule_all_actions', $jobs );
$had_invoice = PayuniPayment::$einvoice_enabled;
register_shutdown_function(
	static function () use ( $keep, $jobs, $had_invoice ): void {
		Lock::clear( 'moksafowo_payment_review' );
		Lock::clear( 'moksafowo_notice_digest' );
		array_map( 'as_unschedule_all_actions', $jobs );
		PayuniPayment::$einvoice_enabled = $had_invoice;
		foreach ( $keep as $name => $value ) {
			null === $value ? delete_option( $name ) : update_option( $name, $value );
		}
	}
);
PayuniPayment::$einvoice_enabled = true;
if ( ! has_action( 'woocommerce_order_payment_status_changed', [ PaymentInvoice::class, 'on_paid' ] ) ) {
	PaymentInvoice::init();
}
if ( ! has_filter( 'moksafowo_subscription_copied_meta_keys', [ SubscriptionRenewal::class, 'copied_meta_keys' ] ) ) {
	SubscriptionRenewal::boot();
}

$mails = [];
add_filter(
	'pre_wp_mail',
	static function ( $pre, $mail ) use ( &$mails ) {
		$mails[] = $mail;
		return true;
	},
	99,
	2
);

// 收下送給 PAYUNi 的內容；$state 是要回的交易狀態，空字串代表連不上。
$sent  = [];
$state = '1';
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent, &$state ) {
		if ( ! str_ends_with( $url, 'payuni.com.tw/api/credit' ) ) {
			return new WP_Error( 'test', 'no network' );
		}
		$info   = (array) PayuniPayment::decrypt( $args['body']['EncryptInfo'] );
		$sent[] = $info;
		if ( '' === $state ) {
			return new WP_Error( 'test', 'timeout' );
		}
		$enc = PayuniPayment::encrypt(
			[
				'Status'      => 'SUCCESS',
				'MerTradeNo'  => $info['MerTradeNo'],
				'TradeNo'     => 'W' . wp_rand( 100000, 999999 ),
				'TradeAmt'    => $info['TradeAmt'],
				'TradeStatus' => $state,
				'PaymentType' => '1',
			]
		);
		return [
			'headers'  => [],
			'cookies'  => [],
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'body'     => wp_json_encode(
				[
					'Status'      => 'SUCCESS',
					'EncryptInfo' => $enc,
					'HashInfo'    => PayuniPayment::hash_info( $enc ),
				]
			),
		];
	},
	PHP_INT_MAX,
	3
);

$product = new WC_Product_Simple();
$product->set_name( '訂閱測試商品' );
$product->set_regular_price( '100' );
$product->update_meta_data( '_subscrpt_enabled', true );
$product->update_meta_data( '_subscrpt_timing_option', 'months' );
$product->save();
$user = get_user_by( 'login', 'renewal-first-test' );
$user = $user ? $user->ID : wp_insert_user(
	[
		'user_login' => 'renewal-first-test',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'renewal-first@example.com',
	]
);

/** 首期訂單和訂閱。$info 是 PAYUNi 通知的發票類別，空字串代表沒收到。 */
$start = static function ( string $info, array $meta = [] ) use ( $product, $user, $wcs ): array {
	$order = wc_create_order( [ 'customer_id' => $user ] );
	$order->add_product( wc_get_product( $product->get_id() ), 1 );
	$order->set_payment_method( Credit::GATEWAY_ID );
	$order->set_billing_first_name( '測試' );
	$order->set_billing_email( 'test@example.com' );
	$order->update_meta_data( OrderMeta::CREDIT_TOKEN_ID, 'HASH1' );
	if ( '' !== $info ) {
		$meta += [
			Keys::PAYUNI_EINVOICE_NO     => 'AB12345678',
			Keys::PAYUNI_EINVOICE_INFO   => $info,
			Keys::PAYUNI_EINVOICE_STATUS => '1',
		];
	}
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->calculate_totals();
	$order->save();
	if ( $wcs ) {
		$sub = wcs_create_subscription(
			[
				'order_id'         => $order->get_id(),
				'customer_id'      => $user,
				'billing_period'   => 'month',
				'billing_interval' => 1,
			]
		);
		wcs_copy_order_meta( $order, $sub, 'subscription' );
		$sub->add_product( wc_get_product( $product->get_id() ), 1 );
		$sub->set_payment_method( Credit::GATEWAY_ID );
		$sub->calculate_totals();
		$sub->save();
		$id = $sub->get_id();
	} else {
		$item = current( $order->get_items() );
		wc_update_order_item_meta(
			$item->get_id(),
			'_subscrpt_meta',
			[
				'time'  => 1,
				'type'  => 'months',
				'trial' => null,
			]
		);
		$id = Helper::process_new_subscription_order( $item, 'active', wc_get_product( $product->get_id() ) );
		update_post_meta( $id, '_subscrpt_order_id', $order->get_id() );
		update_post_meta( $id, '_subscrpt_order_item_id', $item->get_id() );
		update_post_meta( $id, '_subscrpt_price', 100 );
		WpSubscription::store_payment_meta( $order, Credit::GATEWAY_ID, [ OrderMeta::CREDIT_TOKEN_ID => 'HASH1' ] );
	}
	$order->set_date_paid( time() );
	$order->set_transaction_id( 'F' . $order->get_id() );
	$order->set_status( 'completed' );
	$order->save();
	return [ $id, $order->get_id() ];
};
/** 建下一張續扣單，不扣款。 */
$renew = static function ( int $sub ) use ( $wcs ): WC_Order {
	wp_cache_flush();
	if ( $wcs ) {
		return wc_get_order( wcs_create_renewal_order( wcs_get_subscription( $sub ) )->get_id() );
	}
	remove_action( 'subscrpt_after_create_renew_order', [ WpSubscription::class, 'dispatch' ], 20 );
	( new ReflectionProperty( WpSubscription::class, 'created' ) )->setValue( null, [] );
	Action::status( 'active', $sub );
	Action::status( 'expired', $sub );
	add_action( 'subscrpt_after_create_renew_order', [ WpSubscription::class, 'dispatch' ], 20, 4 );
	return wc_get_order( (int) current( Helper::get_related_orders( $sub ) )->order_id );
};
/** 扣款，回傳送給 PAYUNi 的發票類別。 */
$charge = static function ( WC_Order $renewal ) use ( &$sent ): string {
	$sent = [];
	SubscriptionRenewal::charge( $renewal->get_total(), wc_get_order( $renewal->get_id() ) );
	wp_cache_flush();
	$info = end( $sent );
	return $info ? trim( ( $info['CarrierType'] ?? '沒請開票' ) . ' ' . ( $info['CarrierInfo'] ?? '' ) ) : '沒有扣款';
};
$fresh  = static function ( WC_Order $order ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $order->get_id() );
};
$notes  = static fn( WC_Order $order ): array => array_map( static fn( $n ) => $n->content, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
/** 有提到第一次付款發票的備註。 */
$told   = static fn( WC_Order $order ): array => array_values( array_filter( $notes( $order ), static fn( $n ) => str_contains( $n, 'first payment' ) ) );
$listed = static function ( WC_Order $order ): array {
	wp_cache_flush();
	return ( (array) get_option( PaymentReview::OPTION, [] ) )[ $order->get_id() ] ?? [];
};
$queued = static function ( WC_Order $order ): bool {
	wp_cache_flush();
	return isset( ( (array) get_option( NoticeDigest::OPTION, [] ) )['invoice'][ $order->get_id() ] );
};
$screen = static function (): string {
	wp_cache_flush();
	ob_start();
	PaymentReview::render();
	return (string) ob_get_clean();
};
$notice = static fn( WC_Order $order, string $number, string $info ): bool => PaymentInvoice::apply_notice(
	$fresh( $order ),
	[
		'MerTradeNo'        => 'X' . $order->get_id(),
		'InvoiceNo'         => $number,
		'InvoiceStatus'     => '1',
		'InvoiceNotifyType' => 'C0401',
		'InvoiceInfo'       => $info,
		'TradeAmt'          => '100',
	]
);
$hold   = static function ( string $lock ): void {
	Lock::acquire( $lock, 600 );
	update_option( $lock . '.lock', time() + HOUR_IN_SECONDS, false );
};
$run    = static function ( string $hook ): void {
	foreach ( as_get_scheduled_actions( [ 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50 ], 'ids' ) as $id ) {
		ActionScheduler_QueueRunner::instance()->process_action( $id );
	}
};
wp_set_current_user( (int) ( get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 0 ) );

// 1. 公司、捐贈：照常扣款，不請 PAYUNi 開，請店家開。
$cases = [];
foreach ( [
	'Company' => [ '公司', 'Company (tax ID)' ],
	'Donate'  => [ '捐贈', 'Donation' ],
] as $info => [ $name, $choose ] ) {
	[ $sub ] = $start( $info );
	$renewal = $renew( $sub );
	$got     = $charge( $renewal );
	$renewal = $fresh( $renewal );
	$text    = $told( $renewal );
	$ok( '沒請開票' === $got && $renewal->is_paid(), "{$name}：扣款成功，不請 PAYUNi 開票", [ $got, $renewal->get_status() ] );
	$ok( 1 === count( $text ) && str_contains( $text[0], $choose ) && str_contains( $text[0], 'Issue invoice' ) && str_contains( $text[0], 'PAYUNi dashboard' ), "{$name}：備註一則，寫出先查哪裡、選什麼、按什麼", $text );
	$ok( [ 'renewal_invoice' => $info ] === $listed( $renewal ), "{$name}：列入核對", $listed( $renewal ) );
	$ok( $queued( $renewal ), "{$name}：進提醒信" );
	$ok( LegacyOrderData::skip_auto_issue( $renewal ) && 1 === count( $told( $renewal ) ), "{$name}：其他發票服務也不自動開成個人發票，備註不重複" );
	$cases[ $info ] = [ $sub, $renewal ];
}
$html = $screen();
$ok( str_contains( $html, '#' . $cases['Company'][1]->get_id() . '<' ) && str_contains( $html, 'Company (tax ID)' ) && str_contains( $html, 'I have checked it' ), '後台清單看得到，也寫出怎麼開' );

// 2. 同一張單又有款項問題：兩種都看得到。
PaymentReview::add_duplicate( $cases['Donate'][1], 'DUP1' );
$ok( [ 'renewal_invoice', 'duplicate' ] === array_keys( $listed( $cases['Donate'][1] ) ), '款項和發票兩種原因都在', $listed( $cases['Donate'][1] ) );
$html = $screen();
$ok( str_contains( $html, 'DUP1' ) && str_contains( $html, 'love code' ), '畫面兩種都寫', $html );

// 3. 提醒信：發票自成一封。
$mails = [];
do_action( NoticeDigest::HOOK, 1 );
$body = (string) ( $mails[0]['message'] ?? '' );
$date = wc_format_datetime( $cases['Company'][1]->get_date_paid(), 'Y-m-d' );
$ok( 1 === count( $mails ) && str_contains( $body, '#' . $cases['Company'][1]->get_id() . '<' ) && str_contains( $body, '#' . $cases['Donate'][1]->get_id() . '<' ), '信裡有兩張訂單', count( $mails ) );
$ok( str_contains( $body, 'Company' ) && str_contains( $body, 'Donation' ) && str_contains( $body, $date ), '信裡有首期類別、扣款日' );
$ok( ! str_contains( $body, 'failed or expired' ) && ! preg_match( '~[0-9a-f]{13}~', wp_strip_all_tags( $body ) ), '不混進款項的說明，看不到代碼' );
WP_CLI::log( '看  主旨：' . ( $mails[0]['subject'] ?? '' ) );
WP_CLI::log( '看  信：' . trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) preg_replace( '~<style.*?</style>~s', '', $body ) ) ) ) );
WP_CLI::log( '看  備註：' . ( $told( $cases['Company'][1] )[0] ?? '' ) );
$ok( ! $queued( $cases['Company'][1] ), '寄完從信的清單拿掉' );
NoticeDigest::late_failure( $cases['Donate'][1], 'TestPay' );
[ $sub ] = $start( 'Company' );
$both    = $renew( $sub );
$charge( $both );
$mails = [];
do_action( NoticeDigest::HOOK, 1 );
$ok( 2 === count( $mails ) && $mails[0]['subject'] !== $mails[1]['subject'], '同時有款項通知：分成兩封', array_column( $mails, 'subject' ) );

// 4. 萬一 PAYUNi 還是開了：記下號碼、清單和信都拿掉、不再開第二張。
[ $sub ] = $start( 'Company' );
$renewal = $renew( $sub );
$charge( $renewal );
$ok( $notice( $renewal, 'CD12345678', 'amego' ) && 'CD12345678' === $fresh( $renewal )->get_meta( Keys::PAYUNI_EINVOICE_NO ), 'PAYUNi 還是開了：記下號碼' );
$html = $screen();
$ok( ! str_contains( $html, '#' . $renewal->get_id() . '<' ) && [] === $listed( $renewal ), 'PAYUNi 還是開了：從清單拿掉', $listed( $renewal ) );
$ok( null !== \Moksafowo\Modules\Shared\Invoice\IssueGuard::blocked_message( $fresh( $renewal ), 'ecpay' ), 'PAYUNi 還是開了：別的服務不能再開' );
$mails = [];
do_action( NoticeDigest::HOOK, 1 );
$ok( [] === $mails, 'PAYUNi 還是開了：信裡不列', count( $mails ) );

// 5. 店家在訂單頁用別的發票服務開好：從清單消失，下一期照同樣的資料開。
[ $sub, $renewal ] = $cases['Company'];
$renewal           = $fresh( $renewal );
$renewal->update_meta_data( Keys::INVOICE_TYPE, 'b2b' );
$renewal->update_meta_data( Keys::INVOICE_BUYER_UBN, '12345675' );
$renewal->update_meta_data( Keys::INVOICE_BUYER_NAME, '測試公司' );
$renewal->update_meta_data( Keys::ECPAY_INVOICE_NUMBER, 'EF12345678' );
$renewal->set_status( 'completed' );
$renewal->save();
$screen();
$ok( [] === $listed( $renewal ), '店家開好：從清單消失', $listed( $renewal ) );
$next = $renew( $sub );
$got  = $charge( $next );
$ok( 'Company 12345675' === $got && [] === $listed( $next ), '下一期：照店家補的統編請 PAYUNi 開', $got );
$next = $fresh( $next );
$ok( '測試公司' === $next->get_meta( Keys::INVOICE_BUYER_NAME ) && '' === $next->get_meta( Keys::ECPAY_INVOICE_NUMBER ), '下一期：抬頭帶到，發票號碼沒帶' );
$next->set_status( 'completed' );
$next->save();
$ok( 'Company 12345675' === $charge( $renew( $sub ) ), '再下一期也一樣' );

// 6. 沒有補資料：下一期還是請店家開，不看上一次續扣。
[ $sub ] = $start( 'Company' );
$renewal = $renew( $sub );
$charge( $renewal );
$notice( $renewal, 'GH12345678', 'amego' );
$renewal = $fresh( $renewal );
$renewal->set_status( 'completed' );
$renewal->save();
$next = $renew( $sub );
$ok( '沒請開票' === $charge( $next ) && [] !== $listed( $next ), '上一次續扣開成會員載具：還是看首期' );

// 7. 扣款失敗、結果不明：還沒收到錢不請店家開；成功後才列，重試不重複。
[ $sub ] = $start( 'Company' );
$renewal = $renew( $sub );
$state   = '2';
$ok( '沒請開票' === $charge( $renewal ) && $fresh( $renewal )->has_status( 'failed' ), '扣款失敗' );
$ok( [] === $listed( $renewal ) && ! $queued( $renewal ) && [] === $told( $renewal ), '扣款失敗：不列、不寄、不寫備註' );
$state = '';
$charge( $renewal );
$ok( $fresh( $renewal )->has_status( 'on-hold' ) && [] === $listed( $renewal ), '結果不明：先不列', $fresh( $renewal )->get_status() );
$state = '1';
$held  = $fresh( $renewal );
$held->payment_complete( 'W1' );
$ok( 'Company' === ( $listed( $renewal )['renewal_invoice'] ?? '' ) && $queued( $renewal ) && 1 === count( $told( $renewal ) ), '之後查到付款成功：列入、進信、一則備註', [ $listed( $renewal ), $told( $renewal ) ] );
[ $sub ] = $start( 'Donate' );
$renewal = $renew( $sub );
$state   = '2';
$charge( $renewal );
$state = '1';
$charge( $renewal );
$ok( 1 === count( $told( $renewal ) ) && 1 === count( $listed( $renewal ) ), '失敗後重試成功：只列一次、備註一則', $told( $renewal ) );

// 店家在別的地方開好、按了「我已核對」，之後把訂單改成已完成。
update_option( PaymentReview::OPTION, [] );
delete_option( NoticeDigest::OPTION );
$done = $fresh( $renewal );
$done->update_status( 'on-hold' );
$done->update_status( 'completed' );
$ok( [] === $listed( $renewal ) && ! $queued( $renewal ) && 1 === count( $told( $renewal ) ), '核對過之後再改狀態：不再列、不再寄', $listed( $renewal ) );

// 8. 手機條碼、自然人憑證、沒有類別：照舊開會員載具，第一次續扣寫一則備註。
foreach ( [
	'3J0002' => [ '手機條碼', 'Mobile barcode' ],
	'CQ0001' => [ '自然人憑證', 'Citizen Digital Certificate' ],
	''       => [ '沒有類別', 'has not told this site' ],
] as $info => [ $name, $word ] ) {
	[ $sub, $first ] = $start( (string) $info );
	$renewal         = $renew( $sub );
	$got             = $charge( $renewal );
	$text            = $told( $renewal );
	$ok( 'amego' === $got && [] === $listed( $renewal ) && ! $queued( $renewal ), "{$name}：照舊開會員載具，不列不寄", $got );
	$ok( 1 === count( $text ) && str_contains( $text[0], $word ), "{$name}：第一次續扣寫一則備註", $text );
	$renewal = $fresh( $renewal );
	$renewal->set_status( 'completed' );
	$renewal->save();
	$next = $renew( $sub );
	$ok( 'amego' === $charge( $next ) && [] === $told( $next ), "{$name}：第二次續扣不再寫", $told( $next ) );
}
// 首期的類別後來才到。
$notice( wc_get_order( $first ), 'JK12345678', 'Company' );
$next = $fresh( $next );
$next->set_status( 'completed' );
$next->save();
$third = $renew( $sub );
$ok( '沒請開票' === $charge( $third ) && [] !== $listed( $third ), '通知晚到，類別是公司：下一期起請店家開' );

// 9. 會員載具：完全照舊。
[ $sub ] = $start( 'amego' );
$renewal = $renew( $sub );
$ok( 'amego' === $charge( $renewal ) && [] === $told( $renewal ) && [] === $listed( $renewal ), '會員載具：照舊，不寫備註' );

// 10. 結帳有選發票類型：照結帳的，不看首期 PAYUNi 的類別。
[ $sub ] = $start(
	'Company',
	[
		Keys::INVOICE_TYPE      => 'b2c_donate',
		Keys::INVOICE_LOVE_CODE => '919',
	]
);
$renewal = $renew( $sub );
$ok( 'Donate 919' === $charge( $renewal ) && [] === $told( $renewal ), '結帳有選發票類型：照結帳的' );

// 11. 沒有首期：一般訂單，和訂閱沒有關聯。
$plain = wc_create_order();
$plain->set_payment_method( Credit::GATEWAY_ID );
$plain->set_total( '100' );
$plain->save();
$args = PaymentInvoice::direct_args( $plain );
$ok( 'amego' === ( $args['CarrierType'] ?? '' ) && [] === $told( $plain ), '一般訂單：結果不變', $args );

// 12. 沒有請 PAYUNi 開發票的店：完全不變。
[ $sub ]                         = $start( 'Company' );
$renewal                         = $renew( $sub );
PayuniPayment::$einvoice_enabled = false;
$ok( '沒請開票' === $charge( $renewal ) && [] === $told( $renewal ) && [] === $listed( $renewal ) && ! $queued( $renewal ), '沒開 PAYUNi 發票：不列、不寄、不寫備註' );
$ok( ! LegacyOrderData::skip_auto_issue( $fresh( $renewal ) ), '沒開 PAYUNi 發票：其他發票服務照舊自動開' );
PayuniPayment::$einvoice_enabled = true;

// 13. 兩份清單的鎖都被佔住：背景補上。
[ $sub ] = $start( 'Company' );
$renewal = $renew( $sub );
$hold( 'moksafowo_payment_review' );
$hold( 'moksafowo_notice_digest' );
$charge( $renewal );
$ok( [] === $listed( $renewal ) && ! $queued( $renewal ) && 1 === count( $told( $renewal ) ), '鎖被佔住：備註照寫，清單先不動' );
Lock::clear( 'moksafowo_payment_review' );
Lock::clear( 'moksafowo_notice_digest' );
$run( PaymentReview::RETRY_HOOK );
$run( NoticeDigest::RETRY_HOOK );
$ok( 'Company' === ( $listed( $renewal )['renewal_invoice'] ?? '' ) && $queued( $renewal ), '背景補上：清單和信都有', $listed( $renewal ) );

// 14. PAYUNi 扣款失敗，顧客改用別家付款：還是請店家開，但不叫店家到 PAYUNi 找這筆付款。
foreach ( [
	'Company' => [ '公司', 'the tax ID is on the invoice', 'Company (tax ID)' ],
	'Donate'  => [ '捐贈', 'the love code is on the invoice', 'Donation' ],
] as $info => [ $name, $where, $choose ] ) {
	foreach ( [ 'processing', 'on-hold' ] as $step ) {
		[ $sub ] = $start( $info );
		$renewal = $renew( $sub );
		$state   = '2';
		$charge( $renewal );
		$state = '1';
		$other = $fresh( $renewal );
		$other->set_payment_method( 'moksafowo_ecpay_credit' );
		$other->save();
		if ( 'on-hold' === $step ) {
			$other->update_status( 'on-hold' );
		}
		$ok( [] === $told( $renewal ) && [] === $listed( $renewal ), "{$name}，改用別家（{$step}）：付款前不列" );
		$fresh( $renewal )->payment_complete( 'E1' );
		$text = $told( $renewal );
		$ok( 1 === count( $text ) && $info === ( $listed( $renewal )['renewal_invoice'] ?? '' ) && $queued( $renewal ), "{$name}，改用別家付款成功：列入、進信、一則備註", [ $listed( $renewal ), $text ] );
		$ok( LegacyOrderData::skip_auto_issue( $fresh( $renewal ) ), "{$name}，改用別家：不自動開成個人發票" );
		$line = $text[0] ?? '';
		$ok( ! str_contains( $line, 'this payment has no invoice' ) && ! str_contains( $line, 'PAYUNi was not asked' ), "{$name}，改用別家：不叫店家到 PAYUNi 查這筆付款", $line );
		$ok( str_contains( $line, $where ) && str_contains( $line, 'PAYUNi dashboard' ) && str_contains( $line, $choose ), "{$name}，改用別家：寫出第一次付款的資料在哪裡看、選什麼", $line );
		$ok( str_contains( $screen(), esc_html( $line ) ), "{$name}，改用別家：後台清單是同一段文字" );
	}
}
$mails = [];
do_action( NoticeDigest::HOOK, 1 );
// 信件樣板會把引號的寫法還原，比對前兩邊都還原。
$body = html_entity_decode( implode( ' ', array_column( $mails, 'message' ) ), ENT_QUOTES );
$ok( str_contains( $body, '#' . $renewal->get_id() . '<' ) && str_contains( $body, html_entity_decode( $line, ENT_QUOTES ) ), '改用別家：提醒信是同一段文字', [ $line, wp_strip_all_tags( $body ) ] );
$renewal = $fresh( $renewal );
$renewal->update_meta_data( Keys::INVOICE_TYPE, 'b2c_donate' );
$renewal->update_meta_data( Keys::INVOICE_LOVE_CODE, '919' );
$renewal->save();
$ok( ! LegacyOrderData::skip_auto_issue( $fresh( $renewal ) ), '改用別家：選好發票類型後，別家可以開' );

0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
