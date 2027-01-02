<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Pchomepay\Api;

use Moksafowo\Order\Lookup;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	public static function handle(): void {
		// IP 白名單是第一道；第二道是下方回頭向支付連查單。
		$ip      = self::client_ip();
		$allowed = (array) apply_filters( 'moksafowo_pchomepay_notify_ips', [ Helper::NOTIFY_IP ] );
		if ( ! in_array( $ip, $allowed, true ) ) {
			Helper::warn( 'webhook rejected — IP not allowed', [ 'ip' => $ip ] );
			status_header( 403 );
			echo 'forbidden';
			exit;
		}

		// 匿名 webhook 帶不了 nonce；notify_message 是 JSON 原文，decode 後才逐欄 sanitize。
		$notify_type = sanitize_text_field( Input::post( 'notify_type' ) );
		$raw_message = Input::post( 'notify_message' );

		if ( '' === $notify_type || '' === $raw_message ) {
			Helper::log( 'webhook missing notify_type / notify_message' );
			status_header( 400 );
			echo 'bad request';
			exit;
		}

		$message = json_decode( $raw_message, true );
		if ( ! is_array( $message ) ) {
			Helper::log( 'webhook notify_message not JSON', [ 'notify_type' => $notify_type ] );
			status_header( 400 );
			echo 'bad request';
			exit;
		}

		$message = map_deep( $message, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );

		Helper::log(
			'webhook received',
			[
				'notify_type' => $notify_type,
				'message'     => $message,
			]
		);

		$pchome_order_id = (string) ( $message['order_id'] ?? '' );
		$order_id        = Helper::parse_order_id( $pchome_order_id );
		if ( ! $order_id ) {
			$order_id = Lookup::by_meta( Keys::PCHOMEPAY_ORDER_ID, $pchome_order_id );
		}
		if ( ! $order_id ) {
			Helper::log( 'webhook order not found', [ 'order_id' => $pchome_order_id ] );
			status_header( 404 );
			echo 'order not found';
			exit;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			status_header( 404 );
			echo 'order not loadable';
			exit;
		}

		// 通知沒有簽章：付款狀態一律回頭向支付連查單確認，查詢失敗回 503 讓它重送。
		$query = Helper::api_get_payment( $pchome_order_id );
		if ( empty( $query['ok'] ) ) {
			Helper::log( 'webhook reconfirm query failed — deferred', [ 'order_id' => $pchome_order_id ] );
			status_header( 503 );
			echo 'reconfirm failed, retry later';
			exit;
		}
		$authoritative = map_deep( (array) $query['data'], static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		$api_status    = (string) ( $authoritative['status'] ?? '' );

		// 只有 order_confirm 會入帳：查詢結果要是 S，且金額要跟訂單一致（沒有金額就不入帳）。
		if ( 'order_confirm' === $notify_type ) {
			$api_amount = (string) ( $authoritative['trade_amount'] ?? $authoritative['amount'] ?? '' );
			if ( 'S' !== $api_status || '' === $api_amount || (int) $api_amount !== (int) ceil( (float) $order->get_total() ) ) {
				Helper::log(
					'webhook order_confirm rejected — API status/amount mismatch',
					[
						'order_id'   => $pchome_order_id,
						'api_status' => $api_status,
						'api_amount' => $api_amount,
					]
				);
				status_header( 409 );
				echo 'status mismatch';
				exit;
			}
		}
		// 逾時／失敗通知不能打在已確認付款的訂單上。
		if ( in_array( $notify_type, [ 'order_expired', 'order_failed' ], true ) && 'S' === $api_status ) {
			Helper::warn( 'webhook expire/fail rejected — API says paid', [ 'order_id' => $pchome_order_id ] );
			status_header( 409 );
			echo 'status mismatch';
			exit;
		}

		$order = \Moksafowo\Modules\Shared\Gateways\PaidOrder::take_turn( $order );
		// 收過、之後退款的那筆又來通知（成功、逾期、失敗都算）：不動訂單。
		if ( \Moksafowo\Modules\Shared\Gateways\PaidOrder::is_closed( $order, $pchome_order_id ) ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo 'success';
			exit;
		}
		// 已收到一筆錢、等店家核對的單，別筆逾期、失敗或取號的通知不影響它。
		if ( in_array( $notify_type, [ 'order_expired', 'order_failed', 'order_audit' ], true ) && \Moksafowo\Modules\Shared\Gateways\PaidOrder::holds_other_payment( $order, $pchome_order_id ) ) {
			Helper::log( 'webhook for another unpaid trade on an order held for review — order not changed', [ 'order_id' => $order->get_id() ] );
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo 'success';
			exit;
		}
		// 已付款訂單收到舊嘗試的通知：只留備註，不改狀態也不覆寫交易資料。
		if ( $order->is_paid() && in_array( $notify_type, [ 'order_expired', 'order_failed', 'order_audit' ], true ) ) {
			if ( 'order_audit' !== $notify_type ) {
				\Moksafowo\Modules\Shared\Gateways\NoticeDigest::late_failure( $order, 'PChomePay', Helper::is_sandbox() );
			}
			// 同一則通知會重送，備註只寫一次。
			self::note_once(
				$order,
				'late:' . $notify_type . ':' . $pchome_order_id,
				sprintf(
					/* translators: 1: notice type, 2: raw notify type */
					__( 'PChomePay sent a “%1$s” notice (%2$s) for this already paid order. The order was not changed.', 'moksa-for-woocommerce' ),
					self::notify_label( $notify_type ),
					$notify_type
				)
			);
			$order->save();
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo 'success';
			exit;
		}

		if ( 'order_confirm' === $notify_type && \Moksafowo\Modules\Shared\Gateways\PaidOrder::second_payment( $order, 'PChomePay', $pchome_order_id, Helper::is_sandbox() ) ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo 'success';
			exit;
		}

		if ( in_array( $notify_type, [ 'order_expired', 'order_failed', 'order_audit' ], true )
			&& ! \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::applies( $order, 'PChomePay', \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::latest( $order, Keys::PCHOMEPAY_ORDER_ID ), $pchome_order_id, $notify_type ) ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo 'success';
			exit;
		}

		// 以查詢回應優先，通知內容只補沒回的欄位。
		$message = array_merge( $message, array_filter( $authoritative, static fn( $v ) => null !== $v && '' !== $v ) );

		// 顧客可能付的是前一次結帳的編號；退款用這個欄位，要指向真的付款那筆。
		if ( 'order_confirm' === $notify_type ) {
			$order->update_meta_data( Keys::PCHOMEPAY_ORDER_ID, $pchome_order_id );
		}
		self::write_common_meta( $order, $message );
		self::apply_notify( $order, $notify_type, $message );
		$order->save();

		\Moksafowo\Modules\Shared\Email\PaymentInfoEmailDispatcher::maybe_dispatch( $order );

		// 3 秒內回純文字 success。
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'success';
		exit;
	}

	private static function apply_notify( \WC_Order $order, string $notify_type, array $message ): void {
		switch ( $notify_type ) {
			case 'order_confirm':
				// 重送的成功通知不再重複寫備註。
				if ( ! $order->is_paid() && \Moksafowo\Modules\Shared\Gateways\PaidOrder::complete( $order, (string) ( $message['order_id'] ?? '' ) ) ) {
					$order->add_order_note(
						sprintf(
						/* translators: 1: pay type, 2: amount */
							__( 'PChomePay payment completed — %1$s (NT$%2$s)', 'moksa-for-woocommerce' ),
							self::pay_type_label( (string) ( $message['pay_type'] ?? '' ) ),
							(string) ( $message['trade_amount'] ?? $message['amount'] ?? '' )
						)
					);
				}
				break;

			case 'order_audit':
				// 已取號或選好門市，還沒付款。
				$order->update_status(
					'on-hold',
					sprintf(
					/* translators: %s: pay type */
						__( 'PChomePay issued the %s payment details and is waiting for the customer to pay.', 'moksa-for-woocommerce' ),
						self::pay_type_label( (string) ( $message['pay_type'] ?? '' ) )
					)
				);
				break;

			case 'order_expired':
				$order->update_status( 'cancelled', __( 'The PChomePay order expired without being paid.', 'moksa-for-woocommerce' ) );
				break;

			case 'order_failed':
				$order->update_status(
					'failed',
					sprintf(
					/* translators: %s: status code */
						__( 'The PChomePay payment failed (status code %s).', 'moksa-for-woocommerce' ),
						(string) ( $message['status_code'] ?? '' )
					)
				);
				break;

			case 'refund_success':
				self::note_once(
					$order,
					'refunded:' . (string) ( $message['refund_id'] ?? '' ),
					sprintf(
					/* translators: 1: refund id, 2: amount */
						__( 'PChomePay refunded NT$%2$s — refund number %1$s', 'moksa-for-woocommerce' ),
						(string) ( $message['refund_id'] ?? '' ),
						(string) ( $message['trade_amount'] ?? $message['refund_amount'] ?? '' )
					)
				);
				break;

			case 'seller_dispatched':
			case 'pickup_shipped':
			case 'return_shipped':
				$order->update_meta_data( Keys::PCHOMEPAY_LOGISTIC_STATUS, $notify_type );
				$order->add_order_note(
					sprintf(
					/* translators: %s: logistic stage */
						__( 'PChomePay shipping status update: %s', 'moksa-for-woocommerce' ),
						self::logistic_label( $notify_type )
					)
				);
				break;

			default:
				$order->add_order_note(
					sprintf(
					/* translators: %s: notify type */
						__( 'PChomePay notification: %s', 'moksa-for-woocommerce' ),
						$notify_type
					)
				);
		}
	}

	/** 支付連會重送同一則通知，同一個 $key 只寫一次備註。 */
	private static function note_once( \WC_Order $order, string $key, string $note ): void {
		$noted = array_filter( explode( ',', (string) $order->get_meta( Keys::PCHOMEPAY_NOTED ) ) );
		if ( in_array( $key, $noted, true ) ) {
			return;
		}
		$noted[] = $key;
		$order->update_meta_data( Keys::PCHOMEPAY_NOTED, implode( ',', array_slice( $noted, -20 ) ) );
		$order->add_order_note( $note );
	}

	private static function notify_label( string $notify_type ): string {
		return [
			'order_expired' => __( 'Payment deadline passed', 'moksa-for-woocommerce' ),
			'order_failed'  => __( 'Payment failed', 'moksa-for-woocommerce' ),
			'order_audit'   => __( 'Payment details issued', 'moksa-for-woocommerce' ),
		][ $notify_type ] ?? $notify_type;
	}

	private static function write_common_meta( \WC_Order $order, array $message ): void {
		$map = [
			'pay_type'        => Keys::PCHOMEPAY_PAY_TYPE,
			'status'          => Keys::PCHOMEPAY_STATUS,
			'status_code'     => Keys::PCHOMEPAY_STATUS_CODE,
			'trade_amount'    => Keys::PCHOMEPAY_TRADE_AMOUNT,
			'platform_amount' => Keys::PCHOMEPAY_PLATFORM_AMOUNT,
			'pp_fee'          => Keys::PCHOMEPAY_PP_FEE,
			'pay_date'        => Keys::PCHOMEPAY_PAY_DATE,
		];
		foreach ( $map as $field => $key ) {
			if ( isset( $message[ $field ] ) && '' !== (string) $message[ $field ] ) {
				$order->update_meta_data( $key, (string) $message[ $field ] );
			}
		}

		$info = isset( $message['payment_info'] ) && is_array( $message['payment_info'] )
			? $message['payment_info']
			: $message;

		// 規格欄位是 card_last_number；另兩個給舊格式。
		$card_last4 = (string) ( $info['card_last_number'] ?? $info['card_last_no'] ?? $info['card_last4'] ?? '' );
		if ( '' !== $card_last4 ) {
			$order->update_meta_data( Keys::PCHOMEPAY_CARD_LAST4, $card_last4 );
		}
		if ( isset( $info['installment'] ) && '' !== (string) $info['installment'] ) {
			$order->update_meta_data( Keys::PCHOMEPAY_INSTALLMENT, (string) $info['installment'] );
		}
		if ( isset( $info['virtual_account'] ) ) {
			$order->update_meta_data( Keys::PCHOMEPAY_VIRTUAL_ACCOUNT, (string) $info['virtual_account'] );
		}
		// 通知用 bank_code，同步 API 回應用 bank_id。
		if ( isset( $info['bank_id'] ) || isset( $info['atm_bank'] ) || isset( $info['bank_code'] ) ) {
			$order->update_meta_data( Keys::PCHOMEPAY_BANK_CODE, (string) ( $info['bank_id'] ?? $info['atm_bank'] ?? $info['bank_code'] ) );
		}
		if ( isset( $info['expire_date'] ) && '' !== (string) $info['expire_date'] ) {
			$order->update_meta_data( Keys::PCHOMEPAY_EXPIRE_DATE, (string) $info['expire_date'] );
		}
		if ( isset( $info['pincode'] ) ) {
			$order->update_meta_data( Keys::PCHOMEPAY_PINCODE, (string) $info['pincode'] );
		}
		foreach ( [
			'barcode1' => Keys::PCHOMEPAY_BARCODE_1,
			'barcode2' => Keys::PCHOMEPAY_BARCODE_2,
			'barcode3' => Keys::PCHOMEPAY_BARCODE_3,
		] as $f => $k ) {
			if ( isset( $info[ $f ] ) ) {
				$order->update_meta_data( $k, (string) $info[ $f ] );
			}
		}
		if ( isset( $info['store_id'] ) ) {
			$order->update_meta_data( Keys::PCHOMEPAY_LOGISTIC_ID, (string) $info['store_id'] );
		}
	}

	private static function client_ip(): string {
		// 支付連直連不經 proxy，不信任 X-Forwarded-For。
		return isset( $_SERVER['REMOTE_ADDR'] ) ? (string) sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	public static function pay_type_label( string $type ): string {
		return \Moksafowo\Modules\Pchomepay\PaymentTypeCatalog::label( $type, $type );
	}

	private static function logistic_label( string $notify_type ): string {
		return \Moksafowo\Modules\Pchomepay\PaymentTypeCatalog::logistic_label( $notify_type, $notify_type );
	}
}
