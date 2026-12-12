<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Webhook;

use Moksafowo\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * 貨態補查排程：IPN 掉一次訂單就永遠卡在舊狀態，所以每小時查卡住的訂單，
 * 走跟 IPN 同一條 StatusMapper。只讀物流商查詢 API。
 */
final class StatusReconciler {

	public const HOOK      = 'moksafowo_shipping_reconcile_statuses';
	public const OPT_ON    = 'moksafowo_shipping_reconcile_enabled';
	public const OPT_HOURS = 'moksafowo_shipping_reconcile_min_hours';

	/** 一次最多查幾筆，避免打爆物流商 API 或逾時。 */
	private const BATCH = 30;

	private const STUCK_STATUSES = [ 'processing', 'moksa-shipped', 'moksa-cvs-arrived' ];

	public static function init(): void {
		add_action( self::HOOK, [ __CLASS__, 'run' ] );
		add_action( 'init', [ __CLASS__, 'maybe_schedule' ] );
	}

	public static function enabled(): bool {
		return 'yes' === get_option( self::OPT_ON, 'yes' );
	}

	/** 太短會在 IPN 送達前就搶著查，白耗物流商配額。 */
	public static function min_hours(): int {
		return max( 1, (int) get_option( self::OPT_HOURS, 6 ) );
	}

	public static function maybe_schedule(): void {
		if ( ! self::enabled() ) {
			self::unschedule();
			return;
		}
		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			// 併發時可能排出兩筆循環，多的全取消、重排一筆。
			$pending = as_get_scheduled_actions(
				[
					'hook'     => self::HOOK,
					'group'    => 'moksa-for-woocommerce',
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 2,
				],
				'ids'
			);
			if ( count( $pending ) > 1 ) {
				as_unschedule_all_actions( self::HOOK, [], 'moksa-for-woocommerce' );
				$pending = [];
			}
			if ( empty( $pending ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK, [], 'moksa-for-woocommerce', true );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, [], 'moksa-for-woocommerce' );
		}
		$ts = wp_next_scheduled( self::HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::HOOK );
		}
	}

	/**
	 * 各物流用 moksafowo_shipping_reconcilers 掛 ( \WC_Order ): bool 補查器，
	 * 並把建過物流單的 meta key 掛進 moksafowo_shipping_reconcile_meta_keys。
	 *
	 * @return array<string,callable>
	 */
	private static function reconcilers(): array {
		$out = [];
		foreach ( (array) apply_filters( 'moksafowo_shipping_reconcilers', [] ) as $slug => $cb ) {
			if ( is_callable( $cb ) ) {
				$out[ (string) $slug ] = $cb;
			}
		}
		return $out;
	}

	/** 候選池上限：一輪只查 BATCH 筆，多撈才能跳過剛查過的。 */
	private const POOL = 300;

	/** 再舊的多半是沒出貨的單，查了白耗配額。 */
	private const MAX_AGE_DAYS = 30;

	private const THROTTLE_PREFIX = 'moksafowo_ship_rc_';

	public static function run(): void {
		if ( ! self::enabled() ) {
			return;
		}
		$reconcilers = self::reconcilers();
		if ( empty( $reconcilers ) ) {
			return;
		}

		$cutoff = time() - ( self::min_hours() * HOUR_IN_SECONDS );
		$query  = [
			'limit'         => self::POOL,
			'type'          => 'shop_order',
			'status'        => self::STUCK_STATUSES,
			'orderby'       => 'modified',
			'order'         => 'ASC',
			// 要傳 timestamp：字串會被 WC 用網站時區解讀，門檻就偏掉了。
			'date_modified' => '<' . $cutoff,
			'date_created'  => '>' . ( time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS ),
			'return'        => 'ids',
		];
		// 沒建物流單的訂單會長期佔滿候選池，真正卡住的輪不到。
		$meta_keys = array_values( array_filter( (array) apply_filters( 'moksafowo_shipping_reconcile_meta_keys', [] ), 'is_string' ) );
		if ( ! empty( $meta_keys ) ) {
			$meta_query = [ 'relation' => 'OR' ];
			foreach ( $meta_keys as $key ) {
				$meta_query[] = [
					'key'     => $key,
					'compare' => 'EXISTS',
				];
			}
			$query[ \Moksafowo\Order\Lookup::QUERY_VAR ] = $meta_query;
		}
		$ids = \Moksafowo\Order\Lookup::orders( $query );
		if ( empty( $ids ) ) {
			return;
		}

		// 節流記在暫存不寫訂單（寫訂單會觸發 webhook），所以 date_modified 不動，要多撈並跳過節流中的。
		$throttle = self::min_hours() * HOUR_IN_SECONDS;
		$checked  = 0;
		foreach ( $ids as $id ) {
			if ( $checked >= self::BATCH ) {
				break;
			}
			if ( false !== get_transient( self::THROTTLE_PREFIX . $id ) ) {
				continue;
			}
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$handled = false;
			foreach ( $reconcilers as $slug => $cb ) {
				try {
					if ( $cb( $order ) ) {
						++$checked;
						$handled = true;
						set_transient( self::THROTTLE_PREFIX . $id, time(), $throttle );
						break;
					}
				} catch ( \Throwable $e ) {
					// 一筆失敗不能讓整批停擺；也記節流，免得每輪重撞同一筆。
					set_transient( self::THROTTLE_PREFIX . $id, time(), $throttle );
					Logger::info(
						'shipping-reconcile',
						'reconciler threw',
						[
							'provider' => $slug,
							'order_id' => $id,
							'msg'      => $e->getMessage(),
						]
					);
				}
			}
			// 沒有任何補查器接手的單也記節流，下一輪才會輪到後面的訂單。
			if ( ! $handled ) {
				set_transient( self::THROTTLE_PREFIX . $id, time(), $throttle );
			}
		}

		if ( $checked > 0 ) {
			Logger::info(
				'shipping-reconcile',
				'batch done',
				[
					'pool'    => count( $ids ),
					'queried' => $checked,
				]
			);
		}
	}
}
