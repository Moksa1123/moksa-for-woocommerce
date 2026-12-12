<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

use Moksafowo\Modules\Shipping\Admin\BatchPrintAdminUI;

defined( 'ABSPATH' ) || exit;

// 列印本身無破壞性，但牽涉物流商互動，所以也走確認關卡。
final class PrintShippingLabel {

	const CAP = 'edit_shop_orders';
	const MAX = 50;

	public static function prepare( $args ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires permission to edit orders.', 'moksa-for-woocommerce' ) );
		}

		$refs = self::normalize_refs( is_array( $args ) ? ( $args['orders'] ?? '' ) : '' );
		if ( empty( $refs ) ) {
			return new \WP_Error( 'moksafowo_ai_no_orders', __( 'No orders were given to print.', 'moksa-for-woocommerce' ) );
		}

		$ids     = array();
		$numbers = array();
		$invalid = array();
		foreach ( $refs as $ref ) {
			$id    = absint( preg_replace( '/[^0-9]/', '', $ref ) );
			$order = $id ? wc_get_order( $id ) : false;
			if ( ! $order || 'shop_order' !== $order->get_type() ) {
				$invalid[] = $ref;
				continue;
			}
			$ids[ $order->get_id() ] = $order->get_id();
			$numbers[]               = '#' . $order->get_order_number();
		}

		if ( empty( $ids ) ) {
			return new \WP_Error( 'moksafowo_ai_no_orders', __( 'No valid orders were found.', 'moksa-for-woocommerce' ) );
		}

		$paper   = ( is_array( $args ) && isset( $args['paper'] ) && in_array( (string) $args['paper'], array( '2', 'a6', 'A6' ), true ) ) ? '2' : '1';
		$summary = sprintf(
			/* translators: 1: order count, 2: order numbers, 3: paper size */
			__( 'Print shipping labels for %1$d orders (%2$s) on %3$s paper.', 'moksa-for-woocommerce' ),
			count( $ids ),
			implode( ' ', $numbers ),
			'2' === $paper ? 'A6' : 'A4'
		);
		if ( ! empty( $invalid ) ) {
			// 只列數量：找不到的參照是模型給的原文，放進確認視窗可能夾帶誤導說明。
			$summary .= ' ' . sprintf(
				/* translators: %d: number of order references that were not found */
				_n( '(%d order was not found and will be skipped.)', '(%d orders were not found and will be skipped.)', count( $invalid ), 'moksa-for-woocommerce' ),
				count( $invalid )
			);
		}

		return array(
			'order_ids' => array_values( $ids ),
			'paper'     => $paper,
			'summary'   => $summary,
		);
	}

	public static function apply( array $params ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires permission to edit orders.', 'moksa-for-woocommerce' ) );
		}
		$ids   = is_array( $params['order_ids'] ?? null ) ? array_map( 'absint', $params['order_ids'] ) : array();
		$paper = (string) ( $params['paper'] ?? '1' );

		$result = BatchPrintAdminUI::build_print_url( $ids, $paper );
		if ( empty( $result['ok'] ) ) {
			return new \WP_Error( 'moksafowo_ai_print_failed', (string) ( $result['message'] ?? __( 'The labels could not be generated.', 'moksa-for-woocommerce' ) ) );
		}

		$message = sprintf(
			/* translators: %d: number of labels */
			__( '✅ %d shipping labels are ready and the print page is opening.', 'moksa-for-woocommerce' ),
			(int) $result['count']
		);
		if ( ! empty( $result['skipped'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %d: skipped count */
				__( '(%d orders skipped because they have no label)', 'moksa-for-woocommerce' ),
				(int) $result['skipped']
			);
		}

		return array(
			'print_url' => (string) $result['url'],
			'message'   => $message,
		);
	}

	private static function normalize_refs( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,，、]+/u', $raw ) ?: array();
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			$item = trim( (string) $item );
			if ( '' !== $item ) {
				$out[ $item ] = $item;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX );
	}
}
