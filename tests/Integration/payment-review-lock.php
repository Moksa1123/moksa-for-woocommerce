<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：「請核對這些訂單」的清單鎖一直被佔住時，內容改由背景補上。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\PaymentReview;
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
add_filter( 'pre_wp_mail', '__return_true' );

const MOKSAFOWO_TEST_HOOK = 'moksafowo_payment_review_retry';

$keep = get_option( PaymentReview::OPTION, null );
register_shutdown_function(
	static function () use ( $keep ): void {
		Lock::clear( 'moksafowo_payment_review' );
		null === $keep ? delete_option( PaymentReview::OPTION ) : update_option( PaymentReview::OPTION, $keep );
		as_unschedule_all_actions( MOKSAFOWO_TEST_HOOK );
	}
);
as_unschedule_all_actions( MOKSAFOWO_TEST_HOOK );
wp_set_current_user( (int) ( get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 0 ) );

$orders = [];
$make   = static function () use ( &$orders ): WC_Order {
	$order = wc_create_order();
	$order->set_total( '100' );
	$order->save();
	$orders[] = $order;
	return $order;
};
$list  = static function (): array {
	wp_cache_flush();
	return (array) get_option( PaymentReview::OPTION, [] );
};
/** 時間寫在未來，測試跑再久都不會被當成過期接手。 */
$hold  = static function (): void {
	Lock::acquire( 'moksafowo_payment_review', 600 );
	update_option( 'moksafowo_payment_review.lock', time() + HOUR_IN_SECONDS, false );
};
$free  = static fn() => Lock::clear( 'moksafowo_payment_review' );
$jobs  = static fn(): array => as_get_scheduled_actions(
	[
		'hook'     => MOKSAFOWO_TEST_HOOK,
		'status'   => ActionScheduler_Store::STATUS_PENDING,
		'per_page' => 50,
		'orderby'  => 'none',
	]
);
$run   = static function () use ( $jobs ): void {
	foreach ( array_keys( $jobs() ) as $id ) {
		ActionScheduler_QueueRunner::instance()->process_action( $id );
	}
};
$notes = static fn( WC_Order $order ): int => count( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );

// 1. 同一張單兩筆交易，鎖被佔住。
update_option( PaymentReview::OPTION, [ 1 => [ 'duplicate' => 'KEEP' ] ] );
$a    = $make();
$id   = $a->get_id();
$from = $notes( $a );
$hold();
$t0 = microtime( true );
PaymentReview::add( $a, 'T1' );
$took = microtime( true ) - $t0;
PaymentReview::add( $a, 'T2' );
PaymentReview::add( $a, 'T1' );
$ok( [ 1 ] === array_keys( $list() ), '鎖被佔住：不寫清單，不蓋掉別人的', $list() );
$ok( 2 === count( $jobs() ), '兩筆交易各排一筆，重送的不多排', count( $jobs() ) );
$ok( $took < 4, '等鎖不超過 4 秒', round( $took, 1 ) );
$ok( 2 === $notes( $a ) - $from, '訂單備註照寫，背景已經在等的那筆不重複寫', $notes( $a ) - $from );
$free();
PaymentReview::add( $a, 'T2' );
$run();
$rows = $list();
$ok( "T2\t0\nT1\t0" === ( $rows[ $id ]['unrecorded'] ?? '' ) && 'KEEP' === ( $rows[1]['duplicate'] ?? '' ), '背景補上：兩筆都在、不重複、別張的還在', $rows );
$ok( [] === $jobs(), '補完沒有留下排程', count( $jobs() ) );

// 2. 只留最新的那幾種：背景補的不蓋掉比較新的。
$b = $make();
$hold();
PaymentReview::add_uninvoiced( $b, false );
$free();
PaymentReview::add_uninvoiced( $b, true );
$run();
$ok( 'failed' === ( $list()[ $b->get_id() ]['uninvoiced'] ?? '' ), '背景補的不蓋掉後來的結果', $list()[ $b->get_id() ] ?? null );

// 3. 背景工作的內容：不帶發票服務回的原因，很長也排得進去。
$c = $make();
$c->update_meta_data( '_moksafowo_ecpay_invoice_number', 'AB12345678' );
$c->set_status( 'cancelled' );
$c->save();
$hold();
PaymentReview::add_unvoided( $c, 'AB12345678', str_repeat( '買受人 someone@example.com ', 600 ) );
$args = array_values( array_map( static fn( $job ): array => $job->get_args(), $jobs() ) );
$ok( [ [ $c->get_id(), 'unvoided', "AB12345678\n", 1 ] ] === $args, '很長的原因：排得進去，只帶發票號碼', $args );
$free();
$run();
$ok( "AB12345678\n" === ( $list()[ $c->get_id() ]['unvoided'] ?? '' ), '很長的原因：補得回來', $list()[ $c->get_id() ] ?? null );

