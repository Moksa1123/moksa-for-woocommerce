<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\AmegoInvoice\Operations;

use Moksafowo\Modules\AmegoInvoice\Api\Helper;
use Moksafowo\Modules\AmegoInvoice\Api\Request;
use Moksafowo\Modules\Shared\Invoice\InvoiceLock;
use Moksafowo\Modules\Shared\Invoice\IssueGuard;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class Invalid {

	public const RETRY_HOOK = 'moksafowo_amego_invoice_retry_invalid';

	private const RETRY_INTERVAL = 30 * MINUTE_IN_SECONDS;

	private const RETRY_MAX = 8;

	/**
	 * 折讓作廢處理完之前發票作廢會被拒，隔一段時間再試。
	 *
	 * @param int    $order_id 訂單 ID。
	 * @param string $reason   作廢原因。
	 * @param int    $attempt  第幾次。
	 * @param string $target   要作廢的發票號碼；訂單已換成別張發票就不做。
	 */
	public static function retry( int $order_id, string $reason = '', int $attempt = 1, string $target = '' ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$result = InvoiceLock::with(
			$order_id,
			static function () use ( $order, $reason, $attempt, $target ): array {
				$current    = IssueGuard::fresh( $order );
				$invoice_no = (string) $current->get_meta( Keys::AMEGO_INVOICE_NUMBER );
				if ( $current->get_meta( Keys::AMEGO_INVOICE_INVALID_AT ) || ( '' !== $target && $target !== $invoice_no ) ) {
					return [ 'ok' => true ];
				}
				return self::run( $current, $reason, $attempt ) + [ 'invoice_no' => $invoice_no ];
			}
		);
		if ( null === $result ) {
			as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS, self::RETRY_HOOK, [ $order_id, $reason, $attempt, $target ], 'moksa-for-woocommerce' );
			return;
		}
		AutoInvalid::report_failure( $order_id, (string) ( $result['invoice_no'] ?? $target ), $result );
	}

	/** 到上限回 null，呼叫端照一般失敗處理。 */
	private static function schedule_retry( \WC_Order $order, string $invoice_no, string $reason, int $attempt ): ?array {
		if ( $attempt >= self::RETRY_MAX || ! function_exists( 'as_schedule_single_action' ) ) {
			return null;
		}
		if ( 0 === $attempt ) {
			// 同一張發票只留一條重試。
			for ( $i = 1; $i <= self::RETRY_MAX; $i++ ) {
				as_unschedule_all_actions( self::RETRY_HOOK, [ $order->get_id(), $reason, $i, $invoice_no ], 'moksa-for-woocommerce' );
			}
		}
		as_schedule_single_action( time() + self::RETRY_INTERVAL, self::RETRY_HOOK, [ $order->get_id(), $reason, $attempt + 1, $invoice_no ], 'moksa-for-woocommerce' );
		if ( 0 === $attempt ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: invoice number */
					__( 'The Amego allowance void is still being processed. Invoice #%s will be voided automatically once it finishes.', 'moksa-for-woocommerce' ),
					$invoice_no
				)
			);
			$order->save();
		}
		return [
			'ok'      => false,
			'waiting' => true,
			'message' => __( 'The allowance void is still being processed by Amego. The invoice will be voided automatically shortly.', 'moksa-for-woocommerce' ),
		];
	}

	public static function run( \WC_Order $order, string $reason = '', int $attempt = 0 ): array {
		$invoice_no = (string) $order->get_meta( Keys::AMEGO_INVOICE_NUMBER );
		if ( '' === $invoice_no || 'zero' === $invoice_no || 'negative' === $invoice_no ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no Amego invoice to void.', 'moksa-for-woocommerce' ),
			];
		}
		if ( $order->get_meta( Keys::AMEGO_INVOICE_INVALID_AT ) ) {
			return [
				'ok'      => false,
				'message' => __( 'This invoice has already been voided.', 'moksa-for-woocommerce' ),
			];
		}

		$pending = PendingAllowance::blocks_void( $order, 'amego' );
		if ( null !== $pending ) {
			return $pending;
		}

		Helper::log(
			'invalid request',
			[
				'order_id'   => $order->get_id(),
				'invoice_no' => $invoice_no,
				'reason'     => $reason,
			]
		);

		// 有效折讓還在時不能作廢發票（3050141）。
		$voided = AllowanceInvalid::void_all( $order, $reason );
		if ( ! $voided['ok'] ) {
			return ! empty( $voided['retry'] )
				? ( self::schedule_retry( $order, $invoice_no, $reason, $attempt ) ?? $voided )
				: $voided;
		}

		$resp = Request::post(
			'/json/f0501',
			[
				[ 'CancelInvoiceNumber' => $invoice_no ],
			]
		);

		// 3050141：折讓作廢還在排隊（約 1～1.5 小時）；3050131：發票還在處理中。都晚點再試。
		if ( ! $resp['ok'] && in_array( (int) ( $resp['code'] ?? 0 ), [ 3050141, 3050131 ], true ) ) {
			$pending = self::schedule_retry( $order, $invoice_no, $reason, $attempt );
			if ( null !== $pending ) {
				return $pending;
			}
		}

		// 沒收到答覆或說不能作廢時，先看對方那邊是不是已經作廢。
		if ( ! $resp['ok'] && ! \Moksafowo\Modules\Shared\Invoice\InvoiceLookup::is_voided( $order, 'amego' ) ) {
			$msg = sprintf(
				/* translators: 1: invoice number, 2: error */
				__( 'The Amego invoice could not be voided (#%1$s): %2$s', 'moksa-for-woocommerce' ),
				$invoice_no,
				$resp['message']
			);
			$order->add_order_note( $msg );
			$order->save();
			return [
				'ok'      => false,
				'message' => $msg,
			];
		}

		$order->update_meta_data( Keys::AMEGO_INVOICE_INVALID_AT, current_time( 'mysql' ) );
		$order->update_meta_data( Keys::AMEGO_INVOICE_INVALID_REASON, $reason );
		$order->add_order_note(
			sprintf(
			/* translators: 1: invoice number, 2: reason */
				__( 'Amego invoice #%1$s was voided: %2$s', 'moksa-for-woocommerce' ),
				$invoice_no,
				'' !== $reason ? $reason : __( 'No reason given', 'moksa-for-woocommerce' )
			)
		);
		$order->save();
		return [
			'ok'      => true,
			'message' => $invoice_no,
		];
	}
}
