<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

use Moksafowo\Modules\AbstractModule;
use Moksafowo\Modules\OrderLookup\Index\Backfill;
use Moksafowo\Modules\OrderLookup\Index\Indexer;
use Moksafowo\Modules\OrderLookup\Index\TermIndex;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	public function slug(): string {
		return 'order_lookup';
	}

	public function label(): string {
		return __( 'Order number lookup — invoice, tracking and payment transaction numbers', 'moksa-for-woocommerce' );
	}

	public function category(): string {
		return 'tools';
	}

	public function name(): string {
		return __( 'Order number lookup', 'moksa-for-woocommerce' );
	}

	public function tagline(): string {
		return __( 'Find orders by invoice number, tracking number or payment transaction ID, from the order list and Ctrl+K', 'moksa-for-woocommerce' );
	}

	// 只開 AI 助手、沒開本模組也要有工具，所以 AiAssistant\Module::boot() 也會呼叫這裡（只做一次）。
	public static function register_abilities(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		add_action( 'wp_abilities_api_categories_init', [ Ability::class, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ Ability::class, 'register' ] );
		add_action( 'wp_abilities_api_init', [ \Moksafowo\Refund\Abilities::class, 'register' ] );
		// gate_mcp_exposure 必須在 register 前掛，register 時才會 fire。
		add_filter( 'wp_register_ability_args', [ Ability::class, 'gate_mcp_exposure' ], 10, 2 );
		add_filter( 'woocommerce_mcp_include_ability', [ Ability::class, 'include_in_mcp' ], 10, 2 );
	}

	public function boot(): void {
		add_filter( 'woocommerce_order_table_search_query_meta_keys', [ SearchableKeys::class, 'add' ] );
		add_filter( 'woocommerce_shop_order_search_fields', [ SearchableKeys::class, 'add' ] );
		add_action( 'rest_api_init', [ Rest::class, 'register' ] );
		self::register_abilities();
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_command_palette' ] );

		Backfill::boot();
		add_action( 'woocommerce_after_order_object_save', [ Indexer::class, 'on_save' ], 20, 1 );
		add_action( 'woocommerce_delete_order', [ Indexer::class, 'on_delete' ], 20, 1 );
		add_action( 'woocommerce_trash_order', [ Indexer::class, 'on_delete' ], 20, 1 );
		add_action( 'trashed_post', [ Indexer::class, 'on_post_removed' ], 20, 1 );
		add_action( 'deleted_post', [ Indexer::class, 'on_post_removed' ], 20, 1 );
		TermIndex::boot();
		// woocommerce_init 時 Action Scheduler 還沒準備好，等它好了再排。
		\Moksafowo\Modules\Shared\Scheduler::when_ready( [ self::class, 'maybe_start_index_build' ] );
		add_action( 'add_option_' . TermIndex::ENABLED_OPTION, [ self::class, 'on_index_added' ], 10, 2 );
		add_action( 'update_option_' . TermIndex::ENABLED_OPTION, [ self::class, 'on_index_toggled' ], 10, 2 );
		add_action( 'admin_init', [ self::class, 'maybe_handle_rebuild' ] );
		add_action( 'admin_notices', [ self::class, 'maybe_rebuild_notice' ] );
	}

	// 加鎖：升級後第一波並發請求只啟動一次重建。
	public static function maybe_start_index_build(): void {
		if ( ! TermIndex::is_enabled() || TermIndex::uses_terms() ) {
			return;
		}
		$running = ! empty( Backfill::status()['running'] );
		if ( $running && ( ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( Backfill::HOOK, null, 'moksa-for-woocommerce' ) ) ) {
			return;
		}
		if ( ! \Moksafowo\Modules\Shared\Lock::acquire( 'moksafowo_order_index_start', 5 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		Backfill::start();
	}

	public static function on_index_added( $option, $value ): void {
		if ( 'yes' === $value ) {
			Backfill::start();
		}
	}

	public static function on_index_toggled( $old_value, $new_value ): void {
		if ( 'yes' === $new_value && 'yes' !== $old_value ) {
			Backfill::start();
		}
	}

	public static function maybe_handle_rebuild(): void {
		if ( ! isset( $_GET['moksafowo_rebuild_order_index'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$nonce = sanitize_text_field( Input::get( '_wpnonce' ) );
		if ( ! wp_verify_nonce( $nonce, 'moksafowo_rebuild_order_index' ) ) {
			return;
		}
		Backfill::start();
		wp_safe_redirect(
			add_query_arg(
				'moksafowo_index_rebuilt',
				'1',
				remove_query_arg( [ 'moksafowo_rebuild_order_index', '_wpnonce' ] )
			)
		);
		exit;
	}

	public static function maybe_rebuild_notice(): void {
		if ( ! Input::has_get( 'moksafowo_index_rebuilt' ) ) {
			return;
		}
		echo '<div class="notice notice-success is-dismissible"><p>'
			. esc_html__( 'Rebuilding the order number index has started in the background.', 'moksa-for-woocommerce' )
			. '</p></div>';
	}

	public static function enqueue_command_palette(): void {
		if ( ! wp_script_is( 'wp-commands', 'registered' ) ) {
			return;
		}
		$rel  = 'src/Modules/OrderLookup/assets/js/command-palette.js';
		$path = MOKSAFOWO_PLUGIN_DIR . $rel;
		$ver  = file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOWO_VERSION;
		wp_enqueue_script(
			'moksafowo-order-lookup-command',
			MOKSAFOWO_PLUGIN_URL . $rel,
			[ 'wp-commands', 'wp-element', 'wp-api-fetch', 'wp-data' ],
			$ver,
			true
		);
	}
}
