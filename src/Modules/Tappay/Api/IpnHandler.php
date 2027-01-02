<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Tappay\Api;

use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	public const PENDING_CHECK_HOOK = 'moksafowo_tappay_pending_check';


	public static function handle_notify(): void {
		$raw_body = file_get_contents( 'php://input' );
		if ( ! is_string( $raw_body ) || '' === $raw_body ) {
			Helper::log( 'notify empty body' );
			status_header( 400 );
			echo 'empty';
			exit;
		}

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) ) {
			Helper::log( 'notify body not JSON' );
			status_header( 400 );
			echo 'bad request';
			exit;
		}

		[ $code, $text ] = self::process_notify( $payload );
		status_header( $code );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $text );
		exit;
	}

	/**
	 * 處理一則已解析的付款通知，回傳要回給 TapPay 的 HTTP 狀態碼和內文。
	 *
	 * @param array<string,mixed> $payload 通知內容（JSON 解析後）。
	 * @return array{0:int,1:string}
	 */
	public static function process_notify( array $payload ): array {
		$payload = map_deep( $payload, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );

		Helper::log( 'notify received', [ 'payload' => $payload ] );

		$order_number = (string) ( $payload['order_number'] ?? '' );
		$order        = self::resolve_order( $order_number );
		if ( ! $order instanceof \WC_Order ) {
			Helper::log( 'notify order not found', [ 'order_number' => $order_number ] );
			return [ 404, 'order not found' ];
		}
		if ( ! str_starts_with( (string) $order->get_payment_method(), 'moksafowo_tappay' ) ) {
			return self::other_method_notify( $order, $payload );
		}

		// 已入帳的同一筆交易不必再查。
		$rec_trade_id = (string) ( $payload['rec_trade_id'] ?? '' );
		if ( $order->is_paid() && '' !== $rec_trade_id && hash_equals( (string) $order->get_meta( Keys::TAPPAY_REC_TRADE_ID ), $rec_trade_id ) ) {
			return [ 200, 'OK' ];
		}

		// TapPay 的通知沒有簽章：用交易編號向 TapPay 查回紀錄，之後只用紀錄的內容，不再看通知本身。
		$check = self::notify_record( $payload );
		if ( 'error' === $check['state'] ) {
			Helper::warn( 'notify could not be checked with TapPay — will retry', [ 'order_id' => $order->get_id() ] );
			return [ 503, 'retry' ];
		}
		if ( 'mismatch' === $check['state'] ) {
			Helper::warn( 'notify does not match a TapPay transaction — rejected', [ 'order_id' => $order->get_id() ] );
			// 紀錄可能還沒查得到，補查一次；補查只採用查得到且相符的紀錄。
			if ( ! $order->is_paid() && $order->has_status( [ 'pending', 'on-hold' ] ) ) {
				self::schedule_pending_check( $order );
			}
			return [ 400, 'unverified' ];
		}
		$record        = $check['record'];
		$record_status = (int) ( $record['record_status'] ?? -1 );
		// 同一張單的通知可能同時到，排隊並重讀訂單。
		$order = PaidOrder::take_turn( $order );
		// 收過錢、多半已退款的那筆，只有退款結果還要留備註。
		if ( ! in_array( $record_status, [ 2, 3 ], true ) && PaidOrder::is_closed( $order, $rec_trade_id ) ) {
			Helper::log( 'notify for a trade this order received earlier — order not changed', [ 'order_id' => $order->get_id() ] );
			return [ 200, 'OK' ];
		}
		if ( in_array( $record_status, [ 0, 1 ], true ) && PaidOrder::second_payment( $order, 'TapPay', $rec_trade_id, Helper::is_sandbox() ) ) {
			return [ 200, 'OK' ];
		}
		if ( 4 === $record_status ) {
			self::schedule_pending_check( $order );
			return [ 200, 'OK' ];
		}
		// 取消後已收到一筆錢、等店家核對的單，別筆的失敗或退款不影響它。
		if ( PaidOrder::holds_other_payment( $order, $rec_trade_id ) ) {
			Helper::log( 'notify for another trade on an order held for review — order not changed', [ 'order_id' => $order->get_id() ] );
			return [ 200, 'OK' ];
		}
		if ( 2 === $record_status || 3 === $record_status ) {
			self::apply_status( $order, $record );
			$order->save();
			return [ 200, 'OK' ];
		}
		$payload = self::payload_from_record( $record, $order_number );
		// 沒帶金額就無法比對，當成不符。
		$reports_paid = array_key_exists( 'status', $payload )
			? 0 === (int) $payload['status']
			: in_array( (int) ( $payload['record_status'] ?? -1 ), [ 0, 1 ], true );
		$has_amount   = isset( $payload['amount'] ) && '' !== (string) $payload['amount'];
		if ( $reports_paid && ( ! $has_amount || (int) $payload['amount'] !== (int) round( (float) $order->get_total() ) ) ) {
			$note = $has_amount
				? sprintf(
					/* translators: 1: paid amount, 2: order total */
					__( 'TapPay reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
					(int) $payload['amount'],
					$order->get_total()
				)
				: __( 'TapPay reported a payment without an amount, so it could not be checked against the order total. The order was not marked as paid; please check the payment in the TapPay portal.', 'moksa-for-woocommerce' );
			Helper::warn(
				'notify amount missing or mismatched — order not marked as paid',
				[
					'order_id' => $order->get_id(),
					'amount'   => $has_amount ? (int) $payload['amount'] : null,
				]
			);
			if ( $order->is_paid() || ( ! $has_amount && $order->has_status( 'on-hold' ) ) ) {
				$order->add_order_note( $note );
			} elseif ( ! $has_amount ) {
				// 沒有金額不能確定收了多少，不記成收過；同一筆之後帶著金額再來仍能入帳。
				$order->update_status( 'on-hold', $note );
			} else {
				// 退款用的是這個欄位，要指向真的收到錢的那筆。
				$order->update_meta_data( Keys::TAPPAY_REC_TRADE_ID, $rec_trade_id );
				PaidOrder::hold_mismatch( $order, $rec_trade_id, $note, Helper::is_sandbox(), (float) $payload['amount'] );
			}
			return [ 200, 'OK' ];
		}

		// 重付前的舊編號有自己的交易編號，不跟最新那筆比；舊編號只接受付款成功。
		$stored_trade = (string) $order->get_meta( Keys::TAPPAY_REC_TRADE_ID );
		$latest       = $order_number === (string) $order->get_meta( Keys::TAPPAY_ORDER_NUMBER );
		if ( ! $latest && 0 !== (int) ( $payload['status'] ?? -1 ) ) {
			Helper::log(
				'notify for an earlier order number that did not succeed — order not changed',
				[
					'order_id' => $order->get_id(),
					'status'   => $payload['status'] ?? null,
				]
			);
			return [ 200, 'OK' ];
		}
		if ( $latest && 0 === (int) ( $payload['status'] ?? -1 ) && ! $order->is_paid() && '' !== $stored_trade && $stored_trade !== (string) ( $payload['rec_trade_id'] ?? '' ) ) {
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: transaction id in the notice, 2: transaction id stored on the order */
					__( 'TapPay sent a payment notice for transaction %1$s, but this order was charged as transaction %2$s. The order was not marked as paid; please check it in the TapPay portal.', 'moksa-for-woocommerce' ),
					(string) ( $payload['rec_trade_id'] ?? '' ),
					$stored_trade
				)
			);
			return [ 200, 'OK' ];
		}

		// 已付款訂單不覆寫 rec_trade_id，退款要用付款成功那筆。
		$other_trade = '' !== $stored_trade && $stored_trade !== (string) ( $payload['rec_trade_id'] ?? '' );
		if ( $order->is_paid() && 0 === (int) ( $payload['status'] ?? -1 ) && $other_trade ) {
			PaidOrder::duplicate_payment( $order, 'TapPay', (string) ( $payload['rec_trade_id'] ?? '' ), Helper::is_sandbox() );
		} elseif ( $order->is_paid() && ( 0 !== (int) ( $payload['status'] ?? -1 ) || $other_trade ) ) {
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::late_failure( $order, 'TapPay', Helper::is_sandbox() );
			$order->add_order_note(
				sprintf(
					/* translators: %s: TapPay status code */
					__( 'TapPay sent a notice (status code %s) for this already paid order. The order was not changed.', 'moksa-for-woocommerce' ),
					(string) ( $payload['status'] ?? '-' )
				)
			);
		} elseif ( ! $reports_paid && ! \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::applies( $order, 'TapPay', '', $order_number, (string) ( $payload['status'] ?? '-' ) ) ) {
			return [ 200, 'OK' ];
		} elseif ( $order->has_status( 'refunded' ) ) {
			// 站長已在 WooCommerce 退款，不因通知改回已付款。
			$order->add_order_note(
				sprintf(
					/* translators: %s: TapPay status code */
					__( 'TapPay sent a notice (status code %s) for this refunded order. The order was not changed.', 'moksa-for-woocommerce' ),
					(string) ( $payload['status'] ?? '-' )
				)
			);
		} else {
			self::write_transaction_meta( $order, $payload );
			self::apply_status( $order, $payload );
		}
		$order->save();

		return [ 200, 'OK' ];
	}

	/**
	 * 訂單已改用別的付款方式：向 TapPay 查到真的收了錢才通知店家，訂單不動。
	 *
	 * @param \WC_Order           $order   訂單。
	 * @param array<string,mixed> $payload 通知內容。
	 * @return array{0:int,1:string}
	 */
	private static function other_method_notify( \WC_Order $order, array $payload ): array {
		// 沒有送過的紀錄就可能是共用帳號的別站訂單，不查也不提醒。
		$is_sent = self::was_sent( Helper::sent_order_numbers( $order ), (string) ( $payload['order_number'] ?? '' ) );
		$check   = $is_sent ? self::notify_record( $payload ) : [ 'state' => 'mismatch' ];
		if ( 'error' === $check['state'] ) {
			return [ 503, 'retry' ];
		}
		if ( 'ok' === $check['state'] && in_array( (int) ( $check['record']['record_status'] ?? -1 ), [ 0, 1 ], true ) ) {
			PaidOrder::other_method_payment( $order, 'TapPay', (string) $check['record']['rec_trade_id'], Helper::is_sandbox() );
			return [ 200, 'OK' ];
		}
		Helper::warn( 'notify rejected — order not paid via TapPay', [ 'order_id' => $order->get_id() ] );
		return [ 400, 'payment method mismatch' ];
	}

	/** 把查回的紀錄寫進訂單；已由另一筆付清時不覆寫交易編號，退款要用原本那筆。 */
	private static function apply_record( \WC_Order $order, array $record ): void {
		$order = PaidOrder::take_turn( $order );
		$rec   = (string) ( $record['rec_trade_id'] ?? '' );
		if ( in_array( (int) ( $record['record_status'] ?? -1 ), [ 0, 1 ], true ) && PaidOrder::second_payment( $order, 'TapPay', $rec, Helper::is_sandbox() ) ) {
			return;
		}
		if ( ( $order->is_paid() && $rec !== (string) $order->get_meta( Keys::TAPPAY_REC_TRADE_ID ) ) || PaidOrder::holds_other_payment( $order, $rec ) || PaidOrder::is_closed( $order, $rec ) ) {
			return;
		}
		self::write_transaction_meta( $order, $record );
		self::apply_status( $order, $record );
		$order->save();
	}

	public static function handle_result(): void {
		// 3DS redirect has no nonce; params only locate the order, status is queried server-side.
		$order_number = sanitize_text_field( Input::get( 'order_number' ) );
		$rec_trade_id = sanitize_text_field( Input::get( 'rec_trade_id' ) );

		$token = sanitize_text_field( Input::get( 'k' ) );

		$order = self::resolve_order( $order_number );
		if ( ! $order instanceof \WC_Order || ! hash_equals( Helper::result_token( $order ), $token ) ) {
			// 不導到含 order key 的網址；結果仍由 notify 寫入。
			Helper::warn( '3DS result order not found or token invalid', [ 'order_number' => $order_number ] );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		$record = self::query_verified_record( $order, $rec_trade_id );
		if ( null !== $record && ! str_starts_with( (string) $order->get_payment_method(), 'moksafowo_tappay' ) ) {
			// 訂單已改用別的付款方式：由付款通知處理，這裡不改訂單。
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		if ( null !== $record ) {
			self::apply_record( $order, $record );
		}
		// 付款通知可能同時在入帳，以資料庫狀態為準。
		$order = PaidOrder::reload( $order );

		// 待付款時不要叫顧客重付。
		if ( null !== $record && 4 === (int) ( $record['record_status'] ?? -1 ) ) {
			self::schedule_pending_check( $order );
			wc_add_notice( __( 'Your payment is still being confirmed. We will update the order as soon as TapPay confirms it, so there is no need to pay again.', 'moksa-for-woocommerce' ), 'notice' );
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		if ( $order->is_paid() || $order->has_status( [ 'processing', 'completed', 'on-hold' ] ) ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		wc_add_notice( __( 'The 3-D Secure check did not finish, or the payment failed. Please try again.', 'moksa-for-woocommerce' ), 'error' );
		wp_safe_redirect( $order->get_checkout_payment_url( false ) );
		exit;
	}

	/** 只採用訂單號與金額都對得上的交易紀錄。 */
	private static function query_verified_record( \WC_Order $order, string $rec_trade_id = '', string $order_number = '' ): ?array {
		// 網址上的 rec_trade_id 不可信，訂單已存的優先；指定編號時只用編號查。
		$stored_trade_id = (string) $order->get_meta( Keys::TAPPAY_REC_TRADE_ID );
		if ( '' !== $order_number ) {
			$rec_trade_id = '';
		} elseif ( '' !== $stored_trade_id ) {
			$rec_trade_id = $stored_trade_id;
		}
		$expected_number = '' !== $order_number ? $order_number : (string) $order->get_meta( Keys::TAPPAY_ORDER_NUMBER );
		if ( '' === $expected_number ) {
			$expected_number = Helper::build_order_number( $order );
		}

		$query = '' !== $rec_trade_id
			? Client::query_by_rec_trade_id( $rec_trade_id )
			: Client::query_by_order_number( $expected_number );

		$record = self::first_trade_record( $query['data'] );
		if ( null !== $record ) {
			$record_number = (string) ( $record['order_number'] ?? '' );
			$record_amount = isset( $record['amount'] ) ? (int) $record['amount'] : -1;
			if ( $record_number !== $expected_number || $record_amount !== (int) round( (float) $order->get_total() ) ) {
				Helper::log(
					'3DS result record does not belong to this order — ignored',
					[
						'order_id'      => $order->get_id(),
						'record_number' => $record_number,
						'record_amount' => $record_amount,
					]
				);
				$order->add_order_note( __( 'The TapPay transaction returned for this order does not match its order number or amount, so it was not used to mark the order as paid.', 'moksa-for-woocommerce' ) );
				$record = null;
			}
		}
		Helper::log(
			'trade record query',
			[
				'order_id'     => $order->get_id(),
				'rec_trade_id' => $rec_trade_id,
				'record'       => $record,
			]
		);

		return $record;
	}

	/** TapPay 不會為待付款的交易送通知，要自己補查。 */
	public static function schedule_pending_check( \WC_Order $order, int $attempt = 1, int $first_minutes = 0 ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = [ $order->get_id(), $attempt ];
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::PENDING_CHECK_HOOK, $args, 'moksa-for-woocommerce' ) ) {
			return;
		}
		// TapPay 會在 10～20 分鐘內反查銀行，預設排在那之後。
		$minutes = 1 === $attempt ? ( $first_minutes > 0 ? $first_minutes : 25 ) : 60;
		as_schedule_single_action( time() + $minutes * MINUTE_IN_SECONDS, self::PENDING_CHECK_HOOK, $args, 'moksa-for-woocommerce' );
	}

	/**
	 * 扣款結果不明時馬上查一次；確定失敗才判失敗，其餘當不明。
	 *
	 * @return array{state:string,record:array<string,mixed>} state：paid、failed、unknown。
	 */
	public static function resolve_unknown_charge( string $order_number, int $amount ): array {
		$query    = Client::query_by_order_number( $order_number );
		$record   = (array) ( $query['data']['trade_records'][0] ?? [] );
		$state    = (string) ( $record['record_status'] ?? '' );
		$mine     = (string) ( $record['order_number'] ?? '' ) === $order_number
			&& isset( $record['amount'] ) && (int) $record['amount'] === $amount;
		$answered = self::query_answered( $query );
		if ( $answered && $mine && in_array( $state, [ '0', '1' ], true ) ) {
			return [
				'state'  => 'paid',
				'record' => $record,
			];
		}
		if ( $answered && $mine && in_array( $state, [ '-1', '5' ], true ) ) {
			return [
				'state'  => 'failed',
				'record' => $record,
			];
		}
		return [
			'state'  => 'unknown',
			'record' => $record,
		];
	}

	/**
	 * 沒拿到扣款結果時 TapPay 可能已扣款，不判失敗（重付會再扣一次），改保留並排程補查。
	 *
	 * @return array{result:string,redirect:string}
	 */
	public static function hold_unknown_charge( \WC_Order $order, string $method_title ): array {
		$order->update_status(
			'on-hold',
			sprintf(
				/* translators: %s: payment method name */
				__( 'No result came back from TapPay for this %s payment, so the customer may already have been charged. The order is on hold while the transaction is looked up at TapPay. Do not ask the customer to pay again before the result is in.', 'moksa-for-woocommerce' ),
				$method_title
			)
		);
		self::schedule_pending_check( $order, 1, 5 );
		$order->save();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		wc_add_notice( __( 'We did not get a reply from the payment service in time. Your payment is being confirmed and the order will be updated automatically, so there is no need to pay again.', 'moksa-for-woocommerce' ), 'notice' );
		return [
			'result'   => 'success',
			'redirect' => $order->get_checkout_order_received_url(),
		];
	}

	/** 訂單是不是已由另一筆交易付清；$charged 是這次扣款成功的交易編號，沒扣到款就給空字串。 */
	public static function already_paid( \WC_Order $order, string $charged ): bool {
		if ( ! $order->is_paid() || ( '' !== $charged && $charged === (string) $order->get_transaction_id() ) ) {
			return false;
		}
		\Moksafowo\Modules\Shared\Gateways\PaidOrder::second_payment( $order, 'TapPay', $charged, Helper::is_sandbox() );
		return true;
	}

	public static function check_pending( $order_id, $attempt = 1 ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || $order->is_paid() || ! str_starts_with( (string) $order->get_payment_method(), 'moksafowo_tappay' ) ) {
			return;
		}
		// 含已取消：WC 保留庫存逾時會自動取消，但顧客可能已付款。
		if ( ! $order->has_status( [ 'pending', 'on-hold', 'failed', 'cancelled' ] ) ) {
			return;
		}
		$record = self::query_verified_record( $order );
		// 重付前那次可能後來才完成。
		if ( null === $record || ! in_array( (int) ( $record['record_status'] ?? -1 ), [ 0, 1 ], true ) ) {
			$latest = (string) $order->get_meta( Keys::TAPPAY_ORDER_NUMBER );
			foreach ( Helper::sent_order_numbers( $order ) as $number ) {
				if ( $number === $latest ) {
					continue;
				}
				$earlier = self::query_verified_record( $order, '', $number );
				if ( null !== $earlier && in_array( (int) ( $earlier['record_status'] ?? -1 ), [ 0, 1 ], true ) ) {
					$record = $earlier;
					break;
				}
			}
		}
		if ( null === $record ) {
			if ( (int) $attempt < 3 ) {
				self::schedule_pending_check( $order, (int) $attempt + 1 );
			} elseif ( $order->has_status( 'on-hold' ) ) {
				$order->add_order_note( __( 'TapPay still has no confirmed transaction for this order. Check it in the TapPay portal; if the customer was not charged, change this order to Failed so it can be paid again.', 'moksa-for-woocommerce' ) );
			}
			return;
		}
		self::apply_record( $order, $record );
		PaidOrder::end_turn( $order );
		if ( 4 === (int) ( $record['record_status'] ?? -1 ) && (int) $attempt < 3 ) {
			self::schedule_pending_check( $order, (int) $attempt + 1 );
		}
	}

	private static function resolve_order( string $order_number ): ?\WC_Order {
		if ( '' === $order_number ) {
			return null;
		}
		// 自訂訂單編號時解析出的數字可能是別張訂單的 ID，要確認那張送過這個編號。
		$id = Helper::parse_order_id( $order_number );
		if ( $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof \WC_Order ) {
				$sent = Helper::sent_order_numbers( $order );
				if ( [] === $sent ? Helper::build_order_number( $order ) === $order_number : self::was_sent( $sent, $order_number ) ) {
					return $order;
				}
			}
		}
		foreach ( [ Keys::TAPPAY_ORDER_NUMBER, Keys::TAPPAY_SENT_ORDER_NUMBER ] as $key ) {
			$found = \Moksafowo\Order\Lookup::orders(
				[
					'limit'                            => 1,
					'return'                           => 'ids',
					\Moksafowo\Order\Lookup::QUERY_VAR => [
						'key'   => $key,
						'value' => $order_number,
					],
				]
			);
			if ( ! empty( $found ) ) {
				$order = wc_get_order( (int) $found[0] );
				return $order instanceof \WC_Order ? $order : null;
			}
		}
		return null;
	}

	/** @param string[] $sent */
	private static function was_sent( array $sent, string $order_number ): bool {
		foreach ( $sent as $number ) {
			if ( hash_equals( $number, $order_number ) ) {
				return true;
			}
		}
		return false;
	}

	private static function write_transaction_meta( \WC_Order $order, array $payload ): void {
		$map = [
			'rec_trade_id'        => Keys::TAPPAY_REC_TRADE_ID,
			'bank_transaction_id' => Keys::TAPPAY_BANK_TRANSACTION_ID,
			'auth_code'           => Keys::TAPPAY_AUTH_CODE,
		];
		foreach ( $map as $field => $key ) {
			if ( isset( $payload[ $field ] ) && '' !== (string) $payload[ $field ] ) {
				$order->update_meta_data( $key, (string) $payload[ $field ] );
			}
		}

		if ( isset( $payload['status'] ) ) {
			$order->update_meta_data( Keys::TAPPAY_TRANSACTION_STATUS, (string) $payload['status'] );
		}

		$card = isset( $payload['card_info'] ) && is_array( $payload['card_info'] ) ? $payload['card_info'] : $payload;
		if ( isset( $card['last_four'] ) && '' !== (string) $card['last_four'] ) {
			$order->update_meta_data( Keys::TAPPAY_CARD_LAST4, (string) $card['last_four'] );
		}
		if ( isset( $card['bin_code'] ) && '' !== (string) $card['bin_code'] ) {
			$order->update_meta_data( Keys::TAPPAY_CARD_BIN, (string) $card['bin_code'] );
		}
		if ( isset( $card['issuer'] ) && '' !== (string) $card['issuer'] ) {
			$order->update_meta_data( Keys::TAPPAY_CARD_ISSUER, (string) $card['issuer'] );
		}

		if ( isset( $payload['transaction_time_millis'] ) ) {
			$order->update_meta_data( Keys::TAPPAY_PAID_AT, (string) $payload['transaction_time_millis'] );
		}
	}

	private static function apply_status( \WC_Order $order, array $payload ): void {
		// 通知只看 status（0=成功）；交易紀錄才用 record_status：-1 錯誤、0 已授權、1 已請款、2 部分退款、3 全退、4 待付款、5 取消。
		$has_status    = array_key_exists( 'status', $payload );
		$status        = $has_status ? (int) $payload['status'] : -1;
		$record_status = isset( $payload['record_status'] ) ? (int) $payload['record_status'] : null;
		$rec_trade_id  = (string) ( $payload['rec_trade_id'] ?? $order->get_meta( Keys::TAPPAY_REC_TRADE_ID ) );
		if ( $has_status ) {
			$record_status = null;
		}

		if ( 2 === $record_status || 3 === $record_status ) {
			$note = 2 === $record_status
				/* translators: %s: transaction ID */
				? sprintf( __( 'Transaction %s was partially refunded in the TapPay dashboard.', 'moksa-for-woocommerce' ), $rec_trade_id )
				/* translators: %s: transaction ID */
				: sprintf( __( 'Transaction %s was refunded in the TapPay dashboard.', 'moksa-for-woocommerce' ), $rec_trade_id );
			$paid_with = (string) $order->get_transaction_id();
			if ( $order->is_paid() && '' !== $paid_with && $paid_with !== $rec_trade_id ) {
				/* translators: %s: transaction ID the order was paid with */
				$note .= ' ' . sprintf( __( 'This order was paid with transaction %s, which is not affected.', 'moksa-for-woocommerce' ), $paid_with );
			}
			$order->add_order_note( $note );
			return;
		}

		$paid = $has_status ? 0 === $status : in_array( $record_status, [ 0, 1 ], true );
		if ( ! $paid && $order->is_paid() ) {
			return;
		}
		if ( $paid ) {
			if ( ! $order->is_paid() && PaidOrder::complete( $order, (string) $rec_trade_id, Helper::is_sandbox() ) ) {
				\Moksafowo\Modules\Tappay\SubscriptionRenewal::promote_pending_card( $order );
				// 錢包付款也走這裡，不能寫死「信用卡」。
				$order->add_order_note(
					\Moksafowo\Order\Note::build(
						sprintf(
							/* translators: %s: payment method title */
							__( '%s payment completed', 'moksa-for-woocommerce' ),
							$order->get_payment_method_title() ?: 'TapPay'
						),
						[
							__( 'Transaction ID', 'moksa-for-woocommerce' ) => $rec_trade_id,
							__( 'Last four card digits', 'moksa-for-woocommerce' ) => (string) $order->get_meta( Keys::TAPPAY_CARD_LAST4 ),
						]
					)
				);
			}
			return;
		}

		if ( 4 === $record_status ) {
			if ( ! $order->has_status( 'pending' ) ) {
				$order->update_status( 'pending', __( 'TapPay is waiting for the payment to be confirmed.', 'moksa-for-woocommerce' ) );
			}
			return;
		}
		if ( 5 === $record_status ) {
			$order->update_status( 'cancelled', __( 'The TapPay transaction was cancelled.', 'moksa-for-woocommerce' ) );
			return;
		}

		$msg  = (string) ( $payload['msg'] ?? ( $payload['bank_result_msg'] ?? '' ) );
		$code = $has_status ? $status : (int) ( $record_status ?? -1 );
		$order->update_status(
			'failed',
			sprintf(
				/* translators: 1: status code, 2: message */
				__( 'The TapPay payment failed (status code %1$d): %2$s', 'moksa-for-woocommerce' ),
				$code,
				$msg
			)
		);
		// 結果不明時轉保留已扣庫存，確定失敗要放回。
		if ( function_exists( 'wc_maybe_increase_stock_levels' ) ) {
			wc_maybe_increase_stock_levels( $order->get_id() );
		}
	}

	/**
	 * 把查回的交易紀錄轉成通知的欄位格式，付款結果、金額、卡片資料都只取自紀錄。
	 *
	 * @param array<string,mixed> $record       已比對過的交易紀錄。
	 * @param string              $order_number 送給 TapPay 的訂單編號。
	 * @return array<string,mixed>
	 */
	private static function payload_from_record( array $record, string $order_number ): array {
		$record_status = (int) ( $record['record_status'] ?? -1 );
		$paid          = in_array( $record_status, [ 0, 1 ], true );
		$payload       = [
			'rec_trade_id' => (string) ( $record['rec_trade_id'] ?? '' ),
			'order_number' => $order_number,
			'status'       => $paid ? 0 : ( 0 !== $record_status ? $record_status : -1 ),
			'msg'          => (string) ( $record['bank_result_msg'] ?? '' ),
		];
		foreach ( [ 'amount', 'bank_transaction_id', 'auth_code', 'card_info' ] as $field ) {
			if ( isset( $record[ $field ] ) ) {
				$payload[ $field ] = $record[ $field ];
			}
		}
		if ( isset( $record['time'] ) ) {
			$payload['transaction_time_millis'] = $record['time'];
		}
		return $payload;
	}

	/** 查單 API 回 0（還有下一頁）或 2（查詢結束）都是有效回應。 */
	private static function query_answered( array $query ): bool {
		return ! empty( $query['ok'] ) || 2 === (int) ( $query['status'] ?? -1 );
	}

	private static function first_trade_record( array $data ): ?array {
		if ( isset( $data['trade_records'][0] ) && is_array( $data['trade_records'][0] ) ) {
			return $data['trade_records'][0];
		}
		if ( isset( $data['rec_trade_id'] ) ) {
			return $data;
		}
		return null;
	}

	/**
	 * 交易編號和訂單編號都要跟 TapPay 查回的紀錄一致；查單沒有得到有效回應時回 error，讓 TapPay 重送。
	 *
	 * @return array{state:string,record:array<string,mixed>} state：ok、mismatch、error。
	 */
	private static function notify_record( array $payload ): array {
		$rec_trade_id = (string) ( $payload['rec_trade_id'] ?? '' );
		$order_number = (string) ( $payload['order_number'] ?? '' );
		if ( '' === $rec_trade_id || '' === $order_number ) {
			return [
				'state'  => 'mismatch',
				'record' => [],
			];
		}
		$query = Client::query_by_rec_trade_id( $rec_trade_id );
		if ( ! self::query_answered( $query ) ) {
			return [
				'state'  => 'error',
				'record' => [],
			];
		}
		$record = self::first_trade_record( (array) $query['data'] );
		if ( null === $record
			|| ! hash_equals( $rec_trade_id, (string) ( $record['rec_trade_id'] ?? '' ) )
			|| ! hash_equals( $order_number, (string) ( $record['order_number'] ?? '' ) ) ) {
			return [
				'state'  => 'mismatch',
				'record' => [],
			];
		}
		return [
			'state'  => 'ok',
			'record' => map_deep( $record, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v ),
		];
	}
}
