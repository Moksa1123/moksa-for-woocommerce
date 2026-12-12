<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup\Index;

defined( 'ABSPATH' ) || exit;

// 每個號碼一個 term（名稱 {field}:{num}）掛到訂單 ID；三個 field 互不為後綴，所以雙邊 LIKE 實際就是前綴比對。
final class TermIndex {

	public const TAXONOMY       = 'moksafowo_order_ref';
	public const STORAGE_OPTION = 'moksafowo_order_lookup_storage';
	public const LEGACY         = 'legacy';
	public const TERMS          = 'terms';
	public const ENABLED_OPTION = 'moksafowo_order_lookup_index_enabled';

	public static function is_enabled(): bool {
		return 'yes' === get_option( self::ENABLED_OPTION, 'no' );
	}

	public static function boot(): void {
		if ( did_action( 'init' ) ) {
			self::register();
			return;
		}
		if ( false === has_action( 'init', [ self::class, 'register' ] ) ) {
			add_action( 'init', [ self::class, 'register' ] );
		}
	}

	public static function register(): void {
		if ( taxonomy_exists( self::TAXONOMY ) ) {
			return;
		}
		register_taxonomy(
			self::TAXONOMY,
			'shop_order',
			[
				'public'                => false,
				'publicly_queryable'    => false,
				'show_ui'               => false,
				'show_in_menu'          => false,
				'show_in_nav_menus'     => false,
				'show_in_rest'          => false,
				'show_tagcloud'         => false,
				'show_admin_column'     => false,
				'hierarchical'          => false,
				'rewrite'               => false,
				'query_var'             => false,
				// 物件是訂單 ID，不一定是文章（HPOS）：照關聯數計數，不看文章狀態。
				'update_count_callback' => '_update_generic_term_count',
				// 號碼是交易資料：XML-RPC 等介面列 term 要店長權限（預設投稿者就能列）。
				'capabilities'          => [
					'manage_terms' => 'manage_woocommerce',
					'edit_terms'   => 'manage_woocommerce',
					'delete_terms' => 'manage_woocommerce',
					'assign_terms' => 'manage_woocommerce',
				],
			]
		);
	}

	public static function storage(): string {
		// 沒有這個設定就當作還沒建好。
		return self::TERMS === (string) get_option( self::STORAGE_OPTION, '' ) ? self::TERMS : self::LEGACY;
	}

	public static function uses_terms(): bool {
		return self::TERMS === self::storage();
	}

	public static function replace_order( int $order_id, array $pairs ): void {
		if ( $order_id <= 0 ) {
			return;
		}
		self::register();
		$names = [];
		foreach ( $pairs as $p ) {
			$name = self::term_name( (string) $p['field'], (string) $p['num'] );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		$before = wp_get_object_terms( $order_id, self::TAXONOMY, [ 'fields' => 'ids' ] );
		$ids    = [];
		foreach ( array_unique( $names ) as $name ) {
			$tid = self::term_id_for( $name );
			if ( $tid > 0 ) {
				$ids[] = $tid;
			}
		}
		wp_set_object_terms( $order_id, $ids, self::TAXONOMY, false );
		self::delete_orphans( is_array( $before ) ? array_map( 'intval', $before ) : [] );
	}

	public static function delete_order( int $order_id ): void {
		if ( $order_id <= 0 ) {
			return;
		}
		self::register();
		$before = wp_get_object_terms( $order_id, self::TAXONOMY, [ 'fields' => 'ids' ] );
		wp_delete_object_term_relationships( $order_id, self::TAXONOMY );
		self::delete_orphans( is_array( $before ) ? array_map( 'intval', $before ) : [] );
	}

	// 前綴是雙邊 LIKE（大站一次約 200ms），所以合成一次掃描，且只在精確沒中時才掃。
	public static function search( array $fields, string $term, int $limit ): array {
		$term   = trim( $term );
		$fields = array_values( array_filter( array_map( 'strval', $fields ) ) );
		if ( '' === $term || empty( $fields ) ) {
			return [];
		}
		self::register();
		$limit = max( 1, $limit );

		$names = array_values( array_filter( array_map( static fn( string $f ): string => self::term_name( $f, $term ), $fields ) ) );
		$exact = get_terms(
			[
				'taxonomy'   => self::TAXONOMY,
				'slug'       => array_map( [ self::class, 'slug' ], $names ),
				'hide_empty' => false,
				'fields'     => 'ids',
			]
		);
		$exact = is_array( $exact ) ? array_map( 'intval', $exact ) : [];
		if ( [] !== $exact ) {
			return self::orders_of( $exact, $limit );
		}

		$like = get_terms(
			[
				'taxonomy'   => self::TAXONOMY,
				'name__like' => ':' . $term,
				'hide_empty' => false,
				'number'     => $limit * 3,
				'fields'     => 'id=>name',
			]
		);
		$pref = [];
		foreach ( is_array( $like ) ? $like : [] as $tid => $tname ) {
			$parts = explode( ':', (string) $tname, 2 );
			if ( 2 === count( $parts ) && in_array( $parts[0], $fields, true ) && 0 === stripos( $parts[1], $term ) ) {
				$pref[] = (int) $tid;
			}
		}
		return [] === $pref ? [] : self::orders_of( $pref, $limit );
	}

	private static function orders_of( array $term_ids, int $limit ): array {
		$objects = get_objects_in_term( $term_ids, self::TAXONOMY );
		$ids     = [];
		foreach ( is_array( $objects ) ? $objects : [] as $oid ) {
			$ids[ (int) $oid ] = true;
			if ( count( $ids ) >= $limit ) {
				break;
			}
		}
		return array_keys( $ids );
	}

	// 不用 sanitize_title：它會把只差標點的號碼（ABC-1 與 ABC 1）併成同一個 term；刻意不分大小寫。
	public static function slug( string $name ): string {
		return 'r' . md5( mb_strtolower( $name ) );
	}

	private static function term_id_for( string $name ): int {
		$slug = self::slug( $name );
		$term = get_term_by( 'slug', $slug, self::TAXONOMY );
		if ( $term instanceof \WP_Term ) {
			return (int) $term->term_id;
		}
		$made = wp_insert_term( $name, self::TAXONOMY, [ 'slug' => $slug ] );
		if ( is_wp_error( $made ) ) {
			// 同時有別的請求建了同一個 term。
			$term = get_term_by( 'slug', $slug, self::TAXONOMY );
			return $term instanceof \WP_Term ? (int) $term->term_id : 0;
		}
		return (int) $made['term_id'];
	}

	public static function term_name( string $field, string $num ): string {
		$num = trim( $num );
		if ( '' === $field || '' === $num ) {
			return '';
		}
		return mb_substr( $field . ':' . $num, 0, 190 );
	}

	private static function delete_orphans( array $term_ids ): void {
		foreach ( $term_ids as $tid ) {
			$t = get_term( $tid, self::TAXONOMY );
			if ( $t instanceof \WP_Term && 0 === (int) $t->count ) {
				wp_delete_term( $tid, self::TAXONOMY );
			}
		}
	}

	private function __construct() {}
}
