<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj;

use Moksafowo\Crypto\Vault;
use Moksafowo\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	public const MODE_LOCAL    = 'local';
	public const MODE_EXTERNAL = 'external';

	public function slug(): string {
		return 'ktj';
	}

	public function label(): string {
		return __( 'Kerry TJ Logistics — home delivery, ambient, chilled and frozen', 'moksa-for-woocommerce' );
	}

	public function category(): string {
		return 'shipping';
	}

	public function name(): string {
		return __( 'Kerry TJ Logistics', 'moksa-for-woocommerce' );
	}

	public function tagline(): string {
		return __( 'Kerry TJ home delivery at checkout: create waybills, print labels and follow the delivery status from each order', 'moksa-for-woocommerce' );
	}

	public function methods(): array {
		return [
			__( 'Kerry TJ home delivery', 'moksa-for-woocommerce' ),
			__( 'Waybill creation and label printing', 'moksa-for-woocommerce' ),
			__( 'Delivery status lookup', 'moksa-for-woocommerce' ),
		];
	}

	public function settings_section(): string {
		return 'ktj';
	}

	/** 誰開託運單：本站自己開（預設），或外部系統開好再寫回單號。 */
	public static function mode(): string {
		return self::MODE_EXTERNAL === get_option( 'moksafowo_ktj_mode', self::MODE_LOCAL ) ? self::MODE_EXTERNAL : self::MODE_LOCAL;
	}

	public function boot(): void {
		Vault::wrap_option( 'moksafowo_ktj_password' );
		add_action( 'rest_api_init', [ Rest\OrderField::class, 'register' ] );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', [ Rest\OrderField::class, 'pre_insert' ], 10, 3 );
		Tracking\Tracker::init();
		\Moksafowo\Support\RequestScope::front( [ Frontend\CustomerOrderView::class, 'init' ] );
		add_filter( 'moksafowo_shipping_tracking_entries', [ Emails\EmailTrackingProvider::class, 'maybe_provide' ], 10, 2 );
		add_filter( 'woocommerce_shipping_methods', [ __CLASS__, 'register_methods' ] );
		add_filter( 'woocommerce_no_shipping_available_html', [ __CLASS__, 'mixed_temperature_hint' ] );
		add_filter( 'woocommerce_cart_no_shipping_available_html', [ __CLASS__, 'mixed_temperature_hint' ] );
		if ( is_admin() ) {
			\Moksafowo\Support\RequestScope::order_screen( [ Admin\OrderCard::class, 'init' ] );
			Admin\BulkPrint::init();
			\Moksafowo\Support\RequestScope::front( [ Local\Actions::class, 'init' ] );
			foreach ( Support\Range::setting_ids() as $id ) {
				add_filter( 'woocommerce_admin_settings_sanitize_option_' . $id, [ Support\Range::class, 'sanitize_setting' ], 10, 2 );
			}
			add_action( 'woocommerce_settings_saved', [ Support\Range::class, 'after_save' ] );
		}
		add_action( 'update_option_moksafowo_ktj_tracking_enabled', [ Tracking\Tracker::class, 'reset_check' ] );
		add_action( 'update_option_moksafowo_ktj_tracking_enabled', [ Tracking\Tracker::class, 'schedule' ] );
		add_action( 'update_option_moksafowo_ktj_enabled', [ __CLASS__, 'on_toggle' ], 10, 2 );
	}

	/**
	 * @param array<string,string> $methods WooCommerce 已註冊的運送方式。
	 * @return array<string,string>
	 */
	public static function register_methods( array $methods ): array {
		$methods[ Methods\Home::ID ] = Methods\Home::class;
		return $methods;
	}

	/**
	 * 嘉里大榮宅配不收混溫層購物車；店裡只開這一種運送方式時，「沒有可用的運送方式」要說明原因。
	 *
	 * @param mixed $html WooCommerce 原本的訊息。
	 */
	public static function mixed_temperature_hint( $html ): string {
		$html = (string) $html;
		if ( count( \Moksafowo\Modules\Shipping\Temp\ProductTemp::temps_in_cart() ) < 2 ) {
			return $html;
		}
		return $html . '<p class="moksafowo-ktj-mixed-temperature">' . esc_html__( 'Ambient, chilled and frozen items are shipped separately. Please place a separate order for each temperature.', 'moksa-for-woocommerce' ) . '</p>';
	}

	/**
	 * 關掉模組時取消貨況排程（模組沒載入就沒人處理它）。
	 *
	 * @param mixed $old_value 舊值。
	 * @param mixed $value     新值。
	 */
	public static function on_toggle( $old_value, $value ): void {
		Tracking\Tracker::reset_check();
		if ( 'yes' !== $value ) {
			Tracking\Tracker::unschedule();
		}
	}
}
