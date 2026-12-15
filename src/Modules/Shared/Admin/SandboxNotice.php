<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Admin;

use Moksafowo\Settings\SettingsTab;

defined( 'ABSPATH' ) || exit;

// 測試模式的付款通知不會入帳，上線後忘了關，訂單就不會變處理中。
final class SandboxNotice {

	/** @var array<string,array{0:string,1:string}> 金流名稱 => [設定頁 section, 付款方式 ID 前綴] */
	private static array $providers = [];

	public static function add( string $provider_label, string $section, string $gateway_prefix ): void {
		if ( ! is_admin() ) {
			return;
		}
		if ( [] === self::$providers ) {
			add_action( 'admin_notices', [ self::class, 'render' ] );
		}
		self::$providers[ $provider_label ] = [ $section, $gateway_prefix ];
	}

	public static function render(): void {
		if ( [] === self::$providers || ! current_user_can( 'manage_woocommerce' ) || ! function_exists( 'WC' ) ) {
			return;
		}
		$enabled = self::enabled_gateway_ids();
		foreach ( self::$providers as $label => [ $section, $prefix ] ) {
			// 只有至少一個這家的付款方式開著才提醒；模組開了但付款方式都關著，測試模式不會收到付款。
			$active = array_filter( $enabled, static fn( $id ): bool => str_starts_with( (string) $id, $prefix ) );
			if ( [] === $active ) {
				continue;
			}
			$url = admin_url( sprintf( 'admin.php?page=wc-settings&tab=%s&section=%s', SettingsTab::TAB_ID, $section ) );
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: payment provider name */
						__( '%s is in test mode. Payments reported in test mode are not real, so those orders are put on hold instead of being marked as paid. Turn off test mode before taking real payments.', 'moksa-for-woocommerce' ),
						$label
					)
				),
				esc_url( $url ),
				esc_html__( 'Payment settings', 'moksa-for-woocommerce' )
			);
		}
	}

	/**
	 * 開著的付款方式 ID。讀 WooCommerce 存的付款方式設定（自動載入的設定，已在記憶體裡），
	 * 不建立付款方式物件：每個後台頁都會跑這裡，建立物件會把每家金流的類別檔都載進來。
	 *
	 * @return string[]
	 */
	public static function enabled_gateway_ids(): array {
		$ids = [];
		foreach ( array_keys( wp_load_alloptions() ) as $name ) {
			// 付款方式 ID 有底線也有連字號（moksafowo-linepay），前綴只比到 moksafowo。
			if ( ! str_starts_with( (string) $name, 'woocommerce_moksafowo' ) || ! str_ends_with( (string) $name, '_settings' ) ) {
				continue;
			}
			// 自動載入的設定已在記憶體裡，get_option 不查資料庫，也照 WordPress 的方式還原陣列。
			$settings = get_option( (string) $name );
			if ( is_array( $settings ) && 'yes' === ( $settings['enabled'] ?? 'no' ) ) {
				$ids[] = substr( (string) $name, strlen( 'woocommerce_' ), -strlen( '_settings' ) );
			}
		}
		return $ids;
	}

	private function __construct() {}
}
