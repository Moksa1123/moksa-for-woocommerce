<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

defined( 'ABSPATH' ) || exit;

abstract class AbstractAutoInvalid {

	public const BUFFER_SECONDS = 120;

	abstract protected static function hook_name(): string;

	abstract protected static function provider_label(): string;

	abstract protected static function invoice_number_meta_key(): string;

	abstract protected static function scheduled_meta_key(): string;

	abstract protected static function deferred_issue_hook_name(): string;

	abstract protected static function invoke_invalid( \WC_Order $order, string $reason ): void;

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

	public static function run( int $order_id, bool $from_refund_flow = false ): void {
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
			// 作廢會一併作廢折讓、改寫折讓清單，跟開折讓用同一把訂單鎖；拿不到就晚點再跑。
			$done = InvoiceLock::with(
				$order_id,
				static function () use ( $order, $status ): bool {
					static::invoke_invalid( IssueGuard::fresh( $order ), static::reason_for_status( $status ) );
					return true;
				}
			);
			if ( null === $done && function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, static::hook_name(), [ $order_id ], 'moksa-for-woocommerce' );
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

	protected static function reason_for_status( string $status ): string {
		return match ( $status ) {
			'refunded'  => __( 'Order refunded (voided automatically)', 'moksa-for-woocommerce' ),
			'cancelled' => __( 'Order cancelled (voided automatically)', 'moksa-for-woocommerce' ),
			'failed'    => __( 'Order failed (voided automatically)', 'moksa-for-woocommerce' ),
			default     => __( 'Order status changed (voided automatically)', 'moksa-for-woocommerce' ),
		};
	}
}
