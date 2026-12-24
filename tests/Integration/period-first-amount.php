<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要啟用 WPSubscription 或 WooCommerce Subscriptions）：藍新定期定額首期，實收金額和訂單不同時不能當成付清。
 *
 * 建立委託的通知和第 1 期通知，哪一則先到、只到一則、同時到都測；交易編號相同、不同也都測。
 *
 * 1. 金額相符：付清一次，委託單號存進訂單和訂閱，自動開票金額正確。
 * 2. 金額不符：保留、記實收金額、不開票、不說付了兩次；重送什麼都不變，店家核對後才開票。
 * 3. 通知沒附金額：改用查單的委託金額比；都沒有才保留，之後帶金額的通知仍能付清。
 * 4. 已付清的訂單、有開辦費的訂單不受影響；有試用期、首期和每期金額不同的不能用這個付款方式。
 *
 * 金鑰是這支測試自己編的，跑完還原；對外連線全部攔下。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\EcpayInvoice\Api\Helper as InvoiceApi;
use Moksafowo\Modules\EcpayInvoice\Module as Invoice;
use Moksafowo\Modules\Newebpay\Api\Helper as Newebpay;
use Moksafowo\Modules\Newebpay\Api\PeriodHandler;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Modules\Newebpay\PeriodMath;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\TradeLog;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};

// 查單回應：委託金額（null 是沒有這個欄位）。其他連線記下來，一律失敗。
$query_amount = 100;
$sent         = array();
$sealed       = static function ( array $data ): string {
	$plain = wp_json_encode( $data );
	$pad   = 32 - ( strlen( $plain ) % 32 );
	return bin2hex( openssl_encrypt( $plain . str_repeat( chr( $pad ), $pad ), 'aes-256-cbc', Newebpay::hash_key(), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, Newebpay::hash_iv() ) );
};
add_filter( 'pre_wp_mail', '__return_true' );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$query_amount, &$sent, $sealed ) {
		if ( str_contains( (string) $url, 'newebpay.com' ) ) {
			$result = array( 'Status' => 1, 'AlreadyTimes' => 1 ) + ( null === $query_amount ? array() : array( 'PeriodAmt' => $query_amount ) );
			return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => wp_json_encode( array( 'period' => $sealed( array( 'Status' => 'SUCCESS', 'Message' => 'test', 'Result' => $result ) ) ) ) );
		}
		$sent[] = $args['body'] ?? '';
		return new WP_Error( 'test', 'no network' );
	},
	PHP_INT_MAX,
	3
);
$route  = static function ( int $id, array $result ) use ( $fresh ): void {
	$mtn = (string) $fresh( $id )->get_meta( '_test_mtn' );
	( new ReflectionMethod( PeriodHandler::class, 'route' ) )->invoke( null, array( 'Status' => 'SUCCESS', 'Message' => 'test', 'Result' => $result + array( 'MerchantID' => 'MS1234567', 'RespondCode' => '00', 'MerchantOrderNo' => $mtn, 'PeriodNo' => "P{$id}" ) ) );
};
$today  = wp_date( 'Y-m-d' );
$next   = wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS );
$create = static fn( int $id, int $amount, string $txn, ?string $start = null ) => $route( $id, array( 'TradeNo' => $txn . $id, 'PeriodAmt' => $amount, 'AuthTimes' => 12, 'AuthTime' => '20260101100000', 'DateArray' => ( $start ?? $today ) . ',' . $next, 'CardNo' => '400022******1111' ) );
$first  = static fn( int $id, ?int $amount, string $txn, int $times = 1 ) => $route( $id, array( 'TradeNo' => $txn . $id, 'AlreadyTimes' => $times, 'TotalTimes' => 12, 'OrderNo' => $fresh( $id )->get_meta( '_test_mtn' ) . '_' . $times, 'AuthDate' => $today . ' 10:00:00', 'NextAuthDate' => $next ) + ( null === $amount ? array() : array( 'AuthAmt' => $amount ) ) );

