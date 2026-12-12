<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EzpayInvoice\Operations;

use Moksafowo\Modules\EzpayInvoice\Api\Helper;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 向 ezPay 查發票狀態，結果不覆蓋本地欄位。用發票號碼＋隨機碼查，比訂單編號加金額可靠。 */
final class Query {

	public static function run( \WC_Order $order ): array {
		$invoice_no = (string) $order->get_meta( Keys::EZPAY_INVOICE_NUMBER );
		$random     = (string) $order->get_meta( Keys::EZPAY_RANDOM_NUM );

		if ( '' === $invoice_no || '' === $random ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no invoice to look up yet.', 'moksa-for-woocommerce' ),
				'lines'   => [],
			];
		}

		$res = Helper::post(
			'/Api/invoice_search',
			[
				'RespondType'   => 'JSON',
				'Version'       => '1.3',
				'TimeStamp'     => (string) time(),
				'SearchType'    => '0',
				'InvoiceNumber' => $invoice_no,
				'RandomNum'     => $random,
			]
		);

		if ( empty( $res['ok'] ) ) {
			return [
				'ok'      => false,
				'message' => (string) ( $res['message'] ?? __( 'ezPay could not be reached.', 'moksa-for-woocommerce' ) ),
				'lines'   => [],
			];
		}

		$d = (array) ( $res['data'] ?? [] );

		$status_map = [
			'1' => __( 'Issued', 'moksa-for-woocommerce' ),
			'2' => __( 'Voided', 'moksa-for-woocommerce' ),
			'3' => __( 'Cancelled', 'moksa-for-woocommerce' ),
			'4' => __( 'Waiting to be issued', 'moksa-for-woocommerce' ),
		];
		$status     = (string) ( $d['InvoiceStatus'] ?? '' );

		return [
			'ok'      => true,
			'message' => $status_map[ $status ] ?? $status,
			'lines'   => array_filter(
				[
					__( 'Invoice number', 'moksa-for-woocommerce' ) => (string) ( $d['InvoiceNumber'] ?? $invoice_no ),
					__( 'Issuing status', 'moksa-for-woocommerce' ) => $status_map[ $status ] ?? $status,
					__( 'Issued at', 'moksa-for-woocommerce' )      => (string) ( $d['CreateTime'] ?? '' ),
					__( 'Invoice amount', 'moksa-for-woocommerce' ) => (string) ( $d['TotalAmt'] ?? '' ),
					__( 'Random code', 'moksa-for-woocommerce' )    => (string) ( $d['RandomNum'] ?? $random ),
				],
				static fn( string $v ): bool => '' !== $v
			),
		];
	}
}
