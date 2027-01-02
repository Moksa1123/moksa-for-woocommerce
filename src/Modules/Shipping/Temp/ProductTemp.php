<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Temp;

use Moksafowo\Order\Meta\Keys as OrderKeys;
use Moksafowo\Product\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class ProductTemp {

	public const NORMAL       = 1;
	public const REFRIGERATED = 2;
	public const FROZEN       = 3;

	public static function for_product( ?\WC_Product $product ): int {
		if ( ! $product instanceof \WC_Product ) {
			return self::NORMAL;
		}
		$temp = (int) $product->get_meta( Keys::PRODUCT_TEMP, true );
		if ( 0 === $temp && 'variation' === $product->get_type() ) {
			$parent_id = (int) $product->get_parent_id();
			if ( $parent_id > 0 ) {
				$parent = wc_get_product( $parent_id );
				if ( $parent instanceof \WC_Product ) {
					$temp = (int) $parent->get_meta( Keys::PRODUCT_TEMP, true );
				}
			}
		}
		if ( ! in_array( $temp, [ self::NORMAL, self::REFRIGERATED, self::FROZEN ], true ) ) {
			$temp = self::NORMAL;
		}
		return $temp;
	}

	/**
	 * 結帳時把溫層記在品項：之後商品改溫層或刪除，出貨仍照顧客下單、算運費時的溫層。
	 *
	 * @param mixed $item   訂單品項。
	 * @param mixed $key    購物車品項鍵。
	 * @param mixed $values 購物車品項。
	 * @param mixed $order  訂單；訂閱不記，每一期照出貨當時的商品。
	 */
	public static function remember( $item, $key, $values, $order = null ): void {
		if ( is_a( $order, 'WC_Subscription' ) ) {
			return;
		}
		$product = is_array( $values ) ? ( $values['data'] ?? null ) : null;
		if ( $item instanceof \WC_Order_Item_Product && $product instanceof \WC_Product ) {
			$item->update_meta_data( OrderKeys::ITEM_TEMP, (string) self::for_product( $product ) );
		}
	}

	/**
	 * 後台訂單品項不列出內部欄位。
	 *
	 * @param mixed $keys 不顯示的欄位。
	 */
	public static function hide_item_meta( $keys ): array {
		return array_merge( (array) $keys, [ OrderKeys::ITEM_TEMP, OrderKeys::ITEM_CART_KEY, OrderKeys::SHIPPING_LINE_ITEMS ] );
	}

	/**
	 * 續扣訂單的品項從訂閱或上一張訂單複製，把記下的溫層清掉，照當時的商品。
	 *
	 * @param mixed $order 續扣訂單。
	 * @return mixed
	 */
	public static function forget( $order ) {
		if ( $order instanceof \WC_Order ) {
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( '' !== (string) $item->get_meta( OrderKeys::ITEM_TEMP ) ) {
					$item->delete_meta_data( OrderKeys::ITEM_TEMP );
					$item->save();
				}
			}
		}
		return $order;
	}

	/**
	 * 結帳時的溫層跟商品現在不同的品項。
	 *
	 * @return list<array{name:string,kept:int,now:int}>
	 */
	public static function changed_items( \WC_Order $order ): array {
		$out = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$kept    = $item instanceof \WC_Order_Item_Product ? self::remembered( $item ) : 0;
			$product = $kept && ! self::lost_variation( $item ) ? $item->get_product() : null;
			$now     = $product instanceof \WC_Product ? self::for_product( $product ) : $kept;
			if ( $now !== $kept ) {
				$out[] = [
					'name' => (string) $item->get_name(),
					'kept' => $kept,
					'now'  => $now,
				];
			}
		}
		return $out;
	}

	/** 規格被刪後 WooCommerce 會把規格編號讀成 0、改回主商品，要看存著的原編號。 */
	private static function lost_variation( \WC_Order_Item_Product $item ): bool {
		return ! $item->get_variation_id() && (int) wc_get_order_item_meta( $item->get_id(), '_variation_id', true ) > 0;
	}

	/** 品項上記著的溫層；沒有記（後台或 API 建立的訂單）回 0。 */
	private static function remembered( \WC_Order_Item_Product $item ): int {
		$temp = (int) $item->get_meta( OrderKeys::ITEM_TEMP );
		return in_array( $temp, [ self::NORMAL, self::REFRIGERATED, self::FROZEN ], true ) ? $temp : 0;
	}

	public static function temps_in_package( array $package ): array {
		$temps    = [];
		$contents = $package['contents'] ?? [];
		if ( ! is_array( $contents ) ) {
			return [ self::NORMAL ];
		}
		foreach ( $contents as $item ) {
			$product = $item['data'] ?? null;
			if ( $product instanceof \WC_Product ) {
				$temps[ self::for_product( $product ) ] = true;
			}
		}
		if ( empty( $temps ) ) {
			return [ self::NORMAL ];
		}
		$keys = array_keys( $temps );
		sort( $keys );
		return array_map( 'intval', $keys );
	}

	public static function temps_in_cart(): array {
		if ( ! function_exists( 'WC' ) ) {
			return [ self::NORMAL ];
		}
		$cart = WC()->cart;
		if ( null === $cart ) {
			return [ self::NORMAL ];
		}
		$temps = [];
		foreach ( $cart->get_cart() as $cart_item ) {
			$product = $cart_item['data'] ?? null;
			if ( $product instanceof \WC_Product ) {
				$temps[ self::for_product( $product ) ] = true;
			}
		}
		if ( empty( $temps ) ) {
			return [ self::NORMAL ];
		}
		$keys = array_keys( $temps );
		sort( $keys );
		return array_map( 'intval', $keys );
	}

	/**
	 * 查不到溫層的品項名稱：沒記溫層，商品又已刪除或本來就沒有商品。只刪規格也算：規格可以有自己的溫層，不能拿主商品的來猜。
	 *
	 * @return string[]
	 */
	public static function unknown_items( \WC_Order $order ): array {
		$names = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || self::remembered( $item ) ) {
				continue;
			}
			if ( self::lost_variation( $item ) || ! $item->get_product() instanceof \WC_Product ) {
				$names[] = (string) $item->get_name();
			}
		}
		return $names;
	}

	public static function group_order_items( \WC_Order $order, array $supported_temps = [ self::NORMAL, self::REFRIGERATED, self::FROZEN ] ): array {
		$groups   = [];
		$fallback = in_array( self::NORMAL, $supported_temps, true ) ? self::NORMAL : (int) reset( $supported_temps );

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$temp = self::remembered( $item );
			if ( ! $temp ) {
				$product = $item->get_product();
				$temp    = self::for_product( $product instanceof \WC_Product ? $product : null );
			}
			if ( ! in_array( $temp, $supported_temps, true ) ) {
				$temp = $fallback;
			}
			$groups[ $temp ][ (int) $item_id ] = $item;
		}

		ksort( $groups );
		return $groups;
	}

	public static function label( int $temp ): string {
		return match ( $temp ) {
			self::REFRIGERATED => __( 'Chilled', 'moksa-for-woocommerce' ),
			self::FROZEN       => __( 'Frozen', 'moksa-for-woocommerce' ),
			default            => __( 'Ambient', 'moksa-for-woocommerce' ),
		};
	}

	public static function options( bool $include_inherit = false ): array {
		$options = [];
		if ( $include_inherit ) {
			$options[''] = __( 'Inherit from parent product', 'moksa-for-woocommerce' );
		}
		$options[ self::NORMAL ]       = self::label( self::NORMAL );
		$options[ self::REFRIGERATED ] = self::label( self::REFRIGERATED );
		$options[ self::FROZEN ]       = self::label( self::FROZEN );
		return $options;
	}
}
