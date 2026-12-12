<?php

declare( strict_types=1 );

namespace Moksafowo\Http;

defined( 'ABSPATH' ) || exit;

/** 讀 WP 實際派送的 REST 路由，不看 REQUEST_URI（查詢字串可偽造）。 */
final class StoreApi {

	public static function is_request(): bool {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return false;
		}
		$wp    = $GLOBALS['wp'] ?? null;
		$route = $wp instanceof \WP && isset( $wp->query_vars['rest_route'] ) ? (string) $wp->query_vars['rest_route'] : '';
		return str_starts_with( ltrim( $route, '/' ), 'wc/store/' );
	}

	private function __construct() {}
}
