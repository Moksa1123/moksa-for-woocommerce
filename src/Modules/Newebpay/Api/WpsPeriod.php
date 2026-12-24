<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Api;

use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 定期定額接 WPSubscription。下次扣款日設在藍新扣款日當天 23:00，讓白天的通知先到，訂閱不會先被轉成過期。
 */
final class WpsPeriod {

	// 由這裡改訂閱狀態時，別再回頭呼叫藍新改委託。
	private static bool $syncing = false;

	public static function boot(): void {
		if ( ! WpSubscription::active() ) {
			return;
		}
		add_filter( 'subscrpt_subscription_next_date', [ self::class, 'next_date' ], 20, 2 );
		add_action( 'moksafowo_wps_scheduled_payment_' . CreditPeriod::GATEWAY_ID, [ self::class, 'renewal_created' ], 10, 2 );
		add_action( 'subscrpt_subscription_cancelled', [ self::class, 'terminate_on_cancel' ] );
		add_action( 'subscrpt_subscription_pending_cancellation', [ self::class, 'terminate' ] );
		add_action( 'subscrpt_subscription_on_hold', [ self::class, 'suspend' ] );
		add_action( 'subscrpt_subscription_activated', [ self::class, 'activated' ] );
		add_filter( 'subscrpt_renewal_gateway_ids', [ self::class, 'renewal_gateway_ids' ] );
	}

