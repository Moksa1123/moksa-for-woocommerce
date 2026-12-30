<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：通知彙整的清單鎖一直被佔住時，登記和寄完的清除都改由背景補上。
 *
 * 信只攔下來看，不寄出。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\NoticeDigest;
use Moksafowo\Modules\Shared\Lock;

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

const MOKSAFOWO_TEST_RETRY = 'moksafowo_notice_digest_retry';
const MOKSAFOWO_TEST_CLEAR = 'moksafowo_notice_digest_clear';

$keep  = get_option( NoticeDigest::OPTION, null );
$reset = static function (): void {
	Lock::clear( 'moksafowo_notice_digest' );
	delete_option( NoticeDigest::OPTION );
	array_map( 'as_unschedule_all_actions', [ NoticeDigest::HOOK, MOKSAFOWO_TEST_RETRY, MOKSAFOWO_TEST_CLEAR ] );
	delete_transient( 'moksafowo_notice_mailed_' . md5( '綠界' ) );
	delete_transient( 'moksafowo_notice_bad_' . md5( '綠界' ) );
};
register_shutdown_function(
	static function () use ( $keep, $reset ): void {
		$reset();
		null === $keep || update_option( NoticeDigest::OPTION, $keep, false );
	}
);
$reset();

$orders = [];
$make   = static function () use ( &$orders ): WC_Order {
	$order = wc_create_order();
	$order->save();
	$orders[] = $order;
	return $order;
};
$list = static function ( string $kind = 'late' ): array {
	wp_cache_flush();
	return array_map( 'strval', array_keys( ( (array) get_option( NoticeDigest::OPTION, [] ) )[ $kind ] ?? [] ) );
};
/** 時間寫在未來，測試跑再久都不會被當成過期接手。 */
$hold = static function (): void {
	Lock::acquire( 'moksafowo_notice_digest', 600 );
	update_option( 'moksafowo_notice_digest.lock', time() + HOUR_IN_SECONDS, false );
};
$free = static fn() => Lock::clear( 'moksafowo_notice_digest' );
$jobs = static fn( string $hook ): array => as_get_scheduled_actions(
	[
		'hook'     => $hook,
		'status'   => ActionScheduler_Store::STATUS_PENDING,
		'per_page' => 100,
	]
);
$run  = static function ( string $hook ) use ( $jobs ): void {
	foreach ( array_keys( $jobs( $hook ) ) as $id ) {
		ActionScheduler_QueueRunner::instance()->process_action( $id );
	}
};
$wait = static fn( string $hook ): array => array_values( array_map( static fn( $job ): int => (int) round( ( $job->get_schedule()->get_date()->getTimestamp() - time() ) / 60 ), $jobs( $hook ) ) );
/** 同一張單一天只登記一次，測試裡要再登記就先清掉。 */
$late = static function ( WC_Order $order ): void {
	delete_transient( 'moksafowo_notice_late_' . $order->get_id() );
	NoticeDigest::late_failure( $order, 'TestPay' );
};
$mails = [];
$while = null;
add_filter(
	'pre_wp_mail',
	static function ( $pre, $mail ) use ( &$mails, &$while ) {
		$mails[] = $mail['message'];
		if ( $while ) {
			$while();
		}
		return true;
	},
	99,
	2
);

// 1. 登記。
$a = $make();
$b = $make();
update_option( NoticeDigest::OPTION, [ 'late' => [ 1 => 'KEEP' ] ], false );
$hold();
$t0 = microtime( true );
$late( $a );
$took = microtime( true ) - $t0;
for ( $i = 0; $i < 4; $i++ ) {
	NoticeDigest::rejected( '綠界' );
}
$ok( [ '1' ] === $list(), '鎖被佔住：不寫清單，不蓋掉別人的', $list() );
$ok( $took < 4, '等鎖不超過 4 秒', round( $took, 1 ) );
$ok( [ 1, 1 ] === $wait( MOKSAFOWO_TEST_RETRY ), '一筆訂單、一家驗證沒過：各排一筆', $wait( MOKSAFOWO_TEST_RETRY ) );
$free();
$run( MOKSAFOWO_TEST_RETRY );
$ok( [ '1', (string) $a->get_id() ] === $list() && [ '綠界' ] === $list( 'rejected' ), '背景補上，別人的還在', [ $list(), $list( 'rejected' ) ] );
$ok( 1 === count( $jobs( NoticeDigest::HOOK ) ) && [] === $jobs( MOKSAFOWO_TEST_RETRY ), '補上後有排寄信，沒有留下重試' );

