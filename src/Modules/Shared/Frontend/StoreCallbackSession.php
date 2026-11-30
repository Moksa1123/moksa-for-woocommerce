<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Frontend;

use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

/**
 * 超商選店地圖選完後，物流商用跨站 POST 把瀏覽器送回本站的回呼網址。
 *
 * 跨站 POST 不帶 SameSite=Lax 的登入 cookie，但瀏覽器可能仍帶上 WooCommerce 的 session cookie
 * （沒標 SameSite、剛設定不久的 cookie 會帶）。WooCommerce 看到「沒登入卻拿著會員的 session」
 * 會把那位會員的 session 整筆刪掉：顧客回到結帳頁時運送方式變回預設、選店與購物車狀態不見。
 *
 * 這幾個回呼只寫一次性 token，不讀寫 session，所以在 WooCommerce 載入 session 之前
 * 把會員的 session cookie 從這次請求拿掉，讓它改開一個空的訪客 session，不動到會員的資料。
 * 回到結帳頁是一般的 GET 導頁，登入與 session cookie 都會帶上，再兌換 token。
 */
final class StoreCallbackSession {

	/** 只寫 token、不靠 session 的選店回呼（wc-api 名稱）。 */
	private const CALLBACKS = [
		'moksafowo_ecpay_shipping_map_callback',
		'moksafowo_newebpay_shipping_map_callback',
		'moksafowo_payuni_store_callback',
	];

	/** 用到這幾個回呼的物流模組。 */
	private const MODULES = [ 'ecpay_shipping', 'newebpay_shipping', 'payuni_shipping' ];

	public static function init(): void {
		// 物流模組在 woocommerce_init 才啟動，比 WC 載入 session 晚，所以這裡直接看模組開關。
		$any = false;
		foreach ( self::MODULES as $key ) {
			if ( 'yes' === get_option( 'moksafowo_' . $key . '_enabled', 'no' ) ) {
				$any = true;
				break;
			}
		}
		if ( ! $any ) {
			return;
		}
		// WooCommerce 在 init 優先序 0 載入購物車與 session，要排在它前面。
		add_action( 'init', [ __CLASS__, 'detach_member_session' ], -1 );
	}

	public static function detach_member_session(): void {
		if ( ! self::is_store_callback() || is_user_logged_in() ) {
			return;
		}
		$cookies = map_deep( wp_unslash( $_COOKIE ), 'sanitize_text_field' );
		foreach ( (array) $cookies as $name => $value ) {
			$name = (string) $name;
			if ( ! str_starts_with( $name, 'wp_woocommerce_session_' ) || ! is_string( $value ) ) {
				continue;
			}
			// 欄位以 | 分隔（較舊的 WooCommerce 用 ||），第一欄是顧客 ID。
			$parts       = preg_split( '/\|+/', $value );
			$customer_id = (string) ( $parts[0] ?? '' );
			// 訪客的 session（t_ 開頭）不會被刪，照常使用；只拿掉會員的。
			if ( '' !== $customer_id && ctype_digit( $customer_id ) ) {
				unset( $_COOKIE[ $name ] );
			}
		}
	}

	private static function is_store_callback(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			return false;
		}
		$api = sanitize_key( Input::get( 'wc-api' ) );
		if ( '' === $api ) {
			$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
			if ( preg_match( '#/wc-api/([a-z0-9_-]+)/?$#i', $path, $m ) ) {
				$api = sanitize_key( $m[1] );
			}
		}
		return in_array( $api, self::CALLBACKS, true );
	}
}
