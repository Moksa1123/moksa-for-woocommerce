<?php

declare( strict_types=1 );

namespace Moksafowo;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	private ModuleRegistry $modules;

	private bool $booted = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		$this->modules = new ModuleRegistry();
	}

	public function __clone() {
		throw new \LogicException( 'Plugin is a singleton.' );
	}

	public function __wakeup(): void {
		throw new \LogicException( 'Plugin is a singleton.' );
	}

	public function modules(): ModuleRegistry {
		return $this->modules;
	}

	public static function version(): string {
		return MOKSAFOWO_VERSION;
	}

	public static function path( string $relative = '' ): string {
		return MOKSAFOWO_PLUGIN_DIR . ltrim( $relative, '/' );
	}

	public static function url( string $relative = '' ): string {
		return MOKSAFOWO_PLUGIN_URL . ltrim( $relative, '/' );
	}

	public static function file(): string {
		return MOKSAFOWO_PLUGIN_FILE;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// 放在需求檢查之前：需求不符的提示也要翻好。
		Support\BundledTranslations::init();

		if ( ! Compatibility\Requirements::met() ) {
			Compatibility\Requirements::register_admin_notice();
			return;
		}

		// 要在 woocommerce_init 之前掛：前台顧客物件在那之前就建好了。
		Modules\Address\SingleCountryDefault::init();
		// 要在 WC 載入 session 之前掛。
		Modules\Shared\Frontend\StoreCallbackSession::init();

		Order\Lookup::register();
		// Action Scheduler 在背景執行，不能只在模組啟用時掛。
		Modules\Shared\Gateways\PaidOrder::init();
		// 要在 WC 建帳號、換掉目前使用者之前驗 nonce。
		add_action( 'woocommerce_checkout_process', [ Http\CheckoutInput::class, 'prime' ], 0 );
		// WP 沒有依前綴刪 option 的 API，解除安裝時照表刪。
		Settings\OptionRegistry::boot();
		Settings\SecretFields::boot();
		Settings\VaultNotice::boot();
		add_action( 'woocommerce_init', [ $this, 'on_woocommerce_init' ] );
		add_filter( 'plugin_action_links_' . MOKSAFOWO_PLUGIN_BASENAME, [ $this, 'plugin_action_links' ] );
		add_filter( 'plugin_row_meta', [ $this, 'plugin_row_meta' ], 10, 2 );
	}

	public function plugin_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=wc-settings&tab=' . Settings\SettingsTab::TAB_ID ) ),
			esc_html__( 'Settings', 'moksa-for-woocommerce' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	public function plugin_row_meta( array $links, string $file ): array {
		if ( MOKSAFOWO_PLUGIN_BASENAME !== $file ) {
			return $links;
		}
		$links[] = sprintf(
			'<a href="%s" target="_blank" rel="noreferrer">%s</a>',
			'https://github.com/Moksa1123/moksa-for-woocommerce',
			esc_html__( 'GitHub', 'moksa-for-woocommerce' )
		);
		return $links;
	}

	public function on_woocommerce_init(): void {
		self::migrate_ai_master_switch();
		self::migrate_option_key_mismatches();
		Settings\SettingsTab::register();
		add_action( 'admin_init', [ Settings\KitScreen::class, 'register_admin' ] );
		add_action( 'rest_api_init', [ Settings\KitScreen::class, 'register_rest' ], 5 );
		Modules\Shipping\Module::boot();
		Modules\Address\TwAddress::init();
		Refund\Guard::init();
		Refund\InvoiceSync::init();
		Refund\PendingPage::init();
		Settings\MyAccountMenu::init();
		// 無條件掛：模組沒開時標籤回空字串。
		Modules\Shared\Email\PersonalizationTags::init();
		Compatibility\Subscriptions::init();
		Compatibility\WpSubscription::init();
		if ( is_admin() ) {
			Modules\Shared\Admin\CardRenderers::boot();
			Modules\Shared\Admin\PaymentQuery::boot();
			Modules\Shared\Compat\LegacyOrderCards::init();
			// 一律 boot：沒有路由時點舊連結會得到誤導的權限錯誤。
			Modules\AiAssistant\Admin\Hub::boot();
		}
		add_action( 'rest_api_init', [ Mcp\Server::class, 'register' ] );
		add_action( 'updated_option', [ Mcp\Server::class, 'bump_tools_generation' ] );
		add_action( 'added_option', [ Mcp\Server::class, 'bump_tools_generation' ] );
		add_action( 'deleted_option', [ Mcp\Server::class, 'bump_tools_generation' ] );
		$this->modules->boot();
	}

	/** 一次性搬遷：物流狀態開關的舊 key；郵遞區號自動帶入統一為 yes（舊值從未被讀過）。 */
	private static function migrate_option_key_mismatches(): void {
		if ( 'done' === Support\FreshOption::get( 'moksafowo_option_keys_migrated_189', '' ) ) {
			return;
		}
		foreach ( [ 'shipped', 'cvs_arrived', 'store_closed' ] as $x ) {
			$old = get_option( 'moksafowo_shipping_status_moksafowo_' . $x . '_enabled', null );
			if ( null !== $old ) {
				update_option( 'moksafowo_shipping_status_moksa_' . $x . '_enabled', $old, false );
				delete_option( 'moksafowo_shipping_status_moksafowo_' . $x . '_enabled' );
			}
		}
		update_option( 'moksafowo_tw_address_postcode_autofill', 'yes', false );
		update_option( 'moksafowo_option_keys_migrated_189', 'done', false );
	}

	private static function migrate_ai_master_switch(): void {
		if ( 'done' === Support\FreshOption::get( 'moksafowo_ai_master_migrated', '' ) ) {
			return;
		}
		$old = get_option( 'moksafowo_ai_enabled', null );
		if ( null !== $old && 'yes' !== $old ) {
			update_option( 'moksafowo_ai_assistant_enabled', 'no', false );
			update_option( 'moksafowo_customer_service_enabled', 'no', false );
		}
		update_option( 'moksafowo_ai_master_migrated', 'done', false );
	}
}
