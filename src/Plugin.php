<?php

declare( strict_types=1 );

namespace Moksafowo;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** 加密存放的金鑰。這些模組關著時也能在設定頁填金鑰，所以加解密不跟著模組開關。 */
	public const ENCRYPTED_OPTIONS = [
		'moksafowo_payuni_payment_hashkey',
		'moksafowo_payuni_payment_hashiv',
		'moksafowo_payuni_payment_hashkey_test',
		'moksafowo_payuni_payment_hashiv_test',
		'moksafowo_linepay_channel_secret',
		'moksafowo_linepay_sandbox_channel_secret',
		'moksafowo_ktj_password',
		'moksafowo_sf_app_key',
		'moksafowo_sf_sandbox_app_key',
		'moksafowo_sf_app_secret',
		'moksafowo_sf_aes_key',
		'moksafowo_sf_sandbox_app_secret',
		'moksafowo_sf_sandbox_aes_key',
		'moksafowo_sf_monthly_card',
		'moksafowo_sf_push_key',
		'moksafowo_sf_push_test_key',
	];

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

		/*
		 * 以下回呼都用「類別名＋方法名」登記：類別要等 hook 觸發才載入，
		 * 沒用到這些功能的頁面就不會讀這些檔。
		 */
		// 要在 woocommerce_init 之前掛：前台顧客物件在那之前就建好了。
		if ( 'yes' === get_option( 'moksafowo_single_country_default', 'yes' ) ) {
			add_filter( 'woocommerce_customer_default_location_array', [ Modules\Address\SingleCountryDefault::class, 'fill_country' ], 20 );
		}
		// 要在 WC 載入 session 之前掛。選門市的回呼只會打到前台網址。
		if ( ! is_admin() ) {
			Modules\Shared\Frontend\StoreCallbackSession::init();
		}

		add_filter( 'woocommerce_order_query_args', [ Order\Lookup::class, 'translate' ] );
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', [ Order\Lookup::class, 'translate_cpt' ], 10, 2 );
		// Action Scheduler 在背景執行，不能只在模組啟用時掛。
		add_action( 'moksafowo_paid_order_retry', [ Modules\Shared\Gateways\PaidOrder::class, 'retry' ], 10, 5 );
		add_action( 'woocommerce_order_status_changed', [ Modules\Shared\Gateways\PaidOrder::class, 'leave_hold' ], 10, 4 );
		add_action( 'woocommerce_order_status_changed', [ Modules\Shared\Gateways\PaidOrder::class, 'check_earlier' ], 20, 4 );
		add_action( 'moksafowo_notice_digest_send', [ Modules\Shared\Gateways\NoticeDigest::class, 'send' ] );
		add_action( 'moksafowo_notice_digest_retry', [ Modules\Shared\Gateways\NoticeDigest::class, 'retry' ], 10, 4 );
		add_action( 'moksafowo_notice_digest_clear', [ Modules\Shared\Gateways\NoticeDigest::class, 'clear' ], 10, 2 );
		add_action( 'moksafowo_payment_review_retry', [ Modules\Shared\Gateways\PaymentReview::class, 'retry' ], 10, 4 );
		if ( is_admin() ) {
			Modules\Shared\Gateways\PaymentReview::init();
		}
		// 要在 WC 建帳號、換掉目前使用者之前驗 nonce。
		add_action( 'woocommerce_checkout_process', [ Http\CheckoutInput::class, 'prime' ], 0 );
		// WP 沒有依前綴刪 option 的 API，解除安裝時照表刪。
		add_action( 'added_option', [ Settings\OptionRegistry::class, 'track' ] );
		if ( is_admin() && 'yes' !== get_option( 'moksafowo_option_registry_backfilled' ) ) {
			add_action( 'init', [ Settings\OptionRegistry::class, 'maybe_backfill' ], 20 );
		}
		add_action( 'woocommerce_admin_field_moksafowo_secret', [ Settings\SecretFields::class, 'render' ] );
		add_filter( 'woocommerce_admin_settings_sanitize_option', [ Settings\SecretFields::class, 'sanitize_any' ], 10, 3 );
		foreach ( self::ENCRYPTED_OPTIONS as $option ) {
			add_filter( "pre_update_option_{$option}", [ Crypto\Vault::class, 'on_update' ], 10, 3 );
			add_filter( "option_{$option}", [ Crypto\Vault::class, 'on_read' ], 10, 2 );
		}
		if ( is_admin() && self::secrets_need_sealing() ) {
			add_action( 'init', [ Settings\SecretSealer::class, 'maybe_run' ], 20 );
		}
		// 解不開的金鑰清單是空的就不必載入提醒類別。清單可能在這個請求中途才寫入，所以到印通知時才看。
		if ( is_admin() ) {
			add_action(
				'admin_notices',
				static function (): void {
					if ( ! empty( get_option( 'moksafowo_vault_unreadable', [] ) ) ) {
						Settings\VaultNotice::render();
					}
				}
			);
		}
		add_action( 'woocommerce_init', [ $this, 'on_woocommerce_init' ] );
		add_filter( 'plugin_action_links_' . MOKSAFOWO_PLUGIN_BASENAME, [ $this, 'plugin_action_links' ] );
		add_filter( 'plugin_row_meta', [ $this, 'plugin_row_meta' ], 10, 2 );
	}

	/** 金鑰還沒全部加密，而且距離上次嘗試超過一天。放在這裡，不必載入 SecretSealer 就能判斷。 */
	public static function secrets_need_sealing(): bool {
		$state = get_option( 'moksafowo_secrets_sealed', '' );
		return 'yes' !== $state && (int) $state <= time() - DAY_IN_SECONDS;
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
		add_filter( 'woocommerce_get_settings_pages', [ Settings\SettingsTab::class, 'add_page' ] );
		// 設定畫面（moksa-kit）只在 WC 設定頁登記；REST 另外在 rest_api_init 登記。
		\Moksafowo\Support\RequestScope::screen_hook( [ 'wc-settings' ], 'current_screen', [ Settings\KitScreen::class, 'register_admin' ] );
		add_action( 'rest_api_init', [ Settings\KitScreen::class, 'register_rest' ], 5 );
		Modules\Shipping\Module::boot();
		Modules\Address\TwAddress::init();
		add_action( 'wp_ajax_woocommerce_refund_line_items', [ Refund\Guard::class, 'before_refund' ], 1 );
		add_action( 'wp_ajax_moksafowo_refund_token', [ Refund\Guard::class, 'ajax_new_token' ] );
		add_action( 'woocommerce_order_refunded', [ Refund\Guard::class, 'after_refund' ], 5, 2 );
		add_action( 'moksafowo_refund_token_cleanup', [ Refund\Guard::class, 'cleanup_token' ] );
		add_action( 'woocommerce_create_refund', [ Refund\Guard::class, 'before_create_refund' ], 1, 2 );
		\Moksafowo\Support\RequestScope::order_screen_hook( 'admin_enqueue_scripts', [ Refund\Guard::class, 'enqueue' ] );
		add_action( 'moksafowo_refund_invoice', [ Refund\InvoiceSync::class, 'run' ], 10, 1 );
		add_action( 'moksafowo_refund_open_retry', [ Refund\PendingPage::class, 'retry' ], 10, 2 );
		if ( is_admin() ) {
			Refund\PendingPage::init();
		}
		if ( 'yes' === get_option( 'moksafowo_myaccount_hide_downloads', 'no' ) ) {
			if ( ! \Moksafowo\Support\RequestScope::is_admin_page() ) {
				add_filter( 'woocommerce_account_menu_items', [ Settings\MyAccountMenu::class, 'remove_downloads' ], 20 );
			}
			// 後台「選單」頁列出的我的帳號端點也要拿掉下載。
			\Moksafowo\Support\RequestScope::screen_hook( [ 'nav-menus' ], 'woocommerce_account_menu_items', [ Settings\MyAccountMenu::class, 'remove_downloads' ], 20 );
		}
		// 無條件掛：模組沒開時標籤回空字串。
		add_filter( 'woocommerce_email_editor_register_personalization_tags', [ Modules\Shared\Email\PersonalizationTags::class, 'register' ] );
		// 沒裝訂閱外掛就不必載入相容類別。
		if ( class_exists( 'WC_Subscriptions' ) ) {
			Compatibility\Subscriptions::init();
		}
		if ( class_exists( 'SpringDevs\Subscription\Illuminate\Helper' ) ) {
			Compatibility\WpSubscription::init();
		}
		if ( is_admin() ) {
			\Moksafowo\Support\RequestScope::order_screen( [ Modules\Shared\Admin\CardRenderers::class, 'boot' ] );
			add_action( 'wp_ajax_moksafowo_payment_query', [ Modules\Shared\Admin\PaymentQuery::class, 'handle' ] );
			\Moksafowo\Support\RequestScope::order_screen_hook( 'admin_enqueue_scripts', [ Modules\Shared\Admin\PaymentQuery::class, 'enqueue' ] );
			\Moksafowo\Support\RequestScope::order_screen( [ Modules\Shared\Compat\LegacyOrderCards::class, 'init' ] );
			// 一律登記選單：沒有路由時點舊連結會得到誤導的權限錯誤。
			// 兩個 AI 模組都關著時只登記隱藏頁（和 Hub::menu() 的隱藏分支相同），不必載入 Hub 算未讀數。
			if ( $this->modules->is_enabled( 'ai_assistant' ) || $this->modules->is_enabled( 'customer_service' ) ) {
				add_action( 'admin_menu', [ Modules\AiAssistant\Admin\Hub::class, 'menu' ] );
			} else {
				add_action(
					'admin_menu',
					static function (): void {
						add_submenu_page( null, 'Moksa AI', 'Moksa AI', 'edit_shop_orders', 'moksafowo-ai', [ Modules\AiAssistant\Admin\Hub::class, 'render' ] );
					}
				);
			}
			\Moksafowo\Support\RequestScope::screen_hook( [ 'moksafowo-ai' ], 'admin_enqueue_scripts', [ Modules\AiAssistant\Admin\Hub::class, 'enqueue_assets' ] );
			add_action( 'admin_post_moksafowo_cs_reply', [ Modules\CustomerService\Admin\Inbox::class, 'handle_reply' ] );
			add_action( 'admin_post_moksafowo_cs_close', [ Modules\CustomerService\Admin\Inbox::class, 'handle_close' ] );
		}
		add_action( 'rest_api_init', [ Mcp\Server::class, 'register' ] );
		// 每次改任何 option 都會觸發：先比對名稱，只有模組／付款方式開關才載入 MCP 類別。
		$bump = static function ( $option ): void {
			$option = (string) $option;
			if ( str_starts_with( $option, 'moksafowo_' ) && str_ends_with( $option, '_enabled' ) ) {
				Mcp\Server::bump_tools_generation( $option );
			}
		};
		add_action( 'updated_option', $bump );
		add_action( 'added_option', $bump );
		add_action( 'deleted_option', $bump );
		$this->modules->boot();
	}

	/** 一次性搬遷：物流狀態開關的舊 key；郵遞區號自動帶入統一為 yes（舊值從未被讀過）。 */
	private static function migrate_option_key_mismatches(): void {
		// 快取裡已是 done 就不必載入 FreshOption（它也是先看快取）。
		if ( 'done' === get_option( 'moksafowo_option_keys_migrated_189' ) || 'done' === Support\FreshOption::get( 'moksafowo_option_keys_migrated_189', '' ) ) {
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
		if ( 'done' === get_option( 'moksafowo_ai_master_migrated' ) || 'done' === Support\FreshOption::get( 'moksafowo_ai_master_migrated', '' ) ) {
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
