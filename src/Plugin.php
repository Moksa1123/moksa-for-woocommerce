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

		// 自帶的繁中翻譯（官方語言包優先）。放在需求檢查之前：需求不符的提示也要翻好。
		Support\BundledTranslations::init();

		if ( ! Compatibility\Requirements::met() ) {
			Compatibility\Requirements::register_admin_notice();
			return;
		}

		// 只寄一國的店補預設國家。要在這裡掛：前台頁面的顧客物件在 woocommerce_init 之前
		// （WC::init 裡的 wc_load_cart）就建好了，掛在 woocommerce_init 會來不及。
		Modules\Address\SingleCountryDefault::init();
		// 選店地圖的跨站回呼不能讓 WC 刪掉會員的 session；要在 WC 載入 session 之前掛。
		Modules\Shared\Frontend\StoreCallbackSession::init();

		// 訂單 meta 反查的自訂查詢參數（Order\Lookup::orders() 查詢前也會再確認一次）。
		Order\Lookup::register();
		// 入帳時拿不到鎖而排的重試（Action Scheduler 在 cron／背景請求執行，不能只在模組啟用時掛）。
		Modules\Shared\Gateways\PaidOrder::init();
		// 結帳欄位的 nonce 要在 WC 建立新帳號、換掉目前使用者之前驗（見 Http\CheckoutInput）。
		add_action( 'woocommerce_checkout_process', [ Http\CheckoutInput::class, 'prime' ], 0 );
		// 記下寫過的 option，解除安裝時照表刪（WP 沒有依前綴刪 option 的 API）。
		Settings\OptionRegistry::boot();
		// 設定頁金鑰欄位不印明文（已設定＋更換，留空不變）。
		Settings\SecretFields::boot();
		// 存著的金鑰解不開（換主機、salt 變了）時後台提醒重新輸入。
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
		// 設定頁存檔交給 moksa-kit（REST 只存改過的欄位）；後台與 REST 請求才登記。
		add_action( 'admin_init', [ Settings\KitScreen::class, 'register_admin' ] );
		add_action( 'rest_api_init', [ Settings\KitScreen::class, 'register_rest' ], 5 );
		Modules\Shipping\Module::boot();
		Modules\Address\TwAddress::init();
		// 退款關卡、發票連動、待處理清單：不分金流，所有退款都經過。
		Refund\Guard::init();
		Refund\InvoiceSync::init();
		Refund\PendingPage::init();
		Settings\MyAccountMenu::init();
		// 區塊信件編輯器的個人化標籤。無條件掛：它只註冊一個 filter，
		// 對應模組沒開時各標籤自然回空字串。
		Modules\Shared\Email\PersonalizationTags::init();
		Compatibility\Subscriptions::init();
		Compatibility\WpSubscription::init();
		if ( is_admin() ) {
			Modules\Shared\Admin\CardRenderers::boot();
			Modules\Shared\Admin\PaymentQuery::boot();
			Modules\Shared\Compat\LegacyOrderCards::init();
			// Hub 一律 boot —— 它自己決定要不要出現在側邊欄（見 Hub::menu()）。
			// 不 boot 的話頁面連路由都沒有，使用者點到舊連結會拿到誤導的權限錯誤。
			Modules\AiAssistant\Admin\Hub::boot();
		}
		add_action( 'rest_api_init', [ Mcp\Server::class, 'register' ] );
		add_action( 'updated_option', [ Mcp\Server::class, 'bump_tools_generation' ] );
		add_action( 'added_option', [ Mcp\Server::class, 'bump_tools_generation' ] );
		add_action( 'deleted_option', [ Mcp\Server::class, 'bump_tools_generation' ] );
		$this->modules->boot();
	}

	/**
	 * 舊的第二層總開關 moksafowo_ai_enabled 已廢除，模組卡片是唯一開關。
	 * 若站上的總開關是關的，就把兩個模組一併關掉，維持原本的行為。
	 */
	/**
	 * 一次性搬遷兩組 option：
	 * - 物流狀態開關：舊 key moksafowo_shipping_status_moksafowo_<x>_enabled 的值
	 *   搬到 Registrar 讀的 moksafowo_shipping_status_moksa_<x>_enabled，商家關過的狀態維持關閉。
	 * - 郵遞區號自動帶入：統一設成 yes。舊設定頁存的值從來沒被程式讀過，實際一直是自動帶入，
	 *   所以這不是覆蓋商家的選擇，而是維持商家看到的行為。
	 */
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
