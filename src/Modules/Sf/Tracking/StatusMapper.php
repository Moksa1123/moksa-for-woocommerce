<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Tracking;

use Moksafowo\Modules\Sf\Api\RouteCodes;
use Moksafowo\Modules\Shipping\Webhook\AbstractStatusMapper;

defined( 'ABSPATH' ) || exit;

/**
 * 順豐路由 → 訂單狀態。已收件、轉運、派送中 → 設定的「出貨後」狀態；送達 → 「送達後」狀態。
 * 退回中的包裹送達（回到寄件人）算 RETURNED，走共用規則：貨到付款沒收到錢就取消，已付款留備註。
 */
final class StatusMapper extends AbstractStatusMapper {

	public const RETURNED = 'RETURNED';

	public const OPTION_SHIPPED   = 'moksafowo_sf_order_status_shipped';
	public const OPTION_DELIVERED = 'moksafowo_sf_order_status_delivered';

	public const DEFAULT_SHIPPED   = 'wc-moksa-shipped';
	public const DEFAULT_DELIVERED = 'wc-completed';

	/** 可選的訂單狀態（不含 wc- 前綴）。 */
	public const ALLOWED = [ 'moksa-shipped', 'completed' ];

	protected function provider_slug(): string {
		return 'sf';
	}

	protected function returned_to_seller_codes(): array {
		return [ self::RETURNED ];
	}

	protected function code_map(): array {
		return self::map( (string) get_option( self::OPTION_SHIPPED, self::DEFAULT_SHIPPED ), (string) get_option( self::OPTION_DELIVERED, self::DEFAULT_DELIVERED ) );
	}

	/**
	 * 純組表，單元測試直接測。空字串＝不改訂單狀態。
	 *
	 * @return array<string,string>
	 */
	public static function map( string $shipped, string $delivered ): array {
		$out     = [];
		$shipped = self::slug( $shipped );
		if ( '' !== $shipped ) {
			$out[ RouteCodes::PICKED_UP ]        = $shipped;
			$out[ RouteCodes::IN_TRANSIT ]       = $shipped;
			$out[ RouteCodes::OUT_FOR_DELIVERY ] = $shipped;
		}
		$delivered = self::slug( $delivered );
		if ( '' !== $delivered ) {
			$out[ RouteCodes::DELIVERED ] = $delivered;
		}
		return $out;
	}

	private static function slug( string $status ): string {
		$status = trim( $status );
		$status = str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
		return in_array( $status, self::ALLOWED, true ) ? $status : '';
	}
}
