<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayInvoice\Operations;

use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Modules\SmilepayInvoice\Api\Helper;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 速買配折讓：賣方開立，單一明細，金額含稅拆成未稅＋稅額。 */
final class Allowance {

	public static function run( \WC_Order $order, int $amount, int $refund_id = 0 ): array {
		$inv = (string) $order->get_meta( Keys::SMILEPAY_INVOICE_NUMBER );
		if ( ! preg_match( '/^[A-Z]{2}[0-9]{8}$/', $inv ) ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no SmilePay invoice to raise an allowance against.', 'moksa-for-woocommerce' ),
			];
		}
		if ( '' !== (string) $order->get_meta( Keys::SMILEPAY_INVOICE_INVALID_AT ) ) {
			return [
				'ok'      => false,
				'message' => __( 'The SmilePay invoice was voided.', 'moksa-for-woocommerce' ),
			];
		}
		if ( $amount <= 0 ) {
			return [
				'ok'      => false,
				'message' => __( 'The allowance amount must be greater than 0.', 'moksa-for-woocommerce' ),
			];
		}
		$issued_at = (string) $order->get_meta( Keys::SMILEPAY_INVOICE_DATE );
		if ( '' === $issued_at ) {
			return [
				'ok'      => false,
				'message' => __( 'The SmilePay invoice date for this order was not found, so an allowance cannot be raised here. Please raise it in the SmilePay dashboard.', 'moksa-for-woocommerce' ),
			];
		}

		$item_name = '';
		foreach ( $order->get_items() as $item ) {
			$item_name = (string) $item->get_name();
			break;
		}

		$now  = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Taipei' ) );
		$args = array_merge(
			[
				'Grvc'       => Helper::grvc(),
				'Verify_key' => Helper::verify_key(),
			],
			self::build_args( $inv, $issued_at, $amount, $item_name, self::allowance_number( $order->get_id(), $now->getTimestamp() ), $now, self::untaxed( $amount, AllowanceInvalid::allowances( $order ) ) )
		);

		Helper::log(
			'allowance request',
			[
				'order_id' => $order->get_id(),
				'invoice'  => $inv,
				'amount'   => $amount,
			]
		);

		PendingAllowance::begin(
			$order,
			'smilepay',
			$amount,
			$refund_id,
			[
				'no'      => $args['AllowanceNumber'],
				'untaxed' => (int) $args['Amount'],
				'date'    => $args['AllowanceDate'],
			]
		);
		$result = Helper::post( Helper::PATH_ALLOWANCE, $args );
		if ( PendingAllowance::is_unclear( $result ) ) {
			return PendingAllowance::hold( $order, 'smilepay' );
		}
		PendingAllowance::clear( $order, 'smilepay' );

