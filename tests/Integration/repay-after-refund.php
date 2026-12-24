<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：PayNow、PChomePay、速買配退款後重付、保留等核對時收到別筆通知，真的打到付款通知網址。
 *
 * 金流設定、查單回應、信件由暫時放進 mu-plugins 的檔案處理，不改網站設定，不連金流商，跑完刪除。
 * 容器裡用環境變數 MOKSAFOWO_TEST_HOST 指定網站的內部主機名稱（預設 wp）。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\Smilepay\Api\Helper as Smilepay;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
}

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

define( 'MOKSAFOWO_TEST_REPAY', true );
$stub = WPMU_PLUGIN_DIR . '/moksafowo-test-repay.php';
file_put_contents(
	$stub,
	<<<'PHP'
<?php
if ( isset( $_SERVER['HTTP_X_MOKSAFOWO_TEST_REPAY'] ) || defined( 'MOKSAFOWO_TEST_REPAY' ) ) {
	foreach ( array( 'paynow', 'pchomepay', 'smilepay' ) as $module ) {
		add_filter( 'pre_option_moksafowo_' . $module . '_enabled', static fn() => 'yes' );
		add_filter( 'pre_option_moksafowo_' . $module . '_sandbox_enabled', static fn() => 'no' );
	}
	add_filter( 'pre_option_moksafowo_smilepay_mid', static fn() => '1234' );
	add_filter( 'pre_option_moksafowo_paynow_web_no', static fn() => 'LOCALTEST' );
	add_filter( 'pre_option_moksafowo_paynow_trade_password', static fn() => 'LOCALTEST' );
	add_filter( 'pre_option_moksafowo_pchomepay_app_id', static fn() => 'LOCALTEST' );
	add_filter( 'pre_option_moksafowo_pchomepay_secret', static fn() => 'LOCALTEST' );
	add_filter( 'moksafowo_pchomepay_notify_ips', static fn() => array( sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '' ) ) );
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) {
			if ( ! str_contains( $url, 'pchomepay.com.tw' ) ) {
				return $pre;
			}
			// 查單回應：狀態由通知的自訂標頭指定，等於支付連當下的狀態。
			$body = str_contains( $url, '/token' )
				? array( 'token' => 'test', 'expired_in' => 600, 'expired_timestamp' => time() + 600 )
				: array( 'status' => $_SERVER['HTTP_X_MOKSAFOWO_STATE'] ?? 'S', 'trade_amount' => 100, 'pay_type' => 'CARD' );
			return array(
				'headers'  => array(),
				'cookies'  => array(),
				'filename' => null,
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'body'     => (string) wp_json_encode( $body ),
			);
		},
		99999,
		3
	);
	add_filter(
		'pre_wp_mail',
		static function ( $pre, $atts ) {
			if ( preg_match( '/#(\d+)/', (string) $atts['subject'], $m ) && preg_match( '/核對|重複扣款|check the payment|charged twice/', (string) $atts['subject'] ) ) {
				add_option( 'moksafowo_test_repay_mail_' . $m[1] . '_' . wp_rand(), $atts['subject'], '', false );
			}
			return true;
		},
		10,
		2
	);
}
PHP
);
register_shutdown_function(
	static function () use ( $stub ): void {
		global $wpdb;
		if ( file_exists( $stub ) ) {
			unlink( $stub );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafowo_test_repay_mail_' ) . '%' ) );
	}
);
require $stub;

$host  = getenv( 'MOKSAFOWO_TEST_HOST' );
$host  = 'http://' . ( $host ? $host : 'wp' );
$head  = array(
	'Host'                   => 'localhost:' . wp_parse_url( home_url(), PHP_URL_PORT ),
	'X-Moksafowo-Test-Repay' => '1',
);
$send  = static fn( array $request ) => WpOrg\Requests\Requests::request_multiple(
	array( $request ),
	array(
		'timeout'          => 60,
		'follow_redirects' => false,
	)
)[0];
$fresh = static function ( int $id ): WC_Order {
	wp_cache_flush();
	return wc_get_order( $id );
};

/*
 * 每家：gateway 付款方式、issue 重付取號後訂單上的樣子（回傳這次的交易編號）、notify 產生通知。
 * $state：paid 付款成功、failed 失敗、code 取號、error 支付連的失敗通知（failed 是逾期）。
 */
$drivers = array(
	'PayNow'    => array(
		'gateway' => 'moksafowo_paynow_atm',
		'issue'   => static function ( WC_Order $order, int $n ): string {
			$order->update_meta_data( Keys::PAYNOW_ORDER_NO, $order->get_id() . 'R' . $n );
			$order->update_status( 'on-hold' );
			return 'BS' . $order->get_id() . $n;
		},
		'notify'  => static function ( WC_Order $order, string $txn, string $state, string $amount = '100' ) use ( $host, $head ): array {
			$no   = $order->get_id() . 'R' . substr( $txn, -1 );
			$tran = 'paid' === $state ? 'S' : 'F';
			$sign = array( 'LOCALTEST', $no, $amount, 'LOCALTEST' );
			if ( 'paid' === $state ) {
				$sign[] = $tran;
			}
			return array(
				'url'     => $host . '/?wc-api=moksafowo_paynow_payment',
				'type'    => 'POST',
				'headers' => $head,
				'data'    => array(
					'OrderNo'    => $no,
					'TotalPrice' => $amount,
					'PayType'    => '03',
					'TranStatus' => $tran,
					'BuysafeNo'  => $txn,
					'ErrDesc'    => 'failed' === $state ? 'test' : '',
					'ATMNo'      => 'code' === $state ? '99900001111' : '',
					'PassCode'   => Moksafowo\Modules\Paynow\Api\Signature::make( ...$sign ),
				),
			);
		},
	),
	'PChomePay' => array(
		'gateway' => 'moksafowo_pchomepay_atm',
		'issue'   => static function ( WC_Order $order, int $n ): string {
			$no = 1 === $n ? (string) $order->get_id() : $order->get_id() . 'T' . $n;
			$order->update_meta_data( Keys::PCHOMEPAY_ORDER_ID, $no );
			$order->update_status( 'on-hold' );
			return $no;
		},
		'notify'  => static fn( WC_Order $order, string $txn, string $state ): array => array(
			'url'     => $host . '/?wc-api=moksafowo_pchomepay_payment',
			'type'    => 'POST',
			'headers' => $head + array( 'X-Moksafowo-State' => 'paid' === $state ? 'S' : 'F' ),
			'data'    => array(
				'notify_type'    => array( 'paid' => 'order_confirm', 'failed' => 'order_expired', 'error' => 'order_failed', 'code' => 'order_audit' )[ $state ],
				'notify_message' => (string) wp_json_encode( array( 'order_id' => $txn ) ),
			),
		),
	),
	'SmilePay'  => array(
		'gateway' => 'moksafowo_smilepay_atm',
		'issue'   => static function ( WC_Order $order, int $n ): string {
			$no = 'SP' . $order->get_id() . $n;
			$order->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' );
			$order->update_meta_data( Keys::SMILEPAY_PAY_SMILEPAY_NO, $no );
			$order->update_status( 'on-hold' );
			return $no;
		},
		// 取號式付款沒有失敗通知。
		'notify'  => static fn( WC_Order $order, string $txn, string $state, string $amount = '100', string $signed = '100' ): array => array(
			'url'     => Smilepay::keyed_roturl( $host . '/?wc-api=moksafowo_smilepay_roturl', $order ),
			'type'    => 'POST',
			'headers' => $head,
			'data'    => array(
				'Classif'      => 'B',
				'Data_id'      => $order->get_id(),
				'Amount'       => $amount,
				'Smseid'       => $txn,
				'Mid_smilepay' => Smilepay::calc_mid_smilepay( '1234', $signed, $txn ),
				'Process_date' => '2026/12/23',
				'Process_time' => '10:00:00',
			),
		),
	),
);

$ids   = array();
$mails = static function ( int $id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafowo_test_repay_mail_' . $id . '_' ) . '%' ) );
};
$now   = static fn( int $id ): string => implode( ' ', array( $fresh( $id )->get_status(), $fresh( $id )->get_transaction_id(), $mails( $id ) ) );
$notes = static fn( int $id ): int => count( wc_get_order_notes( array( 'order_id' => $id ) ) );

foreach ( $drivers as $name => $it ) {
	foreach ( array( '付款', '取消後才收到' ) as $how ) {
		$order = wc_create_order();
		$order->update_meta_data( '_moksafowo_test', 'yes' );
		$order->set_payment_method( $it['gateway'] );
		$order->set_total( 100 );
		$order->save();
		$id    = $order->get_id();
		$ids[] = $id;
		$say   = "{$name} {$how}";
		$call  = static fn( string $txn, string $state = 'paid' ) => $send( $it['notify']( $fresh( $id ), $txn, $state ) );

		$t1 = $it['issue']( $fresh( $id ), 1 );
		if ( '付款' !== $how ) {
			$fresh( $id )->update_status( 'cancelled' );
		}
		$call( $t1 );
		$call( $t1 );
		$want = ( '付款' === $how ? 'completed' : 'on-hold' ) . " {$t1} 0";
		$ok( $want === $now( $id ), "{$say}：第一筆成功又重送，只記一次 " . $now( $id ) );

		$fresh( $id );
		wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 100,
			)
		);
		$fresh( $id )->update_status( 'pending' );
		$n = $notes( $id );
		$call( $t1 );
		if ( 'SmilePay' !== $name ) {
			$call( $t1, 'failed' );
		}
		$ok( "pending {$t1} 0" === $now( $id ) && $n === $notes( $id ), "{$say}→退款→待付款：第一筆又來，訂單和備註都不動 " . $now( $id ) );

		$t2 = $it['issue']( $fresh( $id ), 2 );
		$n  = $notes( $id );
		$call( $t1 );
		$ok( "on-hold {$t1} 0" === $now( $id ) && $n === $notes( $id ), "{$say}→退款→取號：第一筆又來，訂單和備註都不動 " . $now( $id ) );
		$call( $t2 );
		$ok( "completed {$t2} 0" === $now( $id ), "{$say}→退款→取號→繳費：正常入帳 " . $now( $id ) );
		$n = $notes( $id );
		$call( $t1 );
		$call( $t2 );
		$ok( "completed {$t2} 0" === $now( $id ) && $n === $notes( $id ), "{$say}→重付後兩筆都重送：不動，不提醒 " . $now( $id ) );
		if ( 'SmilePay' !== $name ) {
			$call( substr( $t2, 0, -1 ) . '3' );
			$ok( "completed {$t2} 1" === $now( $id ), "{$say}→重付後真的又收到第三筆：備註加信 " . $now( $id ) );
		}
	}
}

