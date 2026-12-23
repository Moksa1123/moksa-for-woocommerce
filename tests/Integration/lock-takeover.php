<?php
/**
 * 整合測試（wp eval-file）：多個行程同時搶一把過期的鎖，只能有一個拿到。
 *
 * 用法：wp eval-file lock-takeover.php [輪數，預設 20] [行程數，預設 6]
 * 自己用 proc_open 開行程（wp eval-file 這個檔 worker …），各行程先載入好，再同時開搶。
 * 只動名稱是 moksafowo_test_lock_* 的鎖，結束時刪除。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Lock;

$name = 'moksafowo_test_lock_race';

if ( 'worker' === ( $args[0] ?? '' ) ) {
	[ , $dir, $me, $rounds ] = $args;
	for ( $r = 1; $r <= (int) $rounds; $r++ ) {
		touch( "$dir/ready-$r-$me" );
		while ( ! file_exists( "$dir/go-$r" ) ) {
			usleep( 200 );
			clearstatcache();
		}
		$at = (float) file_get_contents( "$dir/go-$r" );
		while ( microtime( true ) < $at ) {
			continue;
		}
		$got = Lock::acquire( $name, 60 );
		file_put_contents( "$dir/.out-$r-$me", $got ? '1' : '0' );
		rename( "$dir/.out-$r-$me", "$dir/out-$r-$me" );
	}
	return;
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
$row  = static function ( string $lock ): int {
	wp_cache_flush();
	return (int) get_option( $lock . '.lock', 0 );
};
$set  = static function ( string $lock, int $time ): void {
	wp_cache_flush();
	update_option( $lock . '.lock', $time, false );
};

// 1. 單一行程的規則。
$one = 'moksafowo_test_lock_one';
Lock::clear( $one );
$ok( Lock::acquire( $one, 60 ) && ! Lock::acquire( $one, 60 ), '拿到後，第二次拿不到' );
Lock::release( $one );
$ok( 0 === $row( $one ), '放掉後鎖就不見' );
$set( $one, time() - 30 );
$ok( ! Lock::acquire( $one, 60 ), '別人的鎖還沒過期：拿不到' );
Lock::release( $one );
$ok( $row( $one ) > 0, '不是自己拿的鎖：放不掉' );
$set( $one, time() - 61 );
$ok( Lock::acquire( $one, 60 ) && $row( $one ) >= time() - 2, '過期的鎖：接手並更新時間' );
$ok( 0 === $row( $one . '_takeover' ), '接手用的第二把鎖有放掉' );
Lock::release( $one );
$ok( Lock::acquire( $one, 1 ), '拿一把 1 秒的鎖' );
sleep( 2 );
$set( $one, time() );
Lock::release( $one );
$ok( $row( $one ) > 0, '自己的鎖到期、別人已接手：不會放掉別人的' );
$set( $one, time() - 61 );
$set( $one . '_takeover', time() );
$ok( ! Lock::acquire( $one, 60 ), '別人正在接手：先放棄' );
$set( $one . '_takeover', time() - 61 );
$ok( Lock::acquire( $one, 60 ), '接手到一半中斷：60 秒後可以再接手' );
Lock::release( $one );
Lock::clear( $one );
Lock::clear( $one . '_takeover' );

// 退款確認碼的「已用」鎖由排程清理，不是同一個請求拿的也要清得掉；沒過期的留著。
$token = 'locktakeovertest';
$used  = 'moksafowo_rtok_' . substr( hash( 'sha256', $token ), 0, 32 );
$set( $used, time() - DAY_IN_SECONDS * 30 );
\Moksafowo\Refund\Guard::cleanup_token( $token );
$ok( 0 === $row( $used ), '過期的退款確認碼鎖：排程清得掉' );
$set( $used, time() );
\Moksafowo\Refund\Guard::cleanup_token( $token );
$ok( $row( $used ) > 0, '還沒過期的退款確認碼鎖：留著' );
Lock::clear( $used );
wp_unschedule_hook( 'moksafowo_refund_token_cleanup' );

// 2. 多個行程同時搶。
$rounds = max( 1, (int) ( $args[0] ?? 20 ) );
$count  = max( 2, (int) ( $args[1] ?? 6 ) );
$dir    = sys_get_temp_dir() . '/lock-' . wp_generate_password( 8, false );
mkdir( $dir );
$procs = [];
for ( $i = 0; $i < $count; $i++ ) {
	$procs[] = proc_open( [ 'wp', 'eval-file', __FILE__, 'worker', $dir, (string) $i, (string) $rounds, '--path=' . ABSPATH ], [ 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', "$dir/err-$i", 'w' ] ], $pipes );
}
$wait = static function ( string $pattern ) use ( $count ): bool {
	$end = microtime( true ) + 40;
	while ( count( (array) glob( $pattern ) ) < $count ) {
		if ( microtime( true ) > $end ) {
			return false;
		}
		usleep( 1000 );
	}
	return true;
};
$twice = 0;
$none  = 0;
$done  = 0;
for ( $r = 1; $r <= $rounds; $r++ ) {
	if ( ! $wait( "$dir/ready-$r-*" ) ) {
		break;
	}
	$set( $name, time() - 3600 );
	file_put_contents( "$dir/.go", (string) ( microtime( true ) + 0.03 ) );
	rename( "$dir/.go", "$dir/go-$r" );
	if ( ! $wait( "$dir/out-$r-*" ) ) {
		break;
	}
	$won    = array_sum( array_map( static fn( $f ) => (int) file_get_contents( $f ), glob( "$dir/out-$r-*" ) ) );
	$twice += $won > 1 ? 1 : 0;
	$none  += 0 === $won ? 1 : 0;
	++$done;
}
foreach ( $procs as $proc ) {
	proc_terminate( $proc );
	proc_close( $proc );
}
$ok( $rounds === $done, "{$rounds} 輪都跑完（{$count} 個行程）", [ $done, substr( (string) file_get_contents( "$dir/err-0" ), 0, 300 ) ] );
$ok( 0 === $twice, '沒有兩個行程同時拿到', "重複 {$twice} 輪" );
$ok( 0 === $none, '每輪都有人拿到', "沒人拿到 {$none} 輪" );
Lock::clear( $name );
Lock::clear( $name . '_takeover' );
array_map( 'unlink', array_merge( glob( "$dir/*" ), glob( "$dir/.[og]*" ) ) );
rmdir( $dir );
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
