<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Frontend;

defined( 'ABSPATH' ) || exit;

// 選店 token 只給開地圖的那個瀏覽器兌換：開地圖時記下 owner，兌換時比對。
final class StoreSessionOwner {

	// 訪客沒有 session cookie 時先建立。
	public static function current(): string {
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}
		if ( ! WC()->session ) {
			WC()->initialize_session();
		}
		if ( ! WC()->session ) {
			return '';
		}
		if ( ! headers_sent() && method_exists( WC()->session, 'has_session' ) && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		return (string) WC()->session->get_customer_id();
	}

	// 給會原樣帶回的地圖參數用：以 session 算 HMAC，每個瀏覽器不同。
	public static function tag( string $scope ): string {
		return substr( hash_hmac( 'sha256', $scope . '|' . self::current(), wp_salt( 'nonce' ) ), 0, 20 );
	}

	public static function matches( $owner ): bool {
		$owner = (string) $owner;
		return '' !== $owner && hash_equals( $owner, self::current() );
	}

	private function __construct() {}
}
