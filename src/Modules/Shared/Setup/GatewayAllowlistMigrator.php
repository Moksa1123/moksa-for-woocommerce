<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Setup;

defined( 'ABSPATH' ) || exit;

final class GatewayAllowlistMigrator {

	public static function seed_if_unseeded( string $provider, array $gateway_ids ): void {
		$flag_key = 'moksafowo_' . $provider . '_methods_seeded';
		if ( 'yes' === get_option( $flag_key ) ) {
			return;
		}

		$opt_key   = 'moksafowo_' . $provider . '_enabled_methods';
		$allowlist = get_option( $opt_key, null );

		// 商家已自選 allowlist 就只標記 seeded。
		if ( is_array( $allowlist ) && ! empty( $allowlist ) ) {
			update_option( $flag_key, 'yes', false );
			return;
		}

		$seed = [];
		foreach ( $gateway_ids as $id ) {
			$settings = get_option( 'woocommerce_' . $id . '_settings', [] );
			if ( is_array( $settings ) && isset( $settings['enabled'] ) && 'yes' === $settings['enabled'] ) {
				$seed[] = (string) $id;
			}
		}
		update_option( $opt_key, $seed, false );
		update_option( $flag_key, 'yes', false );
	}
}
