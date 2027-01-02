<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Frontend;

use Moksafowo\Modules\Shipping\Order\PackageShare;

defined( 'ABSPATH' ) || exit;

/** 結帳和訂單付款頁：每種運送方式選貨到付款時要代收多少，用來判斷能不能選貨到付款。 */
final class CodPackages {

	/** @return array<string,float> 運送方式 ID => 代收金額 */
	public static function amounts(): array {
		// 訂單付款頁的購物車是空的，看訂單本身。
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			return $order instanceof \WC_Order ? self::from_order( $order ) : [];
		}
		return WC()->session && WC()->cart ? self::from_cart() : [];
	}

	/** @return array<string,float> */
	private static function from_order( \WC_Order $order ): array {
		$out = [];
		foreach ( $order->get_shipping_methods() as $line ) {
			$out[ (string) $line->get_method_id() ] = (float) $order->get_total();
		}
		if ( count( $out ) > 1 ) {
			foreach ( PackageShare::all( $order ) ?? [] as $id => $share ) {
				$out[ $id ] = (float) $share['amount'];
			}
		}
		return $out;
	}

	/** @return array<string,float> */
	private static function from_cart(): array {
		$chosen   = array_filter( (array) WC()->session->get( 'chosen_shipping_methods', [] ), 'is_string' );
		$total    = (float) WC()->cart->get_total( 'edit' );
		$packages = WC()->shipping()->get_packages();
		$out      = [];
		foreach ( $chosen as $key => $rate_id ) {
			// 購物車改回一包後，工作階段裡可能還留著第二包的選擇。
			if ( '' === $rate_id || ( $packages && ! isset( $packages[ $key ] ) ) ) {
				continue;
			}
			$id         = explode( ':', $rate_id )[0];
			$out[ $id ] = $out[ $id ] ?? 0.0;
			foreach ( (array) ( $packages[ $key ]['contents'] ?? [] ) as $row ) {
				$out[ $id ] += (float) ( $row['line_total'] ?? 0 ) + (float) ( $row['line_tax'] ?? 0 );
			}
			$rate = $packages[ $key ]['rates'][ $rate_id ] ?? null;
			if ( $rate instanceof \WC_Shipping_Rate ) {
				$out[ $id ] += (float) $rate->get_cost() + (float) $rate->get_shipping_tax();
			}
		}
		if ( count( $out ) < 2 ) {
			return array_fill_keys( array_keys( $out ), $total );
		}
		// 附加費等差額算在第一包，和建單時一樣。
		$out[ array_key_first( $out ) ] += $total - array_sum( $out );
		return array_map( static fn( float $amount ): float => round( $amount, 2 ), $out );
	}

	private function __construct() {}
}