// 已收到第一筆、保留等店家核對時，別筆的通知：訂單、交易編號、退款用的編號都不變；別筆真的付款要提醒。
$new  = static function ( string $gateway ) use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_payment_method( $gateway );
	$order->set_total( 100 );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$refs = array(
	'PayNow'    => Keys::PAYNOW_BUYSAFE_NO,
	'PChomePay' => Keys::PCHOMEPAY_ORDER_ID,
);
foreach ( $refs as $name => $ref ) {
	$it = $drivers[ $name ];
	foreach ( 'PayNow' === $name ? array( '取消後才收到', '金額不符' ) : array( '取消後才收到' ) as $how ) {
		foreach ( 'PayNow' === $name ? array( 'failed', 'code' ) : array( 'failed', 'error', 'code' ) as $state ) {
			$id   = $new( $it['gateway'] );
			$t1   = $it['issue']( $fresh( $id ), 1 );
			$t2   = $it['issue']( $fresh( $id ), 2 );
			$call = static fn( string $txn, string $state, string ...$more ) => $send( $it['notify']( $fresh( $id ), $txn, $state, ...$more ) );
			if ( '取消後才收到' === $how ) {
				$fresh( $id )->update_status( 'cancelled' );
				$call( $t1, 'paid' );
			} else {
				$call( $t1, 'paid', '80' );
			}
			$held = static fn(): bool => 'on-hold' === $fresh( $id )->get_status() && $t1 === $fresh( $id )->get_transaction_id()
				&& $t1 === (string) $fresh( $id )->get_meta( $ref ) && 'yes' === $fresh( $id )->get_meta( Keys::PAID_AFTER_CANCEL );
			$see  = static fn(): string => $now( $id ) . ' 退款編號 ' . $fresh( $id )->get_meta( $ref ) . ' 標記 ' . $fresh( $id )->get_meta( Keys::PAID_AFTER_CANCEL );
			$ok( $held(), "{$name} {$how}：保留，記著第一筆 " . $see() );
			$call( $t2, $state );
			$ok( $held() && 0 === $mails( $id ), "{$name} {$how}，第二筆 {$state} 通知：訂單不動 " . $see() );
			$call( $t2, 'paid' );
			$call( $t2, 'paid' );
			$ok( $held() && 1 === $mails( $id ), "{$name} {$how}，第二筆 {$state} 之後真的付款：保留第一筆，提醒一次 " . $see() );
		}
	}
}
// 重新結帳取了新編號，顧客付的是前一筆：退款要用付款那筆。
$it = $drivers['PChomePay'];
$id = $new( $it['gateway'] );
$t1 = $it['issue']( $fresh( $id ), 1 );
$it['issue']( $fresh( $id ), 2 );
$send( $it['notify']( $fresh( $id ), $t1, 'paid' ) );
$ok( "completed {$t1} 0" === $now( $id ) && $t1 === (string) $fresh( $id )->get_meta( Keys::PCHOMEPAY_ORDER_ID ), 'PChomePay 重新結帳後付了前一筆：退款編號是付款那筆 ' . $now( $id ) . ' ' . $fresh( $id )->get_meta( Keys::PCHOMEPAY_ORDER_ID ) );

