<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\AiAssistant;

use Moksafowo\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

/** 對話窗在共用層（全站只跑一份，避免多個 Moksa 外掛疊成一排）；這裡只把本外掛的能力推進去。 */
final class Module extends AbstractModule {

	public function slug(): string {
		return 'ai_assistant';
	}

	public function label(): string {
		return __( 'Moksa AI (beta) — one sentence gets you an order, a count or a status', 'moksa-for-woocommerce' );
	}

	public function category(): string {
		return 'tools';
	}

	public function name(): string {
		return Config::NAME;
	}

	public function tagline(): string {
		return __( 'Requires WordPress 7.0 and an AI key', 'moksa-for-woocommerce' );
	}

	public function boot(): void {
		// MCP 不需要 AI Client，模組開著就登記。
		add_filter( 'moksa_mcp_providers', [ \Moksafowo\Mcp\Provider::class, 'register' ] );
		add_filter( 'moksa_mcp_strings', [ \Moksafowo\Mcp\Provider::class, 'strings' ] );

		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return;
		}

		// 這些 ability 由 OrderLookup 註冊，卻是 AI 唯一的工具來源；沒開 OrderLookup 時助手會沒有工具。
		\Moksafowo\Modules\OrderLookup\Module::register_abilities();

		add_filter( 'moksa_ai_abilities', [ self::class, 'register_abilities' ] );
		add_filter( 'moksa_ai_destructive_handlers', [ self::class, 'register_destructive_handlers' ] );
		add_filter( 'moksa_ai_system_instruction', [ self::class, 'register_system_instruction' ] );
		add_filter( 'moksa_ai_capability', [ self::class, 'register_capability' ] );
		add_filter( 'moksa_ai_strings', [ self::class, 'register_strings' ] );
	}

	public static function register_abilities( array $abilities ): array {
		return array_merge( $abilities, Config::abilities() );
	}

	public static function register_destructive_handlers( array $handlers ): array {
		return array_merge( $handlers, Config::destructive_handlers() );
	}

	/** 接在共用骨架後面，不整段覆寫，別的外掛也要能接。 */
	public static function register_system_instruction( string $base ): string {
		return trim( $base ) . "\n\n" . Config::system_instruction();
	}

	public static function register_capability( string $cap ): string {
		return Config::CAP;
	}

	/** 共用層沒有 textdomain，介面字串由我們翻好餵進去。 */
	public static function register_strings( array $strings ): array {
		$ex_raw   = (string) get_option( 'moksafowo_ai_examples', __( 'How many orders are awaiting shipment?,Order counts by status', 'moksa-for-woocommerce' ) );
		$examples = array_values( array_filter( array_map( 'trim', explode( ',', $ex_raw ) ) ) );

		return array_merge(
			$strings,
			[
				'name'         => Config::NAME,
				'greeting'     => (string) get_option( 'moksafowo_ai_greeting', __( 'Hi, I\'m Moksa AI. Ask me things like how many orders are awaiting shipment, or look up an invoice or tracking number.', 'moksa-for-woocommerce' ) ),
				'placeholder'  => __( 'For example: how many orders are awaiting shipment?', 'moksa-for-woocommerce' ),
				'send'         => __( 'Send', 'moksa-for-woocommerce' ),
				'thinking'     => __( 'Looking that up', 'moksa-for-woocommerce' ),
				'clear'        => __( 'Clear', 'moksa-for-woocommerce' ),
				'errorPrefix'  => __( 'Something went wrong', 'moksa-for-woocommerce' ),
				'emptyReply'   => __( '(no reply)', 'moksa-for-woocommerce' ),
				'unavailable'  => __( 'The AI Client is unavailable. It requires WordPress 7.0.', 'moksa-for-woocommerce' ),
				'busy'         => __( 'The AI cannot answer right now. Please try again shortly.', 'moksa-for-woocommerce' ),
				'exhausted'    => __( 'The AI could not finish after several attempts. Try asking a different way.', 'moksa-for-woocommerce' ),
				'unsupported'  => __( 'Unsupported action.', 'moksa-for-woocommerce' ),
				'notPrepared'  => __( 'This action could not be prepared.', 'moksa-for-woocommerce' ),
				'confirmStale' => __( 'That confirmation has expired or no longer exists. Please start again.', 'moksa-for-woocommerce' ),
				// 少餵這兩個，中文站會看到英文的 Confirm／Cancel。
				'confirmRun'   => __( 'Confirm', 'moksa-for-woocommerce' ),
				'confirmSkip'  => __( 'Cancel', 'moksa-for-woocommerce' ),
				'noPermission' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ),
				'examples'     => $examples,
			]
		);
	}
}
