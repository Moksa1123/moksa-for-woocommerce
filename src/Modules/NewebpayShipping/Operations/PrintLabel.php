<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Operations;

use Moksafowo\Modules\NewebpayShipping\Api\ShippingRequest;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class PrintLabel {

	private const CHECK_SECONDS = 8;

	public static function render( array $order_ids, array $options = [] ): array {
		$buckets = [];  // key = "B2C-1" => mtn[]
		foreach ( $order_ids as $oid ) {
			$o = wc_get_order( $oid );
			if ( ! $o instanceof \WC_Order ) {
				continue;
			}
			// 要用建單時送的商店訂單編號，不是物流單號。
			$mtn       = (string) $o->get_meta( Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO );
			$lgs_type  = (string) $o->get_meta( Keys::NEWEBPAY_SHIPPING_LGS_TYPE ) ?: 'C2C';
			$ship_type = (string) $o->get_meta( Keys::NEWEBPAY_SHIPPING_SHIP_TYPE ) ?: '1'; // default 7-11
			if ( '' === $mtn ) {
				continue;
			}
			$key               = $lgs_type . '-' . $ship_type;
			$buckets[ $key ][] = $mtn;
		}

		$forms = [];
		foreach ( $buckets as $key => $mtns ) {
			[ $lgs_type, $ship_type ] = explode( '-', $key, 2 );
			$limit                    = self::print_limit( $lgs_type, $ship_type );
			foreach ( array_chunk( array_unique( $mtns ), $limit ) as $chunk ) {
				$result = ShippingRequest::print_label( $chunk, $lgs_type, $ship_type );
				if ( $result['ok'] ) {
					$forms[] = [
						'api_url'   => $result['api_url'],
						'form_data' => $result['form_data'],
					];
				}
			}
		}
		return $forms;
	}

	/**
	 * 寄貨單由瀏覽器直接向藍新開，失敗時店家只會看到一串 JSON，所以送出前先查一次單。
	 *
	 * 只擋一定印不出來的：查無商店、查無物流單、金鑰不對。連線失敗或限制主機 IP 的不擋，瀏覽器可能還是印得出來。
	 *
	 * @param int[] $order_ids 訂單編號。
	 * @return string[] 給店家看的原因；都沒問題就是空陣列。
	 */
	public static function problems( array $order_ids ): array {
		$out  = [];
		$stop = microtime( true ) + self::CHECK_SECONDS;
		foreach ( $order_ids as $id ) {
			// 藍新回應慢時不讓店家一直等，沒查到的照樣送去列印。
			if ( microtime( true ) > $stop ) {
				break;
			}
			$order = wc_get_order( $id );
			$mtn   = $order instanceof \WC_Order ? (string) $order->get_meta( Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO ) : '';
			if ( '' === $mtn ) {
				continue;
			}
			$code = (string) ( ShippingRequest::query_shipment( $mtn, 5 )['code'] ?? '' );
			if ( in_array( $code, [ '1102', '4103', '4104' ], true ) ) {
				/* translators: %s: error code from NewebPay */
				return [ sprintf( __( 'NewebPay did not accept the merchant ID or keys (%s). Check them under WooCommerce → Moksa → NewebPay shipping, including whether test mode is on.', 'moksa-for-woocommerce' ), $code ) ];
			}
			if ( '1109' === $code ) {
				/* translators: %s: order number */
				$out[] = sprintf( __( 'Order #%s: NewebPay has no shipment for this order. It may have been created with another merchant ID or in test mode.', 'moksa-for-woocommerce' ), $order->get_order_number() );
			}
		}
		return $out;
	}

	public static function record_count( \WC_Order $order ): int {
		$mtn = (string) $order->get_meta( Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO );
		return '' !== $mtn ? 1 : 0;
	}

	private static function print_limit( string $lgs_type, string $ship_type ): int {
		// 全家一次 8 張，其他 18 張。
		return '2' === $ship_type ? 8 : 18;
	}
}
