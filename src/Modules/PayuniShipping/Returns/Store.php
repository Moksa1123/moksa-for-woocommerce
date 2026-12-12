<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping\Returns;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 訂單上的退貨紀錄；每筆另寫一列 PAYUNI_RETURN_REF 供通知反查（7-11 是 12 碼編號＋驗證碼，黑貓是物流序號）。 */
final class Store {

	public const TYPE_C2B  = 'c2b';
	public const TYPE_HOME = 'home';

	public static function all( \WC_Order $order ): array {
		$raw = $order->get_meta( Keys::PAYUNI_RETURNS );
		if ( ! is_array( $raw ) ) {
			return [];
		}
		return array_values( array_filter( $raw, 'is_array' ) );
	}

	/** 呼叫端負責 save。 */
	public static function add( \WC_Order $order, array $record ): void {
		$records   = self::all( $order );
		$records[] = $record;
		$order->update_meta_data( Keys::PAYUNI_RETURNS, $records );
		$ref = (string) ( $record['ref'] ?? '' );
		if ( '' !== $ref ) {
			$order->add_meta_data( Keys::PAYUNI_RETURN_REF, $ref, false );
		}
	}

	/** 呼叫端負責 save。找不到回 null。 */
	public static function update( \WC_Order $order, string $ref, array $fields ): ?array {
		$records = self::all( $order );
		foreach ( $records as $i => $record ) {
			if ( (string) ( $record['ref'] ?? '' ) === $ref ) {
				$records[ $i ] = array_merge( $record, $fields );
				$order->update_meta_data( Keys::PAYUNI_RETURNS, $records );
				return $records[ $i ];
			}
		}
		return null;
	}

	public static function find( \WC_Order $order, string $ref ): ?array {
		foreach ( self::all( $order ) as $record ) {
			if ( (string) ( $record['ref'] ?? '' ) === $ref ) {
				return $record;
			}
		}
		return null;
	}

	public static function find_order( string $ref ): ?\WC_Order {
		if ( '' === $ref ) {
			return null;
		}
		$ids = \Moksafowo\Order\Lookup::orders(
			[
				'limit'                            => 2,
				'return'                           => 'ids',
				'type'                             => 'shop_order',
				'status'                           => 'all',
				\Moksafowo\Order\Lookup::QUERY_VAR => [
					'key'   => Keys::PAYUNI_RETURN_REF,
					'value' => $ref,
				],
			]
		);
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof \WC_Order && null !== self::find( $order, $ref ) ) {
				return $order;
			}
		}
		return null;
	}
}
