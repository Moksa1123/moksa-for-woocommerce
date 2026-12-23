<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared;

defined( 'ABSPATH' ) || exit;

/** 從資料庫重讀訂單。別的請求剛改過訂單時，記憶體和物件快取裡的可能是舊的。 */
final class FreshOrder {

	/** WooCommerce 放在 orders 快取群組裡、以訂單編號結尾的退款資料。 */
	private const REFUND_KEYS = [ 'refund_ids', 'total_refunded', 'total_tax_refunded', 'total_shipping_refunded', 'total_shipping_tax_refunded' ];

	public static function get( \WC_Order $order ): \WC_Order {
		$id = $order->get_id();
		self::forget( $id );
		$fresh = wc_get_order( $id );
		if ( ! $fresh instanceof \WC_Order ) {
			return $order;
		}
		// 訂單物件自己還留一份自訂欄位，要強制重讀。
		$fresh->read_meta_data( true );
		return $fresh;
	}

	/** 清掉這張訂單的所有快取：文章表、訂單物件、HPOS 訂單列、自訂欄位、項目、退款總額。 */
	public static function forget( int $id ): void {
		clean_post_cache( $id );
		if ( class_exists( \WC_Cache_Helper::class ) ) {
			wp_cache_delete( \WC_Order::generate_meta_cache_key( $id, 'orders' ), 'orders' );
			wp_cache_delete( 'order-items-' . $id, 'orders' );
			$prefix = \WC_Cache_Helper::get_cache_prefix( 'orders' );
			foreach ( self::REFUND_KEYS as $key ) {
				wp_cache_delete( $prefix . $key . $id, 'orders' );
			}
		}
		// WooCommerce 的「HPOS 資料快取」開著時，訂單列和自訂欄位另有一份，要從 data store 清。
		if ( class_exists( \WC_Data_Store::class ) ) {
			try {
				$store = \WC_Data_Store::load( 'order' );
				if ( method_exists( (string) $store->get_current_class_name(), 'clear_cached_data' ) ) {
					$store->clear_cached_data( [ $id ] );
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) && function_exists( 'wc_get_container' ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	private function __construct() {}
}
