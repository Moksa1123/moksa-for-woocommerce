<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：一張貨到付款訂單有兩種運送方式時，各包代收金額加總等於應收。
 *
 * 用 WooCommerce 結帳的方法建單（傳統、區塊），攔下送給物流商的要求看代收金額，不會連出去。結束時刪除測試資料。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\EcpayShipping\Operations\CreateOrder as Ecpay;
use Moksafowo\Modules\Ktj\Local\Waybill;
use Moksafowo\Modules\NewebpayShipping\Api\Helper as NewebpayHelper;
use Moksafowo\Modules\NewebpayShipping\Operations\CreateShipment as Newebpay;
use Moksafowo\Modules\PayuniShipping\Api\ShippingRequest as Payuni;
use Moksafowo\Modules\Sf\Shipment as Sf;
use Moksafowo\Modules\Shipping\Frontend\CodAmountLimit;
use Moksafowo\Modules\Shipping\Order\PackageShare;
use Moksafowo\Modules\SmilepayShipping\Operations\CreateOrder as Smilepay;
use Moksafowo\Order\Meta\Keys;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機跑' );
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

foreach ( array(
	'moksafowo_ecpay_shipping_sandbox_enabled'      => 'yes',
	'moksafowo_ecpay_shipping_sandbox_merchant_id'  => '',
	'moksafowo_newebpay_shipping_sandbox_enabled'   => 'no',
	'moksafowo_newebpay_shipping_merchant_id'       => 'MS1234567',
	'moksafowo_newebpay_shipping_hash_key'          => str_repeat( 'k', 32 ),
	'moksafowo_newebpay_shipping_hash_iv'           => str_repeat( 'i', 16 ),
	'moksafowo_newebpay_shipping_sender_name'       => '寄件人',
	'moksafowo_newebpay_shipping_sender_cellphone'  => '0912345678',
	'moksafowo_ktj_customer_no'                     => '12345678',
	'moksafowo_ktj_sender_name'                     => '寄件人',
	'moksafowo_ktj_sender_phone'                    => '0912345678',
	'moksafowo_ktj_sender_postcode'                 => '100',
	'moksafowo_ktj_sender_address'                  => '台北市中正區一路 1 號',
	'moksafowo_smilepay_shipping_sender_name'       => '寄件人',
	'moksafowo_smilepay_shipping_sender_phone'      => '0912345678',
	'moksafowo_smilepay_shipping_sender_cellphone'  => '0912345678',
) as $name => $value ) {
	add_filter( 'pre_option_' . $name, static fn() => $value );
}

// 各家送出的 [ 是否代收, 金額, 品名 ]。
$sent = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$sent ) {
		$body = is_array( $args['body'] ?? null ) ? $args['body'] : array();
		if ( is_string( $args['body'] ?? null ) ) {
			parse_str( $args['body'], $body );
		}
		if ( str_contains( $url, 'logistics-stage.ecpay' ) ) {
			$sent[] = array( 'ecpay', 'Y' === $body['IsCollection'], (int) $body['CollectionAmount'], $body['GoodsName'] );
		} elseif ( str_contains( $url, 'newebpay.com' ) ) {
			$row    = json_decode( (string) openssl_decrypt( (string) hex2bin( $body['EncryptData_'] ?? $body['EncryptData'] ?? '' ), 'aes-256-cbc', NewebpayHelper::hash_key(), OPENSSL_RAW_DATA, NewebpayHelper::hash_iv() ), true );
			$sent[] = array( 'newebpay', 1 === (int) ( $row['TradeType'] ?? 0 ), (int) ( $row['Amt'] ?? 0 ), $row['ItemDesc'] ?? '' );
		} elseif ( isset( $body['Pay_zg'] ) ) {
			$sent[] = array( 'smilepay', in_array( $body['Pay_zg'], array( '51', '55', '81' ), true ), (int) $body['Amount'], $body['od_sob'] );
		}
		return new WP_Error( 'blocked', '測試不連出去' );
	},
	10,
	3
);
$payuni_args = static function ( $args ) use ( &$sent ) {
	$sent[] = array( 'payuni', '1' === (string) $args['ServiceType'], (int) $args['TradeAmt'], $args['ProdDesc'] ?? '' );
	return $args;
};
add_filter( 'moksafowo_payuni_shipping_unified_order_request_args', $payuni_args );
add_filter( 'moksafowo_payuni_shipping_order_request_args', $payuni_args );

