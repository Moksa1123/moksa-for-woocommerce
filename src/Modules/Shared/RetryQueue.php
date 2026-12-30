<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared;

defined( 'ABSPATH' ) || exit;

/** 背景重試：間隔逐次拉長、有次數上限，同一件事最多一筆在等。 */
final class RetryQueue {

	private const GROUP = 'moksa-for-woocommerce';

	/**
	 * 排下一次重試；回呼收到的參數是 $key 再加上「這是第幾次」。
	 *
	 * @param string            $hook    回呼的 hook。
	 * @param array<int,mixed>  $key     辨識同一件事的參數。
	 * @param int               $attempt 要排的是第幾次，從 1 開始。
	 * @param array<int,int>    $delays  每一次要等幾分鐘；個數就是次數上限。
	 * @param array<int,mixed>  $extra   接在「第幾次」後面一起交給回呼的資料。
	 * @return bool 已有一筆在等或排成功回 true；次數用完或不能排程回 false，由呼叫端通知店家。
	 */
	public static function next( string $hook, array $key, int $attempt, array $delays, array $extra = [] ): bool {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		$key = array_values( $key );
		if ( self::is_waiting( $hook, $key, count( $delays ), $extra ) ) {
			return true;
		}
		if ( ! isset( $delays[ $attempt - 1 ] ) ) {
			return false;
		}
		return (int) as_schedule_single_action( time() + $delays[ $attempt - 1 ] * MINUTE_IN_SECONDS, $hook, array_merge( $key, [ $attempt ], $extra ), self::GROUP ) > 0;
	}

	/**
	 * 同一件事是不是已經有一筆在等。
	 *
	 * @param string            $hook   回呼的 hook。
	 * @param array<int,mixed>  $key    辨識同一件事的參數。
	 * @param array<int,int>    $delays 和 next() 一樣的那組。
	 */
	public static function waiting( string $hook, array $key, array $delays ): bool {
		return function_exists( 'as_get_scheduled_actions' ) && self::is_waiting( $hook, array_values( $key ), count( $delays ), [] );
	}

	/** 只看等待中的：正在執行的就是呼叫端自己，算進去會讓下一次排不進去。 */
	private static function is_waiting( string $hook, array $key, int $max, array $extra ): bool {
		$variants = [ $key ];
		for ( $i = 1; $i <= $max; $i++ ) {
			$variants[] = array_merge( $key, [ $i ], $extra );
		}
		foreach ( $variants as $args ) {
			$found = as_get_scheduled_actions(
				[
					'hook'     => $hook,
					'args'     => $args,
					'group'    => self::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				],
				'ids'
			);
			if ( ! empty( $found ) ) {
				return true;
			}
		}
		return false;
	}

	private function __construct() {}
}
