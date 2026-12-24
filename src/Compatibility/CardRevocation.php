<?php

declare( strict_types=1 );

namespace Moksafowo\Compatibility;

use Moksafowo\Order\Lookup;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 訂閱取消或到期後，隔一天才撤銷存在金流的卡。
 *
 * 顧客可能正用同一張卡重新訂閱，付款還沒確認、新的訂閱還沒拿到卡，馬上撤銷會讓新的訂閱扣不到款。
 * 排程只帶訂閱編號：排程的參數在後台看得到，所以卡片識別碼等執行時再從訂閱讀。
 */
final class CardRevocation {

	public const HOOK        = 'moksafowo_subscription_card_revoke';
	public const RESUME_HOOK = 'moksafowo_subscription_card_revoke_resume';

	private const GROUP      = 'moksa-for-woocommerce';
	private const MAX_DELAYS = 3;
	private const BATCH      = 100;

	public static function init(): void {
		add_action( 'woocommerce_subscription_status_cancelled', [ self::class, 'on_end' ] );
		add_action( 'woocommerce_subscription_status_expired', [ self::class, 'on_end' ] );
		add_action( self::HOOK, [ self::class, 'run' ] );
		add_action( self::RESUME_HOOK, [ self::class, 'resume' ] );
		// 排在訂閱外掛的「刪除前先取消」（10）後面。
		add_action( 'woocommerce_before_delete_subscription', [ self::class, 'before_removal' ], 20 );
		add_action( 'before_delete_post', [ self::class, 'before_removal' ], 20 );
		add_action( 'woocommerce_privacy_before_remove_subscription_personal_data', [ self::class, 'before_removal' ] );
	}

	/** 啟用當下 WooCommerce 和訂閱外掛可能還沒載入，所以用 WordPress 自己的排程，晚一點再檢查。 */
	public static function schedule_resume(): void {
		if ( ! wp_next_scheduled( self::RESUME_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RESUME_HOOK );
		}
	}

	/** @param mixed $subscription */
	public static function on_end( $subscription ): void {
		if ( ! $subscription instanceof \WC_Order || '' === self::card( $subscription ) ) {
			return;
		}
		$scheduled = function_exists( 'as_schedule_single_action' ) && did_action( 'action_scheduler_init' );
		if ( ! $scheduled || doing_action( 'delete_user' ) || doing_action( 'wpmu_delete_user' ) ) {
			self::revoke( $subscription );
			return;
		}
		self::mark( $subscription->get_id(), '0' );
		self::schedule( $subscription->get_id() );
		// 直接覆蓋檔案換版本時沒有「啟用」這一步，所以趁這時也檢查有沒有漏掉的。
		self::schedule_resume();
	}

	/** @param mixed $subscription_id */
	public static function run( $subscription_id ): void {
		$subscription = self::pending( (int) $subscription_id );
		if ( ! $subscription ) {
			return;
		}
		$delays = (int) $subscription->get_meta( Keys::CARD_REVOKE_DELAYS );
		if ( ! Subscriptions::is_ended( $subscription ) ) {
			self::mark( $subscription->get_id(), '' );
			return;
		}
		$ready = self::handler( $subscription ) && ! self::awaiting_payment( $subscription );
		if ( ! $ready && $delays < self::MAX_DELAYS ) {
			self::mark( $subscription->get_id(), (string) ( $delays + 1 ) );
			self::schedule( $subscription->get_id() );
			return;
		}
		self::mark( $subscription->get_id(), '' );
		if ( $ready ) {
			self::revoke( $subscription );
			return;
		}
		$subscription->add_order_note( __( 'The saved card of this ended subscription was not removed from the payment provider, because a new order for the same subscription is still waiting for payment or the payment method is turned off. If the card is no longer needed, remove it in the payment provider\'s dashboard.', 'moksa-for-woocommerce' ) );
	}

