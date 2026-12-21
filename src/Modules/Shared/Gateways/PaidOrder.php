<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Logging\Logger;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

// WC 允許已取消訂單被標成已付款；這裡改成保留並寫備註，之後同一張單的通知都不動。
final class PaidOrder {

	// 測試模式的通知一律轉保留：公開測試金鑰讓簽章擋不住。回 true 表示真的標成已付款。
	public static function complete( \WC_Order $order, string $transaction_id = '', bool $sandbox = false ): bool {
		// 背景通知和顧客返回可能同時到，不鎖會各自入帳（庫存扣兩次）；測試模式也鎖，備註和信才不會重複。
		$lock = 'moksafowo_paid_' . $order->get_id();
		if ( $sandbox ) {
			if ( ! \Moksafowo\Modules\Shared\Lock::acquire_wait( $lock, 120, 50, 200 ) ) {
				return false;
			}
			try {
				self::hold_sandbox( self::reload( $order ), $transaction_id );
			} finally {
				\Moksafowo\Modules\Shared\Lock::release( $lock );
			}
			return false;
		}
		if ( ! \Moksafowo\Modules\Shared\Lock::acquire_wait( $lock, 120, 50, 200 ) ) {
			// 已回應金流商就不會再送，所以排一次重試，以防持鎖的請求中途中斷。
			Logger::warning( 'payment-callback', 'payment already being recorded by another request — retry scheduled', [ 'order_id' => $order->get_id() ] );
			self::schedule_retry( $order->get_id(), $transaction_id );
			return false;
		}
		try {
			$fresh = self::reload( $order );
			if ( $fresh->is_paid() ) {
				return false;
			}
			$held = 'yes' === $fresh->get_meta( Keys::PAID_AFTER_CANCEL ) && $fresh->has_status( 'on-hold' );
			if ( ! $held && ! $fresh->has_status( 'cancelled' ) ) {
				$order->payment_complete( $transaction_id );
				return true;
			}
			self::hold_after_cancel( $order, $held, $transaction_id );
			return false;
		} finally {
			\Moksafowo\Modules\Shared\Lock::release( $lock );
		}
	}

	public const RETRY_HOOK = 'moksafowo_paid_order_retry';

