<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

defined( 'ABSPATH' ) || exit;

final class Rest {

	const REST_NAMESPACE = 'moksa-for-woocommerce/v1';

	public static function register(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/order-lookup',
			[
				'methods'             => 'GET',
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_shop_orders' );
				},
				'args'                => [
					'number' => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
				'callback'            => [ self::class, 'lookup' ],
			]
		);
	}

	public static function lookup( \WP_REST_Request $request ): \WP_REST_Response {
		$term    = (string) $request->get_param( 'number' );
		$results = OrderNumberLookup::resolve( $term, 10 );

		$out = [];
		foreach ( $results as $order ) {
			$out[] = [
				'id'       => $order['id'],
				'label'    => sprintf(
					/* translators: 1: order number, 2: buyer name, 3: order status, 4: order total */
					__( 'Order #%1$s · %2$s · %3$s · %4$s', 'moksa-for-woocommerce' ),
					$order['number'],
					$order['name'],
					$order['status'],
					$order['total']
				),
				'edit_url' => $order['edit_url'],
			];
		}

		return rest_ensure_response( $out );
	}
}
