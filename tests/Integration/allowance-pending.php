<?php
/**
 * 整合測試（wp eval-file）：綠界、光貿、ezPay、速買配開折讓時沒收到明確答覆。
 *
 * 1. 逾時、HTTP 500、內容讀不懂：記成待確認；再開折讓、作廢發票都不會送出請求。
 * 2. 對方明確拒絕（含 HTTP 4xx）：照一般失敗，不留待確認。
 * 3. 成功：進折讓清單，不留待確認。
 * 4. 店家選「已開立」：補進清單、扣掉可折讓金額、對應的退款記成完成；單號由對方編的要填單號。
 * 5. 店家選「沒開立」：解除，可以再開。
 *
 * 6. 成功卻沒回折讓單號（綠界、ezPay）：同樣留給店家補單號。
 * 7. 舊外掛開的綠界發票走自己的入口，規則相同。
 *
 * 不會真的連線，所有請求都由這裡回應。訂單帶 _moksafowo_test=yes。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\EcpayInvoice\Api\Helper as EcpayHelper;
use Moksafowo\Modules\EcpayInvoice\Operations\LegacyAllowance;
use Moksafowo\Modules\EcpayInvoice\Operations\LegacyInvalid;
use Moksafowo\Modules\OrderLookup\InvoiceOps;
use Moksafowo\Modules\Shared\Invoice\AllowanceGuard;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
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
$opts = array(
	'ecpay_invoice_sandbox_enabled'    => 'no',
	'ecpay_invoice_merchant_id'        => '1',
	'ecpay_invoice_hash_key'           => str_repeat( 'k', 16 ),
	'ecpay_invoice_hash_iv'            => str_repeat( 'i', 16 ),
	'amego_invoice_sandbox_enabled'    => 'no',
	'amego_invoice_invoice_id'         => '12345678',
	'amego_invoice_app_key'            => 'k',
	'ezpay_invoice_sandbox_enabled'    => 'no',
	'ezpay_invoice_merchant_id'        => '1',
	'ezpay_invoice_hash_key'           => str_repeat( 'k', 32 ),
	'ezpay_invoice_hash_iv'            => str_repeat( 'i', 16 ),
	'smilepay_invoice_sandbox_enabled' => 'no',
	'smilepay_invoice_grvc'            => 'G',
	'smilepay_invoice_verify_key'      => 'V',
);
foreach ( $opts as $name => $value ) {
	add_filter( "pre_option_moksafowo_{$name}", static fn() => $value );
}

$reply = null;
$sent  = 0;
add_filter(
	'pre_http_request',
	static function () use ( &$reply, &$sent ) {
		++$sent;
		if ( $reply instanceof WP_Error ) {
			return $reply;
		}
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => '',
			'response' => array(
				'code'    => $reply[0],
				'message' => '',
			),
			'body'     => $reply[1],
		);
	},
	PHP_INT_MAX
);

$ecpay = static fn( array $data ): string => wp_json_encode(
	array(
		'TransCode' => 1,
		'TransMsg'  => '',
		'Data'      => EcpayHelper::encrypt( wp_json_encode( $data ) ),
	)
);

// 發票號碼、開立時間、其他 meta；成功與拒絕的回應；單號是不是由對方編。
$providers = array(
	'ecpay'    => array(
		array(
			Keys::ECPAY_INVOICE_NUMBER    => 'AB12345678',
			Keys::ECPAY_INVOICE_ISSUED_AT => wp_date( 'Y-m-d H:i:s' ),
		),
		$ecpay(
			array(
				'RtnCode'     => 1,
				'RtnMsg'      => 'ok',
				'IA_Allow_No' => 'EC1',
			)
		),
		$ecpay(
			array(
				'RtnCode' => 2,
				'RtnMsg'  => 'no',
			)
		),
		true,
	),
	'amego'    => array(
		array(
			Keys::AMEGO_INVOICE_NUMBER    => 'AB12345678',
			Keys::AMEGO_INVOICE_ISSUED_AT => gmdate( 'Y-m-d H:i:s' ),
		),
		'{"code":0,"msg":""}',
		'{"code":4040171,"msg":"no"}',
		false,
	),
	'ezpay'    => array(
		array(
			Keys::EZPAY_INVOICE_NUMBER    => 'AB12345678',
			Keys::EZPAY_MERCHANT_ORDER_NO => 'M1',
		),
		'{"Status":"SUCCESS","Message":"ok","Result":"{\"AllowanceNo\":\"EZ1\"}"}',
		'{"Status":"INV20006","Message":"no","Result":""}',
		true,
	),
	'smilepay' => array(
		array(
			Keys::SMILEPAY_INVOICE_NUMBER => 'AB12345678',
			Keys::SMILEPAY_INVOICE_DATE   => wp_date( 'Y-m-d H:i:s' ),
		),
		'<?xml version="1.0" encoding="UTF-8"?><SmilePayEinvoice><Status>0</Status><Desc></Desc></SmilePayEinvoice>',
		'<?xml version="1.0" encoding="UTF-8"?><SmilePayEinvoice><Status>-10099</Status><Desc>no</Desc></SmilePayEinvoice>',
		false,
	),
);
$unclear   = array(
	'逾時'       => new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ),
	'HTTP 500' => array( 500, '' ),
	'讀不懂'      => array( 200, 'oops' ),
);

$classes = ( new ReflectionClass( InvoiceOps::class ) )->getMethod( 'providers' )->invoke( null );
$ids     = array();
$make    = static function ( string $provider, array $meta ) use ( &$ids ): int {
	$order = wc_create_order();
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->update_meta_data( Keys::INVOICE_PROVIDER, $provider );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->set_total( 1000 );
	$order->set_status( 'completed' );
	$order->save();
	$ids[] = $order->get_id();
	return $order->get_id();
};
$fresh   = static function ( int $id ) {
	wp_cache_flush();
	return wc_get_order( $id );
};
$issue   = static fn( string $provider, int $id, int $amount, int $refund = 0 ): array => AllowanceGuard::run( $fresh( $id ), $provider, $amount, array( $classes[ $provider ][4], 'run' ), $refund );
$void    = static fn( string $provider, int $id ): array => (array) call_user_func( array( $classes[ $provider ][1], 'run' ), $fresh( $id ), 'test' );

foreach ( $providers as $provider => [ $meta, $good, $bad, $needs_no ] ) {
	foreach ( $unclear as $name => $answer ) {
		$id     = $make( $provider, $meta );
		$reply  = $answer;
		$sent   = 0;
		$result = $issue( $provider, $id, 300 );
		$ok( empty( $result['ok'] ) && 1 === $sent && array() !== PendingAllowance::get( $fresh( $id ), $provider ), "{$provider} {$name}：記成待確認" );
	}

	$reply = array( 200, $good );
	$again = $issue( $provider, $id, 300 );
	$gone  = $void( $provider, $id );
	$ok( empty( $again['ok'] ) && empty( $gone['ok'] ) && 1 === $sent, "{$provider} 待確認時：再開折讓、作廢發票都沒送出" );

	// 已開立。
	$row    = PendingAllowance::get( $fresh( $id ), $provider );
	$result = PendingAllowance::resolve( $fresh( $id ), $provider, 'issued', 'other', 'NO1' );
	$ok( empty( $result['ok'] ) && array() !== PendingAllowance::get( $fresh( $id ), $provider ), "{$provider} 不是畫面上那一筆：不處理" );
	if ( $needs_no ) {
		$result = PendingAllowance::resolve( $fresh( $id ), $provider, 'issued', (string) ( $row['ref'] ?? '' ), '' );
		$ok( empty( $result['ok'] ) && array() !== PendingAllowance::get( $fresh( $id ), $provider ), "{$provider} 已開立但沒填單號：不處理" );
	}
	$result = PendingAllowance::resolve( $fresh( $id ), $provider, 'issued', (string) ( $row['ref'] ?? '' ), 'NO1' );
	$no     = $needs_no ? 'NO1' : (string) ( $row['no'] ?? '' );
	$ok( ! empty( $result['ok'] ) && array() === PendingAllowance::get( $fresh( $id ), $provider ) && AllowanceGuard::is_recorded( $fresh( $id ), $provider, $no ) && 700 === AllowanceGuard::remaining( $fresh( $id ), $provider ), "{$provider} 已開立：補進清單，剩 700 可折讓" );

	// 沒開立之後再開成功。
	$id    = $make( $provider, $meta );
	$reply = $unclear['逾時'];
	$issue( $provider, $id, 300 );
	$row    = PendingAllowance::get( $fresh( $id ), $provider );
	$result = PendingAllowance::resolve( $fresh( $id ), $provider, 'not_issued', (string) ( $row['ref'] ?? '' ) );
	$ok( ! empty( $result['ok'] ) && 1000 === AllowanceGuard::remaining( $fresh( $id ), $provider ), "{$provider} 沒開立：解除" );
	$reply  = array( 200, $good );
	$result = $issue( $provider, $id, 300 );
	$ok( ! empty( $result['ok'] ) && array() === PendingAllowance::get( $fresh( $id ), $provider ) && 700 === AllowanceGuard::remaining( $fresh( $id ), $provider ), "{$provider} 成功：進清單，不留待確認" );

	// 明確拒絕。
	foreach ( array( '拒絕' => array( 200, $bad ), 'HTTP 403' => array( 403, '' ) ) as $name => $answer ) {
		$id     = $make( $provider, $meta );
		$reply  = $answer;
		$result = $issue( $provider, $id, 300 );
		$ok( empty( $result['ok'] ) && array() === PendingAllowance::get( $fresh( $id ), $provider ) && 1000 === AllowanceGuard::remaining( $fresh( $id ), $provider ), "{$provider} {$name}：一般失敗，不留待確認" );
	}

	// 退款連動。
	$id     = $make( $provider, $meta );
	$refund = wc_create_refund(
		array(
			'order_id' => $id,
			'amount'   => 300,
		)
	);
	$refund->update_meta_data( Keys::REFUND_INVOICE_STATE, 'failed' );
	$refund->save();
	$reply = $unclear['逾時'];
	$issue( $provider, $id, 300, $refund->get_id() );
	$row = PendingAllowance::get( $fresh( $id ), $provider );
	PendingAllowance::resolve( $fresh( $id ), $provider, 'issued', (string) ( $row['ref'] ?? '' ), 'NO1' );
	$ok( 'done' === $fresh( $refund->get_id() )->get_meta( Keys::REFUND_INVOICE_STATE ), "{$provider} 退款的折讓確認已開立：退款記成完成" );
}

// 成功卻沒回單號。
foreach ( array( 'ecpay' => $ecpay( array( 'RtnCode' => 1 ) ), 'ezpay' => '{"Status":"SUCCESS","Message":"ok","Result":"{}"}' ) as $provider => $body ) {
	$id    = $make( $provider, $providers[ $provider ][0] );
	$reply = array( 200, $body );
	$issue( $provider, $id, 300 );
	$ok( array() !== PendingAllowance::get( $fresh( $id ), $provider ) && 1000 === AllowanceGuard::remaining( $fresh( $id ), $provider ), "{$provider} 成功卻沒回單號：等店家補" );
}

// 舊外掛開的綠界發票。
$old    = array(
	'_wooecpay_invoice_no'   => 'AB12345678',
	'_wooecpay_invoice_date' => wp_date( 'Y-m-d' ),
);
$old_no = $ecpay( array( 'RtnCode' => 1 ) );
foreach ( $unclear + array( '沒回單號' => array( 200, $old_no ) ) as $name => $answer ) {
	$id     = $make( '', $old );
	$reply  = $answer;
	$sent   = 0;
	$result = LegacyAllowance::run( $fresh( $id ), 300 );
	$ok( empty( $result['ok'] ) && 1 === $sent && array() !== PendingAllowance::get( $fresh( $id ), 'legacy' ), "舊發票 {$name}：記成待確認" );
}
$reply = array( 200, $providers['ecpay'][1] );
$again = LegacyAllowance::run( $fresh( $id ), 300 );
$gone  = LegacyInvalid::run( $fresh( $id ), 'test' );
$ok( empty( $again['ok'] ) && empty( $gone['ok'] ) && 1 === $sent, '舊發票 待確認時：再開折讓、作廢發票都沒送出' );
$row = PendingAllowance::get( $fresh( $id ), 'legacy' );
PendingAllowance::resolve( $fresh( $id ), 'legacy', 'issued', (string) ( $row['ref'] ?? '' ), 'NO1' );
$ok( array() === PendingAllowance::get( $fresh( $id ), 'legacy' ) && 300 === LegacyAllowance::open_total( $fresh( $id ) ), '舊發票 已開立：補進清單' );
$id     = $make( '', $old );
$result = LegacyAllowance::run( $fresh( $id ), 300 );
$ok( ! empty( $result['ok'] ) && array() === PendingAllowance::get( $fresh( $id ), 'legacy' ) && 300 === LegacyAllowance::open_total( $fresh( $id ) ), '舊發票 成功：進清單，不留待確認' );
$id    = $make( '', $old );
$reply = array( 200, $providers['ecpay'][2] );
LegacyAllowance::run( $fresh( $id ), 300 );
$ok( array() === PendingAllowance::get( $fresh( $id ), 'legacy' ) && 0 === LegacyAllowance::open_total( $fresh( $id ) ), '舊發票 拒絕：一般失敗，不留待確認' );

WP_CLI::log( '測試單 #' . implode( '、#', $ids ) . '（帶 _moksafowo_test）' );
if ( $fail > 0 ) {
	WP_CLI::error( "{$fail} 項失敗" );
}
WP_CLI::success( '全部通過' );
