<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ecpay\Api;

use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Ecpay\Gateways\CreditBind;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

/** 站內付 2.0 綁卡交易的 create／result／notify 入口，最後都走 apply_result()，以已付款做冪等。 */
final class BindHandler {

	private const RTN_PENDING = 10300066;

	/** 每位會員專屬的隨機值，不可預測、不跨站撞號。 */
	public static function member_id( \WC_Order $order ): string {
		return Subscriptions::member_id( $order );
	}

	/** 每次開付款頁都換新編號；舊分頁完成付款時也要對得回這張訂單。 */
	public static function remember_mtn( \WC_Order $order, string $mtn ): void {
		$order->update_meta_data( Keys::ECPAY_MERCHANT_TRADE_NO, $mtn );
		\Moksafowo\Modules\Shared\Gateways\UnpaidNotice::started( $order, $mtn );
		$history = $order->get_meta( Keys::ECPAY_BIND_MTN_HISTORY );
		$history = is_array( $history ) ? $history : [];
		if ( ! in_array( $mtn, $history, true ) ) {
			$history[] = $mtn;
			$order->update_meta_data( Keys::ECPAY_BIND_MTN_HISTORY, array_slice( $history, -20 ) );
		}
	}

	/** 存在訂閱上的換卡清單，不動續扣用的欄位。 */
	public static function remember_change_mtn( \WC_Order $subscription, string $mtn ): void {
		$history   = $subscription->get_meta( Keys::ECPAY_CHANGE_MTNS );
		$history   = is_array( $history ) ? $history : [];
		$history[] = $mtn;
		$subscription->update_meta_data( Keys::ECPAY_CHANGE_MTNS, array_slice( array_values( array_unique( $history ) ), -20 ) );
	}

	/** 格式不合綠界檢核會整筆失敗，所以不合格式的值寧可不帶（Email、Phone 擇一必填）。 */
	public static function consumer_info( \WC_Order $order, string $member_id ): array {
		$email = (string) $order->get_billing_email();
		if ( ! preg_match( '/^[a-zA-Z\d._%+-]+@[a-zA-Z\d.-]+\.[a-zA-Z]{2,6}$/', $email ) || strlen( $email ) > 100 ) {
			$email = '';
		}
		$phone = substr( preg_replace( '/\D+/', '', (string) $order->get_billing_phone() ) ?? '', 0, 20 );
		// Name 不收數字，帶了整筆失敗。
		$name = (string) preg_replace( '/[^\p{Han}A-Za-z :,.()\/–-]+/u', '', trim( $order->get_billing_last_name() . $order->get_billing_first_name() ) );
		return array_filter(
			[
				'MerchantMemberID' => $member_id,
				'Email'            => $email,
				'Phone'            => $phone,
				'Name'             => mb_substr( $name, 0, 50 ),
				'CountryCode'      => '158',
			],
			static fn( string $v ): bool => '' !== $v
		);
	}

	/** 多項以 # 分隔，上限 400 字。 */
	public static function item_name( \WC_Order $order ): string {
		$names = [];
		foreach ( $order->get_items() as $item ) {
			$names[] = str_replace( '#', ' ', (string) $item->get_name() );
		}
		$name = implode( '#', $names );
		if ( '' === $name ) {
			/* translators: %s: site name */
			$name = sprintf( __( '%s order', 'moksa-for-woocommerce' ), get_bloginfo( 'name' ) );
		}
		return mb_substr( $name, 0, 200 );
	}

