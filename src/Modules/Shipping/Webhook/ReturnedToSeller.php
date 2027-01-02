<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Webhook;

use Moksafowo\Modules\Shared\Invoice\PayOnDelivery;
use Moksafowo\Modules\Shipping\Statuses\StatusGuard;

defined( 'ABSPATH' ) || exit;

/** 未取件的包裹回到賣家手上時，各家物流共用的訂單處理。 */
final class ReturnedToSeller {

	/** 後台勾選框的 option，預設開：取貨付款的訂單自動取消。 */
	public const OPTION = 'moksafowo_shipping_unclaimed_auto_cancel';

	/** 備註只寫一次。 */
	private const NOTED = '_moksafowo_returned_to_seller_noted';

	/** 訂單進入未取件時記下；沒有這個記號的未取件訂單，店家可能已自己加回庫存。 */
	private const ENTERED = '_moksafowo_unclaimed_entered';

	/** 掛在 woocommerce_before_order_object_save：跟著狀態變更同一次存檔寫入。 */
	public static function mark_entered( $order ): void {
		if ( $order instanceof \WC_Order && 'moksa-unclaimed' === ( $order->get_changes()['status'] ?? '' ) ) {
			$order->update_meta_data( self::ENTERED, 'yes' );
		}
	}

	/** 停在未取件、但不知道何時進入的訂單，不自動取消。 */
	private static function is_untracked( \WC_Order $order ): bool {
		return 'moksa-unclaimed' === $order->get_status() && 'yes' !== $order->get_meta( self::ENTERED );
	}

	public static function auto_cancel(): bool {
		return 'yes' === \Moksafowo\Settings\Memo::get( self::OPTION, 'yes' );
	}

	/** 已留過備註、停在未取件的訂單，貨態不會再變，不用補查。 */
	public static function is_settled( \WC_Order $order ): bool {
		return 'moksa-unclaimed' === $order->get_status() && 'yes' === $order->get_meta( self::NOTED );
	}

	/**
	 * 取貨付款未收款就取消訂單；沒開自動取消、還有別的包裹、已付款或沒有未取件記號的只留備註，不自動退款。
	 *
	 * @param \WC_Order $order    訂單。
	 * @param string    $code     物流商的貨態代碼。
	 * @param bool[]    $returned 每一包是否都回到賣家；空陣列表示單一包裹。
	 * @return bool true＝已取消，不要再照對應表改狀態。
	 */
	public static function handle( \WC_Order $order, string $code, array $returned = [] ): bool {
		if ( StatusGuard::is_terminal( $order->get_status() ) ) {
			return false;
		}
		// 不看 date_paid：WC 的貨到付款一轉處理中就會填付款日期。
		$unpaid = PayOnDelivery::is_pay_on_delivery( $order );
		// 拆成多包、或另有別的運送方式時，要每一包都回來才整張取消。
		$all_returned = ! in_array( false, $returned, true )
			&& count( $order->get_shipping_methods() ) <= max( 1, count( $returned ) );
		// 商家已改成完成的訂單不自動取消。
		if ( $unpaid && $all_returned && 'completed' !== $order->get_status() && ! self::is_untracked( $order ) && self::auto_cancel() ) {
			$order->update_status(
				'cancelled',
				sprintf(
					/* translators: %s: shipping status code */
					__( 'The parcel was not collected and is back with the seller (status code %s). This pay-on-pickup order was never paid, so it was cancelled and the stock was restored.', 'moksa-for-woocommerce' ),
					$code
				)
			);
			return true;
		}
		if ( 'yes' !== $order->get_meta( self::NOTED ) ) {
			$order->update_meta_data( self::NOTED, 'yes' );
			$order->save();
			$order->add_order_note(
				sprintf(
					$unpaid
						/* translators: %s: shipping status code */
						? __( 'The parcel is back with the seller (status code %s). This pay-on-pickup order was not cancelled automatically: please check it and change the order status yourself. The stock is only restored once the order is cancelled.', 'moksa-for-woocommerce' )
						/* translators: %s: shipping status code */
						: __( 'The parcel is back with the seller (status code %s). This order was already paid: please contact the customer and either refund it (tick "Restock refunded items") or ship it again.', 'moksa-for-woocommerce' ),
					$code
				)
			);
		}
		return false;
	}

	/** 包裹還在寄回賣家的路上：不取消、不動庫存，只提醒一次收到後要做什麼。 */
	public static function note_on_the_way_back( \WC_Order $order, string $code ): void {
		if ( StatusGuard::is_terminal( $order->get_status() ) || 'yes' === $order->get_meta( self::NOTED ) ) {
			return;
		}
		$order->update_meta_data( self::NOTED, 'yes' );
		$order->save();
		$order->add_order_note(
			sprintf(
				PayOnDelivery::is_pay_on_delivery( $order )
					/* translators: %s: shipping status code */
					? __( 'The uncollected parcel is on its way back to you by home delivery (status code %s). It has not arrived yet, so the order was not cancelled and the stock was not changed. Once you have the parcel, cancel the order to restore the stock.', 'moksa-for-woocommerce' )
					/* translators: %s: shipping status code */
					: __( 'The uncollected parcel is on its way back to you by home delivery (status code %s). This order was already paid: once you have the parcel, contact the customer and either refund it (tick "Restock refunded items") or ship it again.', 'moksa-for-woocommerce' ),
				$code
			)
		);
	}

	private function __construct() {}
}
