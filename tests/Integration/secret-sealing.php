<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：PAYUNi、LINE Pay、順豐、嘉里大榮的金鑰一律加密存放。
 *
 * 1. 模組關著存金鑰 → 加密；之後打開模組讀得回來。
 * 2. 舊的原文 → 補加密，重跑兩次不再變；沒有加密用的鑰匙時保留原值，換過鑰匙時原本的密文保留。
 * 3. 密文原樣存回不會加密兩次（本外掛沒有匯出匯入設定的功能，搬站工具是直接搬資料）。
 *
 * 全部用假值，失敗時也只印欄位名稱。設定跑完還原。另一個設定環境（沒有或換過鑰匙）用新的 wp 行程跑。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Plugin;
use Moksafowo\Settings\SecretSealer;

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
// 資料庫裡的原樣，不經過任何 filter。
$raw = static function ( string $name ): ?string {
	global $wpdb;
	return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
};
$put = static function ( string $name, ?string $value ) use ( $raw ): void {
	global $wpdb;
	if ( null === $value ) {
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
	} elseif ( null === $raw( $name ) ) {
		$wpdb->insert( $wpdb->options, array( 'option_name' => $name, 'option_value' => $value, 'autoload' => 'on' ) );
	} else {
		$wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => $name ) );
	}
	wp_cache_flush();
};
$wp  = static fn( string $code, string $key = '' ): string => trim(
	(string) WP_CLI::runcommand(
		( '' !== $key ? '--exec=' . escapeshellarg( "define( 'MOKSAFOWO_VAULT_KEY', '" . trim( $key, '-' ) . "' );" ) . ' ' : '' ) . 'eval ' . escapeshellarg( $code ),
		array(
			'return'     => true,
			'launch'     => true,
			'exit_error' => false,
		)
	)
);

$names   = Plugin::ENCRYPTED_OPTIONS;
$modules = array( 'payuni', 'payuni_shipping', 'linepay', 'sf', 'ktj' );
$keep    = array( SecretSealer::DONE => $raw( SecretSealer::DONE ) );
foreach ( array_merge( $names, array_map( static fn( $m ) => "moksafowo_{$m}_enabled", $modules ) ) as $name ) {
	$keep[ $name ] = $raw( $name );
	$put( $name, null );
}
$fake    = static fn( string $name ): string => 'fake-' . md5( $name );
$sealed  = static fn( string $name ): bool => str_starts_with( (string) $raw( $name ), 'MOWPv1:' );
$missing = static fn( callable $good ): array => array_values( array_filter( $names, static fn( $n ) => ! $good( $n ) ) );
$read    = 'echo wp_json_encode( array_map( static fn( $n ) => "fake-" . md5( $n ) === get_option( $n ), \Moksafowo\Plugin::ENCRYPTED_OPTIONS ) );';
$all_ok  = wp_json_encode( array_fill( 0, count( $names ), true ) );

// 1. 模組關著存。
foreach ( $names as $name ) {
	update_option( $name, $fake( $name ) );
}
$ok( array() === $missing( $sealed ), '四家模組都關著：存進資料庫就是加密的', $missing( $sealed ) );
$ok( $all_ok === $wp( $read ), '模組關著：讀得回來' );
foreach ( $modules as $m ) {
	update_option( "moksafowo_{$m}_enabled", 'yes' );
}
$ok( $all_ok === $wp( $read ), '之後打開模組：讀得回來' );
$first = $raw( $names[0] );
update_option( $names[0], 'fake-new' );
$ok( $sealed( $names[0] ) && $first !== $raw( $names[0] ) && 'fake-new' === get_option( $names[0] ), '模組開著改金鑰：換成新的' );

