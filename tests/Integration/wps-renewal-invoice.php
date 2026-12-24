<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要先啟用 WPSubscription）：續扣單的發票買受人資料。
 *
 * 用 WPSubscription 自己的程式建立訂閱、讓它到期、產生續扣單，再看送給 PAYUNi 的內容。
 * 對外連線全部攔下，PAYUNi 的回應由測試產生。開票用的金鑰是假的。
 *
 * 1. 到期自動建、上一張沒完成時自己補建、重試建，三條路都帶得到結帳選的發票資料。
 * 2. 發票號碼、開立結果、錯誤、折讓不會帶過去；兩張訂單的資料不會混用。
 * 3. 已經建好還沒付款的續扣單，付款時補上。
 * 4. 只有舊外掛的發票資料：照常扣款，不請 PAYUNi 開票，寫備註並列入核對。
 * 5. 一般雲端發票、完全沒有資料：和原本一樣開會員載具。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;
use Moksafowo\Modules\Shared\Compat\LegacyOrderData;
use Moksafowo\Order\Meta\Keys;
use SpringDevs\Subscription\Illuminate\Action;
use SpringDevs\Subscription\Illuminate\Helper;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! WpSubscription::active() ) {
	WP_CLI::error( '只在本機、啟用 WPSubscription 的測試站跑' );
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
$set  = array(
	'moksafowo_payuni_enabled'                       => 'yes',
	'moksafowo_payuni_payment_testmode_enabled'      => 'no',
	'moksafowo_payuni_payment_merchant_id'           => 'LOCALTEST',
	'moksafowo_payuni_payment_hashkey'               => str_repeat( 'k', 32 ),
	'moksafowo_payuni_payment_hashiv'                => str_repeat( 'i', 16 ),
	'moksafowo_payuni_payment_subscriptions_enabled' => 'yes',
	'wp_subscription_renewal_process'                => 'auto',
	'subscrpt_renewal_process'                       => 'auto',
);
$keep = array();
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}
$had_invoice                        = PayuniPayment::$einvoice_enabled;
PayuniPayment::$einvoice_enabled = true;
\Moksafowo\Modules\Payuni\SubscriptionRenewal::boot();

// 收下送給 PAYUNi 的內容，回授權成功。
$sent = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent ) {
		if ( ! str_contains( $url, 'payuni.com.tw/api/credit' ) ) {
			return new WP_Error( 'test', 'no network' );
		}
		$sent[] = (array) PayuniPayment::decrypt( $args['body']['EncryptInfo'] );
		$info   = end( $sent );
		$enc    = PayuniPayment::encrypt(
			array(
				'Status'      => 'SUCCESS',
				'MerTradeNo'  => $info['MerTradeNo'],
				'TradeNo'     => 'W' . wp_rand( 100000, 999999 ),
				'TradeAmt'    => $info['TradeAmt'],
				'TradeStatus' => '1',
				'PaymentType' => '1',
			)
		);
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => wp_json_encode(
				array(
					'Status'      => 'SUCCESS',
					'EncryptInfo' => $enc,
					'HashInfo'    => PayuniPayment::hash_info( $enc ),
				)
			),
		);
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

