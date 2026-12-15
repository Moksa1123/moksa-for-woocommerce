<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayShipping\Webhook;

use Moksafowo\Modules\EcpayShipping\Api\Helper;
use Moksafowo\Modules\EcpayShipping\Operations\CreateOrder;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class Reconciler {


	/** 掛在 moksafowo_shipping_reconcilers：登記綠界的狀態對帳。 */
	public static function add_reconciler( array $r ): array {
		$r['ecpay'] = [ __CLASS__, 'reconcile' ];
		return $r;
	}

	/** 掛在 moksafowo_shipping_reconcile_meta_keys：有這些 meta 的訂單才要對帳。 */
	public static function add_meta_keys( array $keys ): array {
		$keys[] = Keys::ECPAY_LOGISTIC_RECORDS;
		$keys[] = Keys::ECPAY_LOGISTIC_ID;
		return $keys;
	}

	/** @return bool 有送出查詢就 true，上層就不再問別家。 */
	public static function reconcile( \WC_Order $order ): bool {
		$records = CreateOrder::get_records( $order );
		if ( empty( $records ) ) {
			return false;
		}

		$queried = false;
		foreach ( $records as $r ) {
			$logistics_id = (string) ( $r['id'] ?? '' );
			$subtype      = (string) ( $r['subtype'] ?? 'UNIMARTC2C' );
			if ( '' === $logistics_id ) {
				continue;
			}

			$result  = Helper::query_logistics_trade_info( $logistics_id, $subtype );
			$queried = true;
			if ( empty( $result['ok'] ) ) {
				Helper::log(
					'reconcile query failed',
					[
						'order_id'     => $order->get_id(),
						'logistics_id' => $logistics_id,
						'msg'          => $result['msg'],
					]
				);
				continue;
			}

			$code = (string) $result['code'];
			$msg  = (string) $result['msg'];
			// 拆單時每包跟自己的上次貨態比，比訂單欄位會兩包輪流覆蓋、每輪都觸發轉換。
			if ( $code === (string) ( $r['rtn_code'] ?? '' ) ) {
				continue; // 貨態沒變，不重複寫備註。
			}

			CreateOrder::update_record_status( $order, $logistics_id, $code, $msg );
			if ( '' !== $msg ) {
				$note = sprintf(
					/* translators: 1: status message, 2: status code */
					__( 'ECPay shipping status found by follow-up check: %1$s (status code %2$s)', 'moksa-for-woocommerce' ),
					$msg,
					$code
				);
			} else {
				$order->delete_meta_data( Keys::ECPAY_LOGISTIC_RTN_MSG );
				$note = sprintf(
					/* translators: %s: status code */
					__( 'ECPay shipping status found by follow-up check: status code %s', 'moksa-for-woocommerce' ),
					$code
				);
			}
			do_action( 'moksafowo_ecpay_shipping_status_received', $order, $code, (string) $result['msg'] );
			if ( ! \Moksafowo\Modules\Shipping\Webhook\AbstractStatusMapper::wrote_note( $order ) ) {
				$order->add_order_note( $note );
			}
			$order->save();
		}

		return $queried;
	}
}
