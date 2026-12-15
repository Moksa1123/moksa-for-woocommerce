<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

defined( 'ABSPATH' ) || exit;

final class MyAccountMenu {

	public const HIDE_DOWNLOADS = 'moksafowo_myaccount_hide_downloads';

	public static function remove_downloads( array $items ): array {
		unset( $items['downloads'] );
		return $items;
	}
}