	/** 還記著要撤銷、卻沒有排程的，重新排。 */
	public static function resume(): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		$ids = Subscriptions::active() ? Lookup::orders(
			[
				'type'            => 'shop_subscription',
				'status'          => 'all',
				'limit'           => -1,
				'return'          => 'ids',
				Lookup::QUERY_VAR => [
					'key'     => Keys::CARD_REVOKE_DELAYS,
					'compare' => 'EXISTS',
				],
			]
		) : [];
		$new = 0;
		foreach ( $ids as $id ) {
			if ( as_has_scheduled_action( self::HOOK, [ (int) $id ], self::GROUP ) ) {
				continue;
			}
			// 分批錯開，不要一次打很多請求給金流。
			as_schedule_single_action( time() + ( 1 + intdiv( $new, self::BATCH ) ) * HOUR_IN_SECONDS, self::HOOK, [ (int) $id ], self::GROUP );
			++$new;
		}
	}

	/**
	 * 訂閱要永久刪除或清除個資：之後讀不到卡片識別碼，現在就處理。
	 *
	 * @param mixed $subscription 訂閱或編號。
	 */
	public static function before_removal( $subscription ): void {
		$id = $subscription instanceof \WC_Order ? $subscription->get_id() : (int) $subscription;
		if ( doing_action( 'before_delete_post' ) && 'shop_subscription' !== get_post_type( $id ) ) {
			return;
		}
		$subscription = self::pending( $id );
		if ( ! $subscription ) {
			return;
		}
		self::mark( $id, '' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, [ $id ], self::GROUP );
		}
		// 新的訂單還在等付款時，撤錯會讓新的訂閱扣不到款，所以留著。
		if ( ! Subscriptions::is_ended( $subscription ) ) {
			return;
		}
		if ( self::awaiting_payment( $subscription ) ) {
			\Moksafowo\Logging\Logger::warning(
				'subscription-card',
				'saved card kept at the payment provider: the subscription data was removed while a new order was waiting for payment',
				[
					'subscription_id' => $id,
					'payment_method'  => $subscription->get_payment_method(),
				]
			);
			return;
		}
		self::revoke( $subscription );
	}

	private static function pending( int $id ): ?\WC_Order {
		$subscription = Subscriptions::active() && $id > 0 ? wcs_get_subscription( $id ) : null;
		return $subscription instanceof \WC_Order && '' !== (string) $subscription->get_meta( Keys::CARD_REVOKE_DELAYS ) ? $subscription : null;
	}

	/** 狀態變更的掛勾裡不能存傳進來的那個物件，另外讀一份。 */
	private static function mark( int $id, string $delays ): void {
		$fresh = wcs_get_subscription( $id );
		if ( ! $fresh ) {
			return;
		}
		if ( '' === $delays ) {
			$fresh->delete_meta_data( Keys::CARD_REVOKE_DELAYS );
		} else {
			$fresh->update_meta_data( Keys::CARD_REVOKE_DELAYS, $delays );
		}
		$fresh->save_meta_data();
	}

	/** 執行中的那個排程也算「已有排程」，所以先取消再排，同一個訂閱才只留一個。 */
	private static function schedule( int $id ): void {
		as_unschedule_all_actions( self::HOOK, [ $id ], self::GROUP );
		as_schedule_single_action( time() + DAY_IN_SECONDS, self::HOOK, [ $id ], self::GROUP );
	}

	/** @return array{0:string,1:callable}|null 卡片識別碼的欄位、撤銷的函式。 */
	private static function handler( \WC_Order $subscription ): ?array {
		/** 會把卡存在金流的付款方式：付款方式 ID => [ 卡片識別碼的欄位, 撤銷的函式 ]。 */
		$all = (array) apply_filters( 'moksafowo_subscription_card_revokers', [] );
		return $all[ $subscription->get_payment_method() ] ?? null;
	}

	private static function card( \WC_Order $subscription ): string {
		$handler = self::handler( $subscription );
		return $handler ? (string) $subscription->get_meta( $handler[0] ) : '';
	}

	/** 還有沒有別的訂閱在用由各金流檢查；同一張卡還有別的訂閱排著，就留給最後一個撤，免得撤兩次。 */
	private static function revoke( \WC_Order $subscription ): void {
		$handler = self::handler( $subscription );
		$card    = self::card( $subscription );
		if ( ! $handler || '' === $card ) {
			return;
		}
		$same = Lookup::orders(
			[
				'type'            => 'shop_subscription',
				'status'          => 'all',
				'limit'           => -1,
				Lookup::QUERY_VAR => [
					'key'   => $handler[0],
					'value' => $card,
				],
			]
		);
		foreach ( $same as $other ) {
			if ( $other->get_id() !== $subscription->get_id() && '' !== (string) $other->get_meta( Keys::CARD_REVOKE_DELAYS ) ) {
				return;
			}
		}
		try {
			( $handler[1] )( $subscription );
		} catch ( \Throwable $e ) {
			// 等待撤銷的註記已經拿掉，不會再試，所以要讓店家知道。
			self::note_failed( $subscription );
			\Moksafowo\Logging\Logger::error(
				'subscription-card',
				'removing the saved card stopped with an error',
				[
					'subscription_id' => $subscription->get_id(),
					'payment_method'  => $subscription->get_payment_method(),
				]
			);
		}
	}

	public static function note_failed( \WC_Order $subscription ): void {
		$subscription->add_order_note( __( 'A saved card that this subscription no longer uses could not be removed from the payment provider. Please remove it in the payment provider\'s dashboard. If the customer has just changed cards, make sure you remove the old one.', 'moksa-for-woocommerce' ) );
	}

	/** 顧客重新訂閱的訂單還沒付清，用的是同一個付款方式。 */
	private static function awaiting_payment( \WC_Order $subscription ): bool {
		foreach ( $subscription->get_related_orders( 'all', [ 'resubscribe' ] ) as $order ) {
			if ( $order instanceof \WC_Order && ! wcs_is_subscription( $order ) && $order->has_status( [ 'pending', 'on-hold' ] ) && $order->get_payment_method() === $subscription->get_payment_method() ) {
				return true;
			}
		}
		return false;
	}
}
