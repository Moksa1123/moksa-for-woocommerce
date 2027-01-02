<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 沒有付款成功的通知（失敗、逾期、取號、待確認）能不能改訂單。
 * 只有目前這次付款的結果能改；較早一次嘗試的、訂單已取消或退款之後才到的，只留一次備註。
 */
final class UnpaidNotice {

	/**
	 * @param \WC_Order $order    已排隊並重讀過的訂單。
	 * @param string    $provider 金流名稱。
	 * @param string    $current  訂單目前這次付款的單號；不知道就給空字串。
	 * @param string    $sent     通知裡的單號；沒有就給空字串。
	 * @param string    $result   通知的狀態代碼，寫進備註。
	 */
	public static function applies( \WC_Order $order, string $provider, string $current, string $sent, string $result ): bool {
		if ( self::is_earlier( $current, $sent ) ) {
			self::note(
				$order,
				$sent . ':' . $result,
				sprintf(
					/* translators: 1: payment provider, 2: store order number sent to the provider */
					__( '%1$s sent a result for an earlier payment attempt (%2$s). The order status was not changed.', 'moksa-for-woocommerce' ),
					$provider,
					$sent
				)
			);
			return false;
		}
		if ( $order->has_status( [ 'cancelled', 'refunded' ] ) ) {
			self::note(
				$order,
				$order->get_status() . ':' . $sent . ':' . $result,
				sprintf(
					/* translators: 1: payment provider, 2: status code */
					__( '%1$s sent a notice (%2$s) for this cancelled or refunded order. The order was not changed.', 'moksa-for-woocommerce' ),
					$provider,
					'' !== $result ? $result : '-'
				)
			);
			return false;
		}
		return true;
	}

	/** 送顧客去付款時記下單號。呼叫端要自己存訂單。 */
	public static function started( \WC_Order $order, string $number ): void {
		$order->update_meta_data( Keys::LATEST_PAYMENT_NO, $number );
	}

	/** 最近一次送出的單號；沒記過的訂單用那一家自己的欄位。 */
	public static function latest( \WC_Order $order, string $key ): string {
		$latest = (string) $order->get_meta( Keys::LATEST_PAYMENT_NO );
		return '' !== $latest ? $latest : (string) $order->get_meta( $key );
	}

	public static function is_earlier( string $current, string $sent ): bool {
		return '' !== $current && '' !== $sent && ! hash_equals( $current, $sent );
	}

	/** 金流會重送，同一則只寫一次。 */
	private static function note( \WC_Order $order, string $key, string $message ): void {
		$key  = substr( md5( $key ), 0, 12 );
		$seen = array_filter( explode( ',', (string) $order->get_meta( Keys::UNPAID_NOTICE_SEEN ) ) );
		if ( in_array( $key, $seen, true ) ) {
			return;
		}
		$seen[] = $key;
		$order->update_meta_data( Keys::UNPAID_NOTICE_SEEN, implode( ',', array_slice( $seen, -20 ) ) );
		$order->add_order_note( $message );
		$order->save();
	}

	private function __construct() {}
}