// 2. 寄信：拿不到鎖就由背景清，期間又進來的都留著。
$hold();
do_action( NoticeDigest::HOOK, 1 );
$html = (string) ( $mails[0] ?? '' );
$ok( 1 === count( $mails ) && str_contains( $html, '#' . $a->get_id() . '<' ) && str_contains( $html, '綠界' ) && str_contains( $html, 'TestPay' ), '信裡有訂單、名稱' );
$ok( ! preg_match( '~(TestPay|綠界)\s*[0-9a-f]{13}~u', $html ), '信裡看不到代碼', $html );
$ok( in_array( (string) $a->get_id(), $list(), true ) && 1 === count( $jobs( MOKSAFOWO_TEST_CLEAR ) ), '寄完拿不到鎖：清單先不動，排一筆清除', $list() );
$free();
$late( $a );
$late( $b );
$run( MOKSAFOWO_TEST_CLEAR );
$ok( [ (string) $a->get_id(), (string) $b->get_id() ] === $list() && [] === $list( 'rejected' ), '背景清除：寄過的拿掉；又登記一次的、新來的都留著', $list() );

// 3. 寄信當中同一張單又登記一次。
$reset();
$mails = [];
$late( $a );
$while = static function () use ( $late, $a ): void {
	$late( $a );
};
do_action( NoticeDigest::HOOK, 1 );
$while = null;
$ok( 1 === count( $mails ) && [ (string) $a->get_id() ] === $list(), '寄信當中又登記：留到下一封', $list() );
do_action( NoticeDigest::HOOK, 1 );
$ok( 2 === count( $mails ) && [] === $list(), '下一封寄完：清空', $list() );

// 4. 舊資料只有名稱。
$reset();
$mails = [];
update_option( NoticeDigest::OPTION, [ 'late' => [ $a->get_id() => 'OldPay' ], 'rejected' => [ '綠界' => '綠界' ] ], false );
do_action( NoticeDigest::HOOK, 1 );
$ok( 1 === count( $mails ) && str_contains( $mails[0], 'OldPay' ) && [] === $list() && [] === $list( 'rejected' ), '舊資料：照樣寄、照樣清', $list() );

// 5. 一直拿不到鎖。
$reset();
$mails = [];
$late( $a );
$hold();
do_action( NoticeDigest::HOOK, 1 );
$waits = [];
for ( $i = 0; $i < 3; $i++ ) {
	$waits = array_merge( $waits, $wait( MOKSAFOWO_TEST_CLEAR ) );
	$ok( [ (string) $a->get_id() ] === $list(), '清除第 ' . ( $i + 1 ) . ' 次背景之前：還在' );
	$run( MOKSAFOWO_TEST_CLEAR );
}
$ok( [ 1, 5, 15 ] === $waits && [] === $list() && [] === $jobs( MOKSAFOWO_TEST_CLEAR ), '清除隔 1、5、15 分鐘，最後直接清', [ $waits, $list() ] );
$late( $b );
$waits = [];
for ( $i = 0; $i < 3; $i++ ) {
	$waits = array_merge( $waits, $wait( MOKSAFOWO_TEST_RETRY ) );
	$run( MOKSAFOWO_TEST_RETRY );
}
$ok( [ 1, 5, 15 ] === $waits && [ (string) $b->get_id() ] === $list() && [] === $jobs( MOKSAFOWO_TEST_RETRY ), '登記隔 1、5、15 分鐘，最後直接寫', [ $waits, $list() ] );

// 6. 清單滿的時候，清除的排程也排得進去。
$reset();
$rows = [];
for ( $i = 0; $i < 50; $i++ ) {
	$rows['late'][ 900000000 + $i ]           = '一個很長的金流名稱（含分期）' . "\t" . uniqid();
	$rows['rejected'][ '很長的金流名稱' . $i ] = '很長的金流名稱' . $i . "\t" . uniqid();
}
update_option( NoticeDigest::OPTION, $rows, false );
$hold();
do_action( NoticeDigest::HOOK, 1 );
$ok( 1 === count( $jobs( MOKSAFOWO_TEST_CLEAR ) ), '清單滿：清除排得進去' );
$free();
$run( MOKSAFOWO_TEST_CLEAR );
$ok( [] === $list() && [] === $list( 'rejected' ), '清單滿：清得乾淨', count( $list() ) );
for ( $i = 0; $i < 50; $i++ ) {
	delete_transient( 'moksafowo_notice_mailed_' . md5( '很長的金流名稱' . $i ) );
}

// 7. 這個請求先前讀到「清單不存在」，之後別的請求加了一筆。
$reset();
get_option( NoticeDigest::OPTION );
global $wpdb;
$wpdb->insert( $wpdb->options, [ 'option_name' => NoticeDigest::OPTION, 'option_value' => serialize( [ 'late' => [ 2 => 'OTHER' ] ] ), 'autoload' => 'off' ] );
$late( $a );
$ok( [ '2', (string) $a->get_id() ] === $list(), '先前讀到不存在：不蓋掉別人剛建立的', $list() );

foreach ( $orders as $order ) {
	delete_transient( 'moksafowo_notice_late_' . $order->get_id() );
	$order->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
