<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Order;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 一張訂單有兩種以上運送方式時，貨到付款的每一包只代收自己的商品和運費，加總等於應收金額。 */
final class PackageShare {

	/**
	 * 傳統結帳和區塊結帳建立品項時，記下購物車品項鍵。
	 *
	 * @param mixed $item 訂單品項。
	 * @param mixed $key  購物車品項鍵。
	 */
	public static function remember_item( $item, $key ): void {
		if ( $item instanceof \WC_Order_Item_Product && is_string( $key ) && '' !== $key ) {
			$item->update_meta_data( Keys::ITEM_CART_KEY, $key );
		}
	}

	/**
	 * 購物車拆成多包時，在運送項目記下這一包有哪些品項、各幾件。
	 *
	 * @param mixed $line        運送項目。
	 * @param mixed $package_key 第幾包。
	 * @param mixed $package     這一包的內容。
	 */
	public static function remember_package( $line, $package_key, $package ): void {
		if ( ! $line instanceof \WC_Order_Item_Shipping || ! is_array( $package ) || count( WC()->shipping()->get_packages() ) < 2 ) {
			return;
		}
		$contents = [];
		foreach ( (array) ( $package['contents'] ?? [] ) as $key => $row ) {
			$contents[ (string) $key ] = (float) ( $row['quantity'] ?? 0 );
		}
		$line->update_meta_data( Keys::SHIPPING_LINE_ITEMS, $contents );
	}

	/**
	 * 這家物流的包裹要代收多少。不是貨到付款、或整張訂單只有一種運送方式時回 null，照整張訂單算。
	 *
	 * @param \WC_Order $order  訂單。
	 * @param string    $prefix 這家物流的運送方式 ID 開頭。
	 * @return array{error:string,amount:int,items:array<int,array{total:float,qty:float}>}|null error 有字時不能建單。
	 */
	public static function for_provider( \WC_Order $order, string $prefix ): ?array {
		if ( 'cod' !== (string) $order->get_payment_method() ) {
			return null;
		}
		$lines = self::lines( $order );
		if ( count( $lines ) < 2 ) {
			return null;
		}
		$own = array_filter( array_keys( $lines ), static fn( $id ): bool => str_starts_with( (string) $id, $prefix ) );
		if ( count( $own ) > 1 ) {
			return self::error(
				sprintf(
					/* translators: %s: amount */
					__( 'This cash on delivery order uses more than one shipping method from the same carrier, so the shipments cannot be created here. Create them in the carrier dashboard, and make sure all parcels together collect NT$%s.', 'moksa-for-woocommerce' ),
					number_format_i18n( self::due( $order ) )
				)
			);
		}
		$shares = self::all( $order );
		$id     = (string) reset( $own );
		if ( null === $shares || ! isset( $shares[ $id ] ) ) {
			return self::error(
				sprintf(
					/* translators: %s: amount */
					__( 'This cash on delivery order has more than one shipping method, and the amount each parcel should collect cannot be worked out. Create the shipments in the carrier dashboard, and make sure all parcels together collect NT$%s.', 'moksa-for-woocommerce' ),
					number_format_i18n( self::due( $order ) )
				)
			);
		}
		return [ 'error' => '' ] + $shares[ $id ];
	}

