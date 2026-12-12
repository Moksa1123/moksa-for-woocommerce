<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup\Index;

use Moksafowo\Modules\OrderLookup\SearchableKeys;

defined( 'ABSPATH' ) || exit;

final class Indexer {

	public static function boot(): void {
		add_action( 'woocommerce_after_order_object_save', [ self::class, 'on_save' ], 20, 1 );
		add_action( 'woocommerce_delete_order', [ self::class, 'on_delete' ], 20, 1 );
		add_action( 'woocommerce_trash_order', [ self::class, 'on_delete' ], 20, 1 );
		// 傳統文章表：後台直接 wp_trash_post／wp_delete_post 時 WC 不會發上面那兩個 hook。
		add_action( 'trashed_post', [ self::class, 'on_post_removed' ], 20, 1 );
		add_action( 'deleted_post', [ self::class, 'on_post_removed' ], 20, 1 );
	}

	public static function on_post_removed( $post_id ): void {
		if ( 'shop_order' === get_post_type( absint( $post_id ) ) ) {
			self::on_delete( $post_id );
		}
	}

	public static function on_save( $order ): void {
		if ( ! TermIndex::is_enabled() || ! $order instanceof \WC_Order ) {
			return;
		}
		if ( 'shop_order' !== $order->get_type() ) {
			return;
		}
		self::reindex( $order );
	}

	public static function on_delete( $order_id ): void {
		if ( ! TermIndex::is_enabled() ) {
			return;
		}
		$id = absint( $order_id );
		if ( $id <= 0 ) {
			return;
		}
		// HPOS 刪單時 WP 不會自己清 term relationships。
		TermIndex::delete_order( $id );
	}

	public static function reindex( \WC_Order $order ): void {
		// 重建期間也照寫，才不會漏掉中途存檔的訂單。
		TermIndex::replace_order( (int) $order->get_id(), SearchableKeys::index_pairs( $order ) );
	}
}
