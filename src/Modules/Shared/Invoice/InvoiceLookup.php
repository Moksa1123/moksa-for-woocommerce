<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Modules\AmegoInvoice\Api\Request as AmegoRequest;
use Moksafowo\Modules\EcpayInvoice\Api\Helper as EcpayHelper;
use Moksafowo\Modules\EzpayInvoice\Api\Helper as EzpayHelper;
use Moksafowo\Modules\PaynowInvoice\Api\Helper as PaynowHelper;
use Moksafowo\Modules\PaynowInvoice\Api\Request as PaynowRequest;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 向發票服務查一張發票的實際狀態，只讀不寫訂單。速買配沒有查詢 API；PayNow 只能用發票號碼查。 */
final class InvoiceLookup {

	public const FOUND   = 'found';
	public const VOIDED  = 'voided';
	public const MISSING = 'missing';
	public const UNKNOWN = 'unknown';

	/** 能用開票時送的編號查回發票，而且同一編號不會開出第二張。 */
	public static function supports( string $provider ): bool {
		return in_array( $provider, [ 'ecpay', 'ezpay', 'amego' ], true );
	}

	/**
	 * 用開票時送的編號查。
	 *
	 * @param string $provider 發票服務代號。
	 * @param string $no       開票時送的編號。
	 * @param int    $amount   開票金額（ezPay 查詢要帶）。
	 * @return array{state:string,number?:string,random?:string,issued_at?:string,trans_no?:string}
	 */
	public static function by_order_no( string $provider, string $no, int $amount ): array {
		return match ( $provider ) {
			'ecpay' => self::ecpay( [ 'RelateNumber' => $no ] ),
			'ezpay' => self::ezpay(
				[
					'SearchType'      => '1',
					'MerchantOrderNo' => $no,
					'TotalAmt'        => (string) $amount,
				]
			),
			'amego' => self::amego(
				[
					'type'     => 'order',
					'order_id' => $no,
				]
			),
			default => [ 'state' => self::UNKNOWN ],
		};
	}

	/** 這張訂單的發票在對方那邊是否已作廢；查不到或不支援查詢都回 false。 */
	public static function is_voided( \WC_Order $order, string $provider ): bool {
		$row = match ( $provider ) {
			'ecpay'  => self::ecpay(
				[
					'InvoiceNo'   => (string) $order->get_meta( Keys::ECPAY_INVOICE_NUMBER ),
					'InvoiceDate' => EcpayHelper::invoice_date(
						(string) $order->get_meta( Keys::ECPAY_INVOICE_ISSUED_AT ),
						$order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : gmdate( 'Y-m-d' )
					),
				]
			),
			'ezpay'  => self::ezpay(
				[
					'SearchType'    => '0',
					'InvoiceNumber' => (string) $order->get_meta( Keys::EZPAY_INVOICE_NUMBER ),
					'RandomNum'     => (string) $order->get_meta( Keys::EZPAY_RANDOM_NUM ),
				]
			),
			'amego'  => self::amego(
				[
					'type'           => 'invoice',
					'invoice_number' => (string) $order->get_meta( Keys::AMEGO_INVOICE_NUMBER ),
				]
			),
			'paynow' => self::paynow( (string) $order->get_meta( Keys::PAYNOW_INVOICE_NUMBER ) ),
			default  => [ 'state' => self::UNKNOWN ],
		};
		return self::VOIDED === $row['state'];
	}

	private static function ecpay( array $query ): array {
		$result = EcpayHelper::post( '/B2CInvoice/GetIssue', [ 'MerchantID' => EcpayHelper::merchant_id() ] + $query );
		$data   = (array) ( $result['data'] ?? [] );
		// IIS_Invalid_Status 1＝已作廢；IIS_Issue_Status 0＝已註銷。
		$voided = '1' === (string) ( $data['IIS_Invalid_Status'] ?? '' ) || '0' === (string) ( $data['IIS_Issue_Status'] ?? '' );
		return self::row(
			$result,
			$voided,
			(string) ( $data['IIS_Number'] ?? '' ),
			(string) ( $data['IIS_Random_Number'] ?? '' ),
			(string) ( $data['IIS_Create_Date'] ?? '' )
		);
	}

	private static function ezpay( array $query ): array {
		$result = EzpayHelper::post(
			'/Api/invoice_search',
			[
				'RespondType' => 'JSON',
				'Version'     => '1.3',
				'TimeStamp'   => (string) time(),
			] + $query
		);
		$data   = (array) ( $result['data'] ?? [] );
		// 2＝已作廢。
		return self::row(
			$result,
			'2' === (string) ( $data['InvoiceStatus'] ?? '' ),
			(string) ( $data['InvoiceNumber'] ?? '' ),
			(string) ( $data['RandomNum'] ?? '' ),
			(string) ( $data['CreateTime'] ?? '' )
		) + [ 'trans_no' => (string) ( $data['InvoiceTransNo'] ?? '' ) ];
	}

	private static function amego( array $query ): array {
		$result = AmegoRequest::post( '/json/invoice_query', $query );
		$data   = $result['data']['data'] ?? [];
		$data   = is_array( $data ) ? $data : [];
		$types  = array_column( array_filter( (array) ( $data['wait'] ?? [] ), 'is_array' ), 'invoice_type' );
		$types  = array_merge( [ $data['invoice_type'] ?? '' ], $types );
		// 05 作廢、07 註銷，含已受理還在排隊的。
		$voided  = (bool) preg_grep( '/^[ACF]0[57]01$/', array_map( 'strval', $types ) );
		$created = (int) ( $data['create_date'] ?? 0 );
		return self::row(
			$result,
			$voided,
			(string) ( $data['invoice_number'] ?? '' ),
			(string) ( $data['random_number'] ?? '' ),
			gmdate( 'Y-m-d H:i:s', $created > 0 ? $created : time() )
		);
	}

	private static function paynow( string $number ): array {
		$result = PaynowRequest::select_invoice( PaynowHelper::mem_cid(), PaynowHelper::mem_password(), $number );
		return self::row( $result, '作廢' === ( $result['parts'][0] ?? '' ), $number, '', '' );
	}

	private static function row( array $result, bool $voided, string $number, string $random, string $issued_at ): array {
		if ( empty( $result['ok'] ) ) {
			return [ 'state' => PendingAllowance::is_unclear( $result ) ? self::UNKNOWN : self::MISSING ];
		}
		if ( '' === $number ) {
			return [ 'state' => self::UNKNOWN ];
		}
		return [
			'state'     => $voided ? self::VOIDED : self::FOUND,
			'number'    => $number,
			'random'    => $random,
			'issued_at' => $issued_at,
		];
	}

	private function __construct() {}
}