	private static function schedule_retry( int $order_id, string $transaction_id ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = [ $order_id, $transaction_id ];
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::RETRY_HOOK, $args, 'moksa-for-woocommerce' ) ) {
			return;
		}
		// 等鎖過期（120 秒）之後。
		as_schedule_single_action( time() + 3 * MINUTE_IN_SECONDS, self::RETRY_HOOK, $args, 'moksa-for-woocommerce' );
	}

	// 簽章與金額已在呼叫前驗過；只處理還在等付款的單。
	public static function retry( $order_id, $transaction_id = '' ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order || $order->is_paid() || ! $order->has_status( [ 'pending', 'on-hold' ] ) ) {
			return;
		}
		if ( self::complete( $order, (string) $transaction_id ) ) {
			$order->add_order_note( __( 'The payment was recorded by a scheduled retry because another request was handling this order when the payment notice arrived.', 'moksa-for-woocommerce' ) );
		}
	}

	// 顧客被扣兩次：訂單不動，寫備註並寄信給站長；測試模式只記 log。
	public static function duplicate_payment( \WC_Order $order, string $provider, string $transaction_id, bool $sandbox = false ): void {
		$context = [
			'order_id'       => $order->get_id(),
			'transaction_id' => $transaction_id,
		];
		if ( $sandbox ) {
			Logger::warning( 'payment-callback', 'test-mode notice reported another successful payment for a paid order — logged only', $context );
			return;
		}
		$seen = array_filter( explode( ',', (string) $order->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) ) );
		if ( '' === $transaction_id || in_array( $transaction_id, $seen, true ) ) {
			return;
		}
		if ( count( $seen ) >= 20 ) {
			Logger::warning( 'payment-callback', 'too many extra payments reported for one order — not recorded', $context );
			return;
		}
		$seen[] = $transaction_id;
		$order->update_meta_data( Keys::DUPLICATE_PAYMENT_ALERTED, implode( ',', $seen ) );
		$message = sprintf(
			/* translators: 1: payment provider name, 2: order number, 3: transaction ID of the extra payment, 4: transaction ID the order was paid with */
			__( '%1$s reported another successful payment for order #%2$s, which was already paid. The customer may have been charged twice. Extra transaction: %3$s (the order was paid with %4$s). The order was not changed. Check the payment in the %1$s dashboard and refund the extra one.', 'moksa-for-woocommerce' ),
			$provider,
			$order->get_order_number(),
			$transaction_id,
			(string) $order->get_transaction_id()
		);
		$order->add_order_note( $message );
		$order->save();
		Logger::warning( 'payment-callback', 'another successful payment reported for a paid order', $context );
		// 同一張單一小時最多寄一封；之後的每一筆都已寫在訂單備註。
		$mail_key = 'moksafowo_dup_mail_' . $order->get_id();
		if ( false !== get_transient( $mail_key ) ) {
			return;
		}
		set_transient( $mail_key, 1, HOUR_IN_SECONDS );
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$mailer  = WC()->mailer();
			$subject = sprintf(
				/* translators: %s: order number */
				__( 'Order #%s may have been charged twice', 'moksa-for-woocommerce' ),
				$order->get_order_number()
			);
			$body = '<p>' . esc_html( $message ) . '</p><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'moksa-for-woocommerce' ) . '</a></p>';
			$mailer->send( (string) get_option( 'admin_email' ), $subject, $mailer->wrap_message( $subject, $body ) );
		}
	}

	/** 已付款訂單的同一筆交易金額不同：訂單不動，寫備註並通知站長（測試模式不寄信）。 */
	public static function amount_mismatch( \WC_Order $order, string $provider, string $transaction_id, int $amount, bool $sandbox = false ): void {
		$context = [
			'order_id'       => $order->get_id(),
			'transaction_id' => $transaction_id,
			'amount'         => $amount,
		];
		$entry   = $transaction_id . ':' . $amount;
		$seen    = array_filter( explode( ',', (string) $order->get_meta( Keys::AMOUNT_MISMATCH_ALERTED ) ) );
		if ( in_array( $entry, $seen, true ) ) {
			return;
		}
		if ( count( $seen ) >= 20 ) {
			Logger::warning( 'payment-callback', 'too many amount mismatches reported for one order — not recorded', $context );
			return;
		}
		$seen[] = $entry;
		$order->update_meta_data( Keys::AMOUNT_MISMATCH_ALERTED, implode( ',', $seen ) );
		$message = sprintf(
			/* translators: 1: payment provider name, 2: order number, 3: transaction ID, 4: amount in the notice, 5: order total */
			__( '%1$s sent a successful payment notice for order #%2$s, which was already paid, with the same transaction %3$s but an amount of %4$s instead of the order total of %5$s. The order was not changed. Check the transaction in the %1$s dashboard.', 'moksa-for-woocommerce' ),
			$provider,
			$order->get_order_number(),
			'' !== $transaction_id ? $transaction_id : '—',
			$amount,
			$order->get_total()
		);
		$order->add_order_note( $message );
		$order->save();
		Logger::warning( 'payment-callback', 'paid order received a notice with a different amount', $context );
		if ( $sandbox ) {
			return;
		}
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$mailer  = WC()->mailer();
			$subject = sprintf(
				/* translators: %s: order number */
				__( 'Check the payment amount of order #%s', 'moksa-for-woocommerce' ),
				$order->get_order_number()
			);
			$body = '<p>' . esc_html( $message ) . '</p><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'moksa-for-woocommerce' ) . '</a></p>';
			$mailer->send( (string) get_option( 'admin_email' ), $subject, $mailer->wrap_message( $subject, $body ) );
		}
	}

	/** 從資料庫重讀訂單（清掉文章表與 HPOS 的訂單快取），不用記憶體裡可能過期的那份。 */
	public static function reload( \WC_Order $order ): \WC_Order {
		$id = $order->get_id();
		clean_post_cache( $id );
		if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
		}
		$fresh = wc_get_order( $id );
		return $fresh instanceof \WC_Order ? $fresh : $order;
	}

	/** 已取消的訂單收到付款：轉保留並寫備註；之後同一張單再來的通知只記 log。 */
	private static function hold_after_cancel( \WC_Order $order, bool $held, string $transaction_id ): void {
		$context = [
			'order_id'       => $order->get_id(),
			'payment_method' => $order->get_payment_method(),
			'transaction_id' => $transaction_id,
		];
		if ( $held ) {
			Logger::warning( 'payment-callback', 'payment reported again for an order held after cancellation — ignored', $context );
			return;
		}

		if ( '' !== $transaction_id ) {
			$order->set_transaction_id( $transaction_id );
		}
		$order->update_meta_data( Keys::PAID_AFTER_CANCEL, 'yes' );
		$order->update_status(
			'on-hold',
			sprintf(
				/* translators: %s: payment method title */
				__( '%s reported a payment for this order after it was cancelled. The order was not marked as paid. Check the payment, then fulfil the order or refund the customer.', 'moksa-for-woocommerce' ),
				$order->get_payment_method_title() ?: $order->get_payment_method()
			)
		);
		Logger::warning( 'payment-callback', 'payment reported for a cancelled order — put on hold', $context );
	}

	private static function hold_sandbox( \WC_Order $order, string $transaction_id ): void {
		$context = [
			'order_id'       => $order->get_id(),
			'payment_method' => $order->get_payment_method(),
			'transaction_id' => $transaction_id,
		];
		// 同一張單重送的通知只記 log，不再重複寫備註。
		if ( 'yes' === $order->get_meta( Keys::SANDBOX_PAYMENT_HELD ) ) {
			Logger::warning( 'payment-callback', 'test-mode payment reported again — ignored', $context );
			return;
		}
		$order->update_meta_data( Keys::SANDBOX_PAYMENT_HELD, 'yes' );
		$note = sprintf(
			/* translators: %s: payment method title */
			__( '%s reported a successful payment while in test mode. Test payments are not real, so the order was not marked as paid. If this is a real order, turn off test mode in the payment settings and check the payment before fulfilling it.', 'moksa-for-woocommerce' ),
			$order->get_payment_method_title() ?: $order->get_payment_method()
		);
		// 已經是保留中（例如 ATM 取號後）時 WC 沒有狀態轉換，update_status 不會寫備註。
		if ( $order->has_status( 'on-hold' ) ) {
			$order->add_order_note( $note );
			$order->save();
		} else {
			$order->update_status( 'on-hold', $note );
		}
		Logger::warning( 'payment-callback', 'test-mode payment reported — put on hold', $context );
	}

	private function __construct() {}
}
