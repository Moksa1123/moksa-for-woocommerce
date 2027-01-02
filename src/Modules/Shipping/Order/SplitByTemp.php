<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Order;

use Moksafowo\Modules\Shipping\Methods\AbstractShippingMethod;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;

defined( 'ABSPATH' ) || exit;

final class SplitByTemp {

	/** 分不出溫層時的說明，可以分回空字串。只有一種溫層的運送方式不用分。 */
	public static function unknown_message( \WC_Order $order, array $supported_temps ): string {
		$names = count( $supported_temps ) > 1 ? ProductTemp::unknown_items( $order ) : [];
		if ( ! $names ) {
			return '';
		}
		return sprintf(
			/* translators: %s: product names */
			__( 'These items have no matching product (it was deleted, or the item was added by hand), so their temperature zone is unknown: %s. Create this shipment in the carrier dashboard.', 'moksa-for-woocommerce' ),
			implode( ', ', $names )
		);
	}

	/**
	 * 依溫層拆成多張物流單。
	 *
	 * @param \WC_Order                                                                  $order           訂單。
	 * @param int[]                                                                      $supported_temps 這種運送方式能寄的溫層。
	 * @param AbstractShippingMethod|null                                                $method          運送方式。
	 * @param array{amount:int,items:array<int,array{total:float,qty:float}>}|null $share           訂單有多種運送方式時，這家物流那一包的品項和金額（PackageShare）。
	 */
	public static function for_order( \WC_Order $order, array $supported_temps, ?AbstractShippingMethod $method = null, ?array $share = null ): array {
		$split_shipping_fee = $method instanceof AbstractShippingMethod && $method->split_shipping_fee_enabled();
		$groups             = ProductTemp::group_order_items( $order, $supported_temps );
		if ( empty( $groups ) ) {
			return [];
		}

		$packages = [];
		foreach ( $groups as $temp => $items ) {
			$amount = 0;
			$names  = [];
			$qty    = 0;
			$weight = 0.0;
			if ( null !== $share ) {
				$items = array_intersect_key( $items, $share['items'] );
				if ( ! $items ) {
					continue;
				}
			}
			foreach ( $items as $item_id => $item ) {
				$line_total = null !== $share ? $share['items'][ $item_id ]['total'] : (float) $item->get_total() + (float) $item->get_total_tax();
				$amount    += (int) round( $line_total );
				$names[]    = (string) $item->get_name();
				$item_qty   = (int) ( null !== $share ? $share['items'][ $item_id ]['qty'] : $item->get_quantity() );
				$qty       += $item_qty;
				$product    = $item->get_product();
				if ( $product instanceof \WC_Product ) {
					$w = (float) ( $product->get_weight() ?: 0 );
					if ( $w > 0 ) {
						$weight += $w * $item_qty;
					}
				}
			}

			$packages[] = [
				'temp'         => (int) $temp,
				'items'        => $items,
				'amount'       => $amount,
				'goods_amount' => $amount,
				'goods_name'   => implode( '#', $names ),
				'qty'          => $qty,
				'weight'       => $weight,
				'shipping_fee' => 0,
			];
		}

		if ( empty( $packages ) ) {
			return $packages;
		}

		$target = null !== $share ? $share['amount'] : (int) round( (float) $order->get_total() - (float) $order->get_total_refunded() );

		// 逐溫層試算與 calculate_shipping 一致，加總等於 get_shipping_total()。
		if ( $split_shipping_fee && $method instanceof AbstractShippingMethod ) {
			foreach ( $packages as $i => &$p ) {
				$fee               = (int) round( $method->evaluate_cost_for_temp( (int) $p['temp'], (int) $p['qty'], (float) $p['weight'] ) );
				$p['shipping_fee'] = $fee;
				$p['amount']      += $fee;
			}
			unset( $p );
			return null !== $share || $target > 0 ? self::reconcile( $packages, $target ) : $packages;
		}

		// 運費放第一包（取貨付款由第一張代收）；有多種運送方式時，運費已算在那一包的應收金額裡。
		$shipping_fee = null !== $share ? 0 : (int) round( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() );
		if ( $shipping_fee > 0 ) {
			$packages[0]['amount']      += $shipping_fee;
			$packages[0]['shipping_fee'] = $shipping_fee;
		}
		return null !== $share || $target > 0 ? self::reconcile( $packages, $target ) : $packages;
	}

	/** 各包加總要等於應收（含運費、費用項目、四捨五入、部分退款），否則取貨付款會多收或少收；差額併進第一包，不夠扣再往後扣。 */
	private static function reconcile( array $packages, int $target ): array {
		$diff = $target - (int) array_sum( array_column( $packages, 'amount' ) );
		foreach ( $packages as $i => $package ) {
			$amount                   = max( 0, (int) $package['amount'] + $diff );
			$diff                    -= $amount - (int) $package['amount'];
			$packages[ $i ]['amount'] = $amount;
		}
		return $packages;
	}
}
