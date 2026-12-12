<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

use Moksafowo\Modules\OrderLookup\Index\TermIndex;

defined( 'ABSPATH' ) || exit;

// 索引沒就緒時改走 wc_get_orders 的 's'（HPOS 下會含 SearchableKeys 加入的號碼 meta）。
final class OrderNumberLookup {

	/** @return array<int, array{id:int, number:string, name:string, status:string, total:string, matched:string, edit_url:string}> */
	public static function resolve( string $term, int $limit = 10 ): array {
		$term = trim( $term );
		if ( mb_strlen( $term ) < 3 ) {
			return [];
		}

		// 純數字仍要搜號碼欄位：卡末四碼、虛擬帳號、物流編號也是純數字，不能命中訂單 ID 就直接回傳。
		$direct = [];
		if ( ctype_digit( $term ) ) {
			$order = wc_get_order( (int) $term );
			if ( $order && 'shop_order' === $order->get_type() ) {
				$direct = [ self::format( $order, __( 'Order number', 'moksa-for-woocommerce' ) ) ];
			}
		}

		// 回填進行中索引還不完整，改走一般搜尋。
		if ( self::index_ready() ) {
			return self::merge( $direct, self::resolve_via_index( $term, $limit ), $limit );
		}

		$ids = wc_get_orders(
			[
				's'      => $term,
				'return' => 'ids',
				'limit'  => max( 1, $limit ),
			]
		);

		$out = [];
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			$out[] = self::format( $order, SearchableKeys::matched_label( $order, $term ) );
		}
		return self::merge( $direct, $out, $limit );
	}

	private static function merge( array $direct, array $found, int $limit ): array {
		$ids = array_column( $direct, 'id' );
		foreach ( $found as $row ) {
			if ( ! in_array( $row['id'], $ids, true ) ) {
				$direct[] = $row;
				$ids[]    = $row['id'];
			}
		}
		return array_slice( $direct, 0, max( 1, $limit ) );
	}

	private static function index_ready(): bool {
		return TermIndex::is_enabled() && TermIndex::uses_terms() && empty( Index\Backfill::status()['running'] );
	}

	private static function resolve_via_index( string $term, int $limit ): array {
		$fields = SearchableKeys::query_fields();
		if ( empty( $fields ) ) {
			return [];
		}
		$ids = TermIndex::search( $fields, $term, max( 1, $limit ) );
		$out = [];
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			$out[] = self::format( $order, SearchableKeys::index_matched_label( $order, $term ) );
		}
		return $out;
	}

	private static function format( \WC_Order $order, string $matched ): array {
		$name = trim( $order->get_formatted_billing_full_name() );
		return [
			'id'       => (int) $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'name'     => '' !== $name ? $name : __( '(no name)', 'moksa-for-woocommerce' ),
			'status'   => wc_get_order_status_name( $order->get_status() ),
			'total'    => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
			'matched'  => $matched,
			'edit_url' => $order->get_edit_order_url(),
		];
	}
}
