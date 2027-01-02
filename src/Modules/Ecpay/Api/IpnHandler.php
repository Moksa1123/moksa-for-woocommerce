<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ecpay\Api;

use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	public static function handle(): void {
		// 先驗 CheckMacValue 才讀欄位、動訂單；要讀原始請求簽章才一致，驗過再逐欄清理。
		$raw = Input::all_post();

		if ( empty( $raw ) ) {
			status_header( 400 );
			echo 'Empty';
			exit;
		}

		if ( ! Helper::verify_check_mac_value( $raw ) ) {
			Helper::warn( 'IPN CheckMacValue mismatch — rejected' );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'ECPay' );
			status_header( 400 );
			echo 'CheckMacValue mismatch';
			exit;
		}

		$posted = array_map(
			static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v,
			$raw
		);

		Helper::log( 'IPN received', [ 'data' => $posted ] );

		$merchant_trade_no = isset( $posted['MerchantTradeNo'] ) ? wc_clean( wp_unslash( $posted['MerchantTradeNo'] ) ) : '';
		$order_id          = Helper::parse_order_id_from_merchant_trade_no( $merchant_trade_no );

		if ( ! $order_id ) {
			Helper::log( 'IPN order_id not found', [ 'merchant_trade_no' => $merchant_trade_no ] );
			status_header( 404 );
			echo 'Order not found';
			exit;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			status_header( 404 );
			echo 'Order not loadable';
			exit;
		}
		$is_ecpay = str_starts_with( (string) $order->get_payment_method(), 'moksafowo_ecpay' );
		$is_sent  = Helper::order_sent_mtn( $order, $merchant_trade_no );
		// 顧客換了付款方式，又在先前開的綠界頁付款：錢已經收到，通知店家核對。
		if ( ! $is_ecpay && $is_sent && 1 === (int) ( $posted['RtnCode'] ?? 0 ) && '1' !== (string) ( $posted['SimulatePaid'] ?? '0' ) ) {
			PaidOrder::other_method_payment( $order, 'ECPay', (string) ( $posted['TradeNo'] ?? '' ), Helper::is_sandbox() );
			echo '1|OK';
			exit;
		}
		// 只處理綠界付款的訂單：沙箱金鑰公開，不擋就能把其他付款方式的單標成已付款。
		if ( ! $is_ecpay || ! $is_sent ) {
			Helper::warn( 'IPN rejected — order not paid via ECPay', [ 'order_id' => $order_id ] );
			status_header( 400 );
			echo 'Payment method mismatch';
			exit;
		}

		// 同一張單的通知可能同時到，排隊並重讀訂單。
		$order = PaidOrder::take_turn( $order );

		$rtn_code     = (int) ( $posted['RtnCode'] ?? 0 );
		$payment_type = (string) ( $posted['PaymentType'] ?? '' );
		$trade_no     = (string) ( $posted['TradeNo'] ?? '' );

		// 收過錢、多半已退款的那筆，通知再來不改訂單。
		if ( PaidOrder::is_closed( $order, $trade_no ) ) {
			Helper::log( 'IPN for a trade this order received earlier — order not changed', [ 'order_id' => $order->get_id() ] );
			echo '1|OK';
			exit;
		}

		// 取消後已收到一筆錢、等店家核對的單，別筆沒付成的通知不影響它。
		if ( 1 !== $rtn_code && PaidOrder::holds_other_payment( $order, $trade_no ) ) {
			Helper::log( 'IPN for another unpaid trade on an order held for review — order not changed', [ 'order_id' => $order->get_id() ] );
			echo '1|OK';
			exit;
		}

		// 已付款的單只接受付款成功通知，免得交易編號被覆蓋。
		if ( $order->is_paid() && 1 !== $rtn_code ) {
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::late_failure( $order, 'ECPay', Helper::is_sandbox() );
			$order->add_order_note(
				sprintf(
					/* translators: 1: rtn message, 2: rtn code */
					__( 'ECPay sent a notice (%1$s, status code %2$s) for this already paid order. The order was not changed.', 'moksa-for-woocommerce' ),
					wc_clean( wp_unslash( (string) ( $posted['RtnMsg'] ?? '' ) ) ),
					(string) $rtn_code
				)
			);
			$order->save();
			echo '1|OK';
			exit;
		}

		// SimulatePaid=1 是模擬付款、沒真的收款：正式環境只留備註，測試模式由 PaidOrder::complete 轉保留。
		if ( 1 === $rtn_code && '1' === (string) ( $posted['SimulatePaid'] ?? '0' ) && ! Helper::is_sandbox() ) {
			$order->add_order_note( __( 'ECPay sent a simulated payment notice from its merchant dashboard. No money was received, so the order was not marked as paid.', 'moksa-for-woocommerce' ) );
			$order->save();
			echo '1|OK';
			exit;
		}

		// 已付款又收到另一筆交易付款成功：可能扣兩次，不覆寫交易編號，通知站長。
		if ( 1 === $rtn_code && PaidOrder::second_payment( $order, 'ECPay', $trade_no, Helper::is_sandbox() ) ) {
			echo '1|OK';
			exit;
		}
		$stored_trade = (string) $order->get_meta( Keys::ECPAY_TRADE_NO );
		if ( $order->is_paid() && 1 === $rtn_code && '' !== $stored_trade && '' !== $trade_no && $stored_trade !== $trade_no ) {
			PaidOrder::duplicate_payment( $order, 'ECPay', $trade_no, Helper::is_sandbox() );
			echo '1|OK';
			exit;
		}

		if ( 1 !== $rtn_code && ! $order->is_paid() && ! \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::applies( $order, 'ECPay', \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::latest( $order, Keys::ECPAY_MERCHANT_TRADE_NO ), $merchant_trade_no, (string) $rtn_code ) ) {
			echo '1|OK';
			exit;
		}

		$order->update_meta_data( Keys::ECPAY_TRADE_NO, $trade_no );
		$order->update_meta_data( Keys::ECPAY_MERCHANT_TRADE_NO, $merchant_trade_no );
		$order->update_meta_data( Keys::ECPAY_PAYMENT_TYPE, $payment_type );
		$order->update_meta_data( Keys::ECPAY_RTN_CODE, (string) $rtn_code );

		if ( ! empty( $posted['PaymentDate'] ) ) {
			$order->update_meta_data( Keys::ECPAY_PAYMENT_DATE, (string) $posted['PaymentDate'] );
		}
		if ( ! empty( $posted['card4no'] ) ) {
			$order->update_meta_data( Keys::ECPAY_CARD_LAST4, (string) $posted['card4no'] );
		}

		if ( in_array( $rtn_code, [ 1, 2, 10100073 ], true ) ) {
			if ( 1 === $rtn_code ) {
				$paid_amt = (int) ( $posted['TradeAmt'] ?? 0 );
				$total    = (float) $order->get_total();
				if ( ! $order->is_paid() && $paid_amt !== (int) round( $total ) && $paid_amt !== (int) ceil( $total ) ) {
					// 重新結帳改了金額，顧客卻在舊分頁用舊金額付款。
					PaidOrder::hold_mismatch(
						$order,
						(string) $trade_no,
						sprintf(
							/* translators: 1: paid amount, 2: order total */
							__( 'ECPay reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
							$paid_amt,
							$order->get_total()
						),
						Helper::is_sandbox(),
						(float) $paid_amt
					);
				} elseif ( ! $order->is_paid() && PaidOrder::complete( $order, (string) $trade_no, Helper::is_sandbox() ) ) {
					$order->add_order_note(
						sprintf(
						/* translators: %s: 中文化的付款方式名稱 */
							__( 'Payment method: %s', 'moksa-for-woocommerce' ),
							self::payment_type_label( (string) $payment_type )
						)
					);
				}
			} else {
				self::store_payment_info( $order, $posted );
				$note = sprintf(
					/* translators: 1: 中文化的付款方式名稱, 2: rtn code */
					__( 'ECPay issued a payment code (%1$s, awaiting payment. Status code %2$s)', 'moksa-for-woocommerce' ),
					self::payment_type_label( (string) $payment_type ),
					(string) $rtn_code
				);
				// 取號成功轉 on-hold；留在 pending 會被保留庫存逾時自動取消。
				if ( ! $order->is_paid() && 'on-hold' !== $order->get_status() ) {
					$order->update_status( 'on-hold', $note );
				} else {
					$order->add_order_note( $note );
				}
			}
		} elseif ( 10300066 === $rtn_code ) {
			// 10300066＝付款結果待確認：不可出貨也不標失敗，之後綠界會再通知。
			$note = __( 'ECPay is still confirming this payment (status code 10300066). Do not ship yet; the order will update when ECPay sends the final result.', 'moksa-for-woocommerce' );
			if ( ! $order->is_paid() && 'on-hold' !== $order->get_status() ) {
				$order->update_status( 'on-hold', $note );
			} else {
				$order->add_order_note( $note );
			}
		} else {
			$msg  = $posted['RtnMsg'] ?? '';
			$note = sprintf(
				/* translators: 1: rtn message, 2: rtn code */
				__( 'ECPay payment failed: %1$s (status code %2$s)', 'moksa-for-woocommerce' ),
				wc_clean( wp_unslash( (string) $msg ) ),
				(string) $rtn_code
			);
			if ( ! $order->is_paid() ) {
				$order->update_status( 'failed', $note );
			} else {
				$order->add_order_note( $note );
			}
		}

		$order->save();

		if ( in_array( $rtn_code, [ 2, 10100073 ], true ) && ! $order->get_meta( Keys::PAYMENT_INFO_EMAIL_SENT ) ) {
			$order->update_meta_data( Keys::PAYMENT_INFO_EMAIL_SENT, '1' );
			$order->save();
			do_action( 'moksafowo_payment_info_email', $order->get_id() );
		}

		echo '1|OK';
		exit;
	}


	private static function store_payment_info( \WC_Order $order, array $posted ): void {
		$get = static fn( string $k ): string => isset( $posted[ $k ] ) ? wc_clean( wp_unslash( (string) $posted[ $k ] ) ) : '';

		if ( '' !== $get( 'vAccount' ) ) {
			$order->update_meta_data( Keys::ECPAY_ATM_BANK_CODE, $get( 'BankCode' ) );
			$order->update_meta_data( Keys::ECPAY_ATM_V_ACCOUNT, $get( 'vAccount' ) );
			$order->update_meta_data( Keys::ECPAY_ATM_EXPIRE_DATE, $get( 'ExpireDate' ) );
		}
		if ( '' !== $get( 'PaymentNo' ) ) {
			$order->update_meta_data( Keys::ECPAY_CVS_PAYMENT_NO, $get( 'PaymentNo' ) );
			$order->update_meta_data( Keys::ECPAY_CVS_EXPIRE_DATE, $get( 'ExpireDate' ) );
		}
		if ( '' !== $get( 'Barcode1' ) ) {
			$order->update_meta_data( Keys::ECPAY_BARCODE_1, $get( 'Barcode1' ) );
			$order->update_meta_data( Keys::ECPAY_BARCODE_2, $get( 'Barcode2' ) );
			$order->update_meta_data( Keys::ECPAY_BARCODE_3, $get( 'Barcode3' ) );
			$order->update_meta_data( Keys::ECPAY_BARCODE_EXPIRE_DATE, $get( 'ExpireDate' ) );
		}
	}

	private static function payment_type_label( string $raw ): string {
		return \Moksafowo\Modules\Ecpay\PaymentTypeCatalog::label( $raw, $raw );
	}
}