// 子行程：同時送出其中一則。
if ( 'child' === ( $args[0] ?? '' ) ) {
	$at = (float) $args[3];
	usleep( (int) max( 0, ( $at - microtime( true ) ) * 1000000 ) );
	'create' === $args[2] ? $create( (int) $args[1], 100, 'AA' ) : $first( (int) $args[1], 100, 'AA' );
	return;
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

$set  = array(
	'moksafowo_newebpay_enabled'              => 'yes',
	'moksafowo_newebpay_sandbox_enabled'      => 'no',
	'moksafowo_newebpay_merchant_id'          => 'MS1234567',
	'moksafowo_newebpay_hash_key'             => str_repeat( 'k', 32 ),
	'moksafowo_newebpay_hash_iv'              => str_repeat( 'i', 16 ),
	'moksafowo_ecpay_invoice_sandbox_enabled' => 'yes',
	'moksafowo_ecpay_invoice_issue_when'      => 'paid',
	'moksafowo_ecpay_invoice_delay_days'      => '0',
);
$keep = array();
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}
register_shutdown_function(
	static function () use ( $keep ): void {
		foreach ( $keep as $name => $value ) {
			null === $value ? delete_option( $name ) : update_option( $name, $value );
		}
	}
);

// 自動開票用外掛自己掛的三個時機；測試站沒開這個模組時由這裡掛上。
foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing', 'woocommerce_order_status_completed' ) as $hook ) {
	has_action( $hook, array( Invoice::class, 'maybe_issue' ) ) || add_action( $hook, array( Invoice::class, 'maybe_issue' ), 30 );
}
/** 有排自動開票就執行，回傳送出的發票金額；沒排回傳 null。 */
$invoiced = static function ( int $id ) use ( &$sent ): ?int {
	$hook = 'moksafowo_ecpay_invoice_deferred_issue';
	if ( ! as_next_scheduled_action( $hook, array( $id ), 'moksa-for-woocommerce' ) ) {
		return null;
	}
	as_unschedule_all_actions( $hook, array( $id ), 'moksa-for-woocommerce' );
	$sent = array();
	Invoice::deferred_issue( $id );
	$body = $sent ? json_decode( (string) end( $sent ), true ) : array();
	$data = isset( $body['Data'] ) ? json_decode( InvoiceApi::decrypt( $body['Data'] ), true ) : array();
	return (int) ( $data['SalesAmount'] ?? 0 );
};

$ids     = array();
$product = new WC_Product_Simple();
$product->set_name( '定期定額測試' );
$product->set_regular_price( '100' );
$product->save();
$start = static function ( float $price, float $fee ) use ( &$ids, $product ): WC_Order {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( CreditPeriod::GATEWAY_ID );
	$order->set_billing_first_name( '測試' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_billing_address_1( '測試路 1 號' );
	$order->add_product( $product, 1, array( 'subtotal' => $price, 'total' => $price ) );
	if ( $fee > 0 ) {
		$item = new WC_Order_Item_Fee();
		$item->set_name( PeriodMath::SIGNUP_FEE_NAME );
		$item->set_total( (string) $fee );
		$order->add_item( $item );
	}
	$order->calculate_totals( false );
	$order->set_total( (string) ( $price + $fee ) );
	$order->save();
	$mtn = Newebpay::generate_merchant_order_no( $order->get_id() );
	Newebpay::remember_mtn( $order, $mtn );
	$order->update_meta_data( '_test_mtn', $mtn );
	$order->update_meta_data( Keys::NEWEBPAY_PERIOD_ORDER_NO, $mtn );
	$order->save();
	$ids[] = $order->get_id();
	return $order;
};

// 每種訂閱外掛：建一張待付款的首期訂單，回傳訂單 ID、讀訂閱資料的函式。
$kinds = array();
if ( WpSubscription::active() ) {
	$kinds['WPSubscription'] = static function ( float $price = 100, float $fee = 0, bool $trial = false ) use ( $start, $product ): array {
		$order = $start( $price, $fee );
		$item  = current( $order->get_items() );
		wc_update_order_item_meta( $item->get_id(), '_subscrpt_meta', array( 'time' => 1, 'type' => 'months', 'trial' => $trial ? '7 days' : null ) );
		$sub = \SpringDevs\Subscription\Illuminate\Helper::process_new_subscription_order( $item, 'pending', wc_get_product( $product->get_id() ) );
		foreach ( array( '_subscrpt_order_id' => $order->get_id(), '_subscrpt_order_item_id' => $item->get_id(), '_subscrpt_price' => $price, Keys::WPS_GATEWAY => CreditPeriod::GATEWAY_ID ) as $name => $value ) {
			update_post_meta( $sub, $name, $value );
		}
		return array( $order->get_id(), static fn( string $key ): string => (string) get_post_meta( $sub, $key, true ), static fn(): array => WpSubscription::renewal_order_ids( $sub ) );
	};
}
if ( function_exists( 'wcs_create_subscription' ) ) {
	$kinds['WooCommerce Subscriptions'] = static function ( float $price = 100, float $fee = 0, bool $trial = false ) use ( $start, $product ): array {
		$order = $start( $price, $fee );
		$user  = get_user_by( 'login', 'wcs-renewal-test' );
		$user  = $user ? $user->ID : wp_insert_user( array( 'user_login' => 'wcs-renewal-test', 'user_pass' => wp_generate_password(), 'user_email' => 'wcs-renewal@example.com' ) );
		$sub   = wcs_create_subscription( array( 'order_id' => $order->get_id(), 'customer_id' => $user, 'billing_period' => 'month', 'billing_interval' => 1 ) );
		$sub->add_product( $product, 1, array( 'subtotal' => $price, 'total' => $price ) );
		$sub->set_payment_method( CreditPeriod::GATEWAY_ID );
		$sub->calculate_totals( false );
		$sub->set_total( (string) $price );
		$sub->save();
		if ( $trial ) {
			$sub->update_dates( array( 'trial_end' => gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS ), 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS ) ) );
		}
		return array( $order->get_id(), static fn( string $key ): string => (string) wcs_get_subscription( $sub->get_id() )->get_meta( $key ), static fn(): array => wcs_get_subscription( $sub->get_id() )->get_related_orders( 'ids', 'renewal' ) );
	};
}
if ( ! $kinds ) {
	WP_CLI::error( '要先啟用 WPSubscription 或 WooCommerce Subscriptions' );
}

