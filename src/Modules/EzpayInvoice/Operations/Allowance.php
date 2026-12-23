<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EzpayInvoice\Operations;

use Moksafowo\Modules\EzpayInvoice\Api\Helper;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;


final class Allowance {

	public static function run( \WC_Order $order, int $amount, int $refund_id = 0 ): array {
		$inv = (string) $order->get_meta( Keys::EZPAY_INVOICE_NUMBER );
		if ( '' === $inv || 'zero' === $inv || 'negative' === $inv ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no ezPay invoice to raise an allowance against.', 'moksa-for-woocommerce' ),
			];
		}
		if ( $amount <= 0 ) {
			return [
				'ok'      => false,
				'message' => __( 'The allowance amount must be greater than 0.', 'moksa-for-woocommerce' ),
			];
		}

		// 帶的是開立發票時的自訂編號，不是新編號。
		$merchant_order_no = (string) $order->get_meta( Keys::EZPAY_MERCHANT_ORDER_NO );
		if ( '' === $merchant_order_no ) {
			return [
				'ok'      => false,
				'message' => __( 'The ezPay invoice reference for this order was not found, so an allowance cannot be raised here. Please raise it in the ezPay dashboard.', 'moksa-for-woocommerce' ),
			];
		}

		$item_name = '其他';
		foreach ( $order->get_items() as $i ) {
			$item_name = (string) $i->get_name();
			break;
		}

		$args = [
			'RespondType'     => 'JSON',
			'Version'         => '1.3',
			'TimeStamp'       => (string) time(),
			'InvoiceNo'       => $inv,
			'MerchantOrderNo' => $merchant_order_no,
			'ItemName'        => mb_substr( $item_name, 0, 30 ),
			'ItemCount'       => '1',
			// 送給財政部的單位，不隨網站語系變動。
			'ItemUnit'        => '式',
			'ItemPrice'       => (string) $amount,
			'ItemAmt'         => (string) $amount,
			'ItemTaxAmt'      => '0',
			'TotalAmt'        => $amount,
			'BuyerEmail'      => (string) $order->get_billing_email(),
			'Status'          => '1',
		];

		Helper::log(
			'allowance request',
			[
				'order_id'   => $order->get_id(),
				'invoice_no' => $inv,
				'amount'     => $amount,
			]
		);

		PendingAllowance::begin( $order, 'ezpay', $amount, $refund_id );
		$result = Helper::post( '/Api/allowance_issue', $args );
		// 成功卻沒回折讓單號，也請店家查單號補上。
		if ( PendingAllowance::is_unclear( $result ) || ( $result['ok'] && empty( $result['data']['AllowanceNo'] ) ) ) {
			return PendingAllowance::hold( $order, 'ezpay' );
		}
		PendingAllowance::clear( $order, 'ezpay' );
		if ( ! $result['ok'] ) {
			$order->add_order_note(
				sprintf(
				/* translators: %s: error */
					__( 'The ezPay allowance failed: %s', 'moksa-for-woocommerce' ),
					$result['message'] ?? ''
				)
			);
			$order->save();
			return [
				'ok'      => false,
				'message' => $result['message'] ?? '',
			];
		}

		$data         = $result['data'] ?? [];
		$allowance_no = (string) ( $data['AllowanceNo'] ?? '' );

		self::remember( $order, $allowance_no, $amount );
		$order->add_order_note(
			sprintf(
			/* translators: 1: allowance no, 2: amount */
				__( 'ezPay allowance %1$s was issued for NT$%2$d', 'moksa-for-woocommerce' ),
				$allowance_no,
				$amount
			)
		);
		$order->save();

		return [
			'ok'           => true,
			'message'      => 'OK',
			'allowance_no' => $allowance_no,
		];
	}

	/** 已開的折讓；沒有清單的訂單只記得最後一筆，以它補上。 */
	public static function allowances( \WC_Order $order ): array {
		$list = $order->get_meta( Keys::EZPAY_INVOICE_ALLOWANCES );
		if ( is_array( $list ) ) {
			return $list;
		}
		$last = (int) $order->get_meta( Keys::EZPAY_INVOICE_ALLOWANCE_AMT );
		return $last > 0 ? [
			[
				'no'     => (string) $order->get_meta( Keys::EZPAY_INVOICE_ALLOWANCE_NO ),
				'amount' => $last,
			],
		] : [];
	}

	/** 把已成立的折讓記進清單，由呼叫端存檔。 */
	public static function remember( \WC_Order $order, string $allowance_no, int $amount ): void {
		$list   = self::allowances( $order );
		$list[] = [
			'no'     => $allowance_no,
			'amount' => $amount,
		];
		$order->update_meta_data( Keys::EZPAY_INVOICE_ALLOWANCES, $list );
		$order->update_meta_data( Keys::EZPAY_INVOICE_ALLOWANCE_NO, $allowance_no );
		$order->update_meta_data( Keys::EZPAY_INVOICE_ALLOWANCE_AMT, (string) $amount );
	}
}