// 速買配刷卡：結果無法驗證，一律保留；第一張卡授權後，第二張卡的結果不能蓋掉第一筆。
$card = static function ( int $id, string $txn, bool $good, string $amount = '100', string $signed = '100' ) use ( $host, $head, $fresh, $send ): void {
	$send(
		array(
			'url'     => Smilepay::keyed_roturl( $host . '/?wc-api=moksafowo_smilepay_credit_roturl', $fresh( $id ), 'credit' ),
			'type'    => 'POST',
			'headers' => $head,
			'data'    => array(
				'Classif'      => 'A',
				'Response_id'  => $good ? '1' : '0',
				'Data_id'      => $id,
				'Amount'       => $amount,
				'Smseid'       => $txn,
				'Errdesc'      => $good ? '' : 'test',
				'Mid_smilepay' => Smilepay::calc_mid_smilepay( '1234', $signed, $txn ),
				'Process_date' => '2026/12/23',
				'Process_time' => '10:00:00',
			),
		)
	);
};
foreach ( array( '刷卡授權', '取消後才收到' ) as $how ) {
	foreach ( array( '授權失敗', '授權成功', '授權成功但金額不符' ) as $what ) {
		$id = $new( 'moksafowo_smilepay_credit' );
		$order = $fresh( $id );
		$order->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' );
		$order->save();
		$t1 = 'SC' . $id . '1';
		$t2 = 'SC' . $id . '2';
		if ( '刷卡授權' === $how ) {
			$card( $id, $t1, true );
		} else {
			$order = $fresh( $id );
			$order->update_meta_data( Keys::SMILEPAY_PAY_SMILEPAY_NO, $t1 );
			$order->update_status( 'cancelled' );
			Moksafowo\Modules\Shared\Gateways\PaidOrder::complete( $fresh( $id ), $t1 );
			Moksafowo\Modules\Shared\Gateways\PaidOrder::let_go( $fresh( $id ) );
		}
		$held = static fn(): bool => 'on-hold' === $fresh( $id )->get_status() && $t1 === $fresh( $id )->get_transaction_id() && $t1 === (string) $fresh( $id )->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO );
		$ok( $held(), "SmilePay {$how}：保留，記著第一筆 " . $now( $id ) );
		$card( $id, $t2, '授權失敗' !== $what, '授權成功但金額不符' === $what ? '80' : '100' );
		$card( $id, $t2, '授權失敗' !== $what, '授權成功但金額不符' === $what ? '80' : '100' );
		$want = '授權失敗' === $what ? 0 : 1;
		$ok( $held() && $want === $mails( $id ), "SmilePay {$how}後，另一張卡{$what}：保留第一筆，提醒 {$want} 次 " . $now( $id ) );
	}
}
$id    = $new( 'moksafowo_smilepay_credit' );
$order = $fresh( $id );
$order->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' );
$order->save();
$card( $id, 'SC' . $id . '1', false );
$ok( 'failed' === $fresh( $id )->get_status(), 'SmilePay 第一次刷卡失敗：照常改成失敗 ' . $now( $id ) );
$card( $id, 'SC' . $id . '2', true );
$ok( "on-hold SC{$id}2 0" === $now( $id ), 'SmilePay 失敗後換卡授權：照常轉保留 ' . $now( $id ) );