$product = static function ( string $name, int $price, string $temp = '' ): WC_Product_Simple {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( (string) $price );
	$p->update_meta_data( '_moksafowo_product_temp', $temp );
	$p->save();
	return $p;
};
$tea    = $product( '測試茶葉', 300 );
$ice    = $product( '測試冰品', 500, '3' );
$card   = $product( '測試電子券', 70 );
$card->set_virtual( true );
$card->save();

// 茶葉一包、其他一包；$split 可以改成別的拆法。
$split_default = static function ( array $packages ) use ( $tea ): array {
	$a = $packages[0];
	$b = $packages[0];
	foreach ( $packages[0]['contents'] as $key => $row ) {
		if ( $row['product_id'] === $tea->get_id() ) {
			unset( $b['contents'][ $key ] );
		} else {
			unset( $a['contents'][ $key ] );
		}
	}
	return array( $a, $b );
};
$split = $split_default;
add_filter(
	'woocommerce_cart_shipping_packages',
	static function ( $packages ) use ( &$split ) {
		return null === $split || 1 !== count( $packages ) ? $packages : $split( $packages );
	}
);
$pair = array();
add_filter(
	'woocommerce_package_rates',
	static function ( $rates, $package ) use ( &$pair ) {
		$out = array();
		foreach ( array_unique( array_column( $pair, 0 ) ) as $id ) {
			$cost               = array_column( $pair, 1, 0 )[ $id ];
			$out[ $id . ':1' ] = new WC_Shipping_Rate( $id . ':1', $id, (string) $cost, array(), $id, 1 );
		}
		return $out;
	},
	999,
	2
);
$fee = 0;
add_action(
	'woocommerce_cart_calculate_fees',
	static function ( $cart ) use ( &$fee ) {
		if ( $fee ) {
			$cart->add_fee( '手續費', $fee );
		}
	}
);
// 有運送區域，購物車才會算運費。
$zone = new WC_Shipping_Zone();
$zone->set_zone_name( '測試區域' );
$zone->add_location( 'TW', 'country' );
$zone->save();
$zone->add_shipping_method( 'flat_rate' );
wc_load_cart();
$ids = array();

/** 照 [[方式, 運費], [方式, 運費]] 下單，回傳重新讀過的訂單。 */
$checkout = static function ( array $methods, array $items, string $payment = 'cod', bool $block = false ) use ( &$pair, &$ids ): WC_Order {
	$pair = $methods;
	WC()->cart->empty_cart();
	foreach ( $items as [ $p, $qty ] ) {
		WC()->cart->add_to_cart( $p->get_id(), $qty );
	}
	WC()->customer->set_shipping_country( 'TW' );
	WC()->customer->set_billing_country( 'TW' );
	WC()->shipping()->reset_shipping();
	WC()->session->set( 'chosen_shipping_methods', array_map( static fn( $m ) => $m[0] . ':1', $methods ) );
	foreach ( array_keys( $methods ) as $i ) {
		WC()->session->set( 'shipping_for_package_' . $i, null );
	}
	WC()->cart->calculate_shipping();
	WC()->cart->calculate_totals();
	if ( $block ) {
		$order = ( new Automattic\WooCommerce\StoreApi\Utilities\OrderController() )->create_order_from_cart();
	} else {
		$order = new WC_Order();
		WC()->checkout()->set_data_from_cart( $order );
	}
	$order->set_payment_method( $payment );
	$order->set_address(
		array(
			'first_name' => '小明',
			'last_name'  => '王',
			'phone'      => '0912345678',
			'email'      => 'a@example.com',
			'country'    => 'TW',
			'state'      => '臺北市',
			'city'       => '信義區',
			'postcode'   => '110',
			'address_1'  => '市府路 1 號',
		),
		'billing'
	);
	$order->set_address( $order->get_address( 'billing' ), 'shipping' );
	foreach ( array( Keys::SHIPPING_CVS_STORE_ID, Keys::NEWEBPAY_SHIPPING_STORE_ID, Keys::SMILEPAY_SHIPPING_STORE_ID ) as $key ) {
		$order->update_meta_data( $key, '123456' );
	}
	$order->update_meta_data( '_moksafowo_payuni_shipping_ship_type', '2' );
	$order->set_status( 'processing' );
	$order->save();
	$ids[] = $order->get_id();
	return wc_get_order( $order->get_id() );
};
$run = array(
	'ecpay'    => static fn( $o ) => Ecpay::run( $o ),
	'newebpay' => static fn( $o ) => Newebpay::run( $o ),
	'smilepay' => static fn( $o ) => Smilepay::run( $o ),
	'payuni'   => static fn( $o ) => Payuni::moksafowo_payuni_create_shipping( $o ),
);
$create = static function ( WC_Order $order, string $provider ) use ( $run, &$sent ): array {
	$sent   = array();
	$result = $run[ $provider ]( wc_get_order( $order->get_id() ) );
	return array( array_values( array_filter( $sent, static fn( $r ) => $r[0] === $provider ) ), $result );
};
$sum = static fn( array $rows ): int => array_sum( array_map( static fn( $r ) => $r[1] ? $r[2] : 0, $rows ) );

