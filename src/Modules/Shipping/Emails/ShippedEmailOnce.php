<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Emails;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 已出貨信每張訂單只寄一次：狀態重複設成已出貨、改走再改回來，都不重寄。 */
final class ShippedEmailOnce {

	public const SENT   = 'sent';
	public const LEGACY = 'legacy';

	public static function done( \WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( Keys::SHIPPED_EMAIL_SENT );
	}

	/** 只寫進物件，由呼叫端存檔。 */
	public static function mark( \WC_Order $order, string $reason = self::SENT ): void {
		$order->update_meta_data( Keys::SHIPPED_EMAIL_SENT, self::LEGACY === $reason ? self::LEGACY : self::SENT );
	}

	private function __construct() {}
}
