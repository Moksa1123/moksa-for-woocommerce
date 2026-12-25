<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ecpay\Gateways;

defined( 'ABSPATH' ) || exit;

final class Cvs extends AbstractEcpayGateway {

	public function __construct() {
		$this->id = 'moksafowo_ecpay_cvs';
		parent::__construct();
	}

	protected function choose_payment(): string {
		return 'CVS';
	}

	protected function build_method_title(): string {
		return __( 'ECPay convenience store code', 'moksa-for-woocommerce' );
	}

	protected function build_method_description(): string {
		return __( 'Pay with the payment code at 7-ELEVEN, FamilyMart, Hi-Life or OK Mart within 7 days.', 'moksa-for-woocommerce' );
	}

	/** 送給綠界的繳費天數。 */
	public static function expire_days(): int {
		return max( 1, min( 30, (int) get_option( 'moksafowo_ecpay_cvs_expire_days', 7 ) ) );
	}

	/** 內建說明寫的是 7 天。 */
	public function description_matches_settings(): bool {
		return 7 === self::expire_days();
	}

	protected function extra_aio_params( \WC_Order $order ): array {
		return [
			// 超商代碼的 StoreExpireDate 單位是分鐘，設定值是天數。
			'StoreExpireDate' => self::expire_days() * 1440,
			'PaymentInfoURL'  => home_url( '/wc-api/moksafowo_ecpay_payment' ),
		];
	}

	protected function max_amount(): int {
		return 20000;
	}
}
