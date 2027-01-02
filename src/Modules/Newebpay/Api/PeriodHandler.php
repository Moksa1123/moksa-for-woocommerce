<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Api;

use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\TradeLog;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

/**
 * 藍新定期定額的通知與同步。扣款由藍新決定：錢扣了就留訂單紀錄，但不讓已取消的訂閱復活。
 */
final class PeriodHandler {

	// 由這裡改訂閱狀態時，別再回頭呼叫藍新改委託。
	private static bool $syncing = false;

	public static function boot(): void {
		add_action( 'woocommerce_api_moksafowo_newebpay_period_return', [ self::class, 'handle_return' ] );
		add_action( 'woocommerce_api_moksafowo_newebpay_period_notify', [ self::class, 'handle_notify' ] );
		WpsPeriod::boot();
		SignupMandate::boot();
		if ( ! Subscriptions::active() ) {
			return;
		}
		$id = CreditPeriod::GATEWAY_ID;
		add_action( 'woocommerce_subscription_cancelled_' . $id, [ self::class, 'terminate' ] );
		add_action( 'woocommerce_subscription_pending-cancel_' . $id, [ self::class, 'terminate' ] );
		add_action( 'woocommerce_subscription_expired_' . $id, [ self::class, 'terminate_if_running' ] );
		add_action( 'woocommerce_subscription_on-hold_' . $id, [ self::class, 'suspend' ] );
		add_action( 'woocommerce_subscription_activated_' . $id, [ self::class, 'restart' ] );
	}

