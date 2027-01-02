<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：同一張訂單不會開出兩張發票，作廢不會作廢到別張。
 *
 * 五家各測：開票成功但沒收到答覆後再開、真的沒開成後再開、明確被退後再開、對方已作廢。另測光貿的延遲作廢。
 * 用假的發票商回應，不連出去。結束時刪除測試訂單。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\AmegoInvoice\Operations\Invalid as AmegoInvalid;
use Moksafowo\Modules\EcpayInvoice\Api\Helper as Ecpay;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
}
$fail = 0;
$ok   = static function ( bool $pass, string $label, $detail = '' ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
		return;
	}
	++$fail;
	WP_CLI::warning( 'NG  ' . $label . ' ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
};
add_filter( 'pre_wp_mail', '__return_true' );
$k32 = str_repeat( 'k', 32 );
$i16 = str_repeat( 'i', 16 );
foreach ( array( '', 'sandbox_' ) as $mode ) {
	foreach ( array(
		"ecpay_invoice_{$mode}merchant_id"   => '2000132',
		"ecpay_invoice_{$mode}hash_key"      => Ecpay::SANDBOX_HASH_KEY,
		"ecpay_invoice_{$mode}hash_iv"       => Ecpay::SANDBOX_HASH_IV,
		"ezpay_invoice_{$mode}merchant_id"   => '3000000',
		"ezpay_invoice_{$mode}hash_key"      => $k32,
		"ezpay_invoice_{$mode}hash_iv"       => $i16,
		"paynow_invoice_{$mode}mem_cid"      => 'test',
		"paynow_invoice_{$mode}mem_password" => 'test',
		"amego_invoice_{$mode}invoice_id"    => '12345678',
		"amego_invoice_{$mode}app_key"       => 'test',
	) as $name => $value ) {
		add_filter( 'pre_option_moksafowo_' . $name, static fn() => $value );
	}
}

// 訂單頁才會掛的動作、沒啟用光貿時的重試，指令列要自己掛。
if ( class_exists( 'Moksafowo\\Modules\\Shared\\Invoice\\PendingIssue' ) ) {
	\Moksafowo\Modules\Shared\Invoice\PendingIssue::init();
}
if ( ! has_action( AmegoInvalid::RETRY_HOOK ) ) {
	add_action( AmegoInvalid::RETRY_HOOK, array( AmegoInvalid::class, 'retry' ), 10, 4 );
}

/*
 * 假的發票商。$mode：ok 正常、lost 有開成但沒回應、down 沒開成也沒回應、reject 明確退件。
 * $book 是已開立的發票 [ 編號 => [ 號碼, 是否作廢 ] ]；同編號第二次一律退件（速買配、PayNow 不擋）。
 */
