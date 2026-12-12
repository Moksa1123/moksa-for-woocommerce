<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Admin;

defined( 'ABSPATH' ) || exit;

final class LastError {

	public static function record( \WC_Order $order, string $meta_key, string $provider, array $result ): array {
		// 因為已經有發票而沒開，不是開立失敗：不記，免得訂單帶著失敗紀錄、列表又優先挑這家重試。
		if ( ! empty( $result['blocked'] ) ) {
			return $result;
		}
		$fresh = wc_get_order( $order->get_id() );
		if ( ! $fresh instanceof \WC_Order ) {
			return $result;
		}
		if ( ! empty( $result['ok'] ) ) {
			if ( '' !== (string) $fresh->get_meta( $meta_key ) ) {
				$fresh->delete_meta_data( $meta_key );
				$fresh->save();
			}
			return $result;
		}
		$message = trim( (string) ( $result['message'] ?? '' ) );
		$fresh->update_meta_data(
			$meta_key,
			[
				'provider' => $provider,
				'message'  => '' !== $message ? $message : __( 'Unknown error', 'moksa-for-woocommerce' ),
				'time'     => time(),
			]
		);
		$fresh->save();
		return $result;
	}

	/** @return array{provider: string, message: string, time: int}|null */
	public static function get( \WC_Order $order, string $meta_key ): ?array {
		$raw = $order->get_meta( $meta_key );
		if ( ! is_array( $raw ) || '' === (string) ( $raw['message'] ?? '' ) ) {
			return null;
		}
		return [
			'provider' => (string) ( $raw['provider'] ?? '' ),
			'message'  => (string) $raw['message'],
			'time'     => (int) ( $raw['time'] ?? 0 ),
		];
	}
}
