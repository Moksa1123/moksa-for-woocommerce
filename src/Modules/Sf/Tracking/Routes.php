<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Tracking;

use Moksafowo\Modules\Sf\Api\RouteCodes;
use Moksafowo\Modules\Sf\Config;
use Moksafowo\Modules\Sf\Shipment;
use Moksafowo\Modules\Shared\Gateways\PaidOrder;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Lookup;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 路由（推送或手動查詢）寫進訂單：最新一筆存成貨況、照設定改訂單狀態，異常、退回留備註。
 */
final class Routes {

	/** 去重用的 trackUniqueId 每張訂單留幾筆。 */
	private const SEEN_MAX = 60;

	/** 每張訂單的順豐操作鎖（後台按鈕與推送共用）。 */
	public const LOCK_PREFIX = 'moksafowo_lock_sf_order_';

	/** 鎖的過期秒數：要大於後台動作最長的時間（建單逾時加查單），兩邊一樣，才不會把對方還在用的鎖當成殘留搶走。 */
	public const LOCK_SECONDS = 120;

	/**
	 * 一筆路由轉成內部格式；缺運單號或操作碼回 null。
	 *
	 * @param mixed $item 推送或查詢回來的一筆。
	 * @return array{waybill:string,id:string,code:string,status:string,text:string,station:string,time:int}|null
	 */
	public static function normalize( $item ): ?array {
		if ( ! is_array( $item ) ) {
			return null;
		}
		$waybill = is_scalar( $item['sfWaybillNo'] ?? null ) ? trim( (string) $item['sfWaybillNo'] ) : '';
		$code    = is_scalar( $item['opCode'] ?? null ) ? trim( (string) $item['opCode'] ) : '';
		if ( '' === $waybill || 1 !== preg_match( '/^[A-Za-z0-9]{1,10}$/', $code ) || 1 !== preg_match( '/^[A-Za-z0-9]{6,32}$/', $waybill ) ) {
			return null;
		}
		$text = '';
		foreach ( [ 'trackOutRemark', 'trackRemark', 'opCodeTranslation', 'remark' ] as $field ) {
			if ( is_scalar( $item[ $field ] ?? null ) && '' !== trim( (string) $item[ $field ] ) ) {
				$text = trim( (string) $item[ $field ] );
				break;
			}
		}
		$attach = $item['extendAttach4'] ?? ( $item['otherInfo'] ?? '' );
		return [
			'waybill' => $waybill,
			'id'      => is_scalar( $item['trackUniqueId'] ?? null ) ? substr( sanitize_text_field( (string) $item['trackUniqueId'] ), 0, 64 ) : '',
			'code'    => $code,
			'status'  => RouteCodes::status( $code, $attach ),
			'text'    => mb_substr( sanitize_text_field( $text ), 0, 200 ),
			'station' => is_scalar( $item['trackAddr'] ?? null ) ? mb_substr( sanitize_text_field( (string) $item['trackAddr'] ), 0, 60 ) : '',
			'time'    => self::time( is_scalar( $item['localTm'] ?? null ) ? (string) $item['localTm'] : '', is_scalar( $item['gmt'] ?? null ) ? (string) $item['gmt'] : '' ),
		];
	}

