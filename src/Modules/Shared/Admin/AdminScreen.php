<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Admin;

use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

// post.php 也是商品、文章的編輯頁，HPOS 訂單頁也含列表，所以再看文章類型與 action。
final class AdminScreen {

	private const POST_TYPES = [ 'shop_order', 'shop_subscription' ];

	private const SETTINGS_TABS = [ 'moksa-for-woocommerce', 'moksafowo-linepay', 'moksafowo_payuni' ];

	public static function is_order_edit( string $hook ): bool {
		if ( 'post.php' === $hook || 'post-new.php' === $hook ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			return $screen && in_array( (string) $screen->post_type, self::POST_TYPES, true );
		}
		if ( 'woocommerce_page_wc-orders' === $hook ) {
			return in_array( sanitize_key( Input::get( 'action' ) ), [ 'edit', 'new' ], true );
		}
		return false;
	}

	public static function is_moksa_settings( string $hook ): bool {
		return 'woocommerce_page_wc-settings' === $hook && in_array( sanitize_key( Input::get( 'tab' ) ), self::SETTINGS_TABS, true );
	}

	private function __construct() {}
}
