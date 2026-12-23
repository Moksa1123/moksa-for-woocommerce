<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayInvoice\Operations;

use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Modules\SmilepayInvoice\Api\Helper;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class Invalid {


	public static function run( \WC_Order $order, string $reason ): array {
		$invoice_no = (string) $order->get_meta( Keys::SMILEPAY_INVOICE_NUMBER );
		if ( '' === $invoice_no ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no SmilePay invoice to void.', 'moksa-for-woocommerce' ),
			];
		}
		if ( in_array( $invoice_no, [ 'zero', 'negative' ], true ) ) {
			$order->delete_meta_data( Keys::SMILEPAY_INVOICE_NUMBER );
			$order->save();
			return [
				'ok'      => true,
				'message' => __( 'Cleared the not-issued marker.', 'moksa-for-woocommerce' ),
			];
		}
		if ( $order->get_meta( Keys::SMILEPAY_INVOICE_INVALID_AT ) ) {
			return [
				'ok'      => false,
				'message' => __( 'The SmilePay invoice was voided.', 'moksa-for-woocommerce' ),
			];
		}
		$reason = trim( $reason );
		if ( '' === $reason ) {
			$reason = __( 'Order cancelled', 'moksa-for-woocommerce' );
		}

		$pending = PendingAllowance::blocks_void( $order, 'smilepay' );
		if ( null !== $pending ) {
			return $pending;
		}

		// 發票有未作廢的折讓時速買配不肯作廢，先作廢折讓。
		$voided = AllowanceInvalid::void_all( $order, $reason );
		if ( ! $voided['ok'] ) {
			return $voided;
		}

		$inv_date = (string) $order->get_meta( Keys::SMILEPAY_INVOICE_DATE );
		// 要 YYYY/MM/DD。
		$inv_date_only = '' !== $inv_date ? str_replace( '-', '/', substr( $inv_date, 0, 10 ) ) : '';

		$args = [
			'Grvc'          => Helper::grvc(),
			'Verify_key'    => Helper::verify_key(),
			'InvoiceNumber' => $invoice_no,
			'InvoiceDate'   => $inv_date_only,
			'types'         => 'Cancel',
			'CancelReason'  => mb_substr( $reason, 0, 20 ),
		];

		Helper::log(
			'invalid request',
			[
				'order_id' => $order->get_id(),
				'invoice'  => $invoice_no,
			]
		);

		$result = Helper::post( Helper::PATH_INVALID, $args );

		if ( ! $result['ok'] ) {
			$msg = sprintf(
				/* translators: 1: error message, 2: status code */
				__( 'The SmilePay invoice could not be voided: %1$s (%2$s)', 'moksa-for-woocommerce' ),
				$result['message'] ?? '',
				$result['status'] ?? ''
			);
			$order->add_order_note( $msg );
			$order->save();
			return [
				'ok'      => false,
				'message' => $msg,
			];
		}

		$order->update_meta_data( Keys::SMILEPAY_INVOICE_INVALID_AT, current_time( 'mysql' ) );
		$order->update_meta_data( Keys::SMILEPAY_INVOICE_INVALID_REASON, $reason );
		$order->add_order_note(
			sprintf(
			/* translators: 1: invoice number, 2: reason */
				__( 'SmilePay invoice %1$s was voided — reason: %2$s', 'moksa-for-woocommerce' ),
				$invoice_no,
				$reason
			)
		);
		$order->save();

		return [
			'ok'      => true,
			'message' => $result['message'] ?? '',
		];
	}
}
