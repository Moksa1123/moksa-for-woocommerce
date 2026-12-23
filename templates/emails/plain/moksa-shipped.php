<?php
/**
 * moksa-shipped plain-text email — 已出貨通知。
 *
 * @package Moksafowo
 */

use Moksafowo\Modules\Shipping\Emails\TrackingInfo;

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";
/* translators: %s: customer first name */
echo sprintf( esc_html__( 'Hi %s,', 'moksa-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) ) . "\n\n";
if ( TrackingInfo::numbered( $order ) ) {
	echo esc_html__( 'Your order has shipped and is on its way. The tracking number and shipping status are below.', 'moksa-for-woocommerce' ) . "\n\n";
} else {
	echo esc_html__( 'Your order has shipped and is on its way.', 'moksa-for-woocommerce' ) . "\n\n";
	/* translators: %s: store admin email */
	echo esc_html( sprintf( __( 'If you have any questions about this order, contact us at %s.', 'moksa-for-woocommerce' ), $email->get_from_address() ) ) . "\n\n";
}
// 訪客、或帳號頁看不到單號時不提帳號頁。
if ( TrackingInfo::shown_in_account( $order ) ) {
	/* translators: %s: link to the order in the customer account */
	echo esc_html( sprintf( __( 'You can also check the shipping status in your account: %s', 'moksa-for-woocommerce' ), $order->get_view_order_url() ) ) . "\n\n";
}

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );
echo "\n----------------------------------------\n\n";
do_action( 'moksafowo_shipping_email_tracking_info', $order, true );
do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );

// 商家在信件設定頁填的「額外內容」。核心的純文字範本都印這一段。
if ( ! empty( $additional_content ) ) {
	echo "\n" . esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n";
	echo "\n----------------------------------------\n";
}

echo "\n\n" . esc_html( wp_strip_all_tags( wptexturize( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ) ) );