// 2. 舊的原文。
foreach ( $modules as $m ) {
	$put( "moksafowo_{$m}_enabled", null );
}
foreach ( $names as $name ) {
	$put( $name, $fake( $name ) );
}
$put( SecretSealer::DONE, null );
$run    = '\Moksafowo\Settings\SecretSealer::maybe_run(); echo "yes" === get_option( "moksafowo_secrets_sealed" ) ? "yes" : "no";';
// 照 Plugin::boot() 的條件決定要不要跑，並數寫入資料庫的次數。
$writes = 'global $wpdb; $n = 0; add_filter( "query", static function ( $q ) use ( &$n ) { $n += (int) in_array( strtoupper( strtok( ltrim( $q ), " " ) ), array( "INSERT", "UPDATE", "DELETE", "REPLACE" ), true ); return $q; } ); if ( \Moksafowo\Plugin::secrets_need_sealing() ) { \Moksafowo\Settings\SecretSealer::maybe_run(); } echo $n;';
$ok( $all_ok === $wp( $read ), '原文：讀得到' );
$ok( 'no' === $wp( $run, '-' ) && array() === $missing( static fn( $n ) => $fake( $n ) === $raw( $n ) ), '沒有加密用的鑰匙：原值不動，下次再試', $missing( static fn( $n ) => $fake( $n ) === $raw( $n ) ) );
$tried = $raw( SecretSealer::DONE );
$ok( is_numeric( $tried ) && abs( time() - (int) $tried ) < 120, '沒做完：記下嘗試的時間', $tried );
$count = $wp( $writes, '-' );
$ok( '0' === $count && $tried === $raw( SecretSealer::DONE ), '沒做完：一天內下一個請求沒有寫資料庫', $count );
$put( SecretSealer::DONE, (string) ( time() - DAY_IN_SECONDS - 5 ) );
$count = $wp( $writes, '-' );
$ok( (int) $count > 0 && (int) $raw( SecretSealer::DONE ) > time() - 120, '超過一天：再試一次', $count );
$put( SecretSealer::DONE, null );
// 做到一半中斷：先加密一筆，再整個跑。
$wp( '\Moksafowo\Crypto\Vault::seal( "' . $names[0] . '" );' );
$half = $raw( $names[0] );
$ok( $sealed( $names[0] ) && 1 === count( array_filter( $names, $sealed ) ), '中途停下：只有一筆已加密' );
$ok( 'yes' === $wp( $run ) && array() === $missing( $sealed ) && $half === $raw( $names[0] ), '接著跑完：全部加密，已加密的不重做', $missing( $sealed ) );
$ok( $all_ok === $wp( $read ), '升級後：讀得回來' );
$before = array_map( $raw, $names );
$count  = $wp( $writes );
$ok( '0' === $count, '做完後：不再寫資料庫', $count );
$put( SecretSealer::DONE, null );
$wp( $run );
$wp( $run );
$ok( array_map( $raw, $names ) === $before, '重跑兩次：完全不變' );
$ok( wp_json_encode( array_fill( 0, count( $names ), '' ) ) === $wp( 'echo wp_json_encode( array_map( static fn( $n ) => get_option( $n ), \Moksafowo\Plugin::ENCRYPTED_OPTIONS ) );', 'other-key' ), '換過鑰匙：讀到空的，不會拿密文去用' );
$put( SecretSealer::DONE, null );
$wp( $run, 'other-key' );
$ok( array_map( $raw, $names ) === $before && $all_ok === $wp( $read ), '換過鑰匙時再跑：密文保留，鑰匙換回來就讀得到' );
delete_option( \Moksafowo\Crypto\Vault::UNREADABLE );

// 後台請求會自己跑；做完就不再載入。
$put( $names[0], $fake( $names[0] ) );
$put( SecretSealer::DONE, null );
$host = getenv( 'MOKSAFOWO_TEST_HOST' );
// 直接連線：測試站會擋掉 wp_remote_get。
$reply = WpOrg\Requests\Requests::get(
	'http://' . ( $host ? $host : 'wp' ) . '/wp-admin/admin-ajax.php?action=none',
	array( 'Host' => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ) ),
	array( 'timeout' => 30 )
);
wp_cache_flush();
$ok( $sealed( $names[0] ) && 'yes' === $raw( SecretSealer::DONE ), '更新後第一次後台請求：自動補加密', $reply->status_code );

// 3. 搬站工具把密文原樣存回去。
$cipher = $raw( $names[0] );
update_option( $names[0], $cipher );
$ok( $cipher === $raw( $names[0] ) && $fake( $names[0] ) === get_option( $names[0] ), '密文原樣存回：不會再加密一次' );

foreach ( $keep as $name => $value ) {
	$put( $name, $value );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
