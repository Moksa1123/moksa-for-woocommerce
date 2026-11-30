<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Statuses;

use Moksafowo\Settings\AdvancedSections;

defined( 'ABSPATH' ) || exit;

/**
 * 訂單狀態的顯示名稱：站長可以把 WooCommerce 內建狀態與 Moksa 物流狀態改成自己店裡的叫法
 * （例如「保留」叫「新訂單」）。只換顯示的文字，狀態代碼不變，所以訂單、報表、串接都不受影響。
 * 欄位空白就用原本的名稱。
 */
final class StatusNames {

	/** 可以改名的狀態（不含 wc- 前綴）。結帳草稿是 WooCommerce 內部用的，不開放。 */
	public const SLUGS = [
		'pending',
		'processing',
		'on-hold',
		'completed',
		'cancelled',
		'refunded',
		'failed',
		'moksa-shipped',
		'moksa-cvs-arrived',
		'moksa-store-closed',
		'moksa-unclaimed',
	];

	public static function init(): void {
		if ( ! AdvancedSections::is_on( AdvancedSections::STATUS_NAMES ) ) {
			return;
		}
		add_filter( 'wc_order_statuses', [ __CLASS__, 'rename_list' ], 99 );
		// 各狀態在 init 註冊（WooCommerce 與 Moksa 都是），排在最後再改已註冊的名稱與計數文字。
		add_action( 'init', [ __CLASS__, 'rename_registered' ], 99 );
		// 批次動作「變更狀態為…」也要跟著換名稱（傳統訂單列表與 HPOS 各一個 filter）。
		add_filter( 'bulk_actions-edit-shop_order', [ __CLASS__, 'rename_bulk_actions' ], 99 );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ __CLASS__, 'rename_bulk_actions' ], 99 );
	}

	/**
	 * @param array<string,string> $actions 批次動作。
	 * @return array<string,string>
	 */
	public static function rename_bulk_actions( array $actions ): array {
		foreach ( self::SLUGS as $slug ) {
			$name = self::custom( $slug );
			if ( '' !== $name && isset( $actions[ 'mark_' . $slug ] ) ) {
				$actions[ 'mark_' . $slug ] = sprintf(
					/* translators: %s: order status label */
					__( 'Change status to: %s', 'moksa-for-woocommerce' ),
					// WP 的批次選單輸出 option 文字時不跳脫。
					esc_html( $name )
				);
			}
		}
		return $actions;
	}

	public static function option( string $slug ): string {
		return 'moksafowo_order_status_name_' . str_replace( '-', '_', $slug );
	}

	/** 站長填的名稱；沒填或區塊關閉時回空字串。 */
	public static function custom( string $slug ): string {
		if ( ! in_array( $slug, self::SLUGS, true ) || ! AdvancedSections::is_on( AdvancedSections::STATUS_NAMES ) ) {
			return '';
		}
		return trim( sanitize_text_field( (string) get_option( self::option( $slug ), '' ) ) );
	}

	/**
	 * @param array<string,string> $statuses wc- 前綴 => 名稱。
	 * @return array<string,string>
	 */
	public static function rename_list( array $statuses ): array {
		foreach ( self::SLUGS as $slug ) {
			$name = self::custom( $slug );
			if ( '' !== $name && isset( $statuses[ 'wc-' . $slug ] ) ) {
				$statuses[ 'wc-' . $slug ] = $name;
			}
		}
		return $statuses;
	}

	public static function rename_registered(): void {
		foreach ( self::SLUGS as $slug ) {
			$name = self::custom( $slug );
			$obj  = get_post_status_object( 'wc-' . $slug );
			if ( '' === $name || null === $obj ) {
				continue;
			}
			$obj->label       = $name;
			$obj->label_count = self::label_count( $name );
		}
	}

	/**
	 * 訂單列表上方篩選連結用的「名稱 (數量)」。這段文字會原樣放進連結裡，所以名稱要先跳脫；
	 * 之後會再經過 sprintf，名稱裡的 % 要寫成 %%。
	 *
	 * @return array{0:string,1:string,singular:string,plural:string,context:null,domain:null}
	 */
	public static function label_count( string $name ): array {
		$text = str_replace( '%', '%%', esc_html( $name ) ) . ' <span class="count">(%s)</span>';
		return [
			0          => $text,
			1          => $text,
			'singular' => $text,
			'plural'   => $text,
			'context'  => null,
			'domain'   => null,
		];
	}

	/**
	 * 設定頁用的原本名稱：暫時拿掉改名的 filter 再讀，欄位提示才會是 WooCommerce／Moksa 的原名。
	 *
	 * @return array<string,string> 不含 wc- 前綴 => 原本名稱。
	 */
	public static function default_names(): array {
		$had = has_filter( 'wc_order_statuses', [ __CLASS__, 'rename_list' ] );
		if ( false !== $had ) {
			remove_filter( 'wc_order_statuses', [ __CLASS__, 'rename_list' ], 99 );
		}
		$all = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : [];
		if ( false !== $had ) {
			add_filter( 'wc_order_statuses', [ __CLASS__, 'rename_list' ], 99 );
		}
		$out = [];
		foreach ( self::SLUGS as $slug ) {
			if ( isset( $all[ 'wc-' . $slug ] ) ) {
				$out[ $slug ] = (string) $all[ 'wc-' . $slug ];
			}
		}
		return $out;
	}
}