	public static function create(): void {
		$order_id  = absint( Input::post( 'order_id' ) );
		$key       = sanitize_text_field( Input::post( 'key' ) );
		$pay_token = sanitize_text_field( Input::post( 'pay_token' ) );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			wp_send_json_error( [ 'message' => __( 'The order could not be found.', 'moksa-for-woocommerce' ) ], 403 );
		}
		// 只限訂閱本人、換卡有效期限內。
		$change = Subscriptions::is_changing_payment_method( $order );
		if ( $change ? ( ! CreditBind::change_pending( $order ) || (int) $order->get_user_id() !== get_current_user_id() ) : CreditBind::GATEWAY_ID !== $order->get_payment_method() ) {
			wp_send_json_error( [ 'message' => __( 'The order could not be found.', 'moksa-for-woocommerce' ) ], 403 );
		}
		if ( ! $change && $order->is_paid() ) {
			wp_send_json_success( [ 'redirect' => $order->get_checkout_order_received_url() ] );
		}
		if ( '' === $pay_token ) {
			wp_send_json_error( [ 'message' => __( 'The card details were not received. Please enter the card again.', 'moksa-for-woocommerce' ) ] );
		}
		// 每次送卡號都會向發卡行驗卡，所以次數算在這一步。
		if ( $change && ! Subscriptions::take_card_change_slot( get_current_user_id(), CreditBind::GATEWAY_ID ) ) {
			wp_send_json_error( [ 'message' => __( 'You have changed or tried to change your card too many times today. Please try again tomorrow or contact the store.', 'moksa-for-woocommerce' ) ], 429 );
		}

		$resp = Ecpg::create_bind_card( $pay_token, (string) $order->get_meta( $change ? Keys::ECPAY_CHANGE_MEMBER : Keys::ECPAY_BIND_MEMBER_ID ) );
		$data = $resp['data'];

		$three_d_url = (string) ( $data['ThreeDInfo']['ThreeDURL'] ?? '' );
		if ( '' !== $three_d_url ) {
			wp_send_json_success( [ 'redirect' => esc_url_raw( $three_d_url ) ] );
		}

