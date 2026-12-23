<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Linepay\Api;

use Exception;
use Moksafowo\Modules\Linepay\Constants;
use Moksafowo\Modules\Linepay\Gateways\Credit;
use Moksafowo\Modules\Linepay\LinePay;
use Moksafowo\Http\Input;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class PaymentResponse {

	private static $instance;

	public static function init(): void {
		self::get_instance();
		add_action( 'woocommerce_api_moksafowo_linepay_payment', array( self::get_instance(), 'receive_payment_response' ) );
		add_action( 'woocommerce_before_thankyou', array( self::class, 'show_result_message' ) );
	}

	/** 導回時沒有扣款或還在確認的，在訂單頁告訴顧客。 */
	public static function show_result_message( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$result = sanitize_key( Input::get( PaymentRequest::RESULT_ARG ) );
		if ( PaymentRequest::RESULT_ALREADY_PAID === $result && $order->is_paid() ) {
			$message = __( 'This order is already paid, so LINE Pay did not charge you again.', 'moksa-for-woocommerce' );
		} elseif ( PaymentRequest::RESULT_NOT_CHARGED === $result ) {
			$message = __( 'LINE Pay did not charge you, because this order now uses another payment method.', 'moksa-for-woocommerce' );
		} elseif ( PaymentRequest::RESULT_AMOUNT === $result && ! $order->is_paid() ) {
			$message = __( 'LINE Pay did not charge you, because the order total changed after you opened that payment page. Please pay again for the current total.', 'moksa-for-woocommerce' );
		} elseif ( PaymentRequest::RESULT_CHECKING === $result ) {
			$message = __( 'This payment is still being checked. Please do not pay again. If the order is not updated soon, contact the store.', 'moksa-for-woocommerce' );
		} else {
			return;
		}
		echo '<p class="woocommerce-info">' . esc_html( $message ) . '</p>';
	}

	public function receive_payment_response(): void {

		try {

			// Browser redirect, no nonce possible: verified by the per-order moksafowo_token below before any state change.
			$order_id     = absint( Input::get( 'order_id' ) );
			$request_type = sanitize_text_field( Input::get( 'request_type' ) );
			$posted_token = sanitize_text_field( Input::get( 'moksafowo_token' ) );

			$expected_token = PaymentRequest::callback_token( $order_id, $request_type );
			if ( '' === $posted_token || ! hash_equals( $expected_token, $posted_token ) ) {
				throw new Exception( sprintf( 'LINE Pay callback token mismatch for order_id=%s request_type=%s — request rejected.', $order_id, $request_type ) );
			}

			$order = wc_get_order( $order_id );

			if ( ! $order ) {
				throw new Exception( sprintf( Constants::LOG_TEMPLATE_HANDLE_CALLBANK_NOT_FOUND_ORDER_ID, $order_id, __( 'Unable to process callback.', 'moksa-for-woocommerce' ) ) );
			}

			$payment_status = $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS );

			$gateway = new Credit();
			$request = new PaymentRequest( $gateway );

			if ( Constants::REQUEST_TYPE_CONFIRM === $request_type ) {
				// transactionId 由 LINE Pay 附加在 confirmUrl。
				$request->confirm( $order_id, true, sanitize_text_field( Input::get( 'transactionId' ) ) );
			} elseif ( Constants::PAYMENT_STATUS_RESERVED === $payment_status && Constants::REQUEST_TYPE_CANCEL === $request_type ) {
				$request->cancel( $order_id );
			} else {
				LinePay::log( sprintf( 'invalid status: %s to handle callback for order id: %s', $payment_status, $order_id ) );
			}
		} catch ( Exception $e ) {
			LinePay::log( 'receive_payment_response error: ' . $e->getMessage() );
		}
	}

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function __construct() {
		// do nothing.
	}
}
