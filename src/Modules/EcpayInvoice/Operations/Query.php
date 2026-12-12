<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayInvoice\Operations;

use Moksafowo\Modules\EcpayInvoice\Api\Helper;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 向綠界查發票狀態（API 逾時或在綠界後台作廢時站上不會知道）。結果寫進備註，不改本地資料。 */
final class Query {

	public static function run( \WC_Order $order ): array {
		$invoice_no = (string) $order->get_meta( Keys::ECPAY_INVOICE_NUMBER );
		if ( '' === $invoice_no ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no invoice to look up yet.', 'moksa-for-woocommerce' ),
			];
		}

		// 需要開立日期，沒有就用訂單日期。
		$issued_at = (string) $order->get_meta( Keys::ECPAY_INVOICE_ISSUED_AT );
		if ( '' === $issued_at ) {
			$created   = $order->get_date_created();
			$issued_at = $created ? $created->date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		}
		$invoice_date = substr( str_replace( '/', '-', $issued_at ), 0, 10 );

		$res = Helper::post(
			'/B2CInvoice/GetIssue',
			[
				'MerchantID'  => Helper::merchant_id(),
				'InvoiceNo'   => $invoice_no,
				'InvoiceDate' => $invoice_date,
			]
		);

		if ( empty( $res['ok'] ) ) {
			return [
				'ok'      => false,
				'message' => (string) ( $res['message'] ?? __( 'ECPay could not be reached.', 'moksa-for-woocommerce' ) ),
			];
		}

		$d = (array) ( $res['data'] ?? [] );
		// IIS_Invalid_Status 1＝已作廢；IIS_Issue_Status 0＝已註銷。
		$voided = '1' === (string) ( $d['IIS_Invalid_Status'] ?? '' ) || '0' === (string) ( $d['IIS_Issue_Status'] ?? '' );

		return [
			'ok'      => true,
			'message' => $voided
				? __( 'This invoice has been voided at ECPay.', 'moksa-for-woocommerce' )
				: __( 'This invoice is valid at ECPay.', 'moksa-for-woocommerce' ),
			'data'    => $d,
			'lines'   => array_filter(
				[
					__( 'Invoice number', 'moksa-for-woocommerce' ) => $invoice_no,
					__( 'Issued at', 'moksa-for-woocommerce' )      => (string) ( $d['IIS_Create_Date'] ?? '' ),
					__( 'Invoice amount', 'moksa-for-woocommerce' ) => (string) ( $d['IIS_Sales_Amount'] ?? '' ),
					__( 'Random code', 'moksa-for-woocommerce' )    => (string) ( $d['IIS_Random_Number'] ?? '' ),
					__( 'Void status', 'moksa-for-woocommerce' )    => $voided ? __( 'Voided', 'moksa-for-woocommerce' ) : __( 'Not voided', 'moksa-for-woocommerce' ),
				],
				static fn( string $v ): bool => '' !== $v
			),
		];
	}
}
