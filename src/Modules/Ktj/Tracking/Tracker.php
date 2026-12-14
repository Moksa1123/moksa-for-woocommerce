<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Tracking;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Ktj\Api\Client;
use Moksafowo\Modules\Ktj\Shipment;
use Moksafowo\Modules\Ktj\Support\Bln;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Modules\Shared\Scheduler;
use Moksafowo\Order\Lookup;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 每小時批次查貨況。
 *
 * 只撈還在途中（KTJ_OPEN = 1）、30 天內建立的訂單；常溫、低溫分開查，每次最多 100 筆。
 * 貨況沒變就不寫訂單，免得每小時觸發一次 woocommerce_update_order。
 */
final class Tracker {

	public const HOOK = 'moksafowo_ktj_tracking';

	private const GROUP        = 'moksa-for-woocommerce';
	private const POOL         = 300;
	private const CURSOR       = 'moksafowo_ktj_tracking_cursor';
	private const MAX_AGE_DAYS = 30;
	private const LOCK         = 'moksafowo_lock_ktj_tracking';
	private const CHECKED_AT   = 'moksafowo_ktj_schedule_checked_at';

	public static function init(): void {
		add_action( self::HOOK, [ __CLASS__, 'run' ] );
		if ( is_admin() ) {
			add_action( 'admin_init', [ __CLASS__, 'maybe_schedule' ] );
		}
	}

	/** 排程檢查只在後台、每 12 小時一次（時間記在自動載入的 option，不多查資料庫）；改設定時另外會檢查。 */
	public static function maybe_schedule(): void {
		$checked = (int) get_option( self::CHECKED_AT, 0 );
		if ( $checked > time() - 12 * HOUR_IN_SECONDS ) {
			return;
		}
		update_option( self::CHECKED_AT, time(), true );
		Scheduler::when_ready( [ __CLASS__, 'schedule' ] );
	}

	public static function enabled(): bool {
		return 'yes' === get_option( 'moksafowo_ktj_tracking_enabled', 'yes' );
	}

	public static function schedule(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		if ( ! self::enabled() ) {
			self::unschedule();
			return;
		}
		$pending = as_get_scheduled_actions(
			[
				'hook'     => self::HOOK,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 2,
			],
			'ids'
		);
		if ( count( $pending ) > 1 ) {
			as_unschedule_all_actions( self::HOOK, [], self::GROUP );
			$pending = [];
		}
		if ( empty( $pending ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK, [], self::GROUP, true );
		}
	}

