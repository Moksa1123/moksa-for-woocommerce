<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Admin;

use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

// 停用的付款方式舊訂單仍要能退款：WC 要找得到 gateway 物件才顯示「透過金流退款」，所以後台訂單頁與退款請求時全部註冊。
final class RefundContext {

	public static function needs_all_gateways(): bool {
		if ( ! is_admin() ) {
			return false;
		}
		if ( wp_doing_ajax() ) {
			$action = sanitize_key( Input::request( 'action' ) );
			return 'woocommerce_refund_line_items' === $action;
		}
		$page = sanitize_key( Input::get( 'page' ) );
		if ( 'wc-orders' === $page ) {
			return true;
		}
		global $pagenow;
		return 'post.php' === $pagenow;
	}
}
