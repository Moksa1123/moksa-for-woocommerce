<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ecpay;

use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Ecpay\Api\BindHandler;
use Moksafowo\Modules\Ecpay\Api\Ecpg;
use Moksafowo\Modules\Ecpay\Api\Helper;
use Moksafowo\Modules\Ecpay\Gateways\CreditBind;
use Moksafowo\Modules\Shared\Gateways\RenewalCharge;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 續扣：官方規定授權被拒後不可再對同一 BindCardID 授權，所以記下被拒，等顧客綁新卡才清。 */
final class SubscriptionRenewal {

	private const CARD_META = [ Keys::ECPAY_BIND_CARD_ID, Keys::ECPAY_BIND_MEMBER_ID, Keys::ECPAY_CARD_LAST4, Keys::ECPAY_BIND_DECLINED ];

	private const RTN_PENDING = 10300066;

	/** 卡片失效或額度不足的代碼才標記被拒；其他錯誤照一般失敗，WCS 可重試。 */
	private const DECLINE_CODES = [ 10100248, 10100251, 10100252, 10100254, 10100255, 10100256 ];

	public static function boot(): void {
		if ( ! Subscriptions::active() ) {
			return;
		}
		add_action( 'woocommerce_scheduled_subscription_payment_' . CreditBind::GATEWAY_ID, [ self::class, 'charge' ], 10, 2 );
		add_filter( 'moksafowo_subscription_copied_meta_keys', [ self::class, 'copied_meta_keys' ] );
		add_filter( 'woocommerce_subscription_payment_meta', [ self::class, 'payment_meta' ], 10, 2 );
		add_action( 'woocommerce_subscription_validate_payment_meta_' . CreditBind::GATEWAY_ID, [ self::class, 'validate_payment_meta' ], 10, 2 );
		add_action( 'woocommerce_subscription_failing_payment_method_updated_' . CreditBind::GATEWAY_ID, [ self::class, 'update_failing_payment_method' ], 10, 2 );
		add_filter( 'moksafowo_subscription_card_revokers', [ self::class, 'card_revoker' ] );
		add_action( 'moksafowo_subscription_credentials_replaced', [ self::class, 'revoke_replaced' ], 10, 2 );
		// 綁卡成功才切換付款方式。
		add_filter( 'moksafowo_subscription_delayed_change_gateways', [ self::class, 'delayed_change_gateway' ] );
		add_action( 'woocommerce_account_view-subscription_endpoint', [ CreditBind::class, 'render_change_form' ], 5 );
		add_action( 'template_redirect', [ Subscriptions::class, 'drop_premature_change_notice' ] );
		add_action( 'template_redirect', [ Subscriptions::class, 'card_change_result_notice' ] );
	}

	public static function delayed_change_gateway( $ids ): array {
		$ids   = (array) $ids;
		$ids[] = CreditBind::GATEWAY_ID;
		return $ids;
	}


	public static function copied_meta_keys( $keys ): array {
		return array_merge( (array) $keys, self::CARD_META );
	}

	public static function charge( $amount, $renewal ): void {
		RenewalCharge::run(
			$renewal,
			static fn( \WC_Order $order ) => self::send( $order )
		);
	}

