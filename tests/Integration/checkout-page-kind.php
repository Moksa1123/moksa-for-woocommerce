<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：同一家店有傳統和區塊兩種結帳頁時，只有區塊那頁藏 city。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Address\BlockField;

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

$block   = '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"></div><!-- /wp:woocommerce/checkout -->';
$make    = static fn( string $type, string $name, string $content ): int => (int) wp_insert_post(
	[
		'post_type'    => $type,
		'post_status'  => 'publish',
		'post_name'    => $name,
		'post_title'   => $name,
		'post_content' => wp_slash( $content ),
	]
);
$ids     = [
	'block'     => $make( 'page', 'moksafowo-test-block', $block ),
	'shortcode' => $make( 'page', 'moksafowo-test-shortcode', '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->' ),
	'classic'   => $make( 'page', 'moksafowo-test-classic', '<!-- wp:woocommerce/classic-shortcode {"shortcode":"checkout"} /-->' ),
	'builder'   => $make( 'page', 'moksafowo-test-builder', '' ),
	'empty'     => $make( 'page', 'moksafowo-test-empty', '' ),
];
$main    = 0;
$ajax    = false;
$is_page = static fn(): bool => true;
$page_id = static function () use ( &$main ): int {
	return $main;
};
$is_ajax = static function () use ( &$ajax ): bool {
	return $ajax;
};
add_filter( 'woocommerce_is_checkout', $is_page );
add_filter( 'woocommerce_get_checkout_page_id', $page_id );
add_filter( 'wp_doing_ajax', $is_ajax );
$old_query = $GLOBALS['wp_query'];

$hidden = static function ( string $official, string $current ) use ( &$main, $ids ): bool {
	$main                = $ids[ $official ];
	$GLOBALS['wp_query'] = '' === $current ? new WP_Query() : new WP_Query( [ 'page_id' => $ids[ $current ] ] );
	$locale              = BlockField::make_tw_city_optional( [] );
	return ! empty( $locale['TW']['city']['hidden'] );
};

$template = 0;
try {
	$ok( $hidden( 'block', 'block' ), '只有區塊結帳：藏 city' );
	$ok( ! $hidden( 'shortcode', 'shortcode' ), '只有短代碼：不藏' );
	$ok( ! $hidden( 'classic', 'classic' ), '結帳頁是傳統結帳區塊：不藏' );
	$ok( ! $hidden( 'block', 'shortcode' ), '兩種並存，在短代碼那頁：不藏' );
	$ok( ! $hidden( 'block', 'builder' ), '兩種並存，在其他外掛做的結帳頁：不藏' );
	$ok( ! $hidden( 'block', '' ), '還沒有頁面（不經 AJAX 送出傳統結帳）：不藏' );
	$ajax = true;
	$ok( ! $hidden( 'block', 'block' ), 'AJAX 更新或送出傳統結帳：不藏' );
	$ajax = false;

	// 是不是放在範本，同一個請求只查一次，所以排在最後。
	if ( wp_is_block_theme() ) {
		$template = $make( 'wp_template', 'page-checkout', $block );
		wp_set_object_terms( $template, get_stylesheet(), 'wp_theme' );
		$ok( $hidden( 'empty', 'empty' ), '區塊放在網站範本：藏 city' );
		$ok( ! $hidden( 'empty', 'shortcode' ), '區塊放在網站範本，在短代碼那頁：不藏' );
	}
} finally {
	$GLOBALS['wp_query'] = $old_query;
	remove_filter( 'woocommerce_is_checkout', $is_page );
	remove_filter( 'woocommerce_get_checkout_page_id', $page_id );
	remove_filter( 'wp_doing_ajax', $is_ajax );
	foreach ( array_filter( [ ...array_values( $ids ), $template ] ) as $id ) {
		wp_delete_post( $id, true );
	}
}

$fail ? WP_CLI::error( $fail . ' 項失敗' ) : WP_CLI::success( '全部通過' );
