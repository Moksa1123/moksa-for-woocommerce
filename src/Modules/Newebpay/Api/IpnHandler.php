<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Api;

use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	public static function handle(): void {
		// Gateway IPN: no WP nonce possible (external server cannot send one).
		// Source authenticity verified via TradeSha (SHA256 + hash_equals, Helper::verify_trade_sha) on line ~28
		// before any decryption or state change. TradeInfo is AES-encrypted hex; sanitize_text_field is idempotent on hex.
		// Decoded payload is deep-sanitized via map_deep on line ~43 after decryption succeeds.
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
		if ( ! str_starts_with( (string) $order->get_payment_method(), 'moksafowo_newebpay' ) ) {
			Helper::warn( 'IPN rejected — order not paid via NewebPay', [ 'order_id' => $order_id ] );
			status_header( 400 );
			echo 'Payment method mismatch';
			exit;
		}

		$trade_no     = (string) ( $result['TradeNo'] ?? '' );
		$payment_type = (string) ( $result['PaymentType'] ?? '' );
		$pay_time     = (string) ( $result['PayTime'] ?? '' );
		$card4no      = (string) ( $result['Card4No'] ?? '' );
		$amt          = (int) ( $result['Amt'] ?? 0 );
		$check_code   = (string) ( $result['CheckCode'] ?? '' );

		// CheckCode 雙重驗證 (per NDNF 1.2.2 4.1.5) — 只有 SUCCESS + Result 帶 CheckCode 才驗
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

		// 已付款的單只接受成功通知；晚到的失敗或取號通知若照常處理，會覆蓋交易編號
		// （之後退款拿錯編號）並把訂單打回失敗或保留。
		if ( $order->is_paid() && 'SUCCESS' !== $status ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: status, 2: message */
					__( 'NewebPay sent a %1$s notice (%2$s) for this already paid order. The order was not changed.', 'moksa-for-woocommerce' ),
					$status,
					$message
				)
			);
			$order->save();
			echo '1|OK';
			exit;
		}

		// 已付款的單收到取號封包（沒有 PayTime，顧客瀏覽器拿得到可重送）或另一筆交易的成功通知：
		// 照常處理會把訂單打回保留、覆寫交易編號（退款會用錯那筆）。只留備註。
		$stored_trade = (string) $order->get_transaction_id();
		if ( $order->is_paid() && 'SUCCESS' === $status && '' !== $pay_time && '' !== $stored_trade && '' !== $trade_no && $stored_trade !== $trade_no ) {
			\Moksafowo\Modules\Shared\Gateways\PaidOrder::duplicate_payment( $order, 'NewebPay', $trade_no, Helper::is_sandbox() );
			echo '1|OK';
			exit;
		}
		if ( $order->is_paid() && ( '' === $pay_time || ( '' !== $stored_trade && '' !== $trade_no && $stored_trade !== $trade_no ) ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: status, 2: message */
					__( 'NewebPay sent a %1$s notice (%2$s) for this already paid order. The order was not changed.', 'moksa-for-woocommerce' ),
					$status,
					'' !== $trade_no ? $trade_no : $message
				)
			);
			$order->save();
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
		}

		self::write_extra_meta( $order, $payment_type, $result );
		self::maybe_write_shipping_store_meta( $order, $result );

		if ( 'SUCCESS' === $status && ! self::amount_matches( $order, $amt ) ) {
			// 待付款訂單被重新結帳改了金額，顧客卻在舊分頁用舊金額付款。
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: paid amount, 2: order total */
					__( 'NewebPay reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
					$amt,
					$order->get_total()
				)
			);
		} elseif ( 'SUCCESS' === $status && '' === $pay_time && 'CVSCOM' === $payment_type ) {
			// 超商取貨付款：通知只代表訂單成立、門市已選，錢是顧客取貨時才付（PayTime 規格上就是空的）。
			if ( $order->has_status( 'pending' ) ) {
				$order->update_status( 'processing', __( 'NewebPay store pickup order confirmed. The customer pays when collecting the parcel.', 'moksa-for-woocommerce' ) );
			}
		} elseif ( 'SUCCESS' === $status && '' === $pay_time ) {
			// 取號完成（4.2.3）也是 Status=SUCCESS，但沒有 PayTime；付款完成（4.2.2）才有。
			// 所以沒有 PayTime 的一律不當成已付款（同 RY 以 PayTime 判斷）。
			if ( 'on-hold' !== $order->get_status() ) {
				$order->update_status( 'on-hold', self::issued_note( $order, $payment_type ) );
			}
		} elseif ( 'SUCCESS' === $status && isset( $result['TradeStatus'] ) && '1' !== (string) $result['TradeStatus'] && ! $order->is_paid() ) {
			// 先買後付（AFTEE、OPPAY）：官方 NDNF-1.2.6 p.52「請務必以 TradeStatus 判斷」，
			// Status=SUCCESS 不代表已付款（0=未付款、1=付款成功、2=付款失敗）。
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
			// 重送的成功通知不再重複寫備註（已付款的單也不能掉進下面的失敗分支）。
			if ( ! $order->is_paid() && \Moksafowo\Modules\Shared\Gateways\PaidOrder::complete( $order, (string) $trade_no ) ) {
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

	/**
	 * CustomerURL：ATM／超商代碼／條碼／超商取貨付款取號後，藍新把顧客的瀏覽器 form post 回來（NDNF 4.2.3）。
	 * 取號結果只會送到這裡，NotifyURL 只通知付款結果。這裡的 SUCCESS 是「取號成功」不是付款成功，
	 * 所以只存繳費資訊並轉保留中，絕不標記已付款。
	 */
	public static function handle_customer(): void {
		// Browser form post from NewebPay: no WP nonce possible. Authenticity verified via TradeSha (hash_equals)
		// before decryption; the decoded payload is deep-sanitized right after.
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

		$order_id = Helper::resolve_order_id( $mtn );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || ! str_starts_with( (string) $order->get_payment_method(), 'moksafowo_newebpay' ) ) {
			Helper::log( 'CustomerURL order not found', [ 'mtn' => $mtn ] );
			wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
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

		if ( ! $order->is_paid() ) {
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

			// 留在待付款會被 WC「保留庫存逾時」自動取消，顧客照代碼繳的卻是已取消的單。
			// 已是保留中（顧客重新整理或按上一頁重送）就不再重複寫備註。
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

	/** 取號備註：列出跟顧客看到的同一份繳費資訊（帳號、代碼、期限），不寫內部狀態碼。 */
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

	/** ExpireDate 加上 ExpireTime（有給才加），顧客才知道當天幾點截止。 */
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
