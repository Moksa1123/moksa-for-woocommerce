<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Admin;

use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

/**
 * 後台資源只在用得到的頁面載入：訂單編輯頁、外掛自己的設定分頁。
 *
 * admin_enqueue_scripts 的 hook 只分得出 post.php 和 HPOS 的訂單頁：post.php 也是商品、文章的編輯頁，
 * HPOS 的訂單頁也包含訂單列表。這裡再看文章類型與 action，只有真的在編輯訂單（或舊訂單表的訂閱）時才算。
 */
final class AdminScreen {

	/** 舊訂單表（文章）時代會出現訂單 metabox 的文章類型。 */
	private const POST_TYPES = [ 'shop_order', 'shop_subscription' ];

	/** 外掛自己的 WC 設定分頁（Moksa 電商工具、以及 LINE Pay、統一金流獨立的分頁）。 */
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
