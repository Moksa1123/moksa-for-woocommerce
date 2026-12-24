<?php
/**
 * 整合測試（只在本機測試站 wp eval-file，要先啟用 WooCommerce Subscriptions）：
 * 訂閱取消或到期後，隔一天才撤銷存在金流的卡（用 PAYUNi 測共用的部分）。
 *
 * 看：排程只帶訂閱編號、只留一個、這一天內不會扣款、恢復訂閱就不撤銷、新訂單還沒付清就再延（最多三次，之後留備註不撤）、
 * 永久刪除與清除個資與刪除帳號當下處理、沒有排程工具時馬上撤銷、停用後重新啟用補排、換卡與藍新終止委託照舊馬上做。
 * 不連線。做完刪掉自己建的訂單和訂閱。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Compatibility\CardRevocation;
use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Newebpay\Api\PeriodHandler;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! function_exists( 'wcs_create_renewal_order' ) ) {
	WP_CLI::error( '只在本機、啟用 WooCommerce Subscriptions 的測試站跑' );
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
$sent = array();
add_filter( 'pre_wp_mail', '__return_true' );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent ) {
		$sent[] = $url;
		return new WP_Error( 'test', 'no network' );
	},
	PHP_INT_MAX,
	3
);

/** 執行排好的那個撤銷排程，等於過了一天；回傳它的參數，沒有排程回 null。 */
$day = static function ( int $id ): ?array {
	$found = as_get_scheduled_actions( array( 'hook' => CardRevocation::HOOK, 'args' => array( $id ), 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 5 ) );
	if ( 1 !== count( $found ) ) {
		return null;
	}
	ActionScheduler::runner()->process_action( array_key_first( $found ), 'test' );
	return reset( $found )->get_args();
};

$made = array();
$user = get_user_by( 'login', 'wcs-renewal-test' );
$user = $user ? $user->ID : wp_insert_user(
	array(
		'user_login' => 'wcs-renewal-test',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'wcs-renewal@example.com',
	)
);

$order = static function ( string $gateway ) use ( $user, &$made ): WC_Order {
	$one = wc_create_order( array( 'customer_id' => $user ) );
	$one->set_payment_method( $gateway );
	$one->set_total( '100' );
	$one->save();
	$made[] = $one->get_id();
	return $one;
};
$subscribe = static function ( WC_Order $parent, string $gateway, string $card = '' ) use ( $user, &$made ): int {
	$sub = wcs_create_subscription(
		array(
			'order_id'         => $parent->get_id(),
			'customer_id'      => $user,
			'billing_period'   => 'month',
			'billing_interval' => 1,
			'start_date'       => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
		)
	);
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( '月費' );
	$fee->set_total( '100' );
	$sub->add_item( $fee );
	$sub->calculate_totals();
	$sub->set_payment_method( $gateway );
	$sub->set_requires_manual_renewal( false );
	if ( '' !== $card ) {
		$sub->update_meta_data( OrderMeta::CREDIT_TOKEN_ID, $card );
	}
	$sub->save();
	$made[] = $sub->get_id();
	return $sub->get_id();
};
/** 重新訂閱的訂單：先建新訂閱，再把訂單和新訂閱都關聯到原本那個。 */
$resubscribe = static function ( int $old, string $gateway ) use ( $order, $subscribe ): array {
	$again = $order( $gateway );
	$new   = $subscribe( $again, $gateway );
	WCS_Related_Order_Store::instance()->add_relation( $again, wcs_get_subscription( $old ), 'resubscribe' );
	WCS_Related_Order_Store::instance()->add_relation( wcs_get_subscription( $new ), wcs_get_subscription( $old ), 'resubscribe' );
	return array( $again->get_id(), $new );
};

$queued = static fn( int $id ): array => as_get_scheduled_actions( array( 'hook' => CardRevocation::HOOK, 'args' => array( $id ), 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 5 ) );
$mark   = static fn( int $id ): string => (string) wcs_get_subscription( $id )->get_meta( Keys::CARD_REVOKE_DELAYS );
$notes  = static fn( int $id ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $note ) => str_contains( $note->content, 'was not removed from the payment provider' ) || str_contains( $note->content, '存在金流的卡沒有刪除' ) ) );
$start  = static function ( string $card, string $status = 'cancelled' ) use ( $order, $subscribe, &$sent ): int {
	$id = $subscribe( $order( Credit::GATEWAY_ID ), Credit::GATEWAY_ID, $card );
	wcs_get_subscription( $id )->update_status( 'active' );
	$sent = array();
	'' !== $status && wcs_get_subscription( $id )->update_status( $status );
	return $id;
};