		if ( ! $resp['ok'] && self::RTN_PENDING !== (int) ( $data['RtnCode'] ?? 0 ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: ECPay message */
					__( 'ECPay could not save the card: %s', 'moksa-for-woocommerce' ),
					$resp['message']
				)
			);
			wp_send_json_error( [ 'message' => '' !== $resp['message'] ? $resp['message'] : __( 'The card payment did not go through. Please check the card and try again.', 'moksa-for-woocommerce' ) ] );
		}

		// token 綁的是取 token 時的交易：別張訂單的 token 不能把這張標成已付款。
		$claims_trade = '' !== (string) ( $data['OrderInfo']['MerchantTradeNo'] ?? '' ) || 1 === (int) ( $data['RtnCode'] ?? 0 );
		if ( $claims_trade && ! self::matches_order( $order, $data ) ) {
			$order->add_order_note( __( 'ECPay returned a payment that belongs to another order, so this order was not marked as paid.', 'moksa-for-woocommerce' ) );
			wp_send_json_error( [ 'message' => __( 'The card payment did not go through. Please check the card and try again.', 'moksa-for-woocommerce' ) ], 409 );
		}

		self::apply_result( $order, $data );
		wp_send_json_success( [ 'redirect' => $change ? self::change_return_url( $order, $data ) : $order->get_checkout_order_received_url() ] );
	}

	private static function change_return_url( \WC_Order $subscription, ?array $data ): string {
		$fresh = wc_get_order( $subscription->get_id() );
		$card  = (string) ( $data['BindCardID'] ?? '' );
		if ( '' !== $card && $fresh instanceof \WC_Order && hash_equals( (string) $fresh->get_meta( Keys::ECPAY_BIND_CARD_ID ), $card ) ) {
			$result = 'done';
		} elseif ( null !== $data && self::RTN_PENDING === (int) ( $data['RtnCode'] ?? 0 ) ) {
			$result = 'pending';
		} else {
			$result = 'failed';
		}
		// 不在顧客的 WC session 裡，訊息改由前台依參數顯示。
		return add_query_arg( 'moksafowo_card_change_result', $result, $subscription->get_view_order_url() );
	}

	public static function result(): void {
		$order_id = absint( Input::get( 'order_id' ) );
		$key      = sanitize_text_field( Input::get( 'key' ) );
		// 解密後再逐欄消毒。
		$raw = Input::post( 'ResultData' );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		$envelope = json_decode( (string) $raw, true );
		$data     = is_array( $envelope ) ? Ecpg::decode_envelope( $envelope ) : null;
		$matched  = null !== $data && self::matches_order( $order, $data );
		if ( $matched ) {
			self::apply_result( $order, $data, true );
			$order = wc_get_order( $order_id );
		}

		if ( Subscriptions::is_changing_payment_method( $order ) ) {
			wp_safe_redirect( self::change_return_url( $order, $matched ? $data : null ) );
			exit;
		}

		// 幕後通知可能正拿著鎖處理，綠界回報成功就先帶到訂單完成頁。
		$reported_paid = $matched && 1 === (int) ( $data['RtnCode'] ?? 0 );
		if ( $order->is_paid() || $order->has_status( 'on-hold' ) || $reported_paid ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		wc_add_notice( __( 'The card payment did not go through. Please check the card and try again.', 'moksa-for-woocommerce' ), 'error' );
		wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	public static function notify(): void {
		$raw      = (string) file_get_contents( 'php://input' );
		$envelope = json_decode( $raw, true );
		$data     = is_array( $envelope ) ? Ecpg::decode_envelope( $envelope ) : null;
		if ( null === $data ) {
			Helper::log( 'bind notify rejected: cannot decrypt' );
			status_header( 400 );
			echo '0|Error';
			exit;
		}

		$mtn   = (string) ( $data['OrderInfo']['MerchantTradeNo'] ?? '' );
		$order = self::find_order( $mtn );
		if ( $order ) {
			self::apply_result( $order, $data, true );
		} else {
			Helper::log( 'bind notify: order not found', [ 'mtn' => $mtn ] );
		}
		// 1|OK 只代表收到通知；不回會被重送。
		echo '1|OK';
		exit;
	}

	/** 綠界主動送來的只靠 AES 確認來源，入帳前再查單核對狀態與金額；自己呼叫 API 拿到的不用再查。 */
	public static function apply_result( \WC_Order $order, array $data, bool $verify = false, bool $renewal = false ): void {
		// 多個來源可能同時到，排隊處理。
		$fresh = PaidOrder::take_turn( $order );
		$lock  = 'ecpay-bind-' . $order->get_id();
		if ( ! Subscriptions::lock( $lock, 60, true ) ) {
			PaidOrder::end_turn( $order );
			return;
		}
		try {
			if ( Subscriptions::is_changing_payment_method( $fresh ) ) {
				self::apply_change_result( $fresh, $data );
			} elseif ( ! $fresh->is_paid() ) {
				self::apply_result_unlocked( $fresh, $data, $verify, $renewal );
			} elseif ( 1 === (int) ( $data['RtnCode'] ?? 0 ) && '1' === (string) ( $data['OrderInfo']['TradeStatus'] ?? '' ) && '1' !== (string) ( $data['SimulatePaid'] ?? '0' ) ) {
				PaidOrder::second_payment( $fresh, 'ECPay', (string) ( $data['OrderInfo']['TradeNo'] ?? '' ), Helper::is_sandbox() );
			}
		} finally {
			Subscriptions::unlock( $lock );
			PaidOrder::end_turn( $order );
		}
	}

	private static function apply_result_unlocked( \WC_Order $order, array $data, bool $verify, bool $renewal ): void {
		// 測試模式不入帳（見 PaidOrder::complete）；續扣用已綁的卡，照常入帳。
		$sandbox = Helper::is_sandbox() && ! $renewal;
		// 「模擬付款」不是真的收款。
		if ( '1' === (string) ( $data['SimulatePaid'] ?? '0' ) ) {
			$order->add_order_note( __( 'ECPay sent a simulated payment notice from its merchant dashboard. The order was not marked as paid.', 'moksa-for-woocommerce' ) );
			return;
		}
		$rtn_code = (int) ( $data['RtnCode'] ?? 0 );
		$info     = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$card     = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
		$trade_no = (string) ( $info['TradeNo'] ?? '' );

		$received = 1 === $rtn_code && '1' === (string) ( $info['TradeStatus'] ?? '' );
		// 已收到一筆錢的單，別筆不能換掉它的交易編號（退款要打原本那筆）；別筆也收到錢才通知店家。
		if ( $received ? PaidOrder::second_payment( $order, 'ECPay', $trade_no, $sandbox ) : PaidOrder::holds_other_payment( $order, $trade_no ) ) {
			return;
		}

		if ( self::RTN_PENDING === $rtn_code ) {
			if ( '' !== $trade_no ) {
				$order->update_meta_data( Keys::ECPAY_TRADE_NO, $trade_no );
			}
			$order->update_status( 'on-hold', __( 'ECPay is still confirming this card payment. Check the payment in the ECPay dashboard before shipping.', 'moksa-for-woocommerce' ) );
			return;
		}
		if ( ! $received ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: ECPay message, 2: code */
					__( 'The ECPay card payment failed: %1$s (code %2$d)', 'moksa-for-woocommerce' ),
					(string) ( $data['RtnMsg'] ?? '' ),
					$rtn_code
				)
			);
			return;
		}

		// 退款、查詢要用付款成功那筆的編號（可能是較早的分頁）。
		$paid_mtn = (string) ( $info['MerchantTradeNo'] ?? '' );
		if ( '' !== $paid_mtn ) {
			$order->update_meta_data( Keys::ECPAY_MERCHANT_TRADE_NO, $paid_mtn );
		}
		if ( $verify && ! self::confirmed_by_query( $order, (int) ( $info['TradeAmt'] ?? 0 ) ) ) {
			return;
		}
		$order->update_meta_data( Keys::ECPAY_TRADE_NO, $trade_no );
		$order->update_meta_data( Keys::ECPAY_RTN_CODE, (string) $rtn_code );
		$order->update_meta_data( Keys::ECPAY_PAYMENT_TYPE, 'Credit_CreditCard' );
		$order->update_meta_data( Keys::ECPAY_PAYMENT_DATE, (string) ( $info['PaymentDate'] ?? '' ) );
		if ( '' !== (string) ( $card['Card4No'] ?? '' ) ) {
			$order->update_meta_data( Keys::ECPAY_CARD_LAST4, (string) $card['Card4No'] );
		}
		$order->save();

		// 續扣沒有 BindCardID，沿用原本的。
		$bind_card_id = (string) ( $data['BindCardID'] ?? '' );
		if ( '' !== $bind_card_id ) {
			Subscriptions::store_payment_meta(
				$order,
				[
					Keys::ECPAY_BIND_CARD_ID   => $bind_card_id,
					Keys::ECPAY_BIND_MEMBER_ID => (string) ( $data['MerchantMemberID'] ?? $order->get_meta( Keys::ECPAY_BIND_MEMBER_ID ) ),
					Keys::ECPAY_CARD_LAST4     => (string) ( $card['Card4No'] ?? '' ),
					Keys::ECPAY_BIND_DECLINED  => '',
				]
			);
		}

		$paid  = (int) ( $info['TradeAmt'] ?? 0 );
		$total = (int) round( (float) $order->get_total() );
		if ( 0 === $total ) {
			// 試用期綁卡的 1 元授權不是要收的錢，放棄授權。
			$void = Ecpg::do_action( (string) ( $info['MerchantTradeNo'] ?? $order->get_meta( Keys::ECPAY_MERCHANT_TRADE_NO ) ), $trade_no, 'N', $paid );
			if ( ! $void['ok'] ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: amount, 2: ECPay message */
						__( 'The card was saved, but the NT$%1$d card check could not be cancelled automatically: %2$s. Cancel it in the ECPay dashboard.', 'moksa-for-woocommerce' ),
						$paid,
						$void['message']
					)
				);
			}
			if ( PaidOrder::complete( $order, '', $sandbox ) ) {
				$order->add_order_note( __( 'The card was saved with ECPay for subscription renewals.', 'moksa-for-woocommerce' ) );
			}
			return;
		}

		if ( $paid !== $total ) {
			PaidOrder::hold_mismatch(
				$order,
				$trade_no,
				sprintf(
					/* translators: 1: paid amount, 2: order total */
					__( 'ECPay reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
					$paid,
					$total
				),
				$sandbox,
				(float) $paid
			);
			return;
		}
		if ( ! PaidOrder::complete( $order, (string) $trade_no, $sandbox ) ) {
			return;
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: ECPay trade number, 2: card last four digits */
				__( 'ECPay card payment completed — trade number %1$s (card ending %2$s)', 'moksa-for-woocommerce' ),
				$trade_no,
				(string) ( $card['Card4No'] ?? '' )
			)
		);
	}

	/** 顧客換卡：一律查單確認，金額等於驗卡金額才寫入新憑證、放棄驗卡授權並切換付款方式。 */
	private static function apply_change_result( \WC_Order $subscription, array $data ): void {
		$info = is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$card = is_array( $data['CardInfo'] ?? null ) ? $data['CardInfo'] : [];
		$mtn  = (string) ( $info['MerchantTradeNo'] ?? '' );
		$done = $subscription->get_meta( Keys::ECPAY_CHANGE_DONE );
		$done = is_array( $done ) ? $done : [];
		if ( '' === $mtn || in_array( $mtn, $done, true ) || ! self::order_sent_mtn( $subscription, $mtn ) ) {
			return;
		}
		if ( '1' === (string) ( $data['SimulatePaid'] ?? '0' ) ) {
			return;
		}
		$rtn_code = (int) ( $data['RtnCode'] ?? 0 );
		if ( self::RTN_PENDING === $rtn_code ) {
			return;
		}
		// 有結果了：換卡期限結束、這個編號不再處理。
		$done[] = $mtn;
		$subscription->update_meta_data( Keys::ECPAY_CHANGE_DONE, array_slice( $done, -20 ) );
		$subscription->delete_meta_data( Keys::ECPAY_CHANGE_UNTIL );
		$subscription->save();

		if ( 1 !== $rtn_code || '1' !== (string) ( $info['TradeStatus'] ?? '' ) ) {
			$subscription->add_order_note(
				sprintf(
					/* translators: 1: ECPay message, 2: code */
					__( 'The customer tried to change the card, but ECPay could not check the new card: %1$s (code %2$d). The subscription still uses the current payment method.', 'moksa-for-woocommerce' ),
					(string) ( $data['RtnMsg'] ?? '' ),
					$rtn_code
				)
			);
			return;
		}

		$amount       = CreditBind::verify_amount();
		$trade_no     = (string) ( $info['TradeNo'] ?? '' );
		$bind_card_id = (string) ( $data['BindCardID'] ?? '' );
		$query        = Helper::query_credit_trade( $subscription, $mtn );
		$status       = is_wp_error( $query ) ? '' : (string) ( $query['RtnValue']['Status'] ?? '' );
		$queried_amt  = is_wp_error( $query ) ? 0 : (int) ( $query['RtnValue']['Amount'] ?? 0 );
		if ( '' === $bind_card_id || '' === $trade_no || ! in_array( $status, [ 'Authorized', 'To be captured', 'Captured' ], true ) || $queried_amt !== $amount || (int) ( $info['TradeAmt'] ?? 0 ) !== $amount ) {
			// 查單對不上：不換卡，但可能已授權，照樣放棄授權。
			$note = sprintf(
				/* translators: 1: ECPay status, 2: amount */
				__( 'A card change result from ECPay could not be confirmed (status %1$s, amount %2$d), so the subscription still uses the current payment method.', 'moksa-for-woocommerce' ),
				'' !== $status ? $status : '-',
				$queried_amt
			);
			if ( '' !== $trade_no ) {
				$note .= self::void_card_check( $subscription, $mtn, $trade_no, $queried_amt > 0 ? $queried_amt : $amount );
			}
			$subscription->add_order_note( $note );
			return;
		}

		// 訂閱已結束：不切換，只放棄授權。
		if ( $subscription->has_status( [ 'cancelled', 'expired', 'pending-cancel', 'trash' ] ) ) {
			$subscription->add_order_note( __( 'A card change finished after this subscription ended, so the card was not saved.', 'moksa-for-woocommerce' ) . self::void_card_check( $subscription, $mtn, $trade_no, $amount ) );
			return;
		}

		$last4 = (string) ( $card['Card4No'] ?? '' );
		Subscriptions::store_payment_meta(
			$subscription,
			[
				Keys::ECPAY_BIND_CARD_ID   => $bind_card_id,
				Keys::ECPAY_BIND_MEMBER_ID => (string) ( $data['MerchantMemberID'] ?? $subscription->get_meta( Keys::ECPAY_CHANGE_MEMBER ) ),
				Keys::ECPAY_CARD_LAST4     => $last4,
				Keys::ECPAY_BIND_DECLINED  => '',
			]
		);
		Subscriptions::finish_payment_method_change( $subscription, CreditBind::GATEWAY_ID );

		$note = sprintf(
			/* translators: %s: card last four digits */
			__( 'The customer changed the card for this subscription. Renewals now use the card ending %s.', 'moksa-for-woocommerce' ),
			$last4
		);
		wc_get_order( $subscription->get_id() )->add_order_note( $note . self::void_card_check( $subscription, $mtn, $trade_no, $amount ) );
	}

	/** 放棄驗卡授權；失敗要讓店長知道，否則自動關帳會真的請款。回傳附在備註後的提醒。 */
	private static function void_card_check( \WC_Order $subscription, string $mtn, string $trade_no, int $amount ): string {
		$void = Ecpg::do_action( $mtn, $trade_no, 'N', $amount );
		if ( $void['ok'] ) {
			return '';
		}
		$warn = sprintf(
			/* translators: 1: amount, 2: ECPay message, 3: ECPay trade number */
			__( 'The NT$%1$d card check could not be cancelled automatically: %2$s. Cancel trade %3$s in the ECPay dashboard before it is captured.', 'moksa-for-woocommerce' ),
			$amount,
			$void['message'],
			$trade_no
		);
		wp_mail(
			(string) get_option( 'admin_email' ),
			/* translators: %s: subscription number */
			sprintf( __( 'A card check needs to be cancelled (subscription #%s)', 'moksa-for-woocommerce' ), $subscription->get_order_number() ),
			$warn
		);
		return ' ' . $warn;
	}

	/** 已授權且金額相同才算數。 */
	private static function confirmed_by_query( \WC_Order $order, int $amount ): bool {
		$query = Helper::query_credit_trade( $order );
		if ( is_wp_error( $query ) ) {
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: %s: error message */
					__( 'ECPay reported a card payment, but it could not be confirmed with ECPay (%s). Check the payment in the ECPay dashboard before shipping.', 'moksa-for-woocommerce' ),
					$query->get_error_message()
				)
			);
			return false;
		}
		$status = (string) ( $query['RtnValue']['Status'] ?? '' );
		$amt    = (int) ( $query['RtnValue']['Amount'] ?? 0 );
		if ( ! in_array( $status, [ 'Authorized', 'To be captured', 'Captured' ], true ) || $amt !== $amount ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: ECPay status, 2: amount */
					__( 'An ECPay payment notice did not match the transaction at ECPay (status %1$s, amount %2$d), so the order was not marked as paid.', 'moksa-for-woocommerce' ),
					'' !== $status ? $status : '-',
					$amt
				)
			);
			return false;
		}
		return true;
	}

	private static function matches_order( \WC_Order $order, array $data ): bool {
		$mtn = (string) ( $data['OrderInfo']['MerchantTradeNo'] ?? '' );
		return '' !== $mtn && self::order_sent_mtn( $order, $mtn );
	}

	private static function order_sent_mtn( \WC_Order $order, string $mtn ): bool {
		if ( Subscriptions::is_changing_payment_method( $order ) ) {
			// 訂閱只認換卡送出的編號。
			$sent = $order->get_meta( Keys::ECPAY_CHANGE_MTNS );
			return '' !== $mtn && is_array( $sent ) && in_array( $mtn, $sent, true );
		}
		if ( hash_equals( (string) $order->get_meta( Keys::ECPAY_MERCHANT_TRADE_NO ), $mtn ) ) {
			return true;
		}
		$history = $order->get_meta( Keys::ECPAY_BIND_MTN_HISTORY );
		return is_array( $history ) && in_array( $mtn, $history, true );
	}

	private static function find_order( string $mtn ): ?\WC_Order {
		if ( '' === $mtn ) {
			return null;
		}
		$id    = Helper::parse_order_id_from_merchant_trade_no( $mtn );
		$order = $id ? wc_get_order( $id ) : null;
		if ( $order instanceof \WC_Order && self::order_sent_mtn( $order, $mtn ) ) {
			return $order;
		}
		$found = \Moksafowo\Order\Lookup::orders(
			[
				'limit'                            => 1,
				'return'                           => 'ids',
				\Moksafowo\Order\Lookup::QUERY_VAR => [
					'key'   => Keys::ECPAY_MERCHANT_TRADE_NO,
					'value' => $mtn,
				],
			]
		);
		$order = ! empty( $found ) ? wc_get_order( (int) $found[0] ) : null;
		return $order instanceof \WC_Order ? $order : null;
	}
}
