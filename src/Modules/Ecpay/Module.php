<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Ecpay;

use Moksafowo\Modules\Shared\AbstractGatewayModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractGatewayModule {

	public function slug(): string {
		return 'ecpay';
	}

	public function label(): string {
		return __( 'ECPay payments — credit card, ATM, convenience store code, barcode and WebATM', 'moksa-for-woocommerce' );
	}

	public function name(): string {
		return __( 'ECPay payments', 'moksa-for-woocommerce' );
	}

	public function tagline(): string {
		return __( 'Credit card, ATM, convenience store, barcode and WebATM', 'moksa-for-woocommerce' );
	}

	public function methods(): array {
		return [
			__( 'Credit card', 'moksa-for-woocommerce' ),
			__( 'Credit card instalments', 'moksa-for-woocommerce' ),
			__( 'ATM transfer', 'moksa-for-woocommerce' ),
			__( 'Convenience store code', 'moksa-for-woocommerce' ),
			__( 'Convenience store barcode', 'moksa-for-woocommerce' ),
			__( 'WebATM', 'moksa-for-woocommerce' ),
			__( 'Apple Pay', 'moksa-for-woocommerce' ),
			__( 'TWQR', 'moksa-for-woocommerce' ),
			__( 'Buy now, pay later (Yufu Digital / Zingala)', 'moksa-for-woocommerce' ),
			__( 'WeChat Pay', 'moksa-for-woocommerce' ),
			__( 'JKOPAY', 'moksa-for-woocommerce' ),
			__( 'iPASS', 'moksa-for-woocommerce' ),
		];
	}

	public function settings_section(): string {
		return 'ecpay';
	}

	public static function gateway_map(): array {
		return [
			'moksafowo_ecpay_unified'   => Gateways\Unified::class,
			'moksafowo_ecpay_credit'    => Gateways\Credit::class,
			'moksafowo_ecpay_credit_3'  => Gateways\CreditInstallment3::class,
			'moksafowo_ecpay_credit_6'  => Gateways\CreditInstallment6::class,
			'moksafowo_ecpay_credit_12' => Gateways\CreditInstallment12::class,
			'moksafowo_ecpay_credit_18' => Gateways\CreditInstallment18::class,
			'moksafowo_ecpay_credit_24' => Gateways\CreditInstallment24::class,
			'moksafowo_ecpay_atm'       => Gateways\Atm::class,
			'moksafowo_ecpay_cvs'       => Gateways\Cvs::class,
			'moksafowo_ecpay_barcode'   => Gateways\Barcode::class,
			'moksafowo_ecpay_webatm'    => Gateways\Webatm::class,
			'moksafowo_ecpay_applepay'  => Gateways\ApplePay::class,
			'moksafowo_ecpay_twqr'      => Gateways\Twqr::class,
			'moksafowo_ecpay_bnpl'      => Gateways\Bnpl::class,
			'moksafowo_ecpay_weixin'    => Gateways\Weixin::class,
			'moksafowo_ecpay_jkopay'    => Gateways\Jkopay::class,
			'moksafowo_ecpay_ipass'     => Gateways\Ipass::class,
		] + [
			'moksafowo_ecpay_credit_bind' => Gateways\CreditBind::class,
		];
	}

	protected static function blocks_method_class(): string {
		return Blocks\EcpayBlocksMethod::class;
	}

	protected static function unified_gateway_id(): ?string {
		return 'moksafowo_ecpay_unified';
	}

	protected function register_webhooks(): void {
		add_action( 'woocommerce_api_moksafowo_ecpay_payment', [ Api\IpnHandler::class, 'handle' ] );
		add_action( 'woocommerce_api_moksafowo_ecpay_bind_create', [ Api\BindHandler::class, 'create' ] );
		add_action( 'woocommerce_api_moksafowo_ecpay_bind_result', [ Api\BindHandler::class, 'result' ] );
		add_action( 'woocommerce_api_moksafowo_ecpay_bind_notify', [ Api\BindHandler::class, 'notify' ] );
	}

	/** 綁卡不屬於 Unified 能代替的範圍，單一入口模式也要能勾。 */
	public static function should_register_gateway( string $id, ?string $mode = null, ?array $allowlist = null ): bool {
		if ( 'moksafowo_ecpay_credit_bind' === $id ) {
			return parent::should_register_gateway( $id, 'multi', $allowlist );
		}
		return parent::should_register_gateway( $id, $mode, $allowlist );
	}

	protected function boot_extras(): void {
		add_filter( 'woocommerce_order_get_payment_method_title', [ __CLASS__, 'rebrand_legacy_payment_title' ], 10, 2 );

		\Moksafowo\Modules\Shared\Frontend\PaymentInfoBox::register( [ Frontend\CustomerPaymentInfo::class, 'resolve' ] );
		// 沒裝 WooCommerce Subscriptions 就不必載入續扣類別。
		if ( class_exists( 'WC_Subscriptions' ) ) {
			SubscriptionRenewal::boot();
		}

		if ( is_admin() ) {
			// 和 Api\Helper::is_sandbox() 同一個設定；直接讀，不必為了判斷載入 API 類別。
			if ( 'yes' === get_option( 'moksafowo_ecpay_sandbox_enabled', 'yes' ) ) {
				\Moksafowo\Modules\Shared\Admin\SandboxNotice::add( __( 'ECPay', 'moksa-for-woocommerce' ), $this->settings_section(), 'moksafowo_ecpay' );
			}
			\Moksafowo\Support\RequestScope::order_screen( [ Admin\OrderMetaBox::class, 'init' ] );
			\Moksafowo\Support\RequestScope::order_screen( [ Admin\CreditLifecycleBox::class, 'init' ] );
		}
	}

	public static function rebrand_legacy_payment_title( string $title, $order ): string {
		if ( ! $order instanceof \WC_Order ) {
			return $title;
		}
		$method = (string) $order->get_payment_method();
		if ( ! isset( self::gateway_map()[ $method ] ) ) {
			return $title;
		}

		$base      = $title;
		$is_legacy = str_starts_with( $title, 'ECPay' );
		if ( $is_legacy ) {
			$class = self::gateway_map()[ $method ];
			if ( class_exists( $class ) ) {
				try {
					$gateway = new $class();
					$base    = (string) ( $gateway->title ?? '' );
					if ( '' === $base ) {
						$base = $title;
					}
				} catch ( \Throwable $e ) {
					$base = $title;
				}
			}
		}

		if ( 'moksafowo_ecpay_unified' === $method ) {
			$pay_type = (string) $order->get_meta( \Moksafowo\Order\Meta\Keys::ECPAY_PAYMENT_TYPE );
			if ( '' !== $pay_type ) {
				$sub = Admin\OrderMetaBox::pay_type_label( $pay_type );
				$sub = preg_replace( '/ — (.+)$/u', '（$1）', $sub );
				return $base . ' — ' . $sub;
			}
		}

		return $base;
	}
}
