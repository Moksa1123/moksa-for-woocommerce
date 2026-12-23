<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Emails;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 信件用的物流單號、物流商、查詢連結：各家物流都從 moksafowo_shipping_tracking_entries 取，
 * 信件範本換物流商也不用改。
 */
final class TrackingInfo {

	/** @return array<int,array<string,string>> */
	public static function entries( \WC_Order $order ): array {
		$method_id = '';
		foreach ( $order->get_shipping_methods() as $m ) {
			$method_id = (string) $m->get_method_id();
			break;
		}

		// 外部系統寫回單號的訂單可能沒選運送方式，method_id 為空仍要問各物流有沒有單號。
		$entries = apply_filters( 'moksafowo_shipping_tracking_entries', [], $order, $method_id );
		return self::normalize( is_array( $entries ) ? $entries : [] );
	}

	/**
	 * 信裡要列的物流：有單號才列，沒單號的不印空欄位。
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function numbered( \WC_Order $order ): array {
		return array_values( array_filter( self::entries( $order ), static fn( array $e ): bool => '' !== $e['tracking_no'] ) );
	}

	/** 會員的訂單頁有沒有顯示單號：in_account 由會在那一頁列出單號的物流標上。 */
	public static function shown_in_account( \WC_Order $order ): bool {
		return $order->get_customer_id() > 0 && in_array( '1', array_column( self::numbered( $order ), 'in_account' ), true );
	}

	/**
	 * 多包裹時單號用「, 」串起來，物流商去重；連結取第一個。
	 *
	 * @return array{tracking_number:string,carrier:string,tracking_url:string}
	 */
	public static function summary( \WC_Order $order ): array {
		$summary = self::summarize( self::entries( $order ) );
		if ( '' === $summary['tracking_number'] ) {
			// 沒有物流回單號時，用印單時記下的編號。
			$summary['tracking_number'] = (string) $order->get_meta( Keys::SHIPPING_LABEL_NUMBER );
		}
		return $summary;
	}

	/**
	 * @param array<int,array<string,string>> $entries normalize() 過的物流資料。
	 * @return array{tracking_number:string,carrier:string,tracking_url:string}
	 */
	public static function summarize( array $entries ): array {
		$numbers  = [];
		$carriers = [];
		$urls     = [];
		foreach ( $entries as $e ) {
			if ( '' !== $e['tracking_no'] ) {
				$numbers[] = $e['tracking_no'];
			}
			if ( '' !== $e['carrier'] ) {
				$carriers[] = $e['carrier'];
			}
			if ( '' !== $e['url'] ) {
				$urls[] = $e['url'];
			}
		}
		return [
			'tracking_number' => implode( ', ', array_values( array_unique( $numbers ) ) ),
			'carrier'         => implode( ', ', array_values( array_unique( $carriers ) ) ),
			'tracking_url'    => (string) ( array_values( array_unique( $urls ) )[0] ?? '' ),
		];
	}

	/**
	 * @param array<int,mixed> $entries 各物流 filter 回傳的原始資料。
	 * @return array<int,array<string,string>>
	 */
	public static function normalize( array $entries ): array {
		$out = [];
		foreach ( $entries as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$out[] = [
				'carrier'     => self::text( $e['carrier'] ?? '' ),
				'tracking_no' => self::text( $e['tracking_no'] ?? '' ),
				'url'         => self::text( $e['url'] ?? '' ),
				'mode'        => self::text( $e['mode'] ?? '' ),
				'temp_label'  => self::text( $e['temp_label'] ?? '' ),
				'in_account'  => self::text( $e['in_account'] ?? '' ),
			];
		}
		return $out;
	}

	/**
	 * 別的外掛 filter 回傳陣列或物件時當空字串，不讓改狀態、寄信的流程中斷。
	 *
	 * @param mixed $value 單一欄位的值。
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private function __construct() {}
}
