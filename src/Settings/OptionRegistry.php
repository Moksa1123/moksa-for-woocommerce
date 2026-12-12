<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

use Moksafowo\Modules\OrderLookup\Index\Backfill;
use Moksafowo\Plugin;

defined( 'ABSPATH' ) || exit;

/** WordPress 沒有依前綴列出 option 的 API，所以登記本外掛寫過的 option，解除安裝時照表刪除。 */
final class OptionRegistry {

	public const OPTION       = 'moksafowo_option_registry';
	private const BACKFILLED  = 'moksafowo_option_registry_backfilled';
	private const PREFIXES    = [ 'moksafowo_', 'Moksafowo_', 'Mo_LinePay_', 'woocommerce_moksafowo_', 'woocommerce_moksafowo-' ];
	private const SKIP_PREFIX = [ 'moksafowo_lock_', 'moksafowo_cs_lock_', 'moksafowo_cs_rl_lock_' ];

	public static function boot(): void {
		add_action( 'added_option', [ self::class, 'track' ] );
		add_action( 'init', [ self::class, 'maybe_backfill' ], 20 );
	}

	public static function track( $name ): void {
		if ( is_string( $name ) && self::ours( $name ) ) {
			self::add( [ $name ] );
		}
	}

	public static function ours( string $name ): bool {
		if ( self::OPTION === $name || str_ends_with( $name, '.lock' ) || str_contains( $name, '_transient_' ) ) {
			return false;
		}
		foreach ( self::SKIP_PREFIX as $skip ) {
			if ( str_starts_with( $name, $skip ) ) {
				return false;
			}
		}
		foreach ( self::PREFIXES as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return string[] */
	public static function names(): array {
		$names = get_option( self::OPTION, [] );
		return is_array( $names ) ? array_values( array_filter( $names, 'is_string' ) ) : [];
	}

	public static function maybe_backfill(): void {
		if ( 'yes' === \Moksafowo\Support\FreshOption::get( self::BACKFILLED ) ) {
			return;
		}
		$found = array_filter( array_keys( wp_load_alloptions() ), static fn( $n ): bool => is_string( $n ) && self::ours( $n ) );
		foreach ( self::known_unautoloaded() as $name ) {
			if ( null !== get_option( $name, null ) ) {
				$found[] = $name;
			}
		}
		self::add( $found );
		update_option( self::BACKFILLED, 'yes', false );
	}

	/** 只給升級前就存在的站補登用；之後寫入都會被 track() 記下。 */
	private static function known_unautoloaded(): array {
		$names = [
			Backfill::PROGRESS_OPTION,
			// 已不再使用的設定，解除安裝時一併清掉。
			'moksafowo_customer_service_db_version',
			'moksafowo_order_lookup_index_db_version',
			'moksafowo_cs_storage',
			'moksafowo_cs_migrate_cursor',
			'moksafowo_option_keys_migrated_189',
			'moksafowo_ai_master_migrated',
			'moksafowo_tw_address_postcode_autofill',
			'moksafowo_ai_assistant_enabled',
			'moksafowo_customer_service_enabled',
			'moksafowo_payuni_credentials_migrated_at',
		];
		foreach ( [ 'shipped', 'cvs_arrived', 'store_closed' ] as $status ) {
			$names[] = 'moksafowo_shipping_status_moksa_' . $status . '_enabled';
		}
		foreach ( array_keys( Plugin::instance()->modules()->all() ) as $slug ) {
			$names[] = 'moksafowo_' . $slug . '_enabled_methods';
			$names[] = 'moksafowo_' . $slug . '_methods_seeded';
		}
		return $names;
	}

	private static function add( array $names ): void {
		$current = self::names();
		$merged  = array_values( array_unique( array_merge( $current, $names ) ) );
		if ( count( $merged ) !== count( $current ) ) {
			update_option( self::OPTION, $merged, false );
		}
	}

	private function __construct() {}
}
