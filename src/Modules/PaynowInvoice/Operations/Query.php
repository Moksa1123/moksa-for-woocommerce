<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PaynowInvoice\Operations;

use Moksafowo\Modules\PaynowInvoice\Api\Helper;
use Moksafowo\Modules\PaynowInvoice\Api\Request;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 向 PayNow 查發票狀態，結果不覆蓋本地欄位。 */
final class Query {

	public static function run( \WC_Order $order ): array {
		$invoice_no = (string) $order->get_meta( Keys::PAYNOW_INVOICE_NUMBER );
		if ( '' === $invoice_no ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no invoice to look up yet.', 'moksa-for-woocommerce' ),
				'lines'   => [],
			];
		}

		$resp = Request::select_invoice( Helper::mem_cid(), Helper::mem_password(), $invoice_no );
		if ( empty( $resp['ok'] ) ) {
			return [
				'ok'      => false,
				'message' => (string) ( $resp['message'] ?? __( 'PayNow could not be reached.', 'moksa-for-woocommerce' ) ),
				'lines'   => [],
			];
		}

		$parts  = (array) ( $resp['parts'] ?? [] );
		$get    = static fn( int $i ): string => isset( $parts[ $i ] ) ? (string) $parts[ $i ] : '';
		$labels = [
			'開立' => __( 'Issued', 'moksa-for-woocommerce' ),
			'作廢' => __( 'Voided', 'moksa-for-woocommerce' ),
			'折讓' => __( 'Allowance', 'moksa-for-woocommerce' ),
		];

		return [
			'ok'      => true,
			'message' => __( 'PayNow holds this invoice.', 'moksa-for-woocommerce' ),
			'lines'   => array_filter(
				[
					__( 'Invoice number', 'moksa-for-woocommerce' ) => $invoice_no,
					__( 'Issuing status', 'moksa-for-woocommerce' ) => $labels[ $get( 0 ) ] ?? $get( 0 ),
					__( 'Invoice amount', 'moksa-for-woocommerce' ) => $get( 1 ),
					__( 'Unconfirmed allowance amount', 'moksa-for-woocommerce' ) => $get( 2 ),
					__( 'Confirmed allowance amount', 'moksa-for-woocommerce' ) => $get( 3 ),
				],
				static fn( string $v ): bool => '' !== $v
			),
		];
	}
}
