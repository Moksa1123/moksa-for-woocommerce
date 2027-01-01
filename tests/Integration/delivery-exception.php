<?php
/**
 * 整合測試（只在本機測試站 wp eval-file <檔> setup，再 wp eval-file <檔>）：出貨後收到配送異常。
 *
 * 1. 三家的貨態通知真的打到通知網址：已出貨的訂單狀態、庫存不變，不寄失敗信，留請商家處理的備註；重送也一樣。
 * 2. 之後到店、取貨照常前進；包裹確定回到賣家，取貨付款才取消並加回庫存。
 * 3. 補查（綠界、統一金流）收到同樣的貨態，結果一樣。
 * 4. 對照：直接把訂單改成失敗，庫存會加回、會寄信，證明上面的檢查量得到。
 *
 * setup 會填假金鑰、開三家物流、放一個攔信的 mu-plugin；不連物流商。容器內的網站主機名稱用 MOKSAFOWO_TEST_HOST（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\EcpayShipping\Api\Helper as EcpayHelper;
use Moksafowo\Modules\EcpayShipping\Webhook\Reconciler as EcpayReconciler;
use Moksafowo\Modules\NewebpayShipping\Api\Helper as NewebpayHelper;
use Moksafowo\Modules\PayuniShipping\PayuniShipping;
use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;
use Moksafowo\Modules\PayuniShipping\Webhook\Reconciler as PayuniReconciler;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}
$stub = WPMU_PLUGIN_DIR . '/moksafowo-test-delivery-exception.php';
if ( 'setup' === ( $args[0] ?? '' ) ) {
	foreach (
		array(
			'moksafowo_ecpay_shipping_enabled'             => 'yes',
			'moksafowo_ecpay_shipping_sandbox_enabled'     => 'no',
			'moksafowo_ecpay_shipping_merchant_id'         => '2000933',
			'moksafowo_ecpay_shipping_hash_key'            => 'LOCALTESTKEY0001',
			'moksafowo_ecpay_shipping_hash_iv'             => 'LOCALTESTIV00001',
			'moksafowo_payuni_shipping_enabled'            => 'yes',
			'moksafowo_payuni_payment_testmode_enabled'    => 'no',
			'moksafowo_payuni_payment_merchant_id'         => 'LOCALTEST',
			'moksafowo_payuni_payment_hashkey'             => str_repeat( 'k', 32 ),
			'moksafowo_payuni_payment_hashiv'              => str_repeat( 'i', 16 ),
			'moksafowo_newebpay_shipping_enabled'          => 'yes',
			'moksafowo_newebpay_shipping_sandbox_enabled'  => 'no',
			'moksafowo_newebpay_shipping_merchant_id'      => 'LOCALTEST',
			'moksafowo_newebpay_shipping_hash_key'         => str_repeat( 'n', 32 ),
			'moksafowo_newebpay_shipping_hash_iv'          => str_repeat( 'v', 16 ),
		) as $name => $value
	) {
		update_option( $name, $value );
	}
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	file_put_contents(
		$stub,
		<<<'PHP'
<?php
add_filter(
	'pre_wp_mail',
	static function ( $pre, $atts ) {
		global $wpdb;
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'moksafowo_test_mail_' . uniqid( '', true ), 'option_value' => (string) $atts['subject'], 'autoload' => 'off' ) );
		return true;
	},
	1,
	2
);
foreach ( array( 'failed_order', 'customer_failed_order' ) as $id ) {
	add_filter( 'woocommerce_email_subject_' . $id, static fn() => 'FAILED-MAIL' );
}
PHP
	);
	WP_CLI::success( '佈置完成' );
	return;
}
if ( ! file_exists( $stub ) || ! class_exists( EcpayHelper::class ) || ! has_action( 'moksafowo_payuni_update_shipping_order_status' ) ) {
	WP_CLI::error( '先用 setup 佈置' );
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

$product = new WC_Product_Simple();
$product->set_name( '配送異常測試商品' );
$product->set_regular_price( '100' );
$product->set_manage_stock( true );
$product->set_stock_quantity( 500 );
$product->save();

$made  = array();
$run   = substr( (string) time(), -6 );
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
$stock = static function () use ( $product ): int {
	wp_cache_flush();
	return (int) wc_get_product( $product->get_id() )->get_stock_quantity();
};
$mails = static function (): int {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'moksafowo_test_mail_%' AND option_value = 'FAILED-MAIL'" );
};
$hints = static fn( int $id ): int => count(
	array_filter(
		wc_get_order_notes( array( 'order_id' => $id ) ),
		static fn( $n ) => str_contains( $n->content, 'not confirmed to be back with you' ) || str_contains( $n->content, '還沒有確認包裹回到您手上' )
	)
);
$make  = static function ( string $carrier, string $gateway ) use ( $product, &$made, $run ): WC_Order {
	$order = wc_create_order();
	$order->add_product( $product, 1 );
	$item = new WC_Order_Item_Shipping();
	$item->set_method_id( 'test_cvs' );
	$order->add_item( $item );
	$order->set_payment_method( $gateway );
	$order->set_billing_email( 'a@example.com' );
	$order->calculate_totals( false );
	$order->save();
	$no = $carrier . $run . $order->get_id();
	if ( 'EC' === $carrier ) {
		$order->update_meta_data(
			Keys::ECPAY_LOGISTIC_RECORDS,
			array(
				array(
					'id'       => $no,
					'mtn'      => 'MO' . str_pad( (string) $order->get_id(), 6, '0', STR_PAD_LEFT ) . 'Rabc',
					'subtype'  => 'UNIMARTC2C',
					'rtn_code' => '',
				),
			)
		);
	} elseif ( 'PU' === $carrier ) {
		$order->update_meta_data( OrderMeta::ShipTradeNo, $no );
		$order->update_meta_data( OrderMeta::ShipType, '1' );
	} else {
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO, $no );
	}
	$order->save();
	$order->update_status( 'processing' );
	$order->update_status( 'moksa-shipped' );
	$made[] = $order->get_id();
	return wc_get_order( $order->get_id() );
};

$host = getenv( 'MOKSAFOWO_TEST_HOST' );
$base = 'http://' . ( $host ? $host : 'wp' ) . '/?wc-api=';
$post = static function ( string $api, array $body ) use ( $base ): string {
	// 測試站的 mock 會擋 WordPress 的對外連線，直接用 curl 打自己。
	$c = curl_init( $base . $api );
	curl_setopt_array(
		$c,
		array(
			CURLOPT_POSTFIELDS     => http_build_query( $body ),
			CURLOPT_HTTPHEADER     => array( 'Host: localhost:8138' ),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 30,
		)
	);
	$out = (string) curl_exec( $c );
	return curl_getinfo( $c, CURLINFO_RESPONSE_CODE ) . ' ' . substr( $out, 0, 60 );
};
$pad    = static fn( string $s ): string => $s . str_repeat( chr( 32 - strlen( $s ) % 32 ), 32 - strlen( $s ) % 32 );
$notify = array(
	'EC' => static function ( WC_Order $o, string $code, string $desc ) use ( $post ): string {
		$r                     = $o->get_meta( Keys::ECPAY_LOGISTIC_RECORDS )[0];
		$body                  = array(
			'MerchantID'        => EcpayHelper::merchant_id(),
			'MerchantTradeNo'   => $r['mtn'],
			'RtnCode'           => $code,
			'RtnMsg'            => $desc,
			'AllPayLogisticsID' => $r['id'],
			'LogisticsSubType'  => 'UNIMARTC2C',
		);
		$body['CheckMacValue'] = EcpayHelper::generate_check_mac_value( $body );
		return $post( 'moksafowo_ecpay_shipping_status', $body );
	},
	'PU' => static function ( WC_Order $o, string $code, string $desc ) use ( $post ): string {
		$info = PayuniShipping::encrypt(
			array(
				'Status'         => 'SUCCESS',
				'ApiType'        => 'ShipStatus',
				'ShipTradeNo'    => $o->get_meta( OrderMeta::ShipTradeNo ),
				'ShipStatus'     => $code,
				'ShipStatusDesc' => $desc,
				'ShipStatusTime' => '2027-01-01 10:00:00',
			)
		);
		return $post(
			'moksafowo_payuni_shipping_711_notify',
			array(
				'EncryptInfo' => $info,
				'HashInfo'    => PayuniShipping::hash_info( $info ),
			)
		);
	},
	'NP' => static function ( WC_Order $o, string $code, string $desc ) use ( $post, $pad ): string {
		$json = wp_json_encode(
			array(
				'MerchantID'      => NewebpayHelper::merchant_id(),
				'MerchantOrderNo' => $o->get_meta( Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO ),
				'Retld'           => $code,
				'RetString'       => $desc,
			)
		);
		$info = bin2hex( openssl_encrypt( $pad( $json ), 'aes-256-cbc', NewebpayHelper::hash_key(), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, NewebpayHelper::hash_iv() ) );
		return $post(
			'moksafowo_newebpay_shipping_status',
			array(
				'Status'    => 'SUCCESS',
				'TradeInfo' => $info,
				'TradeSha'  => strtoupper( hash( 'sha256', 'HashKey=' . NewebpayHelper::hash_key() . '&' . $info . '&HashIV=' . NewebpayHelper::hash_iv() ) ),
			)
		);
	},
);
$plans = array(
	'PU' => array( '統一金流', array( '33' => '道路中斷(PPS-PPS014)', '43' => '賠償訂單', '44' => '包裹遺失', '46' => '包裹拋棄' ), '32', '11', array( '51', '退件商品已完成取件(RESPBCOL-BCOL)' ) ),
	'EC' => array( '綠界', array_fill_keys( array( '2033', '2034', '2042', '3303', '3305', '3306', '4004', '5001', '5002' ), '配送異常' ), '2073', '2067', array( '2070', '賣家已取退回包裹' ) ),
	'NP' => array( '藍新', array_fill_keys( array( '-7', '-10', '-11', '15' ), '異常' ), '5', '6', array( '-1', '商品已退回廠商' ) ),
);

foreach ( $plans as $carrier => [ $name, $codes, $arrived, $picked, $returned ] ) {
	foreach ( array( 'cod', 'moksafowo_ecpay_credit' ) as $gateway ) {
		foreach ( $codes as $code => $desc ) {
			$code   = (string) $code;
			$o      = $make( $carrier, $gateway );
			$id     = $o->get_id();
			$before = $stock();
			$mail   = $mails();
			$http   = array( $notify[ $carrier ]( $o, $code, $desc ), $notify[ $carrier ]( $o, $code, $desc ) );
			$now    = $fresh( $id );
			$ok(
				'moksa-shipped' === $now->get_status() && $stock() === $before && $mails() === $mail && $hints( $id ) >= 1 && str_starts_with( $http[0], '200' ),
				"{$name} {$gateway} 通知 {$code} 送兩次：狀態、庫存不變，不寄失敗信，有備註",
				array( $http, $now->get_status(), $before, $stock(), $mail, $mails(), $hints( $id ) )
			);
			if ( array_key_first( $codes ) === (int) $code || (string) array_key_first( $codes ) === $code ) {
				$notify[ $carrier ]( $o, $arrived, '到店' );
				$mid = $fresh( $id )->get_status();
				$notify[ $carrier ]( $o, $code, $desc );
				$late = $fresh( $id )->get_status();
				$notify[ $carrier ]( $o, $picked, '取貨' );
				$end = $fresh( $id )->get_status();
				$ok( array( 'moksa-cvs-arrived', 'moksa-cvs-arrived', 'completed' ) === array( $mid, $late, $end ) && $stock() === $before, "{$name} {$gateway} 異常後到店、又一次異常、取貨：照常前進", array( $mid, $late, $end, $stock(), $before ) );

				$o      = $make( $carrier, $gateway );
				$id     = $o->get_id();
				$before = $stock();
				$notify[ $carrier ]( $o, $code, $desc );
				$notify[ $carrier ]( $o, $returned[0], $returned[1] );
				$notify[ $carrier ]( $o, $returned[0], $returned[1] );
				$end  = $fresh( $id )->get_status();
				$want = 'cod' === $gateway ? array( 'cancelled', $before + 1 ) : array( 'moksa-unclaimed', $before );
				$ok( array( $end, $stock() ) === $want, "{$name} {$gateway} 異常後確定回到賣家（送兩次）：" . ( 'cod' === $gateway ? '取消、庫存加回一次' : '未取件、庫存不動' ), array( $end, $stock(), $want ) );
			}
		}
	}
}

// 補查：同一張已出貨的訂單，查到異常、再查到到店和取貨。
$reply = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$reply ) {
		if ( ! $reply ) {
			return $pre;
		}
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => 'PU' === $reply[0]
				? wp_json_encode(
					array(
						'EncryptInfo' => PayuniShipping::encrypt(
							array(
								'Status'         => 'SUCCESS',
								'ShipStatus'     => $reply[1],
								'ShipStatusDesc' => $reply[2],
							)
						),
					)
				)
				: '1|LogisticsStatus=' . $reply[1] . '&RtnMsg=' . rawurlencode( $reply[2] ),
		);
	},
	1,
	3
);
foreach ( array( 'PU' => array( PayuniReconciler::class, 'reconcile' ), 'EC' => array( EcpayReconciler::class, 'reconcile' ) ) as $carrier => $check ) {
	[ $name, $codes, $arrived, $picked ] = $plans[ $carrier ];
	foreach ( $codes as $code => $desc ) {
		$o      = $make( $carrier, 'cod' );
		$id     = $o->get_id();
		$before = $stock();
		$mail   = $mails();
		$seen   = array();
		foreach ( array( array( (string) $code, $desc ), array( (string) $code, $desc . '2' ), array( $arrived, '到店' ), array( $picked, '取貨' ) ) as $step ) {
			$reply = array( $carrier, $step[0], $step[1] );
			$check( $fresh( $id ) );
			$reply  = array();
			$seen[] = $fresh( $id )->get_status();
		}
		$ok( array( 'moksa-shipped', 'moksa-shipped', 'moksa-cvs-arrived', 'completed' ) === $seen && $stock() === $before && $mails() === $mail && $hints( $id ) >= 1, "{$name} 補查 {$code}：狀態、庫存不變，不寄失敗信；之後照常前進", array( $seen, $stock(), $before, $mails() - $mail, $hints( $id ) ) );
	}
}

$o      = $make( 'PU', 'cod' );
$before = $stock();
$mail   = $mails();
$o->update_status( 'failed' );
$ok( $stock() === $before + 1 && $mails() > $mail, '對照：直接改成失敗會加回庫存、會寄失敗信', array( $before, $stock(), $mail, $mails() ) );

foreach ( $made as $id ) {
	wc_get_order( $id )->delete( true );
}
$product->delete( true );
$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE 'moksafowo_test_mail_%'" );

0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
