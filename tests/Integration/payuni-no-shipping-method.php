<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：傳統結帳更新時，顧客還沒有選運送方式也不能出 PHP 警告。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\PayuniShipping\PayuniShipping;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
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

wc_load_cart();
$old = WC()->session->get( 'chosen_shipping_methods' );

$cases = [
	'購物車不用寄送（沒有這筆資料）' => null,
	'空陣列'                         => [],
	'第一個包裹沒選'                 => [ '' ],
	'只有第二個包裹有選'             => [ 1 => 'flat_rate:1' ],
	'別家的運送方式'                 => [ 'flat_rate:1' ],
	'沒有編號的運送方式'             => [ 'flat_rate' ],
	'PAYUNi 超商'                    => [ 'moksafowo_payuni_shipping_711_c2c:1' ],
];
foreach ( $cases as $label => $chosen ) {
	WC()->session->set( 'chosen_shipping_methods', $chosen );
	$problems = [];
	set_error_handler(
		static function ( int $no, string $text ) use ( &$problems ): bool {
			$problems[] = $text;
			return true;
		}
	);
	try {
		$result = PayuniShipping::shipping_choose_cvs_info( [ '.keep' => 'x' ] );
	} catch ( \Throwable $e ) {
		$problems[] = get_class( $e ) . ': ' . $e->getMessage();
		$result     = null;
	} finally {
		restore_error_handler();
	}
	$ok( [] === $problems, $label . '：沒有警告', $problems );
	$ok( [ '.keep' => 'x' ] === $result, $label . '：回傳內容不變', $result );
}

WC()->session->set( 'chosen_shipping_methods', $old );
$fail ? WP_CLI::error( $fail . ' 項失敗' ) : WP_CLI::success( '全部通過' );