	/**
	 * 不加進清單的話 WPSubscription 總覽會顯示「尚未啟用任何金流」。
	 *
	 * @param mixed $ids 金流 id 清單。
	 * @return mixed
	 */
	public static function renewal_gateway_ids( $ids ) {
		if ( ! is_array( $ids ) || ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return $ids;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( isset( $gateways[ CreditPeriod::GATEWAY_ID ] ) && 'yes' === $gateways[ CreditPeriod::GATEWAY_ID ]->enabled ) {
			$ids[] = CreditPeriod::GATEWAY_ID;
		}
		return $ids;
	}

	public static function owns( \WC_Order $order ): bool {
		return [] !== WpSubscription::subscription_ids( $order->get_id() );
	}

	private static function is_ours( int $subscription_id ): bool {
		return CreditPeriod::GATEWAY_ID === WpSubscription::gateway_of( $subscription_id )
			&& '' !== (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_NO, true );
	}

	/** 首期已另外付清時，委託的第一個扣款日就是下一期。 */
	public static function on_creation( \WC_Order $order, string $period_no, string $mer_order_no, string $date_array, bool $first_is_next = false ): void {
		$dates = array_values( array_filter( array_map( 'trim', explode( ',', $date_array ) ) ) );
		$next  = $dates[ $first_is_next ? 0 : 1 ] ?? '';
		foreach ( WpSubscription::subscription_ids( $order->get_id() ) as $subscription_id ) {
			update_post_meta( $subscription_id, Keys::WPS_GATEWAY, CreditPeriod::GATEWAY_ID );
			update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_NO, $period_no );
			update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ORDER_NO, $mer_order_no );
			delete_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ENDED );
			delete_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_SUSPENDED );
			if ( '' !== $next ) {
				self::remember_next( $subscription_id, $next );
			}
		}
	}

	public static function apply_period( \WC_Order $order, array $payload ): void {
		$result          = $payload['Result'];
		$times           = (int) ( $result['AlreadyTimes'] ?? 0 );
		$total           = (int) ( $result['TotalTimes'] ?? 0 );
		$order_no        = (string) ( $result['OrderNo'] ?? '' );
		$trade_no        = (string) ( $result['TradeNo'] ?? '' );
		$success         = 'SUCCESS' === $payload['Status'] && '00' === (string) ( $result['RespondCode'] ?? '' );
		$ids             = WpSubscription::subscription_ids( $order->get_id() );
		$subscription_id = $ids[0] ?? 0;
		if ( ! $subscription_id ) {
			return;
		}

		$seen = get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_TRADE_NOS, true );
		$seen = is_array( $seen ) ? $seen : [];
		$ref  = '' !== $order_no ? $order_no : $trade_no;
		if ( '' === $ref || in_array( $ref, $seen, true ) ) {
			return;
		}
		if ( $success && ! self::confirmed_by_query( $subscription_id, $times ) ) {
			WpSubscription::note(
				$subscription_id,
				/* translators: %s: NewebPay order number */
				sprintf( __( 'A NewebPay renewal notice (%s) did not match the mandate status at NewebPay, so no renewal order was created. Check the mandate in the NewebPay dashboard.', 'moksa-for-woocommerce' ), $ref )
			);
			return;
		}
		$seen[] = $ref;
		update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_TRADE_NOS, array_slice( $seen, -60 ) );
		if ( ! empty( $result['NextAuthDate'] ) ) {
			self::remember_next( $subscription_id, (string) $result['NextAuthDate'] );
		}

		$ended         = in_array( WpSubscription::status( $subscription_id ), [ 'cancelled', 'pe_cancelled', 'completed' ], true );
		self::$syncing = true;
		$renewal       = WpSubscription::current_unpaid_renewal( $subscription_id ) ?? WpSubscription::create_renewal( $subscription_id );
		self::$syncing = false;
		if ( null === $renewal ) {
			WpSubscription::note(
				$subscription_id,
				/* translators: 1: payment number, 2: NewebPay trade number */
				sprintf( __( 'NewebPay charged payment %1$d (trade number %2$s), but no renewal order could be created because the subscription has no paid order to copy from. Record this payment manually.', 'moksa-for-woocommerce' ), $times, '' !== $trade_no ? $trade_no : '-' )
			);
			if ( $success ) {
				PeriodHandler::notify_admin( $order );
			}
			return;
		}

		$renewal->set_payment_method( CreditPeriod::GATEWAY_ID );
		if ( '' !== $order_no ) {
			Helper::remember_mtn( $renewal, $order_no );
		}
		$renewal->update_meta_data( Keys::NEWEBPAY_TRADE_NO, $trade_no );
		$renewal->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, 'CREDIT' );
		$renewal->update_meta_data( Keys::NEWEBPAY_PAID_AMT, (string) (int) ( $result['AuthAmt'] ?? 0 ) );
		$renewal->update_meta_data( Keys::NEWEBPAY_PAY_TIME, (string) ( $result['AuthDate'] ?? '' ) );
		$renewal->save();

		if ( ! $success ) {
			// 標保留不標失敗：WPSubscription 會因失敗的續訂單取消訂閱，但藍新仍會扣下一期。
			$renewal->update_status(
				'on-hold',
				/* translators: 1: payment number, 2: NewebPay message */
				sprintf( __( 'NewebPay recurring payment %1$d failed: %2$s. NewebPay will still try the next scheduled payment.', 'moksa-for-woocommerce' ), $times, $payload['Message'] )
			);
			return;
		}

		if ( $ended ) {
			\Moksafowo\Modules\Shared\Gateways\PaidOrder::remember( $renewal, $trade_no, null, (float) ( $result['AuthAmt'] ?? 0 ) );
			$renewal->set_transaction_id( $trade_no );
			$renewal->update_status(
				'on-hold',
				/* translators: 1: payment number, 2: NewebPay trade number */
				sprintf( __( 'NewebPay charged payment %1$d (trade number %2$s) although this subscription was already cancelled. Refund this order and make sure the mandate is terminated in the NewebPay dashboard.', 'moksa-for-woocommerce' ), $times, $trade_no )
			);
			PeriodHandler::notify_admin( $renewal );
			self::alter( $subscription_id, 'terminate', true );
			return;
		}

		$paid = (int) ( $result['AuthAmt'] ?? 0 );
		if ( $paid !== (int) ceil( (float) $renewal->get_total() ) ) {
			\Moksafowo\Modules\Shared\Gateways\PaidOrder::remember( $renewal, $trade_no, null, (float) ( $result['AuthAmt'] ?? 0 ) );
			$renewal->set_transaction_id( $trade_no );
			$renewal->update_status(
				'on-hold',
				/* translators: 1: paid amount, 2: order total */
				sprintf( __( 'NewebPay reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ), $paid, $renewal->get_total() )
			);
			return;
		}

		self::$syncing = true;
		$completed     = \Moksafowo\Modules\Shared\Gateways\PaidOrder::complete( $renewal, $trade_no );
		self::$syncing = false;
		if ( ! $completed ) {
			return;
		}
		$offset = '' !== (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_UPFRONT, true ) ? 1 : 0;
		$renewal->add_order_note(
			/* translators: 1: payment number, 2: total payments, 3: NewebPay trade number */
			sprintf( __( 'NewebPay recurring payment %1$d of %2$d completed — trade number %3$s', 'moksa-for-woocommerce' ), $times + $offset, $total + $offset, $trade_no )
		);

		// 通知早於到期時狀態沒變，WPSubscription 不會重算下次扣款日。
		$next = (int) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_NEXT_TS, true );
		if ( 'active' === WpSubscription::status( $subscription_id ) && $next > time() ) {
			update_post_meta( $subscription_id, '_subscrpt_next_date', $next );
			update_post_meta( $subscription_id, '_subscrpt_next_date_set_by_order', $renewal->get_id() );
		}

		if ( $total > 0 && $times >= $total ) {
			update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ENDED, current_time( 'mysql' ) );
			if ( WpSubscription::max_payments( $subscription_id ) <= 0 ) {
				WpSubscription::note(
					$subscription_id,
					/* translators: %d: number of payments */
					sprintf( __( 'The NewebPay mandate has finished all %d payments, so nothing more will be charged. Ask the customer to subscribe again to continue.', 'moksa-for-woocommerce' ), $total )
				);
			}
		}
	}

	/** 非 ACTIVE 時藍新已終止委託。 */
	public static function apply_card_update( \WC_Order $order, string $card_status ): void {
		foreach ( WpSubscription::subscription_ids( $order->get_id() ) as $subscription_id ) {
			if ( 'ACTIVE' === $card_status ) {
				WpSubscription::note( $subscription_id, __( 'NewebPay updated the card expiry date for this subscription. Payments continue as scheduled.', 'moksa-for-woocommerce' ) );
				continue;
			}
			update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ENDED, current_time( 'mysql' ) );
			WpSubscription::note(
				$subscription_id,
				/* translators: %s: NewebPay card status */
				sprintf( __( 'NewebPay stopped this recurring payment because the card can no longer be charged (%s). The subscription ends after the current period; ask the customer to subscribe again with another card.', 'moksa-for-woocommerce' ), $card_status )
			);
			if ( 'active' === WpSubscription::status( $subscription_id ) ) {
				self::$syncing = true;
				WpSubscription::set_status( $subscription_id, 'pe_cancelled' );
				self::$syncing = false;
			}
		}
	}

	public static function renewal_created( $renewal, $subscription_id ): void {
		$subscription_id = (int) $subscription_id;
		if ( self::$syncing || ! $renewal instanceof \WC_Order || ! self::is_ours( $subscription_id ) ) {
			return;
		}
		$renewal->add_order_note(
			'' !== (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ENDED, true )
				? __( 'The NewebPay mandate for this subscription has ended, so NewebPay will not charge this order. Ask the customer to pay it or to subscribe again.', 'moksa-for-woocommerce' )
				: __( 'NewebPay charges this renewal on its own schedule. The order is updated when NewebPay sends the payment notice.', 'moksa-for-woocommerce' )
		);
	}

	public static function next_date( $next, $subscription_id ) {
		$subscription_id = (int) $subscription_id;
		if ( CreditPeriod::GATEWAY_ID !== WpSubscription::gateway_of( $subscription_id ) ) {
			return $next;
		}
		$ts = (int) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_NEXT_TS, true );
		return $ts > time() ? $ts : $next;
	}

	private static function remember_next( int $subscription_id, string $date ): void {
		$local = date_create_immutable( trim( $date ) . ' 23:00:00', wp_timezone() );
		if ( $local ) {
			update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_NEXT_TS, $local->getTimestamp() );
		}
	}

	/** 通知只有加密，要查單核對已授權期數。 */
	private static function confirmed_by_query( int $subscription_id, int $times ): bool {
		$query = Period::query( (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ORDER_NO, true ), (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_NO, true ) );
		return $query['ok'] && (int) ( $query['data']['AlreadyTimes'] ?? 0 ) >= $times;
	}

	public static function terminate( $subscription_id ): void {
		self::alter( (int) $subscription_id, 'terminate' );
	}

	/** 因扣款失敗連帶取消的不終止，藍新下一期仍會扣。 */
	public static function terminate_on_cancel( $subscription_id ): void {
		if ( ! WpSubscription::cancelled_by_failed_payment( (int) $subscription_id ) ) {
			self::alter( (int) $subscription_id, 'terminate' );
		}
	}

	public static function suspend( $subscription_id ): void {
		$subscription_id = (int) $subscription_id;
		if ( self::$syncing || ! self::is_ours( $subscription_id ) ) {
			return;
		}
		if ( 'yes' !== get_option( 'moksafowo_newebpay_mandate_changes', 'no' ) ) {
			WpSubscription::note( $subscription_id, __( 'This subscription is on hold, but NewebPay keeps charging the card because mandate status changes are not enabled. Cancel the subscription instead if the customer should not be charged.', 'moksa-for-woocommerce' ) );
			return;
		}
		if ( self::alter( $subscription_id, 'suspend' ) ) {
			update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_SUSPENDED, current_time( 'mysql' ) );
		}
	}

	public static function activated( $subscription_id ): void {
		$subscription_id = (int) $subscription_id;
		if ( self::$syncing || ! self::is_ours( $subscription_id ) ) {
			return;
		}
		if ( '' !== (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ENDED, true ) ) {
			self::$syncing = true;
			WpSubscription::set_status( $subscription_id, 'pe_cancelled' );
			self::$syncing = false;
			WpSubscription::note( $subscription_id, __( 'This subscription cannot be reactivated because its NewebPay mandate has ended, so it was set back to pending cancellation. Ask the customer to subscribe again.', 'moksa-for-woocommerce' ) );
			return;
		}
		if ( '' === (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_SUSPENDED, true ) ) {
			return;
		}
		if ( self::alter( $subscription_id, 'restart' ) ) {
			delete_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_SUSPENDED );
			return;
		}
		self::$syncing = true;
		WpSubscription::set_status( $subscription_id, 'on-hold' );
		self::$syncing = false;
		WpSubscription::note( $subscription_id, __( 'The NewebPay mandate could not be restarted, so the subscription was put back on hold. Restart it in the NewebPay dashboard first.', 'moksa-for-woocommerce' ) );
	}

	private static function alter( int $subscription_id, string $type, bool $force = false ): bool {
		if ( ( self::$syncing && ! $force ) || ! self::is_ours( $subscription_id ) ) {
			return false;
		}
		$order_no = (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ORDER_NO, true );
		if ( '' === $order_no ) {
			return false;
		}
		// 待取消 → 已取消會連續觸發兩次。
		if ( 'terminate' === $type && '' !== (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ENDED, true ) ) {
			return true;
		}
		$resp = Period::alter_status( $order_no, (string) get_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_NO, true ), $type );
		if ( $resp['ok'] && 'terminate' === $type ) {
			update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_ENDED, current_time( 'mysql' ) );
		}
		WpSubscription::note(
			$subscription_id,
			$resp['ok']
				/* translators: 1: action, 2: NewebPay message */
				? sprintf( __( 'NewebPay mandate updated (%1$s): %2$s', 'moksa-for-woocommerce' ), $type, $resp['message'] )
				/* translators: 1: action, 2: NewebPay message */
				: sprintf( __( 'The NewebPay mandate could not be updated (%1$s): %2$s. Update it in the NewebPay dashboard so the customer is charged correctly.', 'moksa-for-woocommerce' ), $type, $resp['message'] )
		);
		if ( ! $resp['ok'] && 'terminate' === $type ) {
			$parent = WpSubscription::parent_order( $subscription_id );
			if ( $parent ) {
				PeriodHandler::notify_admin( $parent );
			}
		}
		return $resp['ok'];
	}
}