	/**
	 * 「yyyy-MM-dd HH:mm:ss」＋「GMT+08:00」→ Unix 時間；看不懂回 0。
	 *
	 * @param string $local 當地時間。
	 * @param string $gmt   時區。
	 */
	public static function time( string $local, string $gmt ): int {
		if ( 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})$/', trim( $local ), $m ) ) {
			return 0;
		}
		$offset = '+08:00';
		if ( 1 === preg_match( '/GMT([+-])(\d{1,2}):?(\d{2})/', $gmt, $z ) ) {
			$offset = $z[1] . str_pad( $z[2], 2, '0', STR_PAD_LEFT ) . ':' . $z[3];
		}
		$ts = strtotime( $m[1] . 'T' . $m[2] . $offset );
		return false === $ts ? 0 : $ts;
	}

	/**
	 * 把同一張運單的路由寫進訂單。
	 *
	 * @param \WC_Order                       $order  訂單（呼叫端確認過運單號是這張訂單的）。
	 * @param array<int,array<string,mixed>> $events normalize() 過的路由，同一個運單號。
	 * @return bool 有新的路由。
	 */
	public static function apply( \WC_Order $order, array $events ): bool {
		$seen    = $order->get_meta( Keys::SF_ROUTE_IDS );
		$seen    = is_array( $seen ) ? array_values( array_filter( $seen, 'is_string' ) ) : [];
		$current = $order->get_meta( Keys::SF_TRACKING );
		$current = is_array( $current ) ? $current : [];
		$before  = self::effective( $current );
		$fresh   = [];
		foreach ( $events as $e ) {
			// 手動查詢的路由沒有 trackUniqueId：用內容算一個鍵去重，時間解析不出來的也不會每查一次就重寫。
			$key = '' !== $e['id'] ? $e['id'] : 'h' . substr( md5( $e['code'] . '|' . $e['text'] . '|' . $e['station'] . '|' . $e['time'] ), 0, 16 );
			if ( in_array( $key, $seen, true ) ) {
				continue;
			}
			$fresh[] = $e;
			$seen[]  = $key;
		}
		if ( [] === $fresh ) {
			return false;
		}
		usort( $fresh, static fn( array $a, array $b ): int => $a['time'] <=> $b['time'] );

		$returning = ! empty( $current['returning'] );
		$mapper    = new StatusMapper();
		foreach ( $fresh as $e ) {
			if ( RouteCodes::UNKNOWN === $e['status'] ) {
				Config::log(
					'unknown route code',
					[
						'order' => $order->get_id(),
						'code'  => $e['code'],
					],
					true
				);
			}
			if ( RouteCodes::RETURNING === $e['status'] ) {
				$returning = true;
			}
			if ( $e['time'] < (int) ( $current['time'] ?? 0 ) ) {
				continue;
			}
			$current = [
				'status'      => $e['status'],
				'code'        => $e['code'],
				'text'        => $e['text'],
				'station'     => $e['station'],
				'time'        => $e['time'],
				'returning'   => $returning,
				'received_at' => time(),
			];
		}
		// 比目前貨況舊的「退回中」也要記下退回旗標：送達之後才收到較早的退回路由，仍要當成退回處理。
		if ( [] !== $current ) {
			$current['returning'] = $returning;
		}
		$order->update_meta_data( Keys::SF_TRACKING, $current );
		$order->update_meta_data( Keys::SF_ROUTE_IDS, array_slice( $seen, -self::SEEN_MAX ) );
		$order->save();

		$after = self::effective( $current );
		if ( $after === $before ) {
			// 貨況（含退回旗標、時間）都沒變：不重複留備註、不再改訂單狀態。
			return true;
		}
		$status = $after[0];
		if ( in_array( $status, [ RouteCodes::EXCEPTION, RouteCodes::RETURNING ], true ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: route description, 2: route code */
					__( 'SF Express: %1$s (code %2$s)', 'moksa-for-woocommerce' ),
					'' !== $current['text'] ? $current['text'] : $status,
					$current['code']
				)
			);
		} elseif ( ! in_array( $status, [ RouteCodes::HISTORY, RouteCodes::UNKNOWN ], true ) ) {
			$mapper->handle_status_received( $order, $status, (string) $current['text'] );
		}
		return true;
	}

	/** 清掉這張訂單的快取（文章表、HPOS）並重讀 meta。 */
	public static function reload( \WC_Order $order ): \WC_Order {
		$fresh = PaidOrder::reload( $order );
		$fresh->read_meta_data( true );
		return $fresh;
	}

	/**
	 * 貨況的比較鍵：實際要處理的狀態（送達＋退回＝已退回）、代碼、時間。
	 *
	 * @param array<string,mixed> $tracking 貨況 meta。
	 * @return array{0:string,1:string,2:int}
	 */
	private static function effective( array $tracking ): array {
		$status = (string) ( $tracking['status'] ?? '' );
		if ( RouteCodes::DELIVERED === $status && ! empty( $tracking['returning'] ) ) {
			$status = StatusMapper::RETURNED;
		}
		return [ $status, (string) ( $tracking['code'] ?? '' ), (int) ( $tracking['time'] ?? 0 ) ];
	}

	/**
	 * 推送或查詢回來的一批路由，依運單號分給訂單。只更新本站開過、還有效的運單。
	 *
	 * @param array<int,array<string,mixed>> $events normalize() 過的路由。
	 * @return array{updated:int,unknown:int}
	 * @throws \RuntimeException 訂單正被別的請求處理（拿不到鎖），接收端回暫時失敗讓順豐重送.
	 */
	public static function dispatch_to_orders( array $events ): array {
		$by = [];
		foreach ( $events as $e ) {
			$by[ $e['waybill'] ][] = $e;
		}
		$stats = [
			'updated' => 0,
			'unknown' => 0,
		];
		foreach ( $by as $waybill => $list ) {
			$order = self::find_order( (string) $waybill );
			if ( null === $order ) {
				++$stats['unknown'];
				continue;
			}
			// 和後台按鈕（建單、取消、查詢）同一把鎖：同時兩包推送、或推送遇上取消，不會互相蓋掉。
			// 拿不到鎖就丟例外，接收端回暫時失敗讓順豐重送（已寫過的靠 trackUniqueId 去重）。
			$lock = self::LOCK_PREFIX . $order->get_id();
			if ( ! Lock::acquire_wait( $lock, self::LOCK_SECONDS, 10, 300 ) ) {
				throw new \RuntimeException( 'order busy' );
			}
			try {
				// 鎖住後清快取重讀：鎖住前讀到的可能是別的請求（例如取消）寫入之前的舊內容。
				$order = self::reload( $order );
				if ( ! Shipment::has_active( $order ) || ! hash_equals( (string) $order->get_meta( Keys::SF_WAYBILL ), (string) $waybill ) ) {
					++$stats['unknown'];
					continue;
				}
				if ( self::apply( $order, $list ) ) {
					++$stats['updated'];
				}
			} finally {
				Lock::release( $lock );
			}
		}
		return $stats;
	}

	/** 用運單號找本站有效運單的訂單。 */
	public static function find_order( string $waybill ): ?\WC_Order {
		$id = Lookup::by_meta( Keys::SF_WAYBILL, $waybill );
		if ( null === $id ) {
			return null;
		}
		$order = wc_get_order( $id );
		return $order instanceof \WC_Order && Shipment::has_active( $order ) && hash_equals( (string) $order->get_meta( Keys::SF_WAYBILL ), $waybill ) ? $order : null;
	}
}
