<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：五家發票的明細用同一組訂單比對。
 *
 * 每一家都要：明細加總等於發票總額、單價乘數量等於小計、退掉的商品不列、剩下的件數正確。
 * 不連發票商。結束時刪除測試訂單。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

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
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', '不連出去' ) );

$call = static fn( string $provider, string $method, ...$args ) => ( new ReflectionMethod( "Moksafowo\\Modules\\{$provider}Invoice\\Operations\\Issue", $method ) )->invoke( null, ...$args );

/* 每家的請求轉成同一種格式：[ 品名, 數量, 單價, 小計 ]。 */
$lines = array(
	'Ecpay'    => static fn( $o, $t ) => array_map( static fn( $r ) => array( $r['ItemName'], (float) $r['ItemCount'], (float) $r['ItemPrice'], (float) $r['ItemAmount'] ), $call( 'Ecpay', 'build_items', $o, $t ) ),
	'Ezpay'    => static function ( $o, $t ) use ( $call ) {
		$a = $call( 'Ezpay', 'build_args', $o );
		return array_map( static fn( $i ) => array( $a['ItemName'][ $i ], (float) $a['ItemCount'][ $i ], (float) $a['ItemPrice'][ $i ], (float) $a['ItemAmt'][ $i ] ), array_keys( $a['ItemName'] ) );
	},
	'Smilepay' => static function ( $o, $t ) use ( $call ) {
		$a = $call( 'Smilepay', 'build_args', $o );
		return array_map( static fn( $i ) => array( $a['Description'][ $i ], (float) $a['Quantity'][ $i ], (float) $a['UnitPrice'][ $i ], (float) $a['Amount'][ $i ] ), array_keys( $a['Description'] ) );
	},
	'Paynow'   => static fn( $o, $t ) => array_map(
		static function ( $row ) {
			$f = array_map( static fn( $v ) => ltrim( $v, "'" ), explode( ',', $row ) );
			return array( $f[10], (float) $f[11], (float) $f[12], (float) $f[13] );
		},
		$call( 'Paynow', 'build_csv_rows', $o, 'T1' )
	),
	'Amego'    => static fn( $o, $t ) => array_map( static fn( $r ) => array( $r['Description'], (float) $r['Quantity'], (float) $r['UnitPrice'], (float) $r['Amount'] ), $call( 'Amego', 'build_args', $o, 'T1', $t )['ProductItem'] ),
);

/* 訂單：茶葉 2 件、杯子 1 件、贈品 0 元、運費、手續費、折扣；$rate 是稅率，0 代表沒開稅額計算。 */
$make = static function ( float $rate, int $tea_total = 600, int $tea_qty = 2 ): array {
	$order = wc_create_order();
	$order->set_billing_first_name( '測試' );
	$ids = array();
	$tax = static fn( float $amount ) => $rate > 0 ? array( 'total' => array( 1 => $amount * $rate ), 'subtotal' => array( 1 => $amount * $rate ) ) : array( 'total' => array(), 'subtotal' => array() );
	foreach ( array( '茶葉' => array( $tea_qty, $tea_total ), '杯子' => array( 1, 300 ), '贈品' => array( 1, 0 ) ) as $name => $row ) {
		$item = new WC_Order_Item_Product();
		$item->set_props( array( 'name' => $name, 'quantity' => $row[0], 'subtotal' => $row[1], 'total' => $row[1], 'taxes' => $tax( $row[1] ) ) );
		$order->add_item( $item );
		$ids[ $name ] = $item;
	}
	$ship = new WC_Order_Item_Shipping();
	$ship->set_props( array( 'method_title' => '宅配', 'total' => 100, 'taxes' => array( 'total' => $rate > 0 ? array( 1 => 100 * $rate ) : array() ) ) );
	$order->add_item( $ship );
	$ids['運費'] = $ship;
	foreach ( array( '手續費' => 30, '折扣' => -50 ) as $name => $amount ) {
		$fee = new WC_Order_Item_Fee();
		$fee->set_props( array( 'name' => $name, 'amount' => $amount, 'total' => $amount, 'taxes' => array( 'total' => $rate > 0 ? array( 1 => $amount * $rate ) : array() ) ) );
		$order->add_item( $fee );
		$ids[ $name ] = $fee;
	}
	$order->save();
	$order->update_taxes();
	$order->calculate_totals( false );
	$order->save();
	return array( $order->get_id(), array_map( static fn( $i ) => $i->get_id(), $ids ) );
};

