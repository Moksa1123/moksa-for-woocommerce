<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：
 *
 * 1. 沒存過的開關讀取時不查資料庫；第一次存檔後，同一請求和下一個請求都讀到新值；刪掉後回到不存在。
 * 2. 自帶翻譯讀 .l10n.php；放了官方語言包時官方優先，官方沒有的句子由自帶翻譯補上。
 *
 * 設定和語言包跑完還原。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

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
// 用新的 wp 行程當作下一個請求。
$next = static fn( string $code ): string => trim( (string) WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ), array( 'return' => true, 'launch' => true, 'exit_error' => false ) ) );

$name = 'moksafowo_ktj_enabled';
$old  = get_option( $name, null );
delete_option( $name );

$read = 'global $wpdb; $n = $wpdb->num_queries; $v = get_option( "' . $name . '", "none" ); echo $v, "|", $wpdb->num_queries - $n, "|", null === Moksafowo\Plugin::instance()->modules()->booted( "ktj" ) ? "off" : "on";';
$ok( 'none|0|off' === $next( $read ), '沒存過的開關：不查資料庫、模組不啟動', $next( $read ) );
$save = 'get_option( "' . $name . '" ); update_option( "' . $name . '", "yes" ); echo get_option( "' . $name . '" );';
$got  = $next( $save );
$ok( 'yes' === $got, '第一次存檔後，同一請求讀到新值', $got );
$got = $next( $read );
$ok( 'yes|0|on' === $got, '下一個請求馬上生效', $got );
$next( 'delete_option( "' . $name . '" );' );
$got = $next( $read );
$ok( 'none|0|off' === $got, '刪掉後回到不存在', $got );
if ( null !== $old ) {
	update_option( $name, $old );
}

$domain = 'moksa-for-woocommerce';
$pack   = WP_LANG_DIR . '/plugins/' . $domain . '-zh_TW';
$saved  = array();
foreach ( array( '.mo', '.l10n.php' ) as $ext ) {
	if ( is_file( $pack . $ext ) ) {
		$saved[ $ext ] = file_get_contents( $pack . $ext );
		unlink( $pack . $ext );
	}
}
$bundled = include WP_PLUGIN_DIR . '/' . $domain . '/languages/' . $domain . '-zh_TW.l10n.php';
$keys    = array_values( array_filter( array_keys( $bundled['messages'] ), static fn( $k ) => ! str_contains( $k, "\4" ) ) );
$show    = 'switch_to_locale( "zh_TW" ); echo __( base64_decode( "' . base64_encode( $keys[0] ) . '" ), "' . $domain . '" ), "|", __( base64_decode( "' . base64_encode( $keys[1] ) . '" ), "' . $domain . '" );';

$got = $next( $show );
$ok( $bundled['messages'][ $keys[0] ] . '|' . $bundled['messages'][ $keys[1] ] === $got, '沒有官方語言包：用自帶翻譯', $got );

wp_mkdir_p( dirname( $pack ) );
$official = array(
	'domain'       => $domain,
	'plural-forms' => 'nplurals=1; plural=0;',
	'language'     => 'zh_TW',
	'messages'     => array( $keys[0] => '官方譯文' ),
);
require_once ABSPATH . WPINC . '/pomo/mo.php';
$mo = new MO();
$mo->add_entry( new Translation_Entry( array( 'singular' => $keys[0], 'translations' => array( '官方譯文' ) ) ) );
$mo->export_to_file( $pack . '.mo' );
$got = $next( $show );
$ok( '官方譯文|' . $bundled['messages'][ $keys[1] ] === $got, '官方語言包（只有 .mo）優先，缺的由自帶補', $got );
file_put_contents( $pack . '.l10n.php', '<?php return ' . var_export( $official, true ) . ';' );
$got = $next( $show );
$ok( '官方譯文|' . $bundled['messages'][ $keys[1] ] === $got, '官方語言包（.mo 加 .l10n.php）優先，缺的由自帶補', $got );

foreach ( array( '.mo', '.l10n.php' ) as $ext ) {
	unlink( $pack . $ext );
	if ( isset( $saved[ $ext ] ) ) {
		file_put_contents( $pack . $ext, $saved[ $ext ] );
	}
}

$fail ? WP_CLI::error( $fail . ' 項失敗' ) : WP_CLI::success( '全部通過' );
