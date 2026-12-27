<?php
/**
 * Plugin Name:        Moksa for WooCommerce
 * Plugin URI:         https://github.com/Moksa1123/moksa-for-woocommerce
 * Description:        Taiwan payment, shipping and e-invoice toolkit for WooCommerce. Enable the provider modules you need (ECPay, NewebPay, PAYUNi, SmilePay, LINE Pay, PayNow, PChomePay, TapPay, Shopline Payments, ezPay, AMEGO). HPOS-ready, Block Checkout-ready.
 * Version:            1.39.11
 * Requires at least:  7.0
 * Requires PHP:       8.2
 * Requires Plugins:   woocommerce
 * WC requires at least: 9.9
 * WC tested up to:    11.4
 * Author:             MoksaWeb
 * Author URI:         https://moksaweb.com/
 * License:            GPLv3
 * License URI:        https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:        moksa-for-woocommerce
 * Domain Path:        /languages
 *
 * @package Moksafowo
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

const MOKSAFOWO_VERSION    = '1.39.11';
const MOKSAFOWO_MIN_PHP    = '8.2';
const MOKSAFOWO_MIN_WP     = '7.0';
const MOKSAFOWO_MIN_WC     = '9.9';
const MOKSAFOWO_TEXTDOMAIN = 'moksa-for-woocommerce';

define( 'MOKSAFOWO_PLUGIN_FILE', __FILE__ );
define( 'MOKSAFOWO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MOKSAFOWO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MOKSAFOWO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/*
 * 類別載入：外掛自己的類別與綠界 SDK 都是 PSR-4，直接對應到檔案，不載入 Composer 的自動載入
 * （它每個請求要多讀好幾個檔）。綠界 SDK 只有驗綠界簽章時才用得到，用到才載入。
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		foreach ( [
			'Moksafowo\\'  => MOKSAFOWO_PLUGIN_DIR . 'src/',
			'Ecpay\\Sdk\\' => MOKSAFOWO_PLUGIN_DIR . 'vendor/ecpay/sdk/src/',
		] as $prefix => $dir ) {
			if ( str_starts_with( $class_name, $prefix ) ) {
				$path = $dir . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
				if ( is_readable( $path ) ) {
					require_once $path;
				}
				return;
			}
		}
	}
);

/* 共用層：每個 Moksa 外掛都帶一份，全站只執行版本最高的那份；不宣告類別或常數。 */
require_once MOKSAFOWO_PLUGIN_DIR . 'lib/moksa-ai/moksa-ai.php';

/* Moksa Kit 共用層，同上。 */
require_once MOKSAFOWO_PLUGIN_DIR . 'lib/moksa-kit/moksa-kit.php';

/* Moksa MCP 共用層：全站一個 MCP 入口 /moksa/v1/mcp，同上。 */
require_once MOKSAFOWO_PLUGIN_DIR . 'lib/moksa-mcp/moksa-mcp.php';
\Moksafowo\Settings\Preload::register();

/* Must run before woocommerce_init. */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				MOKSAFOWO_PLUGIN_FILE,
				true
			);
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'cart_checkout_blocks',
				MOKSAFOWO_PLUGIN_FILE,
				true
			);
		}
	}
);

/*
 * 本外掛、WooCommerce 或訂閱外掛停用時，到期的卡片撤銷排程不會執行；有外掛啟用時就檢查一次、補排。
 * 不分是哪一支：查詢只有一次，而且外掛資料夾可能改過名稱。
 */
add_action(
	'activated_plugin',
	static function (): void {
		// 同一個請求裡換成別的版本再啟用時，檔案可能已經沒有這個類別。
		if ( class_exists( \Moksafowo\Compatibility\CardRevocation::class ) ) {
			\Moksafowo\Compatibility\CardRevocation::schedule_resume();
		}
	}
);

/* 停用時只解除物流狀態更新的排程，不動資料。撤銷卡片的排程要留著，重新啟用才能接著做。 */
register_deactivation_hook(
	MOKSAFOWO_PLUGIN_FILE,
	static function (): void {
		if ( class_exists( \Moksafowo\Modules\Shipping\Webhook\StatusReconciler::class ) ) {
			\Moksafowo\Modules\Shipping\Webhook\StatusReconciler::unschedule();
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		\Moksafowo\Plugin::instance()->boot();
	},
	5
);