/* 退款：[ 項目 => [ 件數, 未稅金額 ] ]，再加只填金額的部分。 */
$cases = array(
	'沒退款'           => array( array(), 0, array( '茶葉' => 2, '杯子' => 1 ), array() ),
	'退一件茶葉'       => array( array( '茶葉' => array( 1, 300 ) ), 0, array( '茶葉' => 1, '杯子' => 1 ), array() ),
	'杯子整項退'       => array( array( '杯子' => array( 1, 300 ) ), 0, array( '茶葉' => 2 ), array( '杯子' ) ),
	'杯子退件不退全額' => array( array( '杯子' => array( 1, 200 ) ), 0, array( '茶葉' => 2 ), array() ),
	'只退金額沒退件'   => array( array( '茶葉' => array( 0, 100 ) ), 0, array( '茶葉' => 2, '杯子' => 1 ), array() ),
	'退一半運費'       => array( array( '運費' => array( 0, 50 ) ), 0, array( '茶葉' => 2, '杯子' => 1 ), array() ),
	'退手續費'         => array( array( '手續費' => array( 0, 30 ) ), 0, array( '茶葉' => 2, '杯子' => 1 ), array( '手續費' ) ),
	'只填金額退 70'    => array( array(), 70, array( '茶葉' => 2, '杯子' => 1 ), array() ),
	'退商品加運費'     => array( array( '杯子' => array( 1, 300 ), '運費' => array( 0, 100 ) ), 0, array( '茶葉' => 2 ), array( '杯子' ) ),
	'三件除不盡'       => array( array(), 0, array( '茶葉' => 3 ), array(), 100, 3 ),
	'三件除不盡退一件' => array( array( '茶葉' => array( 1, 33 ) ), 0, array( '茶葉' => 2 ), array(), 100, 3 ),
);

foreach ( array( '未開稅額' => 0.0, '另計 5% 稅' => 0.05 ) as $tax_label => $rate ) {
	foreach ( $cases as $label => $case ) {
		list( $refunds, $plain, $qty, $gone ) = $case;
		list( $id, $ids )                     = $make( $rate, $case[4] ?? 600, $case[5] ?? 2 );
		$rows   = array();
		$amount = (float) $plain;
		foreach ( $refunds as $name => $row ) {
			$rows[ $ids[ $name ] ] = array( 'qty' => $row[0], 'refund_total' => $row[1], 'refund_tax' => $rate > 0 ? array( 1 => $row[1] * $rate ) : array() );
			$amount               += $row[1] * ( 1 + $rate );
		}
		if ( $amount > 0 ) {
			$r = wc_create_refund( array( 'order_id' => $id, 'amount' => wc_format_decimal( $amount, 2 ), 'line_items' => $rows ) );
			if ( is_wp_error( $r ) ) {
				WP_CLI::error( $label . '：' . $r->get_error_message() );
			}
		}
		foreach ( array( 'b2c_carrier', 'b2b' ) as $type ) {
			$order = wc_get_order( $id );
			$order->update_meta_data( Keys::INVOICE_TYPE, $type );
			$order->update_meta_data( Keys::INVOICE_BUYER_UBN, 'b2b' === $type ? '12345675' : '' );
			$total = (int) round( (float) $order->get_total() - (float) $order->get_total_refunded() );
			foreach ( $lines as $provider => $read ) {
				$got = $read( $order, $total );
				$bad = array();
				// ezPay 的統編發票明細是未稅，加總要等於未稅銷售額。
				$want = 'Ezpay' === $provider && 'b2b' === $type ? (int) round( $total / 1.05 ) : $total;
				$sum  = array_sum( array_column( $got, 3 ) );
				if ( $want !== (int) $sum ) {
					$bad[] = "加總 {$sum}，應為 {$want}";
				}
				$count = array();
				foreach ( $got as $line ) {
					$count[ $line[0] ] = $line[1];
					// 小計和單價乘數量只容許四捨五入的差。
					if ( abs( $line[1] * $line[2] - $line[3] ) > 0.5001 ) {
						$bad[] = "{$line[0]} {$line[2]}×{$line[1]}≠{$line[3]}";
					}
				}
				foreach ( $qty as $name => $n ) {
					if ( (float) $n !== ( $count[ $name ] ?? 0.0 ) ) {
						$bad[] = "{$name} 件數 " . ( $count[ $name ] ?? '沒列' ) . "，應為 {$n}";
					}
				}
				foreach ( $gone as $name ) {
					if ( isset( $count[ $name ] ) ) {
						$bad[] = "{$name} 已退完還列著";
					}
				}
				$ok( ! $bad, "{$provider}｜{$tax_label}｜{$type}｜{$label}", $bad );
			}
		}
		wc_get_order( $id )->delete( true );
	}
}

if ( $fail ) {
	WP_CLI::error( "{$fail} 項未通過" );
}
WP_CLI::success( '全部通過' );