$cvs = array(
	'ecpay'    => 'moksafowo_ecpay_shipping_cvs_unimart',
	'newebpay' => 'moksafowo_newebpay_shipping_cvs',
	'smilepay' => 'moksafowo_smilepay_shipping_cvs_711',
	'payuni'   => 'moksafowo_payuni_shipping_711_c2c',
);
foreach ( \Moksafowo\Modules\EcpayShipping\Module::method_map() as $id => $class ) {
	if ( str_contains( $id, '_cvs_' ) ) {
		$cvs['ecpay'] = $id;
		break;
	}
}
$home = array(
	'ecpay'    => array( 'moksafowo_ecpay_shipping_home_tcat' ),
	'smilepay' => array( 'moksafowo_smilepay_shipping_tcat_normal', 'moksafowo_smilepay_shipping_tcat' ),
	'payuni'   => array( 'moksafowo_payuni_shipping_tcat', 'moksafowo_payuni_shipping_tcat_normal' ),
);

// 每一種超商＋每一家宅配，超商排前面、排後面、傳統和區塊結帳。茶葉 300×2＋運費 60；冰品 500＋運費 130。
foreach ( $cvs as $a => $cvs_id ) {
	foreach ( $home as $b => $home_ids ) {
		if ( $a === $b ) {
			continue;
		}
		foreach ( $home_ids as $home_id ) {
			foreach ( array( false, true ) as $block ) {
				$order          = $checkout( array( array( $cvs_id, 60 ), array( $home_id, 130 ) ), array( array( $tea, 2 ), array( $ice, 1 ) ), 'cod', $block );
				[ $one, $r1 ]   = $create( $order, $a );
				[ $two, $r2 ]   = $create( $order, $b );
				$ok( 660 === $sum( $one ) && 630 === $sum( $two ) && 1290 === (int) $order->get_total(), "{$a} 超商＋{$home_id}" . ( $block ? '（區塊）' : '（傳統）' ) . '：660＋630＝1290', array( $one, $two, $r1, $r2, $order->get_total() ) );
				$names = implode( '', array_column( $one, 3 ) );
				$ok( ! str_contains( $names, '測試冰品' ), "{$a} 超商那包的品名沒有另一包的商品", $names );
			}
		}
		$order   = $checkout( array( array( $home_ids[0], 130 ), array( $cvs_id, 60 ) ), array( array( $tea, 2 ), array( $ice, 1 ) ) );
		[ $one ] = $create( $order, $b );
		[ $two ] = $create( $order, $a );
		$ok( 730 === $sum( $one ) && 560 === $sum( $two ), "宅配（{$b}）排第一、{$a} 超商排第二：730＋560", array( $one, $two ) );
	}
}

// 只有一包：照舊收整張。
$split = null;
foreach ( $cvs as $a => $cvs_id ) {
	$order        = $checkout( array( array( $cvs_id, 60 ) ), array( array( $tea, 2 ) ) );
	[ $one, $r ] = $create( $order, $a );
	$ok( 660 === $sum( $one ) && array() === array_filter( array_map( static fn( $l ) => $l->get_meta( Keys::SHIPPING_LINE_ITEMS ), $order->get_shipping_methods() ) ), "{$a} 只有一包：收整張 660", array( $one, $r ) );
}
$split = $split_default;

$two_ways = array( array( $cvs['ecpay'], 60 ), array( 'moksafowo_smilepay_shipping_tcat', 130 ) );
$items    = array( array( $tea, 2 ), array( $ice, 1 ) );
$both     = static function ( WC_Order $o ) use ( $create, $sum ): array {
	return array( $sum( $create( $o, 'ecpay' )[0] ), $sum( $create( $o, 'smilepay' )[0] ) );
};

// 附加費、不用寄的商品算在第一包。
$fee   = 15;
$order = $checkout( $two_ways, array( array( $tea, 2 ), array( $ice, 1 ), array( $card, 1 ) ) );
$got   = $both( $order );
$ok( (int) $order->get_total() === array_sum( $got ), '手續費＋電子券：兩包加總等於訂單金額', array( $got, $order->get_total() ) );
$fee = 0;

