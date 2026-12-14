<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Emails;

use Moksafowo\Modules\Ktj\Shipment;
use Moksafowo\Modules\Ktj\Support\Bln;

defined( 'ABSPATH' ) || exit;

/**
 * 出貨通知信、批次列印、客服查單的「查詢貨況」列。
 * 單號可能由外部系統寫回，訂單選的物流方式不一定是嘉里大榮（例如顧客選一般宅配、出貨端改走嘉里大榮），
 * 所以刻意不比對 method_id，只看訂單上有沒有有效單號；別家物流也有單號時兩列都會列出。
 */
final class EmailTrackingProvider {

	public const TRACKING_URL = 'https://www.kerrytj.com/zh/checking';

	public static function init(): void {
		add_filter( 'moksafowo_shipping_tracking_entries', [ __CLASS__, 'maybe_provide' ], 10, 2 );
	}

	/**
	 * @param array<int,array<string,string>> $entries 其他物流已提供的列。
	 * @param \WC_Order|mixed                 $order   訂單。
	 * @return array<int,array<string,string>>
	 */
	public static function maybe_provide( $entries, $order ): array {
		$entries = is_array( $entries ) ? $entries : [];
		if ( ! $order instanceof \WC_Order || ! Shipment::has_active( $order ) ) {
			return $entries;
		}
		$data      = Shipment::read( $order );
		$entries[] = self::entry( $data['bln'], $data['temperature'] );
		return $entries;
	}

	/**
	 * @param string $bln         託運單號。
	 * @param string $temperature 溫層代碼。
	 * @return array<string,string>
	 */
	public static function entry( string $bln, string $temperature ): array {
		return [
			'carrier'     => __( 'Kerry TJ home delivery', 'moksa-for-woocommerce' ),
			'tracking_no' => $bln,
			'url'         => self::TRACKING_URL,
			'mode'        => 'prefill-needed',
			'temp_label'  => Bln::is_temperature( $temperature ) ? Bln::temperature_label( $temperature ) : '',
		];
	}
}