// 1. 正常取消、到期。
foreach ( array( 'cancelled' => '取消', 'expired' => '到期' ) as $status => $word ) {
	$id  = $start( 'CARD-' . $status, $status );
	$all = $queued( $id );
	$one = reset( $all );
	$gap = $one ? $one->get_schedule()->get_date()->getTimestamp() - time() : 0;
	$ok( array() === $sent && 1 === count( $all ) && abs( $gap - DAY_IN_SECONDS ) < 60, "{$word}：當下不撤銷，排在一天後", array( $sent, count( $all ), $gap ) );
	$ok( $one && array( $id ) === $one->get_args(), "{$word}：排程只帶訂閱編號", $one ? $one->get_args() : null );
	$day( $id );
	$ok( 1 === count( $sent ) && '' === $mark( $id ) && array() === $queued( $id ), "{$word}：一天後撤銷一次，不再排", $sent );
}

// 2. 這一天內不會扣款：下次付款的排程已經拿掉，就算有人觸發也不送出請求、不建續訂單。
$id   = $start( 'CARD-CHARGE' );
$left = as_get_scheduled_actions( array( 'hook' => 'woocommerce_scheduled_subscription_payment', 'args' => array( 'subscription_id' => $id ), 'status' => ActionScheduler_Store::STATUS_PENDING ) );
do_action( 'woocommerce_scheduled_subscription_payment', $id );
$ok( array() === $left && array() === $sent && array() === wcs_get_subscription( $id )->get_related_orders( 'ids', 'renewal' ), '取消後的一天內不會扣款', $sent );

// 3. 同一個訂閱重複觸發只留一個排程。
CardRevocation::on_end( wcs_get_subscription( $id ) );
$ok( 1 === count( $queued( $id ) ), '同一個訂閱只留一個排程', count( $queued( $id ) ) );

// 4. 兩個都結束、存著同一張卡：只撤銷一次。
$one  = $start( 'CARD-TWIN' );
$two  = $start( 'CARD-TWIN' );
$sent = array();
$day( $one );
$day( $two );
$ok( 1 === count( $sent ), '兩個結束的訂閱存同一張卡：只撤銷一次', $sent );

// 5. 這一天內訂閱又啟用：不撤銷。
$id = $start( 'CARD-BACK' );
$sub = wcs_get_subscription( $id );
$sub->set_status( 'active' );
$sub->save();
$ok( 'active' === wcs_get_subscription( $id )->get_status(), '恢復訂閱：準備好', wcs_get_subscription( $id )->get_status() );
$sent = array();
$day( $id );
$ok( array() === $sent && '' === $mark( $id ) && array() === $queued( $id ), '恢復訂閱：不撤銷，也不再排', $sent );

// 6. 重新訂閱的訂單還沒付清：再延，最多三次，之後不撤、留備註。
$id = $start( 'CARD-WAIT' );
list( $again ) = $resubscribe( $id, Credit::GATEWAY_ID );
wc_get_order( $again )->update_status( 'on-hold' );
$sent = array();
foreach ( array( '1', '2', '3' ) as $times ) {
	$day( $id );
	$ok( array() === $sent && $times === $mark( $id ) && 1 === count( $queued( $id ) ) && 0 === $notes( $id ), "新訂單還沒付清：第 {$times} 次再延一天", array( $sent, $mark( $id ) ) );
}
$day( $id );
$ok( array() === $sent && '' === $mark( $id ) && array() === $queued( $id ) && 1 === $notes( $id ), '新訂單還沒付清：到上限不撤銷，留一則備註', array( $sent, $notes( $id ) ) );

$id = $start( 'CARD-DROP' );
list( $again ) = $resubscribe( $id, Credit::GATEWAY_ID );
$day( $id );
wc_get_order( $again )->update_status( 'cancelled' );
$sent = array();
$day( $id );
$ok( 1 === count( $sent ), '新訂單取消了：下一次就撤銷', $sent );

// 7. 永久刪除、清除個資、刪除帳號：當下處理。
$id   = $start( 'CARD-DELETE' );
$gone = wcs_get_subscription( $id );
$gone->delete( true );
$ok( 1 === count( $sent ) && array() === $queued( $id ), '永久刪除：當下撤銷，排程拿掉', array( $sent, count( $queued( $id ) ) ) );

$id = $start( 'CARD-DELETE2', '' );
wcs_get_subscription( $id )->delete( true );
$ok( 1 === count( $sent ) && array() === $queued( $id ), '啟用中直接永久刪除：當下撤銷，沒有留下排程', array( $sent, count( $queued( $id ) ) ) );

$id = $start( 'CARD-DELETE3' );
$resubscribe( $id, Credit::GATEWAY_ID );
$sent = array();
wcs_get_subscription( $id )->delete( true );
$ok( array() === $sent && array() === $queued( $id ), '永久刪除、新訂單還沒付清：不撤銷', $sent );

$id = $start( 'CARD-PRIVACY' );
WCS_Privacy_Erasers::remove_subscription_personal_data( wcs_get_subscription( $id ) );
$ok( 1 === count( $sent ) && array() === $queued( $id ), '清除個資：當下撤銷', $sent );

