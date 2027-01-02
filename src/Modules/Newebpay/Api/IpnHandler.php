<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Api;

use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	/** 回 false 或 WP_Error 就不處理這則通知；其他值（含 null）都算接受。 */
	public const ACCEPT_FILTER = 'moksafowo_newebpay_accept_notification';

	public static function merchant_matches( array $result, string $configured ): bool {
		$sent = strtoupper( trim( (string) ( $result['MerchantID'] ?? '' ) ) );
		if ( '' === $sent ) {
			return true;
		}
		$configured = strtoupper( trim( $configured ) );
		return '' !== $configured && hash_equals( $configured, $sent );
	}

	public static function paid_order_action( bool $paid, string $status, string $pay_time, string $stored_trade, string $trade_no, bool $amount_matches, string $recorded_pay_time = '', bool $on_hold = false ): string {
		if ( ! $paid ) {
			$recorded = 'SUCCESS' === $status && '' !== $pay_time && $pay_time === $recorded_pay_time
				&& '' !== $trade_no && $trade_no === $stored_trade;
			if ( $recorded ) {
				return 'recorded';
			}
			// 已取號等繳費的單，別筆交易失敗不影響這筆。
			if ( $on_hold && 'SUCCESS' !== $status && '' !== $stored_trade && $trade_no !== $stored_trade ) {
				return 'stale_failure';
			}
			return 'process';
		}
		if ( 'SUCCESS' !== $status ) {
			return 'not_success';
		}
		$other_trade = '' !== $stored_trade && '' !== $trade_no && $stored_trade !== $trade_no;
		if ( '' !== $pay_time && $other_trade ) {
			return 'duplicate';
		}
		if ( '' === $pay_time || $other_trade ) {
			return 'ignore';
		}
		if ( ! $amount_matches ) {
			return 'amount_mismatch';
		}
		return 'process';
	}

	/**
	 * 店家手動改成已付款，但訂單上那筆只取過號或沒付成：之後收到的另一筆不是重複付款。
	 * 超商取貨付款取貨時還會收錢、定期定額沒有付款時間，都不算；看不出來的當成付過。
	 */
	private static function is_unpaid_number( \WC_Order $order ): bool {
		$number = (string) $order->get_transaction_id();
		return ! Helper::is_sandbox() && $order->is_paid() && '' !== $number && $number === (string) $order->get_meta( Keys::NEWEBPAY_TRADE_NO )
			&& '' === (string) $order->get_meta( Keys::NEWEBPAY_PAY_TIME )
			&& 'CVSCOM' !== (string) $order->get_meta( Keys::NEWEBPAY_PAYMENT_TYPE )
			&& '' === (string) $order->get_meta( Keys::NEWEBPAY_PERIOD_NO )
			&& ! isset( \Moksafowo\Modules\Shared\Gateways\TradeLog::all( $order )[ $number ] );
	}

	private static function first_time_noted( \WC_Order $order, string $notice ): bool {
		$key  = substr( md5( $notice ), 0, 12 );
		$seen = array_filter( explode( ',', (string) $order->get_meta( Keys::NEWEBPAY_NOTICE_NOTED ) ) );
		if ( in_array( $key, $seen, true ) ) {
			return false;
		}
		if ( count( $seen ) >= 20 ) {
			Helper::warn( 'too many unchanged-order notices for one order — not noted', [ 'order_id' => $order->get_id() ] );
			return false;
		}
		$seen[] = $key;
		$order->update_meta_data( Keys::NEWEBPAY_NOTICE_NOTED, implode( ',', $seen ) );
		return true;
	}

	private static function rejected_by_filter( array $decoded, \WC_Order $order, string $source ): bool {
		$accept = apply_filters( 'moksafowo_newebpay_accept_notification', true, $decoded, $order, $source );
		if ( false !== $accept && ! is_wp_error( $accept ) ) {
			return false;
		}
		Helper::warn(
			'notification declined by filter',
			[
				'order_id' => $order->get_id(),
				'source'   => $source,
				'reason'   => is_wp_error( $accept ) ? $accept->get_error_code() : '',
			]
		);
		return true;
	}

	public static function handle(): void {
		// Gateway callback, no nonce possible: TradeSha is verified before decryption or any state change.
		$trade_info = sanitize_text_field( Input::post( 'TradeInfo' ) );
		$trade_sha  = sanitize_text_field( Input::post( 'TradeSha' ) );

		if ( '' === $trade_info || '' === $trade_sha ) {
			Helper::warn( 'IPN missing TradeInfo / TradeSha — rejected' );
			status_header( 400 );
			echo 'Missing';
			exit;
		}

		if ( ! Helper::verify_trade_sha( $trade_info, $trade_sha ) ) {
			Helper::warn( 'IPN TradeSha mismatch — rejected' );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'NewebPay' );
			status_header( 400 );
			echo 'Sha mismatch';
			exit;
		}

		$decoded = Helper::decrypt_trade_info( $trade_info );
		if ( null === $decoded ) {
			Helper::log( 'IPN decrypt failed' );
			status_header( 400 );
			echo 'Decrypt fail';
			exit;
		}

		$decoded = map_deep( $decoded, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );

		Helper::log( 'IPN decoded', [ 'data' => $decoded ] );

		$status  = (string) ( $decoded['Status'] ?? '' );
		$message = (string) ( $decoded['Message'] ?? '' );
		$result  = isset( $decoded['Result'] ) ? (array) $decoded['Result'] : [];
		$mtn     = (string) ( $result['MerchantOrderNo'] ?? '' );

		if ( ! self::merchant_matches( $result, Helper::merchant_id() ) ) {
			Helper::warn( 'IPN MerchantID does not match this store — rejected', [ 'mtn' => $mtn ] );
			status_header( 400 );
			echo 'Merchant mismatch';
			exit;
		}

		$order_id = Helper::resolve_order_id( $mtn );
		if ( ! $order_id ) {
			Helper::log( 'IPN order not found', [ 'mtn' => $mtn ] );
			status_header( 404 );
			echo 'Order not found';
			exit;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			status_header( 404 );
			echo 'Order not loadable';
			exit;
		}
		$trade_no     = (string) ( $result['TradeNo'] ?? '' );
		$payment_type = (string) ( $result['PaymentType'] ?? '' );
		$pay_time     = (string) ( $result['PayTime'] ?? '' );
		$card4no      = (string) ( $result['Card4No'] ?? '' );
		$amt          = (int) ( $result['Amt'] ?? 0 );
		$check_code   = (string) ( $result['CheckCode'] ?? '' );

		if ( 'SUCCESS' === $status && '' !== $check_code && '' !== $trade_no ) {
			$expected_cc = Helper::generate_notify_check_code(
				[
					'Amt'             => $amt,
					'MerchantID'      => Helper::merchant_id(),
					'MerchantOrderNo' => $mtn,
					'TradeNo'         => $trade_no,
				]
			);
			if ( ! hash_equals( $expected_cc, strtoupper( $check_code ) ) ) {
				Helper::log(
					'IPN CheckCode mismatch — possible forgery',
					[
						'mtn'      => $mtn,
						'trade_no' => $trade_no,
					]
				);
				status_header( 400 );
				echo 'CheckCode mismatch';
				exit;
			}
		}

		$is_newebpay = str_starts_with( (string) $order->get_payment_method(), 'moksafowo_newebpay' );
		$is_received = 'SUCCESS' === $status && '' !== $pay_time && in_array( (string) ( $result['TradeStatus'] ?? '1' ), [ '', '1' ], true );
		if ( ! $is_newebpay && ( ! $is_received || ! Helper::order_sent_mtn( $order, $mtn ) ) ) {
			Helper::warn( 'IPN rejected — order not paid via NewebPay', [ 'order_id' => $order_id ] );
			status_header( 400 );
			echo 'Payment method mismatch';
			exit;
		}

		if ( self::rejected_by_filter( $decoded, $order, 'notify' ) ) {
			status_header( 400 );
			echo 'Declined';
			exit;
		}

		// 顧客換了付款方式，又用先前的藍新頁面或繳費代碼付款：錢已經收到，通知店家核對。
		if ( ! $is_newebpay ) {
			$recorded = $pay_time === (string) $order->get_meta( Keys::NEWEBPAY_PAY_TIME ) && $trade_no === (string) $order->get_meta( Keys::NEWEBPAY_TRADE_NO );
			PaidOrder::other_method_payment( $order, 'NewebPay', $trade_no, Helper::is_sandbox(), $recorded );
			echo '1|OK';
			exit;
		}

		// 同一張單的通知可能同時到，排隊並重讀訂單。
		$order = PaidOrder::take_turn( $order );

		// 收過錢、多半已退款的那筆，通知再來不改訂單。
		if ( PaidOrder::is_closed( $order, $trade_no ) ) {
			Helper::log( 'IPN for a trade this order received earlier — order not changed', [ 'order_id' => $order->get_id() ] );
			echo '1|OK';
			exit;
		}

		// 取消後已收到一筆錢、等店家核對的單：別筆付款成功要通知店家，沒付成的不影響它。
		if ( PaidOrder::holds_other_payment( $order, $trade_no ) ) {
			if ( ! $is_received || ! PaidOrder::second_payment( $order, 'NewebPay', $trade_no, Helper::is_sandbox() ) ) {
				Helper::log( 'IPN for another unpaid trade on an order held for review — order not changed', [ 'order_id' => $order->get_id() ] );
			}
			echo '1|OK';
			exit;
		}

		$unpaid = $is_received && self::is_unpaid_number( $order );
		// 只有 process 會改訂單，其餘只留備註或 log。
		$action = self::paid_order_action(
			$order->is_paid(),
			$status,
			$pay_time,
			$unpaid ? '' : (string) $order->get_transaction_id(),
			$trade_no,
			self::amount_matches( $order, $amt ),
			(string) $order->get_meta( Keys::NEWEBPAY_PAY_TIME ),
			$order->has_status( 'on-hold' )
		);
		if ( 'recorded' === $action ) {
			Helper::log(
				'IPN payment already recorded on this order — not processed again',
				[
					'order_id' => $order->get_id(),
					'status'   => $order->get_status(),
				]
			);
			echo '1|OK';
			exit;
		}
		if ( 'duplicate' === $action ) {
			PaidOrder::duplicate_payment( $order, 'NewebPay', $trade_no, Helper::is_sandbox() );
			echo '1|OK';
			exit;
		}
		if ( 'amount_mismatch' === $action ) {
			if ( $unpaid ) {
				// 換成真的收到錢的這筆，退款才找得到。
				$order->set_transaction_id( $trade_no );
				$order->update_meta_data( Keys::NEWEBPAY_TRADE_NO, $trade_no );
				$order->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, $payment_type );
				$order->update_meta_data( Keys::NEWEBPAY_PAY_TIME, $pay_time );
				$order->update_meta_data( Keys::NEWEBPAY_PAID_AMT, $amt );
				$order->update_meta_data( Keys::NEWEBPAY_PAID_MTN, $mtn );
				$order->save();
			}
			if ( $is_received ) {
				PaidOrder::received_after_paid( $order, $trade_no, (float) $amt );
			}
			PaidOrder::amount_mismatch( $order, 'NewebPay', $trade_no, $amt, Helper::is_sandbox() );
			echo '1|OK';
			exit;
		}
		if ( 'not_success' === $action || 'ignore' === $action || 'stale_failure' === $action ) {
			if ( self::first_time_noted( $order, implode( '|', [ $status, $trade_no, $pay_time, $message ] ) ) ) {
				$note = 'stale_failure' === $action
					? sprintf(
						/* translators: 1: status, 2: transaction ID or message */
						__( 'NewebPay sent a %1$s notice (%2$s) for another transaction. The payment details already issued for this order are still valid, so the order was not changed.', 'moksa-for-woocommerce' ),
						$status,
						'' !== $trade_no ? $trade_no : $message
					)
					: sprintf(
						/* translators: 1: status, 2: message */
						__( 'NewebPay sent a %1$s notice (%2$s) for this already paid order. The order was not changed.', 'moksa-for-woocommerce' ),
						$status,
						( 'ignore' === $action && '' !== $trade_no ) ? $trade_no : $message
					);
				$order->add_order_note( $note );
				$order->save();
				if ( 'not_success' === $action ) {
					\Moksafowo\Modules\Shared\Gateways\NoticeDigest::late_failure( $order, 'NewebPay', Helper::is_sandbox() );
				}
			}
			echo '1|OK';
			exit;
		}

		// 超商取貨付款確認後不會有付款時間，另外處理。
		if ( ! $is_received && ! $order->is_paid() && ! ( 'SUCCESS' === $status && 'CVSCOM' === $payment_type )
			&& ! \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::applies( $order, 'NewebPay', (string) $order->get_meta( Keys::NEWEBPAY_MERCHANT_ORDER_NO ), $mtn, $status ) ) {
			echo '1|OK';
			exit;
		}

		if ( '' !== $trade_no ) {
			$order->update_meta_data( Keys::NEWEBPAY_TRADE_NO, $trade_no );
			$order->set_transaction_id( $trade_no );
		}
		if ( '' !== $payment_type ) {
			$order->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, $payment_type );
		}
		if ( '' !== $pay_time ) {
			$order->update_meta_data( Keys::NEWEBPAY_PAY_TIME, $pay_time );
		}
		if ( '' !== $card4no ) {
			$order->update_meta_data( Keys::NEWEBPAY_CARD_LAST4, $card4no );
		}
		if ( 'SUCCESS' === $status && '' !== $pay_time && $amt > 0 ) {
			$order->update_meta_data( Keys::NEWEBPAY_PAID_AMT, $amt );
			$order->update_meta_data( Keys::NEWEBPAY_PAID_MTN, $mtn );
		}

		self::write_extra_meta( $order, $payment_type, $result );
		self::maybe_write_shipping_store_meta( $order, $result );

		if ( 'SUCCESS' === $status && ! self::amount_matches( $order, $amt ) ) {
			// 待付款訂單被重新結帳改了金額，顧客卻在舊分頁用舊金額付款。
			$note = sprintf(
				/* translators: 1: paid amount, 2: order total */
				__( 'NewebPay reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
				$amt,
				$order->get_total()
			);
			// 沒有付款時間的是取號，還沒收到錢。
			PaidOrder::hold_mismatch( $order, '' !== $pay_time ? $trade_no : '', $note, Helper::is_sandbox(), (float) $amt );
		} elseif ( 'SUCCESS' === $status && '' === $pay_time && 'CVSCOM' === $payment_type ) {
			// 超商取貨付款：顧客取貨時才付款。
			if ( $order->has_status( 'pending' ) ) {
				$order->update_status( 'processing', __( 'NewebPay store pickup order confirmed. The customer pays when collecting the parcel.', 'moksa-for-woocommerce' ) );
			}
		} elseif ( 'SUCCESS' === $status && '' === $pay_time ) {
			// 取號完成也是 SUCCESS，沒有 PayTime 就不算已付款。
			if ( 'on-hold' !== $order->get_status() ) {
				$order->update_status( 'on-hold', self::issued_note( $order, $payment_type ) );
			}
		} elseif ( 'SUCCESS' === $status && isset( $result['TradeStatus'] ) && '1' !== (string) $result['TradeStatus'] && ! $order->is_paid() ) {
			// 先買後付以 TradeStatus 為準：0 未付款、1 成功、2 失敗。
			if ( '2' === (string) $result['TradeStatus'] ) {
				$order->update_status(
					'failed',
					/* translators: %s: payment type */
					sprintf( __( 'NewebPay reported that the %s payment failed.', 'moksa-for-woocommerce' ), self::payment_type_label( $payment_type ) )
				);
			} elseif ( 'on-hold' !== $order->get_status() ) {
				$order->update_status(
					'on-hold',
					/* translators: %s: payment type */
					sprintf( __( 'NewebPay has not confirmed the %s payment yet. Do not ship until it is paid.', 'moksa-for-woocommerce' ), self::payment_type_label( $payment_type ) )
				);
			}
		} elseif ( 'SUCCESS' === $status ) {
			if ( $order->is_paid() ) {
				if ( $is_received ) {
					PaidOrder::received_after_paid( $order, $trade_no, (float) $amt );
				}
			} elseif ( PaidOrder::complete( $order, (string) $trade_no ) ) {
				$order->add_order_note(
					sprintf(
					/* translators: 1: payment type, 2: trade no */
						__( 'NewebPay payment completed — %1$s (transaction ID %2$s)', 'moksa-for-woocommerce' ),
						self::payment_type_label( $payment_type ),
						$trade_no
					)
				);
			}
		} elseif ( in_array( $status, [ 'CUSTOM', 'GETTING' ], true ) ) {
			$order->update_status( 'on-hold', self::issued_note( $order, $payment_type ) );
		} else {
			$order->add_order_note(
				sprintf(
				/* translators: 1: status, 2: message */
					__( 'The NewebPay payment failed: %1$s (%2$s)', 'moksa-for-woocommerce' ),
					$status,
					$message
				)
			);
			$order->update_status( 'failed' );
		}

		$order->save();

		\Moksafowo\Modules\Shared\Email\PaymentInfoEmailDispatcher::maybe_dispatch( $order );

		echo '1|OK';
		exit;
	}

	/** 取號結果（顧客瀏覽器送回）：只存繳費資訊並轉保留，不標記已付款。 */
	public static function handle_customer(): void {
		// Browser form post from NewebPay, no nonce possible: TradeSha is verified before decryption.
		$trade_info = sanitize_text_field( Input::post( 'TradeInfo' ) );
		$trade_sha  = sanitize_text_field( Input::post( 'TradeSha' ) );

		$decoded = ( '' !== $trade_info && Helper::verify_trade_sha( $trade_info, $trade_sha ) ) ? Helper::decrypt_trade_info( $trade_info ) : null;
		if ( null === $decoded ) {
			Helper::warn( 'CustomerURL post missing or not verified' );
			wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
		$decoded = map_deep( $decoded, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		Helper::log( 'CustomerURL decoded', [ 'data' => $decoded ] );

		$status = (string) ( $decoded['Status'] ?? '' );
		$result = isset( $decoded['Result'] ) ? (array) $decoded['Result'] : [];
		$mtn    = (string) ( $result['MerchantOrderNo'] ?? '' );

		if ( ! self::merchant_matches( $result, Helper::merchant_id() ) ) {
			Helper::warn( 'CustomerURL MerchantID does not match this store — rejected', [ 'mtn' => $mtn ] );
			wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
			exit;
		}

		$order_id = Helper::resolve_order_id( $mtn );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || ! str_starts_with( (string) $order->get_payment_method(), 'moksafowo_newebpay' ) ) {
			Helper::log( 'CustomerURL order not found', [ 'mtn' => $mtn ] );
			wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
		if ( self::rejected_by_filter( $decoded, $order, 'customer' ) ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		if ( 'SUCCESS' !== $status ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: status, 2: message */
					__( 'NewebPay could not issue the payment details: %1$s (%2$s)', 'moksa-for-woocommerce' ),
					$status,
					(string) ( $decoded['Message'] ?? '' )
				)
			);
			$order->save();
			wp_safe_redirect( $order->get_checkout_payment_url() );
			exit;
		}

		$order = PaidOrder::take_turn( $order );
		if ( ! $order->is_paid() && ! PaidOrder::holds_other_payment( $order, (string) ( $result['TradeNo'] ?? '' ) ) && ! PaidOrder::is_closed( $order, (string) ( $result['TradeNo'] ?? '' ) )
			&& \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::applies( $order, 'NewebPay', (string) $order->get_meta( Keys::NEWEBPAY_MERCHANT_ORDER_NO ), $mtn, $status ) ) {
			$payment_type = (string) ( $result['PaymentType'] ?? '' );
			$trade_no     = (string) ( $result['TradeNo'] ?? '' );
			if ( '' !== $trade_no ) {
				$order->update_meta_data( Keys::NEWEBPAY_TRADE_NO, $trade_no );
				$order->set_transaction_id( $trade_no );
			}
			if ( '' !== $payment_type ) {
				$order->update_meta_data( Keys::NEWEBPAY_PAYMENT_TYPE, $payment_type );
			}
			self::write_extra_meta( $order, $payment_type, $result );
			self::maybe_write_shipping_store_meta( $order, $result );

			// 留在待付款會被庫存逾時自動取消。
			if ( 'on-hold' !== $order->get_status() ) {
				$order->update_status( 'on-hold', self::issued_note( $order, $payment_type ) );
			}
			$order->save();
			\Moksafowo\Modules\Shared\Email\PaymentInfoEmailDispatcher::maybe_dispatch( $order );
		}

		wp_safe_redirect( $order->get_checkout_order_received_url() );
		exit;
	}

	private static function amount_matches( \WC_Order $order, int $amt ): bool {
		$total = (float) $order->get_total();
		return $amt === (int) ceil( $total ) || $amt === (int) floor( $total );
	}

	/** 取號備註：跟顧客看到的繳費資訊相同。 */
	private static function issued_note( \WC_Order $order, string $payment_type ): string {
		$details = [];
		foreach ( \Moksafowo\Modules\Shared\Frontend\PaymentInfoBox::rows( $order ) as $row ) {
			$details[ (string) ( $row['label'] ?? '' ) ] = (string) ( $row['value'] ?? '' );
		}
		return \Moksafowo\Order\Note::build(
			sprintf(
				/* translators: %s: payment type */
				__( 'NewebPay issued the %s payment details and is waiting for the customer to pay.', 'moksa-for-woocommerce' ),
				self::payment_type_label( $payment_type )
			),
			$details
		);
	}

	/** ExpireDate 加上 ExpireTime。 */
	private static function expire_value( array $result ): string {
		$date = (string) ( $result['ExpireDate'] ?? '' );
		$time = (string) ( $result['ExpireTime'] ?? '' );
		if ( 1 === preg_match( '/^(\d{2}):?(\d{2}):?(\d{2})$/', $time, $m ) ) {
			return $date . ' ' . $m[1] . ':' . $m[2] . ':' . $m[3];
		}
		return $date;
	}

	private static function write_extra_meta( \WC_Order $order, string $payment_type, array $result ): void {
		if ( 'VACC' === $payment_type ) {
			if ( isset( $result['BankCode'] ) ) {
				$order->update_meta_data( Keys::NEWEBPAY_ATM_BANK_CODE, (string) $result['BankCode'] );
			}
			if ( isset( $result['CodeNo'] ) ) {
				$order->update_meta_data( Keys::NEWEBPAY_ATM_CODE_NO, (string) $result['CodeNo'] );
			}
			if ( isset( $result['ExpireDate'] ) ) {
				$order->update_meta_data( Keys::NEWEBPAY_ATM_EXPIRE_DATE, self::expire_value( $result ) );
			}
		} elseif ( 'CVS' === $payment_type ) {
			if ( isset( $result['CodeNo'] ) ) {
				$order->update_meta_data( Keys::NEWEBPAY_CVS_CODE_NO, (string) $result['CodeNo'] );
			}
			if ( isset( $result['ExpireDate'] ) ) {
				$order->update_meta_data( Keys::NEWEBPAY_CVS_EXPIRE_DATE, self::expire_value( $result ) );
			}
		} elseif ( 'BARCODE' === $payment_type ) {
			$barcode_keys = [ Keys::NEWEBPAY_BARCODE_1, Keys::NEWEBPAY_BARCODE_2, Keys::NEWEBPAY_BARCODE_3 ];
			foreach ( [ 'Barcode_1', 'Barcode_2', 'Barcode_3' ] as $i => $key ) {
				if ( isset( $result[ $key ] ) ) {
					$order->update_meta_data( $barcode_keys[ $i ], (string) $result[ $key ] );
				}
			}
			if ( isset( $result['ExpireDate'] ) ) {
				$order->update_meta_data( Keys::NEWEBPAY_BARCODE_EXPIRE_DATE, self::expire_value( $result ) );
			}
		}
	}

	private static function maybe_write_shipping_store_meta( \WC_Order $order, array $result ): void {
		$has_newebpay_shipping = false;
		foreach ( $order->get_shipping_methods() as $m ) {
			if ( str_starts_with( (string) $m->get_method_id(), 'moksafowo_newebpay_shipping_' ) ) {
				$has_newebpay_shipping = true;
				break;
			}
		}
		if ( ! $has_newebpay_shipping ) {
			return;
		}

		$store_id   = (string) ( $result['StoreCode'] ?? $result['StoreID'] ?? '' );
		$store_name = (string) ( $result['StoreName'] ?? '' );
		$store_addr = (string) ( $result['StoreAddr'] ?? $result['StoreAddress'] ?? '' );
		$lgs_no     = (string) ( $result['LgsNo'] ?? '' );
		$lgs_type   = (string) ( $result['LgsType'] ?? '' );

		if ( '' !== $store_id ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_ID, $store_id );
		}
		if ( '' !== $store_name ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_NAME, $store_name );
		}
		if ( '' !== $store_addr ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_ADDR, $store_addr );
		}
		if ( '' !== $lgs_no ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_NO, $lgs_no );
		}
		if ( '' !== $lgs_type ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_TYPE, $lgs_type );
		}
	}

	public static function payment_type_label( string $type ): string {
		return \Moksafowo\Modules\Newebpay\PaymentTypeCatalog::label( $type, $type );
	}
}
