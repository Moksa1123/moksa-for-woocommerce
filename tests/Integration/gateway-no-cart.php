<?php
/**
 * 整合測試（測試站 wp eval-file -）：沒有購物車時（後台、REST、排程）判斷付款方式能不能用，
 * 不能發出 PHP 警告（WooCommerce 的 get_order_total() 會讀空的購物車）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

$warnings = array();
set_error_handler(
	static function ( $errno, $errstr, $errfile, $errline ) use ( &$warnings ) {
		$warnings[] = $errstr . ' @ ' . basename( (string) $errfile ) . ':' . $errline;
		return true;
	},
	E_WARNING
);

// WP-CLI 也會建購物車；後台與 REST 請求沒有，這裡照那種情況把它拿掉。
$saved_cart = WC()->cart;
WC()->cart  = null;
$checked    = 0;
foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
	if ( ! $gateway instanceof \Moksafowo\Modules\Shared\Gateways\AbstractMowcGateway ) {
		continue;
	}
	++$checked;
	$gateway->is_available();
}
restore_error_handler();
$had_cart   = null !== WC()->cart;
WC()->cart  = $saved_cart;

WP_CLI::log( '沒有購物車（' . ( $had_cart ? '有' : '沒有' ) . '），檢查 ' . $checked . ' 個金流' );
if ( $warnings ) {
	WP_CLI::error( 'NG  有警告：' . implode( ' | ', array_unique( $warnings ) ) );
}
WP_CLI::success( 'OK  沒有警告' );
