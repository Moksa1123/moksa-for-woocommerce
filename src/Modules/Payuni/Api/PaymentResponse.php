<?php

namespace Moksafowo\Modules\Payuni\Api;

use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\Credentials;
use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;
use Moksafowo\Modules\Payuni\Utils\PayType;
use Moksafowo\Modules\Payuni\Utils\SingletonTrait;
use Moksafowo\Modules\Payuni\Utils\TradeStatus;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

class PaymentResponse {

	use SingletonTrait;

	public static function init() {
		self::get_instance();
		add_action( 'woocommerce_api_moksafowo_payuni_payment', array( self::get_instance(), 'moksafowo_payuni_receive_notify' ), 10 );
		add_action( 'woocommerce_api_moksafowo_payuni_return', array( self::get_instance(), 'moksafowo_payuni_receive_response_frontend' ), 20 );
	}

	public static function moksafowo_payuni_receive_notify() {
		// 外部伺服器送不了 nonce，改以 HashInfo 驗來源。
		if ( [] === Input::all_post() ) {
			return;
		}

		$mer_id        = Credentials::merchant_id();
		$posted_mer_id = sanitize_text_field( Input::post( 'MerID' ) );

		if ( $mer_id !== $posted_mer_id ) {
			PayuniPayment::warn( 'PAYUNi received response MerID not found or not match. ' );
			return;
		}

		$encrypt_info = sanitize_text_field( Input::post( 'EncryptInfo' ) );
		$posted_hash  = sanitize_text_field( Input::post( 'HashInfo' ) );

		if ( '' === $posted_hash || ! hash_equals( PayuniPayment::hash_info( $encrypt_info ), strtoupper( $posted_hash ) ) ) {
			PayuniPayment::warn( 'PAYUNi notify HashInfo mismatch — request rejected.' );
			status_header( 403 );
			return;
		}

		$decrypted_info = PayuniPayment::decrypt( $encrypt_info );
		$decrypted_info = map_deep( $decrypted_info, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		PayuniPayment::log( 'PAYUNi NotifyURL response decrypted:' . wc_print_r( PaymentRequest::redact_for_log( $decrypted_info ), true ) );

		$decrypted_info = is_array( $decrypted_info ) ? $decrypted_info : array();

		// 帶 ApiType 的是物流通知，可能沒有商店訂單編號，所以在找訂單前轉交。
		if ( '' !== (string) ( $decrypted_info['ApiType'] ?? '' ) ) {
			/** 付款通知網址收到的物流通知（已驗章、已解密）。 */
			do_action( 'moksafowo_payuni_payment_logistics_notify', $decrypted_info );
			status_header( 200 );
			echo 'OK';
			exit;
		}

		$payuni_order_no = (string) ( $decrypted_info['MerTradeNo'] ?? '' );

		$woo_order_id = PayuniPayment::parse_payuni_order_no_to_woo_order_id( $payuni_order_no );
		$order        = PayuniPayment::order_for_trade_no( (string) $payuni_order_no );
		if ( ! $order ) {
			PayuniPayment::log( 'Cant find order by id:' . $woo_order_id );
			return;
		}

		if ( array_key_exists( 'InvoiceNo', $decrypted_info ) ) {
			self::save_einvoice_data( $order, $decrypted_info );
			$order->add_order_note(
				\Moksafowo\Order\Note::build(
					__( 'PAYUNi sent an e-invoice notice.', 'moksa-for-woocommerce' ),
					[
						__( 'Invoice number', 'moksa-for-woocommerce' ) => $decrypted_info['InvoiceNo'] ?? '',
						__( 'Status code', 'moksa-for-woocommerce' )    => $decrypted_info['InvoiceStatus'] ?? '',
					]
				)
			);
			return;
		}

		if ( $order->is_paid() || $order->get_meta( OrderMeta::TRADE_STATUS ) === TradeStatus::PAID ) {
			PayuniPayment::log( sprintf( 'PAYUNi Notify: Order %s already paid or transaction status has already set as success. Skip duplicate note.', $woo_order_id ) );
		} else {
			$order->add_order_note( self::payment_note( __( 'PAYUNi payment notice', 'moksa-for-woocommerce' ), $decrypted_info ) );
			self::update_order_meta_and_order_status( $order, $decrypted_info );
		}

		status_header( 200 );
		echo 'OK';
		exit;
	}

	public static function moksafowo_payuni_receive_response_frontend() {
		// 金流導回的請求沒有 nonce，改以 HashInfo 驗來源。
		if ( [] === Input::all_post() ) {
			return;
		}

		$mer_id        = Credentials::merchant_id();
		$posted_mer_id = sanitize_text_field( Input::post( 'MerID' ) );

		if ( $mer_id !== $posted_mer_id ) {
			PayuniPayment::warn( 'PAYUNi received response MerID not found or not match. ' );
			return;
		}

		$encrypt_info = sanitize_text_field( Input::post( 'EncryptInfo' ) );
		$posted_hash  = sanitize_text_field( Input::post( 'HashInfo' ) );

		if ( '' === $posted_hash || ! hash_equals( PayuniPayment::hash_info( $encrypt_info ), strtoupper( $posted_hash ) ) ) {
			PayuniPayment::warn( 'PAYUNi return HashInfo mismatch — request rejected.' );
			status_header( 403 );
			return;
		}

		$decrypted_info = PayuniPayment::decrypt( $encrypt_info );
		$decrypted_info = map_deep( $decrypted_info, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		PayuniPayment::log( 'PAYUNi ReturnURL response decrypted:' . wc_print_r( PaymentRequest::redact_for_log( $decrypted_info ), true ) );

		$status   = ( $decrypted_info['Status'] ?? '' );
		$order_id = ( $decrypted_info['MerTradeNo'] ?? '' );
		$message  = ( $decrypted_info['Message'] ?? '' );
		$pay_type = ( $decrypted_info['PaymentType'] ?? '' );
		$trade_no = ( $decrypted_info['TradeNo'] ?? '' );

		$woo_order_id = PayuniPayment::parse_payuni_order_no_to_woo_order_id( $order_id );
		$order        = PayuniPayment::order_for_trade_no( (string) $order_id );
		if ( ! $order ) {
			PayuniPayment::log( 'Cant find order by id:' . $woo_order_id );
			return;
		}

		if ( $order->is_paid() || $order->get_meta( OrderMeta::TRADE_STATUS ) === TradeStatus::PAID ) {
			PayuniPayment::log( sprintf( 'PAYUNi Return: Order %s already paid or transaction status has already set as success. Skip duplicate note.', $woo_order_id ) );
		} else {
			$order->add_order_note( self::payment_note( __( 'PAYUNi payment return', 'moksa-for-woocommerce' ), $decrypted_info ) );
			self::update_order_meta_and_order_status( $order, $decrypted_info );
		}

		wp_safe_redirect( $order->get_checkout_order_received_url() );
		exit;
	}

	private static function payment_note( string $source, array $info ): string {
		return \Moksafowo\Order\Note::build(
			/* translators: 1: notice source, 2: PAYUNi message */
			sprintf( __( '%1$s: %2$s', 'moksa-for-woocommerce' ), $source, (string) ( $info['Message'] ?? '' ) ),
			[
				__( 'Payment type', 'moksa-for-woocommerce' )   => isset( $info['PaymentType'] ) ? PayType::get_name( $info['PaymentType'] ) : '',
				__( 'Status code', 'moksa-for-woocommerce' )    => $info['Status'] ?? '',
				__( 'PAYUNi transaction ID', 'moksa-for-woocommerce' ) => $info['TradeNo'] ?? '',
				__( 'Store order number', 'moksa-for-woocommerce' )    => $info['MerTradeNo'] ?? '',
			]
		);
	}

	private static function save_payuni_order_data( $order, $decrypted_info ) {

		$pay_type = ( $decrypted_info['PaymentType'] ?? '' );

		$order->update_meta_data( OrderMeta::STATUS, ( $decrypted_info['Status'] ?? '' ) );
		$order->update_meta_data( OrderMeta::MESSAGE, ( $decrypted_info['Message'] ?? '' ) );
		$order->update_meta_data( OrderMeta::PAYUNI_ORDER_NO, ( $decrypted_info['MerTradeNo'] ?? '' ) );
		$order->update_meta_data( OrderMeta::UNI_NO, ( $decrypted_info['TradeNo'] ?? '' ) );
		$order->update_meta_data( OrderMeta::TRADE_STATUS, ( $decrypted_info['TradeStatus'] ?? '' ) );
		$order->update_meta_data( OrderMeta::TRADE_AMOUNT, ( $decrypted_info['TradeAmt'] ?? '' ) );
		$order->update_meta_data( OrderMeta::PAY_TYPE, $pay_type );

		self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_REST_CODE, 'ResCode' );
		self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_REST_CODE_MSG, 'ResCodeMsg' );
		self::update_order_meta( $order, $decrypted_info, OrderMeta::PAID_AT, 'TradeFinishTime' );

		if ( '1' === $pay_type ) {
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_AUTH_TYPE, 'AuthType' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_CARD_4NO, 'Card4No' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_AUTH_DAY, 'AuthDay' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_AUTH_TIME, 'AuthTime' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_AUTH_CODE, 'AuthCode' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_BANK, 'CardBank' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_LOCATION, 'LocationCard' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_ECI, 'ECI' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_RED_AMT, 'RedAmt' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_RED_NO, 'RedNo' );
			// 帶 CreditToken 且授權成功才有。
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_TOKEN_ID, 'CreditHash' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_TOKEN_LIFE, 'CreditLife' );