$hold();
PaymentReview::retry( $c->get_id(), 'unvoided', "\n買受人 someone@example.com", 1 );
$args = array_values( array_map( static fn( $job ): array => $job->get_args(), $jobs() ) );
$ok( [ [ $c->get_id(), 'unvoided', "\n", 2 ] ] === $args, '發票號碼空白：不把原因帶進排程', $args );
as_unschedule_all_actions( MOKSAFOWO_TEST_HOOK );
$free();

// 4. 一直拿不到鎖：隔 1、5、15 分鐘各試一次，最後直接寫。
$d = $make();
$hold();
PaymentReview::add_duplicate( $d, 'T9' );
$waits = [];
for ( $i = 0; $i < 3; $i++ ) {
	foreach ( $jobs() as $job ) {
		$waits[] = (int) round( ( $job->get_schedule()->get_date()->getTimestamp() - time() ) / 60 );
	}
	$ok( ! isset( $list()[ $d->get_id() ] ), '第 ' . ( $i + 1 ) . ' 次背景之前：還沒寫' );
	$run();
}
$ok( [ 1, 5, 15 ] === $waits, '間隔 1、5、15 分鐘', $waits );
$ok( 'T9' === ( $list()[ $d->get_id() ]['duplicate'] ?? '' ) && [] === $jobs(), '最後一次直接寫，不再排', $list()[ $d->get_id() ] ?? null );

// 5. 不能排程：直接寫。
$e = $make();
add_filter( 'pre_as_schedule_single_action', '__return_zero' );
PaymentReview::add_duplicate( $e, 'T8' );
remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
$ok( 'T8' === ( $list()[ $e->get_id() ]['duplicate'] ?? '' ), '不能排程：直接寫', $list()[ $e->get_id() ] ?? null );

// 6. 開後台：不等鎖，下次再清。
$gone = $make();
$free();
PaymentReview::add_uninvoiced( $gone, true );
$html = static function (): string {
	wp_cache_flush();
	ob_start();
	PaymentReview::render();
	return (string) ob_get_clean();
};
$hold();
$t0   = microtime( true );
$out  = $html();
$took = microtime( true ) - $t0;
$ok( $took < 1, '鎖被佔住時開後台不用等', round( $took, 2 ) );
$ok( isset( $list()[ $gone->get_id() ] ) && ! str_contains( $out, '#' . $gone->get_id() . '<' ), '不用處理的：畫面不列，清單下次再清' );

// 7. 按「我已核對」：沒存到要說，再按一次就好。
preg_match( '~href="([^"]*moksafowo_payment_reviewed[^"]*order_id=' . $d->get_id() . '(?!\d)[^"]*)"~', $out, $m );
parse_str( (string) wp_parse_url( html_entity_decode( $m[1] ?? '' ), PHP_URL_QUERY ), $query );
$code  = 0;
$press = static function () use ( $query, &$code ): string {
	$stop = static function ( $message = '', $title = '', $args = [] ) use ( &$code ): void {
		$code = is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : 0;
		throw new RuntimeException( is_string( $message ) ? $message : '' );
	};
	$die  = static fn() => $stop;
	add_filter( 'wp_die_handler', $die );
	add_filter( 'wp_redirect', $stop, 1 );
	$_GET     = $query;
	$_REQUEST = $query;
	try {
		PaymentReview::handle();
	} catch ( RuntimeException $x ) {
		$said = $x->getMessage();
	}
	remove_filter( 'wp_die_handler', $die );
	remove_filter( 'wp_redirect', $stop, 1 );
	$_GET     = [];
	$_REQUEST = [];
	return $said ?? '';
};
$said = $press();
WP_CLI::log( '看  沒存到時的文字：' . $said );
$ok( ! str_starts_with( $said, 'http' ) && '' !== $said && isset( $list()[ $d->get_id() ] ), '鎖被佔住：說沒存到，清單還在', $said );
$ok( 409 === $code, '沒存到的頁面回 409，不會被主機換成自己的錯誤頁', $code );
$free();
$said = $press();
$ok( str_starts_with( $said, 'http' ) && ! isset( $list()[ $d->get_id() ] ), '再按一次：移除', $said );
$html();
$ok( ! isset( $list()[ $gone->get_id() ] ), '沒人佔住時開後台：清掉不用處理的' );

// 8. 這個請求先前讀到「清單不存在」，之後別的請求加了一筆。
delete_option( PaymentReview::OPTION );
get_option( PaymentReview::OPTION );
global $wpdb;
$wpdb->insert( $wpdb->options, [ 'option_name' => PaymentReview::OPTION, 'option_value' => serialize( [ 2 => [ 'duplicate' => 'OTHER' ] ] ), 'autoload' => 'on' ] );
PaymentReview::add_duplicate( $e, 'T7' );
$ok( isset( $list()[2], $list()[ $e->get_id() ] ), '先前讀到不存在：不蓋掉別人剛建立的', $list() );

foreach ( $orders as $order ) {
	$order->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
