<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayShipping\Support;

defined( 'ABSPATH' ) || exit;

/** 速買配黑貓代收金額下限：最小包裹運費 130＋最小代收手續費 30。 */
final class TcatCod {

	public const MIN = 160;

	/** 要代收、但金額低於下限（0 元不代收，不算）。 */
	public static function too_low( int $amount ): bool {
		return $amount > 0 && $amount < self::MIN;
	}

	public static function too_low_message( int $amount ): string {
		return sprintf(
			/* translators: 1: amount to collect, 2: minimum amount */
			__( 'SmilePay T-Cat can only collect cash on delivery of NT$%2$d or more (the smallest parcel fee plus the collection fee). This shipment would collect NT$%1$d. Change the payment method to one that is paid in advance, or create the shipment in the SmilePay dashboard.', 'moksa-for-woocommerce' ),
			$amount,
			self::MIN
		);
	}

	private function __construct() {}
}