			if ( '2' === ( $decrypted_info['AuthType'] ?? '' ) ) {
				self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_INSTALL, 'CardInst' );
				self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_FIRST_AMT, 'FirstAmt' );
				self::update_order_meta( $order, $decrypted_info, OrderMeta::CREDIT_EACH_AMT, 'EachAmt' );
			}
		} elseif ( '2' === $pay_type ) {
			self::update_order_meta( $order, $decrypted_info, OrderMeta::AMT_PAY_NO, 'PayNo' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::AMT_BANK_TYPE, 'BankType' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::AMT_PAY_TIME, 'PayTime' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::AMT_ACCOUNT_5NO, 'Account5No' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::AMT_PAY_SET, 'PaySet' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::AMT_EXPIRE_DATE, 'ExpireDate' );
		} elseif ( '3' === $pay_type ) {
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CVS_PAY_NO, 'PayNo' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CVS_STORE, 'Store' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::CVS_EXPIRE_DATE, 'ExpireDate' );
		} elseif ( '7' === $pay_type ) {
			self::update_order_meta( $order, $decrypted_info, OrderMeta::AFTEE_PAY_NO, 'PayNo' );
			self::update_order_meta( $order, $decrypted_info, OrderMeta::AFTEE_PAY_TIME, 'PayTime' );
		} elseif ( '9' === $pay_type ) {
			self::update_order_meta( $order, $decrypted_info, OrderMeta::LINE_PAY_NO, 'PayNo' );
		}

		self::update_order_meta( $order, $decrypted_info, OrderMeta::CLOSE_STATUS, 'CloseStatus' );
		self::update_order_meta( $order, $decrypted_info, OrderMeta::CLOSE_TIME, 'CloseTime' );
		self::update_order_meta( $order, $decrypted_info, OrderMeta::CLOSE_AUTH, 'BankSettleAuth' );

		self::update_order_meta( $order, $decrypted_info, OrderMeta::REFUND_NO, 'RefundNo' );
		self::update_order_meta( $order, $decrypted_info, OrderMeta::REFUND_AMT, 'RefundAmt' );
		self::update_order_meta( $order, $decrypted_info, OrderMeta::REFUND_TIME, 'RefundTime' );

		$order->update_meta_data( OrderMeta::PLUGIN_VERSION, MOKSAFOWO_VERSION );

		$order->save();

		if ( ! empty( $decrypted_info['CreditHash'] ) ) {
			$card = [
				OrderMeta::CREDIT_TOKEN_ID   => (string) $decrypted_info['CreditHash'],
				OrderMeta::CREDIT_TOKEN_LIFE => (string) ( $decrypted_info['CreditLife'] ?? '' ),
				OrderMeta::CREDIT_CARD_4NO   => (string) ( $decrypted_info['Card4No'] ?? '' ),
			];
			if ( Subscriptions::order_has_subscription( $order ) ) {
				Subscriptions::store_payment_meta( $order, $card );
			}
			if ( Credit::wps_enabled() && WpSubscription::order_has_subscription( $order ) ) {
				WpSubscription::store_payment_meta( $order, Credit::GATEWAY_ID, $card );
			}
		}
	}

	/** 幕後 API 同步回來的結果（已驗章）；$source 空字串＝訂閱續扣。 */
	public static function apply_backend_result( $order, array $decrypted_info, string $source = '' ): void {
		$order->add_order_note( self::payment_note( '' !== $source ? $source : __( 'PAYUNi renewal charge', 'moksa-for-woocommerce' ), $decrypted_info ) );
		self::update_order_meta_and_order_status( $order, $decrypted_info );
	}

	private static function update_order_meta_and_order_status( $order, $decrypted_info ) {
		$trade_status = ( $decrypted_info['TradeStatus'] ?? '' );

		// 只有目前這次付款嘗試的結果能改訂單；舊編號的未付款結果只記備註。
		$current = (string) $order->get_meta( OrderMeta::PAYUNI_ORDER_NO );
		$sent_no = (string) ( $decrypted_info['MerTradeNo'] ?? '' );
		if ( TradeStatus::PAID !== $trade_status && '' !== $current && '' !== $sent_no && ! hash_equals( $current, $sent_no ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: store order number sent to PAYUNi */
					__( 'PAYUNi sent a result for an earlier payment attempt (%s). The order status was not changed.', 'moksa-for-woocommerce' ),
					$sent_no
				)
			);
			$order->save();
			return;
		}

		self::save_payuni_order_data( $order, $decrypted_info );

		/** 付款頁一起建的物流單號、門市在這則通知裡，統一物流從這裡存。 */
		do_action( 'moksafowo_payuni_payment_result', $order, $decrypted_info );
		if ( in_array( (int) ( $decrypted_info['PaymentType'] ?? 0 ), array( PayType::C2C, PayType::DELIVERY ), true )
			&& 'SUCCESS' === (string) ( $decrypted_info['Status'] ?? '' )
			&& TradeStatus::CREDIT_VALID_OR_GET_NUMBER_SUCCESS === (string) $trade_status ) {
			// 取貨付款：取貨時才收錢，由統一物流轉待出貨。
			return;
		}

		if ( TradeStatus::PAID === $trade_status ) {
			$paid_amt = (int) ( $decrypted_info['TradeAmt'] ?? 0 );
			$total    = (float) $order->get_total();
			if ( $paid_amt !== (int) round( $total ) && $paid_amt !== (int) ceil( $total ) ) {
				// 取號後商家可能改過金額；HashInfo 只證明來源。
				$order->update_status(
					'on-hold',
					sprintf(
						/* translators: 1: paid amount, 2: order total */
						__( 'PAYUNi reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
						$paid_amt,
						$order->get_total()
					)
				);
				return;
			}
			$trade_no = (string) ( $decrypted_info['TradeNo'] ?? '' );
			// 沒有 PAYUNi 交易序號的結果對不到任何一筆交易，不入帳。
			if ( '' === $trade_no ) {
				$order->update_status( 'on-hold', __( 'PAYUNi reported a payment without a transaction ID, so the order was not marked as paid. Please check the payment in the PAYUNi back office.', 'moksa-for-woocommerce' ) );
				return;
			}
			\Moksafowo\Modules\Shared\Gateways\PaidOrder::complete( $order, $trade_no );
		} elseif ( TradeStatus::CREDIT_VALID_OR_GET_NUMBER_SUCCESS === $trade_status && $order->has_status( 'pending' ) ) {
			// 停在等待付款會被 WC 依保留庫存時間取消，但繳費帳號還有效好幾天。
			$order->update_status( 'on-hold', __( 'PAYUNi issued the payment details and is waiting for the customer to pay.', 'moksa-for-woocommerce' ) );
			\Moksafowo\Modules\Shared\Email\PaymentInfoEmailDispatcher::maybe_dispatch( $order );
		} elseif (
			TradeStatus::EXPIRED === $trade_status
			|| TradeStatus::CANCEL === $trade_status
			|| TradeStatus::FAIL === $trade_status
		) {
			$order->update_status( 'failed' );
		}
	}

	private static function save_einvoice_data( $order, $decrypted_info ) {
		$order->update_meta_data( OrderMeta::EINVOICE_NO, ( $decrypted_info['InvoiceNo'] ?? '' ) );
		$order->update_meta_data( OrderMeta::EINVOICE_AMT, ( $decrypted_info['TradeAmt'] ?? '' ) );
		$order->update_meta_data( OrderMeta::EINVOICE_TIME, ( $decrypted_info['InvoiceTime'] ?? '' ) );
		$order->update_meta_data( OrderMeta::EINVOICE_TYPE, ( $decrypted_info['InvoiceNotifyType'] ?? '' ) );
		$order->update_meta_data( OrderMeta::EINVOICE_INFO, ( $decrypted_info['InvoiceInfo'] ?? '' ) );
		$order->update_meta_data( OrderMeta::EINVOICE_STATUS, ( $decrypted_info['InvoiceStatus'] ?? '' ) );
		$order->save();
	}

	private static function update_order_meta( $order, $data, $meta_key, $data_key ) {
		if ( ! empty( $data[ $data_key ] ) ) {
			$value = ( 'Store' === $data_key && 'SEVEN' === $data[ $data_key ] ) ? '7-11' : $data[ $data_key ];
			$order->update_meta_data( $meta_key, $value );
		}
	}
}
