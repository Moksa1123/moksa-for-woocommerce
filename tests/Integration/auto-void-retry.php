<?php
/**
 * 整合測試（wp eval-file）：訂單取消後要自動作廢發票，但訂單一直被別的發票動作佔用。
 *
 * 1. 拿不到訂單鎖：間隔逐次拉長再試，同時最多一筆在等，不打發票商。
 * 2. 次數用完：不再排，寫一則備註、列入後台核對清單。
 * 3. 中途拿得到鎖：照常作廢，不通知。
 * 4. 發票之後作廢了：自動移出清單。
 * 5. 訂單改回處理中：發票該留著，移出清單。
 * 6. 發票服務回錯誤：最後確定失敗才列，附上原因；光貿還在等下一次時不列。
 * 7. 有待確認的折讓：請店家先確認折讓，不叫店家作廢。
 * 8. 升級前已經排好、沒有次數參數的排程照樣能跑。
 *
 * 不會真的連線。訂單帶 _moksafowo_test=yes。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Refund\Guard;

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

add_filter( 'pre_wp_mail', '__return_true' );
foreach ( array(
	'smilepay_invoice_sandbox_enabled' => 'no',
	'smilepay_invoice_grvc'            => 'G',
	'smilepay_invoice_verify_key'      => 'V',
	'amego_invoice_sandbox_enabled'    => 'no',
	'amego_invoice_invoice_id'         => '12345678',
	'amego_invoice_app_key'            => 'k',
) as $name => $value ) {
	add_filter( "pre_option_moksafowo_{$name}", static fn() => $value );
}
$sent = 0;
$body = '<?xml version="1.0" encoding="UTF-8"?><SmilePayEinvoice><Status>0</Status><Desc></Desc></SmilePayEinvoice>';
add_filter(
	'pre_http_request',
	static function () use ( &$sent, &$body ) {
		++$sent;
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => '',
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'body'     => $body,
		);
	},
	PHP_INT_MAX
);

$providers = array(
	'Ecpay'    => Keys::ECPAY_INVOICE_NUMBER,
	'Amego'    => Keys::AMEGO_INVOICE_NUMBER,
	'Ezpay'    => Keys::EZPAY_INVOICE_NUMBER,
	'Paynow'   => Keys::PAYNOW_INVOICE_NUMBER,
	'Smilepay' => Keys::SMILEPAY_INVOICE_NUMBER,
);
$ids       = array();
$make      = static function ( string $key ) use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->update_meta_data( $key, 'AB12345678' );
	$order->update_meta_data( Keys::SMILEPAY_INVOICE_DATE, wp_date( 'Y-m-d H:i:s' ) );
	$order->set_total( 100 );
	$order->set_status( 'cancelled' );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$listed    = static function ( int $id ): array {
	wp_cache_flush();
	return array_keys( get_option( PaymentReview::OPTION, array() )[ $id ] ?? array() );
};
$notes     = static fn( int $id ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => false !== strpos( $n->content, 'AB12345678' ) ) );
$waiting   = static function ( string $hook, int $id ): array {
	$out = array();
	foreach ( as_get_scheduled_actions(
		array(
			'hook'     => $hook,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 200,
		)
	) as $action_id => $action ) {
		if ( ( $action->get_args()[0] ?? 0 ) === $id ) {
			$out[ $action_id ] = array( $action->get_args(), (int) round( ( $action->get_schedule()->get_date()->getTimestamp() - time() ) / 60 ) );
		}
	}
	return $out;
};
// 核對清單整站只有一份；這支測試改用自己的，和別的測試同時跑才不會互相清掉。
$review = 'moksafowo_test_review_' . getmypid();
add_filter( 'pre_option_' . PaymentReview::OPTION, static fn() => get_option( $review, array() ) );
add_filter(
	'pre_update_option_' . PaymentReview::OPTION,
	static function ( $value, $old ) use ( $review ) {
		update_option( $review, $value );
		return $old;
	},
	10,
	2
);

// 五家的 hook 都要掛好；沒啟用的模組這裡自己掛，跟模組開機時一樣。
foreach ( $providers as $name => $key ) {
	$class = "Moksafowo\\Modules\\{$name}Invoice\\Operations\\AutoInvalid";
	$code  = (string) file_get_contents( MOKSAFOWO_PLUGIN_DIR . "src/Modules/{$name}Invoice/Module.php" );
	$ok( false !== strpos( $code, "'run_scheduled' ], 10, 2 )" ), "{$name}：排程回呼收得到次數" );

	$id = $make( $key );
	foreach ( array_keys( $waiting( $class::HOOK, $id ) ) as $action_id ) {
		ActionScheduler::store()->cancel_action( $action_id );
	}
	Lock::acquire( Guard::lock_name( $id, 'invoice' ), 600 );
	$sent    = 0;
	$minutes = array();
	$args    = array( $id );
	// 每家都等鎖三秒，只有綠界走完全部次數，其他四家看第一次和最後一次。
	$rounds = 'Ecpay' === $name ? 6 : 2;
	for ( $i = 1; $i <= $rounds; $i++ ) {
		if ( 'Ecpay' !== $name && 2 === $i ) {
			$args = array( $id, 5 );
		}
		$class::run_scheduled( ...$args );
		$rows = $waiting( $class::HOOK, $id );
		if ( ! $rows ) {
			break;
		}
		$ok( 1 === count( $rows ), "{$name} 第 {$i} 次：只有一筆在等" );
		[ $args, $minutes[] ] = reset( $rows );
		ActionScheduler::store()->cancel_action( array_key_first( $rows ) );
	}
	$ok( ( 'Ecpay' === $name ? array( 1, 5, 15, 60, 180 ) : array( 1 ) ) === $minutes, "{$name}：間隔 " . implode( '、', $minutes ) . ' 分鐘後停' );
	$ok( 0 === $sent && 1 === $notes( $id ) && array( 'unvoided' ) === $listed( $id ), "{$name}：次數用完，寫一則備註並列入核對，沒打發票商" );
	Lock::release( Guard::lock_name( $id, 'invoice' ) );
}

// 後台提醒：還有效的列出來，作廢後移出。
wp_set_current_user( (int) ( get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
)[0] ?? 0 ) );
$render = static function (): string {
	ob_start();
	PaymentReview::render();
	return (string) ob_get_clean();
};
$ok( false !== strpos( $render(), '>#' . $id . '<' ) && array( 'unvoided' ) === $listed( $id ), '還沒作廢：列在後台提醒' );

// 中途拿得到鎖：照常作廢；沒有次數參數的舊排程也一樣。
$class = Moksafowo\Modules\SmilepayInvoice\Operations\AutoInvalid::class;
$sent  = 0;
$class::run_scheduled( $id );
wp_cache_flush();
$ok( 1 === $sent && '' !== (string) wc_get_order( $id )->get_meta( Keys::SMILEPAY_INVOICE_INVALID_AT ), '拿得到鎖：照常作廢' );
$ok( false === strpos( $render(), '>#' . $id . '<' ) && array() === $listed( $id ), '作廢後移出清單' );

// 改回處理中。
$good  = $body;
$body  = '<?xml version="1.0" encoding="UTF-8"?><SmilePayEinvoice><Status>-10099</Status><Desc>BAD-REASON</Desc></SmilePayEinvoice>';
$id    = $make( Keys::SMILEPAY_INVOICE_NUMBER );
$class::run_scheduled( $id );
$html  = $render();
$ok( array( 'unvoided' ) === $listed( $id ) && false !== strpos( $html, 'BAD-REASON' ), '速買配回錯誤：列入清單並附原因' );
wc_get_order( $id )->update_status( 'processing' );
wp_cache_flush();
$ok( false === strpos( $render(), '>#' . $id . '<' ) && array() === $listed( $id ), '改回處理中：移出清單' );

// 失敗後手動作廢成功。
$id = $make( Keys::SMILEPAY_INVOICE_NUMBER );
$class::run_scheduled( $id );
$had  = $listed( $id );
$body = $good;
Moksafowo\Modules\SmilepayInvoice\Operations\Invalid::run( wc_get_order( $id ), 'test' );
$render();
$ok( array( 'unvoided' ) === $had && array() === $listed( $id ), '失敗後手動作廢成功：移出清單' );

// 待確認的折讓。
$id    = $make( Keys::SMILEPAY_INVOICE_NUMBER );
$order = wc_get_order( $id );
Moksafowo\Modules\Shared\Invoice\PendingAllowance::begin( $order, 'smilepay', 10, 0, array( 'no' => 'A1' ) );
$sent = 0;
$class::run_scheduled( $id );
preg_match( '/>#' . $id . '<.*?<\/li>/s', $render(), $m );
$ok( 0 === $sent && array( 'unvoided' ) === $listed( $id ) && 1 === preg_match( '/確認那筆折讓|Confirm the allowance/', $m[0] ?? '' ) && 1 !== preg_match( '/請到訂單頁作廢|Void it on/', $m[0] ?? '' ), '有待確認的折讓：請店家先確認折讓' );

// 光貿自己的重試：等下一次時不列，次數用完才列。
$amego = Moksafowo\Modules\AmegoInvoice\Operations\AutoInvalid::class;
$retry = Moksafowo\Modules\AmegoInvoice\Operations\Invalid::class;
$body  = '{"code":3050131,"msg":"STILL-BUSY"}';
$id    = $make( Keys::AMEGO_INVOICE_NUMBER );
$amego::run_scheduled( $id );
$rows = $waiting( $retry::RETRY_HOOK, $id );
$ok( 1 === count( $rows ) && array() === $listed( $id ), '光貿還在等下一次：不列入' );
foreach ( array_keys( $rows ) as $action_id ) {
	ActionScheduler::store()->cancel_action( $action_id );
}
$retry::retry( $id, 'test', 8 );
$ok( array( 'unvoided' ) === $listed( $id ) && false !== strpos( $render(), 'STILL-BUSY' ), '光貿次數用完：列入並附原因' );
$body = $good;

delete_option( $review );
WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