$notes    = static fn( int $id ): array => array_map( static fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $id ) ) );
$mismatch = static fn( int $id ): int => count( array_filter( $notes( $id ), static fn( $n ) => (bool) preg_match( '/與訂單金額 .* 不符|does not match the order total/u', $n ) ) );
$twice    = static fn( int $id ): int => count( array_filter( $notes( $id ), static fn( $n ) => (bool) preg_match( '/重複扣款|重複付款|charged twice|paid again|再次付款|又用交易/u', $n ) ) );
$row      = static function ( int $id ) use ( $fresh ): array {
	$order = $fresh( $id );
	return array( array_map( static fn( $one ) => $one['amount'] ?? null, TradeLog::all( $order ) ), TradeLog::booked( $order ) );
};
// 修改時間不算：儲存沒有內容變動的訂單也可能更新它。
$state    = static fn( int $id ): string => (string) wp_json_encode( array( array_diff_key( $fresh( $id )->get_data(), array( 'date_modified' => 1 ) ), $notes( $id ) ) );
$paid     = array();
add_action(
	'woocommerce_payment_complete',
	static function ( $id ) use ( &$paid ): void {
		$paid[ $id ] = ( $paid[ $id ] ?? 0 ) + 1;
	}
);

$orders = array(
	'建立先到、第 1 期後到' => array( 'create', 'first' ),
	'第 1 期先到、建立後到' => array( 'first', 'create' ),
	'只有建立通知'      => array( 'create' ),
	'只有第 1 期通知'    => array( 'first' ),
);
$send   = static function ( int $id, array $order, int $amount, string $second ) use ( $create, $first ): void {
	foreach ( $order as $i => $one ) {
		$txn = 0 === $i ? 'AA' : $second;
		'create' === $one ? $create( $id, $amount, $txn ) : $first( $id, $amount, $txn );
	}
};

