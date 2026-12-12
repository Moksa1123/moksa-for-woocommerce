<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

defined( 'ABSPATH' ) || exit;

final class QueryOrders {

	public static function run( $input ): array {
		$status = is_array( $input ) && ! empty( $input['status'] )
			? str_replace( 'wc-', '', sanitize_key( (string) $input['status'] ) )
			: '';
		if ( in_array( $status, array( 'all', 'any', 'breakdown' ), true ) ) {
			$status = '';
		}

		$breakdown = array();
		$total     = 0;
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$bare  = str_replace( 'wc-', '', $slug );
			$count = (int) wc_orders_count( $bare );
			if ( $count > 0 ) {
				$breakdown[] = array(
					'status' => $label,
					'slug'   => $bare,
					'count'  => $count,
				);
				$total      += $count;
			}
		}

		$out = array(
			'total'     => $total,
			'breakdown' => $breakdown,
		);

		if ( '' !== $status ) {
			$ids    = wc_get_orders(
				array(
					'status'  => $status,
					'return'  => 'ids',
					'limit'   => 10,
					'orderby' => 'date',
					'order'   => 'DESC',
				)
			);
			$orders = array();
			foreach ( $ids as $id ) {
				$order = wc_get_order( $id );
				if ( ! $order ) {
					continue;
				}
				$name     = trim( $order->get_formatted_billing_full_name() );
				$orders[] = array(
					'id'       => (int) $id,
					'number'   => (string) $order->get_order_number(),
					'name'     => '' !== $name ? $name : __( '(no name)', 'moksa-for-woocommerce' ),
					'total'    => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
					'edit_url' => $order->get_edit_order_url(),
				);
			}
			$out['requested_status'] = $status;
			$out['orders']           = $orders;
		}

		return $out;
	}
}
