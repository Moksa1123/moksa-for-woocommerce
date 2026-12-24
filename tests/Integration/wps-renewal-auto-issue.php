<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要先啟用 WPSubscription）：續扣單付款後，五家發票服務自動開票送出的買受人資料。
 *
 * 續扣單由外掛呼叫 WPSubscription 的函式建立，再執行各家排程用的函式，看實際送出的內容。
 * 對外連線全部攔下，金鑰是假的，不會真的開票。
 *
 * 1. 結帳選統編、捐贈、手機條碼：續扣單照著開。
 * 2. 續扣單已經建好、沒有帶到資料：開票前補上。
 * 3. 首期訂單也沒有發票類型：綠界開會員載具，其他四家不開，和一般訂單相同。
 *
 * PayNow 的內容加密後無法在這裡解開，只看有沒有送出。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\AmegoInvoice\Module as Amego;
use Moksafowo\Modules\EcpayInvoice\Api\Helper as EcpayApi;
use Moksafowo\Modules\EcpayInvoice\Module as Ecpay;
use Moksafowo\Modules\EzpayInvoice\Module as Ezpay;
use Moksafowo\Modules\PaynowInvoice\Module as Paynow;
use Moksafowo\Modules\SmilepayInvoice\Module as Smilepay;
use Moksafowo\Order\Meta\Keys;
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

$key = str_repeat( 'k', 32 );
$iv  = str_repeat( 'i', 16 );
foreach ( array(
	'moksafowo_ecpay_invoice_sandbox_enabled'       => 'yes',
	'moksafowo_ezpay_invoice_sandbox_enabled'       => 'yes',
	'moksafowo_ezpay_invoice_sandbox_merchant_id'   => 'TESTONLY',
	'moksafowo_ezpay_invoice_sandbox_hash_key'      => $key,
	'moksafowo_ezpay_invoice_sandbox_hash_iv'       => $iv,
	'moksafowo_smilepay_invoice_sandbox_enabled'    => 'yes',
	'moksafowo_smilepay_invoice_sandbox_grvc'       => 'TESTONLY',
	'moksafowo_smilepay_invoice_sandbox_verify_key' => 'TESTONLY',
	'moksafowo_amego_invoice_sandbox_enabled'       => 'yes',
	'moksafowo_amego_invoice_sandbox_invoice_id'    => '12345678',
	'moksafowo_amego_invoice_sandbox_app_key'       => 'TESTONLY',
	'moksafowo_paynow_invoice_sandbox_enabled'      => 'yes',
	'moksafowo_paynow_invoice_sandbox_mem_cid'      => 'TESTONLY',
	'moksafowo_paynow_invoice_sandbox_mem_password' => 'TESTONLY',
) as $name => $value ) {
	add_filter( 'pre_option_' . $name, static fn() => $value, PHP_INT_MAX );
}
add_filter( 'pre_wp_mail', '__return_true' );

$sent = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args ) use ( &$sent ) {
		$sent[] = $args['body'];
		return new WP_Error( 'test', 'no network' );
	},
	PHP_INT_MAX,
	2
);