$mode   = 'ok';
$book   = array();
$issued = 0;
$wrap   = static fn( string $body, int $code = 200 ): array => array(
	'headers'  => array(),
	'body'     => $body,
	'response' => array( 'code' => $code, 'message' => '' ),
	'cookies'  => array(),
	'filename' => null,
);
$issue  = static function ( string $no, bool $dedupe ) use ( &$mode, &$book, &$issued ) {
	if ( 'down' === $mode ) {
		return new WP_Error( 'http_request_failed', 'timed out' );
	}
	if ( 'reject' === $mode || ( $dedupe && isset( $book[ $no ] ) ) ) {
		return '';
	}
	++$issued;
	$number      = 'AB' . str_pad( (string) ( 10000000 + $issued ), 8, '0' );
	$book[ $no ] = array( $number, false );
	return 'lost' === $mode ? new WP_Error( 'http_request_failed', 'timed out' ) : $number;
};
$by_number = static function ( string $number ) use ( &$book ): ?array {
	foreach ( $book as $row ) {
		if ( $row[0] === $number ) {
			return $row;
		}
	}
	return null;
};
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $issue, $wrap, $by_number, &$book, $k32, $i16 ) {
		$body = $args['body'] ?? '';
		if ( str_contains( $url, 'einvoice' ) && str_contains( $url, 'ecpay' ) ) {
			$data = json_decode( Ecpay::decrypt( json_decode( $body, true )['Data'] ), true );
			$send = static fn( array $d ) => $wrap( wp_json_encode( array( 'TransCode' => 1, 'Data' => Ecpay::encrypt( wp_json_encode( $d ) ) ) ) );
			if ( str_ends_with( $url, '/Issue' ) ) {
				$r = $issue( $data['RelateNumber'], true );
				return is_wp_error( $r ) ? $r : $send( '' === $r ? array( 'RtnCode' => 10000009, 'RtnMsg' => '退件' ) : array( 'RtnCode' => 1, 'RtnMsg' => 'ok', 'InvoiceNo' => $r, 'RandomNumber' => '1234', 'InvoiceDate' => '2027-01-02 10:00:00' ) );
			}
			if ( str_ends_with( $url, '/GetIssue' ) ) {
				$row = isset( $data['RelateNumber'] ) ? ( $book[ $data['RelateNumber'] ] ?? null ) : $by_number( $data['InvoiceNo'] );
				return $send( $row ? array( 'RtnCode' => 1, 'RtnMsg' => 'ok', 'IIS_Number' => $row[0], 'IIS_Random_Number' => '1234', 'IIS_Create_Date' => '2027-01-02 10:00:00', 'IIS_Issue_Status' => '1', 'IIS_Invalid_Status' => $row[1] ? '1' : '0' ) : array( 'RtnCode' => 2, 'RtnMsg' => '查無' ) );
			}
			return $send( array( 'RtnCode' => 5, 'RtnMsg' => '不能作廢' ) );
		}
		if ( str_contains( $url, 'ezpay' ) ) {
			parse_str( (string) openssl_decrypt( (string) hex2bin( $body['PostData_'] ), 'AES-256-CBC', $k32, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $i16 ), $data );
			$send = static fn( string $status, array $d = array() ) => $wrap( wp_json_encode( array( 'Status' => $status, 'Message' => $status, 'Result' => $d ? wp_json_encode( $d ) : '' ) ) );
			if ( str_ends_with( $url, 'invoice_issue' ) ) {
				$r = $issue( $data['MerchantOrderNo'], true );
				return is_wp_error( $r ) ? $r : ( '' === $r ? $send( 'LIB10003' ) : $send( 'SUCCESS', array( 'InvoiceNumber' => $r, 'RandomNum' => '1234', 'CreateTime' => '2027-01-02 10:00:00', 'InvoiceTransNo' => 'T1' ) ) );
			}
			if ( str_ends_with( $url, 'invoice_search' ) ) {
				$row = isset( $data['MerchantOrderNo'] ) ? ( $book[ $data['MerchantOrderNo'] ] ?? null ) : $by_number( $data['InvoiceNumber'] );
				return $row ? $send( 'SUCCESS', array( 'InvoiceNumber' => $row[0], 'RandomNum' => '1234', 'InvoiceStatus' => $row[1] ? '2' : '1', 'CreateTime' => '2027-01-02 10:00:00' ) ) : $send( 'INV20006' );
			}
			return $send( 'LIB10005' );
		}
		if ( str_contains( $url, 'amego' ) ) {
			$data = json_decode( $body['data'], true );
			$send = static fn( array $d ) => $wrap( wp_json_encode( $d ) );
			if ( str_ends_with( $url, 'f0401' ) ) {
				$r = $issue( $data['OrderId'], true );
				return is_wp_error( $r ) ? $r : $send( '' === $r ? array( 'code' => 3040171, 'msg' => '退件' ) : array( 'code' => 0, 'msg' => '', 'invoice_number' => $r, 'random_number' => '1234', 'invoice_time' => time() ) );
			}
			if ( str_ends_with( $url, 'invoice_query' ) ) {
				$row = 'order' === $data['type'] ? ( $book[ $data['order_id'] ] ?? null ) : $by_number( $data['invoice_number'] );
				return $send( $row ? array( 'code' => 0, 'msg' => '', 'data' => array( 'invoice_number' => $row[0], 'random_number' => '1234', 'invoice_type' => $row[1] ? 'C0501' : 'C0401', 'create_date' => time() ) ) : array( 'code' => 71, 'msg' => '查無' ) );
			}
			return $send( array( 'code' => $GLOBALS['moksafowo_void_code'] ?? 99, 'msg' => '不能作廢' ) );
		}
		if ( str_contains( $url, 'smse.com.tw' ) ) {
			$r = str_contains( $url, 'Modify' ) ? '' : $issue( $body['orderid'], false );
			return is_wp_error( $r ) ? $r : $wrap( '<?xml version="1.0"?><R><Status>' . ( '' === $r ? '-99' : '0' ) . '</Status><InvoiceNumber>' . $r . '</InvoiceNumber><RandomNumber>1234</RandomNumber></R>' );
		}
		if ( is_string( $body ) && str_contains( $body, 'soap:Envelope' ) ) {
			preg_match( '/<soap:Body><(\w+) xmlns="([^"]+)"/', $body, $m );
			if ( 'UploadInvoice_Patch' === $m[1] ) {
				preg_match( '/<csvStr>(.*?)<\/csvStr>/s', $body, $c );
				preg_match( '/\d+R[0-9a-f]{6}/', base64_decode( rawurldecode( $c[1] ) ), $n );
				$r = $issue( $n[0], false );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				$text = '' === $r ? '退件' : "S_1,{$n[0]}_{$r}";
			} elseif ( 'Invoice_Info' === $m[1] ) {
				preg_match( '/<InvoiceNo>(.*?)</', $body, $n );
				$row  = $by_number( $n[1] );
				$text = $row ? ( $row[1] ? '作廢' : '開立,300' ) : '查無發票資訊';
			} else {
				$text = 'F_不能作廢';
			}
			return $wrap( '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><x xmlns="' . $m[2] . '"><' . $m[1] . 'Result>' . $text . '</' . $m[1] . 'Result></x></soap:Body></soap:Envelope>' );
		}
		return new WP_Error( 'blocked', '不連出去：' . $url );
	},
	10,
	3
);

