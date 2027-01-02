<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Linepay;

use Moksafowo\Compatibility\CardRevocation;
use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Linepay\Api\Currency;
use Moksafowo\Modules\Linepay\Api\PaymentRequest;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Gateways\RenewalCharge;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class SubscriptionRenewal {

	public const CHECK_HOOK = 'moksafowo_linepay_renewal_check';

	/** 這些代碼表示自動付款金鑰已作廢，要請顧客重新授權。 */
	private const DEAD_KEY_CODES = [ '1141', '1190', '1193', '1282', '1283', '1284', '1285', '1286', '1287', '1290', '1291', '1292', '1293', '1294', '1295' ];

	public static function boot(): void {
		if ( ! Subscriptions::active() ) {
			return;
		}
		add_action( 'woocommerce_scheduled_subscription_payment_' . Constants::ID, [ self::class, 'charge' ], 10, 2 );
		add_filter( 'moksafowo_subscription_copied_meta_keys', [ self::class, 'copied_meta_keys' ] );
		add_filter( 'woocommerce_subscription_payment_meta', [ self::class, 'payment_meta' ], 10, 2 );
		add_action( 'woocommerce_subscription_validate_payment_meta_' . Constants::ID, [ self::class, 'validate_payment_meta' ], 10, 2 );
		add_action( 'woocommerce_subscription_failing_payment_method_updated_' . Constants::ID, [ self::class, 'update_failing_payment_method' ], 10, 2 );
		add_action( self::CHECK_HOOK, [ self::class, 'check' ], 10, 2 );
		add_filter( 'moksafowo_subscription_card_revokers', [ self::class, 'card_revoker' ] );
		add_action( 'moksafowo_subscription_credentials_replaced', [ self::class, 'revoke_replaced' ], 10, 2 );
	}

	public static function copied_meta_keys( $keys ): array {
		return array_merge( (array) $keys, [ Keys::LINEPAY_REGKEY ] );
	}

	public static function charge( $amount, $renewal ): void {
		RenewalCharge::run(
			$renewal,
			static fn( \WC_Order $order ) => self::send( $order )
		);
	}

	private static function send( \WC_Order $renewal ): void {
		$reg_key = (string) $renewal->get_meta( Keys::LINEPAY_REGKEY );
		$gateway = self::gateway();
		if ( '' === $reg_key || ! $gateway ) {
			$renewal->update_status( 'failed', __( 'LINE Pay renewal failed: no automatic payment key is linked to this subscription.', 'moksa-for-woocommerce' ) );
			return;
		}

		// 同一張續訂單沿用同一個 orderId（重送會被 1172 擋）；確定失敗才換，免得重試再扣一次。
		$order_ref = self::order_ref( $renewal );
		self::remember_sent( $renewal, $order_ref );

		try {
			$result = ( new PaymentRequest( $gateway ) )->preapproved_pay( $renewal, $reg_key, $order_ref );
		} catch ( \Exception $e ) {
			LinePay::log( sprintf( '[preapproved][order_id:%s] error: %s', $renewal->get_id(), $e->getMessage() ), 'error' );
			self::hold_for_check( $renewal, $order_ref );
			return;
		}

		$code    = (string) ( $result->returnCode ?? '' );
		$message = (string) ( $result->returnMessage ?? '' );
		if ( '0000' === $code ) {
			self::complete( $renewal, (string) ( $result->info->transactionId ?? '' ) );
			return;
		}

		// 1172、9000：結果不明，以明細查詢為準。
		if ( '1172' === $code || '9000' === $code || '' === $code ) {
			self::hold_for_check( $renewal, $order_ref );
			return;
		}

		self::next_order_ref( $renewal );
		if ( in_array( $code, self::DEAD_KEY_CODES, true ) ) {
			foreach ( Subscriptions::subscriptions_for( $renewal ) as $subscription ) {
				if ( $reg_key === (string) $subscription->get_meta( Keys::LINEPAY_REGKEY ) ) {
					$subscription->update_meta_data( Keys::LINEPAY_REGKEY, '' );
					$subscription->save();
				}
			}
			$renewal->update_meta_data( Keys::LINEPAY_REGKEY, '' );
			$renewal->save();
			$renewal->update_status(
				'failed',
				sprintf(
					/* translators: 1: LINE Pay return code, 2: message */
					__( 'LINE Pay rejected the automatic payment key (return code %1$s): %2$s. Ask the customer to pay this order with LINE Pay again to authorize a new key.', 'moksa-for-woocommerce' ),
					$code,
					$message
				)
			);
			return;
		}

		$renewal->update_status(
			'failed',
			sprintf(
				/* translators: 1: LINE Pay return code, 2: message */
				__( 'The LINE Pay renewal charge failed (return code %1$s): %2$s', 'moksa-for-woocommerce' ),
				$code,
				$message
			)
		);
	}

	public static function check( $order_id, $attempt = 1 ): void {
		$renewal = wc_get_order( (int) $order_id );
		$gateway = self::gateway();
		if ( ! $renewal instanceof \WC_Order || ! $gateway || $renewal->is_paid() || ! $renewal->has_status( 'on-hold' ) || Constants::ID !== $renewal->get_payment_method() ) {
			return;
		}
		$order_ref = self::order_ref( $renewal );
		$reached   = true;
		try {
			$found = ( new PaymentRequest( $gateway ) )->find_payment_by_order_ref( $order_ref );
		} catch ( \Exception $e ) {
			$found   = null;
			$reached = false;
		}
		if ( null !== $found ) {
			$amount = self::sent_amounts( $renewal )[ $order_ref ] ?? '';
			// 扣的是當時送出的金額，等待查詢的期間訂單金額可能改過。
			if ( '' !== $amount && self::total_of( $renewal ) !== $amount ) {
				$transaction_id = (string) $found->transactionId;
				self::save_payment( $renewal, $transaction_id, $amount );
				PaidOrder::hold_mismatch( $renewal, $transaction_id, PaidOrder::mismatch_note( $renewal, $transaction_id, (float) $amount ), LinePay::is_sandbox(), (float) $amount );
				return;
			}
			self::complete( $renewal, (string) $found->transactionId );
			return;
		}
		if ( (int) $attempt < 4 ) {
			self::schedule_check( $renewal->get_id(), (int) $attempt + 1 );
			return;
		}
		if ( ! $reached ) {
			// 連不上不等於沒扣款：不換 orderId，請商家確認。
			$renewal->add_order_note(
				sprintf(
					/* translators: %s: LINE Pay order ID */
					__( 'LINE Pay could not be reached to check order ID %s. Check the payment in the LINE Pay merchant center before charging the customer again.', 'moksa-for-woocommerce' ),
					$order_ref
				)
			);
			return;
		}
		$renewal->add_order_note(
			sprintf(
				/* translators: %s: LINE Pay order ID */
				__( 'LINE Pay has no payment for order ID %s. If the customer was not charged, change this order to Failed so the subscription can retry.', 'moksa-for-woocommerce' ),
				$order_ref
			)
		);
		self::next_order_ref( $renewal );
	}

	private static function total_of( \WC_Order $renewal ): string {
		return Currency::get_standardized( $renewal->get_total(), $renewal->get_currency() );
	}

	/** @return array<string,string> 送去 LINE Pay 的單號 => 金額。 */
	private static function sent_amounts( \WC_Order $renewal ): array {
		$sent = $renewal->get_meta( Keys::LINEPAY_SENT_TXNS );
		return is_array( $sent ) ? array_map( 'strval', $sent ) : [];
	}

	/** 扣款前記下送出的金額；同一個單號重送時，扣到的可能是第一次那筆，不覆蓋。 */
	private static function remember_sent( \WC_Order $renewal, string $order_ref ): void {
		$sent = self::sent_amounts( $renewal );
		if ( ! isset( $sent[ $order_ref ] ) ) {
			$sent[ $order_ref ] = self::total_of( $renewal );
			$renewal->update_meta_data( Keys::LINEPAY_SENT_TXNS, array_slice( $sent, -20, null, true ) );
			$renewal->save();
		}
	}

	private static function save_payment( \WC_Order $renewal, string $transaction_id, string $amount ): void {
		$renewal->update_meta_data( Keys::LINEPAY_RESERVED_TXN_ID, $transaction_id );
		$renewal->update_meta_data( Keys::LINEPAY_PAYMENT_STATUS, Constants::PAYMENT_STATUS_CONFIRMED );
		$renewal->update_meta_data( Keys::LINEPAY_BALANCED_AMOUNT, $amount );
		$renewal->update_meta_data( Keys::LINEPAY_PAY_TYPE, Constants::PAYMENT_TYPE_PREAPPROVED );
		$renewal->save();
	}

	private static function complete( \WC_Order $renewal, string $transaction_id ): void {
		self::save_payment( $renewal, $transaction_id, self::total_of( $renewal ) );
		if ( ! PaidOrder::complete( $renewal, $transaction_id ) ) {
			return;
		}
		$renewal->add_order_note(
			sprintf(
				/* translators: %s: LINE Pay transaction ID */
				__( 'LINE Pay renewal charge completed — transaction ID %s', 'moksa-for-woocommerce' ),
				$transaction_id
			)
		);
	}

	private static function hold_for_check( \WC_Order $renewal, string $order_ref ): void {
		$renewal->update_status(
			'on-hold',
			sprintf(
				/* translators: %s: LINE Pay order ID */
				__( 'The LINE Pay renewal charge (order ID %s) could not be confirmed. It will be checked again automatically; do not charge the customer again until then.', 'moksa-for-woocommerce' ),
				$order_ref
			)
		);
		self::schedule_check( $renewal->get_id(), 1 );
	}

	private static function schedule_check( int $order_id, int $attempt ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = [ $order_id, $attempt ];
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::CHECK_HOOK, $args, 'moksa-for-woocommerce' ) ) {
			return;
		}
		as_schedule_single_action( time() + ( 1 === $attempt ? 10 : 60 ) * MINUTE_IN_SECONDS, self::CHECK_HOOK, $args, 'moksa-for-woocommerce' );
	}

	private static function order_ref( \WC_Order $renewal ): string {
		$attempt = max( 1, (int) $renewal->get_meta( Keys::LINEPAY_RENEWAL_ATTEMPT ) );
		if ( 0 === (int) $renewal->get_meta( Keys::LINEPAY_RENEWAL_ATTEMPT ) ) {
			$renewal->update_meta_data( Keys::LINEPAY_RENEWAL_ATTEMPT, $attempt );
			$renewal->save();
		}
		return $renewal->get_id() . '-R' . $attempt;
	}

	private static function next_order_ref( \WC_Order $renewal ): void {
		$renewal->update_meta_data( Keys::LINEPAY_RENEWAL_ATTEMPT, max( 1, (int) $renewal->get_meta( Keys::LINEPAY_RENEWAL_ATTEMPT ) ) + 1 );
		$renewal->save();
	}

	private static function gateway() {
		return WC()->payment_gateways()->payment_gateways()[ Constants::ID ] ?? null;
	}

	/** 訂閱結束後隔一天由 CardRevocation 呼叫 revoke_on_end。 */
	public static function card_revoker( $revokers ): array {
		$revokers                  = (array) $revokers;
		$revokers[ Constants::ID ] = [ Keys::LINEPAY_REGKEY, [ self::class, 'revoke_on_end' ] ];
		return $revokers;
	}

	/** 金鑰沒有其他訂閱在用就註銷。 */
	public static function revoke_on_end( $subscription ): void {
		if ( ! $subscription instanceof \WC_Order || Constants::ID !== $subscription->get_payment_method() ) {
			return;
		}
		self::revoke( (string) $subscription->get_meta( Keys::LINEPAY_REGKEY ), $subscription, $subscription->get_id() );
	}

	public static function revoke_replaced( $subscription, $old ): void {
		$old = (array) $old;
		if ( $subscription instanceof \WC_Order && ! empty( $old[ Keys::LINEPAY_REGKEY ] ) ) {
			self::revoke( (string) $old[ Keys::LINEPAY_REGKEY ], $subscription, 0 );
		}
	}

	private static function revoke( string $reg_key, \WC_Order $subscription, int $exclude ): void {
		$gateway = self::gateway();
		if ( '' === $reg_key || ! $gateway || Subscriptions::credential_in_use( Keys::LINEPAY_REGKEY, $reg_key, $exclude ) ) {
			return;
		}
		$channel = LinePay::get_channel_info();
		if ( empty( $channel['channel_id'] ) || empty( $channel['channel_secret'] ) ) {
			CardRevocation::note_failed( $subscription );
			return;
		}
		$subscription->add_order_note(
			( new PaymentRequest( $gateway ) )->expire_regkey( $reg_key )
				? __( 'The LINE Pay automatic payment key was discarded because no subscription uses it any more.', 'moksa-for-woocommerce' )
				: __( 'The LINE Pay automatic payment key could not be discarded. It can be removed in the LINE Pay merchant center.', 'moksa-for-woocommerce' )
		);
	}

	public static function payment_meta( $meta, $subscription ) {
		$meta[ Constants::ID ] = [
			'post_meta' => [
				Keys::LINEPAY_REGKEY => [
					'value' => (string) $subscription->get_meta( Keys::LINEPAY_REGKEY ),
					'label' => __( 'LINE Pay automatic payment key (regKey)', 'moksa-for-woocommerce' ),
				],
			],
		];
		return $meta;
	}

	public static function validate_payment_meta( $meta, $subscription ): void {
		if ( '' === trim( (string) ( $meta['post_meta'][ Keys::LINEPAY_REGKEY ]['value'] ?? '' ) ) ) {
			throw new \Exception( esc_html__( 'Enter the LINE Pay automatic payment key (regKey).', 'moksa-for-woocommerce' ) );
		}
	}

	public static function update_failing_payment_method( $subscription, $renewal ): void {
		if ( ! $subscription instanceof \WC_Order || ! $renewal instanceof \WC_Order ) {
			return;
		}
		$reg_key = (string) $renewal->get_meta( Keys::LINEPAY_REGKEY );
		if ( '' !== $reg_key ) {
			$subscription->update_meta_data( Keys::LINEPAY_REGKEY, $reg_key );
			$subscription->save();
		}
	}
}
