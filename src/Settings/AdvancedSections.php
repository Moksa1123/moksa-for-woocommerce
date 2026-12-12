<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

defined( 'ABSPATH' ) || exit;

/** 進階設定的區塊總開關：關掉就不註冊該區的 hook；子項的判斷一定要先問過 is_on()。 */
final class AdvancedSections {

	public const SHIPPING_COMMON = 'shipping_common';
	public const ORDER_STATUSES  = 'order_statuses';
	public const STATUS_COLORS   = 'status_colors';
	public const STATUS_NAMES    = 'status_names';
	public const TW_ADDRESS      = 'tw_address';
	public const TW_FIELD_LAYOUT = 'tw_field_layout';
	public const ORDER_LOOKUP    = 'order_lookup';

	/** 訂單查號沿用 moksafowo_order_lookup_enabled，避免兩個開關管同一件事。 */
	private const CUSTOM_OPTIONS = [
		self::ORDER_LOOKUP => 'moksafowo_order_lookup_enabled',
	];

	private const DEFAULTS = [
		self::ORDER_LOOKUP => 'no',
	];

	public static function option( string $section ): string {
		return self::CUSTOM_OPTIONS[ $section ] ?? 'moksafowo_advanced_' . $section . '_enabled';
	}

	public static function is_on( string $section ): bool {
		$default = self::DEFAULTS[ $section ] ?? 'yes';
		return 'yes' === get_option( self::option( $section ), $default );
	}

	/** @return array<string,mixed> */
	public static function toggle_field( string $section, string $desc ): array {
		return [
			'title'   => __( 'Enable this section', 'moksa-for-woocommerce' ),
			'id'      => self::option( $section ),
			'type'    => 'checkbox',
			'default' => self::DEFAULTS[ $section ] ?? 'yes',
			'desc'    => $desc,
			// 不要加 'checkboxgroup'：給空字串會讓 checkbox 被丟到 <table> 外面。
			'class'   => 'moksafowo-section-master',
		];
	}
}