$made = array();
/** 建首期訂單和訂閱：訂閱由 WPSubscription 的函式建立，付款憑證由外掛自己的函式寫入。 */
$start = static function ( array $meta, string $status = 'completed', string $company = '' ) use ( $product, &$made ): array {
	$order = wc_create_order();
	$order->add_product( wc_get_product( $product->get_id() ), 1 );
	$order->set_payment_method( Credit::GATEWAY_ID );
	$order->set_billing_first_name( '測試' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_billing_company( $company );
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->calculate_totals();
	$order->save();
	$item = current( $order->get_items() );
	wc_update_order_item_meta(
		$item->get_id(),
		'_subscrpt_meta',
		array(
			'time'  => 1,
			'type'  => 'months',
			'trial' => null,
		)
	);
	$sub = Helper::process_new_subscription_order( $item, 'active', wc_get_product( $product->get_id() ) );
	update_post_meta( $sub, '_subscrpt_order_id', $order->get_id() );
	update_post_meta( $sub, '_subscrpt_order_item_id', $item->get_id() );
	update_post_meta( $sub, '_subscrpt_price', 100 );
	WpSubscription::store_payment_meta( $order, Credit::GATEWAY_ID, array( OrderMeta::CREDIT_TOKEN_ID => 'HASH' . $order->get_id() ) );
	$order->set_date_paid( time() );
	$order->set_transaction_id( 'F' . $order->get_id() );
	$order->set_status( $status );
	$order->save();
	$made[] = $sub;
	return array( $sub, $order->get_id() );
};
$latest = static function ( int $sub ): WC_Order {
	wp_cache_flush();
	return wc_get_order( (int) current( Helper::get_related_orders( $sub ) )->order_id );
};
/** 讓訂閱到期，回傳產生的續扣單和這次送給 PAYUNi 的內容。 */
$expire = static function ( int $sub ) use ( &$sent, $latest ): array {
	$sent    = array();
	$created = new ReflectionProperty( WpSubscription::class, 'created' );
	$created->setValue( null, array() );
	Action::status( 'active', $sub );
	Action::status( 'expired', $sub );
	return array( $latest( $sub ), end( $sent ) ? end( $sent ) : array() );
};
$pick  = static fn( array $info ): string => trim( ( $info['CarrierType'] ?? '沒請開票' ) . ' ' . ( $info['CarrierInfo'] ?? '' ) );
$review = static fn(): array => (array) get_option( \Moksafowo\Modules\Shared\Gateways\PaymentReview::OPTION, array() );
$notes = static fn( WC_Order $order ): string => implode( "\n", array_map( static fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );

$company = array(
	Keys::INVOICE_TYPE       => 'b2b',
	Keys::INVOICE_BUYER_UBN  => '12345675',
	Keys::INVOICE_BUYER_NAME => '測試公司',
);
$donate  = array(
	Keys::INVOICE_TYPE      => 'b2c_donate',
	Keys::INVOICE_LOVE_CODE => '919',
);
$mobile  = array(
	Keys::INVOICE_TYPE         => 'b2c_carrier',
	Keys::INVOICE_CARRIER_TYPE => 'mobile',
	Keys::INVOICE_CARRIER_NUM  => '/ABC1234',
);
$used    = array(
	Keys::INVOICE_PROVIDER        => 'ecpay',
	Keys::INVOICE_LAST_ERROR      => array( 'message' => 'x' ),
	Keys::ECPAY_INVOICE_NUMBER    => 'AB12345678',
	Keys::PAYUNI_EINVOICE_NO      => 'CD12345678',
	Keys::PAYUNI_EINVOICE_STATUS  => '1',
	Keys::ECPAY_INVOICE_ALLOWANCE_NO => 'AL1',
);

// 1. 到期自動建。
foreach ( array(
	'統編'   => array( $company, 'Company 12345675' ),
	'捐贈'   => array( $donate, 'Donate 919' ),
	'手機條碼' => array( $mobile, '3J0002 /ABC1234' ),
) as $name => [ $meta, $want ] ) {
	[ $sub, $first ]   = $start( $meta + $used );
	[ $renewal, $out ] = $expire( $sub );
	$ok( $renewal->get_id() !== $first && $renewal->is_paid(), "{$name}：到期後產生續扣單並扣款成功", $renewal->get_status() );
	$ok( $want === $pick( $out ), "{$name}：續扣請 PAYUNi 開的是結帳選的", $pick( $out ) );
	$carried = array_filter( array_keys( $used ), static fn( $key ) => '' !== $renewal->get_meta( $key ) );
	$ok( array() === $carried, "{$name}：發票號碼、開立結果、錯誤、折讓都沒帶過去", array_values( $carried ) );
}
$ok( '測試公司' === ( $start && isset( $out ) ? wc_get_order( $latest( $made[0] )->get_id() )->get_meta( Keys::INVOICE_BUYER_NAME ) : '' ), '統編：抬頭也帶到續扣單' );
// 下一期的來源是上一張續扣單。
$latest( $made[0] )->update_status( 'completed' );
[ , $out ] = $expire( $made[0] );
$ok( 'Company 12345675' === $pick( $out ), '統編：再下一期也一樣', $pick( $out ) );

// 2. 上一張還沒完成：自己補建。
[ $sub, $first ] = $start( $company, 'processing' );
[ $renewal, $out ] = $expire( $sub );
$ok( $renewal->get_id() !== $first && 'Company 12345675' === $pick( $out ), '首期還在處理中：補建的續扣單也帶得到', $pick( $out ) );

// 3. 重試建。
[ $sub, $first ] = $start( $donate );
$sent            = array();
$retry           = apply_filters( 'subscrpt_create_retry_renewal_order', 0, $sub );
$ok( $retry && $retry !== $first && 'Donate 919' === $pick( end( $sent ) ? end( $sent ) : array() ), '重試建的續扣單也帶得到', $sent );

// 藍新定期定額：藍新自己扣款，通知來時才建續扣單。用扣款失敗的通知，不必連線查委託狀態。
[ $sub, $first ] = $start( $company );
update_post_meta( $sub, Keys::WPS_GATEWAY, \Moksafowo\Modules\Newebpay\Gateways\CreditPeriod::GATEWAY_ID );
\Moksafowo\Modules\Newebpay\Api\WpsPeriod::apply_period(
	wc_get_order( $first ),
	array(
		'Status'  => 'FAIL',
		'Message' => 'test',
		'Result'  => array(
			'AlreadyTimes' => 2,
			'OrderNo'      => 'P' . $first . '_2',
			'AuthAmt'      => 100,
		),
	)
);
$renewal = $latest( $sub );
$ok( $renewal->get_id() !== $first && '12345675' === $renewal->get_meta( Keys::INVOICE_BUYER_UBN ), '藍新定期定額通知建的續扣單也帶得到', $renewal->get_id() );

// 4. 整組從同一張拿：來源訂單是捐贈，第一張是統編。
[ $sub ]  = $start( $company );
$renewal  = $expire( $sub )[0];
foreach ( array_keys( $company ) as $key ) {
	$renewal->delete_meta_data( $key );
}
$renewal->update_meta_data( Keys::INVOICE_TYPE, 'b2c_donate' );
$renewal->update_meta_data( Keys::INVOICE_LOVE_CODE, '8585' );
$renewal->set_status( 'completed' );
$renewal->save();
[ $third, $out ] = $expire( $sub );
$ok( 'Donate 8585' === $pick( $out ) && '' === $third->get_meta( Keys::INVOICE_BUYER_UBN ), '來源訂單有自己的發票類型：用它的，不混第一張的統編', array( $pick( $out ), $third->get_meta( Keys::INVOICE_BUYER_UBN ) ) );
// 來源沒有類型：看第一張。
$third->delete_meta_data( Keys::INVOICE_TYPE );
$third->delete_meta_data( Keys::INVOICE_LOVE_CODE );
$third->set_status( 'completed' );
$third->save();
$ok( 'Company 12345675' === $pick( $expire( $sub )[1] ), '來源訂單沒有發票類型：用第一張的' );

// 5. 已經建好、還沒付款、沒帶到資料的續扣單，付款時補上。
[ $sub ] = $start( $company );
remove_action( 'subscrpt_after_create_renew_order', array( WpSubscription::class, 'dispatch' ), 20 );
$renewal = $expire( $sub )[0];
add_action( 'subscrpt_after_create_renew_order', array( WpSubscription::class, 'dispatch' ), 20, 4 );
foreach ( array_keys( $company ) as $key ) {
	$renewal->delete_meta_data( $key );
}
$renewal->save();
$sent  = array();
\Moksafowo\Modules\Payuni\SubscriptionRenewal::charge_wps( wc_get_order( $renewal->get_id() ) );
$ok( 'Company 12345675' === $pick( end( $sent ) ? end( $sent ) : array() ), '早就建好的續扣單：扣款時補上', $sent );
[ $sub ] = $start( $company );
remove_action( 'subscrpt_after_create_renew_order', array( WpSubscription::class, 'dispatch' ), 20 );
$renewal = $expire( $sub )[0];
add_action( 'subscrpt_after_create_renew_order', array( WpSubscription::class, 'dispatch' ), 20, 4 );
foreach ( array_keys( $company ) as $key ) {
	$renewal->delete_meta_data( $key );
}
$renewal->save();
$paid = wc_get_order( $renewal->get_id() );
$paid->set_payment_method( 'bacs' );
$paid->payment_complete( 'B' . $paid->get_id() );
// 其他發票服務自動開票前都先問這裡，再用同一個訂單物件開。
$ok( ! LegacyOrderData::skip_auto_issue( $paid ) && '12345675' === $paid->get_meta( Keys::INVOICE_BUYER_UBN ), '早就建好的續扣單改用別的方式付款：其他發票服務自動開票前已補上' );

// 顧客按「提前續訂」、自己在付款頁付：續扣單由同一個函式建立，不自動扣款。
$early = static function ( array $meta ) use ( $start, $expire ): WC_Order {
	[ $sub ] = $start( $meta );
	remove_action( 'subscrpt_after_create_renew_order', array( WpSubscription::class, 'dispatch' ), 20 );
	$renewal = $expire( $sub )[0];
	add_action( 'subscrpt_after_create_renew_order', array( WpSubscription::class, 'dispatch' ), 20, 4 );
	return $renewal;
};
$page  = static function ( WC_Order $order ): array {
	$out  = array();
	$take = static function ( $info ) use ( &$out ) {
		$out = $info;
		return $info;
	};
	add_filter( 'moksafowo_payuni_transaction_args_data', $take, PHP_INT_MAX );
	$request = ( new ReflectionClass( \Moksafowo\Modules\Payuni\Api\PaymentRequest::class ) )->newInstanceWithoutConstructor();
	$gateway = new ReflectionProperty( $request, 'gateway' );
	$gateway->setValue( $request, new Credit() );
	$request->get_transaction_args( $order );
	remove_filter( 'moksafowo_payuni_transaction_args_data', $take, PHP_INT_MAX );
	return $out;
};
$renewal = $early( $company );
$out     = $page( $renewal );
$ok( '12345675' === $renewal->get_meta( Keys::INVOICE_BUYER_UBN ) && 1 === ( $out['TradeInvoice'] ?? 0 ) && ! isset( $out['CarrierType'] ), '提前續訂、跳轉付款頁：續扣單帶到統編；送出去的只請 PAYUNi 開票，內容由顧客在付款頁填', $out );
$ok( 'Company 12345675' === $pick( \Moksafowo\Modules\Payuni\Api\PaymentInvoice::direct_args( $renewal ) ), '提前續訂、免跳轉信用卡：照結帳選的統編開' );
$renewal = $early( array( '_invoice_type' => 'company', '_invoice_no' => '12345675' ) );
$out     = $page( $renewal );
$ok( 1 === ( $out['TradeInvoice'] ?? 0 ) && ! isset( $out['CarrierType'] ), '提前續訂、只有舊外掛資料、跳轉付款頁：沒有指定會員載具，由顧客在付款頁填', $out );
$ok( '沒請開票' === $pick( \Moksafowo\Modules\Payuni\Api\PaymentInvoice::direct_args( $renewal ) ), '提前續訂、只有舊外掛資料、免跳轉信用卡：不請 PAYUNi 開票' );

// 6. 只有舊外掛的發票資料。
$legacy = array(
	'RY Tools 統編' => array(
		array(
			'_invoice_type' => 'company',
			'_invoice_no'   => '12345675',
		),
		array( '12345675', '舊公司' ),
	),
	'RY Tools 捐贈' => array(
		array(
			'_invoice_type'      => 'donate',
			'_invoice_donate_no' => '919',
		),
		array( '919' ),
	),
	'RY Tools 手機條碼' => array(
		array(
			'_invoice_type'         => 'personal',
			'_invoice_carruer_type' => 'phone_barcode',
			'_invoice_carruer_no'   => '/ABC1234',
		),
		array( '/ABC1234' ),
	),
	'woomp 統編'    => array(
		array(
			'_ecpay_invoice_data' => array(
				'_invoice_type'         => 'company',
				'_invoice_tax_id'       => '12345675',
				'_invoice_company_name' => '舊公司',
			),
		),
		array( '12345675', '舊公司' ),
	),
	'綠界官方外掛 統編' => array(
		array(
			'_wooecpay_invoice_type'                => 'c',
			'_wooecpay_invoice_customer_identifier' => '12345675',
		),
		array( '12345675' ),
	),
);
foreach ( $legacy as $name => [ $meta, $words ] ) {
	[ $sub ]           = $start( $meta, 'completed', str_contains( $name, 'RY Tools 統編' ) ? '舊公司' : '' );
	[ $renewal, $out ] = $expire( $sub );
	$text              = $notes( $renewal );
	$told              = array_filter( $words, static fn( $word ) => str_contains( $text, $word ) );
	$ok( $renewal->is_paid() && $out && '沒請開票' === $pick( $out ), "{$name}：照常扣款，不請 PAYUNi 開票", array( $renewal->get_status(), $pick( $out ) ) );
	$ok( $words === array_values( $told ), "{$name}：備註寫出舊外掛留下的內容", $text );
	$ok( array_key_exists( $renewal->get_id(), $review() ), "{$name}：列入核對清單" );
	$count = substr_count( $notes( $renewal ), $words[0] );
	$ok( LegacyOrderData::skip_auto_issue( $latest( $sub ) ) && substr_count( $notes( $renewal ), $words[0] ) === $count, "{$name}：其他發票服務也不自動開，備註不重複" );
}
// 店家在續扣單選好發票類型後，下一期照它開。
$renewal = $latest( $sub );
$renewal->update_meta_data( Keys::INVOICE_TYPE, 'b2b' );
$renewal->update_meta_data( Keys::INVOICE_BUYER_UBN, '12345675' );
$renewal->set_status( 'completed' );
$renewal->save();
$ok( 'Company 12345675' === $pick( $expire( $sub )[1] ), '店家在續扣單補了發票類型：下一期照著開' );

// 7. 不受影響的。
foreach ( array(
	'沒有任何發票資料'      => array(),
	'結帳選會員載具'       => array(
		Keys::INVOICE_TYPE         => 'b2c_carrier',
		Keys::INVOICE_CARRIER_TYPE => 'member',
	),
	'RY Tools 雲端發票' => array(
		'_invoice_type'         => 'personal',
		'_invoice_carruer_type' => 'ecpay_host',
	),
) as $name => $meta ) {
	[ $sub ]           = $start( $meta );
	[ $renewal, $out ] = $expire( $sub );
	$ok( $renewal->is_paid() && 'amego' === $pick( $out ), "{$name}：照舊開會員載具", $pick( $out ) );
	$ok( ! array_key_exists( $renewal->get_id(), $review() ), "{$name}：不列入核對" );
}

PayuniPayment::$einvoice_enabled = $had_invoice;
foreach ( $keep as $name => $value ) {
	null === $value ? delete_option( $name ) : update_option( $name, $value );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
