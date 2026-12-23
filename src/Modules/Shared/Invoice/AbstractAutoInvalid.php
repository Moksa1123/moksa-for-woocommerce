<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\RetryQueue;

defined( 'ABSPATH' ) || exit;

abstract class AbstractAutoInvalid {

	public const BUFFER_SECONDS = 120;

	/** 訂單一直被別的發票動作佔用時，每次重試前等幾分鐘；用完就請店家處理。 */
	private const RETRY_DELAYS = [ 1, 5, 15, 60, 180 ];

	abstract protected static function hook_name(): string;

	abstract protected static function provider_label(): string;

	abstract protected static function invoice_number_meta_key(): string;

	abstract protected static function scheduled_meta_key(): string;

	abstract protected static function deferred_issue_hook_name(): string;

	/** @return array{ok:bool,message?:string,waiting?:bool} waiting 表示已排好稍後再試。 */
	abstract protected static function invoke_invalid( \WC_Order $order, string $reason ): array;

	protected static function is_real_invoice_number( string $invoice_no ): bool {
		return '' !== $invoice_no;
	}

	public static function schedule( int $order_id ): void {
		// 還沒開發票也沒排定開立就沒有東西可作廢（例如付款失敗後顧客重付成功）。
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$has_invoice   = static::is_real_invoice_number( (string) $order->get_meta( static::invoice_number_meta_key() ) );
		$has_scheduled = '' !== static::scheduled_meta_key() && '' !== (string) $order->get_meta( static::scheduled_meta_key() );
		if ( ! $has_invoice && ! $has_scheduled ) {
			return;
		}

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			static::run( $order_id );
			return;
		}
		$hook = static::hook_name();
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, [ $order_id ], 'moksa-for-woocommerce' ) ) {
			return;
		}
		as_schedule_single_action( time() + static::BUFFER_SECONDS, $hook, [ $order_id ], 'moksa-for-woocommerce' );
	}

	/** 排程的回呼；$attempt 是第幾次重試，第一次執行沒有這個參數。 */
	public static function run_scheduled( $order_id, $attempt = 0 ): void {
		static::run( absint( $order_id ), false, absint( $attempt ) );
	}

	public static function run( int $order_id, bool $from_refund_flow = false, int $attempt = 0 ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// 走過退款流程的單由 Refund\InvoiceSync 決定作廢或折讓，這裡不再自動作廢。
		if ( ! $from_refund_flow && 'refunded' === $order->get_status() && 'yes' === $order->get_meta( \Moksafowo\Order\Meta\Keys::REFUND_FLOW ) ) {
			return;
		}

		$status = $order->get_status();
		if ( ! in_array( $status, [ 'cancelled', 'refunded', 'failed' ], true ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: provider label */
					__( 'Automatic voiding of the %1$s invoice was cancelled because the order is no longer cancelled or refunded.', 'moksa-for-woocommerce' ),
					static::provider_label()
				)
			);
			$order->save();
			return;
		}

		$invoice_no   = (string) $order->get_meta( static::invoice_number_meta_key() );
		$scheduled_at = '' !== static::scheduled_meta_key() ? (string) $order->get_meta( static::scheduled_meta_key() ) : '';

		if ( static::is_real_invoice_number( $invoice_no ) ) {
			// 作廢會一併作廢折讓、改寫折讓清單，跟開折讓用同一把訂單鎖；拿不到就晚點再跑，次數用完請店家處理。
			$done = InvoiceLock::with(
				$order_id,
				static fn(): array => static::invoke_invalid( IssueGuard::fresh( $order ), static::reason_for_status( $status ) )
			);
			if ( null === $done && ! RetryQueue::next( static::hook_name(), [ $order_id ], $attempt + 1, self::RETRY_DELAYS ) ) {
				self::give_up( $order_id, $invoice_no );
			}
			if ( null !== $done ) {
				self::report_failure( $order_id, $invoice_no, $done );
			}
			return;
		}

		if ( '' !== $scheduled_at && '' !== static::deferred_issue_hook_name() ) {
			$cancelled = false;
			if ( function_exists( 'as_unschedule_action' ) ) {
				$cancelled = (bool) as_unschedule_action( static::deferred_issue_hook_name(), [ $order_id ], 'moksa-for-woocommerce' );
			}
			if ( '' !== static::scheduled_meta_key() ) {
				$order->delete_meta_data( static::scheduled_meta_key() );
			}
			$order->add_order_note(
				$cancelled
					? sprintf(
						/* translators: 1: provider label */
						__( 'The scheduled %1$s invoice was cancelled because the order was refunded or cancelled.', 'moksa-for-woocommerce' ),
						static::provider_label()
					)
					: sprintf(
						/* translators: 1: provider label */
						__( 'The scheduled %1$s invoice could not be cancelled, or the schedule had already run — please check it in the %1$s dashboard.', 'moksa-for-woocommerce' ),
						static::provider_label()
					)
			);
			$order->save();
		}
	}

	/**
	 * 作廢沒成功、也沒有排好再試：列入後台的核對清單。備註由作廢程式寫。
	 *
	 * @param int    $order_id   訂單 ID。
	 * @param string $invoice_no 發票號碼。
	 * @param array  $result     作廢程式的回傳。
	 */
	public static function report_failure( int $order_id, string $invoice_no, array $result ): void {
		if ( ! empty( $result['ok'] ) || ! empty( $result['waiting'] ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			PaymentReview::add_unvoided( $order, $invoice_no, (string) ( $result['message'] ?? '' ) );
		}
	}

	/** 發票還有效，訂單卻已取消：寫備註並列入後台的核對清單。 */
	private static function give_up( int $order_id, string $invoice_no ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: provider label, 2: invoice number */
				__( '%1$s invoice %2$s was not voided automatically, because another invoice request for this order was still running each time. The invoice is still valid. Please void it in the invoice box on this page.', 'moksa-for-woocommerce' ),
				static::provider_label(),
				$invoice_no
			)
		);
		PaymentReview::add_unvoided( $order, $invoice_no );
	}

	protected static function reason_for_status( string $status ): string {
		return match ( $status ) {
			'refunded'  => __( 'Order refunded (voided automatically)', 'moksa-for-woocommerce' ),
			'cancelled' => __( 'Order cancelled (voided automatically)', 'moksa-for-woocommerce' ),
			'failed'    => __( 'Order failed (voided automatically)', 'moksa-for-woocommerce' ),
			default     => __( 'Order status changed (voided automatically)', 'moksa-for-woocommerce' ),
		};
	}
}