// 含稅、有小數的折扣。
$order = $checkout( $two_ways, $items );
foreach ( $order->get_items() as $item ) {
	$item->set_total( (string) ( (float) $item->get_total() * 0.877 ) );
	$item->save();
}
$order->calculate_totals( false );
$got = $both( $order );
$ok( (int) round( (float) $order->get_total() ) === array_sum( $got ), '折扣有小數：兩包加總等於訂單金額', array( $got, $order->get_total() ) );

// 部分退款：退第二包的商品，只少收第二包。
$order = $checkout( $two_ways, $items );
foreach ( $order->get_items() as $item_id => $item ) {
	if ( '測試冰品' === $item->get_name() ) {
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 200,
				'line_items' => array(
					$item_id => array(
						'qty'          => 0,
						'refund_total' => 200,
					),
				),
			)
		);
	}
}
$got = $both( wc_get_order( $order->get_id() ) );
$ok( array( 660, 430 ) === $got, '退第二包商品 200：660＋430', $got );

// 同一件商品拆到兩包。
$split = static function ( array $packages ): array {
	$a = $packages[0];
	$b = $packages[0];
	foreach ( array_keys( $a['contents'] ) as $key ) {
		foreach ( array( 'a' => 1, 'b' => 2 ) as $name => $qty ) {
			$row = $packages[0]['contents'][ $key ];
			foreach ( array( 'line_total', 'line_subtotal' ) as $f ) {
				$row[ $f ] = $row[ $f ] / $row['quantity'] * $qty;
			}
			$row['quantity']            = $qty;
			${$name}['contents'][ $key ] = $row;
		}
	}
	return array( $a, $b );
};
$order = $checkout( $two_ways, array( array( $tea, 3 ) ) );
$got   = $both( $order );
$ok( array( 360, 730 ) === $got, '同一件商品 3 個拆成 1＋2：360＋730', $got );

// 同一份內容重複放兩包：分不出來，不建。
$split     = static fn( array $packages ): array => array( $packages[0], array( 'split_no' => 2 ) + $packages[0] );
$order     = $checkout( $two_ways, $items );
[ $s, $r ] = $create( $order, 'ecpay' );
$ok( array() === $s && ! $r['ok'] && str_contains( $r['message'], '1,290' ), '商品重複放兩包：不建單、寫出應收 1,290', array( $s, $r ) );
$split = $split_default;

// 沒有紀錄的舊單、後台加了商品、改了數量：都不建，也不送出任何要求。
$order = $checkout( $two_ways, $items );
foreach ( $order->get_shipping_methods() as $line ) {
	$line->delete_meta_data( Keys::SHIPPING_LINE_ITEMS );
	$line->save();
}
foreach ( array( 'ecpay', 'smilepay' ) as $p ) {
	[ $s, $r ] = $create( $order, $p );
	$ok( array() === $s && ! $r['ok'] && '' !== $r['message'], "{$p} 沒有分包紀錄的訂單：不建單、有說明", array( $s, $r ) );
}
$order = $checkout( $two_ways, $items );
$order->add_product( $tea, 1 );
$order->calculate_totals( false );
[ $s, $r ] = $create( $order, 'ecpay' );
$ok( array() === $s && ! $r['ok'], '後台加了商品：不建單', array( $s, $r ) );

// PAYUNi 沒有紀錄：不建，訂單備註有說明（新、舊兩種方式）。
foreach ( $home['payuni'] as $id ) {
	$order = $checkout( array( array( $cvs['ecpay'], 60 ), array( $id, 130 ) ), $items );
	foreach ( $order->get_shipping_methods() as $line ) {
		$line->delete_meta_data( Keys::SHIPPING_LINE_ITEMS );
		$line->save();
	}
	[ $s ] = $create( $order, 'payuni' );
	$n     = array_filter( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), static fn( $x ) => str_contains( $x->content, '1,290' ) );
	$ok( array() === $s && 1 === count( $n ), "payuni {$id} 沒有分包紀錄：不建單、備註寫明", array( $s, count( $n ) ) );
}

// 同一家物流兩種方式：只能建一張，不建；同一種方式的兩包合起來收整張。
$order     = $checkout( array( array( $cvs['ecpay'], 60 ), array( 'moksafowo_ecpay_shipping_home_tcat', 130 ) ), $items );
[ $s, $r ] = $create( $order, 'ecpay' );
$ok( array() === $s && ! $r['ok'], '綠界超商＋綠界宅配：不建單', array( $s, $r ) );
$order = $checkout( array( array( $cvs['newebpay'], 60 ), array( $cvs['newebpay'], 60 ) ), $items );
[ $s ] = $create( $order, 'newebpay' );
$ok( (int) $order->get_total() === $sum( $s ), '兩包都是藍新超商：一張收整張', array( $s, $order->get_total() ) );

