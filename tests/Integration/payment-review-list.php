<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：後台「請核對這些訂單」的清單。
 *
 * 沒能入帳的付款要留到真的入帳，或店家按「我已核對」；同一張單可以有多筆，每筆列出交易編號。
 * 代號：A 是訂單先前收過的，B、C 是之後收到但沒能入帳的。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\PaidOrder;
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

$set  = array(
	'moksafowo_payuni_payment_testmode_enabled' => 'no',
	'moksafowo_newebpay_sandbox_enabled'        => 'no',
);
$keep = array( PaymentReview::OPTION => get_option( PaymentReview::OPTION, null ) );
foreach ( $set as $name => $value ) {
	$keep[ $name ] = get_option( $name, null );
	update_option( $name, $value );
}
// 中途當掉也要還原，否則會影響後面的測試。
register_shutdown_function(
	static function () use ( $keep ): void {
		foreach ( $keep as $name => $value ) {
			null === $value ? delete_option( $name ) : update_option( $name, $value );
		}
	}
);
delete_option( PaymentReview::OPTION );
wp_set_current_user( (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 ) );

$product = new WC_Product_Simple();
$product->set_name( '清單測試' );
$product->set_regular_price( '100' );
$product->set_status( 'private' );
$product->save();

$ids   = array();
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};
/** 有商品的訂單，店家改成處理中才會有付款日期。 */
$make = static function () use ( &$ids, $product ): int {
	$order = wc_create_order();
	$order->add_product( $product );
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( 'moksafowo_payuni_credit' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_total( '100' );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
/** 先收過 A，再退 $refund 元。 */
$paid = static function ( int $refund ) use ( $make, $fresh ): int {
	$id = $make();
	PaidOrder::complete( $fresh( $id ), "AA{$id}" );
	if ( $refund > 0 ) {
		wc_create_refund( array( 'order_id' => $id, 'amount' => $refund ) );
	}
	return $id;
};
/** 收到一筆，但訂單一直被佔用，重試到最後還是記不上。 */
$late = static function ( int $id, string $txn ) use ( $fresh ): void {
	Lock::acquire( "moksafowo_paid_{$id}", 120 );
	PaidOrder::retry( $id, $txn, $fresh( $id )->get_payment_method(), 6 );
	Lock::release( "moksafowo_paid_{$id}" );
};
$html = static function (): string {
	wp_cache_flush();
	ob_start();
	PaymentReview::render();
	return (string) ob_get_clean();
};
/** 後台這張單那一行；沒有就是空字串。 */
$row = static function ( int $id ) use ( $html ): string {
	$out = $html();
	return preg_match( '~<li><a [^>]*>#' . $id . '</a>.*?</li>~s', $out, $m ) ? wp_strip_all_tags( $m[0] ) : '';
};
/** 後台這張單列了哪幾筆，依代號。 */
$shown = static function ( int $id ) use ( $row ): array {
	$text = $row( $id );
	return array_values( array_filter( array( 'AA', 'BB', 'CC' ), static fn( string $t ): bool => str_contains( $text, $t . $id ) ) );
};
$notes = static fn( int $id, string $txn ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => str_contains( $n->content, $txn ) ) );
/** 後台現在這張單「我已核對」的連結帶的參數。 */
$link = static function ( int $id ) use ( $html ): array {
	preg_match( '~href="([^"]*moksafowo_payment_reviewed[^"]*order_id=' . $id . '(?!\d)[^"]*)"~', $html(), $m );
	parse_str( (string) wp_parse_url( html_entity_decode( $m[1] ?? '' ), PHP_URL_QUERY ), $query );
	return $query;
};
/** 按「我已核對」；$query 是先前打開的畫面上的連結，沒給就用現在的。 */
$check = static function ( int $id, ?array $query = null ) use ( $link ): void {
	$query ??= $link( $id );
	if ( ! $query ) {
		return; // 後台沒列這張，沒有連結可按。
	}
	$stop = static function (): void {
		throw new RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $stop );
	$_GET     = $query;
	$_REQUEST = $query;
	try {
		PaymentReview::handle();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	remove_filter( 'wp_redirect', $stop );
	$_GET     = array();
	$_REQUEST = array();
};

// 1. 收過 A，之後來 B，或 B 和 C。
foreach ( array( '退完' => 100, '只退 30 元' => 30, '沒退' => 0 ) as $refunded => $amount ) {
	foreach ( array( 'pending', 'on-hold', 'failed', 'cancelled' ) as $status ) {
		foreach ( array( array( 'BB' ), array( 'BB', 'CC' ) ) as $come ) {
			$id = $paid( $amount );
			$fresh( $id )->update_status( $status );
			foreach ( $come as $txn ) {
				$late( $id, $txn . $id );
			}
			$name = "A {$refunded}、{$status}、來 " . implode( ' 和 ', $come );
			$ok( $come === $shown( $id ), "{$name}：後台列出來", $row( $id ) );
			$ok( $come === $shown( $id ), "{$name}：再開一次後台還在", $row( $id ) );
			$fresh( $id )->update_status( 'processing' );
			$got = $shown( $id );
			$ok( ! array_diff( $come, $got ), "{$name}，改成處理中：還在", $row( $id ) );
		}
	}
}

// 2. 沒有收過 A。
$id = $make();
$late( $id, "BB{$id}" );
$ok( array( 'BB' ) === $shown( $id ), '沒有 A，B 沒能入帳：列出來', $row( $id ) );
$first = $row( $id );
PaidOrder::complete( $fresh( $id ), "BB{$id}" );
$ok( "BB{$id}" === $fresh( $id )->get_transaction_id() && '' === $row( $id ) && ! isset( get_option( PaymentReview::OPTION, array() )[ $id ] ), '沒有 A，B 後來入帳：自動移除', $row( $id ) );

foreach ( array( 'processing', 'completed' ) as $status ) {
	$id = $make();
	$late( $id, "BB{$id}" );
	$fresh( $id )->update_status( $status );
	$ok( $fresh( $id )->get_date_paid() && '' === $row( $id ), "沒有 A，店家改成 {$status}：自動移除", $row( $id ) );
}

$id = $make();
$late( $id, "BB{$id}" );
$late( $id, "CC{$id}" );
PaidOrder::complete( $fresh( $id ), "BB{$id}" );
$ok( ! str_contains( (string) ( get_option( PaymentReview::OPTION, array() )[ $id ]['unrecorded'] ?? '' ), "AA{$id}" ) && in_array( 'CC', $shown( $id ), true ) && ! in_array( 'BB', $shown( $id ), true ), 'B、C 都沒能入帳，後來 B 入帳：只移除 B', $row( $id ) );

// 3. B 沒能入帳，之後 C 正常付清：B 的錢還在。
$id = $make();
$late( $id, "BB{$id}" );
PaidOrder::complete( $fresh( $id ), "CC{$id}" );
$text = $row( $id );
$ok( array( 'BB' ) === $shown( $id ) && 1 === substr_count( $text, "BB{$id}" ), 'B 沒能入帳，換 C 付清：B 留著，而且只說一次', $text );
$both = $text;

// 4. 訂單上先寫了 B 的編號，但 B 沒入帳（藍新取號）；付款日期是 A 留下的。
$id    = $paid( 100 );
$order = $fresh( $id );
$order->set_payment_method( 'moksafowo_newebpay_atm' );
$order->set_transaction_id( "BB{$id}" );
$order->set_status( 'pending' );
$order->save();
$late( $id, "BB{$id}" );
$ok( array( 'BB' ) === $shown( $id ), 'A 退完，訂單先寫了 B 的編號但沒入帳：列出來', $row( $id ) );

// 5. 重送。
$id = $paid( 100 );
$fresh( $id )->update_status( 'pending' );
foreach ( array( 'BB', 'BB', 'CC', 'BB', 'CC' ) as $txn ) {
	$late( $id, $txn . $id );
}
$ok( 1 === $notes( $id, "BB{$id}" ) && 1 === $notes( $id, "CC{$id}" ), 'B、B、C、B、C 交錯重送：備註各一則', array( $notes( $id, "BB{$id}" ), $notes( $id, "CC{$id}" ) ) );
$text = $row( $id );
$ok( 1 === substr_count( $text, "BB{$id}" ) && 1 === substr_count( $text, "CC{$id}" ), '交錯重送：清單各一筆', $text );

// 6. 按「我已核對」。
$check( $id );
$ok( ! isset( get_option( PaymentReview::OPTION, array() )[ $id ] ) && '' === $row( $id ), '按「我已核對」：全部移除', $row( $id ) );
$late( $id, "BB{$id}" );
$late( $id, "CC{$id}" );
$ok( '' === $row( $id ) && 1 === $notes( $id, "BB{$id}" ) && 1 === $notes( $id, "CC{$id}" ), '核對後 B、C 重送：不再列、不再寫備註', $row( $id ) );
$late( $id, "DD{$id}" );
$ok( str_contains( $row( $id ), "DD{$id}" ) && ! str_contains( $row( $id ), "BB{$id}" ), '核對後來了新的一筆：只列新的', $row( $id ) );

// 開著畫面的時候又來一筆：按下去不能連沒看到的一起移除。同一張單還有發票類原因時也一樣。
foreach ( array( '只有付款', '還有發票' ) as $kind ) {
	$id = $paid( 100 );
	$fresh( $id )->update_status( 'pending' );
	'還有發票' === $kind && PaymentReview::add_legacy_buyer( $fresh( $id ) );
	$late( $id, "BB{$id}" );
	$opened = $link( $id );
	$late( $id, "CC{$id}" );
	$check( $id, $opened );
	$ok( array( 'BB', 'CC' ) === $shown( $id ), "{$kind}：開著舊畫面又來 C，按「我已核對」：C 還在", $row( $id ) );
	$check( $id );
	$ok( '' === $row( $id ) && ! isset( get_option( PaymentReview::OPTION, array() )[ $id ] ), "{$kind}：重新整理再按：清掉", $row( $id ) );
	$late( $id, "DD{$id}" );
	$opened = $link( $id );
	$late( $id, "DD{$id}" );
	$check( $id, $opened );
	$ok( '' === $row( $id ), "{$kind}：開著畫面時只有同一筆重送，按一次就清掉", $row( $id ) );
}
// 畫面上看到的那份，已經去掉剛入帳的、也沒列出和重複付款同一筆的，照樣按一次就清掉。
$id = $make();
$late( $id, "BB{$id}" );
$late( $id, "CC{$id}" );
PaidOrder::complete( $fresh( $id ), "BB{$id}" );
PaymentReview::add_duplicate( $fresh( $id ), "CC{$id}" );
$check( $id );
$ok( '' === $row( $id ), '同時有剛入帳的和重複付款：按一次就清掉', $row( $id ) );
// 較早版本的畫面，連結沒帶看到的是哪一份。
$id = $make();
$late( $id, "BB{$id}" );
$check( $id, array_diff_key( $link( $id ), array( 'seen' => 1 ) ) );
$ok( array( 'BB' ) === $shown( $id ), '連結沒帶看到的是哪一份：先不移除', $row( $id ) );
$check( $id );
$ok( '' === $row( $id ), '連結沒帶看到的是哪一份：重新整理再按就清掉', $row( $id ) );

// 7. 沒有交易編號。
$id = $make();
$late( $id, '' );
$late( $id, '' );
$ok( '' !== $row( $id ), '沒有交易編號：列出來', $row( $id ) );
$fresh( $id )->update_status( 'processing' );
$ok( '' === $row( $id ), '沒有交易編號，店家改成處理中：自動移除', $row( $id ) );
$id = $make();
$late( $id, '' );
$check( $id );
$ok( '' === $row( $id ), '沒有交易編號，按「我已核對」：移除', $row( $id ) );

// 8. 較早版本存的格式：只有交易編號，不知道列入時有沒有付款日期。
$old = static function ( int $id, array $reasons ): void {
	update_option( PaymentReview::OPTION, (array) get_option( PaymentReview::OPTION, array() ) + array( $id => $reasons ) );
};
$id = $paid( 100 );
$fresh( $id )->update_status( 'pending' );
$old( $id, array( 'unrecorded' => "BB{$id}" ) );
$ok( array( 'BB' ) === $shown( $id ), '舊格式：列出來', $row( $id ) );
$late( $id, "BB{$id}" );
$ok( array( 'BB' ) === $shown( $id ) && 1 === substr_count( $row( $id ), "BB{$id}" ) && 0 === $notes( $id, "BB{$id}" ), '舊格式，同一筆重送：不重複列、不再寫備註', array( $row( $id ), $notes( $id, "BB{$id}" ) ) );
$late( $id, "CC{$id}" );
$ok( array( 'BB', 'CC' ) === $shown( $id ), '舊格式，又來 C：兩筆都在', $row( $id ) );
$id = $make();
$old( $id, array( 'unrecorded' => "BB{$id}" ) );
PaidOrder::complete( $fresh( $id ), "BB{$id}" );
$ok( '' === $row( $id ), '舊格式，B 後來入帳：自動移除', $row( $id ) );

// 9. 重複付款也可以有多筆。
$id = $paid( 0 );
PaymentReview::add_duplicate( $fresh( $id ), "BB{$id}" );
PaymentReview::add_duplicate( $fresh( $id ), "CC{$id}" );
PaymentReview::add_duplicate( $fresh( $id ), "BB{$id}" );
$text = $row( $id );
$ok( array( 'BB', 'CC' ) === $shown( $id ) && 1 === substr_count( $text, "BB{$id}" ), '重複付款 B、C：兩筆都列出來', $text );
$check( $id );
$ok( '' === $row( $id ), '重複付款，按「我已核對」：移除', $row( $id ) );

// 10. 每次開後台都會跑：同樣 10 張單，查詢數不能因為筆數變多。
delete_option( PaymentReview::OPTION );
$many = array();
for ( $i = 0; $i < 12; $i++ ) {
	$id     = $make();
	$many[] = $id;
	$late( $id, "BB{$id}" );
}
$cost = static function (): array {
	global $wpdb;
	wp_cache_flush();
	get_option( PaymentReview::OPTION );
	wp_get_current_user();
	current_user_can( 'edit_shop_orders' );
	$from = $wpdb->num_queries;
	ob_start();
	PaymentReview::render();
	$out = (string) ob_get_clean();
	return array( $wpdb->num_queries - $from, substr_count( $out, '<li>' ) );
};
$cost();
$one = $cost();
foreach ( $many as $id ) {
	$late( $id, "CC{$id}" );
}
$two = $cost();
WP_CLI::log( '看  開後台的查詢數、列出幾張單：每張 1 筆 ' . wp_json_encode( $one ) . '，每張 2 筆 ' . wp_json_encode( $two ) );
$ok( 10 === $one[1] && 10 === $two[1] && $two[0] <= $one[0], '最多列 10 張單，多一筆不會多查', array( $one, $two ) );

WP_CLI::log( '看  沒能入帳的文字：' . $first );
WP_CLI::log( '看  換 C 付清後的文字：' . $both );
foreach ( $ids as $id ) {
	$order = wc_get_order( $id );
	if ( $order && 'yes' === $order->get_meta( '_moksafowo_test' ) ) {
		$order->delete( true );
	}
}
$product->delete( true );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
