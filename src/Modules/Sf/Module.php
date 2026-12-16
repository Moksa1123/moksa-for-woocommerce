<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf;

use Moksafowo\Crypto\Vault;
use Moksafowo\Modules\AbstractModule;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Support\RequestScope;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	/** 順豐台灣官網查件頁（顧客自己輸入運單號）。 */
	public const TRACKING_URL = 'https://htm.sf-express.com/tw/tc/dynamic_function/waybill/';

	/** 推送接收端的 wc-api 名稱。寫在這裡，每個請求登記 hook 時不用載入接收端類別。 */
	public const PUSH_API = 'moksafowo_sf_route';

	/**
	 * 存檔時加密（Vault），設定頁不顯示明文（SecretMap）。寫在這裡，每個請求包 Vault 時不用載入 Config。
	 */
	public const SECRET_OPTIONS = [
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

	public function slug(): string {
		return 'sf';
	}

	public function label(): string {
		return __( 'SF Express — home delivery within Taiwan', 'moksa-for-woocommerce' );
	}

	public function category(): string {
		return 'shipping';
	}

	public function name(): string {
		return __( 'SF Express', 'moksa-for-woocommerce' );
	}

	public function tagline(): string {
		return __( 'SF Express home delivery at checkout: create waybills, print labels and receive delivery updates on each order', 'moksa-for-woocommerce' );
	}

	public function methods(): array {
		return [
			__( 'SF Express home delivery', 'moksa-for-woocommerce' ),
			__( 'Waybill creation and label printing', 'moksa-for-woocommerce' ),
			__( 'Delivery status updates', 'moksa-for-woocommerce' ),
		];
	}

	public function settings_section(): string {
		return 'sf';
	}

	public function boot(): void {
		self::wrap_secrets();
		add_action( 'woocommerce_api_' . self::PUSH_API, [ Webhook\RoutePush::class, 'handle' ] );
		add_filter( 'woocommerce_shipping_methods', [ __CLASS__, 'register_methods' ] );
		add_filter( 'moksafowo_shipping_tracking_entries', [ __CLASS__, 'tracking_entries' ], 10, 2 );
		if ( wp_doing_ajax() ) {
			// 只登記回呼名稱，按下按鈕的請求才會載入 OrderCard。
			foreach ( [ 'create', 'cancel', 'label', 'refresh' ] as $action ) {
				add_action( 'wp_ajax_moksafowo_sf_' . $action, [ Admin\OrderCard::class, 'ajax_' . $action ] );
			}
		} elseif ( is_admin() ) {
			RequestScope::order_screen( [ Admin\OrderCard::class, 'init' ] );
		}
	}

	/** 等同 Vault::wrap_option()，但用類別名稱登記回呼：真的讀寫這些金鑰時才載入 Vault。 */
	public static function wrap_secrets(): void {
		foreach ( self::SECRET_OPTIONS as $option ) {
			add_filter( "pre_update_option_{$option}", [ Vault::class, 'on_update' ], 10, 3 );
			add_filter( "option_{$option}", [ Vault::class, 'on_read' ], 10, 2 );
		}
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
	 * 物流通知信、顧客訂單頁用的追蹤資料。
	 *
	 * @param array<int,array<string,string>>|mixed $entries 其他物流已提供的列。
	 * @param \WC_Order|mixed                       $order   訂單。
	 * @return array<int,array<string,string>>
	 */
	public static function tracking_entries( $entries, $order ): array {
		$entries = is_array( $entries ) ? $entries : [];
		if ( ! $order instanceof \WC_Order || '' === (string) $order->get_meta( Keys::SF_WAYBILL ) || ! Shipment::has_active( $order ) ) {
			return $entries;
		}
		$entries[] = [
			'carrier'     => __( 'SF Express home delivery', 'moksa-for-woocommerce' ),
			'tracking_no' => Shipment::read( $order )['waybill'],
			'url'         => self::TRACKING_URL,
			'mode'        => 'prefill-needed',
			'temp_label'  => '',
		];
		return $entries;
	}
}
