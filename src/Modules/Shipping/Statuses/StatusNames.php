<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Statuses;

use Moksafowo\Settings\AdvancedSections;
use Moksafowo\Settings\Memo;

defined( 'ABSPATH' ) || exit;

/** 訂單狀態改顯示名稱：只換文字、代碼不變，空白就用原名。 */
final class StatusNames {

	/** 結帳草稿是 WC 內部用的，不開放改名。 */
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
		// 各狀態在 init 註冊，排在最後再改名稱。
		add_action( 'init', [ __CLASS__, 'rename_registered' ], 99 );
		// 傳統訂單列表與 HPOS 各一個 filter。
		add_filter( 'bulk_actions-edit-shop_order', [ __CLASS__, 'rename_bulk_actions' ], 99 );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ __CLASS__, 'rename_bulk_actions' ], 99 );
	}

	public static function rename_bulk_actions( array $actions ): array {
		foreach ( self::SLUGS as $slug ) {
			$name = self::custom( $slug );
			if ( '' !== $name && isset( $actions[ 'mark_' . $slug ] ) ) {
				$actions[ 'mark_' . $slug ] = sprintf(
					/* translators: %s: order status label */
					__( 'Change status to: %s', 'moksa-for-woocommerce' ),
					// WP 批次選單輸出 option 文字時不跳脫。
					esc_html( $name )
				);
			}
		}
		return $actions;
	}

	public static function option( string $slug ): string {
		return 'moksafowo_order_status_name_' . str_replace( '-', '_', $slug );
	}

	public static function custom( string $slug ): string {
		if ( ! in_array( $slug, self::SLUGS, true ) || ! AdvancedSections::is_on( AdvancedSections::STATUS_NAMES ) ) {
			return '';
		}
		return trim( sanitize_text_field( (string) Memo::get( self::option( $slug ), '' ) ) );
	}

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
	 * 這段文字會原樣放進連結且之後再經 sprintf，名稱要先跳脫、% 寫成 %%。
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

	/** 暫時拿掉改名 filter 再讀，欄位提示才會是原名。 */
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
