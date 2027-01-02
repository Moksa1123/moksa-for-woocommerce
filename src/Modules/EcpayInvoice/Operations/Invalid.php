<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayInvoice\Operations;

use Moksafowo\Modules\EcpayInvoice\Api\Helper;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class Invalid {


	public static function run( \WC_Order $order, string $reason ): array {
		$inv = (string) $order->get_meta( Keys::ECPAY_INVOICE_NUMBER );
		if ( '' === $inv ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no invoice to void.', 'moksa-for-woocommerce' ),
			];
		}
		if ( $order->get_meta( Keys::ECPAY_INVOICE_INVALID_AT ) ) {
			return [
				'ok'      => false,
				'message' => __( 'The invoice was voided.', 'moksa-for-woocommerce' ),
			];
		}
		$reason = trim( $reason );
		if ( '' === $reason ) {
			return [
				'ok'      => false,
				'message' => __( 'Please enter a reason for voiding.', 'moksa-for-woocommerce' ),
			];
		}

		$pending = PendingAllowance::blocks_void( $order, 'ecpay' );
		if ( null !== $pending ) {
			return $pending;
		}

		// 有效折讓還在時不能作廢發票（5070450）。
		$voided = AllowanceInvalid::void_all( $order, $reason );
		if ( ! $voided['ok'] ) {
			return $voided;
		}

		$data = [
			'MerchantID'  => Helper::merchant_id(),
			'InvoiceNo'   => $inv,
			'InvoiceDate' => Helper::invoice_date( (string) $order->get_meta( Keys::ECPAY_INVOICE_ISSUED_AT ), current_time( 'Y-m-d' ) ),
			'Reason'      => mb_substr( $reason, 0, 20 ),
		];

		$result = Helper::post( '/B2CInvoice/Invalid', $data );
		// 沒收到答覆或說不能作廢時，先看對方那邊是不是已經作廢。
		if ( ! $result['ok'] && ! \Moksafowo\Modules\Shared\Invoice\InvoiceLookup::is_voided( $order, 'ecpay' ) ) {
			$order->add_order_note(
				sprintf(
				/* translators: %s: error message */
					__( 'The ECPay invoice could not be voided: %s', 'moksa-for-woocommerce' ),
					$result['message']
				)
			);
			return [
				'ok'      => false,
				'message' => $result['message'],
			];
		}

		$order->update_meta_data( Keys::ECPAY_INVOICE_INVALID_AT, current_time( 'mysql' ) );
		$order->update_meta_data( Keys::ECPAY_INVOICE_INVALID_REASON, $reason );
		$order->add_order_note(
			sprintf(
			/* translators: 1: invoice number, 2: reason */
				__( 'ECPay invoice %1$s was voided — reason: %2$s', 'moksa-for-woocommerce' ),
				$inv,
				$reason
			)
		);
		$order->save();

		return [
			'ok'      => true,
			'message' => $result['message'],
		];
	}
}