// 速買配代碼繳費金額不符而保留後，又收到金額正確的另一筆：不能直接付清，要提醒。
foreach ( array( '付的是前一次取的號' => 2, '付的是目前的號' => 1 ) as $how => $issued ) {
	$it = $drivers['SmilePay'];
	$id = $new( $it['gateway'] );
	$t1 = $it['issue']( $fresh( $id ), 1 );
	if ( 2 === $issued ) {
		$it['issue']( $fresh( $id ), 2 );
	}
	$call = static fn( string $txn, string $amount = '100' ) => $send( $it['notify']( $fresh( $id ), $txn, 'paid', $amount ) );
	$call( $t1, '80' );
	$n = $notes( $id );
	$call( $t1, '80' );
	$ok( "on-hold {$t1} 0" === $now( $id ) && $n === $notes( $id ), "SmilePay 金額不符（{$how}）：保留並記著這筆，重送不動 " . $now( $id ) );
	$t2 = $it['issue']( $fresh( $id ), 2 );
	$call( $t2 );
	$call( $t2 );
	$ok( "on-hold {$t1} 1" === $now( $id ), "SmilePay 金額不符（{$how}）後，第二筆金額正確：保留第一筆，提醒一次 " . $now( $id ) );
	$fresh( $id )->update_status( 'processing' );
	$call( $t2 );
	$ok( "processing {$t1} 1" === $now( $id ), "SmilePay 店家核對後改處理中，第二筆又重送：不動，不再提醒 " . $now( $id ) );
}
// 金額正確，但付的是前一次取的號：保留並記著這筆，目前的號又付了要提醒。
$it   = $drivers['SmilePay'];
$id   = $new( $it['gateway'] );
$t1   = $it['issue']( $fresh( $id ), 1 );
$t2   = $it['issue']( $fresh( $id ), 2 );
$call = static fn( string $txn ) => $send( $it['notify']( $fresh( $id ), $txn, 'paid' ) );
$n    = $notes( $id );
$call( $t1 );
$call( $t1 );
$ok( "on-hold {$t1} 0" === $now( $id ) && $n + 1 === $notes( $id ), 'SmilePay 付了前一次取的號：保留並記著這筆，備註一則 ' . $now( $id ) );
$call( $t2 );
$ok( "on-hold {$t1} 1" === $now( $id ), 'SmilePay 之後目前的號也付了：保留第一筆，提醒一次 ' . $now( $id ) );