/** 各家自動開票的函式，和把送出內容轉成陣列的方法。 */
$services = array(
	'綠界'     => array( array( Ecpay::class, 'deferred_issue' ), static fn( $body ) => json_decode( EcpayApi::decrypt( json_decode( $body, true )['Data'] ), true ) ),
	'ezPay'  => array(
		array( Ezpay::class, 'async_issue' ),
		static function ( $body ) use ( $key, $iv ) {
			parse_str( (string) openssl_decrypt( (string) hex2bin( $body['PostData_'] ), 'AES-256-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv ), $data );
			return $data;
		},
	),
	'速買配'    => array( array( Smilepay::class, 'async_issue' ), static fn( $body ) => $body ),
	'光貿'     => array( array( Amego::class, 'async_issue' ), static fn( $body ) => json_decode( $body['data'], true ) ),
	'PayNow' => array( array( Paynow::class, 'async_issue' ), null ),
);
$choices  = array(
	'統編'   => array(
		array(
			Keys::INVOICE_TYPE       => 'b2b',
			Keys::INVOICE_BUYER_UBN  => '12345675',
			Keys::INVOICE_BUYER_NAME => '測試公司',
		),
		array(
			'綠界'    => array( 'CustomerIdentifier' => '12345675' ),
			'ezPay' => array( 'BuyerUBN' => '12345675' ),
			'速買配'   => array( 'Buyer_id' => '12345675' ),
			'光貿'    => array( 'BuyerIdentifier' => '12345675' ),
		),
	),
	'捐贈'   => array(
		array(
			Keys::INVOICE_TYPE      => 'b2c_donate',
			Keys::INVOICE_LOVE_CODE => '919',
		),
		array(
			'綠界'    => array( 'LoveCode' => '919' ),
			'ezPay' => array( 'LoveCode' => '919' ),
			'速買配'   => array( 'LoveKey' => '919' ),
			'光貿'    => array( 'NPOBAN' => '919' ),
		),
	),
	'手機條碼' => array(
		array(
			Keys::INVOICE_TYPE         => 'b2c_carrier',
			Keys::INVOICE_CARRIER_TYPE => 'mobile',
			Keys::INVOICE_CARRIER_NUM  => '/ABC1234',
		),
		array(
			'綠界'    => array(
				'CarrierType' => '3',
				'CarrierNum'  => '/ABC1234',
			),
			'ezPay' => array( 'CarrierNum' => '/ABC1234' ),
			'速買配'   => array( 'CarrierID' => '/ABC1234' ),
			'光貿'    => array( 'CarrierId1' => '/ABC1234' ),
		),
	),
);

$product = new WC_Product_Simple();
$product->set_name( '訂閱測試商品' );
$product->set_regular_price( '100' );
$product->update_meta_data( '_subscrpt_enabled', true );
$product->update_meta_data( '_subscrpt_timing_option', 'months' );
$product->save();

/** 建首期訂單和訂閱，再建一張已付款的續扣單。 */
$renew = static function ( array $meta ) use ( $product ): WC_Order {
	$order = wc_create_order();
	$order->add_product( wc_get_product( $product->get_id() ), 1 );
	$order->set_payment_method( 'bacs' );
	$order->set_billing_first_name( '測試' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_billing_address_1( '測試路 1 號' );
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	foreach ( $meta as $name => $value ) {
		$order->update_meta_data( $name, $value );
	}
	$order->calculate_totals();
	$order->set_status( 'completed' );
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
	$renewal = WpSubscription::create_renewal( $sub );
	$renewal->set_status( 'completed' );
	$renewal->save();
	return wc_get_order( $renewal->get_id() );
};
/** 執行自動開票，回傳送出的內容；沒送出回傳 null。 */
$issue = static function ( WC_Order $order, string $service ) use ( &$sent, $services ) {
	$sent = array();
	call_user_func( $services[ $service ][0], $order->get_id() );
	if ( ! $sent ) {
		return null;
	}
	return $services[ $service ][1] ? $services[ $service ][1]( end( $sent ) ) : array();
};

foreach ( $choices as $choice => $case ) {
	list( $meta, $expect ) = $case;
	foreach ( array_keys( $services ) as $service ) {
		foreach ( array( '建單時帶到', '開票前補上' ) as $when ) {
			$renewal = $renew( $meta );
			if ( '開票前補上' === $when ) {
				foreach ( array_keys( $meta ) as $name ) {
					$renewal->delete_meta_data( $name );
				}
				$renewal->save();
			}
			$out  = $issue( $renewal, $service );
			$want = $expect[ $service ] ?? array();
			$got  = null === $out ? null : array_intersect_key( $out, $want );
			$ok( null !== $out && array_map( 'strval', $got ) === $want, "{$service}、{$choice}、{$when}", null === $out ? '沒有送出' : array( $got, 'CarrierType' => $out['CarrierType'] ?? '' ) );
		}
	}
}

foreach ( array_keys( $services ) as $service ) {
	$out = $issue( $renew( array() ), $service );
	if ( '綠界' === $service ) {
		$ok( null !== $out && '1' === $out['CarrierType'] && '' === $out['CustomerIdentifier'], '綠界、首期也沒有發票類型：開會員載具', $out );
	} else {
		$ok( null === $out, "{$service}、首期也沒有發票類型：不開", $out );
	}
}

0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
