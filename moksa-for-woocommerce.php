<?php
/**
 * Plugin Name:        Moksa for WooCommerce
 * Plugin URI:         https://github.com/Moksa1123/moksa-for-woocommerce
 * Description:        Taiwan payment, shipping and e-invoice toolkit for WooCommerce. Enable the provider modules you need (ECPay, NewebPay, PAYUNi, SmilePay, LINE Pay, PayNow, PChomePay, TapPay, Shopline Payments, ezPay, AMEGO). HPOS-ready, Block Checkout-ready.
 * Version:            1.35.1
 * Requires at least:  7.0
 * Requires PHP:       8.2
 * Requires Plugins:   woocommerce
 * WC requires at least: 9.9
 * WC tested up to:    11.1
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

const MOKSAFOWO_VERSION    = '1.35.1';
const MOKSAFOWO_MIN_PHP    = '8.2';
const MOKSAFOWO_MIN_WP     = '7.0';
const MOKSAFOWO_MIN_WC     = '9.9';
const MOKSAFOWO_TEXTDOMAIN = 'moksa-for-woocommerce';

define( 'MOKSAFOWO_PLUGIN_FILE', __FILE__ );
define( 'MOKSAFOWO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MOKSAFOWO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MOKSAFOWO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

$moksafowo_autoload = MOKSAFOWO_PLUGIN_DIR . 'vendor/autoload.php';
if ( ! file_exists( $moksafowo_autoload ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error is-dismissible"><p>';
			echo esc_html__( 'MO ECtools: composer autoload missing. Run `composer install` in the plugin directory.', 'moksa-for-woocommerce' );
			echo '</p></div>';
		}
	);
	return;
}
require_once $moksafowo_autoload;

/* 共用層：每個 Moksa 外掛都帶一份，全站只執行版本最高的那份；不宣告類別或常數。 */
require_once MOKSAFOWO_PLUGIN_DIR . 'lib/moksa-ai/moksa-ai.php';

/* Moksa Kit 共用層，同上。 */
require_once MOKSAFOWO_PLUGIN_DIR . 'lib/moksa-kit/moksa-kit.php';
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

/* 停用時只解除排程，不動資料。 */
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
