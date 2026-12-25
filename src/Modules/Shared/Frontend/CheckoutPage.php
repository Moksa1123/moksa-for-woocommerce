<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Frontend;

defined( 'ABSPATH' ) || exit;

/** 目前這一頁用的是區塊結帳還是傳統結帳。同一家店兩種都可能有，不能只看 WooCommerce 設定的結帳頁。 */
final class CheckoutPage {

	public static function is_block(): bool {
		// 區塊結帳走 Store API，會用 AJAX 更新和送單的只有傳統結帳。
		if ( wp_doing_ajax() ) {
			return false;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		if ( has_block( 'woocommerce/checkout', $post ) ) {
			return true;
		}
		if ( has_shortcode( $post->post_content, 'woocommerce_checkout' ) || has_block( 'woocommerce/classic-shortcode', $post ) ) {
			return false;
		}
		// 區塊放在網站範本時，頁面內容看不到；範本只套用在 WooCommerce 設定的結帳頁。
		return (int) wc_get_page_id( 'checkout' ) === $post->ID && self::block_in_template( $post );
	}

	/** WooCommerce 的結帳範本叫 page-checkout，舊名是 checkout；頁面也可以另外指定範本。 */
	private static function block_in_template( \WP_Post $post ): bool {
		static $found = null;
		if ( null !== $found ) {
			return $found;
		}
		$found = false;
		if ( ! wp_is_block_theme() && ! current_theme_supports( 'block-templates' ) ) {
			return $found;
		}
		$custom = (string) get_page_template_slug( $post );
		$slugs  = '' !== $custom ? [ $custom ] : [ 'page-checkout', 'checkout' ];
		foreach ( get_block_templates( [ 'slug__in' => $slugs ] ) as $template ) {
			if ( has_block( 'woocommerce/checkout', (string) $template->content ) ) {
				$found = true;
				break;
			}
		}
		return $found;
	}

	private function __construct() {}
}
