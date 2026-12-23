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
use Moksafowo\Order\Meta\Keys;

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
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'PAYUNi' );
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
			if ( self::note_other_method( $payuni_order_no, $decrypted_info ) ) {
				status_header( 200 );
				echo 'OK';
				exit;
			}
			PayuniPayment::log( 'Cant find order by id:' . $woo_order_id );
			return;
		}

		if ( array_key_exists( 'InvoiceNo', $decrypted_info ) ) {
			PaymentInvoice::apply_notice( $order, $decrypted_info );
			status_header( 200 );
			echo 'OK';
			exit;
		}

		$order = \Moksafowo\Modules\Shared\Gateways\PaidOrder::take_turn( $order );
		if ( self::is_settled( $order, $decrypted_info ) ) {
			self::note_settled_result( $order, $decrypted_info );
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
			if ( self::note_other_method( (string) $order_id, $decrypted_info ) ) {
				wp_safe_redirect( wc_get_order( $woo_order_id )->get_checkout_order_received_url() );
				exit;
			}
			PayuniPayment::log( 'Cant find order by id:' . $woo_order_id );
			return;
		}

		$order = \Moksafowo\Modules\Shared\Gateways\PaidOrder::take_turn( $order );
		if ( self::is_settled( $order, $decrypted_info ) ) {
			self::note_settled_result( $order, $decrypted_info );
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

		self::record_trade( $order, $decrypted_info );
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
		// 入過帳或已全額退款的那筆再回報一次，不能再入帳。
		if ( self::is_recorded( $order, $decrypted_info )
			&& ( (string) $order->get_transaction_id() === (string) $decrypted_info['TradeNo'] || '' === self::money_on_order( $order ) ) ) {
			PayuniPayment::log( 'PAYUNi result already recorded — ignored. Order ' . $order->get_id() );
			return;
		}
		$order->add_order_note( self::payment_note( '' !== $source ? $source : __( 'PAYUNi renewal charge', 'moksa-for-woocommerce' ), $decrypted_info ) );
		if ( self::is_another_payment( $order, $decrypted_info ) ) {
			return;
		}
		self::update_order_meta_and_order_status( $order, $decrypted_info );
	}

	/** 訂單已收過錢又收到結果：另一筆成功的、失敗或逾期的都通知店家。 */
	private static function note_settled_result( \WC_Order $order, array $info ): void {
		if ( self::is_second_payment( $order, $info ) || self::is_another_payment( $order, $info ) || ! $order->is_paid() ) {
			return;
		}
		if ( in_array( (string) ( $info['TradeStatus'] ?? '' ), [ TradeStatus::FAIL, TradeStatus::CANCEL, TradeStatus::EXPIRED ], true ) ) {
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::late_failure( $order, 'PAYUNi', Credentials::test_mode_enabled() );
		}
	}

	/**
	 * 這張單記過的付款成功交易，依先後排列。
	 * 續扣單會從訂閱複製欄位，清單記著訂單 ID，不是自己的就不算。
	 *
	 * @return array<int|string,array{amount:int,refunds:int[]}>
	 */
	private static function recorded_trades( \WC_Order $order ): array {
		$log = $order->get_meta( OrderMeta::RECORDED_TRADES );
		if ( is_array( $log ) ) {
			return $order->get_id() === (int) ( $log['order'] ?? 0 ) ? (array) ( $log['trades'] ?? array() ) : array();
		}
		// 沒有清單的訂單：入帳用的就是這個編號，或取消後才收到、金額不符而沒入帳的，才是這張單自己的付款。
		$trade_no = (string) $order->get_meta( OrderMeta::UNI_NO );
		$amount   = (int) $order->get_meta( OrderMeta::TRADE_AMOUNT );
		if ( '' === $trade_no || TradeStatus::PAID !== (string) $order->get_meta( OrderMeta::TRADE_STATUS )
			|| ( $trade_no !== (string) $order->get_transaction_id() && ! self::is_unrecorded_hold( $order, $amount ) ) ) {
			return array();
		}
		return array(
			$trade_no => array(
				'amount'  => $amount > 0 ? $amount : (int) ceil( (float) $order->get_total() ),
				'refunds' => array(),
			),
		);
	}

	/** 續扣單的這些欄位可能是從訂閱複製來的，不算。 */
	private static function is_unrecorded_hold( \WC_Order $order, int $amount ): bool {
		return '' === (string) $order->get_meta( '_subscription_renewal' )
			&& ( $order->has_status( 'cancelled' )
				|| ( $order->has_status( 'on-hold' ) && ( 'yes' === $order->get_meta( Keys::PAID_AFTER_CANCEL ) || ! self::amount_matches( $order, $amount ) ) ) );
	}

	private static function record_trade( \WC_Order $order, array $info ): void {
		$trade_no = (string) ( $info['TradeNo'] ?? '' );
		$trades   = self::recorded_trades( $order );
		// 還沒有清單的訂單：下面會蓋掉舊欄位，先把收過的那筆存下來。
		if ( array() !== $trades && ! is_array( $order->get_meta( OrderMeta::RECORDED_TRADES ) ) ) {
			$order->update_meta_data(
				OrderMeta::RECORDED_TRADES,
				array(
					'order'  => $order->get_id(),
					'trades' => $trades,
				)
			);
		}
		if ( '' === $trade_no || TradeStatus::PAID !== (string) ( $info['TradeStatus'] ?? '' ) || isset( $trades[ $trade_no ] ) ) {
			return;
		}
		$trades[ $trade_no ] = array(
			'amount'  => (int) ( $info['TradeAmt'] ?? 0 ),
			'refunds' => array_map( static fn( $refund ) => $refund->get_id(), $order->get_refunds() ),
		);
		$order->update_meta_data(
			OrderMeta::RECORDED_TRADES,
			array(
				'order'  => $order->get_id(),
				'trades' => array_slice( $trades, -20, null, true ),
			)
		);
	}

	private static function is_recorded( \WC_Order $order, array $info ): bool {
		$trade_no = (string) ( $info['TradeNo'] ?? '' );
		return '' !== $trade_no && ( (string) $order->get_transaction_id() === $trade_no || isset( self::recorded_trades( $order )[ $trade_no ] ) );
	}

	/** 錢還在這張單上的那筆交易編號；沒收過、或收了之後已全額退款，回空字串。 */
	private static function money_on_order( \WC_Order $order ): string {
		$trades = self::recorded_trades( $order );
		if ( array() === $trades ) {
			return '';
		}
		$trade_no = array_key_last( $trades );
		$before   = (array) $trades[ $trade_no ]['refunds'];
		$returned = 0.0;
		foreach ( $order->get_refunds() as $refund ) {
			// 收到這筆之前的退款，退的是更早的付款。
			$returned += in_array( $refund->get_id(), $before, true ) ? 0.0 : (float) $refund->get_amount();
		}
		$returned = round( $returned, 2 );
		// PAYUNi 只收整數，訂單有小數時實收可能比可退的多不到 1 元。
		return $returned > 0 && ceil( $returned ) >= (int) $trades[ $trade_no ]['amount'] ? '' : (string) $trade_no;
	}

	/** 這則結果不能再改訂單：已付款、錢還在訂單上、訂單已退款，或是記過的那筆重送。 */
	private static function is_settled( \WC_Order $order, array $info ): bool {
		return $order->is_paid() || '' !== self::money_on_order( $order ) || self::is_recorded( $order, $info )
			|| ( $order->has_status( 'refunded' ) && '' !== (string) $order->get_transaction_id() );
	}

	private static function amount_matches( \WC_Order $order, int $amount ): bool {
		$total = (float) $order->get_total();
		return $amount === (int) round( $total ) || $amount === (int) ceil( $total );
	}

	/** 已付款的訂單收到另一筆付款成功：通知店家並回 true。 */
	private static function is_second_payment( \WC_Order $order, array $info ): bool {
		$trade_no = (string) ( $info['TradeNo'] ?? '' );
		return TradeStatus::PAID === (string) ( $info['TradeStatus'] ?? '' )
			&& ! self::is_recorded( $order, $info )
			&& \Moksafowo\Modules\Shared\Gateways\PaidOrder::second_payment( $order, 'PAYUNi', $trade_no, Credentials::test_mode_enabled() );
	}

	/** 訂單還不算已付款（取消後才收到、金額不符而保留），但有一筆錢還在這張單上，又收到另一筆：通知店家並回 true。 */
	private static function is_another_payment( \WC_Order $order, array $info ): bool {
		$trade_no = (string) ( $info['TradeNo'] ?? '' );
		$earlier  = self::money_on_order( $order );
		if ( TradeStatus::PAID !== (string) ( $info['TradeStatus'] ?? '' ) || '' === $trade_no || '' === $earlier || self::is_recorded( $order, $info ) ) {
			return false;
		}
		\Moksafowo\Modules\Shared\Gateways\PaidOrder::another_payment( $order, 'PAYUNi', $earlier, $trade_no, Credentials::test_mode_enabled() );
		return true;
	}

	/** 顧客改用別的付款方式後，又在先前開的 PAYUNi 頁付了款：請店家核對。回 true 表示這則已處理。 */
	private static function note_other_method( string $payuni_order_no, array $info ): bool {
		$order = PayuniPayment::order_that_sent( $payuni_order_no );
		if ( ! $order || TradeStatus::PAID !== (string) ( $info['TradeStatus'] ?? '' ) || array_key_exists( 'InvoiceNo', $info ) ) {
			return false;
		}
		// 已經退掉的那筆重送，不用再核對。
		if ( self::is_recorded( $order, $info ) && self::money_on_order( $order ) !== (string) ( $info['TradeNo'] ?? '' ) ) {
			return true;
		}
		// PAYUNi 的清單記得每筆退了多少，比共用清單清楚：錢還在訂單上就要提醒。
		$trade_no = (string) ( $info['TradeNo'] ?? '' );
		\Moksafowo\Modules\Shared\Gateways\PaidOrder::other_method_payment( $order, 'PAYUNi', $trade_no, Credentials::test_mode_enabled(), $trade_no === (string) $order->get_transaction_id() );
		return true;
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

		if ( self::is_second_payment( $order, $decrypted_info ) ) {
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
			if ( ! self::amount_matches( $order, $paid_amt ) ) {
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

	private static function update_order_meta( $order, $data, $meta_key, $data_key ) {
		if ( ! empty( $data[ $data_key ] ) ) {
			$value = ( 'Store' === $data_key && 'SEVEN' === $data[ $data_key ] ) ? '7-11' : $data[ $data_key ];
			$order->update_meta_data( $meta_key, $value );
		}
	}
}
