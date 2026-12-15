<?php

declare( strict_types=1 );

namespace Moksafowo\Order;

defined( 'ABSPATH' ) || exit;

/**
 * 依訂單 meta 反查訂單，條件放在 self::QUERY_VAR。傳統文章表會丟掉 meta_query，所以 HPOS 和 CPT 各自轉換。
 * 一律經過 orders()：filter 沒掛上時 WC 會忽略條件，反查會抓到隨便一張單。
 */
final class Lookup {

	public const QUERY_VAR = 'moksafowo_meta';

	// 條件有沒有真的被轉換（filter 被別的外掛拿掉時為 false）。
	private static bool $translated = false;

	/** WP_Query 版（其他外掛的自訂文章類型）。 */
	public static function translate_posts( \WP_Query $query ): void {
		$clause = $query->get( self::QUERY_VAR );
		if ( ! is_array( $clause ) || [] === $clause ) {
			return;
		}
		$meta   = $query->get( 'meta_query' );
		$meta   = is_array( $meta ) ? $meta : [];
		$meta[] = $clause;
		$query->set( 'meta_query', $meta );
		self::$translated = true;
		$query->set( self::QUERY_VAR, '' );
	}

	/**
	 * 查詢前確保轉換 filter 都在（外掛啟動時已登記訂單查詢的兩個；WP_Query 的 pre_get_posts
	 * 只有 posts() 用得到，在這裡才登記，免得每個 WP_Query 都載入這個類別）。
	 */
	public static function register(): void {
		if ( false === has_filter( 'woocommerce_order_query_args', [ self::class, 'translate' ] ) ) {
			add_filter( 'woocommerce_order_query_args', [ self::class, 'translate' ] );
		}
		if ( false === has_filter( 'woocommerce_order_data_store_cpt_get_orders_query', [ self::class, 'translate_cpt' ] ) ) {
			add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', [ self::class, 'translate_cpt' ], 10, 2 );
		}
		if ( false === has_action( 'pre_get_posts', [ self::class, 'translate_posts' ] ) ) {
			add_action( 'pre_get_posts', [ self::class, 'translate_posts' ] );
		}
	}

	public static function posts( array $args ): array {
		self::register();
		self::$translated = false;
		$found            = get_posts( $args );
		return self::guard( $args, $found );
	}

	public static function translate( $args ) {
		if ( ! is_array( $args ) || ! self::hpos() ) {
			return $args;
		}
		return self::to_meta_query( $args );
	}

	public static function to_meta_query( array $args ): array {
		if ( ! isset( $args[ self::QUERY_VAR ] ) ) {
			return $args;
		}
		$clause = (array) $args[ self::QUERY_VAR ];
		unset( $args[ self::QUERY_VAR ] );
		if ( [] !== $clause ) {
			$args['meta_query'][] = $clause;
		}
		self::$translated = true;
		return $args;
	}

	public static function translate_cpt( $wp_query_args, $query_vars ) {
		if ( ! is_array( $wp_query_args ) || ! is_array( $query_vars ) || ! isset( $query_vars[ self::QUERY_VAR ] ) ) {
			return $wp_query_args;
		}
		unset( $wp_query_args[ self::QUERY_VAR ] );
		$wp_query_args[ self::QUERY_VAR ] = $query_vars[ self::QUERY_VAR ];
		return self::to_meta_query( $wp_query_args );
	}

	private static function hpos(): bool {
		return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	public static function orders( array $args ): array {
		self::register();
		self::$translated = false;
		$found            = wc_get_orders( $args );
		return self::guard( $args, is_array( $found ) ? $found : [] );
	}

	/** 條件沒被轉換時寧可回空，不回不相干的訂單。 */
	private static function guard( array $args, array $found ): array {
		if ( isset( $args[ self::QUERY_VAR ] ) && [] !== (array) $args[ self::QUERY_VAR ] && ! self::$translated ) {
			\Moksafowo\Logging\Logger::warning( 'order-lookup', 'meta condition was not applied to the order query — returning no result', [ 'condition' => $args[ self::QUERY_VAR ] ] );
			return [];
		}
		return $found;
	}

	/** 不限狀態；抓到後再比對一次值，防條件沒套上時抓錯單。 */
	public static function by_meta( string $meta_key, string $meta_value ): ?int {
		if ( '' === $meta_value || '' === $meta_key ) {
			return null;
		}
		$found = self::orders(
			[
				'limit'         => 1,
				'return'        => 'ids',
				// 停在 moksa-* 自訂狀態的訂單不在預設範圍內。
				'status'        => 'all',
				self::QUERY_VAR => self::equals( $meta_key, $meta_value ),
			]
		);
		if ( empty( $found ) ) {
			return null;
		}
		$order = wc_get_order( (int) $found[0] );
		if ( ! $order instanceof \WC_Abstract_Order || (string) $order->get_meta( $meta_key ) !== $meta_value ) {
			return null;
		}
		return (int) $found[0];
	}

	public static function equals( string $meta_key, string $meta_value ): array {
		return [
			'key'   => $meta_key,
			'value' => $meta_value,
		];
	}

	private function __construct() {}
}
