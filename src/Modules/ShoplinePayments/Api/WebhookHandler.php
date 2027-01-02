<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\ShoplinePayments\Api;

use Moksafowo\Http\Response;
use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\UnpaidNotice;
use Moksafowo\Modules\Shared\Gateways\TradeLog;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class WebhookHandler {

	private const REPLAY_WINDOW_MS = 300000; // 5 min; per SLP webhook spec.

	private const KNOWN_API_VERSIONS = [ 'V1', 'V1.0', 'V1.1', 'V1.2' ];

	public static function handle(): void {
		// Signature must be computed over raw bytes before any parsing (SLP spec).
		$raw_body = file_get_contents( 'php://input' );
		if ( ! is_string( $raw_body ) || '' === $raw_body ) {
			Helper::log( 'webhook empty body' );
			self::reply( 400, 'empty' );
		}

		$sign        = self::header( 'sign' );
		$timestamp   = self::header( 'timestamp' );
		$api_version = self::header( 'apiVersion' );

		if ( '' === $sign || '' === $timestamp ) {
			Helper::log( 'webhook missing sign / timestamp header' );
			self::reply( 400, 'missing headers' );
		}

		if ( ! self::verify_signature( $timestamp, $raw_body, $sign ) ) {
			Helper::warn( 'webhook signature mismatch — rejected' );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'Shopline Payments' );
			self::reply( 401, 'invalid signature' );
		}

		if ( ! self::within_replay_window( $timestamp ) ) {
			Helper::warn( 'webhook replay window exceeded — rejected', [ 'timestamp' => $timestamp ] );
			self::reply( 401, 'stale timestamp' );
		}

		$event = json_decode( $raw_body, true );
		if ( ! is_array( $event ) ) {
			Helper::log( 'webhook body not JSON' );
			self::reply( 400, 'bad request' );
		}

		$event = map_deep( $event, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );

		$event_id = (string) ( $event['id'] ?? '' );
		$type     = (string) ( $event['type'] ?? '' );
		$data     = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : [];

		if ( '' !== $api_version && ! in_array( $api_version, self::KNOWN_API_VERSIONS, true ) ) {
			Helper::log(
				'webhook unknown apiVersion — acknowledged without processing',
				[
					'api_version' => $api_version,
					'type'        => $type,
				]
			);
			self::reply( 200, 'ok' );
		}

		Helper::log(
			'webhook received',
			[
				'id'          => $event_id,
				'type'        => $type,
				'api_version' => $api_version,
			]
		);

		$order = self::resolve_order( $data );
		if ( ! $order instanceof \WC_Order ) {
			Helper::log(
				'webhook order not found',
				[
					'id'   => $event_id,
					'type' => $type,
				]
			);
				self::reply( 200, 'order not found' );
		}

		// 換卡交易的 referenceOrderId 是訂閱，不能當訂單入帳。
		if ( Subscriptions::is_changing_payment_method( $order ) ) {
			if ( '' === $event_id || ! self::is_duplicate( $order, $event_id ) ) {
				self::handle_change( $order, $type, $data );
				if ( '' !== $event_id ) {
					self::mark_processed( $order, $event_id );
				}
				$order->save();
			}
			self::reply( 200, 'ok' );
		}

		// 同一張單的通知可能同時到，排隊並重讀訂單。
		$order = PaidOrder::take_turn( $order );

		$is_success = in_array( $type, [ 'trade.succeeded', 'session.succeeded' ], true );
		$trade_id   = (string) ( self::first_payment_detail( $data )['tradeOrderId'] ?? $data['tradeOrderId'] ?? '' );
		if ( ! self::uses_shopline( $order ) && ! str_starts_with( $type, 'trade.refund.' ) ) {
			// 顧客換了付款方式：付款成功才通知店家核對，失敗或過期不影響現在的付款方式。
			// 要在重複事件之前判斷：換付款方式之前處理過的事件再來，也要提醒；同一筆只提醒一次。
			if ( $is_success ) {
				PaidOrder::other_method_payment( $order, 'Shopline Payments', $trade_id, Helper::is_sandbox() );
			}
			self::reply( 200, 'ok' );
		}

		if ( '' !== $event_id && self::is_duplicate( $order, $event_id ) ) {
			Helper::log(
				'webhook duplicate event — skipped',
				[
					'id'   => $event_id,
					'type' => $type,
				]
			);
			self::reply( 200, 'duplicate' );
		}

		if ( ! str_starts_with( $type, 'trade.refund.' ) && PaidOrder::is_closed( $order, $trade_id ) ) {
			// 收過錢、多半已退款的那筆，通知再來不改訂單。
			Helper::log( 'webhook for a trade this order received earlier — order not changed', [ 'order_id' => $order->get_id() ] );
		} elseif ( $order->is_paid() && in_array( $type, [ 'trade.failed', 'trade.expired', 'session.expired', 'session.created' ], true ) ) {
			// 已付款訂單收到另一筆的失敗通知只留備註：照常處理會覆寫 tradeOrderId，退款就打到錯的交易。
			if ( 'session.created' !== $type ) {
				\Moksafowo\Modules\Shared\Gateways\NoticeDigest::late_failure( $order, 'Shopline Payments', Helper::is_sandbox() );
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: notice type, 2: raw event type */
					__( 'Shopline Payments sent a “%1$s” notice (%2$s) for this already paid order. The order was not changed.', 'moksa-for-woocommerce' ),
					[
						'trade.failed'    => __( 'Payment failed', 'moksa-for-woocommerce' ),
						'trade.expired'   => __( 'Expired', 'moksa-for-woocommerce' ),
						'session.expired' => __( 'Expired', 'moksa-for-woocommerce' ),
						'session.created' => __( 'Payment page created', 'moksa-for-woocommerce' ),
					][ $type ] ?? $type,
					$type
				)
			);
		} elseif ( ! $is_success && ! str_starts_with( $type, 'trade.refund.' ) && PaidOrder::holds_other_payment( $order, $trade_id ) ) {
			// 取消後已收到一筆錢、等店家核對的單，別筆沒付成的通知不影響它。
			Helper::log( 'webhook for another unpaid trade on an order held for review — order not changed', [ 'order_id' => $order->get_id() ] );
		} elseif ( ! $is_success && ! str_starts_with( $type, 'trade.refund.' ) && ! $order->is_paid() && ! self::unpaid_event_applies( $order, $type, $data ) ) {
			Helper::log( 'webhook for an earlier attempt or a closed order — order not changed', [ 'order_id' => $order->get_id() ] );
		} elseif ( $is_success && self::is_other_trade( $order, $trade_id ) ) {
			// 已付款又收到另一筆成功：不覆寫原交易（退款要打原交易），通知店家。
			PaidOrder::duplicate_payment( $order, 'Shopline Payments', $trade_id, Helper::is_sandbox() );
		} else {
			$late = $is_success && self::is_late_payment( $order, $trade_id, $data );
			self::write_meta( $order, $data );
			self::dispatch( $order, $type, $data );
			$paid = $late ? self::paid_amount( $data ) : 0;
			if ( $paid > 0 && $paid !== (int) round( (float) $order->get_total() * 100 ) ) {
				PaidOrder::amount_mismatch( $order, 'Shopline Payments', $trade_id, (int) round( $paid / 100 ) );
			}
		}

		if ( '' !== $event_id ) {
			self::mark_processed( $order, $event_id );
		}
		$order->save();

		self::reply( 200, 'ok' );
	}

	/** 沒付成的事件只有目前這次付款的才改訂單；有單號用單號比，沒有才比 session。 */
	private static function unpaid_event_applies( \WC_Order $order, string $type, array $data ): bool {
		$sent    = (string) ( $data['referenceId'] ?? $data['referenceOrderId'] ?? '' );
		$current = (string) $order->get_meta( Keys::SLP_REFERENCE_ID );
		if ( '' === $sent || '' === $current ) {
			$sent    = (string) ( $data['sessionId'] ?? '' );
			$current = (string) $order->get_meta( Keys::SLP_SESSION_ID );
		}
		if ( ! in_array( $type, [ 'trade.failed', 'trade.expired', 'session.expired' ], true ) ) {
			// 其他事件不改狀態，舊的不覆寫交易資料就好。
			return ! UnpaidNotice::is_earlier( $current, $sent );
		}
		return UnpaidNotice::applies( $order, 'Shopline Payments', $current, $sent, $type );
	}

	private static function verify_signature( string $timestamp, string $raw_body, string $sign ): bool {
		$sign_key = Helper::sign_key();
		if ( '' === $sign_key || '' === $sign ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $sign_key );
		return hash_equals( $expected, strtolower( trim( $sign ) ) );
	}

	private static function within_replay_window( string $timestamp ): bool {
		if ( ! ctype_digit( $timestamp ) ) {
			return false;
		}
		$ts_ms  = (int) $timestamp;
		$now_ms = (int) round( microtime( true ) * 1000 );
		return abs( $now_ms - $ts_ms ) < self::REPLAY_WINDOW_MS;
	}

	private static function resolve_order( array $data ): ?\WC_Order {
		$reference_id = (string) ( $data['referenceId'] ?? $data['referenceOrderId'] ?? '' );
		if ( '' !== $reference_id ) {
			$id = Helper::parse_order_id( $reference_id );
			if ( $id ) {
				$order = wc_get_order( $id );
				if ( $order instanceof \WC_Order && self::was_sent( $order, $reference_id ) ) {
					return $order;
				}
			}
			$found = \Moksafowo\Order\Lookup::orders(
				[
					'limit'                            => 1,
					'return'                           => 'ids',
					\Moksafowo\Order\Lookup::QUERY_VAR => [
						'key'   => Keys::SLP_REFERENCE_ID,
						'value' => $reference_id,
					],
				]
			);
			if ( ! empty( $found ) ) {
				$order = wc_get_order( (int) $found[0] );
				if ( $order instanceof \WC_Order ) {
					return $order;
				}
			}
		}

		$lookup_fields = [
			'sessionId'    => Keys::SLP_SESSION_ID,
			'tradeOrderId' => Keys::SLP_TRADE_ORDER_ID,
		];
		foreach ( $lookup_fields as $field => $meta_key ) {
			$value = (string) ( $data[ $field ] ?? '' );
			if ( '' === $value ) {
				continue;
			}
			$found = \Moksafowo\Order\Lookup::orders(
				[
					'limit'                            => 1,
					'return'                           => 'ids',
					\Moksafowo\Order\Lookup::QUERY_VAR => [
						'key'   => $meta_key,
						'value' => $value,
					],
				]
			);
			if ( ! empty( $found ) ) {
				$order = wc_get_order( (int) $found[0] );
				if ( $order instanceof \WC_Order ) {
					return $order;
				}
			}
		}
		return null;
	}

	/** 解析出的編號可能是共用帳號的別站訂單，要確認這張單真的送過。 */
	private static function was_sent( \WC_Order $order, string $reference_id ): bool {
		$changes = $order->get_meta( Keys::SLP_CHANGE_REFS );
		if ( Helper::order_sent_reference( $order, $reference_id ) || Helper::order_sent_refund( $order, $reference_id ) || ( is_array( $changes ) && in_array( $reference_id, $changes, true ) ) ) {
			return true;
		}
		// 沒有編號清單的舊訂單只記得最後一次送出的編號，仍用 Shopline 付款才採用。
		return ! is_array( $order->get_meta( Keys::SLP_SENT_REFS ) )
			&& '' !== (string) $order->get_meta( Keys::SLP_REFERENCE_ID )
			&& self::uses_shopline( $order );
	}

	/** 只認這個訂閱送出過的 referenceOrderId、成功的 CardBind；寫入新憑證後才切到 SLP。 */
	private static function handle_change( \WC_Order $subscription, string $type, array $data ): void {
		$ref  = (string) ( $data['referenceId'] ?? $data['referenceOrderId'] ?? '' );
		$sent = $subscription->get_meta( Keys::SLP_CHANGE_REFS );
		if ( '' === $ref || ! is_array( $sent ) || ! in_array( $ref, $sent, true ) ) {
			Helper::warn( 'card change webhook for a reference this subscription did not send — ignored', [ 'subscription_id' => $subscription->get_id() ] );
			return;
		}
		if ( ! in_array( $type, [ 'trade.failed', 'trade.succeeded' ], true ) ) {
			return;
		}
		// 同一筆事件可能同時重送兩次。
		$lock = 'slp-change-' . $subscription->get_id();
		if ( ! Subscriptions::lock( $lock, 60, true ) ) {
			return;
		}
		try {
			$subscription = wc_get_order( $subscription->get_id() );
			if ( $subscription instanceof \WC_Order ) {
				self::apply_change( $subscription, $ref, $type, $data );
			}
		} finally {
			Subscriptions::unlock( $lock );
		}
	}

	private static function apply_change( \WC_Order $subscription, string $ref, string $type, array $data ): void {
		$done = $subscription->get_meta( Keys::SLP_CHANGE_DONE );
		$done = is_array( $done ) ? $done : [];
		if ( in_array( $ref, $done, true ) ) {
			return;
		}
		$done[] = $ref;
		$subscription->update_meta_data( Keys::SLP_CHANGE_DONE, array_slice( $done, -20 ) );
		$subscription->delete_meta_data( Keys::SLP_CHANGE_UNTIL );
		$subscription->save();

		if ( 'trade.failed' === $type ) {
			$subscription->add_order_note( __( 'The customer tried to change the card, but Shopline Payments could not check the new card. The subscription still uses the current payment method.', 'moksa-for-woocommerce' ) );
			return;
		}
		if ( $subscription->has_status( [ 'cancelled', 'expired', 'pending-cancel', 'trash' ] ) ) {
			$subscription->add_order_note( __( 'A card change finished after this subscription ended, so the card was not saved.', 'moksa-for-woocommerce' ) );
			return;
		}

		$payment       = is_array( $data['payment'] ?? null ) ? $data['payment'] : [];
		$card          = is_array( $payment['creditCard'] ?? null ) ? $payment['creditCard'] : [];
		$customer_id   = (string) ( $data['order']['customer']['customerId'] ?? $data['customer']['customerId'] ?? $payment['paymentCustomerId'] ?? '' );
		$instrument_id = (string) ( $payment['paymentInstrument']['paymentInstrumentId'] ?? '' );
		if ( ! self::is_card_bind( $data ) || '' === $customer_id || '' === $instrument_id ) {
			$subscription->add_order_note( __( 'Shopline Payments reported a card change without the saved card details, so the subscription still uses the current payment method.', 'moksa-for-woocommerce' ) );
			return;
		}

		$last4 = (string) ( $card['last4'] ?? '' );
		Subscriptions::store_payment_meta(
			$subscription,
			[
				Keys::SLP_CUSTOMER_ID   => $customer_id,
				Keys::SLP_INSTRUMENT_ID => $instrument_id,
				Keys::SLP_CARD_LAST4    => $last4,
			]
		);
		Subscriptions::finish_payment_method_change( $subscription, \Moksafowo\Modules\ShoplinePayments\Gateways\CardGateway::GATEWAY_ID );
		$subscription = wc_get_order( $subscription->get_id() );
		$subscription->update_meta_data( Keys::SLP_CHANGE_OK, $ref );
		$subscription->save();
		$subscription->add_order_note(
			sprintf(
				/* translators: %s: card last four digits */
				__( 'The customer changed the card for this subscription. Renewals now use the card ending %s.', 'moksa-for-woocommerce' ),
				$last4
			)
		);
	}

	/** 文件寫 CardBind，沙箱回 cardBind，大小寫不拘。 */
	private static function is_card_bind( array $data ): bool {
		return 0 === strcasecmp( (string) ( $data['payment']['paymentBehavior'] ?? '' ), 'CardBind' );
	}

	/** webhook 還沒到時用自己的金鑰向 SLP 查這筆交易，再走同一套處理。 */
	public static function reconcile_change( \WC_Order $subscription, string $ref, string $trade_order_id ): void {
		$resp = Client::get_payment( $trade_order_id );
		$data = is_array( $resp['data'] ?? null ) ? map_deep( $resp['data'], static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v ) : [];
		if ( ! $resp['ok'] || (string) ( $data['referenceOrderId'] ?? '' ) !== $ref ) {
			return;
		}
		$status = (string) ( $data['status'] ?? '' );
		if ( 'SUCCEEDED' === $status ) {
			self::handle_change( $subscription, 'trade.succeeded', $data );
		} elseif ( in_array( $status, [ 'FAILED', 'CANCELLED', 'EXPIRED' ], true ) ) {
			self::handle_change( $subscription, 'trade.failed', $data );
		}
	}

	private static function uses_shopline( \WC_Order $order ): bool {
		return str_starts_with( (string) $order->get_payment_method(), 'moksafowo_shopline' );
	}

	/** 訂單已付清、已退款，或取消後才收到錢而保留，而且那筆錢不是這筆交易。 */
	private static function is_other_trade( \WC_Order $order, string $trade_id ): bool {
		$paid_with = (string) ( $order->get_transaction_id() ?: $order->get_meta( Keys::SLP_TRADE_ORDER_ID ) );
		return '' !== $trade_id && '' !== $paid_with && $trade_id !== $paid_with && ! self::is_unpaid_trade( $order, $paid_with )
			&& ( $order->is_paid() || $order->has_status( 'refunded' ) || PaidOrder::holds_other_payment( $order, $trade_id ) );
	}

	/** 店家手動改成已付款，但訂單上那筆交易其實沒付成：之後收到的另一筆不是重複付款。看不出來的當成付過。 */
	private static function is_unpaid_trade( \WC_Order $order, string $trade_id ): bool {
		return ! Helper::is_sandbox() && $order->is_paid() && $trade_id === (string) $order->get_meta( Keys::SLP_TRADE_ORDER_ID )
			&& in_array( strtoupper( (string) $order->get_meta( Keys::SLP_STATUS ) ), [ 'CREATED', 'CUSTOMER_ACTION', 'PENDING', 'FAILED', 'CANCELLED', 'EXPIRED' ], true )
			&& ! isset( TradeLog::all( $order )[ $trade_id ] );
	}

	/** 店家先改成已付款，這筆錢現在才收到，或收到時的通知沒附金額：要核對金額。0 元訂單綁卡是以 1 元驗卡，不算。 */
	private static function is_late_payment( \WC_Order $order, string $trade_id, array $data ): bool {
		if ( Helper::is_sandbox() || ! $order->is_paid() || '' === $trade_id || ( self::is_card_bind( $data ) && (float) $order->get_total() <= 0 ) ) {
			return false;
		}
		$row = TradeLog::all( $order )[ $trade_id ] ?? null;
		return null !== $row ? ! isset( $row['amount'] ) : self::is_unpaid_trade( $order, (string) ( $order->get_transaction_id() ?: $order->get_meta( Keys::SLP_TRADE_ORDER_ID ) ) );
	}

	private static function write_meta( \WC_Order $order, array $data ): void {
		$payment = self::first_payment_detail( $data );

		$refund_order_id = (string) ( $data['refundOrderId'] ?? '' );
		if ( '' !== $refund_order_id ) {
			$order->update_meta_data( Keys::SLP_REFUND_ORDER_ID, $refund_order_id );
		}
		// 多付那筆、或已改用別的付款方式之後的退款通知：不覆寫訂單現在的交易編號。
		if ( ! self::uses_shopline( $order ) || self::is_other_trade( $order, (string) ( $payment['tradeOrderId'] ?? $data['tradeOrderId'] ?? '' ) ) ) {
			return;
		}

		$session_id = (string) ( $data['sessionId'] ?? '' );
		if ( '' !== $session_id ) {
			$order->update_meta_data( Keys::SLP_SESSION_ID, $session_id );
		}

		$trade_order_id = (string) ( $payment['tradeOrderId'] ?? $data['tradeOrderId'] ?? '' );
		if ( '' !== $trade_order_id ) {
			$order->update_meta_data( Keys::SLP_TRADE_ORDER_ID, $trade_order_id );
			$order->set_transaction_id( $trade_order_id );
		}

		$status = (string) ( $payment['status'] ?? $data['status'] ?? '' );
		if ( '' !== $status ) {
			$order->update_meta_data( Keys::SLP_STATUS, $status );
		}

		$sub_status = (string) ( $payment['subStatus'] ?? $data['subStatus'] ?? '' );
		if ( '' !== $sub_status ) {
			$order->update_meta_data( Keys::SLP_SUB_STATUS, $sub_status );
		}

		// trade.* 在 data.payment；session 事件在 paymentDetails[0]。
		$trade_payment = is_array( $data['payment'] ?? null ) ? $data['payment'] : [];
		$method        = (string) ( $trade_payment['paymentMethod'] ?? $payment['paymentMethod'] ?? $data['paymentMethod'] ?? '' );
		if ( '' !== $method ) {
			$order->update_meta_data( Keys::SLP_PAYMENT_METHOD, $method );
		}

		$card = is_array( $trade_payment['creditCard'] ?? null ) ? $trade_payment['creditCard'] : [];
		if ( '' !== (string) ( $card['brand'] ?? '' ) ) {
			$order->update_meta_data( Keys::SLP_CARD_BRAND, (string) $card['brand'] );
		}
		if ( '' !== (string) ( $card['last4'] ?? '' ) ) {
			$order->update_meta_data( Keys::SLP_CARD_LAST4, (string) $card['last4'] );
		}

		// 續扣要帶會員與付款工具；會員 ID 以 data.order.customer.customerId 為主，其他位置當備援。
		$customer_id   = (string) ( $data['order']['customer']['customerId'] ?? $data['customer']['customerId'] ?? $trade_payment['paymentCustomerId'] ?? '' );
		$instrument_id = (string) ( $trade_payment['paymentInstrument']['paymentInstrumentId'] ?? '' );
		if ( ( '' !== $customer_id || '' !== $instrument_id ) && Subscriptions::order_has_subscription( $order ) ) {
			Subscriptions::store_payment_meta(
				$order,
				array_filter(
					[
						Keys::SLP_CUSTOMER_ID   => $customer_id,
						Keys::SLP_INSTRUMENT_ID => $instrument_id,
						Keys::SLP_CARD_LAST4    => (string) ( $card['last4'] ?? '' ),
					],
					static fn( string $v ): bool => '' !== $v
				)
			);
		}
	}

	private static function dispatch( \WC_Order $order, string $type, array $data ): void {
		switch ( $type ) {
			case 'trade.succeeded':
			case 'session.succeeded':
				// session 和 trade 成功事件各來一次，只有真的標成已付款那次寫備註。
				$payment = self::first_payment_detail( $data );
				$txn     = (string) ( $payment['tradeOrderId'] ?? $data['tradeOrderId'] ?? '' );
				if ( $order->is_paid() ) {
					$paid = self::paid_amount( $data );
					PaidOrder::received_after_paid( $order, $txn, $paid > 0 ? $paid / 100 : null );
				} else {
					// 試用期 0 元只綁卡，SLP 以 1 元驗卡，金額本來就對不上。
					if ( self::is_card_bind( $data ) && (float) $order->get_total() <= 0 ) {
						if ( PaidOrder::complete( $order, $txn ) ) {
							$order->add_order_note( __( 'The card was saved with Shopline Payments for subscription renewals.', 'moksa-for-woocommerce' ) );
						}
						break;
					}
					// 金額是「元 × 100」；訂單改過金額時顧客用舊頁面付的會對不上。
					$paid     = self::paid_amount( $data );
					$expected = (int) round( (float) $order->get_total() * 100 );
					if ( $paid > 0 && $paid !== $expected ) {
						PaidOrder::hold_mismatch(
							$order,
							$txn,
							sprintf(
								/* translators: 1: paid amount, 2: order total */
								__( 'Shopline Payments reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
								wc_format_decimal( $paid / 100, 0 ),
								wc_format_decimal( $order->get_total(), 0 )
							),
							Helper::is_sandbox(),
							$paid / 100
						);
						break;
					}
					// 沒有金額就不入帳，留給商家確認。
					if ( 0 === $paid ) {
						Helper::log( 'success event without amount', [ 'order_id' => $order->get_id() ] );
						if ( '' !== $txn && ! Helper::is_sandbox() ) {
							// 只記有這筆，不算入帳：後面的通知有金額時還要照常付清。
							TradeLog::note( $order, $txn, [ 'via' => 'Shopline Payments' ] );
						}
						$order->update_status( 'on-hold', __( 'Shopline Payments reported a successful payment without an amount. Please check the payment in the Shopline Payments dashboard before fulfilling the order.', 'moksa-for-woocommerce' ) );
						break;
					}
					if ( ! PaidOrder::complete( $order, $txn ) ) {
						break;
					}
					$method = (string) $order->get_meta( Keys::SLP_PAYMENT_METHOD );
					$order->add_order_note(
						'' !== $method
							? sprintf(
								/* translators: %s: payment method */
								__( 'The Shopline Payments payment completed (%s).', 'moksa-for-woocommerce' ),
								Helper::method_label( $method )
							)
							: __( 'The Shopline Payments payment completed.', 'moksa-for-woocommerce' )
					);
				}
				break;

			case 'trade.failed':
				$order->update_status(
					'failed',
					sprintf(
						/* translators: %s: sub status */
						__( 'The Shopline Payments payment failed (%s).', 'moksa-for-woocommerce' ),
						(string) $order->get_meta( Keys::SLP_SUB_STATUS ) ?: __( 'No reason given', 'moksa-for-woocommerce' )
					)
				);
				break;

			case 'trade.expired':
			case 'session.expired':
				if ( ! $order->is_paid() ) {
					$order->update_status( 'cancelled', __( 'The Shopline Payments transaction expired before it completed.', 'moksa-for-woocommerce' ) );
				}
				break;

			case 'trade.refund.succeeded':
				$order->add_order_note(
					sprintf(
						/* translators: %s: refund order id */
						__( 'Shopline Payments refunded the payment (refund number %s).', 'moksa-for-woocommerce' ),
						(string) $order->get_meta( Keys::SLP_REFUND_ORDER_ID ) ?: __( 'No number', 'moksa-for-woocommerce' )
					)
				);
				break;

			case 'trade.refund.failed':
				$order->add_order_note( __( 'The Shopline Payments refund failed. Please check the Shopline Payments dashboard.', 'moksa-for-woocommerce' ) );
				break;

			case 'trade.cancelled':
				if ( ! $order->is_paid() ) {
					$order->add_order_note( __( 'The Shopline Payments transaction was cancelled before payment.', 'moksa-for-woocommerce' ) );
				}
				break;

			default:
				Helper::log(
					'webhook event without order note',
					[
						'type'     => $type,
						'order_id' => $order->get_id(),
					]
				);
		}
	}

	/** 元 × 100：trade 事件在 data.payment.paidAmount（沒有就用 data.order.amount），session 事件在 data.amount。 */
	private static function paid_amount( array $data ): int {
		$payment = self::first_payment_detail( $data );
		return (int) (
			$data['payment']['paidAmount']['value']
			?? $data['paidAmount']['value']
			?? $payment['paidAmount']['value']
			?? $payment['amount']['value']
			?? $data['order']['amount']['value']
			?? $data['amount']['value']
			?? 0
		);
	}

	private static function first_payment_detail( array $data ): array {
		if ( isset( $data['paymentDetails'][0] ) && is_array( $data['paymentDetails'][0] ) ) {
			return $data['paymentDetails'][0];
		}
		return [];
	}

	private static function is_duplicate( \WC_Order $order, string $event_id ): bool {
		$processed = $order->get_meta( Keys::SLP_PROCESSED_EVENT_IDS );
		$processed = is_array( $processed ) ? $processed : [];
		return in_array( $event_id, $processed, true );
	}

	private static function mark_processed( \WC_Order $order, string $event_id ): void {
		$processed   = $order->get_meta( Keys::SLP_PROCESSED_EVENT_IDS );
		$processed   = is_array( $processed ) ? $processed : [];
		$processed[] = $event_id;
		if ( count( $processed ) > 50 ) {
			$processed = array_slice( $processed, -50 );
		}
		$order->update_meta_data( Keys::SLP_PROCESSED_EVENT_IDS, $processed );
	}

	private static function header( string $name ): string {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	private static function reply( int $status, string $body ): void {
		Response::send_plain( $status, $body );
	}
}
