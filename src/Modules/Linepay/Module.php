<?php


declare( strict_types=1 );

namespace Moksafowo\Modules\Linepay;

use Moksafowo\Crypto\Vault;
use Moksafowo\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	public function slug(): string {
		return 'linepay';
	}

	public function label(): string {
		return __( 'LINE Pay Taiwan — card payments', 'moksa-for-woocommerce' );
	}

	public function category(): string {
		return 'payment';
	}

	public function name(): string {
		return __( 'LINE Pay Taiwan', 'moksa-for-woocommerce' );
	}

	public function tagline(): string {
		return __( 'Card payments', 'moksa-for-woocommerce' );
	}

	public function methods(): array {
		return [ __( 'Credit card', 'moksa-for-woocommerce' ) ];
	}

	public function settings_section(): string {
		return 'linepay';
	}

	public function boot(): void {
		Vault::wrap_option( 'moksafowo_linepay_channel_secret' );
		Vault::wrap_option( 'moksafowo_linepay_sandbox_channel_secret' );

		LinePay::init();
		// 沒裝 WooCommerce Subscriptions 就不必載入續扣類別。
		if ( class_exists( 'WC_Subscriptions' ) ) {
			SubscriptionRenewal::boot();
		}

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ): void {
				if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
					return;
				}
				$registry->register( new Blocks\LinepayBlocksMethod() );
			}
		);
	}
}
