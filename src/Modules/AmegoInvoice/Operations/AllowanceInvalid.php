<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\AmegoInvoice\Operations;

use Moksafowo\Modules\AmegoInvoice\Api\Request;
use Moksafowo\Modules\Shared\Invoice\AllowanceVoid;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 開過折讓的發票要先作廢折讓；光貿是排隊處理，見 Invalid::RETRY_HOOK。 */
final class AllowanceInvalid {

	/** 有些訂單只存了最後一張折讓編號，清單空的時以它補上。 */
	public static function allowances( \WC_Order $order ): array {
		$list = $order->get_meta( Keys::AMEGO_INVOICE_ALLOWANCES );
		if ( is_array( $list ) && ! empty( $list ) ) {
			return array_values( $list );
		}
		$legacy = (string) $order->get_meta( Keys::AMEGO_INVOICE_ALLOWANCE_NO );
		if ( '' === $legacy ) {
			return [];
		}
		return [
			[
				'no'     => $legacy,
				'amount' => (int) $order->get_meta( Keys::AMEGO_INVOICE_ALLOWANCE_AMT ),
				'voided' => false,
			],
		];
	}

	public static function run( \WC_Order $order, string $allowance_no, string $reason ): array {
		$inv = (string) $order->get_meta( Keys::AMEGO_INVOICE_NUMBER );
		if ( '' === $inv || '' === $allowance_no ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no allowance to void.', 'moksa-for-woocommerce' ),
			];
		}

		unset( $reason );
		$result = Request::post(
			'/json/g0501',
			[
				[ 'CancelAllowanceNumber' => $allowance_no ],
			]
		);
		// 4050141、4050132 視同已作廢；4050131 開立中，回 retry 讓呼叫端再試。
		$code = (int) ( $result['code'] ?? 0 );
		if ( ! $result['ok'] && 4050131 === $code ) {
			return [
				'ok'      => false,
				'retry'   => true,
				'message' => $result['message'],
			];
		}
		if ( ! $result['ok'] && ! in_array( $code, [ 4050141, 4050132 ], true ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: allowance number, 2: error message */
					__( 'Amego allowance %1$s could not be voided: %2$s', 'moksa-for-woocommerce' ),
					$allowance_no,
					$result['message']
				)
			);
			$order->save();
			return [
				'ok'      => false,
				'message' => $result['message'],
			];
		}

		$list = self::allowances( $order );
		foreach ( $list as &$row ) {
			if ( (string) ( $row['no'] ?? '' ) === $allowance_no ) {
				$row['voided'] = true;
			}
		}
		unset( $row );
		$order->update_meta_data( Keys::AMEGO_INVOICE_ALLOWANCES, $list );
		$order->add_order_note(
			sprintf(
				/* translators: %s: allowance number */
				__( 'Amego allowance %s was voided', 'moksa-for-woocommerce' ),
				$allowance_no
			)
		);
		$order->save();
		return [
			'ok'      => true,
			'message' => $result['message'],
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
