<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Logging\Logger;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 金流回報付款成功時一律走這裡，不直接呼叫 payment_complete()。
 *
 * WC 預設允許已取消的訂單被標成已付款（接著扣庫存、開發票、建物流單）。
 * 已取消的訂單收到付款通知時不直接入帳；但逾時被自動取消後顧客才去繳費也是真的收到錢，
 * 所以不丟掉：改成保留並寫備註，由商家確認後決定出貨或退款。
 *
 * 保留的訂單 WC 也允許標成已付款，所以要記下標記：同一張單之後再來的通知（包括同一則通知重送）都不動。
 */
final class PaidOrder {

	/**
	 * 測試模式（$sandbox）收到的付款通知一律不入帳：測試環境沒有實際收款，而且綠界、TapPay
	 * 沒填測試金鑰時用的是公開的測試金鑰，簽章擋不住。所以一律轉保留並寫備註，由商家自己判斷。
	 *
	 * @param \WC_Order $order          訂單。
	 * @param string    $transaction_id 金流交易編號。
	 * @param bool      $sandbox        這則通知是在測試模式下收到的。
	 * @return bool 訂單真的被標成已付款才回 true；呼叫端據此決定要不要寫「付款完成」備註。
	 */
	public static function complete( \WC_Order $order, string $transaction_id = '', bool $sandbox = false ): bool {
		if ( $sandbox ) {
			self::hold_sandbox( $order, $transaction_id );
			return false;
		}
		// 背景通知和顧客返回可能同時到：依訂單上鎖，鎖內從資料庫重讀，還沒付款才入帳。
		// 不鎖的話兩邊都讀到待付款，會各自入帳（庫存扣兩次、通知信寄兩次）。
		$lock = 'moksafowo_paid_' . $order->get_id();
		if ( ! \Moksafowo\Modules\Shared\Lock::acquire_wait( $lock, 120, 50, 200 ) ) {
			// 另一個請求正在處理同一張單的入帳。呼叫端照常回應金流商（金流商就不會再送），
			// 所以這筆付款要自己記著：排一次稍後重試，那時持鎖的請求若沒完成（例如中途中斷），由重試入帳。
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

	public static function init(): void {
		add_action( self::RETRY_HOOK, [ self::class, 'retry' ], 10, 2 );
	}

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

	/**
	 * 排程重試：通知在呼叫 complete() 之前已經驗過簽章與金額，這裡只補做入帳。
	 * 只處理還在等付款的單（待付款、保留中，例如 ATM 取號後）；已付款、已取消、已失敗的不動，
	 * 狀態已經由別的請求或商家決定。
	 *
	 * @param mixed $order_id       訂單 ID。
	 * @param mixed $transaction_id 金流交易編號。
	 */
	public static function retry( $order_id, $transaction_id = '' ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order || $order->is_paid() || ! $order->has_status( [ 'pending', 'on-hold' ] ) ) {
			return;
		}
		if ( self::complete( $order, (string) $transaction_id ) ) {
			$order->add_order_note( __( 'The payment was recorded by a scheduled retry because another request was handling this order when the payment notice arrived.', 'moksa-for-woocommerce' ) );
		}
	}

	/**
	 * 已付款的訂單又收到另一筆成功付款（顧客被扣了兩次）：訂單不動，寫備註並寄信給站長去退款。
	 * 同一筆交易的通知重送只處理一次。
	 *
	 * @param \WC_Order $order          已付款的訂單。
	 * @param string    $provider       金流名稱（寫進備註與信件）。
	 * @param string    $transaction_id 這筆多出來的交易編號。
	 * @param bool      $sandbox        測試模式收到的通知（測試金鑰可能是公開的，簽章擋不住）：只記 log。
	 */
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
