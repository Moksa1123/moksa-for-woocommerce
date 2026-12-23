<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Admin;

defined( 'ABSPATH' ) || exit;

final class BatchPrintRegistry {

	private static ?array $cache = null;

	public static function all(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$providers  = (array) apply_filters( 'moksafowo_shipping_batch_print_providers', [] );
		$normalized = [];
		foreach ( $providers as $key => $entry ) {
			$key   = (string) $key;
			$entry = (array) $entry;
			if ( '' === $key ) {
				continue;
			}
			if ( empty( $entry['method_ids'] ) || ! is_callable( $entry['handler'] ?? null ) ) {
				continue;
			}
			// 清單形式時標題用 method_id。
			$raw_methods   = (array) $entry['method_ids'];
			$method_titles = [];
			foreach ( $raw_methods as $k => $v ) {
				if ( is_int( $k ) ) {
					$method_titles[ (string) $v ] = (string) $v;
				} else {
					$method_titles[ (string) $k ] = (string) $v;
				}
			}
			$normalized[ $key ] = [
				'key'             => $key,
				'label'           => (string) ( $entry['label'] ?? $key ),
				'category'        => (string) ( $entry['category'] ?? 'cvs' ),
				'method_ids'      => array_keys( $method_titles ),
				'method_titles'   => $method_titles,
				'handler'         => $entry['handler'],
				'checker'         => is_callable( $entry['checker'] ?? null ) ? $entry['checker'] : null,
				'record_counter'  => is_callable( $entry['record_counter'] ?? null ) ? $entry['record_counter'] : null,
				// '1'=A4、'2'=A6，provider 可限定。
				'paper_modes'     => array_values( array_intersect( [ '1', '2' ], (array) ( $entry['paper_modes'] ?? [ '1', '2' ] ) ) ),
				// fn( WC_Order ): string[]，逐列可用紙張。
				'row_paper_modes' => is_callable( $entry['row_paper_modes'] ?? null ) ? $entry['row_paper_modes'] : null,
				// fn( WC_Order ): int[]，溫層集合。
				'record_temps'    => is_callable( $entry['record_temps'] ?? null ) ? $entry['record_temps'] : null,
				// fn( WC_Order ): array[]，列出物流單記錄。
				'record_lister'   => is_callable( $entry['record_lister'] ?? null ) ? $entry['record_lister'] : null,
				// fn( WC_Order, string $id ): bool，沒掛就是不支援刪除。
				'record_deleter'  => is_callable( $entry['record_deleter'] ?? null ) ? $entry['record_deleter'] : null,
			];
		}
		self::$cache = $normalized;
		return self::$cache;
	}

	public static function get( string $key ): ?array {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function reset_cache(): void {
		self::$cache = null;
	}
}
