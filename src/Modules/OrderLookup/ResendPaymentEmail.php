<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

use Moksafowo\Modules\Shared\Frontend\PaymentInfoBox;

defined( 'ABSPATH' ) || exit;

// 直接觸發、不看 PAYMENT_INFO_EMAIL_SENT（本來就是要重寄）。
final class ResendPaymentEmail {

	const CAP = 'manage_woocommerce';

	private static function order_from( $args ): ?\WC_Order {
		$ref   = is_array( $args ) && isset( $args['order'] ) ? (string) $args['order'] : '';
		$id    = absint( preg_replace( '/[^0-9]/', '', $ref ) );
		$order = $id ? wc_get_order( $id ) : false;
		return ( $order && 'shop_order' === $order->get_type() ) ? $order : null;
	}

	public static function prepare( $args ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$order = self::order_from( $args );
		if ( ! $order ) {
			return new \WP_Error( 'moksafowo_ai_no_order', __( 'The order could not be found.', 'moksa-for-woocommerce' ) );
		}
		if ( empty( PaymentInfoBox::rows( $order ) ) ) {
			return new \WP_Error( 'moksafowo_ai_no_payinfo', __( 'This order has no payment details to resend. Card orders, for example, have no ATM or convenience store payment details.', 'moksa-for-woocommerce' ) );
		}
		$email = (string) $order->get_billing_email();
		if ( '' === $email ) {
			return new \WP_Error( 'moksafowo_ai_no_email', __( 'This order has no customer email address.', 'moksa-for-woocommerce' ) );
		}

		return array(
			'order_id' => $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'email'    => $email,
			'summary'  => sprintf(
				/* translators: 1: order number, 2: customer email */
				__( 'Resend the payment details email, with the ATM and convenience store payment details, to %2$s for order #%1$s.', 'moksa-for-woocommerce' ),
				$order->get_order_number(),
				$email
			),
		);
	}

	public static function apply( array $params ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$order = wc_get_order( (int) ( $params['order_id'] ?? 0 ) );
		if ( ! $order ) {
			return new \WP_Error( 'moksafowo_ai_no_order', __( 'The order could not be found.', 'moksa-for-woocommerce' ) );
		}
		if ( empty( PaymentInfoBox::rows( $order ) ) ) {
			return new \WP_Error( 'moksafowo_ai_no_payinfo', __( 'This order has no payment details to resend.', 'moksa-for-woocommerce' ) );
		}

		do_action( 'moksafowo_payment_info_email', $order->get_id() );
		$order->add_order_note( __( 'Payment details email resent after confirmation in Moksa AI.', 'moksa-for-woocommerce' ) );
		$order->save();

		return sprintf(
			/* translators: 1: order number, 2: customer email */
			__( '✅ The payment details email for order #%1$s was resent to %2$s.', 'moksa-for-woocommerce' ),
			$order->get_order_number(),
			(string) ( $params['email'] ?? $order->get_billing_email() )
		);
	}
}