foreach ( $kinds as $kind => $build ) {
	foreach ( $orders as $how => $order ) {
		foreach ( 2 === count( $order ) ? array( '編號相同' => 'AA', '編號不同' => 'DD' ) : array( '' => 'AA' ) as $same => $second ) {
			$name = trim( "{$kind}、{$how} {$same}" );
			// 1. 金額相符。
			list( $id, $sub ) = $build();
			$send( $id, $order, 100, $second );
			$ok( $fresh( $id )->is_paid() && 1 === ( $paid[ $id ] ?? 0 ) && array( array( "AA{$id}" => 100.0 ), array( "AA{$id}" ) ) == $row( $id ) && 0 === $mismatch( $id ) + $twice( $id ), "{$name}：金額相符，付清一次", array( $fresh( $id )->get_status(), $paid[ $id ] ?? 0, $row( $id ), $notes( $id ) ) );
			$ok( "P{$id}" === $fresh( $id )->get_meta( Keys::NEWEBPAY_PERIOD_NO ) && "P{$id}" === $sub( Keys::NEWEBPAY_PERIOD_NO ) && '' !== $sub( Keys::NEWEBPAY_PERIOD_ORDER_NO ), "{$name}：委託單號存進訂單和訂閱，取消時才能終止", array( $fresh( $id )->get_meta( Keys::NEWEBPAY_PERIOD_NO ), $sub( Keys::NEWEBPAY_PERIOD_NO ) ) );
			$ok( 100 === $invoiced( $id ), "{$name}：金額相符，自動開票 100 元" );
			$was = $state( $id );
			$send( $id, $order, 100, $second );
			$ok( $was === $state( $id ) && 1 === $paid[ $id ], "{$name}：金額相符，通知重送什麼都不變" );

			// 2. 金額不符。
			list( $id, $sub ) = $build();
			$send( $id, $order, 70, $second );
			$ok( $fresh( $id )->has_status( 'on-hold' ) && "AA{$id}" === $fresh( $id )->get_transaction_id() && array( array( "AA{$id}" => 70.0 ), array( "AA{$id}" ) ) == $row( $id ), "{$name}：只收到 70 元，保留並記下實收金額", array( $fresh( $id )->get_status(), $row( $id ) ) );
			$ok( 1 === $mismatch( $id ) && 0 === $twice( $id ), "{$name}：金額不符的備註一則，不說付了兩次", $notes( $id ) );
			$got = $invoiced( $id );
			$ok( null === $got, "{$name}：金額不符，不自動開票", $got );
			$ok( "P{$id}" === $sub( Keys::NEWEBPAY_PERIOD_NO ), "{$name}：金額不符也存委託單號", $sub( Keys::NEWEBPAY_PERIOD_NO ) );
			$was = $state( $id );
			$send( $id, $order, 70, $second );
			$ok( $was === $state( $id ), "{$name}：金額不符，通知重送什麼都不變", $notes( $id ) );
			$fresh( $id )->update_status( 'processing' );
			$ok( $fresh( $id )->is_paid() && null !== $invoiced( $id ), "{$name}：店家核對後改成處理中，這時才開票", $fresh( $id )->get_status() );
			$was = $state( $id );
			$send( $id, $order, 70, $second );
			$ok( $was === $state( $id ) && 0 === $twice( $id ), "{$name}：店家核對後通知重送，什麼都不變", $notes( $id ) );
		}
	}

	// 同時到。
	$self = '';
	foreach ( (array) ( $GLOBALS['argv'] ?? array() ) as $arg ) {
		$self = str_ends_with( (string) $arg, '.php' ) ? (string) $arg : $self;
	}
	for ( $i = 1; $i <= 3; $i++ ) {
		list( $id, $sub ) = $build();
		$at               = (string) ( microtime( true ) + 4 );
		$jobs             = array();
		foreach ( array( 'create', 'first' ) as $one ) {
			$jobs[] = proc_open( array( 'wp', 'eval-file', $self, 'child', (string) $id, $one, $at ), array( 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes );
		}
		array_map( 'proc_close', $jobs );
		$done = count( array_filter( $notes( $id ), static fn( $n ) => str_contains( $n, 'on-hold' ) || str_contains( $n, '保留' ) ) );
		$ok( $fresh( $id )->is_paid() && array( array( "AA{$id}" => 100.0 ), array( "AA{$id}" ) ) == $row( $id ) && 0 === $mismatch( $id ) + $twice( $id ) + $done && "P{$id}" === $sub( Keys::NEWEBPAY_PERIOD_NO ), "{$kind}、兩則同時到（第 {$i} 次）：付清一次", array( $fresh( $id )->get_status(), $row( $id ), $notes( $id ) ) );
	}

	// 3. 沒附金額。
	list( $id ) = $build();
	$first( $id, null, 'AA' );
	$ok( $fresh( $id )->is_paid() && array( "AA{$id}" ) === $row( $id )[1], "{$kind}、第 1 期通知沒附金額，查單金額相符：照常付清", $fresh( $id )->get_status() );
	$query_amount = 70;
	list( $id )   = $build();
	$first( $id, null, 'AA' );
	$ok( $fresh( $id )->has_status( 'on-hold' ) && 70.0 === $row( $id )[0][ "AA{$id}" ], "{$kind}、第 1 期通知沒附金額，查單金額不符：保留", array( $fresh( $id )->get_status(), $row( $id ) ) );
	$query_amount = null;
	list( $id )   = $build();
	$first( $id, null, 'AA' );
	$ok( $fresh( $id )->has_status( 'on-hold' ) && array() === $row( $id )[0], "{$kind}、通知和查單都沒有金額：保留，不記成收過", array( $fresh( $id )->get_status(), $row( $id ) ) );
	$was = $state( $id );
	$first( $id, null, 'AA' );
	$ok( $was === $state( $id ), "{$kind}、都沒有金額的通知重送：什麼都不變" );
	$first( $id, 100, 'AA' );
	$ok( $fresh( $id )->is_paid(), "{$kind}、之後同一筆帶著金額再來：付清", $fresh( $id )->get_status() );
	$query_amount = 100;

	// 小數：送去藍新的是無條件進位。
	list( $id ) = $build( 99.5 );
	$first( $id, 100, 'AA' );
	$ok( $fresh( $id )->is_paid(), "{$kind}、訂單 99.5 元、實收 100 元：算相符", $fresh( $id )->get_status() );

	// 4. 已付清的不變。
	list( $id ) = $build();
	PaidOrder::complete( $fresh( $id ), "CC{$id}" );
	$was = array( $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id(), $row( $id ), $notes( $id ) );
	$first( $id, 70, 'AA' );
	$ok( $was === array( $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id(), $row( $id ), $notes( $id ) ), "{$kind}、已付清的訂單再收到第 1 期通知：狀態、交易編號、備註不變" );

	// 試用期、首期和每期金額不同。
	list( $id ) = $build( 100, 0, true );
	$ok( null === CreditPeriod::schedule_for_order( $fresh( $id ) ), "{$kind}、有試用期：不能用定期定額" );
	list( $id ) = $build();
	$order      = $fresh( $id );
	$order->set_total( '80' );
	$order->save();
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( '首期折扣' );
	$fee->set_total( '-20' );
	$order->add_item( $fee );
	$order->save();
	$ok( null === CreditPeriod::schedule_for_order( $fresh( $id ) ), "{$kind}、首期和每期金額不同：不能用定期定額" );

	// 開辦費：首期 150 元用一般刷卡付清，委託每期 100 元，第 1 次扣款是下一期。
	list( $id, $sub, $renewals ) = $build( 100, 50 );
	if ( 'WPSubscription' !== $kind ) {
		$ok( null === CreditPeriod::schedule_for_order( $fresh( $id ) ), "{$kind}、有開辦費：不能用定期定額" );
		continue;
	}
	$plan = CreditPeriod::schedule_for_order( $fresh( $id ) );
	$ok( 50 === ( $plan['upfront'] ?? 0 ) && 100 === ( $plan['amount'] ?? 0 ), "{$kind}、有開辦費：首期另外付，委託每期 100 元", $plan );
	PaidOrder::complete( $fresh( $id ), "CC{$id}" );
	$fresh( $id )->update_status( 'completed' );
	$query_amount = 100;
	$create( $id, 100, 'AA', $next );
	$first( $id, 100, 'BB' );
	$new = array_values( $renewals() );
	$ok( $fresh( $id )->is_paid() && "CC{$id}" === $fresh( $id )->get_transaction_id() && 0 === $mismatch( $id ) + $twice( $id ) && 150 === $invoiced( $id ), "{$kind}、有開辦費：首期 150 元維持付清，不會被當成金額不符", array( $fresh( $id )->get_status(), $notes( $id ) ) );
	$ok( 1 === count( $new ) && $fresh( (int) $new[0] )->is_paid() && 100.0 === (float) $fresh( (int) $new[0] )->get_total(), "{$kind}、有開辦費：委託第 1 次扣款建成續訂單", array( $new, $new ? $fresh( (int) $new[0] )->get_status() : '' ) );
	$ids = array_merge( $ids, array_map( 'intval', $new ) );
}

$product->delete( true );
WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