// 驗證碼用實際繳的金額算：有專屬 key 才接受，而且只能轉保留，不能付清。
$it   = $drivers['SmilePay'];
$id   = $new( $it['gateway'] );
$t1   = $it['issue']( $fresh( $id ), 1 );
$call = static fn( int $id, string $txn, string $amount, string $signed ) => $send( $it['notify']( $fresh( $id ), $txn, 'paid', $amount, $signed ) );
$call( $id, $t1, '80', '80' );
$ok( "on-hold {$t1} 0" === $now( $id ) && ! $fresh( $id )->get_date_paid() && '' === (string) $fresh( $id )->get_meta( Keys::SMILEPAY_MID_FAILS ), 'SmilePay 驗證碼照通知金額算（80，訂單 100）：保留並記著這筆，沒有付清 ' . $now( $id ) );
$t2 = $it['issue']( $fresh( $id ), 2 );
$call( $id, $t2, '100', '100' );
$ok( "on-hold {$t1} 1" === $now( $id ), 'SmilePay 之後另一筆金額正確：保留第一筆，提醒一次 ' . $now( $id ) );
foreach ( array( '通知寫 100、驗證碼照 80 算' => array( '100', '80' ), '通知寫 80、驗證碼照 70 算' => array( '80', '70' ) ) as $how => $pair ) {
	$id = $new( $it['gateway'] );
	$t1 = $it['issue']( $fresh( $id ), 1 );
	$call( $id, $t1, ...$pair );
	$ok( 'on-hold  0' === $now( $id ) && '1' === (string) $fresh( $id )->get_meta( Keys::SMILEPAY_MID_FAILS ), "SmilePay {$how}：拒絕，記一次失敗 " . $now( $id ) );
}
$id    = $new( $it['gateway'] );
$t1    = $it['issue']( $fresh( $id ), 1 );
$order = $fresh( $id );
$order->delete_meta_data( Keys::SMILEPAY_CALLBACK_KEYED );
$order->save();
$call( $id, $t1, '80', '80' );
$ok( 'on-hold  0' === $now( $id ) && '1' === (string) $fresh( $id )->get_meta( Keys::SMILEPAY_MID_FAILS ), 'SmilePay 沒有 key 的單，驗證碼照通知金額算：拒絕，記一次失敗 ' . $now( $id ) );
delete_transient( 'moksafowo_smilepay_mid_fails' );
$id    = $new( 'moksafowo_smilepay_credit' );
$order = $fresh( $id );
$order->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' );
$order->save();
$card( $id, 'SC' . $id . '1', true, '80', '80' );
$ok( 'pending  0' === $now( $id ) && '1' === (string) $fresh( $id )->get_meta( Keys::SMILEPAY_MID_FAILS ), 'SmilePay 刷卡結果的驗證碼照通知金額算：拒絕，訂單不動 ' . $now( $id ) );