	/** 模組或貨況追蹤開關切換時呼叫：下一次進後台就重新檢查排程。 */
	public static function reset_check(): void {
		delete_option( self::CHECKED_AT );
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, [], self::GROUP );
		}
	}

	public static function run(): void {
		if ( ! self::enabled() || ! Client::has_credentials() ) {
			return;
		}
		if ( ! Lock::acquire( self::LOCK, 10 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		try {
			// 在途的單超過一輪上限時，下一輪從上一輪最後一張的建立時間接著查，查到底再從頭，
			// 不會只查最舊的那批、新單永遠輪不到。
			$oldest = time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS;
			$cursor = max( $oldest, (int) get_option( self::CURSOR, 0 ) );
			$ids    = array_map( 'intval', self::open_orders( $cursor ) );
			if ( count( $ids ) < self::POOL && $cursor > $oldest ) {
				$ids = array_values( array_unique( array_merge( $ids, array_map( 'intval', self::open_orders( $oldest ) ) ) ) );
				$ids = array_slice( $ids, 0, self::POOL );
			}
			self::refresh( $ids );
			$last = count( $ids ) >= self::POOL ? wc_get_order( (int) end( $ids ) ) : null;
			$next = $last instanceof \WC_Order && $last->get_date_created() ? $last->get_date_created()->getTimestamp() : 0;
			if ( $next > 0 ) {
				update_option( self::CURSOR, $next, false );
			} else {
				delete_option( self::CURSOR );
			}
		} finally {
			Lock::release( self::LOCK );
		}
	}

	/**
	 * 還在追蹤的訂單，從指定建立時間起由舊到新。
	 *
	 * @return array<int,int|string>
	 */
	private static function open_orders( int $since ): array {
		return Lookup::orders(
			[
				'limit'           => self::POOL,
				'type'            => 'shop_order',
				'status'          => 'all',
				'return'          => 'ids',
				'orderby'         => 'date',
				'order'           => 'ASC',
				'date_created'    => '>=' . $since,
				Lookup::QUERY_VAR => [
					'key'   => Keys::KTJ_OPEN,
					'value' => '1',
				],
			]
		);
	}

	/**
	 * 查這些訂單的貨況並寫回。
	 *
	 * @param array<int,int> $order_ids 訂單 ID。
	 * @return array{checked:int,changed:int,errors:int}
	 */
	public static function refresh( array $order_ids ): array {
		$stats  = [
			'checked' => 0,
			'changed' => 0,
			'errors'  => 0,
		];
		$groups = [
			'ambient' => [],
			'cold'    => [],
		];
		foreach ( $order_ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order || ! Shipment::has_active( $order ) ) {
				continue;
			}
			$bln  = (string) $order->get_meta( Keys::KTJ_BLN );
			$temp = (string) $order->get_meta( Keys::KTJ_TEMPERATURE );
			if ( ! Bln::is_valid( $bln, $temp ) ) {
				continue;
			}
			$groups[ Bln::is_cold( $temp ) ? 'cold' : 'ambient' ][ $bln ] = $order;
		}

		foreach ( $groups as $group => $by_bln ) {
			foreach ( array_chunk( $by_bln, Client::TRACING_MAX, true ) as $chunk ) {
				$cold   = 'cold' === $group;
				$result = Client::tracing( array_map( 'strval', array_keys( $chunk ) ), $cold );
				if ( ! $result['ok'] ) {
					++$stats['errors'];
					continue;
				}
				$body   = map_deep( (array) ( $result['body'] ?? [] ), [ self::class, 'clean' ] );
				$latest = Parser::latest( $body, $cold );
				foreach ( $chunk as $bln => $order ) {
					++$stats['checked'];
					$bln = (string) $bln;
					if ( ! array_key_exists( $bln, $latest ) || null === $latest[ $bln ] ) {
						continue;
					}
					// 查詢期間可能被作廢或重開：重新讀訂單，單號還是這一張才寫。
					$order = wc_get_order( $order->get_id() );
					if ( ! $order instanceof \WC_Order || ! Shipment::has_active( $order ) || (string) $order->get_meta( Keys::KTJ_BLN ) !== $bln ) {
						continue;
					}
					if ( self::store( $order, $latest[ $bln ] ) ) {
						++$stats['changed'];
					}
				}
			}
		}
		if ( 'yes' === get_option( 'moksafowo_ktj_debug_log_enabled', 'no' ) ) {
			Logger::debug( 'ktj', 'tracking refresh', $stats );
		}
		return $stats;
	}

	/**
	 * 貨況有變才寫訂單。
	 *
	 * @param \WC_Order           $order 訂單。
	 * @param array<string,mixed> $event Parser::latest() 的一筆。
	 */
	private static function store( \WC_Order $order, array $event ): bool {
		$old = $order->get_meta( Keys::KTJ_TRACKING );
		$old = is_array( $old ) ? $old : [];
		if ( ( $old['code'] ?? null ) === $event['code'] && ( $old['time'] ?? null ) === $event['time'] && ( $old['type'] ?? null ) === $event['type'] && (bool) ( $old['returning'] ?? false ) === (bool) $event['returning'] ) {
			return false;
		}
		$order->update_meta_data(
			Keys::KTJ_TRACKING,
			[
				'code'       => (string) $event['code'],
				'text'       => (string) $event['text'],
				'type'       => (int) $event['type'],
				'station'    => (string) $event['station'],
				'time'       => (string) $event['time'],
				'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'status'     => (string) $event['status'],
				'returning'  => (bool) $event['returning'],
				'final'      => (bool) $event['final'],
				'delivered'  => (bool) $event['delivered'],
			]
		);
		if ( ! empty( $event['final'] ) ) {
			$order->delete_meta_data( Keys::KTJ_OPEN );
		}
		$order->save();

		// 貨態有變才改訂單狀態、留備註（同一貨態的新站所紀錄不重複寫）。
		$before = [] === $old ? '' : StatusMapper::effective( $old );
		$after  = StatusMapper::effective( $event );
		if ( '' !== $after && $before !== $after ) {
			( new StatusMapper() )->handle_status_received( $order, $after, (string) $event['text'] );
			if ( ! StatusMapper::wrote_note( $order ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: delivery status text from Kerry TJ, 2: status code */
						__( 'Kerry TJ delivery status: %1$s (code %2$s)', 'moksa-for-woocommerce' ),
						(string) $event['text'],
						(string) $event['code']
					)
				);
			}
		}
		/**
		 * 嘉里大榮貨況有更新。
		 *
		 * @param \WC_Order            $order 訂單。
		 * @param array<string,mixed> $event 最新貨況。
		 */
		do_action( 'moksafowo_ktj_tracking_updated', $order, $event );
		return true;
	}

	/** @param mixed $value 回應欄位。 */
	public static function clean( $value ) {
		return is_string( $value ) ? sanitize_text_field( $value ) : $value;
	}

	private function __construct() {}
}
