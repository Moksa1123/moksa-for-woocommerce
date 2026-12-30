<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Pchomepay\Gateways;

defined( 'ABSPATH' ) || exit;

final class Card extends AbstractPchomepayGateway {

	public const GATEWAY_ID = 'moksafowo_pchomepay_card';

	/** 支付連規定分期要 30 元以上；帶了分期參數的低額訂單會被拒絕。 */
	private const INSTALLMENT_MIN = 30;

	public function __construct() {
		$this->id = self::GATEWAY_ID;
		parent::__construct();
	}

	protected function pay_types(): array {
		return [ 'CARD' ];
	}

	protected function min_amount(): int {
		return 1;
	}

	protected function max_amount(): int {
		return 199999;
	}

	protected function build_method_title(): string {
		return __( 'PChomePay credit card', 'moksa-for-woocommerce' );
	}

	protected function build_method_description(): string {
		return __( 'The customer is redirected to PChomePay to pay by credit card, with instalments available.', 'moksa-for-woocommerce' );
	}

	protected function extra_params( \WC_Order $order ): array {
		if ( (float) $order->get_total() < self::INSTALLMENT_MIN ) {
			return [];
		}
		$inst = trim( (string) get_option( 'moksafowo_pchomepay_card_installment', '' ) );
		if ( '' === $inst ) {
			return [];
		}
		$inst = preg_replace( '/[^0-9,]/', '', $inst ) ?? '';
		return '' !== $inst ? [ 'card_installment' => $inst ] : [];
	}
}
