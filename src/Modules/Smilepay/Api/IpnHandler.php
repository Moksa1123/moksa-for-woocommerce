<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Smilepay\Api;

use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	public const ROTURL_OK = 'woook1.1.23'; // SmilePay expects this token in a successful Roturl response body.

	private const MAX_ORDER_FAILS = 3;
	private const MAX_SITE_FAILS  = 30;
	private const SITE_FAILS      = 'moksafowo_smilepay_mid_fails';
	// 有 key 的訂單驗證失敗另外計：不擋通知，只讓信用卡授權改為待核對。

	public static function handle_roturl(): void {
		// 外部伺服器帶不了 nonce；改狀態前先驗 Mid_smilepay。
		$req = array_merge( Input::all_get(), Input::all_post() );

		$classif      = isset( $req['Classif'] ) ? sanitize_text_field( (string) $req['Classif'] ) : '';
		$order_id     = isset( $req['Data_id'] ) ? absint( $req['Data_id'] ) : 0;
		$mid_smilepay = isset( $req['Mid_smilepay'] ) ? sanitize_text_field( (string) $req['Mid_smilepay'] ) : '';
		$amount       = isset( $req['Amount'] ) ? sanitize_text_field( (string) $req['Amount'] ) : '';
		$smseid       = isset( $req['Smseid'] ) ? sanitize_text_field( (string) $req['Smseid'] ) : '';
		$process_date = isset( $req['Process_date'] ) ? sanitize_text_field( (string) $req['Process_date'] ) : '';
		$process_time = isset( $req['Process_time'] ) ? sanitize_text_field( Helper::big5_to_utf8( (string) $req['Process_time'] ) ) : '';

		if ( '' === $classif ) {
			self::die_status( __( 'No Classif value', 'moksa-for-woocommerce' ) );
		}
		if ( '' === $amount || false !== strpos( $amount, '.' ) ) {
			self::die_status( __( 'Unexpected amount', 'moksa-for-woocommerce' ) );
		}
		if ( '0' === $amount ) {
			self::die_status( __( 'Not paid, or the amount is 0', 'moksa-for-woocommerce' ) );
		}

		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			self::die_status( __( 'No such order', 'moksa-for-woocommerce' ) );
		}

		if ( ! self::order_uses_smilepay( $order ) ) {
			Helper::warn( 'roturl rejected — order not paid via SmilePay', [ 'order_id' => $order_id ] );
			self::die_status( __( 'The order\'s payment method does not match', 'moksa-for-woocommerce' ) );
		}
		// 這個端點只收取號式付款；信用卡、銀聯走自己的通知端點。付款方式代碼和 gateway 都要看，沒存代碼的舊單才擋得到。
		$card_gateways = [ \Moksafowo\Modules\Smilepay\Gateways\Credit::GATEWAY_ID, \Moksafowo\Modules\Smilepay\Gateways\CreditInstallment::GATEWAY_ID, \Moksafowo\Modules\Smilepay\Gateways\Unionpay::GATEWAY_ID ];
		if ( in_array( (string) $order->get_meta( Keys::SMILEPAY_PAY_ZG ), [ '1', '11' ], true )
			|| in_array( (string) $order->get_payment_method(), $card_gateways, true ) ) {
			Helper::warn( 'roturl rejected — card order', [ 'order_id' => $order_id ] );
			// 先取號再改刷卡的單，顧客之後還是可能用原本的繳費資料付款，要讓商家看得到。
			$issued_no = (string) $order->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO );
			// 同一張單只寫一次，重送不會一直加備註。
			if ( '' !== $smseid && '' !== $issued_no && hash_equals( $issued_no, $smseid ) && ! $order->is_paid()
				&& '' === (string) $order->get_meta( Keys::SMILEPAY_CARD_SWITCH_NOTE )
				&& self::verify_mid( $order, $smseid, $mid_smilepay ) ) {
				$order->update_meta_data( Keys::SMILEPAY_CARD_SWITCH_NOTE, 'yes' );
				$order->add_order_note( __( 'SmilePay sent a payment notice for the payment code issued earlier, but the order has since been switched to card payment, so it was not marked as paid. Please check the payment in the SmilePay back office.', 'moksa-for-woocommerce' ) );
				$order->save();
			}
			self::die_status( __( 'The order\'s payment method does not match', 'moksa-for-woocommerce' ) );
		}

		if ( ! self::authentic( $order, $req, $smseid, $mid_smilepay, [ 'roturl' ] ) ) {
			self::die_status( __( 'Mid_smilepay does not match', 'moksa-for-woocommerce' ) );
		}
		if ( self::smseid_used_elsewhere( $order, $smseid ) ) {
			self::die_status( __( 'This SmilePay transaction belongs to another order', 'moksa-for-woocommerce' ) );
		}
		// 沒有追蹤碼的通知對不到任何一筆交易，不入帳。
		if ( '' === $smseid ) {
			self::reject_without_smseid( $order );
		}
		if ( 'yes' === $order->get_meta( Keys::SMILEPAY_CALLBACK_KEYED ) && hash_equals( (string) $order->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO ), $smseid ) ) {
			VerifyCode::note( 'payment', $order, $req, $smseid );
		}

		// 同一張單的通知可能同時到，排隊並重讀訂單。
		$order = \Moksafowo\Modules\Shared\Gateways\PaidOrder::take_turn( $order );

		// 收過、之後退款的那筆又來通知：不動訂單。
		if ( \Moksafowo\Modules\Shared\Gateways\PaidOrder::is_closed( $order, $smseid ) ) {
			self::die_ok();
		}

		// 晚到或重送的通知不能把已入帳訂單改成失敗。
		if ( $order->is_paid() ) {
			// 只認取號時記下的追蹤碼，別的序號無法確認真假。
			if ( hash_equals( (string) $order->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO ), $smseid ) ) {
				\Moksafowo\Modules\Shared\Gateways\PaidOrder::second_payment( $order, 'SmilePay', $smseid, Helper::is_sandbox() );
			}
			self::die_ok();
		}

		// 通知帶著訂單專屬 key，或追蹤碼是取號時記下的那個，才確定真的有這筆；測試模式不算。
		$known = ! Helper::is_sandbox() && ( 'yes' === $order->get_meta( Keys::SMILEPAY_CALLBACK_KEYED )
			|| hash_equals( (string) $order->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO ), $smseid ) );
		// 已收到一筆、保留中等店家核對，又收到另一筆：通知店家，不能當成正常付清。
		if ( $known && \Moksafowo\Modules\Shared\Gateways\PaidOrder::second_payment( $order, 'SmilePay', $smseid ) ) {
			self::die_ok();
		}

		if ( ! self::amount_matches( $order, $amount ) ) {
			Helper::log(
				'roturl amount mismatch',
				[
					'order_id'    => $order_id,
					'reported'    => $amount,
					'order_total' => (string) (int) ceil( (float) $order->get_total() ),
				]
			);
			self::hold_for_review(
				$order,
				$known ? $smseid : '',
				(float) $amount,
				sprintf(
				/* translators: 1: reported amount, 2: order total */
					__( 'SmilePay reported %1$s, which does not match the order total of %2$s. The order was put on hold for you to check.', 'moksa-for-woocommerce' ),
					$amount,
					(string) (int) ceil( (float) $order->get_total() )
				)
			);
			self::die_status( __( 'Amount mismatch', 'moksa-for-woocommerce' ) );
		}

		// Smseid 要等於取號時回傳的追蹤碼，對不上就不入帳（Mid_smilepay 擋不住猜測）。
		$issued_no = (string) $order->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO );
		// 取號時沒拿到追蹤碼的單，通知對不到送出過的交易，不入帳。
		if ( '' === $issued_no ) {
			$order->update_status( 'on-hold', __( 'SmilePay sent a payment notice for this order, but it could not be fully verified. The order was not marked as paid; please check it in the SmilePay back office.', 'moksa-for-woocommerce' ) );
			self::die_ok();
		}
		if ( '' !== $issued_no && $issued_no !== $smseid ) {
			self::hold_for_review(
				$order,
				$known ? $smseid : '',
				(float) $amount,
				sprintf(
					/* translators: 1: tracking number in the notice, 2: tracking number issued with the payment code */
					__( 'SmilePay sent a payment notice with tracking number %1$s, but the payment code for this order was issued with %2$s. The order was not marked as paid; please check it in the SmilePay back office.', 'moksa-for-woocommerce' ),
					$smseid,
					$issued_no
				)
			);
			self::die_ok();
		}

		$order->update_meta_data( Keys::SMILEPAY_PAY_SMILEPAY_NO, $smseid );
		$order->update_meta_data( Keys::SMILEPAY_PAY_AMOUNT, $amount );
		$order->update_meta_data( Keys::SMILEPAY_PAY_PAID_AT, trim( $process_date . ' ' . $process_time ) );
		$order->add_order_note(
			sprintf(
			/* translators: 1: date, 2: time */
				__( 'SmilePay received the payment (%1$s %2$s)', 'moksa-for-woocommerce' ),
				$process_date,
				$process_time
			)
		);

		if ( 'T' !== $classif && 'O' !== $classif ) {
			$order->add_order_note( __( 'The SmilePay payment code has been settled.', 'moksa-for-woocommerce' ) );
		}
		\Moksafowo\Modules\Shared\Gateways\PaidOrder::complete( $order, (string) $smseid );
		$order->save();

		\Moksafowo\Modules\Shared\Email\PaymentInfoEmailDispatcher::maybe_dispatch( $order );

		self::die_ok();
	}

	public static function handle_credit_roturl(): void {
		// 外部伺服器帶不了 nonce；改狀態前先驗 Mid_smilepay。
		$req = array_merge( Input::all_get(), Input::all_post() );

		$classif       = isset( $req['Classif'] ) ? sanitize_text_field( (string) $req['Classif'] ) : '';
		$response_id   = isset( $req['Response_id'] ) ? sanitize_text_field( (string) $req['Response_id'] ) : '';
		$order_id      = isset( $req['Data_id'] ) ? absint( $req['Data_id'] ) : 0;
		$smseid        = isset( $req['Smseid'] ) ? sanitize_text_field( (string) $req['Smseid'] ) : '';
		$amount        = isset( $req['Amount'] ) ? sanitize_text_field( (string) $req['Amount'] ) : '';
		$date          = isset( $req['Process_date'] ) ? sanitize_text_field( (string) $req['Process_date'] ) : '';
		$time          = isset( $req['Process_time'] ) ? sanitize_text_field( Helper::big5_to_utf8( (string) $req['Process_time'] ) ) : '';
		$payment_title = isset( $req['Payment_title'] ) ? sanitize_text_field( Helper::big5_to_utf8( (string) $req['Payment_title'] ) ) : '';
		$err_desc      = isset( $req['Errdesc'] ) ? sanitize_text_field( Helper::big5_to_utf8( (string) $req['Errdesc'] ) ) : '';
		$mid_smilepay  = isset( $req['Mid_smilepay'] ) ? sanitize_text_field( (string) $req['Mid_smilepay'] ) : '';

		if ( '' === $classif && '' === $response_id ) {
			self::die_status( __( 'Missing parameters', 'moksa-for-woocommerce' ) );
		}

		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			self::die_status( __( 'No such order', 'moksa-for-woocommerce' ) );
		}

		if ( ! self::order_uses_smilepay( $order ) ) {
			Helper::warn( 'credit_roturl rejected — order not paid via SmilePay', [ 'order_id' => $order_id ] );
			self::die_status( __( 'The order\'s payment method does not match', 'moksa-for-woocommerce' ) );
		}

		// 信用卡端點也接受 roturl key（較早的單）；反過來不行。
		if ( ! self::authentic( $order, $req, $smseid, $mid_smilepay, [ 'credit', 'roturl' ] ) ) {
			self::die_status( __( 'Mid_smilepay does not match', 'moksa-for-woocommerce' ) );
		}
		if ( self::smseid_used_elsewhere( $order, $smseid ) ) {
			self::die_status( __( 'This SmilePay transaction belongs to another order', 'moksa-for-woocommerce' ) );
		}
		if ( '' !== $smseid && 'yes' === $order->get_meta( Keys::SMILEPAY_CALLBACK_KEYED ) ) {
			VerifyCode::note( 'A' === $classif && '1' === $response_id ? 'card' : 'card-failed', $order, $req, $smseid );
		}
		// 兩張卡的結果可能同時到，排隊並重讀訂單。
		$order = \Moksafowo\Modules\Shared\Gateways\PaidOrder::take_turn( $order );
		// 授權成功卻沒有追蹤碼的通知對不到任何一筆交易，不入帳。
		if ( '' === $smseid && 'A' === $classif && '1' === $response_id && ! $order->is_paid() ) {
			self::reject_without_smseid( $order );
		}
		// Roturl 上限 200 字元，付款方式名稱改讀訂單上的。
		if ( '' === $payment_title ) {
			$payment_title = $order->get_payment_method_title();
		}

		// 訂單已有一筆在等店家核對：別張卡的結果不覆寫它；授權成功的請店家一起核對。
		if ( self::holds_other_card( $order, $smseid ) ) {
			if ( 'A' === $classif && '1' === $response_id ) {
				\Moksafowo\Modules\Shared\Gateways\PaidOrder::another_payment( $order, 'SmilePay', (string) $order->get_transaction_id(), $smseid, Helper::is_sandbox() );
			} else {
				Helper::log( 'credit_roturl for another card on an order held for review — order not changed', [ 'order_id' => $order_id ] );
			}
			self::redirect_to_received( $order );
		}

		// 已付款的單又有另一張卡授權成功：結果無法驗證，只寫一次備註請店家核對。
		$paid_with = (string) ( $order->get_transaction_id() ?: $order->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO ) );
		if ( 'A' === $classif && '1' === $response_id && $order->is_paid() && '' !== $smseid && '' !== $paid_with && $paid_with !== $smseid ) {
			\Moksafowo\Modules\Shared\Gateways\PaidOrder::note_once(
				$order,
				'smilepay-card',
				sprintf(
					/* translators: %s: SmilePay tracking number */
					__( 'SmilePay reported another authorized card payment (tracking number %s) for this already paid order. SmilePay card results cannot be verified automatically, so the order was not changed. Check this order in the SmilePay back office, and cancel any extra authorization.', 'moksa-for-woocommerce' ),
					$smseid
				),
				Helper::is_sandbox()
			);
			self::redirect_to_received( $order );
		}

		// 店家取消或退款後，顧客重新整理同一頁、或又送來失敗結果，都不改訂單；另一張卡授權成功仍要轉保留請店家核對。
		$is_authorized = 'A' === $classif && '1' === $response_id;
		if ( ( ! $is_authorized || $smseid === (string) $order->get_transaction_id() ) && ! $order->is_paid()
			&& ! \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::applies( $order, 'SmilePay', '', $smseid, $is_authorized ? 'A' : 'failed' ) ) {
			self::redirect_to_received( $order );
		}

		if ( 'A' === $classif && '1' === $response_id ) {
			// 只有授權成功才記追蹤碼；回呼網址顧客看得到，已付款的單不再覆寫。
			if ( ! $order->is_paid() ) {
				$order->update_meta_data( Keys::SMILEPAY_PAY_SMILEPAY_NO, $smseid );
			}
			if ( ! $order->is_paid() && ! self::amount_matches( $order, $amount ) ) {
				Helper::log(
					'credit_roturl amount mismatch',
					[
						'order_id' => $order_id,
						'reported' => $amount,
					]
				);
				$order->add_order_note(
					sprintf(
					/* translators: 1: reported amount, 2: order total */
						__( 'SmilePay authorized %1$s, which does not match the order total of %2$s. Please contact the store.', 'moksa-for-woocommerce' ),
						$amount,
						(string) (int) ceil( (float) $order->get_total() )
					)
				);
				$order->update_status( 'failed' );
				$order->update_meta_data( Keys::SMILEPAY_PAY_INFO_HTML, esc_html__( 'There is a problem with the order total. Please contact the store or place the order again.', 'moksa-for-woocommerce' ) );
				$order->save();
				self::redirect_to_received( $order );
			}

			$info = sprintf(
				'<div><p>%1$s</p><p>%2$s</p><p>%3$s</p></div>',
				esc_html( sprintf( /* translators: %s: pay method */ __( 'Payment method: %s', 'moksa-for-woocommerce' ), $payment_title ) ),
				esc_html( sprintf( /* translators: %s: amount */ __( 'Authorized amount: %s', 'moksa-for-woocommerce' ), $amount ) ),
				esc_html( sprintf( /* translators: %s: datetime */ __( 'Transaction time: %s', 'moksa-for-woocommerce' ), trim( $date . ' ' . $time ) ) )
			);
			// 重新整理會重送同一結果；已付款的單不再覆寫交易資料。
			if ( ! $order->is_paid() ) {
				$order->update_meta_data( Keys::SMILEPAY_PAY_AMOUNT, $amount );
				$order->update_meta_data( Keys::SMILEPAY_PAY_INFO_HTML, $info );
				$order->update_meta_data( Keys::SMILEPAY_PAY_PAID_AT, trim( $date . ' ' . $time ) );
				$order->set_transaction_id( $smseid );
				// 信用卡回呼網址顧客看得到、Mid_smilepay 也算得出來，又沒有查單 API：一律轉保留請商家核對。
				$order->update_status(
					'on-hold',
					sprintf(
						/* translators: %s: pay method */
						__( 'SmilePay reported that the card payment (%s) was authorized. SmilePay card results cannot be verified automatically, so confirm the authorization in the SmilePay back office, then change the order to Processing.', 'moksa-for-woocommerce' ),
						$payment_title
					)
				);
			}
		} elseif ( $order->is_paid() ) {
			// 晚到的失敗通知不能把已付款的單打回失敗。
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::late_failure( $order, 'SmilePay', Helper::is_sandbox() );
			$order->add_order_note(
				sprintf(
					/* translators: %s: reason */
					__( 'SmilePay sent a failed-authorization notice for this already paid order. The order status was not changed; please check it in the SmilePay back office. Reason: %s', 'moksa-for-woocommerce' ),
					$err_desc
				)
			);
		} else {
			$info = sprintf(
				'<div><p>%1$s</p><p>%2$s</p></div>',
				esc_html( sprintf( /* translators: %s: pay method */ __( 'Payment method: %s', 'moksa-for-woocommerce' ), $payment_title ) ),
				esc_html( sprintf( /* translators: %s: reason */ __( 'Authorization failed: %s', 'moksa-for-woocommerce' ), $err_desc ) )
			);
			$order->update_meta_data( Keys::SMILEPAY_PAY_INFO_HTML, $info );
			$order->add_order_note(
				sprintf(
				/* translators: %s: reason */
					__( 'SmilePay could not authorize the card payment: %s', 'moksa-for-woocommerce' ),
					$err_desc
				)
			);
			$order->update_status( 'failed' );
		}

		$order->save();
		self::redirect_to_received( $order );
	}

	/** 轉保留請店家核對；有追蹤碼就記下這筆收過和實收金額，核對前又收到另一筆才會提醒。 */
	private static function hold_for_review( \WC_Order $order, string $smseid, float $amount, string $note ): void {
		if ( '' !== $smseid ) {
			\Moksafowo\Modules\Shared\Gateways\PaidOrder::hold_mismatch( $order, $smseid, $note, false, $amount );
			return;
		}
		$order->add_order_note( $note );
		$order->update_status( 'on-hold' );
	}

	/** 刷卡授權後轉保留的單沒有「已收款」標記，要看交易編號；店家核對過或退過款的不算。 */
	private static function holds_other_card( \WC_Order $order, string $smseid ): bool {
		$received = (string) $order->get_transaction_id();
		return \Moksafowo\Modules\Shared\Gateways\PaidOrder::holds_other_payment( $order, $smseid )
			|| ( $order->has_status( 'on-hold' ) && '' !== $received && $received !== $smseid && ! $order->get_date_paid() && ! $order->get_refunds() );
	}

	/** 依序驗：訂單專屬 key → 失敗次數上限 → Mid_smilepay（值很少，猜錯要計數）。$endpoints 是這個端點接受的 key 種類。 */
	private static function authentic( \WC_Order $order, array $req, string $smseid, string $mid_smilepay, array $endpoints ): bool {
		$order_id = $order->get_id();

		// 沒有 key 的單（例如舊的 ATM 單）只能用 Mid_smilepay 驗。
		$keyed = 'yes' === $order->get_meta( Keys::SMILEPAY_CALLBACK_KEYED );
		if ( $keyed ) {
			$key    = isset( $req['mfk'] ) ? sanitize_text_field( (string) $req['mfk'] ) : '';
			$key_ok = false;
			foreach ( $endpoints as $endpoint ) {
				if ( Helper::key_matches( $order, $key, $endpoint ) ) {
					$key_ok = true;
				}
			}
			if ( ! $key_ok ) {
				Helper::warn( 'roturl rejected — callback key missing or wrong', [ 'order_id' => $order_id ] );
				\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'SmilePay' );
				return false;
			}
		}

		// 全站鎖只管沒 key 的舊訂單，不能連帶擋掉已驗過 key 的通知。
		$fails       = (int) $order->get_meta( Keys::SMILEPAY_MID_FAILS );
		$site_locked = ! $keyed && (int) get_transient( self::SITE_FAILS ) >= self::MAX_SITE_FAILS;
		if ( $fails >= self::MAX_ORDER_FAILS || $site_locked ) {
			Helper::warn( 'roturl rejected — too many failed verifications', [ 'order_id' => $order_id ] );
			return false;
		}

		if ( self::verify_mid( $order, $smseid, $mid_smilepay ) || ( $keyed && self::verify_paid_amount( $order, $req, $smseid, $mid_smilepay, $endpoints ) ) ) {
			return true;
		}

		Helper::warn( 'roturl Mid_smilepay mismatch', [ 'order_id' => $order_id ] );
		\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'SmilePay' );
		if ( ! $keyed ) {
			set_transient( self::SITE_FAILS, (int) get_transient( self::SITE_FAILS ) + 1, HOUR_IN_SECONDS );
		}
		$order->update_meta_data( Keys::SMILEPAY_MID_FAILS, $fails + 1 );
		if ( $fails + 1 === self::MAX_ORDER_FAILS ) {
			$order->add_order_note( __( 'Several SmilePay payment notices for this order failed verification, so automatic payment confirmation has been stopped for it. Please check the payment in the SmilePay back office and update the order manually.', 'moksa-for-woocommerce' ) );
		}
		$order->save();
		return false;
	}

	private static function verify_mid( \WC_Order $order, string $smseid, string $mid_smilepay ): bool {
		$mid = Helper::mid();
		if ( '' === $mid ) {
			// 沒設參數碼就無法驗證來源，一律拒絕。
			Helper::warn( 'roturl rejected — merchant Mid (參數碼) not configured; cannot verify callback origin' );
			return false;
		}
		// 失敗通知的 Amount 是 0，金額以訂單為準。
		$expected = Helper::calc_mid_smilepay( $mid, (string) (int) ceil( (float) $order->get_total() ), $smseid );
		return hash_equals( $expected, $mid_smilepay );
	}

	/**
	 * 繳的金額和訂單不同時，驗證碼可能是照繳的金額算的。呼叫前要先驗過訂單專屬 key。
	 * 金額和訂單相同的不在這裡放行，所以通過的只會走「金額不符，轉保留」，不會付清。刷卡結果的網址顧客看得到，不適用。
	 */
	private static function verify_paid_amount( \WC_Order $order, array $req, string $smseid, string $mid_smilepay, array $endpoints ): bool {
		$amount = isset( $req['Amount'] ) ? sanitize_text_field( (string) $req['Amount'] ) : '';
		$mid    = Helper::mid();
		return [ 'roturl' ] === $endpoints && '' !== $mid && ctype_digit( $amount ) && (int) $amount > 0 && ! self::amount_matches( $order, $amount )
			&& hash_equals( Helper::calc_mid_smilepay( $mid, (string) (int) $amount, $smseid ), $mid_smilepay );
	}

	/** 同一個 Smseid 只能入帳到一張訂單。 */
	private static function smseid_used_elsewhere( \WC_Order $order, string $smseid ): bool {
		if ( '' === $smseid ) {
			return false;
		}
		$other = \Moksafowo\Order\Lookup::by_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO, $smseid );
		if ( null !== $other && $other !== $order->get_id() ) {
			Helper::log(
				'roturl rejected — Smseid already used by another order',
				[
					'order_id' => $order->get_id(),
					'other'    => $other,
				]
			);
			return true;
		}
		return false;
	}

	private static function order_uses_smilepay( \WC_Order $order ): bool {
		return 0 === strpos( (string) $order->get_payment_method(), 'moksafowo_smilepay_' );
	}

	private static function amount_matches( \WC_Order $order, string $amount ): bool {
		if ( ! ctype_digit( $amount ) ) {
			return false;
		}
		return (int) $amount === (int) ceil( (float) $order->get_total() );
	}

	private static function redirect_to_received( \WC_Order $order ): void {
		wp_safe_redirect( $order->get_checkout_order_received_url() );
		exit;
	}

	private static function die_ok(): void {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<Roturlstatus>' . esc_html( self::ROTURL_OK ) . '</Roturlstatus>';
		exit;
	}

	/** 訂單狀態不動，只留備註請商家到速買配後台核對。 */
	private static function reject_without_smseid( \WC_Order $order ): void {
		Helper::warn( 'roturl rejected — no Smseid', [ 'order_id' => $order->get_id() ] );
		if ( ! $order->is_paid() ) {
			$order->add_order_note( __( 'SmilePay sent a payment notice for this order without a tracking number, so it was not marked as paid. Please check the payment in the SmilePay back office.', 'moksa-for-woocommerce' ) );
		}
		self::die_status( __( 'No Smseid', 'moksa-for-woocommerce' ) );
	}

	private static function die_status( string $reason ): void {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<Roturlstatus>' . esc_html( $reason ) . '</Roturlstatus>';
		exit;
	}
}
