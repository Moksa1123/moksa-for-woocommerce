<?php
/**
 * 整合測試（測試站 wp eval-file -）：已出貨通知信在有單號、沒單號、單號沒網址時的內容。
 *
 * HTML 和純文字一定測；區塊信要先開 WooCommerce 的 block_email_editor 功能再跑一次。
 * 只產生內容、不寄出。訂單帶 _moksafowo_test=yes，只存在測試站。
 *
 * @package Moksafowo
 */

defined( 'ABSPATH' ) || exit;

$fail = 0;
$ok   = static function ( bool $pass, string $label ) use ( &$fail ): void {
	if ( $pass ) {
		WP_CLI::log( 'OK  ' . $label );
	} else {
		++$fail;
		WP_CLI::warning( 'NG  ' . $label );
	}
};

$user = get_user_by( 'login', 'moksafowo-test-mail' );
$uid  = $user ? $user->ID : wp_create_user( 'moksafowo-test-mail', wp_generate_password(), 'mail@example.com' );
$make = static function ( int $customer ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $customer ) );
	$order->update_meta_data( '_moksafowo_test', 'yes' );
	$order->set_billing_first_name( 'Test' );
	$order->set_billing_email( 'mail@example.com' );
	$order->save();
	return $order;
};

$below   = __( 'Your order has shipped and is on its way. The tracking number and shipping status are below.', 'moksa-for-woocommerce' );
$short   = __( 'Your order has shipped and is on its way.', 'moksa-for-woocommerce' );
$account = trim( explode( '%s', __( 'You can also check the shipping status in your account: %s', 'moksa-for-woocommerce' ) )[0] );
$contact = trim( explode( '%s', __( 'If you have any questions about this order, contact us at %s.', 'moksa-for-woocommerce' ) )[0] );
$note    = __( 'Note: T-Cat supports one-click tracking. For other carriers, copy the tracking number and paste it on the carrier’s own website.', 'moksa-for-woocommerce' );
$open    = __( 'Open tracking page', 'moksa-for-woocommerce' );
$track   = __( 'Track:', 'moksa-for-woocommerce' );

$given = array();
add_filter(
	'moksafowo_shipping_tracking_entries',
	static function ( $entries ) use ( &$given ) {
		return array_merge( (array) $entries, $given );
	},
	99
);
$entry = static fn( array $set ): array => array_merge(
	array(
		'carrier'     => 'CARRIER-A',
		'tracking_no' => 'TN12345',
		'url'         => 'https://example.com/track',
		'mode'        => 'prefill-needed',
		'temp_label'  => '',
	),
	$set
);

WC()->mailer();
$email = new Moksafowo\Modules\Shipping\Emails\EmailShipped();
$text  = static fn( string $html ): string => html_entity_decode( $html, ENT_QUOTES );
$read  = static function ( WC_Order $order, string $type ) use ( $email, $text ): string {
	$email->object = $order;
	return $text( 'plain' === $type ? $email->get_content_plain() : $email->get_content_html() );
};

$member = $make( (int) $uid );
$guest  = $make( 0 );
foreach ( array( 'html', 'plain' ) as $type ) {
	$given = array();
	$c     = $read( $member, $type );
	$ok( ! str_contains( $c, $below ) && str_contains( $c, $short ), "{$type} 沒單號：不說單號如下，只說已出貨" );
	$ok( str_contains( $c, $contact ), "{$type} 沒單號：請顧客有問題聯絡店家" );
	$ok( ! str_contains( $c, $account ), "{$type} 沒單號：不提帳號頁" );

	$given = array( $entry( array( 'tracking_no' => '' ) ) );
	$c     = $read( $member, $type );
	$ok( ! str_contains( $c, $below ) && ! str_contains( $c, 'CARRIER-A' ), "{$type} 物流有資料但單號是空的：當成沒單號" );

	$given = array( $entry( array() ) );
	$c     = $read( $member, $type );
	$ok( str_contains( $c, $below ) && str_contains( $c, 'TN12345' ) && str_contains( $c, 'https://example.com/track' ), "{$type} 有單號：印單號和查詢連結" );
	$ok( ! str_contains( $c, $contact ), "{$type} 有單號：不加聯絡店家那句" );
	$ok( ! str_contains( $c, $account ), "{$type} 別的外掛給的單號、帳號頁看不到：不提帳號頁" );
	$ok( ! str_contains( $c, $note ), "{$type} 不是黑貓：不印黑貓查詢說明" );

	$given = array( $entry( array( 'in_account' => '1' ) ) );
	$ok( str_contains( $read( $member, $type ), $account ), "{$type} 帳號頁看得到單號：提帳號頁" );
	$ok( ! str_contains( $read( $guest, $type ), $account ), "{$type} 訪客：不提帳號頁" );

	$given = array( $entry( array( 'url' => '' ) ) );
	$c     = $read( $member, $type );
	$ok( str_contains( $c, 'TN12345' ) && ! str_contains( $c, 'href=""' ) && ! str_contains( $c, $open ) && ! str_contains( $c, $track ), "{$type} 單號沒網址：印單號，不印空連結" );
}
$given = array( $entry( array( 'mode' => 'direct' ) ) );
$ok( str_contains( $read( $member, 'html' ), $note ), 'html 有黑貓單號：印黑貓查詢說明' );

if ( Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'block_email_editor' ) ) {
	add_filter(
		'woocommerce_email_content_post_data',
		static function ( $data ) {
			$data['post_content'] = ( $data['post_content'] ?? '' ) . '<!-- wp:paragraph --><p>店家自己寫的：單號如下</p><!-- /wp:paragraph -->';
			return $data;
		}
	);
	$email->object = $member;
	$given         = array();
	$c             = $text( (string) $email->get_content() );
	$ok( ! empty( $email->is_block_email ) || str_contains( $c, '店家自己寫的' ), '區塊信：真的走區塊信流程' );
	$ok( ! str_contains( $c, $below ) && str_contains( $c, $short ), '區塊信沒單號：內建那句換成不提單號' );
	$ok( str_contains( $c, '店家自己寫的：單號如下' ), '區塊信沒單號：店家自己寫的文字不動' );
	$given = array( $entry( array() ) );
	$c     = $text( (string) $email->get_content() );
	$ok( str_contains( $c, $below ) && str_contains( $c, 'TN12345' ), '區塊信有單號：內建那句照舊，印單號' );
} else {
	WP_CLI::log( '沒開 block_email_editor，區塊信沒測' );
}

WP_CLI::log( '測試單 #' . $member->get_id() . '、#' . $guest->get_id() );
if ( $fail > 0 ) {
	WP_CLI::error( $fail . ' 項失敗' );
}
WP_CLI::success( '全部通過' );