$orders = array();
$make   = static function () use ( &$orders ): int {
	$order = wc_create_order();
	$item  = new WC_Order_Item_Product();
	$item->set_props( array( 'name' => '茶葉', 'quantity' => 1, 'subtotal' => 300, 'total' => 300 ) );
	$order->add_item( $item );
	$order->set_billing_first_name( '測試' );
	$order->set_billing_email( 'test@example.com' );
	$order->set_billing_phone( '0912345678' );
	$order->update_meta_data( Keys::INVOICE_TYPE, 'b2c_carrier' );
	$order->update_meta_data( Keys::INVOICE_CARRIER_TYPE, 'member' );
	$order->calculate_totals( false );
	$order->save();
	$orders[] = $order->get_id();
	return $order->get_id();
};

foreach ( array(
	'Ecpay'    => array( '綠界', Keys::ECPAY_INVOICE_NUMBER, Keys::ECPAY_INVOICE_INVALID_AT ),
	'Ezpay'    => array( 'ezPay', Keys::EZPAY_INVOICE_NUMBER, '' ),
	'Amego'    => array( '光貿', Keys::AMEGO_INVOICE_NUMBER, '' ),
	'Smilepay' => array( '速買配', Keys::SMILEPAY_INVOICE_NUMBER, '' ),
	'Paynow'   => array( 'PayNow', Keys::PAYNOW_INVOICE_NUMBER, '' ),
) as $name => list( $label, $key ) ) {
	$class  = "Moksafowo\\Modules\\{$name}Invoice\\Operations\\Issue";
	$void   = "Moksafowo\\Modules\\{$name}Invoice\\Operations\\Invalid";
	$lookup = in_array( $name, array( 'Ecpay', 'Ezpay', 'Amego' ), true );
	$run    = static fn( int $id ): array => $class::run( wc_get_order( $id ) );
	$number = static fn( int $id ): string => (string) wc_get_order( $id )->get_meta( $key );

	// 有開成、沒收到答覆。
	$id     = $make();
	$issued = 0;
	$mode   = 'lost';
	$first  = $run( $id );
	$ok( 1 === $issued && ! $first['ok'], "{$label}：有開成但沒回應", array( $issued, $first ) );
	$mode  = 'ok';
	$again = $run( $id );
	$ok( 1 === $issued, "{$label}：再開一次沒有開出第二張", array( $issued, $again ) );
	if ( $lookup ) {
		$ok( $again['ok'] && 'AB10000001' === $number( $id ), "{$label}：把已開立的號碼補進訂單", array( $again, $number( $id ) ) );
	} elseif ( class_exists( 'Moksafowo\\Modules\\Shared\\Invoice\\PendingIssue' ) ) {
		$pending = 'Moksafowo\\Modules\\Shared\\Invoice\\PendingIssue';
		$ref     = $pending::get( wc_get_order( $id ) )['ref'] ?? '';
		$ok( ! $pending::resolve( wc_get_order( $id ), 'issued', $ref, '123' )['ok'], "{$label}：號碼格式不對不收" );
		$ok( $pending::resolve( wc_get_order( $id ), 'issued', $ref, 'ab10000001' )['ok'] && 'AB10000001' === $number( $id ), "{$label}：店家填號碼補進訂單", $number( $id ) );
		$ok( ! $run( $id )['ok'] && 1 === $issued, "{$label}：補進後不再開", $issued );
	} else {
		$ok( false, "{$label}：店家確認" );
	}

	// 沒開成也沒回應：要能再開，而且只開一張。
	$id     = $make();
	$issued = 0;
	$book   = array();
	$mode   = 'down';
	$run( $id );
	$mode = 'ok';
	if ( ! $lookup ) {
		$ok( ! $run( $id )['ok'] && 0 === $issued, "{$label}：店家確認前不再開", $issued );
		do_action( 'woocommerce_order_action_moksafowo_invoice_not_issued', wc_get_order( $id ) );
	}
	$res = $run( $id );
	$ok( $res['ok'] && 1 === $issued && '' !== $number( $id ), "{$label}：沒開成的可以再開", array( $res, $issued ) );

	// 明確退件：不用確認就能再開。
	$id     = $make();
	$issued = 0;
	$mode   = 'reject';
	$run( $id );
	$mode = 'ok';
	$res  = $run( $id );
	$ok( $res['ok'] && 1 === $issued, "{$label}：明確退件後可以再開", array( $res, $issued ) );

	// 對方已作廢、網站不知道。
	if ( 'Smilepay' !== $name ) {
		$res = $void::run( wc_get_order( $id ), '測試' );
		$ok( ! $res['ok'], "{$label}：對方沒作廢時照樣回失敗", $res );
		foreach ( $book as $no => $row ) {
			$book[ $no ][1] = true;
		}
		$res = $void::run( wc_get_order( $id ), '測試' );
		$ok( $res['ok'], "{$label}：對方已作廢就記成已作廢", $res );
	}
	$book = array();
}