	private static function send( \WC_Order $renewal ): void {
		$bind_card_id = (string) $renewal->get_meta( Keys::ECPAY_BIND_CARD_ID );
		$member_id    = (string) $renewal->get_meta( Keys::ECPAY_BIND_MEMBER_ID );
		if ( '' === $bind_card_id || '' === $member_id ) {
			$renewal->update_status( 'failed', __( 'ECPay renewal failed: no saved card is linked to this subscription.', 'moksa-for-woocommerce' ) );
			return;
		}
		// 被拒標記可能只在訂閱上。
		$declined = '' !== (string) $renewal->get_meta( Keys::ECPAY_BIND_DECLINED );
		foreach ( Subscriptions::subscriptions_for( $renewal ) as $subscription ) {
			$declined = $declined || (
				'' !== (string) $subscription->get_meta( Keys::ECPAY_BIND_DECLINED )
				&& $bind_card_id === (string) $subscription->get_meta( Keys::ECPAY_BIND_CARD_ID )
			);
		}
		if ( $declined ) {
			$renewal->update_status( 'failed', __( 'ECPay renewal skipped: this saved card was declined before, and ECPay does not allow charging it again. Ask the customer to pay this order and save a new card.', 'moksa-for-woocommerce' ) );
			return;
		}

		$mtn = Helper::generate_merchant_trade_no( $renewal->get_id() );
		$renewal->update_meta_data( Keys::ECPAY_MERCHANT_TRADE_NO, $mtn );
		$renewal->save();
		RenewalCharge::begin( $renewal, $mtn );
		$resp     = Ecpg::pay_with_card_id(
			[
				'PlatformID'   => '',
				'MerchantID'   => Helper::merchant_id(),
				'BindCardID'   => $bind_card_id,
				'OrderInfo'    => [
					'MerchantTradeDate' => current_time( 'Y/m/d H:i:s' ),
					'MerchantTradeNo'   => $mtn,
					'TotalAmount'       => (int) round( (float) $renewal->get_total() ),
					'ReturnURL'         => home_url( '/wc-api/moksafowo_ecpay_bind_notify' ),
					'TradeDesc'         => BindHandler::item_name( $renewal ),
					'ItemName'          => BindHandler::item_name( $renewal ),
				],
				'ConsumerInfo' => BindHandler::consumer_info( $renewal, $member_id ),
				'Need3D'       => 0,
			]
		);
		$data     = $resp['data'];
		$rtn_code = (int) ( $data['RtnCode'] ?? 0 );

		// 不知道有沒有扣到（連線失敗、解不開、待確認）：先保留，避免重試時重複授權。
		$unreadable = 1 === $resp['trans_code'] && empty( $data );
		$odd        = $resp['ok'] && '1' !== (string) ( $data['OrderInfo']['TradeStatus'] ?? '' );
		if ( -1 === $resp['trans_code'] || $unreadable || $odd || self::RTN_PENDING === $rtn_code ) {
			$renewal->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: ECPay merchant trade number, 2: message */
					__( 'The ECPay renewal charge (trade number %1$s) is not confirmed yet: %2$s. Check it in the ECPay dashboard before charging again.', 'moksa-for-woocommerce' ),
					$mtn,
					$resp['message']
				)
			);
			return;
		}

		if ( $resp['ok'] && '1' === (string) ( $data['OrderInfo']['TradeStatus'] ?? '' ) ) {
			BindHandler::apply_result( $renewal, $data, false, true );
			return;
		}

		if ( ! in_array( $rtn_code, self::DECLINE_CODES, true ) ) {
			$renewal->update_status(
				'failed',
				sprintf(
					/* translators: 1: ECPay message, 2: code */
					__( 'The ECPay renewal charge failed: %1$s (code %2$d).', 'moksa-for-woocommerce' ),
					$resp['message'],
					$rtn_code
				)
			);
			return;
		}

		// 卡片被拒：記下來，之後的重試不再對這張卡授權。
		$renewal->update_meta_data( Keys::ECPAY_BIND_DECLINED, current_time( 'mysql' ) );
		$renewal->save();
		foreach ( Subscriptions::subscriptions_for( $renewal ) as $subscription ) {
			$subscription->update_meta_data( Keys::ECPAY_BIND_DECLINED, current_time( 'mysql' ) );
			$subscription->save();
		}
		$renewal->update_status(
			'failed',
			sprintf(
				/* translators: 1: ECPay message, 2: code */
				__( 'The ECPay renewal charge was declined: %1$s (code %2$d). This card will not be charged again; ask the customer to pay this order and save a new card.', 'moksa-for-woocommerce' ),
				$resp['message'],
				$rtn_code
			)
		);
	}

	/** 訂閱結束後隔一天由 CardRevocation 呼叫 revoke_on_end。 */
	public static function card_revoker( $revokers ): array {
		$revokers                           = (array) $revokers;
		$revokers[ CreditBind::GATEWAY_ID ] = [ Keys::ECPAY_BIND_CARD_ID, [ self::class, 'revoke_on_end' ] ];
		return $revokers;
	}

	/** 綁定卡沒有其他訂閱在用就刪除（每位會員最多綁 5 張）。 */
	public static function revoke_on_end( $subscription ): void {
		if ( ! $subscription instanceof \WC_Order || CreditBind::GATEWAY_ID !== $subscription->get_payment_method() ) {
			return;
		}
		self::revoke( (string) $subscription->get_meta( Keys::ECPAY_BIND_CARD_ID ), $subscription, $subscription->get_id() );
	}

	public static function revoke_replaced( $subscription, $old ): void {
		$old = (array) $old;
		if ( $subscription instanceof \WC_Order && ! empty( $old[ Keys::ECPAY_BIND_CARD_ID ] ) ) {
			self::revoke( (string) $old[ Keys::ECPAY_BIND_CARD_ID ], $subscription, 0 );
		}
	}

	private static function revoke( string $bind_card_id, \WC_Order $subscription, int $exclude ): void {
		if ( '' === $bind_card_id || Subscriptions::credential_in_use( Keys::ECPAY_BIND_CARD_ID, $bind_card_id, $exclude ) ) {
			return;
		}
		$resp = Ecpg::delete_bind_card( $bind_card_id );
		$subscription->add_order_note(
			$resp['ok']
				? __( 'The saved card was deleted from ECPay because no subscription uses it any more.', 'moksa-for-woocommerce' )
				/* translators: %s: ECPay message */
				: sprintf( __( 'The saved card could not be deleted from ECPay: %s', 'moksa-for-woocommerce' ), $resp['message'] )
		);
	}

	public static function payment_meta( $meta, $subscription ) {
		$meta[ CreditBind::GATEWAY_ID ] = [
			'post_meta' => [
				Keys::ECPAY_BIND_CARD_ID   => [
					'value' => (string) $subscription->get_meta( Keys::ECPAY_BIND_CARD_ID ),
					'label' => __( 'ECPay saved card ID (BindCardID)', 'moksa-for-woocommerce' ),
				],
				Keys::ECPAY_BIND_MEMBER_ID => [
					'value' => (string) $subscription->get_meta( Keys::ECPAY_BIND_MEMBER_ID ),
					'label' => __( 'ECPay member ID (MerchantMemberID)', 'moksa-for-woocommerce' ),
				],
			],
		];
		return $meta;
	}

	public static function validate_payment_meta( $meta, $subscription ): void {
		foreach ( [ Keys::ECPAY_BIND_CARD_ID, Keys::ECPAY_BIND_MEMBER_ID ] as $key ) {
			if ( '' === trim( (string) ( $meta['post_meta'][ $key ]['value'] ?? '' ) ) ) {
				throw new \Exception( esc_html__( 'Enter both the ECPay saved card ID and member ID.', 'moksa-for-woocommerce' ) );
			}
		}
		// 商家換了卡，不沿用舊卡的被拒紀錄。
		if ( $subscription instanceof \WC_Order && (string) $subscription->get_meta( Keys::ECPAY_BIND_CARD_ID ) !== (string) $meta['post_meta'][ Keys::ECPAY_BIND_CARD_ID ]['value'] ) {
			$subscription->update_meta_data( Keys::ECPAY_BIND_DECLINED, '' );
		}
	}

	public static function update_failing_payment_method( $subscription, $renewal ): void {
		if ( ! $subscription instanceof \WC_Order || ! $renewal instanceof \WC_Order ) {
			return;
		}
		foreach ( self::CARD_META as $key ) {
			$subscription->update_meta_data( $key, (string) $renewal->get_meta( $key ) );
		}
		$subscription->save();
	}
}
