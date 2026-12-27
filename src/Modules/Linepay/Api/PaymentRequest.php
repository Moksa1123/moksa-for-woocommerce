<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Linepay\Api;

use Exception;
use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Linepay\Constants;
use Moksafowo\Modules\Linepay\LinePay;
use Moksafowo\Modules\Linepay\StatusCode;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\TradeLog;
use Moksafowo\Order\Meta\Keys;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class PaymentRequest {

	/** 導回訂單頁時帶的結果，由 PaymentResponse 顯示給顧客。 */
	public const RESULT_ARG          = 'moksafowo_linepay_result';
	public const RESULT_ALREADY_PAID = 'already_paid';
	public const RESULT_CHECKING     = 'checking';
	public const RESULT_NOT_CHARGED  = 'not_charged';
	public const RESULT_AMOUNT       = 'amount_changed';

	/** 查詢回這幾種，確定沒有扣款。 */
	private const NOT_CHARGED = [ StatusCode::UNAUTH, StatusCode::AUTHED, StatusCode::CANCELLED_EXPIRED, StatusCode::FAILED ];

	protected $gateway;

	public function __construct( $gateway ) {
		$this->gateway = $gateway;
		add_action( 'moksafowo_linepay_process_confirm_failed', array( $this, 'on_process_confirm_failed' ), 10, 1 );
	}

	public function request( $order_id ) {

		try {

			$order = wc_get_order( $order_id );
			if ( $order->is_paid() ) {
				return $this->no_new_payment( $order );
			}
			$product_info = array( 'packages' => $this->get_product_info( $order ) );
			$order_id     = $order->get_id();
			$currency     = $order->get_currency();
			$std_amount   = Currency::get_standardized( $order->get_total(), $currency );

			if ( ! Currency::valid_currency_scale( $std_amount ) ) {
				throw new Exception( sprintf( Constants::LOG_TEMPLATE_RESERVE_UNVALID_CURRENCY_SCALE, $order_id, $std_amount, $currency, Currency::get_currency_scale( $currency ), Currency::get_amount_precision( $std_amount ) ) );
			}

			$body = array(
				'orderId'  => $order_id,
				'amount'   => $std_amount,
				'currency' => $currency,
			);

			$confirm_token = self::callback_token( $order_id, Constants::REQUEST_TYPE_CONFIRM );
			$cancel_token  = self::callback_token( $order_id, Constants::REQUEST_TYPE_CANCEL );

			$redirect_urls = array(
				'redirectUrls' => array(
					'confirmUrl'     => esc_url_raw(
						add_query_arg(
							array(
								'request_type'    => Constants::REQUEST_TYPE_CONFIRM,
								'order_id'        => $order_id,
								'moksafowo_token' => $confirm_token,
							),
							WC()->api_request_url( 'moksafowo_linepay_payment' )
						)
					),
					'confirmUrlType' => Constants::CONFIRM_URLTYPE_CLIENT,
					'cancelUrl'      => esc_url_raw(
						add_query_arg(
							array(
								'request_type'    => Constants::REQUEST_TYPE_CANCEL,
								'order_id'        => $order_id,
								'moksafowo_token' => $cancel_token,
							),
							WC()->api_request_url( 'moksafowo_linepay_payment' )
						)
					),
				),
			);

			$capture = (bool) apply_filters( 'moksafowo_linepay_payment_capture', true );
			// 訂閱改走自動付款：confirm 會回 regKey，續扣不用顧客在場。
			$pay_type = $this->gateway->supports( 'subscriptions' ) && Subscriptions::order_has_subscription( $order )
				? Constants::PAYMENT_TYPE_PREAPPROVED
				: strtoupper( $this->gateway->payment_type );
			$options  = array(
				'options' => array(
					'payment' => array(
						'payType' => $pay_type,
						'capture' => $capture,
					),
					'extra'   => array(
						'branchName' => '',
					),
				),
			);

			$url = Url::request_url( Constants::REQUEST_TYPE_REQUEST );
			LinePay::log( sprintf( '[request][order_id:%s] http request url : %s', $order_id, $url ) );

			$body         = array_merge( $body, $product_info, $redirect_urls, $options );
			$request_args = $this->build_execute_request_args( $url, $body );
			LinePay::log( sprintf( '[request][order_id:%s] execute request_args: %s', $order_id, wc_print_r( Signature::redact_request_args( $request_args ), true ) ) );

			$result = $this->execute( $url, $request_args );
			LinePay::log( '[request] execute result: ' . wc_print_r( $result, true ) );

			if ( '0000' !== $result->returnCode ) {
				throw new Exception( sprintf( 'Execute LINE Pay Request API failed. Return code: %s. Response message: %s', $result->returnCode, $result->returnMessage ) );
			}

			// 等回應時，另一個分頁可能正在付款或已經付清：不蓋掉那筆的交易編號，也不再帶顧客去付款。
			if ( ! PaidOrder::hold( $order ) ) {
				return $this->no_new_payment( $order );
			}
			try {
				$order = PaidOrder::reload( $order );
				if ( self::has_payment( $order ) ) {
					return $this->no_new_payment( $order );
				}
				$transaction_id = (string) $result->info->transactionId;
				self::close_current( $order );
				$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_RESERVED );
				$order->update_meta_data( Keys::LINEPAY_RESERVED_TXN_ID, $transaction_id );
				$order->update_meta_data( Keys::LINEPAY_RESERVED_AMOUNT, (string) $std_amount );
				$order->update_meta_data( Keys::LINEPAY_CAPTURE, $capture ? 'yes' : 'no' );
				$sent                    = self::sent_transactions( $order );
				$sent[ $transaction_id ] = (string) $std_amount;
				$order->update_meta_data( Keys::LINEPAY_SENT_TXNS, array_slice( $sent, -20, null, true ) );
				$order->save();
			} finally {
				PaidOrder::let_go( $order );
			}

			$this->check_payment_and_update_order_note( $order, 'Check payment status after requested' );

			return array(
				'result'   => 'success',
				'redirect' => $result->info->paymentUrl->web,
			);

		} catch ( Exception $e ) {

			LinePay::log( 'process payment request error:' . $e->getMessage(), 'error' );

			wc_add_wp_error_notices( new WP_Error( 'process_payment_request', __( '[LINE Pay] We received your order, but the payment did not go through. Please try paying again.', 'moksa-for-woocommerce' ) ) );

			return array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_payment_url( false ),
			);
		}
	}

	/** @return array<string,string> 這張單取過的交易編號 => 金額。 */
	private static function sent_transactions( \WC_Order $order ): array {
		$sent = $order->get_meta( Keys::LINEPAY_SENT_TXNS );
		$list = [];
		foreach ( is_array( $sent ) ? $sent : [] as $id => $amount ) {
			$list[ (string) $id ] = (string) $amount;
		}
		// 沒有清單的訂單只認目前這筆。
		$current = (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
		if ( '' !== $current && ! isset( $list[ $current ] ) ) {
			$list[ $current ] = (string) $order->get_meta( Keys::LINEPAY_RESERVED_AMOUNT );
		}
		return $list;
	}

	/** 退款後重新付款會換成新的取號：先記下原本那筆已經處理完，它的返回頁再開時才不會又被確認。 */
	private static function close_current( \WC_Order $order ): void {
		$current = (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
		if ( self::is_closed( $order, $current ) ) {
			$closed   = self::closed_transactions( $order );
			$closed[] = $current;
			TradeLog::note(
				$order,
				$current,
				[
					'via'  => 'LINE Pay',
					'paid' => Constants::PAYMENT_STATUS_CANCELLED !== (string) $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS ),
				]
			);
			$order->update_meta_data(
				Keys::LINEPAY_CLOSED_TXNS,
				array(
					'order' => $order->get_id(),
					'txns'  => array_slice( array_values( array_unique( $closed ) ), -20 ),
				)
			);
		}
		$order->update_meta_data( Keys::LINEPAY_CONFIRMED, false );
	}

	/** @return string[] 續扣單會從訂閱複製欄位，記的不是這張單就不算。 */
	private static function closed_transactions( \WC_Order $order ): array {
		return array_map( 'strval', array_keys( TradeLog::of( $order, 'LINE Pay' ) ) );
	}

	/** 這筆已經記過付款成功或已處理完：不管 LINE Pay 查詢回什麼，都不能再確認、入帳或改訂單。 */
	private static function is_closed( \WC_Order $order, string $transaction_id ): bool {
		if ( '' === $transaction_id ) {
			return false;
		}
		if ( (string) $order->get_transaction_id() === $transaction_id || in_array( $transaction_id, self::closed_transactions( $order ), true ) ) {
			return true;
		}
		// 目前這筆：確認成功過，之後不管是請款、退款還是取消授權。
		$status = (string) $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS );
		return (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) === $transaction_id
			&& ( Constants::PAYMENT_STATUS_REFUNDED === $status
				|| ( wc_string_to_bool( $order->get_meta( Keys::LINEPAY_CONFIRMED ) ) && ! in_array( $status, [ '', Constants::PAYMENT_STATUS_RESERVED ], true ) ) );
	}

	/**
	 * 店家在後台確認一筆已處理完的交易：訂單已付款才算成功，其他要說明沒有收款。
	 *
	 * @throws Exception 訂單沒有付款.
	 */
	private static function closed_result( \WC_Order $order ): bool {
		if ( $order->is_paid() ) {
			return true;
		}
		if ( in_array( $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS ), [ Constants::PAYMENT_STATUS_REFUNDED, Constants::PAYMENT_STATUS_CANCELLED ], true ) ) {
			throw new Exception( esc_html__( 'This LINE Pay payment was already refunded or its authorization was cancelled, so no money was collected. The order is not paid.', 'moksa-for-woocommerce' ) );
		}
		throw new Exception( esc_html__( 'This LINE Pay transaction was already processed earlier, so it was not charged again. The order is not marked as paid. Check the transaction in the LINE Pay merchant center.', 'moksa-for-woocommerce' ) );
	}

	/**
	 * 先前開的付款頁沒付成，而訂單已經取了新的編號：把新的那筆放回去，訂單狀態不動。
	 * 查不到、或查到已扣款，回 false 照一般流程處理。
	 */
	private function keep_newer( \WC_Order $order, string $transaction_id, string $newer, string $newer_amount ): bool {
		try {
			$check = $this->check( $order, $transaction_id );
		} catch ( Exception $e ) {
			LinePay::log( sprintf( '[confirm][order_id:%s] check failed: %s', $order->get_id(), $e->getMessage() ), 'error' );
			return false;
		}
		$code  = (string) $check->returnCode;
		$order = PaidOrder::reload( $order );
		if ( $order->is_paid() || ! in_array( $code, self::NOT_CHARGED, true ) ) {
			return false;
		}
		$order->update_meta_data( Keys::LINEPAY_RESERVED_TXN_ID, $newer );
		$order->update_meta_data( Keys::LINEPAY_RESERVED_AMOUNT, $newer_amount );
		$order->delete_meta_data( Keys::LINEPAY_UNCLEAR_TXN );
		$order->save();
		$order->add_order_note(
			\Moksafowo\Order\Note::build(
				/* translators: %s: LINE Pay message */
				sprintf( __( 'LINE Pay could not confirm the payment, so its status was checked: %s', 'moksa-for-woocommerce' ), (string) $check->returnMessage ),
				[
					__( 'Status code', 'moksa-for-woocommerce' )    => $code,
					__( 'Transaction ID', 'moksa-for-woocommerce' ) => $transaction_id,
				]
			)
		);
		return true;
	}

	/** 店家按確認沒成功：查到確定沒扣款才清掉「結果不明」；查不到或看不懂就留著，下一筆付款前會再查。 */
	private function clear_if_not_charged( \WC_Order $order, string $transaction_id ): void {
		try {
			$code = (string) $this->check( $order, $transaction_id )->returnCode;
		} catch ( Exception $e ) {
			LinePay::log( sprintf( '[confirm][order_id:%s] check failed: %s', $order->get_id(), $e->getMessage() ), 'error' );
			return;
		}
		$order = PaidOrder::reload( $order );
		if ( in_array( $code, self::NOT_CHARGED, true ) && $transaction_id === (string) $order->get_meta( Keys::LINEPAY_UNCLEAR_TXN ) ) {
			$order->delete_meta_data( Keys::LINEPAY_UNCLEAR_TXN );
			$order->save();
		}
	}

	private static function uses_line_pay( \WC_Order $order ): bool {
		return str_starts_with( (string) $order->get_payment_method(), Constants::ID );
	}

	/** 已授權、等店家請款。 */
	private static function is_waiting_for_capture( \WC_Order $order ): bool {
		return self::is_authorized_not_captured( $order ) && $order->has_status( 'on-hold' );
	}

	/** 錢已經收到或正在處理，不能再扣一筆。取消後才收到錢的訂單在保留中，不算已付款，要另外看。 */
	private static function has_payment( \WC_Order $order ): bool {
		return $order->is_paid()
			|| $order->has_status( 'refunded' )
			|| self::is_waiting_for_capture( $order )
			|| ( $order->has_status( 'on-hold' ) && 'yes' === $order->get_meta( Keys::PAID_AFTER_CANCEL ) );
	}

	/** 已經付清或另一筆正在處理：不帶顧客去付新的一筆。 */
	private function no_new_payment( \WC_Order $order ): array {
		$order = PaidOrder::reload( $order );
		return array(
			'result'   => 'success',
			'redirect' => $this->result_url( $order, $order->is_paid() ? self::RESULT_ALREADY_PAID : self::RESULT_CHECKING ),
		);
	}

	private function result_url( \WC_Order $order, string $result = '' ): string {
		$url = $this->get_return_url( $order );
		return '' === $result ? $url : add_query_arg( self::RESULT_ARG, $result, $url );
	}

	/** @return never */
	private function go_to_order( \WC_Order $order, string $result = '' ): void {
		wp_safe_redirect( $this->result_url( $order, $result ) );
		exit;
	}

	/** LINE Pay 沒有明確答覆這筆有沒有扣款：不再送一次，請店家核對。 */
	private function ask_store_to_check( \WC_Order $order, string $transaction_id ): void {
		PaidOrder::ask_to_check(
			$order,
			$transaction_id,
			sprintf(
				/* translators: %s: LINE Pay transaction ID */
				__( 'LINE Pay did not clearly answer whether transaction %s was charged. It was not sent again. Check it in the LINE Pay merchant center before shipping or asking the customer to pay again.', 'moksa-for-woocommerce' ),
				$transaction_id
			),
			LinePay::is_sandbox()
		);
	}

	/** 店家核對後把訂單改回待付款，顧客就能再付；顧客自己觸發的狀態變更不算。 */
	public static function forget_unclear( $order_id, $order = null ): void {
		if ( ! $order instanceof \WC_Order || '' === (string) $order->get_meta( Keys::LINEPAY_UNCLEAR_TXN ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$order->delete_meta_data( Keys::LINEPAY_UNCLEAR_TXN );
		$order->save_meta_data();
	}

	/**
	 * 確認這筆之前，先弄清楚之前送出、結果不明的另一筆有沒有扣款。
	 * 回空字串才能確認這筆；其他是要告訴顧客的結果。
	 */
	private function settle_unclear( \WC_Order $order, string $transaction_id ): string {
		$unclear = (string) $order->get_meta( Keys::LINEPAY_UNCLEAR_TXN );
		if ( '' === $unclear || $unclear === $transaction_id ) {
			return '';
		}
		if ( self::is_closed( $order, $unclear ) ) {
			$order->delete_meta_data( Keys::LINEPAY_UNCLEAR_TXN );
			$order->save();
			return '';
		}
		try {
			$code = (string) $this->check( $order, $unclear )->returnCode;
		} catch ( Exception $e ) {
			LinePay::log( sprintf( '[confirm][order_id:%s] check failed: %s', $order->get_id(), $e->getMessage() ), 'error' );
			$code = '';
		}
		if ( StatusCode::COMPLETED === $code ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: LINE Pay transaction ID */
					__( 'LINE Pay shows that the earlier transaction %s went through, so it was recorded on this order.', 'moksa-for-woocommerce' ),
					$unclear
				)
			);
			$this->record_completed( $order, $unclear, self::sent_transactions( $order )[ $unclear ] ?? '' );
			return $this->leave_unconfirmed( $order, $transaction_id );
		}
		if ( in_array( $code, self::NOT_CHARGED, true ) ) {
			$order->delete_meta_data( Keys::LINEPAY_UNCLEAR_TXN );
			$order->save();
			return '';
		}
		if ( ! $order->has_status( 'on-hold' ) ) {
			$order->update_status( 'on-hold' );
		}
		PaidOrder::ask_to_check(
			$order,
			$transaction_id,
			sprintf(
				/* translators: 1: LINE Pay transaction ID that was not confirmed, 2: earlier LINE Pay transaction ID with an unknown result */
				__( 'The customer came back from LINE Pay with another payment (transaction %1$s), but it is still unclear whether transaction %2$s was charged. Transaction %1$s was not confirmed, so LINE Pay did not charge it. Check transaction %2$s in the LINE Pay merchant center. If it was not charged, change the order status to Pending payment so the customer can pay again.', 'moksa-for-woocommerce' ),
				$transaction_id,
				$unclear
			),
			LinePay::is_sandbox()
		);
		return self::RESULT_CHECKING;
	}

	/** LINE Pay 查詢回「已完成」的那一筆記到訂單上。 */
	private function record_completed( \WC_Order $order, string $transaction_id, string $amount ): void {
		if ( self::is_closed( $order, $transaction_id ) ) {
			return;
		}
		$order->update_meta_data( Keys::LINEPAY_CONFIRMED, true );
		$order->update_meta_data( Keys::LINEPAY_RESERVED_TXN_ID, $transaction_id );
		$order->update_meta_data( Keys::LINEPAY_RESERVED_AMOUNT, $amount );
		$order->delete_meta_data( Keys::LINEPAY_UNCLEAR_TXN );
		// 只授權的付款，LINE Pay 沒有說明查詢時會不會也回「已完成」：一律當成等店家請款，不直接入帳。
		if ( 'no' === $order->get_meta( Keys::LINEPAY_CAPTURE ) ) {
			$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_AUTHED );
			$order->save();
			$order->update_status( 'on-hold', __( 'The LINE Pay payment is authorized and awaiting confirmation', 'moksa-for-woocommerce' ) );
			return;
		}
		$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_CONFIRMED );
		$order->update_meta_data( Keys::LINEPAY_BALANCED_AMOUNT, $amount );
		$order->save();
		// 扣的是當時送出的金額，之後訂單金額可能改過。
		$currency = $order->get_currency();
		if ( '' !== $amount && ! $order->is_paid() && Currency::get_standardized( $amount, $currency ) !== Currency::get_standardized( $order->get_total(), $currency ) ) {
			PaidOrder::hold_mismatch( $order, $transaction_id, PaidOrder::mismatch_note( $order, $transaction_id, (float) $amount ), LinePay::is_sandbox(), (float) $amount );
			return;
		}
		PaidOrder::complete( $order, $transaction_id );
	}

	/** 這筆沒有送出確認扣款：先向 LINE Pay 查清楚狀態，才告訴顧客和店家沒扣款。 */
	private function leave_unconfirmed( \WC_Order $order, string $transaction_id ): string {
		try {
			$code = (string) $this->check( $order, $transaction_id )->returnCode;
		} catch ( Exception $e ) {
			LinePay::log( sprintf( '[confirm][order_id:%s] check failed: %s', $order->get_id(), $e->getMessage() ), 'error' );
			$code = '';
		}
		if ( StatusCode::COMPLETED === $code && $order->is_paid() ) {
			PaidOrder::duplicate_payment( $order, 'LINE Pay', $transaction_id, LinePay::is_sandbox() );
			return self::RESULT_CHECKING;
		}
		if ( ! in_array( $code, self::NOT_CHARGED, true ) ) {
			$this->ask_store_to_check( $order, $transaction_id );
			return self::RESULT_CHECKING;
		}
		// 有交易編號才是真的用別家付清；貨到付款這類也會是處理中，不能跟顧客說已付清。
		if ( ! self::uses_line_pay( $order ) && ! ( $order->is_paid() && '' !== (string) $order->get_transaction_id() ) ) {
			PaidOrder::note_once(
				$order,
				'unconfirmed:' . $transaction_id,
				sprintf(
					/* translators: 1: LINE Pay transaction ID, 2: payment method now set on the order */
					__( 'The customer came back from a LINE Pay page opened earlier (transaction %1$s), but the payment method of this order has since been changed to %2$s. The payment was not confirmed, so LINE Pay did not charge it. The order was not changed.', 'moksa-for-woocommerce' ),
					$transaction_id,
					$order->get_payment_method_title() ?: $order->get_payment_method()
				),
				LinePay::is_sandbox()
			);
			return self::RESULT_NOT_CHARGED;
		}
		PaidOrder::note_once(
			$order,
			'unconfirmed:' . $transaction_id,
			sprintf(
				/* translators: %s: LINE Pay transaction ID */
				__( 'The customer came back from LINE Pay with another payment (transaction %s), but this order was already paid or another payment was in progress. This payment was not confirmed, so LINE Pay did not charge it.', 'moksa-for-woocommerce' ),
				$transaction_id
			),
			LinePay::is_sandbox()
		);
		return $order->is_paid() ? self::RESULT_ALREADY_PAID : self::RESULT_CHECKING;
	}

	/**
	 * $transaction_id：LINE Pay 導回時帶的交易編號；店家在後台確認時沒有，用訂單上目前這筆。
	 *
	 * @throws Exception 店家在後台確認時，沒有確認成功就丟出原因.
	 */
	public function confirm( $order_id, $is_checkout = true, string $transaction_id = '' ) {

		$order   = wc_get_order( $order_id );
		$sending = false;
		$newer   = null;
		try {

			if ( ! $order ) {
				throw new Exception( 'Cant find order by order_id:' . $order_id );
			}

			$sent = self::sent_transactions( $order );
			if ( '' === $transaction_id ) {
				$transaction_id = (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
			}
			if ( self::is_closed( $order, $transaction_id ) ) {
				LinePay::log( sprintf( '[confirm][order_id:%s] transaction %s was already settled — not confirmed again', $order_id, $transaction_id ) );
				if ( $is_checkout ) {
					$this->go_to_order( $order );
				}
				return self::closed_result( $order );
			}
			if ( ! isset( $sent[ $transaction_id ] ) ) {
				LinePay::log( sprintf( '[confirm][order_id:%s] transaction %s was not requested by this order — not confirmed', $order_id, $transaction_id ), 'error' );
				if ( $is_checkout ) {
					$this->go_to_order( $order, self::RESULT_CHECKING );
				}
				throw new Exception( 'This LINE Pay transaction was not requested by this order.' );
			}

			// 檢查和扣款要在同一個鎖裡，別家金流才不會在中間把訂單付清。
			if ( ! PaidOrder::hold( $order ) ) {
				$order = PaidOrder::reload( $order );
				// 同一筆可能正由另一個請求確認，結果由它處理。
				if ( $transaction_id !== (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) || ! wc_string_to_bool( $order->get_meta( Keys::LINEPAY_CONFIRMED ) ) ) {
					$this->leave_unconfirmed( $order, $transaction_id );
				}
				if ( $is_checkout ) {
					$this->go_to_order( $order, self::RESULT_CHECKING );
				}
				throw new Exception( 'Another payment for this order is being processed.' );
			}
			$order = PaidOrder::reload( $order );

			$payment_status = (string) $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS );
			$is_current     = $transaction_id === (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
			if ( self::is_closed( $order, $transaction_id ) ) {
				LinePay::log( sprintf( '[confirm][order_id:%s] Already confirmed, skipping duplicate call', $order_id ) );
				if ( $is_checkout ) {
					$this->go_to_order( $order );
				}
				return self::closed_result( $order );
			}
			$result = self::has_payment( $order ) || ! self::uses_line_pay( $order )
				? $this->leave_unconfirmed( $order, $transaction_id )
				: $this->settle_unclear( $order, $transaction_id );
			if ( '' !== $result ) {
				if ( $is_checkout ) {
					$this->go_to_order( $order, $result );
				}
				throw new Exception( 'This order is already paid, or an earlier LINE Pay payment is still unclear, so LINE Pay was not charged.' );
			}
			if ( $is_checkout && Constants::PAYMENT_STATUS_RESERVED !== $payment_status ) {
				LinePay::log( sprintf( 'invalid status: %s to handle callback for order id: %s', $payment_status, $order_id ) );
				$this->go_to_order( $order );
			}

			$currency = $order->get_currency();

			// 訂單金額被改過就不能拿新金額 confirm 舊的預約交易。
			$std_amount          = Currency::get_standardized( $order->get_total(), $currency );
			$reserved_std_amount = $sent[ $transaction_id ];
			if ( '' === $reserved_std_amount ) {
				$reserved_std_amount = $std_amount;
			}

			if ( (string) $std_amount !== (string) $reserved_std_amount ) {
				if ( $is_checkout ) {
					PaidOrder::note_once(
						$order,
						'amount:' . $transaction_id,
						sprintf(
							/* translators: 1: LINE Pay transaction ID, 2: amount of that transaction, 3: current order total */
							__( 'The customer came back from a LINE Pay page opened before the order total changed (transaction %1$s was for %2$s, and the order total is now %3$s). The payment was not confirmed, so LINE Pay did not charge it. The order was not changed.', 'moksa-for-woocommerce' ),
							$transaction_id,
							$reserved_std_amount,
							$std_amount
						),
						LinePay::is_sandbox()
					);
					$this->go_to_order( $order, self::RESULT_AMOUNT );
				}
				throw new Exception( sprintf( Constants::LOG_TEMPLATE_CONFIRM_FAILURE_MISMATCH_ORDER_AMOUNT, $std_amount, $reserved_std_amount ) );
			}

			$sending = true;
			if ( ! $is_current ) {
				$newer = array( (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ), (string) $order->get_meta( Keys::LINEPAY_RESERVED_AMOUNT ) );
			}
			$order->update_meta_data( Keys::LINEPAY_CONFIRMED, true );
			// 送出前就記下，程式中斷也知道這筆可能已扣款；有明確結果才清掉。
			$order->update_meta_data( Keys::LINEPAY_UNCLEAR_TXN, $transaction_id );
			// 之後查詢、請款、取消授權都用正在確認的這筆，不是最後取號的那筆。
			$order->update_meta_data( Keys::LINEPAY_RESERVED_TXN_ID, $transaction_id );
			$order->update_meta_data( Keys::LINEPAY_RESERVED_AMOUNT, (string) $reserved_std_amount );
			$order->save();

			$url = Url::request_url( Constants::REQUEST_TYPE_CONFIRM, array( 'transaction_id' => $transaction_id ) );
			LinePay::log( sprintf( '[confirm][order_id:%s] http request url : %s', $order_id, $url ) );

			$body = array(
				'amount'   => $std_amount,
				'currency' => $currency,
			);

			$request_args = $this->build_execute_request_args( $url, $body );
			LinePay::log( sprintf( '[confirm][order_id:%s] http_request request_args: %s', $order_id, wc_print_r( Signature::redact_request_args( $request_args ), true ) ) );

			$this->check_payment_and_update_order_note( $order, 'Check payment status before confirm' );

			$result = $this->execute( $url, $request_args, 40 );

			if ( '0000' !== $result->returnCode ) {
				if ( $is_checkout ) {
					$order->add_order_note(
						\Moksafowo\Order\Note::build(
							/* translators: %s: LINE Pay message */
							sprintf( __( 'LINE Pay declined the payment: %s', 'moksa-for-woocommerce' ), (string) $result->returnMessage ),
							[ __( 'Status code', 'moksa-for-woocommerce' ) => (string) $result->returnCode ]
						)
					);
				}
				throw new Exception( sprintf( 'Execute LINE Pay Confirm API failed. Return code: %s. Return Message: %s', $result->returnCode, $result->returnMessage ) );
			}

			// 確認期間訂單可能被別的程式改過。
			$order = PaidOrder::reload( $order );
			$order->delete_meta_data( Keys::LINEPAY_UNCLEAR_TXN );
			$order->save();
			if ( PaidOrder::second_payment( $order, 'LINE Pay', $transaction_id, LinePay::is_sandbox() ) ) {
				if ( $is_checkout ) {
					$this->go_to_order( $order );
				}
				return true;
			}

			$confirmed_amount = 0;
			foreach ( $result->info->payInfo as $item ) {
				$confirmed_amount += $item->amount;
			}

			if ( ! empty( $result->info->regKey ) ) {
				Subscriptions::store_payment_meta( $order, array( Keys::LINEPAY_REGKEY => (string) $result->info->regKey ) );
			}

			// 先授權後請款：confirm 只授權，商家按確認請款才入帳。
			if ( 'no' === $order->get_meta( Keys::LINEPAY_CAPTURE ) ) {
				$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_AUTHED );
				$order->save();
				if ( ! $order->is_paid() ) {
					$order->update_status( 'on-hold', __( 'The LINE Pay payment is authorized and awaiting confirmation', 'moksa-for-woocommerce' ) );
				}
				if ( $is_checkout ) {
					WC()->cart->empty_cart();
					wp_safe_redirect( $this->get_return_url( $order ) );
					exit;
				}
				return true;
			}

			PaidOrder::complete( $order, $transaction_id );

			$std_confirmed_amount = Currency::get_standardized( $confirmed_amount );
			$order->update_meta_data( Keys::LINEPAY_BALANCED_AMOUNT, $std_confirmed_amount );
			$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_CONFIRMED );
			$order->save();

			if ( $is_checkout ) {
				WC()->cart->empty_cart();
				wp_safe_redirect( $this->get_return_url( $order ) );
				exit;
			} else {
				return true;
			}
		} catch ( Exception $e ) {

			LinePay::log( 'process payment confirm error:' . $e->getMessage() );

			if ( ! $order ) {
				throw $e;
			}
			if ( $sending && strpos( $e->getMessage(), '1172' ) === false ) {
				$order->update_meta_data( Keys::LINEPAY_CONFIRMED, false );
				$order->save();
			}

			if ( ! $is_checkout ) {
				if ( $sending ) {
					$this->clear_if_not_charged( $order, $transaction_id );
				}
				throw $e;
			}
			// 還沒送出確認就沒有扣款，不用查狀態，訂單也不動。
			if ( ! $sending ) {
				$this->go_to_order( $order );
			}
			if ( null !== $newer && $this->keep_newer( $order, $transaction_id, ...$newer ) ) {
				$this->go_to_order( $order );
			}
			do_action( 'moksafowo_linepay_process_confirm_failed', $order );
		}
	}

	public function on_process_confirm_failed( $order ): void {

		WC()->session->set( 'order_awaiting_payment', false );

		$result = '';
		try {

			$order = PaidOrder::reload( $order );
			if ( $order->is_paid() ) {
				return;
			}
			$check_status = $this->check( $order );
			$check_code   = $check_status->returnCode;
			$check_msg    = $check_status->returnMessage;
			$check_info   = sprintf( '[confirm][order_id:%s] Check payment status when confirm failed, return code:%s, return message:%s', $order->get_id(), $check_code, $check_msg );
			LinePay::log( $check_info );
			$order->add_order_note(
				\Moksafowo\Order\Note::build(
					/* translators: %s: LINE Pay message */
					sprintf( __( 'LINE Pay could not confirm the payment, so its status was checked: %s', 'moksa-for-woocommerce' ), (string) $check_msg ),
					[ __( 'Status code', 'moksa-for-woocommerce' ) => $check_code ]
				)
			);

			$checked = (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
			if ( $checked === (string) $order->get_meta( Keys::LINEPAY_UNCLEAR_TXN ) && in_array( $check_code, self::NOT_CHARGED, true ) ) {
				$order->delete_meta_data( Keys::LINEPAY_UNCLEAR_TXN );
			}

			if ( StatusCode::COMPLETED === $check_code ) {
				$this->record_completed( $order, $checked, (string) $order->get_meta( Keys::LINEPAY_RESERVED_AMOUNT ) );
			} elseif ( StatusCode::AUTHED === $check_code ) {
				$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_AUTHED );
				$order->save();
				$order->update_status( 'on-hold' );
				$order->add_order_note( __( 'The LINE Pay payment is authorized and awaiting confirmation', 'moksa-for-woocommerce' ) );

			} elseif ( StatusCode::CANCELLED_EXPIRED === $check_code ) {
				$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_CANCELLED );
				$order->save();
				$order->update_status( LinePay::fail_order_status() );
				$order->add_order_note( __( 'The LINE Pay payment was cancelled or has expired', 'moksa-for-woocommerce' ) );

			} elseif ( StatusCode::FAILED === $check_code ) {
				$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_FAILED );
				$order->save();
				$order->update_status( LinePay::fail_order_status() );
				$order->add_order_note( __( 'The LINE Pay transaction failed', 'moksa-for-woocommerce' ) );

			} elseif ( StatusCode::UNAUTH === $check_code ) {
				// 顧客還沒在 LINE Pay 同意付款，不會扣款：訂單不動，可以再付一次。
				$order->save();

			} else {
				$order->update_status( 'on-hold' );
				$order->add_order_note(
					sprintf(
						/* translators: %s: LINE Pay check status return code */
						__( 'LINE Pay could not confirm the payment (status code %s)', 'moksa-for-woocommerce' ),
						$check_code
					)
				);
				$this->ask_store_to_check( $order, $checked );
				$result = self::RESULT_CHECKING;
			}
		} catch ( Exception $e ) {
			LinePay::log( 'check status failed, error:' . $e->getMessage(), 'error' );
			// 確認和查詢都沒有答覆：可能已扣款，轉保留才不會讓顧客再付一次。
			$order->update_status( 'on-hold' );
			$this->ask_store_to_check( $order, (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) );
			$result = self::RESULT_CHECKING;
		} finally {
			$this->go_to_order( $order, $result );
		}
	}

	public function cancel( $order_id ): void {

		$order                   = wc_get_order( $order_id );
		$reserved_transaction_id = $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );

		WC()->session->set( 'order_awaiting_payment', false );

		LinePay::log( sprintf( Constants::LOG_TEMPLATE_PAYMENT_CANCEL, $order_id, $reserved_transaction_id ) );

		wp_safe_redirect( $this->get_return_url( $order ) );
		exit;
	}

	public function refund( $order_id, $refund_amount, $reason = '' ) {

		$order             = wc_get_order( $order_id );
		$std_refund_amount = Currency::get_standardized( $refund_amount );

		if ( false === $order ) {
			return new WP_Error(
				'process_refund_request',
				sprintf(
					/* translators: %s: WooCommerce order ID being refunded */
					__( 'Unable to find order #%s', 'moksa-for-woocommerce' ),
					$order_id
				),
				array(
					'order_id'      => $order_id,
					'refund_amount' => $std_refund_amount,
				)
			);
		}

		// 已授權未請款不能退款，要取消授權或只請款剩下的金額。
		if ( self::is_authorized_not_captured( $order ) ) {
			return $this->refund_before_capture( $order, $std_refund_amount );
		}

		$transaction_id = $order->get_transaction_id();
		if ( '' === (string) $transaction_id ) {
			// 還沒 confirm：LINE Pay 那邊沒有可退的交易。
			return new WP_Error( 'moksafowo_linepay_refund_failed', __( 'This LINE Pay payment has not been completed, so there is nothing to refund through LINE Pay.', 'moksa-for-woocommerce' ) );
		}

		$remaining_refund_amount = $order->get_remaining_refund_amount();
		LinePay::log( 'remaining refund:' . $remaining_refund_amount );
		$is_partial_refund = ( $remaining_refund_amount > 0 ) ? true : false;

		return $this->do_refund( $order, $transaction_id, $std_refund_amount, $is_partial_refund );
	}

	public static function is_authorized_not_captured( \WC_Order $order ): bool {
		return 'no' === $order->get_meta( Keys::LINEPAY_CAPTURE )
			&& Constants::PAYMENT_STATUS_AUTHED === $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS )
			&& wc_string_to_bool( $order->get_meta( Keys::LINEPAY_CONFIRMED ) );
	}

	/** 已授權未請款只能 void 或 capture：剩餘金額 0 就取消授權，否則只請款剩下的。 */
	private function refund_before_capture( \WC_Order $order, $std_refund_amount ) {
		$currency = $order->get_currency();
		$left     = Currency::get_standardized( (float) $order->get_total() - (float) $order->get_total_refunded(), $currency );
		if ( (float) $left < 0 ) {
			return new WP_Error( 'moksafowo_linepay_refund_failed', __( 'The refund amount is more than the payment amount.', 'moksa-for-woocommerce' ) );
		}

		if ( 0.0 === (float) $left ) {
			$url = Url::request_url( Constants::REQUEST_TYPE_VOID, array( 'transaction_id' => (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) ) );
			try {
				$resp = $this->execute( $url, $this->build_execute_request_args( $url, null ) );
			} catch ( Exception $e ) {
				// 斷線或非 200：可能已取消授權，結果未知。
				return $this->refund_before_capture_unknown( $order, $std_refund_amount, $e->getMessage() );
			}
			if ( '0000' !== (string) ( $resp->returnCode ?? '' ) ) {
				return $this->refund_before_capture_failed( $order, sprintf( '%s %s', (string) ( $resp->returnCode ?? '' ), (string) ( $resp->returnMessage ?? '' ) ) );
			}
			$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_CANCELLED );
			$order->save();
			$order->add_order_note(
				/* translators: %s: refund amount */
				sprintf( __( 'LINE Pay cancelled the authorisation for this refund of %s, so the customer is not charged.', 'moksa-for-woocommerce' ), $std_refund_amount )
			);
			return true;
		}

		try {
			$this->capture( $order, (string) $left );
		} catch ( Exception $e ) {
			// 1199、1280–1298：LINE Pay 會自動取消這筆付款。
			$code = (int) $e->getCode();
			if ( 1199 === $code || ( $code >= 1280 && $code <= 1298 ) ) {
				$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_CANCELLED );
				$order->save();
				$note = __( 'LINE Pay cancelled the whole payment after the capture failed, so the customer has not been charged anything for this order. Check the order and collect payment again if needed.', 'moksa-for-woocommerce' );
				\Moksafowo\Refund\Guard::flag( $order, (string) $order->get_total(), $note );
				return $this->refund_before_capture_failed( $order, $e->getMessage() . ' ' . $note );
			}
			if ( 0 === $code ) {
				// 沒有回應碼：可能已請款，結果未知。
				return $this->refund_before_capture_unknown( $order, $std_refund_amount, $e->getMessage() );
			}
			return $this->refund_before_capture_failed( $order, $e->getMessage() );
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: refund amount, 2: amount captured */
				__( 'For this refund of %1$s, LINE Pay captured only the remaining %2$s.', 'moksa-for-woocommerce' ),
				$std_refund_amount,
				$left
			)
		);
		return true;
	}

	/** 結果未知：擋後續退款與請款、列進待處理。 */
	private function refund_before_capture_unknown( \WC_Order $order, $std_refund_amount, string $detail ): WP_Error {
		$note = __( 'Could not confirm the result with LINE Pay. LINE Pay may have already cancelled or captured this payment, so check it in the LINE Pay merchant center before trying again.', 'moksa-for-woocommerce' );
		\Moksafowo\Refund\Guard::flag( $order, (string) $std_refund_amount, $note );
		return $this->refund_before_capture_failed( $order, $detail . ' ' . $note );
	}

	private function refund_before_capture_failed( \WC_Order $order, string $detail ): WP_Error {
		/* translators: %s: LINE Pay error */
		$msg = sprintf( __( 'The LINE Pay payment is not captured yet, and cancelling or reducing it failed: %s', 'moksa-for-woocommerce' ), $detail );
		$order->add_order_note( $msg );
		return new WP_Error( 'moksafowo_linepay_refund_failed', $msg );
	}

	/**
	 * 金額預設是訂單總額−已退（請款前退過的不能再收）。
	 *
	 * @throws Exception When the capture request fails（code 是 LINE Pay 的 returnCode）.
	 */
	public function capture( \WC_Order $order, ?string $std_amount = null ): bool {
		if ( ! PaidOrder::hold( $order ) ) {
			throw new Exception( esc_html__( 'Another request is handling this order. Please try again shortly.', 'moksa-for-woocommerce' ), 409 );
		}
		try {
			return $this->capture_now( $order, $std_amount );
		} finally {
			PaidOrder::let_go( $order );
		}
	}

	/** @throws Exception 訂單已由別筆付清，或請款失敗. */
	private function capture_now( \WC_Order $order, ?string $std_amount ): bool {
		// 店家可能先手動把訂單改成處理中，那種單沒有交易編號，照樣要能請款。
		$fresh = PaidOrder::reload( $order );
		if ( $fresh->is_paid() && ! in_array( (string) $fresh->get_transaction_id(), [ '', (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID ) ], true ) ) {
			throw new Exception( esc_html__( 'This order is already paid, so LINE Pay was not asked to capture the authorized payment.', 'moksa-for-woocommerce' ), 409 );
		}
		$transaction_id = (string) $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );
		$currency       = $order->get_currency();
		$std_amount     = $std_amount ?? Currency::get_standardized( (float) $order->get_total() - (float) $order->get_total_refunded(), $currency );
		if ( (float) $std_amount <= 0 ) {
			throw new Exception( esc_html__( 'Nothing is left to capture on this order.', 'moksa-for-woocommerce' ) );
		}
		$url          = Url::request_url( Constants::REQUEST_TYPE_CAPTURE, array( 'transaction_id' => $transaction_id ) );
		$request_args = $this->build_execute_request_args(
			$url,
			array(
				'amount'   => $std_amount,
				'currency' => $currency,
			),
			40
		);
		$result       = $this->execute( $url, $request_args, 40 );
		if ( ! $result || '0000' !== $result->returnCode ) {
			throw new Exception( esc_html( sprintf( 'Execute LINE Pay Capture API failed. Return code: %s. Return Message: %s', $result->returnCode ?? '', $result->returnMessage ?? '' ) ), (int) ( $result->returnCode ?? 0 ) );
		}
		$order->update_meta_data( Keys::LINEPAY_BALANCED_AMOUNT, $std_amount );
		$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_CONFIRMED );
		$order->save();
		PaidOrder::complete( $order, (string) ( $result->info->transactionId ?? $transaction_id ) );
		return true;
	}

	/** @throws Exception 連線失敗或 LINE Pay 回應非 200 時. */
	public function preapproved_pay( \WC_Order $order, string $reg_key, string $order_ref ) {
		$currency   = $order->get_currency();
		$std_amount = Currency::get_standardized( $order->get_total(), $currency );
		$names      = array();
		foreach ( $order->get_items() as $item ) {
			$names[] = $item->get_name();
		}
		$url          = Url::request_url( Constants::REQUEST_TYPE_PREAPPROVED_PAY, array( 'reg_key' => rawurlencode( $reg_key ) ) );
		$request_args = $this->build_execute_request_args(
			$url,
			array(
				'productName' => mb_substr( implode( ', ', $names ), 0, 4000 ),
				'amount'      => $std_amount,
				'currency'    => $currency,
				'orderId'     => $order_ref,
				'capture'     => true,
			),
			40
		);
		LinePay::log( sprintf( '[preapproved][order_id:%s] request', $order->get_id() ) );
		return $this->execute( $url, $request_args, 40 );
	}

	public function expire_regkey( string $reg_key ): bool {
		$url          = Url::request_url( Constants::REQUEST_TYPE_PREAPPROVED_EXPIRE, array( 'reg_key' => rawurlencode( $reg_key ) ) );
		$request_args = $this->build_execute_request_args( $url, null );
		try {
			$result = $this->execute( $url, $request_args );
		} catch ( Exception $e ) {
			return false;
		}
		return isset( $result->returnCode ) && '0000' === $result->returnCode;
	}

	/**
	 * @return object|null 已付款交易的 info；查不到回 null。
	 * @throws Exception 連線失敗時.
	 */
	public function find_payment_by_order_ref( string $order_ref ) {
		$url          = Url::request_url( Constants::REQUEST_TYPE_DETAILS_BY_ORDER, array( 'order_id' => rawurlencode( $order_ref ) ) );
		$request_args = $this->build_execute_request_args( $url, null, 20, 'GET' );
		$result       = $this->execute( $url, $request_args, 20 );
		if ( ! isset( $result->returnCode ) || '0000' !== $result->returnCode || empty( $result->info ) || ! is_array( $result->info ) ) {
			return null;
		}
		foreach ( $result->info as $row ) {
			if ( isset( $row->transactionId, $row->transactionType ) && 'PAYMENT' === $row->transactionType && (string) ( $row->orderId ?? '' ) === $order_ref ) {
				return $row;
			}
		}
		return null;
	}

	public function check( $order, string $transaction_id = '' ) {

		$reserved_transaction_id = '' !== $transaction_id ? $transaction_id : $order->get_meta( Keys::LINEPAY_RESERVED_TXN_ID );

		if ( empty( $reserved_transaction_id ) ) {
			throw new Exception( esc_html__( 'no transaction_id is found', 'moksa-for-woocommerce' ) );
		}

		$url = Url::request_url( Constants::REQUEST_TYPE_CHECK, array( 'transaction_id' => $reserved_transaction_id ) );
		LinePay::log( sprintf( '[check][order_id:%s] http request url : %s', $order->get_id(), $url ) );

		$request_args = $this->build_execute_request_args( $url, null, 20, 'GET' );
		LinePay::log( sprintf( '[check][order_id:%s] execute request_args: %s', $order->get_id(), wc_print_r( Signature::redact_request_args( $request_args ), true ) ) );

		return $this->execute( $url, $request_args, 20 );
	}

	private function build_execute_request_args( $url, $body = null, $timeout = 20, $method = 'POST' ) {

		$channel_info = LinePay::get_channel_info();
		$request_time = Signature::generate_request_time();

		$request_body = '';
		if ( ! is_null( $body ) ) {
			if ( is_array( $body ) ) {
				$request_body = wp_json_encode( $body );
			} else {
				$request_body = $body;
			}
		}

		$headers = array(
			'content-type'               => 'application/json; charset=UTF-8',
			'X-LINE-ChannelId'           => $channel_info['channel_id'],
			'X-LINE-Authorization-Nonce' => $request_time,
			'X-LINE-Authorization'       => Signature::generate_signature( $channel_info['channel_secret'], $url, $request_body, $request_time, $method ),
		);

		$request_args = array(
			'httpversion' => '1.1',
			'timeout'     => $timeout,
			'headers'     => $headers,
			'method'      => $method,
		);

		if ( is_array( $body ) ) {
			$request_args = array_merge( $request_args, array( 'body' => wp_json_encode( $body ) ) );
		}

		return $request_args;
	}

	private function do_refund( $order, $transaction_id, $refund_amount, $is_partial_refund = false ) {

		$order_id          = $order->get_id();
		$std_refund_amount = Currency::get_standardized( $refund_amount );

		$url  = Url::request_url( Constants::REQUEST_TYPE_REFUND, array( 'transaction_id' => $transaction_id ) );
		$body = array(
			'refundAmount' => $std_refund_amount,
		);

		$request_args = $this->build_execute_request_args( $url, $body );
		LinePay::log( sprintf( '[refund][order_id:%s] request_args:%s', $order_id, wc_print_r( Signature::redact_request_args( $request_args ), true ) ) );

		try {
			$resp = $this->execute( $url, $request_args );

			if ( '0000' !== $resp->returnCode ) {
				return new WP_Error( 'error', sprintf( 'Execute LINE Pay Refund API failed. Return code: %s. Return Message: %s', $resp->returnCode, $resp->returnMessage ) );
			}
		} catch ( Exception $e ) {
			LinePay::log( sprintf( '[refund][order_id:%s] refund error:%s', $order_id, $e->getMessage() ) );
			return new WP_Error( 'error', $e->getMessage() );
		}

		if ( '0000' !== $resp->returnCode ) {
			$msg = sprintf(
				/* translators: 1: refund transaction id, 2: returnCode, 3: returnMessage */
				__( 'Refund via LINE Pay failed. Refund transaction id: %1$s, returnCode: %2$s, returnMessage: %3$s', 'moksa-for-woocommerce' ),
				isset( $resp->info->refundTransactionId ) ? $resp->info->refundTransactionId : 'n/a',
				$resp->returnCode,
				$resp->returnMessage
			);
			$order->add_order_note( $msg );
			return new WP_Error( 'moksafowo_linepay_refund_failed', $msg );
		}

		$refund_ids = $order->get_meta( \Moksafowo\Order\Meta\Keys::LINEPAY_REFUND_TRANSACTION_ID );
		// 舊資料可能是字串。
		if ( empty( $refund_ids ) ) {
			$refund_ids = array();
		} elseif ( ! is_array( $refund_ids ) ) {
			$refund_ids = array( (string) $refund_ids );
		}

		LinePay::log( sprintf( '[refund][order_id:%s] refund transaction ids:%s', $order_id, wc_print_r( $refund_ids, true ) ) );
		$refund_ids[] = $resp->info->refundTransactionId;
		$order->update_meta_data( \Moksafowo\Order\Meta\Keys::LINEPAY_REFUND_TRANSACTION_ID, $refund_ids );

		if ( ! $is_partial_refund ) {
			$order->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_REFUNDED );
		}

		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: %s: LINE Pay refund transaction id returned by API */
				__( 'LINE Pay refunded the payment (refund number %s)', 'moksa-for-woocommerce' ),
				$resp->info->refundTransactionId
			)
		);

		$this->check_payment_and_update_order_note( $order, 'Check payment status after refunded' );

		return true;
	}

	private function execute( $url, $request_args = null, $timeout = 20 ) {

		$response = wp_remote_request( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( 'Execute remote request error:' . $response->get_error_message() ) );
		}

		$http_status   = (int) $response['response']['code'];
		$response_body = Signature::json_custom_decode( wp_remote_retrieve_body( $response ) );
		$return_code   = $response_body->returnCode;

		// confirm 回應帶 regKey，不寫進 log。
		$logged = is_object( $response_body ) ? json_decode( (string) wp_json_encode( $response_body ) ) : $response_body;
		if ( is_object( $logged ) && isset( $logged->info ) && is_object( $logged->info ) && isset( $logged->info->regKey ) ) {
			$logged->info->regKey = '[REDACTED]';
		}
		LinePay::log( '[execute] http response code: ' . $http_status . ', response body: ' . wc_print_r( $logged, true ) );

		if ( 200 !== $http_status ) {
			// 網址裡的 regKey 先遮掉（錯誤訊息會進備註）。
			$safe_url = (string) preg_replace( '#/preapprovedPay/[^/]+/#', '/preapprovedPay/***/', (string) $url );
			throw new Exception( esc_html( sprintf( 'Execute API http response not success. http response code: %1$s. url: %2$s', $http_status, $safe_url ) ) );
		}

		return $response_body;
	}

	private function get_product_info( $order ) {
		$packages = array();
		$items    = $order->get_items();

		if ( count( $items ) > 0 ) {

			$products = array();

			$first_item = $items[ array_key_first( $items ) ];
			$wc_product = wc_get_product( $first_item->get_product_id() );

			$order_name = $wc_product->get_name();

			if ( count( $items ) > 1 ) {
				$order_name = apply_filters(
					'moksafowo_linepay_checkout_product_name',
					sprintf(
						/* translators:  %1$s is product name, %2$s is the order item count */
						__( '%1$s and total %2$s products', 'moksa-for-woocommerce' ),
						$order_name,
						$order->get_item_count()
					)
				);
			}

			$product = array(
				'id'       => $first_item->get_product_id(),
				'name'     => sanitize_text_field( $order_name ),
				'quantity' => 1,
				'price'    => Currency::get_standardized( $order->get_total() ),
			);

			$thumbnail_image_urls = wp_get_attachment_image_src( get_post_thumbnail_id( $first_item->get_product_id() ) );

			if ( isset( $thumbnail_image_urls[0] ) ) {
				$product['imageUrl'] = apply_filters( 'moksafowo_linepay_checkout_product_image', $thumbnail_image_urls[0] );
			}

			array_push( $products, $product );

			array_push(
				$packages,
				array(
					'id'       => 'WC-ITEMS||' . $order->get_id(),
					'name'     => sanitize_text_field( 'WC_ITEMS' ),
					'amount'   => Currency::get_standardized( $order->get_total() ),
					'products' => $products,
				)
			);
		}

		return $packages;
	}

	private function check_payment_and_update_order_note( $order, $context ): void {
		if ( LinePay::detail_note_enabled() || apply_filters( 'moksafowo_linepay_enable_detail_note', false ) ) {
			$check_status = $this->check( $order );
			$check_code   = $check_status->returnCode;
			$check_msg    = $check_status->returnMessage;
			$check_info   = sprintf( '[check][order_id:%s] %s, return code:%s, return message:%s', $order->get_id(), $context, $check_code, $check_msg );
			LinePay::log( $check_info );
			$steps = [
				'Check payment status after requested' => __( 'After the payment request', 'moksa-for-woocommerce' ),
				'Check payment status before confirm'  => __( 'Before confirming the payment', 'moksa-for-woocommerce' ),
				'Check payment status when confirmed'  => __( 'After confirming the payment', 'moksa-for-woocommerce' ),
				'Check payment status after refunded'  => __( 'After the refund', 'moksa-for-woocommerce' ),
			];
			$order->add_order_note(
				\Moksafowo\Order\Note::build(
					/* translators: %s: LINE Pay message */
					sprintf( __( 'LINE Pay payment status: %s', 'moksa-for-woocommerce' ), (string) $check_msg ),
					[
						__( 'Status code', 'moksa-for-woocommerce' ) => $check_code,
						__( 'Checked', 'moksa-for-woocommerce' )     => $steps[ $context ] ?? $context,
					]
				)
			);
		}
	}

	public function get_return_url( \WC_Order $order ): string {
		$gateway = wc_get_payment_gateway_by_order( $order );
		if ( $gateway instanceof \WC_Payment_Gateway ) {
			return $gateway->get_return_url( $order );
		}
		return $order->get_checkout_order_received_url();
	}

	public static function callback_token( $order_id, $request_type ) {
		return Signature::callback_token( $order_id, (string) $request_type );
	}
}
