<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping\Webhook;

use Moksafowo\Modules\PayuniShipping\Api\ShippingRequest;
use Moksafowo\Modules\PayuniShipping\Api\ShippingResponse;
use Moksafowo\Modules\PayuniShipping\PayuniShipping;
use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;

defined( 'ABSPATH' ) || exit;

/** PAYUNi 貨態補查：通知沒送達時的備援。 */
final class Reconciler {

	public static function init(): void {
		add_filter(
			'moksafowo_shipping_reconcilers',
			static function ( array $r ): array {
				$r['payuni'] = [ __CLASS__, 'reconcile' ];
				return $r;
			}
		);
		add_filter(
			'moksafowo_shipping_reconcile_meta_keys',
			static function ( array $keys ): array {
				$keys[] = OrderMeta::ShipTradeNo;
				return $keys;
			}
		);
	}

	public static function reconcile( \WC_Order $order ): bool {
		if ( '' === (string) $order->get_meta( OrderMeta::ShipTradeNo ) ) {
			return false;
		}

		// 節流記在 StatusReconciler；沒變化就不碰訂單。
		$response = ShippingRequest::query_order( $order );

		if ( is_wp_error( $response ) ) {
			PayuniShipping::log( 'reconcile query failed: ' . $response->get_error_message() );
			return true;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! is_object( $body ) || empty( $body->EncryptInfo ) ) {
			return true;
		}

		$info = PayuniShipping::decrypt( $body->EncryptInfo );
		if ( ! is_array( $info ) || 'SUCCESS' !== ( $info['Status'] ?? '' ) ) {
			return true;
		}

		// 列印通知沒送到時，配送編號只能靠這裡補回。
		if ( ShippingResponse::store_numbers( $order, $info ) ) {
			$order->save();
		}

		$code = (string) ( $info['ShipStatus'] ?? '' );
		if ( '' === $code || '-' === $code ) {
			return true;
		}

		// 碼和說明一起比：PAYUNi 會沿用同一個碼只換說明。
		$desc = (string) ( $info['ShipStatusDesc'] ?? '' );
		if ( $code === (string) $order->get_meta( OrderMeta::ShipStatus )
			&& $desc === (string) $order->get_meta( OrderMeta::ShipStatusDesc ) ) {
			return true; // 貨態沒變。
		}

		$order->update_meta_data( OrderMeta::ShipStatus, $code );
		if ( '' !== $desc ) {
			$order->update_meta_data( OrderMeta::ShipStatusDesc, $desc );
		}
		$order->save();

		// 走跟通知相同的路徑；狀態有變時由 mapper 寫備註。
		do_action( 'moksafowo_payuni_update_shipping_order_status', $order, $code, $desc );
		if ( ! \Moksafowo\Modules\Shipping\Webhook\AbstractStatusMapper::wrote_note( $order ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: status description, 2: status code */
					__( 'PAYUNi shipping status found by follow-up check: %1$s (status code %2$s)', 'moksa-for-woocommerce' ),
					$desc,
					$code
				)
			);
		}
		return true;
	}
}