// 已付款的訂單照舊：不代收。
$order = $checkout( $two_ways, $items, 'moksafowo_ecpay_credit' );
[ $s ] = $create( $order, 'ecpay' );
$ok( count( $s ) > 0 && 0 === $sum( $s ), '已付款：不代收', $s );

// 另一包是外掛沒接的運送方式、順豐、大榮。
$order = $checkout( array( array( $cvs['ecpay'], 60 ), array( 'flat_rate', 130 ) ), $items );
$ok( 660 === $sum( $create( $order, 'ecpay' )[0] ), '另一包是固定運費：綠界只收自己那包 660', $sent );
$order = $checkout( array( array( $cvs['ecpay'], 60 ), array( 'moksafowo_sf_home', 130 ) ), $items );
$ok( 630 === Sf::default_cod( $order ), '順豐預設代收 630', Sf::default_cod( $order ) );
$order = $checkout( array( array( $cvs['ecpay'], 60 ), array( 'moksafowo_ktj_home', 130 ) ), $items );
$ok( 630 === Waybill::cod_amount( $order ) && '' === Waybill::cod_error( $order ), '嘉里大榮代收 630', Waybill::cod_amount( $order ) );
foreach ( $order->get_shipping_methods() as $line ) {
	$line->delete_meta_data( Keys::SHIPPING_LINE_ITEMS );
	$line->save();
}
$built = Waybill::build( wc_get_order( $order->get_id() ), '12345678901', array( 'temperature' => '1', 'pieces' => 1, 'remark' => '', 'ship_date' => '20270105' ) );
$ok( ! $built['ok'] && str_contains( (string) $built['error'], '1,290' ), '嘉里大榮沒有分包紀錄：不開單', $built );

// 金流商在超商收整張訂單的錢：大榮那包不代收；先在網站選貨到付款的照舊。
foreach ( array( 'moksafowo_pchomepay_cvs711', 'moksafowo_pchomepay_cvsfamily', 'moksafowo_pchomepay_cvshilife' ) as $gateway ) {
	$order = $checkout( array( array( 'flat_rate', 60 ), array( 'moksafowo_ktj_home', 130 ) ), $items, $gateway );
	$built = Waybill::build( $order, '12345678901', array( 'temperature' => '1', 'pieces' => 1, 'remark' => '', 'ship_date' => '20270105' ) );
	$ok( 0 === Waybill::cod_amount( $order ) && '' === Waybill::cod_error( $order ) && $built['ok'] && '' === $built['row']['AC'], "{$gateway}：大榮不代收、可以開單", array( Waybill::cod_amount( $order ), $built ) );
}
$order = $checkout( array( array( 'moksafowo_ktj_home', 130 ) ), $items );
$ok( 0 < Waybill::cod_amount( $order ), '貨到付款只有大榮一包：照收', Waybill::cod_amount( $order ) );
$order->update_meta_data( '_moksafowo_payuni_shipping_pay_on_delivery', 'yes' );
$ok( 0 === Waybill::cod_amount( $order ), '統一金流付款頁選了取貨付款：大榮不代收', Waybill::cod_amount( $order ) );

// 結帳時用每一包的金額判斷能不能貨到付款。
$gateways = static fn(): array => CodAmountLimit::filter( array( 'cod' => 1 ) );
$big      = $product( '測試高價', 19000 );
$checkout( $two_ways, array( array( $tea, 5 ), array( $big, 1 ) ) );
$ok( isset( $gateways()['cod'] ), '總額超過兩萬、每一包都沒超過：可以貨到付款' );
$checkout( array( array( 'flat_rate', 0 ), array( $cvs['ecpay'], 60 ) ), array( array( $tea, 1 ), array( $big, 2 ) ) );
$ok( ! isset( $gateways()['cod'] ), '第二包超商超過兩萬：不能貨到付款' );

foreach ( $ids as $id ) {
	$order = wc_get_order( $id );
	if ( $order ) {
		$order->delete( true );
	}
}
foreach ( array( $tea, $ice, $card, $big ) as $p ) {
	$p->delete( true );
}
$zone->delete( true );
WC()->cart->empty_cart();
$fail ? WP_CLI::error( "{$fail} 項沒過" ) : WP_CLI::success( '全過' );
