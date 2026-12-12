<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Emails;

use Moksafowo\Modules\NewebpayShipping\Module;
use Moksafowo\Modules\Shipping\Tracking\TrackingLink;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 把藍新物流編號送進出貨通知信（資料平鋪在 order meta，直接組一筆）。 */
final class EmailTrackingProvider {

	public static function init(): void {
		add_filter( 'moksafowo_shipping_tracking_entries', [ __CLASS__, 'maybe_provide' ], 10, 3 );
	}

	public static function maybe_provide( array $entries, \WC_Order $order, string $method_id ): array {
		if ( ! isset( Module::method_map()[ $method_id ] ) ) {
			return $entries;
		}

		$info = TrackingLink::for_newebpay_record(
			[
				'ship_type' => (string) $order->get_meta( Keys::NEWEBPAY_SHIPPING_SHIP_TYPE ),
				'lgs_no'    => (string) $order->get_meta( Keys::NEWEBPAY_SHIPPING_LGS_NO ),
			]
		);
		if ( null === $info ) {
			return $entries;
		}

		$entries[] = [
			'carrier'     => (string) $info['carrier'],
			'tracking_no' => (string) $info['tracking_no'],
			'url'         => (string) $info['url'],
			'mode'        => (string) $info['mode'],
			'temp_label'  => '', // 藍新物流沒有溫層分類
		];
		return $entries;
	}
}
