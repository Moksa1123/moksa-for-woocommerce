<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Admin;

use Moksafowo\Settings\SettingsTab;

defined( 'ABSPATH' ) || exit;

// 速買配沒有公開測試帳號：測試模式打開但測試帳號沒填，金流、物流會停下來，要讓站長知道原因。
final class SmilepayTestNotice {

	/** @var array<string,array{0:string,1:callable():bool}> 名稱 => [設定頁 section, 是否缺測試帳號] */
	private static array $providers = [];

	/**
	 * @param string          $label   顯示名稱。
	 * @param string          $section 設定頁 section。
	 * @param callable():bool $missing 是否缺測試帳號。
	 */
	public static function add( string $label, string $section, callable $missing ): void {
		if ( ! is_admin() ) {
			return;
		}
		if ( [] === self::$providers ) {
			add_action( 'admin_notices', [ self::class, 'render' ] );
		}
		self::$providers[ $label ] = [ $section, $missing ];
	}

	public static function render(): void {
		if ( [] === self::$providers || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		foreach ( self::$providers as $label => [ $section, $missing ] ) {
			if ( ! $missing() ) {
				continue;
			}
			$url = admin_url( sprintf( 'admin.php?page=wc-settings&tab=%s&section=%s', SettingsTab::TAB_ID, $section ) );
			printf(
				'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: provider name */
						__( '%s is in test mode but the test credentials are empty, so it is paused: customers cannot choose it at checkout and nothing is sent to SmilePay. SmilePay no longer offers a public test account. Ask your SmilePay account manager for test credentials and enter them, or turn off test mode.', 'moksa-for-woocommerce' ),
						$label
					)
				),
				esc_url( $url ),
				esc_html__( 'Open settings', 'moksa-for-woocommerce' )
			);
		}
	}

	private function __construct() {}
}
