<?php
/**
 * 整合測試（wp eval-file）：PAYUNi 隨付款開票，跟其他發票服務不會開到兩張。
 *
 * 1. 付款已請 PAYUNi 開票，店家再手動開：付款前、付款後都擋下，只寫一次備註。
 * 2. 先手動開好發票，顧客才付款：付款、續扣都不請 PAYUNi 開票。
 * 3. 別的服務正在開票時送出付款：不請 PAYUNi 開票。
 * 4. PAYUNi 開好、開立失敗、超過一天沒通知、改用別的付款方式。
 * 5. 通知重送、順序顛倒：不重複寫備註，已作廢的不會變回有效，已開立的不會被失敗通知蓋掉。
 *
 * 6. 擋過自動開票、最後沒有發票的：列入後台提醒，開好或取消、退款就移出。
 * 7. PAYUNi 開了兩張：保留原本那張，列入提醒；作廢其中一張後另一張仍有效。
 * 8. 免跳轉信用卡：發票欄位跟著同一套判斷。
 *
 * 不會真的連線。訂單帶 _moksafowo_test=yes。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Payuni\Api\PaymentInvoice;
use Moksafowo\Modules\Payuni\Api\PaymentRequest;
use Moksafowo\Modules\Payuni\Embed\Trade;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\Invoice\InvoiceNumber;
use Moksafowo\Modules\Shared\Invoice\IssueGuard;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;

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
foreach ( array( 'merchant_id', 'merchant_id_test' ) as $name ) {
	add_filter( "pre_option_moksafowo_payuni_payment_{$name}", static fn() => 'M1' );
}
$key = static fn() => str_repeat( 'k', 32 );
$iv  = static fn() => str_repeat( 'i', 16 );
foreach ( array( 'hashkey', 'hashkey_test' ) as $name ) {
	add_filter( "pre_option_moksafowo_payuni_payment_{$name}", $key );
}
foreach ( array( 'hashiv', 'hashiv_test' ) as $name ) {
	add_filter( "pre_option_moksafowo_payuni_payment_{$name}", $iv );
}

// 送出前的明文由 filter 取得；續扣從 HTTP 內容解回來。
$body = array();
add_filter(
	'pre_http_request',
	static function ( $r, $args ) use ( &$body ) {
		$body = (array) ( $args['body'] ?? array() );
		return new WP_Error( 'test', 'no network' );
	},
	PHP_INT_MAX,
	2
);
$sent = array();
add_filter(
	'moksafowo_payuni_transaction_args_data',
	static function ( $info ) use ( &$sent ) {
		$sent = $info;
		return $info;
	},
	PHP_INT_MAX
);

$had = PayuniPayment::$einvoice_enabled;

PayuniPayment::$einvoice_enabled = true;

$gateway = new class() {
	public string $id         = 'moksafowo_payuni_credit';
	public string $return_url = 'https://example.test/r';
	public string $notify_url = 'https://example.test/n';
	public function get_merchant_id(): string {
		return 'M1';
	}
};
$request = ( new ReflectionClass( PaymentRequest::class ) )->newInstanceWithoutConstructor();
$prop    = new ReflectionProperty( PaymentRequest::class, 'gateway' );
$prop->setValue( $request, $gateway );

$ids   = array();
$make  = static function () use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( 'moksafowo_payuni_credit' );
	$order->set_total( 100 );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$fresh = static function ( int $id ) {
	wp_cache_flush();
	return wc_get_order( $id );
};
// 開付款頁，回有沒有請 PAYUNi 開票。
$open  = static function ( int $id ) use ( $request, $fresh, &$sent ): bool {
	$sent = array();
	$request->get_transaction_args( $fresh( $id ) );
	return isset( $sent['TradeInvoice'] );
};
// 用綠界開票，回有沒有真的走到開立。
$issue = static function ( int $id ) use ( $fresh ): bool {
	$did    = false;
	$result = IssueGuard::run(
		$fresh( $id ),
		'ecpay',
		static function ( WC_Order $order ) use ( &$did ): array {
			$did = true;
			$order->update_meta_data( Keys::ECPAY_INVOICE_NUMBER, 'EC12345678' );
			$order->save();
			return array( 'ok' => true );
		}
	);
	return $did && ! empty( $result['ok'] );
};
$notes  = static fn( int $id ): int => count( wc_get_order_notes( array( 'order_id' => $id ) ) );
$notice = static fn( int $id, string $status, string $no = 'PU12345678', int $try = 1 ): bool => PaymentInvoice::apply_notice(
	$fresh( $id ),
	array(
		'MerTradeNo'        => $id . '-' . $try,
		'InvoiceNo'         => $no,
		'InvoiceStatus'     => $status,
		'InvoiceNotifyType' => '5' === $status ? 'C0501' : 'C0401',
		'TradeAmt'          => '100',
	)
);
$status = static fn( int $id ): string => (string) $fresh( $id )->get_meta( Keys::PAYUNI_EINVOICE_STATUS );
$pay    = static fn( int $id ) => $fresh( $id )->payment_complete( 'T' . $id );

if ( ! has_action( PaymentInvoice::CHECK_HOOK ) ) {
	PaymentInvoice::init();
}
wp_set_current_user( (int) current( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) ) );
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
$html   = static function (): string {
	ob_start();
	PaymentReview::render();
	return (string) ob_get_clean();
};
$listed = static function ( int $id ) use ( $html ): bool {
	return str_contains( $html(), '>#' . $id . '<' );
};
$number = static fn( int $id ): array => array_column( InvoiceNumber::valid( $fresh( $id ) ), 'number' );
$due    = static fn( int $id ) => as_next_scheduled_action( PaymentInvoice::CHECK_HOOK, array( $id ) );
$age    = static function ( int $id, int $ago ) use ( $fresh ): void {
	$order = $fresh( $id );
	$order->set_date_paid( time() - $ago );
	$order->save();
};

// 方向一：付款頁已帶開票，店家又手動開。
$id = $make();
$ok( $open( $id ), '付款頁：請 PAYUNi 開票' );
$n = $notes( $id );
$ok( ! $issue( $id ) && ! $issue( $id ) && $n + 1 === $notes( $id ), '顧客還沒付款：手動開票擋下，備註只寫一次' );
$pay( $id );
$ok( ! $issue( $id ), '付款後還沒收到通知：擋下' );
$ok( $notice( $id, '1' ) && '1' === $status( $id ) && ! PaymentInvoice::pending( $fresh( $id ) ), 'PAYUNi 開好：記下號碼' );
$ok( ! $issue( $id ) && 1 === count( InvoiceNumber::valid( $fresh( $id ) ) ), 'PAYUNi 開好後：仍擋下，只有一張有效發票' );
$ok( ! $open( $id ), '已有 PAYUNi 發票：再開付款頁不帶開票' );

// 通知重送與順序顛倒。
$n = $notes( $id );
$ok( ! $notice( $id, '1' ) && $n === $notes( $id ), '開立通知重送：不重複寫備註' );
$ok( $notice( $id, '2' ) && '1' === $status( $id ), '已開立後收到失敗通知：發票仍有效' );
$ok( $notice( $id, '5', 'PU99999999' ) && '1' === $status( $id ), '別張發票的作廢通知：不影響這張' );
$ok( $notice( $id, '5' ) && '5' === $status( $id ), '作廢通知：記成作廢' );
$n = $notes( $id );
$ok( ! $notice( $id, '1' ) && '5' === $status( $id ) && $n === $notes( $id ), '作廢後才到的開立通知：不會變回有效' );
$ok( $issue( $id ), '作廢後：可以從別的服務開' );

// 方向二：先手動開，顧客才付款。
$id = $make();
$ok( $issue( $id ), '還沒開付款頁：可以手動開票' );
$ok( ! $open( $id ) && ! PaymentInvoice::pending( $fresh( $id ) ), '先開好發票：付款頁不請 PAYUNi 開票' );
PaymentRequest::charge_token( $fresh( $id ), 'hash', 'https://example.test/n' );
$info = PayuniPayment::decrypt( (string) ( $body['EncryptInfo'] ?? '' ) );
$ok( is_array( $info ) && isset( $info['MerTradeNo'] ) && ! isset( $info['CarrierType'] ), '先開好發票：續扣不帶發票欄位' );
$id = $make();
PaymentRequest::charge_token( $fresh( $id ), 'hash', 'https://example.test/n' );
$info = PayuniPayment::decrypt( (string) ( $body['EncryptInfo'] ?? '' ) );
$ok( isset( $info['CarrierType'] ) && ! $issue( $id ), '沒有發票：續扣帶發票欄位，之後手動開擋下' );

// 先開付款頁（帶開票），後來發票由別處開好，再開一次付款頁。
$id = $make();
$open( $id );
$order = $fresh( $id );
$order->update_meta_data( Keys::ECPAY_INVOICE_NUMBER, 'EC12345678' );
$order->save();
$ok( ! $open( $id ) && ! PaymentInvoice::pending( $fresh( $id ) ), '重開付款頁：改成不帶開票' );

// 別的服務正在開票。
$id = $make();
Lock::acquire( IssueGuard::lock_name( $id ), 60 );
$ok( ! $open( $id ), '別的服務正在開票：不請 PAYUNi 開票' );
Lock::release( IssueGuard::lock_name( $id ) );

// 放行的情況。
$id = $make();
$open( $id );
$pay( $id );
$notice( $id, '2', '' );
$ok( $issue( $id ), 'PAYUNi 開立失敗：馬上可以從別的服務開' );
$id = $make();
$open( $id );
$pay( $id );
$order = $fresh( $id );
$order->set_date_paid( time() - PaymentInvoice::WAIT + 60 );
$order->save();
$ok( ! $issue( $id ), '付款快滿一天：還擋著' );
$order = $fresh( $id );
$order->set_date_paid( time() - PaymentInvoice::WAIT - 60 );
$order->save();
$ok( $issue( $id ), '付款超過一天沒通知：放行' );
$id = $make();
$open( $id );
$order = $fresh( $id );
$order->set_payment_method( 'cod' );
$order->save();
$ok( $issue( $id ), '改用別的付款方式：不擋' );

// 換付款頁再付，又開立失敗：不算重送。
$id = $make();
$open( $id );
$notice( $id, '2', '', 1 );
$open( $id );
$pay( $id );
$ok( ! $issue( $id ), '換付款頁再付：重新等結果' );
$ok( ! $notice( $id, '2', '', 1 ) && ! $issue( $id ), '前一次的失敗通知重送：還在等這一次' );
$ok( $notice( $id, '2', '', 2 ) && ! PaymentInvoice::pending( $fresh( $id ) ), '這一次也失敗：放行' );

// 漏開：回失敗。
$id = $make();
$open( $id );
$pay( $id );
$issue( $id );
$ok( ! $listed( $id ) && $due( $id ) > time() + PaymentInvoice::WAIT - 60, '擋下自動開票：先不提醒，排一天後檢查' );
$notice( $id, '2', '' );
$text = $html();
$ok( $listed( $id ) && ( str_contains( $text, 'could not issue' ) || str_contains( $text, '開立失敗' ) ), '開立失敗：列入提醒' );
$n = $notes( $id );
$notice( $id, '2', '' );
$ok( $n === $notes( $id ), '失敗通知重送：不重複寫備註' );
$issue( $id );
$ok( ! $listed( $id ), '之後開好：移出提醒' );

// 漏開：先回失敗，後來才入帳。
$id = $make();
$open( $id );
$issue( $id );
$ok( false === $due( $id ), '還沒付款：不排檢查' );
$notice( $id, '2', '' );
$ok( ! $listed( $id ), '還沒付款就回失敗：不提醒' );
$pay( $id );
$ok( $listed( $id ), '入帳後：列入提醒' );
$fresh( $id )->update_status( 'cancelled' );
$ok( ! $listed( $id ), '訂單取消：移出提醒' );

// 漏開：滿一天沒通知。
$id = $make();
$open( $id );
$issue( $id );
$pay( $id );
$ok( $due( $id ) > time(), '付款前擋過的：付款後才排檢查' );
PaymentInvoice::check( $id );
$ok( ! $listed( $id ), '還沒滿一天：不提醒' );
$age( $id, PaymentInvoice::WAIT + 60 );
do_action( PaymentInvoice::CHECK_HOOK, $id );
$text = $html();
$ok( $listed( $id ) && ( str_contains( $text, 'more than a day' ) || str_contains( $text, '超過一天' ) ), '滿一天沒通知：列入提醒，請先到 PAYUNi 後台確認' );
$notice( $id, '1' );
$ok( ! $listed( $id ), '遲到的開立通知：移出提醒' );
$id = $make();
$open( $id );
$pay( $id );
$issue( $id );
$age( $id, PaymentInvoice::WAIT + 60 );
do_action( PaymentInvoice::CHECK_HOOK, $id );
$in = $listed( $id );
$fresh( $id )->update_status( 'refunded' );
$ok( $in && ! $listed( $id ), '訂單退款：移出提醒' );

// 取號後訂單是「保留」（ATM、超商代碼），之後才付款。
$hold = static fn( int $id ) => $fresh( $id )->update_status( 'on-hold' );
$id   = $make();
$open( $id );
$hold( $id );
$pay( $id );
$issue( $id );
$ok( $due( $id ) > time(), '保留 → 已付款，付款後才擋下自動開票：排檢查' );
$id = $make();
$open( $id );
$hold( $id );
$issue( $id );
$ok( false === $due( $id ), '保留中擋過：還沒付款，不排檢查' );
$pay( $id );
$issue( $id );
$ok( $due( $id ) > time(), '保留中擋過 → 已付款：排檢查' );
$age( $id, PaymentInvoice::WAIT + 60 );
do_action( PaymentInvoice::CHECK_HOOK, $id );
$ok( $listed( $id ), '保留中擋過 → 已付款，滿一天沒通知：列入提醒' );
$id = $make();
$open( $id );
$hold( $id );
$issue( $id );
$notice( $id, '2', '' );
$ok( ! $listed( $id ), '保留中擋過，還沒付款就回失敗：不提醒' );
$pay( $id );
$ok( $listed( $id ), '保留中擋過、開立失敗 → 已付款：列入提醒' );
update_option( $review, array() );
$fresh( $id )->update_status( 'completed' );
$ok( ! $listed( $id ), '核對過之後改成已完成：不再列' );

// 沒擋過自動開票的不提醒。
$id = $make();
$open( $id );
$pay( $id );
$notice( $id, '2', '' );
$ok( ! $listed( $id ), '沒擋過自動開票：不提醒' );

// 已有有效發票時，失敗通知重送。
$id = $make();
$open( $id );
$pay( $id );
$notice( $id, '1' );
$notice( $id, '2', '' );
$n = $notes( $id );
$ok( ! $notice( $id, '2', '' ) && $n === $notes( $id ), '已有發票又重送失敗通知：備註只有一則' );

// PAYUNi 開了兩張。
$ok( $notice( $id, '1', 'PU22222222' ) && array( 'PU12345678' ) === $number( $id ), '第二張發票：訂單保留原本那張' );
$note = current( wc_get_order_notes( array( 'order_id' => $id, 'limit' => 1 ) ) )->content;
$text = $html();
$ok( str_contains( $note, 'PU22222222' ) && $listed( $id ) && (bool) preg_match( '/PU12345678, .+ PU22222222/', $text ), '第二張發票：寫進備註並列入提醒' );
$n = $notes( $id );
$ok( ! $notice( $id, '1', 'PU22222222' ) && $n === $notes( $id ), '第二張的通知重送：不重複' );
$notice( $id, '5', 'PU22222222' );
$ok( array( 'PU12345678' ) === $number( $id ) && ! $listed( $id ), '作廢第二張：原本那張仍有效，移出提醒' );
$ok( ! $notice( $id, '1', 'PU22222222' ) && array( 'PU12345678' ) === $number( $id ), '作廢後又到的第二張開立通知：不理會' );
$notice( $id, '5', 'PU44444444' );
$ok( ! $notice( $id, '1', 'PU44444444' ) && array( 'PU12345678' ) === $number( $id ) && ! $listed( $id ), '另一張先到作廢、後到開立：不當成多開' );
$notice( $id, '1', 'PU33333333' );
$notice( $id, '5' );
$ok( array( 'PU33333333' ) === $number( $id ) && ! $issue( $id ) && ! $listed( $id ), '改作廢原本那張：換成另一張，仍擋下其他服務' );
$ok( ! $notice( $id, '5' ) && array( 'PU33333333' ) === $number( $id ), '原本那張的作廢通知重送：不影響' );

// 放行後別家開好，PAYUNi 才開。
foreach ( array( 'PAYUNi 那張' => 'payuni', '別家那張' => 'ecpay' ) as $label => $void ) {
	$id = $make();
	$open( $id );
	$pay( $id );
	$age( $id, PaymentInvoice::WAIT + 60 );
	$issue( $id );
	$notice( $id, '1' );
	$text = $html();
	$note = current( wc_get_order_notes( array( 'order_id' => $id, 'limit' => 1 ) ) )->content;
	$both = static fn( string $s ): bool => str_contains( $s, 'EC12345678' ) && str_contains( $s, 'PU12345678' ) && str_contains( $s, InvoiceNumber::label( 'ecpay' ) );
	$ok( 2 === count( $number( $id ) ) && $listed( $id ) && $both( $text ) && $both( $note ), '別家開好後 PAYUNi 才開：備註和提醒都列出兩張' );
	if ( 'payuni' === $void ) {
		$notice( $id, '5' );
	} else {
		$order = $fresh( $id );
		$order->update_meta_data( Keys::ECPAY_INVOICE_INVALID_AT, '2026-12-23 10:00:00' );
		$order->save();
	}
	$ok( 1 === count( $number( $id ) ) && ! $listed( $id ), '作廢' . $label . '：移出提醒' );
}

// 擋下的訊息。
$id = $make();
$open( $id );
$before = PaymentInvoice::waiting_message( $fresh( $id ), 'ecpay' );
$pay( $id );
$ok( $before !== PaymentInvoice::waiting_message( $fresh( $id ), 'ecpay' ) && ( str_contains( $before, 'cancel the order' ) || str_contains( $before, '取消訂單' ) ), '還沒付款的訊息：寫出解法' );

// 免跳轉信用卡。
WC()->session = new WC_Session_Handler();
WC()->session->init();
$embed = static function ( int $id ) use ( $fresh, &$body ): array {
	$token = str_repeat( 'a', 64 );
	WC()->session->set(
		'moksafowo_payuni_embed',
		array(
			'token'        => $token,
			'expires'      => time() + 600,
			'agree'        => false,
			'credit_token' => '',
		)
	);
	$enc  = PayuniPayment::encrypt(
		array(
			'Status' => 'SUCCESS',
			'Token'  => $token,
		)
	);
	$body = array();
	Trade::process( $fresh( $id ), new Moksafowo\Modules\Payuni\Gateways\Credit(), $enc, PayuniPayment::hash_info( $enc ) );
	return (array) PayuniPayment::decrypt( (string) ( $body['EncryptInfo'] ?? '' ) );
};
$id   = $make();
$info = $embed( $id );
$ok( isset( $info['Token'], $info['CarrierType'], $info['InvBuyerName'] ) && ! $issue( $id ), '免跳轉：帶發票欄位，之後手動開擋下' );
$id = $make();
$issue( $id );
$info = $embed( $id );
$ok( isset( $info['Token'] ) && ! isset( $info['CarrierType'] ) && ! isset( $info['InvBuyerName'] ), '免跳轉：先開好發票的不帶發票欄位' );

// 店家改收現金，手動改成處理中。
$id = $make();
$open( $id );
$issue( $id );
$order = $fresh( $id );
$order->set_date_paid( time() );
$order->set_status( 'processing' );
$order->save();
$ok( ! $listed( $id ) && $issue( $id ), '手動改成已付款（PAYUNi 沒收到錢）：不擋，也不提醒' );

// 沒開 PAYUNi 發票設定。
PayuniPayment::$einvoice_enabled = false;

$id = $make();
$ok( ! $open( $id ) && $issue( $id ), '沒開 PAYUNi 發票設定：不帶開票，也不擋' );
PayuniPayment::$einvoice_enabled = $had;

foreach ( $ids as $id ) {
	as_unschedule_all_actions( PaymentInvoice::CHECK_HOOK, array( $id ) );
}
delete_option( $review );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
