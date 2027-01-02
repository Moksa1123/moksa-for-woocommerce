<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayInvoice\Operations;

use Moksafowo\Modules\EcpayInvoice\Api\Helper;
use Moksafowo\Modules\Shared\Invoice\AllowanceItem;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class Allowance {


	public static function run( \WC_Order $order, int $amount, int $refund_id = 0 ): array {
		$inv = (string) $order->get_meta( Keys::ECPAY_INVOICE_NUMBER );
		if ( '' === $inv ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no invoice, so no allowance can be issued.', 'moksa-for-woocommerce' ),
			];
		}
		if ( $amount <= 0 ) {
			return [
				'ok'      => false,
				'message' => __( 'The allowance amount must be greater than 0.', 'moksa-for-woocommerce' ),
			];
		}

		$item_name = AllowanceItem::name( $order, $refund_id );

		$data = [
			'MerchantID'      => Helper::merchant_id(),
			'InvoiceNo'       => $inv,
			'InvoiceDate'     => Helper::invoice_date( (string) $order->get_meta( Keys::ECPAY_INVOICE_ISSUED_AT ), current_time( 'Y-m-d' ) ),
			'AllowanceNotify' => 'E',
			'CustomerName'    => trim( $order->get_billing_last_name() . $order->get_billing_first_name() ),
			'NotifyMail'      => $order->get_billing_email(),
			'AllowanceAmount' => $amount,
			'Items'           => [
				[
					'ItemSeq'     => 1,
					'ItemName'    => mb_substr( $item_name, 0, 100 ),
					'ItemCount'   => 1,
					'ItemWord'    => '式',
					'ItemPrice'   => $amount,
					'ItemTaxType' => '1',
					'ItemAmount'  => $amount,
				],
			],
		];

		PendingAllowance::begin( $order, 'ecpay', $amount, $refund_id );
		$result = Helper::post( '/B2CInvoice/Allowance', $data );
		// 成功卻沒回折讓單號，之後無法作廢，也請店家查單號補上。
		if ( PendingAllowance::is_unclear( $result ) || ( $result['ok'] && empty( $result['data']['IA_Allow_No'] ) ) ) {
			return PendingAllowance::hold( $order, 'ecpay' );
		}
		PendingAllowance::clear( $order, 'ecpay' );
		if ( ! $result['ok'] ) {
			$order->add_order_note(
				sprintf(
				/* translators: %s: error message */
					__( 'The ECPay allowance failed: %s', 'moksa-for-woocommerce' ),
					$result['message']
				)
			);
			$order->save();
			return [
				'ok'      => false,
				'message' => $result['message'],
			];
		}

		$resp         = $result['data'] ?? [];
		$allowance_no = (string) ( $resp['IA_Allow_No'] ?? '' );
		self::remember( $order, $allowance_no, $amount );
		$order->add_order_note(
			sprintf(
			/* translators: 1: allowance no, 2: amount */
				__( 'ECPay allowance %1$s was issued for %2$d', 'moksa-for-woocommerce' ),
				$allowance_no,
				$amount
			)
		);
		$order->save();

		return [
			'ok'           => true,
			'message'      => $result['message'],
			'allowance_no' => $allowance_no,
		];
	}

	/** 把已成立的折讓記進清單，由呼叫端存檔。 */
	public static function remember( \WC_Order $order, string $allowance_no, int $amount ): void {
		$list   = AllowanceInvalid::allowances( $order );
		$list[] = [
			'no'     => $allowance_no,
			'amount' => $amount,
			'voided' => false,
		];
		$order->update_meta_data( Keys::ECPAY_INVOICE_ALLOWANCES, $list );
		$order->update_meta_data( Keys::ECPAY_INVOICE_ALLOWANCE_NO, $allowance_no );
		$order->update_meta_data( Keys::ECPAY_INVOICE_ALLOWANCE_AMT, $amount );
	}
}
