<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Tracking;

use Moksafowo\Modules\Shipping\Webhook\AbstractStatusMapper;

defined( 'ABSPATH' ) || exit;

/**
 * 嘉里大榮貨態 → 訂單狀態。代碼是 Parser 的共用貨態（另加 RETURNING＝退回寄件人中）。
 *
 * 收貨、轉運、配送中 → 設定的「出貨後」狀態（預設已出貨）；送達 → 設定的「送達後」狀態（預設完成）。
 * 異常、退回中只留備註；已退回走共用規則：取貨付款沒收到錢就取消，已付款留備註請商家處理。
 * 進度不倒退、已退款／取消／失敗的訂單不動，也由共用規則處理。
 */
final class StatusMapper extends AbstractStatusMapper {

	public const RETURNING = 'RETURNING';

	public const OPTION_SHIPPED   = 'moksafowo_ktj_order_status_shipped';
	public const OPTION_DELIVERED = 'moksafowo_ktj_order_status_delivered';

	public const DEFAULT_SHIPPED   = 'wc-moksa-shipped';
	public const DEFAULT_DELIVERED = 'wc-completed';

	/** 可選的訂單狀態（不含 wc- 前綴）。 */
	public const ALLOWED = [ 'moksa-shipped', 'completed' ];

	protected function provider_slug(): string {
		return 'ktj';
	}

	protected function returned_to_seller_codes(): array {
		return [ Parser::RETURNED ];
	}

	protected function code_map(): array {
		return self::map( (string) get_option( self::OPTION_SHIPPED, self::DEFAULT_SHIPPED ), (string) get_option( self::OPTION_DELIVERED, self::DEFAULT_DELIVERED ) );
	}

	/**
	 * 純組表（不碰資料庫），單元測試直接測。空字串＝不改訂單狀態。
	 *
	 * @return array<string,string>
	 */
	public static function map( string $shipped, string $delivered ): array {
		$out     = [];
		$shipped = self::slug( $shipped );
		if ( '' !== $shipped ) {
			$out[ Parser::PICKED_UP ]        = $shipped;
			$out[ Parser::IN_TRANSIT ]       = $shipped;
			$out[ Parser::OUT_FOR_DELIVERY ] = $shipped;
		}
		$delivered = self::slug( $delivered );
		if ( '' !== $delivered ) {
			$out[ Parser::DELIVERED ] = $delivered;
		}
		return $out;
	}

	/**
	 * 貨況事件對應的貨態：退回中的事件（含退回後的送達）一律算 RETURNING。
	 *
	 * @param array<string,mixed> $event Parser::latest() 的一筆，或存著的貨況。
	 */
	public static function effective( array $event ): string {
		$status = (string) ( $event['status'] ?? '' );
		if ( ! empty( $event['returning'] ) && Parser::RETURNED !== $status ) {
			return self::RETURNING;
		}
		return $status;
	}

	/** 只收進度表裡的狀態（其他狀態擋不住倒退），不在裡面就當「不改」。 */
	private static function slug( string $status ): string {
		$status = trim( $status );
		$status = str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
		return in_array( $status, self::ALLOWED, true ) ? $status : '';
	}
}
