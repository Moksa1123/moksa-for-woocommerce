<?php
/**
 * 整合測試（wp eval-file）：PAYUNi 金流、物流解密要求完整的驗證碼；速買配分期記下期數。
 *
 * 用假金鑰，不連線。測試訂單結束時刪除，設定用 pre_option 假裝，不寫資料庫。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\PayuniShipping\Api\Crypto;
use Moksafowo\Modules\Smilepay\Gateways\Credit;
use Moksafowo\Modules\Smilepay\Gateways\CreditInstallment;
use Moksafowo\Order\Meta\Keys;

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};
$fake = static function ( string $name, string $value ): void {
	add_filter( 'pre_option_' . $name, static fn() => $value );
};

$key = str_repeat( 'k', 32 );
$iv  = str_repeat( 'i', 16 );
foreach ( [ '', '_test' ] as $mode ) {
	$fake( 'moksafowo_payuni_payment_hashkey' . $mode, $key );
	$fake( 'moksafowo_payuni_payment_hashiv' . $mode, $iv );
}
$tag    = '';
$cipher = openssl_encrypt( 'Status=SUCCESS&TradeAmt=300', 'aes-256-gcm', $key, 0, $iv, $tag );
$pack   = static fn( string $t ): string => bin2hex( $cipher . ':::' . base64_encode( $t ) );
foreach ( [
	'金流' => [ PayuniPayment::class, 'decrypt' ],
	'物流' => [ Crypto::class, 'decrypt' ],
] as $who => $decrypt ) {
	$ok( '300' === ( $decrypt( $pack( $tag ) )['TradeAmt'] ?? '' ), "PAYUNi {$who}：完整的驗證碼解得開", $decrypt( $pack( $tag ) ) );
	foreach ( [ 4, 12, 15 ] as $len ) {
		$ok( [] === $decrypt( $pack( substr( $tag, 0, $len ) ) ), "PAYUNi {$who}：{$len} bytes 的驗證碼不收" );
	}
}

$fake( 'moksafowo_smilepay_installment', '6,12' );
$order = wc_create_order();
$order->set_total( '3000' );
$order->set_billing_phone( '0912345678' );
$order->save();
$id  = $order->get_id();
$url = (string) ( new CreditInstallment() )->process_payment( $id )['redirect'];
wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $sent );
$ok( '6' === (string) wc_get_order( $id )->get_meta( Keys::SMILEPAY_PAY_INSTALLMENT ) && '6' === (string) ( $sent['Stage'] ?? '' ), '分期：記下送出的期數', $sent['Stage'] ?? null );
( new Credit() )->process_payment( $id );
$ok( '' === (string) wc_get_order( $id )->get_meta( Keys::SMILEPAY_PAY_INSTALLMENT ), '改用一次付清：舊的期數清掉' );
wc_get_order( $id )->delete( true );

0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
