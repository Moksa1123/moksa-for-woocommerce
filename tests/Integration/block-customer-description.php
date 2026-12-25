<?php
/**
 * 整合測試（只在本機測試站 wp eval-file）：店家沒填付款說明時，區塊結帳不能出現寫給店家看的字。
 *
 * 列出外掛所有的付款方式逐一檢查，新增的付款方式沒有標記就要是空白。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

if ( 'localhost' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	WP_CLI::error( '只在本機測試站跑' );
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

$root = 'Moksafowo\\Modules\\';

// 寫到店家要做的設定或申請，不給顧客看。
$store_only = [
	'Ecpay\\Gateways\\CreditBind',
	'Newebpay\\Gateways\\CreditInstallment',
	'Newebpay\\Gateways\\CreditPeriod',
	'Payuni\\Gateways\\ClickToPay',
	'Payuni\\Gateways\\PickupPay',
	'Payuni\\Gateways\\Unified',
	'ShoplinePayments\\Gateways\\CardGateway',
];

$blocks = [
	'Ecpay'            => 'EcpayBlocksMethod',
	'Linepay'          => 'LinepayBlocksMethod',
	'Newebpay'         => 'NewebpayBlocksMethod',
	'Paynow'           => 'PaynowBlocksMethod',
	'Payuni'           => 'PayuniBlocksMethod',
	'Pchomepay'        => 'PchomepayBlocksMethod',
	'ShoplinePayments' => 'ShoplinePaymentsBlocksMethod',
	'Smilepay'         => 'SmilepayBlocksMethod',
	'Tappay'           => 'TappayBlocksMethod',
];

$gateways = [];
foreach ( glob( MOKSAFOWO_PLUGIN_DIR . 'src/Modules/*/Gateways/*.php' ) as $file ) {
	$module = basename( dirname( $file, 2 ) );
	$short  = $module . '\\Gateways\\' . basename( $file, '.php' );
	$class  = $root . $short;
	if ( is_subclass_of( $class, WC_Payment_Gateway::class ) && ! ( new ReflectionClass( $class ) )->isAbstract() ) {
		$gateways[ $short ] = $module;
	}
}
$ok( count( $gateways ) >= 94, '找得到所有付款方式', count( $gateways ) );
$ok( [] === array_diff( $gateways, array_keys( $blocks ) ), '每一家都有對應的區塊程式', array_diff( $gateways, array_keys( $blocks ) ) );

// 區塊程式從 WooCommerce 的付款方式清單找閘道，所以把正在檢查的那一個放進去。
$shown_by_block = static function ( string $short, array $settings = [] ) use ( $root, $gateways, $blocks ): array {
	$class = $root . $short;
	$old   = get_option( 'woocommerce_' . ( new $class() )->id . '_settings', null );
	$id    = ( new $class() )->id;
	update_option( 'woocommerce_' . $id . '_settings', $settings + [ 'enabled' => 'yes' ] );
	$gateway = new $class();

	WC()->payment_gateways()->payment_gateways[ -999 ] = $gateway;

	$block_class = $root . $gateways[ $short ] . '\\Blocks\\' . $blocks[ $gateways[ $short ] ];
	$block       = 'Linepay' === $gateways[ $short ] ? new $block_class() : new $block_class( $id );
	$block->initialize();
	$text = (string) ( $block->get_payment_method_data()['description'] ?? '' );

	unset( WC()->payment_gateways()->payment_gateways[ -999 ] );
	null === $old ? delete_option( 'woocommerce_' . $id . '_settings' ) : update_option( 'woocommerce_' . $id . '_settings', $old );
	return [ $text, (string) $gateway->method_description, (string) $gateway->description ];
};

$list = 'Moksafowo\\Modules\\Shared\\Blocks\\CustomerDescription';
$mark = class_exists( $list ) ? ( new ReflectionClassConstant( $list, 'SHOWN' ) )->getValue() : [];
$ok( [] !== $mark && [] === array_filter( $mark, static fn( string $class ): bool => ! class_exists( $class ) ), '標記的付款方式都存在' );

$leak = [];
$lost = [];
foreach ( array_keys( $gateways ) as $short ) {
	$marked = in_array( $root . $short, $mark, true );
	// 沒存過設定時，有幾種付款方式自己帶了寫給顧客的預設說明；清空過的就沒有。
	foreach ( [ '沒存過' => [], '清空過' => [ 'description' => '' ] ] as $label => $settings ) {
		[ $text, $built_in, $own ] = $shown_by_block( $short, $settings );
		if ( '' !== $own && $text === $own && $own !== $built_in ) {
			continue;
		}
		if ( ! $marked && '' !== $text ) {
			$leak[ $short . $label ] = $text;
		}
		if ( $marked && $text !== $built_in ) {
			$lost[ $short . $label ] = [ $text, $built_in ];
		}
	}
}
$ok( [] === $leak, '沒標記的付款方式，沒填說明就是空白', $leak );
$ok( [] === $lost, '有標記的付款方式，沒填時照舊顯示內建說明', $lost );

foreach ( $store_only as $short ) {
	[ $text, $built_in ] = $shown_by_block( $short );
	$cleared             = $shown_by_block( $short, [ 'description' => '' ] )[0];
	$ok( isset( $gateways[ $short ] ) && ! in_array( $root . $short, $mark, true ) && $text !== $built_in && '' === $cleared, $short . '：不顯示給店家看的說明', [ $text, $cleared ] );
}

$wrong = [];
foreach ( array_keys( $gateways ) as $short ) {
	$text = $shown_by_block( $short, [ 'description' => '店家自己寫的說明' ] )[0];
	if ( '店家自己寫的說明' !== $text ) {
		$wrong[ $short ] = $text;
	}
}
$ok( [] === $wrong, '店家填過的說明，每一種都照舊顯示', $wrong );

// 綠界三句寫了天數，要和送給綠界的一樣才顯示。
$order = new WC_Order();
foreach ( [
	'Atm'     => [ 'atm', 3, 60, 'ExpireDate', 1 ],
	'Cvs'     => [ 'cvs', 7, 30, 'StoreExpireDate', 1440 ],
	'Barcode' => [ 'barcode', 7, 30, 'StoreExpireDate', 1 ],
] as $name => [ $key, $default, $max, $param, $unit ] ) {
	$option = "moksafowo_ecpay_{$key}_expire_days";
	$old    = get_option( $option, null );
	$class  = $root . 'Ecpay\\Gateways\\' . $name;
	foreach ( [
		'沒設定過'     => [ null, $default ],
		'設成預設值'   => [ (string) $default, $default ],
		'改成 5 天'    => [ '5', 5 ],
		'低於下限'     => [ '0', 1 ],
		'超過上限'     => [ (string) ( $max + 40 ), $max ],
	] as $label => [ $value, $sent ] ) {
		null === $value ? delete_option( $option ) : update_option( $option, $value );
		$params = ( new ReflectionMethod( $class, 'extra_aio_params' ) )->invoke( new $class(), $order );
		$text   = $shown_by_block( 'Ecpay\\Gateways\\' . $name )[0];
		$ok( $sent * $unit === $params[ $param ], "綠界 {$name}（{$label}）：送出 {$sent} 天", $params );
		$ok( ( $sent === $default ) === ( '' !== $text ), "綠界 {$name}（{$label}）：天數相同才顯示說明", $text );
	}
	null === $old ? delete_option( $option ) : update_option( $option, $old );
}

$fail ? WP_CLI::error( $fail . ' 項失敗' ) : WP_CLI::success( '全部通過' );
