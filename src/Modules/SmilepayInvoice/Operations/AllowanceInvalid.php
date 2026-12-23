<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayInvoice\Operations;

use Moksafowo\Modules\SmilepayInvoice\Api\Helper;
use Moksafowo\Modules\Shared\Invoice\AllowanceVoid;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 開過折讓的發票要先作廢折讓，速買配才肯作廢發票。 */
final class AllowanceInvalid {

	/** 有些訂單只存了最後一張折讓編號，清單空的時以它補上。 */
	public static function allowances( \WC_Order $order ): array {
		$list = $order->get_meta( Keys::SMILEPAY_INVOICE_ALLOWANCES );
		if ( is_array( $list ) && ! empty( $list ) ) {
			return array_values( $list );
		}
		$last = (string) $order->get_meta( Keys::SMILEPAY_INVOICE_ALLOWANCE_NO );
		if ( '' === $last ) {
			return [];
		}
		return [
			[
				'no'     => $last,
				'amount' => (int) $order->get_meta( Keys::SMILEPAY_INVOICE_ALLOWANCE_AMT ),
				'date'   => '',
				'voided' => false,
			],
		];
	}

	public static function run( \WC_Order $order, string $allowance_no, string $reason ): array {
		$row = null;
		foreach ( self::allowances( $order ) as $candidate ) {
			if ( (string) ( $candidate['no'] ?? '' ) === $allowance_no ) {
				$row = $candidate;
				break;
			}
		}
		if ( '' === $allowance_no || null === $row ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no allowance to void.', 'moksa-for-woocommerce' ),
			];
		}
		if ( ! empty( $row['voided'] ) ) {
			return [
				'ok'      => true,
				'message' => 'OK',
			];
		}

		$args   = array_merge(
			[
				'Grvc'       => Helper::grvc(),
				'Verify_key' => Helper::verify_key(),
			],
			self::build_args( $allowance_no, (string) ( $row['date'] ?? '' ), $reason )
		);
		$result = Helper::post( Helper::PATH_INVALID, $args );
		if ( empty( $result['ok'] ) ) {
			$message = sprintf(
				/* translators: 1: error message, 2: status code */
				__( '%1$s (%2$s)', 'moksa-for-woocommerce' ),
				(string) ( $result['message'] ?? '' ),
				(string) ( $result['status'] ?? '' )
			);
			$order->add_order_note(
				sprintf(
					/* translators: 1: allowance number, 2: error message */
					__( 'SmilePay allowance %1$s could not be voided: %2$s', 'moksa-for-woocommerce' ),
					$allowance_no,
					$message
				)
			);
			$order->save();
			return [
				'ok'      => false,
				'message' => $message,
			];
		}

		$list = self::allowances( $order );
		foreach ( $list as &$item ) {
			if ( (string) ( $item['no'] ?? '' ) === $allowance_no ) {
				$item['voided'] = true;
			}
		}
		unset( $item );
		$order->update_meta_data( Keys::SMILEPAY_INVOICE_ALLOWANCES, $list );
		$order->add_order_note(
			sprintf(
				/* translators: %s: allowance number */
				__( 'SmilePay allowance %s was voided', 'moksa-for-woocommerce' ),
				$allowance_no
			)
		);
		$order->save();
		return [
			'ok'      => true,
			'message' => 'OK',
		];
	}

	/**
	 * 作廢折讓單的欄位（不含帳號）。
	 *
	 * @param string $allowance_no 折讓單號碼。
	 * @param string $date         折讓日期 Y-m-d。
	 * @param string $reason       作廢原因。
	 */
	public static function build_args( string $allowance_no, string $date, string $reason ): array {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			$reason = __( 'Allowance cancelled', 'moksa-for-woocommerce' );
		}
		return [
			'types'           => 'CancelAllowance',
			'AllowanceNumber' => $allowance_no,
			'AllowanceDate'   => str_replace( '-', '/', $date ),
			'CancelReason'    => mb_substr( $reason, 0, 20 ),
		];
	}

	/** 任何一張失敗就停下，不作廢發票，備註記下已作廢和失敗的折讓單。 */
	public static function void_all( \WC_Order $order, string $reason ): array {
		$result = AllowanceVoid::run_all(
			self::allowances( $order ),
			static fn( string $no ): array => self::run( $order, $no, $reason )
		);
		if ( ! $result['ok'] && ! $result['retry'] ) {
			$order->add_order_note( AllowanceVoid::stop_note( $result ) );
			$order->save();
		}
		return $result;
	}
}