require_once ABSPATH . 'wp-admin/includes/user.php';
$keep = $user;
$user = wp_insert_user( array( 'user_login' => 'wcs-gone-' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'gone' . wp_rand() . '@example.com' ) );
$id   = $start( 'CARD-USER', '' );
$one  = wcs_get_subscription( $id );
$one->set_customer_id( $user );
$one->save();
wp_delete_user( $user );
$user = $keep;
$ok( 1 === count( $sent ) && array() === $queued( $id ), '刪除帳號：當下撤銷', array( $sent, count( $queued( $id ) ) ) );

// 8. 換卡：換掉的舊卡照舊馬上撤銷。
$id = $start( 'CARD-SWAP', '' );
Subscriptions::store_payment_meta( wcs_get_subscription( $id ), array( OrderMeta::CREDIT_TOKEN_ID => 'CARD-SWAPPED' ) );
$ok( 1 === count( $sent ) && array() === $queued( $id ), '換卡：舊卡馬上撤銷', $sent );

// 9. 停用期間排程執行失敗、不見了：重新啟用時補排。
$id = $start( 'CARD-RESUME' );
as_unschedule_all_actions( CardRevocation::HOOK, array( $id ), 'moksa-for-woocommerce' );
wp_clear_scheduled_hook( CardRevocation::RESUME_HOOK );
$twin = $start( 'CARD-RESUME' );
$ok( false !== wp_next_scheduled( CardRevocation::RESUME_HOOK ), '有訂閱結束時，也排一個補做的工作' );
$day( $twin );
$ok( array() === $sent, '同一張卡的另一個訂閱：留給還排著的那個撤', $sent );
foreach ( array( 'moksa-for-woocommerce/moksa-for-woocommerce.php', 'woocommerce/woocommerce.php', 'woocommerce-subscriptions/woocommerce-subscriptions.php' ) as $file ) {
	wp_clear_scheduled_hook( CardRevocation::RESUME_HOOK );
	do_action( 'activated_plugin', $file, false );
	do_action( 'activated_plugin', $file, false );
	$ok( 1 === count( array_filter( _get_cron_array(), static fn( $jobs ) => isset( $jobs[ CardRevocation::RESUME_HOOK ] ) ) ), "啟用 {$file}：排一個補做的工作" );
}
wp_clear_scheduled_hook( CardRevocation::RESUME_HOOK );
do_action( CardRevocation::RESUME_HOOK );
do_action( CardRevocation::RESUME_HOOK );
$ok( 1 === count( $queued( $id ) ), '重新啟用：補排一個', count( $queued( $id ) ) );
$day( $id );
$ok( 1 === count( $sent ), '重新啟用：補做撤銷', $sent );

// 10. 解除安裝時清排程的那一行，清得掉。
$id = $start( 'CARD-UNINSTALL' );
as_unschedule_all_actions( '', array(), 'moksa-for-woocommerce' );
$ok( array() === $queued( $id ), '解除安裝：排程清掉' );

// 11. 沒有排程工具：照舊馬上撤銷。
$did = $GLOBALS['wp_actions']['action_scheduler_init'];
$id = $start( 'CARD-NOAS2', '' );
unset( $GLOBALS['wp_actions']['action_scheduler_init'] );
wcs_get_subscription( $id )->update_status( 'cancelled' );
$GLOBALS['wp_actions']['action_scheduler_init'] = $did;
$ok( 1 === count( $sent ) && array() === $queued( $id ), '沒有排程工具：馬上撤銷', $sent );

// 12. 藍新定期定額：取消時照舊馬上終止委託。
false === has_action( 'woocommerce_subscription_status_cancelled', array( PeriodHandler::class, 'terminate' ) ) && add_action( 'woocommerce_subscription_status_cancelled', array( PeriodHandler::class, 'terminate' ) );
$id  = $subscribe( $order( CreditPeriod::GATEWAY_ID ), CreditPeriod::GATEWAY_ID );
$sub = wcs_get_subscription( $id );
$sub->update_meta_data( Keys::NEWEBPAY_PERIOD_NO, 'PERIOD1' );
$sub->update_meta_data( Keys::NEWEBPAY_PERIOD_ORDER_NO, 'ORDER1' );
$sub->save();
wcs_get_subscription( $id )->update_status( 'active' );
$sent = array();
wcs_get_subscription( $id )->update_status( 'cancelled' );
$ok( 1 <= count( $sent ) && array() === $queued( $id ), '藍新定期定額：取消時馬上終止委託', $sent );

foreach ( array_reverse( $made ) as $id ) {
	$one = wc_get_order( $id );
	$one && $one->delete( true );
}
0 === $fail ? WP_CLI::success( '全部通過' ) : WP_CLI::error( "{$fail} 項失敗" );
