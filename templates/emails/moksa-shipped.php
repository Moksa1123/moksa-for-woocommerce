<?php
/**
 * moksa-shipped HTML email — 已出貨通知。
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 *
 * @package Moksafowo
 */

use Moksafowo\Modules\Shipping\Emails\TrackingInfo;

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email );
?>

<p>
<?php
/* translators: %s: customer first name */
printf( esc_html__( 'Hi %s,', 'moksa-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) );
?>
</p>

<?php if ( TrackingInfo::numbered( $order ) ) : ?>
<p><?php esc_html_e( 'Your order has shipped and is on its way. The tracking number and shipping status are below.', 'moksa-for-woocommerce' ); ?></p>
<?php else : ?>
<p><?php esc_html_e( 'Your order has shipped and is on its way.', 'moksa-for-woocommerce' ); ?></p>
<p>
	<?php
	/* translators: %s: store admin email */
	printf( esc_html__( 'If you have any questions about this order, contact us at %s.', 'moksa-for-woocommerce' ), esc_html( $email->get_from_address() ) );
	?>
</p>
<?php endif; ?>
<?php if ( TrackingInfo::shown_in_account( $order ) ) : // 訪客、或帳號頁看不到單號時不提帳號頁。 ?>
<p>
	<?php
	/* translators: %s: link to the order in the customer account */
	printf( esc_html__( 'You can also check the shipping status in your account: %s', 'moksa-for-woocommerce' ), '<a href="' . esc_url( $order->get_view_order_url() ) . '">' . esc_html__( 'View order', 'moksa-for-woocommerce' ) . '</a>' );
	?>
</p>
<?php endif; ?>

<?php
do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );
do_action( 'moksafowo_shipping_email_tracking_info', $order, false );
do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );

/**
 * 商家在信件設定頁填的「額外內容」。核心範本都印這一段，這裡也要印。
 */
if ( ! empty( $additional_content ) ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