		$parsed = self::parse_result( $result, $args['AllowanceNumber'] );
		if ( ! $parsed['ok'] ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message */
					__( 'The SmilePay allowance failed: %s', 'moksa-for-woocommerce' ),
					$parsed['message']
				)
			);
			$order->save();
			return $parsed;
		}

		$allowance_no = $parsed['allowance_no'];
		self::remember( $order, $allowance_no, $amount, (int) $args['Amount'], $args['AllowanceDate'] );
		$order->add_order_note(
			sprintf(
				/* translators: 1: allowance number, 2: amount */
				__( 'SmilePay allowance %1$s was issued for NT$%2$d', 'moksa-for-woocommerce' ),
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

	/** 把已成立的折讓記進清單，由呼叫端存檔。 */
	public static function remember( \WC_Order $order, string $allowance_no, int $amount, int $untaxed, string $date ): void {
		$list   = AllowanceInvalid::allowances( $order );
		$list[] = [
			'no'      => $allowance_no,
			'amount'  => $amount,
			'untaxed' => $untaxed,
			'date'    => $date,
			'voided'  => false,
		];
		$order->update_meta_data( Keys::SMILEPAY_INVOICE_ALLOWANCES, $list );
		$order->update_meta_data( Keys::SMILEPAY_INVOICE_ALLOWANCE_NO, $allowance_no );
		$order->update_meta_data( Keys::SMILEPAY_INVOICE_ALLOWANCE_AMT, (string) $amount );
	}

	/**
	 * 送給速買配的折讓欄位（不含帳號）。
	 *
	 * @param string             $invoice_no   發票號碼。
	 * @param string             $issued_at    發票開立時間（台灣時間 Y-m-d H:i:s）。
	 * @param int                $amount       含稅折讓金額。
	 * @param string             $item_name    明細名稱。
	 * @param string             $allowance_no 折讓單號碼。
	 * @param \DateTimeImmutable $now          台灣時間的現在。
	 * @param int                $untaxed      其中的未稅金額。
	 */
	public static function build_args( string $invoice_no, string $issued_at, int $amount, string $item_name, string $allowance_no, \DateTimeImmutable $now, int $untaxed ): array {
		$invoice_day = substr( $issued_at, 0, 10 );
		// 折讓日不能早於發票日。
		$allowance_day = max( $now->format( 'Y-m-d' ), $invoice_day );
		// 單價、金額要未稅，稅額另列。
		$tax = $amount - $untaxed;

		return [
			'InvoiceNumber'   => $invoice_no,
			'InvoiceDate'     => str_replace( '-', '/', $invoice_day ),
			'AllowanceNumber' => $allowance_no,
			'AllowanceDate'   => $allowance_day,
			'AllowanceType'   => '2',
			'Description'     => self::description( $item_name ),
			'Quantity'        => '1',
			'UnitPrice'       => (string) $untaxed,
			'Unit'            => '',
			'Amount'          => (string) $untaxed,
			'Tax'             => (string) $tax,
			'TaxType'         => '1',
		];
	}

	/**
	 * 這張折讓的未稅金額：用累計折讓算，再扣掉前幾張已用的。
	 * 每張各自四捨五入，加起來會超過發票的未稅金額。
	 *
	 * @param int   $amount 這張的含稅金額。
	 * @param array $issued 已開的折讓；沒有未稅金額的舊資料用含稅金額換算，已作廢的不算。
	 */
	public static function untaxed( int $amount, array $issued ): int {
		$total = $amount;
		$used  = 0;
		foreach ( $issued as $row ) {
			if ( ! empty( $row['voided'] ) ) {
				continue;
			}
			$row_amount = (int) ( $row['amount'] ?? 0 );
			$total     += $row_amount;
			$used      += (int) ( $row['untaxed'] ?? round( $row_amount / 1.05 ) );
		}
		return max( 0, min( $amount, (int) round( $total / 1.05 ) - $used ) );
	}

	/** 最多 15 個英數字，同一張單一秒內不會重複。 */
	public static function allowance_number( int $order_id, int $timestamp ): string {
		return 'A' . substr( (string) $order_id, -8 ) . substr( (string) $timestamp, -6 );
	}

	/** 明細不能有符號；欄位以「|」分隔。 */
	public static function description( string $name ): string {
		$clean = trim( (string) preg_replace( '/[^\p{L}\p{N} ]+/u', ' ', $name ) );
		$clean = (string) preg_replace( '/ {2,}/', ' ', $clean );
		return '' === $clean ? '商品折讓' : mb_substr( $clean, 0, 100 );
	}

	/**
	 * 速買配回應轉成結果；成功但沒回折讓單號時用送出的號碼。
	 *
	 * @param array  $result Helper::post() 的回傳。
	 * @param string $sent_no 送出的折讓單號碼。
	 */
	public static function parse_result( array $result, string $sent_no ): array {
		if ( empty( $result['ok'] ) ) {
			return [
				'ok'      => false,
				'message' => sprintf(
					/* translators: 1: error message, 2: status code */
					__( '%1$s (%2$s)', 'moksa-for-woocommerce' ),
					(string) ( $result['message'] ?? '' ),
					(string) ( $result['status'] ?? '' )
				),
			];
		}
		$no = (string) ( $result['data']['AllowanceNumber'] ?? '' );
		return [
			'ok'           => true,
			'message'      => 'OK',
			'allowance_no' => '' !== $no ? $no : $sent_no,
		];
	}
}