// 沒有專屬 key 的單，對不上取號紀錄的追蹤碼無法確認真假：只保留，不記成收過。
$it    = $drivers['SmilePay'];
$id    = $new( $it['gateway'] );
$t2    = $it['issue']( $fresh( $id ), 2 );
$order = $fresh( $id );
$order->delete_meta_data( Keys::SMILEPAY_CALLBACK_KEYED );
$order->save();
$send( $it['notify']( $fresh( $id ), 'SPGUESS', 'paid', '80' ) );
$held = 'on-hold  0' === $now( $id );
$send( $it['notify']( $fresh( $id ), $t2, 'paid' ) );
$ok( $held && "completed {$t2} 0" === $now( $id ), 'SmilePay 沒有 key 的單，來路不明的金額不符通知：真的那筆仍正常入帳 ' . $now( $id ) );

// 速買配刷卡單已付款，另一張卡又授權：只寫一次備註請店家核對，訂單、退款用的編號、核對清單都不動。
$id    = $new( 'moksafowo_smilepay_credit' );
$order = $fresh( $id );
$order->update_meta_data( Keys::SMILEPAY_CALLBACK_KEYED, 'yes' );
$order->save();
$t1 = 'SC' . $id . '1';
$t2 = 'SC' . $id . '2';
$card( $id, $t1, true );
$fresh( $id )->update_status( 'processing' );
$n = $notes( $id );
$card( $id, $t1, true );
$ok( "processing {$t1} 0" === $now( $id ) && $n === $notes( $id ), 'SmilePay 刷卡單核對後，同一筆又導回：不動，不寫備註 ' . $now( $id ) );
$card( $id, $t2, true );
$card( $id, $t2, true );
$card( $id, 'SC' . $id . '3', true );
$same = "processing {$t1} 0" === $now( $id ) && $t1 === (string) $fresh( $id )->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO );
$ok( $same && $n + 1 === $notes( $id ), 'SmilePay 刷卡單已付款，另一張卡又授權：訂單不動，只寫一次備註 ' . $now( $id ) . ' 多 ' . ( $notes( $id ) - $n ) . ' 則' );
$ok( ! isset( get_option( Moksafowo\Modules\Shared\Gateways\PaymentReview::OPTION, array() )[ $id ] ), 'SmilePay 無法驗證的結果：不列入核對清單' );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( $fail . ' 項失敗' );
}
WP_CLI::success( '全部通過' );
