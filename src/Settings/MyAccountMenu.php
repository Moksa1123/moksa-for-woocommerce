<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

defined( 'ABSPATH' ) || exit;

final class MyAccountMenu {

	public const HIDE_DOWNLOADS = 'moksafowo_myaccount_hide_downloads';

	public static function init(): void {
		if ( 'yes' !== get_option( self::HIDE_DOWNLOADS, 'no' ) ) {
			return;
		}
		add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'remove_downloads' ], 20 );
	}

	public static function remove_downloads( array $items ): array {
		unset( $items['downloads'] );
		return $items;
	}
}