	public static function handle_return(): void {
		$order_id = absint( Input::get( 'order_id' ) );
		$key      = sanitize_text_field( Input::get( 'key' ) );
		$hex      = sanitize_text_field( Input::post( 'Period' ) );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		$payload = '' !== $hex ? Period::decode( $hex ) : self::posted_failure( $order );
		if ( null !== $payload ) {
			self::route( $payload );
			$order = wc_get_order( $order_id );
		}

		// 首期已另外付清：不回付款頁，免得顧客再刷一次。
		$upfront = SignupMandate::upfront_order( $order );
		if ( $upfront && null !== $payload && 'SUCCESS' !== $payload['Status'] ) {
			if ( SignupMandate::DUPLICATE_STATUS === $payload['Status'] ) {
				wc_add_notice( __( 'Automatic payments for this order were already submitted to NewebPay. This page updates once NewebPay confirms them.', 'moksa-for-woocommerce' ), 'notice' );
			} elseif ( SignupMandate::pending( $order ) ) {
				wc_add_notice(
					/* translators: %s: NewebPay message */
					sprintf( __( 'Automatic payments were not set up: %s', 'moksa-for-woocommerce' ), $payload['Message'] ),
					'error'
				);
			}
		}
		// 幕後通知可能正拿著鎖處理同一筆；藍新回報成功就先帶到訂單完成頁。
		if ( $upfront || $order->is_paid() || ( null !== $payload && 'SUCCESS' === $payload['Status'] ) ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		wc_add_notice(
			null !== $payload && '' !== $payload['Message']
				/* translators: %s: NewebPay message */
				? sprintf( __( 'The NewebPay recurring payment was not set up: %s', 'moksa-for-woocommerce' ), $payload['Message'] )
				: __( 'The card payment did not go through. Please check the card and try again.', 'moksa-for-woocommerce' ),
			'error'
		);
		wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	public static function handle_notify(): void {
		$hex     = sanitize_text_field( Input::post( 'Period' ) );
		$payload = '' !== $hex ? Period::decode( $hex ) : null;
		if ( null === $payload ) {
			Helper::log( 'period notify rejected: cannot decrypt' );
			status_header( 400 );
			exit;
		}
		self::route( $payload );
		status_header( 200 );
		echo 'OK';
		exit;
	}

	/**
	 * 建立失敗時藍新回明文 Status 加加密 Result；明文可偽造，只在 Result 解得開且屬於此訂單時採用，一律當失敗。
	 *
	 * @return array{Status:string,Message:string,Result:array<string,mixed>}|null
	 */
	private static function posted_failure( \WC_Order $order ): ?array {
		$status = sanitize_text_field( Input::post( 'Status' ) );
		$hex    = sanitize_text_field( Input::post( 'Result' ) );
		$msg    = sanitize_text_field( Input::post( 'Message' ) );
		if ( '' === $status || 'SUCCESS' === $status || '' === $hex || ! ctype_xdigit( $hex ) ) {
			return null;
		}
		$result = Helper::decrypt_trade_info( $hex );
		if ( ! is_array( $result ) ) {
			return null;
		}
		$result = map_deep( $result, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		$mtn    = (string) ( $result['MerchantOrderNo'] ?? '' );
		if ( '' === $mtn || Helper::resolve_order_id( $mtn ) !== $order->get_id() ) {
			return null;
		}
		unset( $result['PeriodNo'], $result['TradeNo'], $result['AlreadyTimes'], $result['cardStatus'] );
		return [
			'Status'  => $status,
			'Message' => $msg,
			'Result'  => $result,
		];
	}

	/** @param array{Status:string,Message:string,Result:array<string,mixed>} $payload */
	private static function route( array $payload ): void {
		$result = $payload['Result'];
		if ( ! IpnHandler::merchant_matches( $result, Helper::merchant_id() ) ) {
			Helper::warn( 'period payload for another merchant ignored' );
			return;
		}
		$mtn   = (string) ( $result['MerchantOrderNo'] ?? $result['MerOrderNo'] ?? '' );
		$id    = Helper::resolve_order_id( $mtn );
		$order = $id ? wc_get_order( $id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			Helper::log( 'period notify: order not found', [ 'mtn' => $mtn ] );
			return;
		}

		// 導回與幕後通知可能同時到，排隊處理。
		$order = PaidOrder::take_turn( $order );
		$lock  = 'newebpay-period-' . $order->get_id();
		if ( ! Subscriptions::lock( $lock, 60, true ) ) {
			PaidOrder::end_turn( $order );
			return;
		}
		try {
			if ( isset( $result['cardStatus'] ) ) {
				self::apply_card_update( $order, $payload );
			} elseif ( isset( $result['AlreadyTimes'] ) ) {
				self::apply_period( $order, $payload );
			} else {
				self::apply_creation( $order, $payload );
			}
		} finally {
			Subscriptions::unlock( $lock );
			PaidOrder::end_turn( $order );
		}
	}

	/** PeriodStartType=2 時這筆授權就是首期款。 */
	private static function apply_creation( \WC_Order $order, array $payload ): void {
		$result    = $payload['Result'];
		$period_no = (string) ( $result['PeriodNo'] ?? '' );
		$trade_no  = (string) ( $result['TradeNo'] ?? '' );
		$code      = (string) ( $result['RespondCode'] ?? '00' );
		if ( 'SUCCESS' !== $payload['Status'] || '' === $period_no || '' === $trade_no || '00' !== $code ) {
			// 首期另外付款的訂單不因委託失敗改狀態（付款通知可能較晚到）。
			if ( SignupMandate::upfront_order( $order ) ) {
				SignupMandate::creation_failed( $order, $payload['Status'], $payload['Message'] );
			} elseif ( ! $order->is_paid() ) {
				$order->update_status(
					'failed',
					sprintf(
						/* translators: 1: NewebPay status, 2: message */
						__( 'The NewebPay recurring payment was not set up (%1$s): %2$s', 'moksa-for-woocommerce' ),
						$payload['Status'],
						$payload['Message']
					)
				);
			}
			return;
		}

		$mer_order_no = (string) ( $result['MerchantOrderNo'] ?? $order->get_meta( Keys::NEWEBPAY_PERIOD_ORDER_NO ) );
		$stored       = self::stored_period_no( $order );

		if ( '' !== $stored && $stored !== $period_no ) {
			// 重複建立的委託（例如兩個分頁各送一次）：終止，不覆蓋原委託單號。
			self::terminate_foreign( $order, $mer_order_no, $period_no, $trade_no );
			return;
		}
		if ( SignupMandate::pending( $order ) ) {
			SignupMandate::apply_creation( $order, $result, $period_no, $mer_order_no );
			return;
		}
		if ( SignupMandate::is_upfront( $order ) || $order->is_paid() || self::first_received( $order, $period_no ) ) {
			return;
		}

		// 通知只有加密沒有雜湊，要查單確認；查不到就不入帳。
		$query = Period::query( $mer_order_no, $period_no );
		if ( ! $query['ok'] ) {
			self::hold_unconfirmed( $order, $period_no );
			return;
		}
		// 剛建立時可能還是 0（驗證未完成），只擋 2（驗證失敗）、3（終止）。
		if ( in_array( (int) ( $query['data']['Status'] ?? -1 ), [ 2, 3 ], true ) ) {
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: %s: NewebPay mandate number */
					__( 'A NewebPay recurring payment notice for mandate %s did not match the mandate status at NewebPay. Check it in the NewebPay dashboard before fulfilling the order.', 'moksa-for-woocommerce' ),
					$period_no
				)
			);
			return;
		}

		$card_no = (string) ( $result['CardNo'] ?? '' );
		$order->update_meta_data( Keys::NEWEBPAY_TRADE_NO, $trade_no );
		$order->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, 'CREDIT' );
		$order->update_meta_data( Keys::NEWEBPAY_PAID_AMT, (string) (int) ( $result['PeriodAmt'] ?? 0 ) );
		$order->update_meta_data( Keys::NEWEBPAY_PAY_TIME, (string) ( $result['AuthTime'] ?? '' ) );
		if ( '' !== $card_no ) {
			$order->update_meta_data( Keys::NEWEBPAY_CARD_LAST4, substr( $card_no, -4 ) );
		}
		$order->save();

		self::bind_mandate( $order, $period_no, $mer_order_no, (string) ( $result['DateArray'] ?? '' ) );

		if ( ! self::first_amount_matches( $order, $trade_no, (int) ( $result['PeriodAmt'] ?? 0 ) ) ) {
			return;
		}

		self::$syncing = true;
		$completed     = PaidOrder::complete( $order, $trade_no );
		self::$syncing = false;
		$order->add_order_note(
			sprintf(
				/* translators: 1: NewebPay mandate number, 2: authorized periods */
				__( 'NewebPay recurring payment set up — mandate %1$s, %2$d payments scheduled. This order is the first payment.', 'moksa-for-woocommerce' ),
				$period_no,
				(int) ( $result['AuthTimes'] ?? 0 )
			)
		);

		// 取消後才收到首期款：委託留給商家決定，不替訂閱排下一期。
		$dates = array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $result['DateArray'] ?? '' ) ) ) ) );
		if ( $completed && isset( $dates[1] ) ) {
			foreach ( Subscriptions::subscriptions_for( $order ) as $subscription ) {
				self::set_next_payment( $subscription, $dates[1] );
			}
		}
	}

	/** 委託單號存進訂單和訂閱。訂閱要掛在這個付款方式上，取消時才會終止委託。 */
	private static function bind_mandate( \WC_Order $order, string $period_no, string $mer_order_no, string $dates ): void {
		Subscriptions::store_payment_meta(
			$order,
			[
				Keys::NEWEBPAY_PERIOD_NO       => $period_no,
				Keys::NEWEBPAY_PERIOD_ORDER_NO => $mer_order_no,
				Keys::NEWEBPAY_PERIOD_ENDED    => '',
			]
		);
		WpsPeriod::on_creation( $order, $period_no, $mer_order_no, $dates );
		foreach ( Subscriptions::subscriptions_for( $order ) as $subscription ) {
			if ( CreditPeriod::GATEWAY_ID !== $subscription->get_payment_method() ) {
				$subscription->set_payment_method( CreditPeriod::GATEWAY_ID );
				$subscription->save();
			}
		}
	}

	/**
	 * 這張委託的首期款已經記過，還沒付清的是在等店家核對。
	 * 建立委託和第 1 期各有一則通知，交易編號不一定相同，所以認委託單號。
	 */
	private static function first_received( \WC_Order $order, string $period_no ): bool {
		return '' !== $period_no && $period_no === (string) $order->get_meta( Keys::NEWEBPAY_PERIOD_NO )
			&& in_array( (string) $order->get_meta( Keys::NEWEBPAY_TRADE_NO ), TradeLog::booked( $order ) ?? [], true );
	}

	/** 首期實收金額要等於訂單金額（送去藍新時無條件進位）；不同就轉保留並記下實收金額。 */
	private static function first_amount_matches( \WC_Order $order, string $trade_no, int $paid ): bool {
		$total = (int) ceil( (float) $order->get_total() );
		if ( $paid === $total ) {
			return true;
		}
		PaidOrder::hold_mismatch(
			$order,
			$trade_no,
			sprintf(
				/* translators: 1: paid amount, 2: order total */
				__( 'NewebPay reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
				$paid,
				$total
			),
			Helper::is_sandbox(),
			(float) $paid
		);
		return false;
	}

	/** 第 1 期是首期款（訂單本身），第 2 期起建續訂單。 */
	private static function apply_period( \WC_Order $order, array $payload ): void {
		$result    = $payload['Result'];
		$times     = (int) ( $result['AlreadyTimes'] ?? 0 );
		$total     = (int) ( $result['TotalTimes'] ?? 0 );
		$order_no  = (string) ( $result['OrderNo'] ?? '' );
		$trade_no  = (string) ( $result['TradeNo'] ?? '' );
		$period_no = (string) ( $result['PeriodNo'] ?? '' );
		$success   = 'SUCCESS' === $payload['Status'] && '00' === (string) ( $result['RespondCode'] ?? '' );

		$stored = self::stored_period_no( $order );
		if ( '' !== $period_no && '' !== $stored && $period_no !== $stored ) {
			self::terminate_foreign( $order, (string) ( $result['MerchantOrderNo'] ?? '' ), $period_no, $success ? $trade_no : '' );
			return;
		}

		// 沒收到建立通知：確認委託後補記；退款單號保留一般刷卡那筆。
		if ( '' === $stored && SignupMandate::pending( $order ) ) {
			if ( ! SignupMandate::adopt_from_charge( $order, $result, $period_no, $times ) ) {
				return;
			}
			$order = wc_get_order( $order->get_id() );
		}

		// 首期另外付清的委託，第 1 次扣款就是下一期，要建續訂單。
		if ( $times <= 1 && ! SignupMandate::is_upfront( $order ) ) {
			if ( '' !== $order_no ) {
				// 每期的藍新訂單編號是「委託單號_期數」，退款、查詢要用它。
				Helper::remember_mtn( $order, $order_no );
				$order->save();
			}
			if ( $success && ! $order->is_paid() && ! self::first_received( $order, $period_no ) ) {
				$mer_order_no = (string) ( $result['MerchantOrderNo'] ?? $order->get_meta( Keys::NEWEBPAY_PERIOD_ORDER_NO ) );
				$query        = Period::query( $mer_order_no, $period_no );
				if ( ! $query['ok'] || (int) ( $query['data']['AlreadyTimes'] ?? 0 ) < 1 ) {
					self::hold_unconfirmed( $order, $period_no );
					return;
				}
				$next = (string) ( $result['NextAuthDate'] ?? '' );
				if ( '' === $stored ) {
					self::bind_mandate( $order, $period_no, $mer_order_no, ( $result['AuthDate'] ?? '-' ) . ',' . $next );
				}
				// 通知沒附金額時，用查單回來的委託金額；都沒有就不能當成付清。
				$paid = (int) ( $result['AuthAmt'] ?? 0 );
				$paid = $paid > 0 ? $paid : (int) ( $query['data']['PeriodAmt'] ?? 0 );
				if ( $paid <= 0 ) {
					self::hold_unconfirmed( $order, $period_no );
					return;
				}
				$order->update_meta_data( Keys::NEWEBPAY_TRADE_NO, $trade_no );
				$order->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, 'CREDIT' );
				$order->update_meta_data( Keys::NEWEBPAY_PAID_AMT, (string) $paid );
				$order->save();
				if ( ! self::first_amount_matches( $order, $trade_no, $paid ) ) {
					return;
				}
				self::$syncing = true;
				$completed     = PaidOrder::complete( $order, $trade_no );
				self::$syncing = false;
				if ( $completed && '' === $stored && '' !== $next ) {
					foreach ( Subscriptions::subscriptions_for( $order ) as $subscription ) {
						self::set_next_payment( $subscription, $next );
					}
				}
			}
			return;
		}

		if ( WpsPeriod::owns( $order ) ) {
			WpsPeriod::apply_period( $order, $payload );
			return;
		}

		$subscriptions = Subscriptions::subscriptions_for( $order );
		$subscription  = $subscriptions[0] ?? null;
		if ( ! $subscription instanceof \WC_Subscription ) {
			Helper::log( 'period notify: subscription not found', [ 'order_id' => $order->get_id() ] );
			return;
		}

		$seen = $subscription->get_meta( Keys::NEWEBPAY_PERIOD_TRADE_NOS );
		$seen = is_array( $seen ) ? $seen : [];
		$ref  = '' !== $order_no ? $order_no : $trade_no;
		if ( '' === $ref || in_array( $ref, $seen, true ) ) {
			return;
		}

		if ( $success && ! self::confirmed_by_query( $subscription, $times ) ) {
			$subscription->add_order_note(
				sprintf(
					/* translators: %s: NewebPay order number */
					__( 'A NewebPay renewal notice (%s) did not match the mandate status at NewebPay, so no renewal order was created. Check the mandate in the NewebPay dashboard.', 'moksa-for-woocommerce' ),
					$ref
				)
			);
			return;
		}
		$seen[] = $ref;
		$subscription->update_meta_data( Keys::NEWEBPAY_PERIOD_TRADE_NOS, array_slice( $seen, -60 ) );
		$subscription->save();

		// 已結束的訂閱仍被扣款：續訂單轉保留請商家退款，並再試一次終止，不讓訂閱復活。
		$ended = $subscription->has_status( [ 'cancelled', 'pending-cancel', 'expired' ] );

		self::$syncing = true;
		// 先轉保留再建續訂單，付款完成後 WCS 會重新啟用；不能轉保留時 WCS 會丟例外，所以先檢查。
		if ( $success && ! $ended && $subscription->has_status( 'active' ) && $subscription->can_be_updated_to( 'on-hold' ) ) {
			$subscription->update_status( 'on-hold' );
		}
		$renewal = wcs_create_renewal_order( $subscription );
		if ( is_wp_error( $renewal ) ) {
			self::$syncing = false;
			Helper::log( 'period notify: renewal order not created', [ 'error' => $renewal->get_error_message() ] );
			// 仍算處理過：店家照備註自己建單後，同一期再通知也不會多建一張。
			if ( $success ) {
				PaidOrder::note_once(
					$subscription,
					'period:' . $ref,
					sprintf(
						/* translators: 1: payment number, 2: NewebPay trade number, 3: error message */
						__( 'NewebPay charged payment %1$d (trade number %2$s), but the renewal order could not be created: %3$s. Create the renewal order yourself, or refund the payment in the NewebPay dashboard.', 'moksa-for-woocommerce' ),
						$times,
						$trade_no,
						$renewal->get_error_message()
					)
				);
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

		if ( $success && $ended ) {
			PaidOrder::remember( $renewal, $trade_no, null, (float) ( $result['AuthAmt'] ?? 0 ) );
			$renewal->set_transaction_id( $trade_no );
			$renewal->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: payment number, 2: NewebPay trade number */
					__( 'NewebPay charged payment %1$d (trade number %2$s) although this subscription was already cancelled. Refund this order and make sure the mandate is terminated in the NewebPay dashboard.', 'moksa-for-woocommerce' ),
					$times,
					$trade_no
				)
			);
			self::$syncing = false;
			self::notify_admin( $renewal );
			self::alter( $subscription, 'terminate', true );
			return;
		}

		$paid = (int) ( $result['AuthAmt'] ?? 0 );
		if ( $success && $paid !== (int) ceil( (float) $renewal->get_total() ) ) {
			// 委託金額建立時就固定，續訂金額改過就不自動入帳。
			PaidOrder::remember( $renewal, $trade_no, null, (float) ( $result['AuthAmt'] ?? 0 ) );
			$renewal->set_transaction_id( $trade_no );
			$renewal->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: paid amount, 2: order total */
					__( 'NewebPay reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
					$paid,
					$renewal->get_total()
				)
			);
		} elseif ( $success ) {
			if ( PaidOrder::complete( $renewal, $trade_no ) ) {
				$renewal->add_order_note(
					sprintf(
						/* translators: 1: payment number, 2: total payments, 3: NewebPay trade number */
						__( 'NewebPay recurring payment %1$d of %2$d completed — trade number %3$s', 'moksa-for-woocommerce' ),
						$times,
						$total,
						$trade_no
					)
				);
			}
		} else {
			// 藍新失敗後仍會照排程扣下一期，所以不終止委託。
			$renewal->update_status(
				'failed',
				sprintf(
					/* translators: 1: payment number, 2: NewebPay message */
					__( 'NewebPay recurring payment %1$d failed: %2$s. NewebPay will still try the next scheduled payment.', 'moksa-for-woocommerce' ),
					$times,
					$payload['Message']
				)
			);
		}
		self::$syncing = false;

		$subscription = wcs_get_subscription( $subscription->get_id() );
		if ( $total > 0 && $times >= $total ) {
			self::mandate_finished( $subscription, $total );
		} elseif ( ! empty( $result['NextAuthDate'] ) ) {
			self::set_next_payment( $subscription, (string) $result['NextAuthDate'] );
		}
	}

	/** 委託期數扣完但訂閱沒有結束日：不能維持啟用卻不收錢。 */
	private static function mandate_finished( $subscription, int $total ): void {
		if ( ! $subscription instanceof \WC_Subscription ) {
			return;
		}
		$subscription->update_meta_data( Keys::NEWEBPAY_PERIOD_ENDED, current_time( 'mysql' ) );
		$subscription->save();
		if ( 0 !== (int) $subscription->get_time( 'end' ) || ! $subscription->has_status( 'active' ) ) {
			return;
		}
		self::stop(
			$subscription,
			sprintf(
			/* translators: %d: number of payments */
				__( 'The NewebPay mandate has finished all %d payments, so nothing more will be charged. Ask the customer to subscribe again to continue.', 'moksa-for-woocommerce' ),
				$total
			)
		);
	}

	/** CAU 卡片異動：非 ACTIVE 時藍新已終止委託。 */
	private static function apply_card_update( \WC_Order $order, array $payload ): void {
		$result = $payload['Result'];
		$status = (string) ( $result['cardStatus'] ?? '' );
		WpsPeriod::apply_card_update( $order, $status );
		foreach ( Subscriptions::subscriptions_for( $order ) as $subscription ) {
			if ( 'ACTIVE' === $status ) {
				$subscription->add_order_note( __( 'NewebPay updated the card expiry date for this subscription. Payments continue as scheduled.', 'moksa-for-woocommerce' ) );
				continue;
			}
			$subscription->update_meta_data( Keys::NEWEBPAY_PERIOD_ENDED, current_time( 'mysql' ) );
			$subscription->save();
			self::stop(
				$subscription,
				sprintf(
				/* translators: %s: NewebPay card status */
					__( 'NewebPay stopped this recurring payment because the card can no longer be charged (%s). Ask the customer to subscribe again with another card.', 'moksa-for-woocommerce' ),
					$status
				)
			);
		}
	}

	/** 通知只有加密，要查單核對已授權期數。 */
	private static function confirmed_by_query( \WC_Subscription $subscription, int $times ): bool {
		$query = Period::query( (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_ORDER_NO ), (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_NO ) );
		return $query['ok'] && (int) ( $query['data']['AlreadyTimes'] ?? 0 ) >= $times;
	}

	private static function hold_unconfirmed( \WC_Order $order, string $period_no ): void {
		if ( $order->has_status( 'on-hold' ) ) {
			return;
		}
		$order->update_status(
			'on-hold',
			sprintf(
				/* translators: %s: NewebPay mandate number */
				__( 'NewebPay could not confirm recurring payment mandate %s, so this order was not marked as paid. Check it in the NewebPay dashboard before fulfilling the order.', 'moksa-for-woocommerce' ),
				$period_no
			)
		);
	}

	private static function stored_period_no( \WC_Order $order ): string {
		$stored = (string) $order->get_meta( Keys::NEWEBPAY_PERIOD_NO );
		if ( '' !== $stored ) {
			return $stored;
		}
		foreach ( Subscriptions::subscriptions_for( $order ) as $subscription ) {
			$stored = (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_NO );
			if ( '' !== $stored ) {
				return $stored;
			}
		}
		return '';
	}

	/** 終止重複建立的委託，並請商家退掉它已扣的款。 */
	private static function terminate_foreign( \WC_Order $order, string $mer_order_no, string $period_no, string $trade_no ): void {
		// 導回與幕後通知各送一次，終止只做一次。
		$handled = $order->get_meta( Keys::NEWEBPAY_PERIOD_FOREIGN );
		$handled = is_array( $handled ) ? $handled : [];
		if ( in_array( $period_no, $handled, true ) ) {
			// 沒開通修改委託就終止不了，之後每次扣款都要通知商家。
			if ( '' !== $trade_no && ! in_array( $trade_no, $handled, true ) ) {
				$handled[] = $trade_no;
				$order->update_meta_data( Keys::NEWEBPAY_PERIOD_FOREIGN, array_slice( $handled, -40 ) );
				$order->save();
				$order->add_order_note(
					sprintf(
						/* translators: 1: NewebPay mandate number, 2: NewebPay trade number */
						__( 'The second NewebPay mandate %1$s charged the card again (trade number %2$s). Terminate it in the NewebPay dashboard and refund this payment.', 'moksa-for-woocommerce' ),
						$period_no,
						$trade_no
					)
				);
				self::notify_admin( $order );
			}
			return;
		}
		$handled[] = $period_no;
		if ( '' !== $trade_no ) {
			$handled[] = $trade_no;
		}
		$order->update_meta_data( Keys::NEWEBPAY_PERIOD_FOREIGN, array_slice( $handled, -40 ) );
		$order->save();
		$resp = '' !== $mer_order_no ? Period::alter_status( $mer_order_no, $period_no, 'terminate' ) : [
			'ok'      => false,
			'message' => '',
		];
		$order->add_order_note(
			sprintf(
				/* translators: 1: NewebPay mandate number, 2: result, 3: NewebPay trade number */
				__( 'NewebPay created a second mandate (%1$s) for this order. Termination: %2$s. If it charged the card (trade number %3$s), refund that payment in the NewebPay dashboard.', 'moksa-for-woocommerce' ),
				$period_no,
				$resp['ok'] ? __( 'done', 'moksa-for-woocommerce' ) : ( '' !== $resp['message'] ? $resp['message'] : __( 'failed', 'moksa-for-woocommerce' ) ),
				'' !== $trade_no ? $trade_no : '-'
			)
		);
		self::notify_admin( $order );
	}

	/** 多扣款要寄信，免得只埋在備註裡。 */
	public static function notify_admin( \WC_Order $order ): void {
		wp_mail(
			(string) get_option( 'admin_email' ),
			sprintf(
				/* translators: %s: order number */
				__( '[NewebPay] Order #%s needs a refund check', 'moksa-for-woocommerce' ),
				$order->get_order_number()
			),
			sprintf(
				/* translators: %s: order edit URL */
				__( 'NewebPay charged a recurring payment that should not have been charged. Open the order, read the latest note and refund the payment in the NewebPay dashboard if needed: %s', 'moksa-for-woocommerce' ),
				$order->get_edit_order_url()
			)
		);
	}

	private static function set_next_payment( $subscription, string $ymd ): void {
		if ( ! $subscription instanceof \WC_Subscription ) {
			return;
		}
		$local = date_create_immutable( $ymd . ' 10:00:00', wp_timezone() );
		if ( ! $local ) {
			return;
		}
		try {
			$subscription->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', $local->getTimestamp() ) ] );
		} catch ( \Exception $e ) {
			Helper::log( 'period next payment date not updated: ' . $e->getMessage() );
		}
	}

	public static function terminate( $subscription ): void {
		self::alter( $subscription, 'terminate' );
	}

	/** 委託期數可能比訂閱長，到期時一併終止。 */
	public static function terminate_if_running( $subscription ): void {
		if ( ! $subscription instanceof \WC_Subscription || '' !== (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_ENDED ) ) {
			return;
		}
		$query = Period::query( (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_ORDER_NO ), (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_NO ) );
		// 1 扣款中、5 暫停；查不到也照樣終止。
		if ( ! $query['ok'] || in_array( (int) ( $query['data']['Status'] ?? 0 ), [ 1, 5 ], true ) ) {
			self::alter( $subscription, 'terminate' );
		}
	}

	public static function suspend( $subscription ): void {
		if ( self::alter( $subscription, 'suspend' ) && $subscription instanceof \WC_Subscription ) {
			$subscription->update_meta_data( Keys::NEWEBPAY_PERIOD_SUSPENDED, current_time( 'mysql' ) );
			$subscription->save();
		}
	}

	/** 委託已終止或啟用失敗時訂閱不會再扣款，轉回保留。 */
	public static function restart( $subscription ): void {
		if ( self::$syncing || ! $subscription instanceof \WC_Subscription ) {
			return;
		}
		if ( '' !== (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_ENDED ) ) {
			self::hold_back( $subscription, __( 'This subscription cannot be reactivated because its NewebPay mandate has ended. Ask the customer to subscribe again.', 'moksa-for-woocommerce' ) );
			return;
		}
		// 委託沒被我們暫停過就還在扣款，送 restart 會被藍新拒絕。
		if ( '' === (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_SUSPENDED ) ) {
			return;
		}
		if ( self::alter( $subscription, 'restart' ) ) {
			$subscription->update_meta_data( Keys::NEWEBPAY_PERIOD_SUSPENDED, '' );
			$subscription->save();
			return;
		}
		self::hold_back( $subscription, __( 'The NewebPay mandate could not be restarted, so the subscription was put back on hold. Restart it in the NewebPay dashboard first.', 'moksa-for-woocommerce' ) );
	}

	private static function hold_back( \WC_Subscription $subscription, string $note ): void {
		self::stop( $subscription, $note );
	}

	/** 委託不會再扣款：能轉保留就轉保留，不支援暫停時改取消。 */
	private static function stop( \WC_Subscription $subscription, string $note ): void {
		self::$syncing = true;
		try {
			if ( $subscription->can_be_updated_to( 'on-hold' ) ) {
				$subscription->update_status( 'on-hold', $note );
			} elseif ( $subscription->can_be_updated_to( 'cancelled' ) ) {
				$subscription->update_status( 'cancelled', $note );
			} else {
				$subscription->add_order_note( $note );
			}
		} catch ( \Exception $e ) {
			$subscription->add_order_note( $note );
			Helper::log( 'period subscription status not changed: ' . $e->getMessage() );
		} finally {
			self::$syncing = false;
		}
	}

	private static function alter( $subscription, string $type, bool $force = false ): bool {
		if ( ( self::$syncing && ! $force ) || ! $subscription instanceof \WC_Subscription ) {
			return false;
		}
		$period_no = (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_NO );
		$order_no  = (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_ORDER_NO );
		if ( '' === $period_no || '' === $order_no ) {
			return false;
		}
		// 已終止的委託不再重送（pending-cancel → cancelled 會連續觸發兩次）。
		if ( '' !== (string) $subscription->get_meta( Keys::NEWEBPAY_PERIOD_ENDED ) && 'terminate' === $type ) {
			return true;
		}
		$resp = Period::alter_status( $order_no, $period_no, $type );
		if ( $resp['ok'] && 'terminate' === $type ) {
			$subscription->update_meta_data( Keys::NEWEBPAY_PERIOD_ENDED, current_time( 'mysql' ) );
			$subscription->save();
		}
		$subscription->add_order_note(
			$resp['ok']
				/* translators: 1: action, 2: NewebPay message */
				? sprintf( __( 'NewebPay mandate updated (%1$s): %2$s', 'moksa-for-woocommerce' ), $type, $resp['message'] )
				/* translators: 1: action, 2: NewebPay message */
				: sprintf( __( 'The NewebPay mandate could not be updated (%1$s): %2$s. Update it in the NewebPay dashboard so the customer is charged correctly.', 'moksa-for-woocommerce' ), $type, $resp['message'] )
		);
		if ( ! $resp['ok'] && 'terminate' === $type ) {
			self::notify_admin( $subscription );
		}
		return $resp['ok'];
	}
}