/* 光貿：等折讓作廢的重試只留一條；訂單換成別張發票後不作廢新的。 */
$id    = $make();
$class = 'Moksafowo\\Modules\\AmegoInvoice\\Operations\\Issue';
$class::run( wc_get_order( $id ) );
$GLOBALS['moksafowo_void_code'] = 3050141;
AmegoInvalid::run( wc_get_order( $id ), '測試' );
AmegoInvalid::run( wc_get_order( $id ), '測試' );
$jobs = array_filter(
	as_get_scheduled_actions( array( 'hook' => AmegoInvalid::RETRY_HOOK, 'status' => 'pending', 'per_page' => 200 ) ),
	static fn( $a ) => $id === ( $a->get_args()[0] ?? 0 )
);
$ok( 1 === count( $jobs ), '光貿：同一張發票只排一條重試', count( $jobs ) );
$args  = reset( $jobs )->get_args();
$order = wc_get_order( $id );
$order->update_meta_data( Keys::AMEGO_INVOICE_NUMBER, 'CD20000001' );
$order->save();
$GLOBALS['moksafowo_void_code'] = 0;
do_action_ref_array( AmegoInvalid::RETRY_HOOK, $args );
$ok( '' === (string) wc_get_order( $id )->get_meta( Keys::AMEGO_INVOICE_INVALID_AT ), '光貿：重試不會作廢到新開的發票' );
$order = wc_get_order( $id );
$order->update_meta_data( Keys::AMEGO_INVOICE_NUMBER, $args[3] ?? 'AB10000001' );
$order->save();
do_action_ref_array( AmegoInvalid::RETRY_HOOK, $args );
$ok( '' !== (string) wc_get_order( $id )->get_meta( Keys::AMEGO_INVOICE_INVALID_AT ), '光貿：同一張發票重試會作廢' );
foreach ( $jobs as $job ) {
	as_unschedule_all_actions( AmegoInvalid::RETRY_HOOK, $job->get_args(), 'moksa-for-woocommerce' );
}

foreach ( $orders as $id ) {
	wc_get_order( $id )->delete( true );
}
if ( $fail ) {
	WP_CLI::error( "{$fail} 項未通過" );
}
WP_CLI::success( '全部通過' );