	/**
	 * 每種運送方式各代收多少；同一種運送方式的多包合在一起。算不出來回 null。
	 *
	 * @return array<string,array{amount:int,items:array<int,array{total:float,qty:float}>}>|null
	 */
	public static function all( \WC_Order $order ): ?array {
		$by_key = [];
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			// 結帳途中品項還沒存檔、沒有編號，分不出是哪一件。
			if ( $item->get_id() <= 0 ) {
				return null;
			}
			$key = (string) $item->get_meta( Keys::ITEM_CART_KEY );
			if ( '' !== $key && ! isset( $by_key[ $key ] ) ) {
				$by_key[ $key ] = (int) $item_id;
				continue;
			}
			// 後台加的商品不知道放哪一包；不用寄的不影響。
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product || $product->needs_shipping() ) {
				return null;
			}
		}

		$shares = [];
		$packed = [];
		foreach ( self::lines( $order ) as $id => $lines ) {
			$items = [];
			$sum   = 0.0;
			foreach ( $lines as $line ) {
				$contents = $line->get_meta( Keys::SHIPPING_LINE_ITEMS );
				if ( ! is_array( $contents ) || ! $contents ) {
					return null;
				}
				$sum += self::net( $order, $line, 'shipping' );
				foreach ( $contents as $key => $qty ) {
					// 品項被刪掉了，就沒有錢要收。
					if ( ! isset( $by_key[ $key ] ) ) {
						continue;
					}
					$item_id            = $by_key[ $key ];
					$packed[ $item_id ] = ( $packed[ $item_id ] ?? 0.0 ) + (float) $qty;
					$items[ $item_id ]  = ( $items[ $item_id ] ?? 0.0 ) + (float) $qty;
				}
			}
			$shares[ $id ] = [
				'sum'   => $sum,
				'items' => $items,
			];
		}

		// 每件商品都要剛好分完；數量改過或重複放進兩包就算不出來。
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			$product = $item->get_product();
			$virtual = $product instanceof \WC_Product && ! $product->needs_shipping();
			if ( ! ( $virtual && ! isset( $packed[ $item_id ] ) ) && abs( ( $packed[ $item_id ] ?? 0.0 ) - (float) $item->get_quantity() ) > 0.0001 ) {
				return null;
			}
		}

		$out  = [];
		$rest = self::due( $order );
		foreach ( $shares as $id => $share ) {
			$items = [];
			$sum   = $share['sum'];
			foreach ( $share['items'] as $item_id => $qty ) {
				$item              = $order->get_item( $item_id );
				$total             = self::net( $order, $item, 'line_item' ) * $qty / max( 0.0001, (float) $item->get_quantity() );
				$sum              += $total;
				$items[ $item_id ] = [
					'total' => $total,
					'qty'   => $qty,
				];
			}
			$out[ $id ] = [
				'amount' => (int) round( $sum ),
				'items'  => $items,
			];
			$rest      -= $out[ $id ]['amount'];
		}
		// 附加費、不用寄的商品、四捨五入、沒指定商品的退款都算在第一包。
		$first                    = array_key_first( $out );
		$out[ $first ]['amount'] += $rest;
		foreach ( $out as $share ) {
			if ( $share['amount'] < 0 ) {
				return null;
			}
		}
		return $out;
	}

	/** 建單成功後留備註，店家才知道這一包只收一部分。 */
	public static function add_note( \WC_Order $order, ?array $share ): void {
		if ( null === $share ) {
			return;
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: amount this carrier collects, 2: amount to collect for the whole order */
				__( 'This order has more than one shipping method. This carrier collects NT$%1$s of the NT$%2$s due; the other parcels collect the rest.', 'moksa-for-woocommerce' ),
				number_format_i18n( $share['amount'] ),
				number_format_i18n( self::due( $order ) )
			)
		);
	}

	/** @return array<string,\WC_Order_Item_Shipping[]> 運送方式 ID => 運送項目 */
	private static function lines( \WC_Order $order ): array {
		$lines = [];
		foreach ( $order->get_shipping_methods() as $line ) {
			$lines[ (string) $line->get_method_id() ][] = $line;
		}
		return $lines;
	}

	private static function due( \WC_Order $order ): int {
		return max( 0, (int) round( (float) $order->get_total() - (float) $order->get_total_refunded() ) );
	}

	/** 含稅金額，扣掉這個項目已退的。 */
	private static function net( \WC_Order $order, \WC_Order_Item $item, string $type ): float {
		$id  = $item->get_id();
		$net = (float) $item->get_total() + (float) $item->get_total_tax() - (float) $order->get_total_refunded_for_item( $id, $type );
		foreach ( array_keys( (array) ( $item->get_taxes()['total'] ?? [] ) ) as $rate_id ) {
			$net -= (float) $order->get_tax_refunded_for_item( $id, (int) $rate_id, $type );
		}
		return $net;
	}

	private static function error( string $message ): array {
		return [
			'error'  => $message,
			'amount' => 0,
			'items'  => [],
		];
	}

	private function __construct() {}
}
