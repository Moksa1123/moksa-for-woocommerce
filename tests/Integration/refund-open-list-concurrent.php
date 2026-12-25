<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：幾個請求同時改同一份清單，不能漏掉訂單。
 *
 * 另開幾個 wp 行程在同一時刻寫入；最後一輪先放一把沒人會放開的鎖，模擬上一個請求中途死掉。
 * 退款待處理清單漏了算失敗；另外兩份清單只量數字，寫在輸出裡。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\NoticeDigest;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Refund\Guard;
use Moksafowo\Refund\PendingPage;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

const MOKSAFOWO_TEST_PROCS = 6;
const MOKSAFOWO_TEST_EACH  = 5;

$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
};

// 子行程：等到同一時刻，再各寫自己那幾個編號。
$child = tempnam( sys_get_temp_dir(), 'moksafowo' ) . '.php';
file_put_contents(
	$child,
	<<<'PHP'
<?php
[ $kind, $list, $start ] = $args;
$run = static function ( string $class, string $method, array $with ): void {
	( new ReflectionMethod( $class, $method ) )->invokeArgs( null, $with );
};
while ( microtime( true ) < (float) $start ) {
	usleep( 500 );
}
foreach ( array_map( 'intval', explode( ',', $list ) ) as $id ) {
	if ( 'refund' === $kind ) {
		\Moksafowo\Refund\PendingPage::mark( $id, true );
	} elseif ( 'review' === $kind ) {
		$run( \Moksafowo\Modules\Shared\Gateways\PaymentReview::class, 'mark', [ $id, 'duplicate', 'T' . $id, true ] );
	} else {
		$run(
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::class,
			'change',
			[
				static function ( array $rows ) use ( $id ): array {
					$rows[ 'test' . $id ] = [ 'x' => 'y' ];
					return $rows;
				},
			]
		);
	}
}
PHP
);

$option_of = static fn( string $class, string $name ): string => (string) ( new ReflectionClassConstant( $class, $name ) )->getValue();
$lists     = [
	'refund' => [ '退款待處理', $option_of( PendingPage::class, 'OPEN_OPTION' ), Guard::lock_name( 0, 'openlist' ) ],
	'review' => [ '請核對這些訂單', PaymentReview::OPTION, $option_of( PaymentReview::class, 'LOCK' ) ],
	'digest' => [ '通知彙整', $option_of( NoticeDigest::class, 'OPTION' ), $option_of( NoticeDigest::class, 'LOCK' ) ],
];

$fresh = static function ( string $option ) {
	wp_cache_delete( $option, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return (array) get_option( $option, [] );
};

require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

$orders = [];
for ( $i = 0; $i < MOKSAFOWO_TEST_PROCS * MOKSAFOWO_TEST_EACH; $i++ ) {
	$order = wc_create_order();
	$order->update_meta_data( Keys::REFUND_OPEN, 'yes' );
	$order->save();
	$orders[] = $order->get_id();
}
$waiting = static fn(): array => as_get_scheduled_actions(
	[
		'hook'     => PendingPage::RETRY_HOOK,
		'status'   => ActionScheduler_Store::STATUS_PENDING,
		'per_page' => 200,
	],
	'ids'
);

foreach ( $lists as $kind => [ $name, $option, $lock ] ) {
	foreach ( [ '清單還不存在', '清單已經有', '鎖一直被佔住' ] as $round => $label ) {
		$before = $fresh( $option );
		delete_option( $option );
		WP_Upgrader::release_lock( $lock );
		if ( $round > 0 ) {
			add_option( $option, [], '', false );
		}
		if ( 2 === $round ) {
			WP_Upgrader::create_lock( $lock, 600 );
		}
		$start = microtime( true ) + 6;
		$procs = [];
		for ( $p = 0; $p < MOKSAFOWO_TEST_PROCS; $p++ ) {
			$procs[] = proc_open(
				[ 'wp', 'eval-file', $child, $kind, implode( ',', array_slice( $orders, $p * MOKSAFOWO_TEST_EACH, MOKSAFOWO_TEST_EACH ) ), (string) $start ],
				[ [ 'file', '/dev/null', 'r' ], [ 'file', $child . '.log', 'a' ], [ 'file', $child . '.log', 'a' ] ],
				$pipes
			);
		}
		$codes = array_map( 'proc_close', $procs );
		WP_Upgrader::release_lock( $lock );

		// 拿不到鎖的會改由背景補上，這裡直接跑完。
		if ( 'refund' === $kind ) {
			foreach ( $waiting() as $action ) {
				ActionScheduler_QueueRunner::instance()->process_action( $action );
			}
		}

		$want = MOKSAFOWO_TEST_PROCS * MOKSAFOWO_TEST_EACH;
		$got  = count( $fresh( $option ) );
		WP_CLI::log( "量測 {$name}（{$label}）：應有 {$want}，實際 {$got}" );
		$ok( [] === array_filter( $codes ), "{$name}（{$label}）：每個行程都正常結束", [ $codes, substr( (string) file_get_contents( $child . '.log' ), -600 ) ] );
		if ( 'refund' === $kind ) {
			$ok( $want === $got, "{$name}（{$label}）：一張都沒漏", [ $want, $got ] );
		}
		$before ? update_option( $option, $before, false ) : delete_option( $option );
	}
}

// 鎖被佔住時：同一張單只排一次，背景照訂單現在的標記，次數用完就直接寫。
$option = $lists['refund'][1];
$lock   = $lists['refund'][2];
$before = $fresh( $option );
[ $a, $b ] = $orders;
update_option( $option, [ $a ], false );
WP_Upgrader::create_lock( $lock, 600 );
PendingPage::mark( $b, true );
PendingPage::mark( $b, true );
$ok( 1 === count( $waiting() ), '同一張單只排一次背景重試', count( $waiting() ) );
$ok( [ $a ] === $fresh( $option ), '拿不到鎖時不動清單', $fresh( $option ) );
$order = wc_get_order( $b );
$order->delete_meta_data( Keys::REFUND_OPEN );
$order->save();
$first = $waiting()[0];
ActionScheduler_QueueRunner::instance()->process_action( $first );
$ok( 1 === count( $waiting() ) && [ $first ] !== $waiting(), '鎖還被佔住就再排下一次', $waiting() );
WP_Upgrader::release_lock( $lock );
ActionScheduler_QueueRunner::instance()->process_action( $waiting()[0] );
$ok( [] === $waiting() && [ $a ] === $fresh( $option ), '等待時已經處理好的訂單，不會被加回清單', $fresh( $option ) );

$order = wc_get_order( $a );
$order->delete_meta_data( Keys::REFUND_OPEN );
$order->save();
WP_Upgrader::create_lock( $lock, 600 );
PendingPage::retry( $a, 3 );
$ok( [] === $waiting() && [] === $fresh( $option ), '次數用完就直接寫，不再排', [ $waiting(), $fresh( $option ) ] );
$ok( null !== get_option( $lock . '.lock', null ), '沒有放掉別人的鎖' );
WP_Upgrader::release_lock( $lock );
$before ? update_option( $option, $before, false ) : delete_option( $option );
foreach ( $orders as $id ) {
	wc_get_order( $id )->delete( true );
}
wp_delete_file( $child );
wp_delete_file( $child . '.log' );
wp_delete_file( substr( $child, 0, -4 ) );

$fail ? WP_CLI::error( $fail . ' 項失敗' ) : WP_CLI::success( '全部通過' );
