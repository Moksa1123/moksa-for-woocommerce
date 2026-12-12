<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Gateways;

defined( 'ABSPATH' ) || exit;

final class Unified extends AbstractNewebpayGateway {

	public const GATEWAY_ID = 'moksafowo_newebpay_unified';

	public function __construct() {
		$this->id = self::GATEWAY_ID;
		parent::__construct();
	}

	protected function payment_type_flags(): array {
		// 商家沒開通的付款方式藍新會自動隱藏。
		return [
			'CREDIT'     => 1,
			'WEBATM'     => 1,
			'VACC'       => 1,
			'CVS'        => 1,
			'BARCODE'    => 1,
			'APPLEPAY'   => 1,
			'ANDROIDPAY' => 1,
			'SAMSUNGPAY' => 1,
			'LINEPAY'    => 1,
			'ESUNWALLET' => 1,
			'TAIWANPAY'  => 1,
			'TWQR'       => 1,
			'EZPALIPAY'  => 1,
			'EZPWECHAT'  => 1,
			'AFTEE'      => 1,
			'UNIONPAY'   => 1,
			// 0 是「不開分期」，不能跟期別混用。
			'InstFlag'   => '3,6,12,18,24',
		];
	}

	/** ATM／超商代碼／條碼共用一個 ExpireDate，取最短的才不會超過超商代碼上限。 */
	protected function extra_params( \WC_Order $order ): array {
		$days = min(
			(int) get_option( 'moksafowo_newebpay_atm_expire_days', 3 ),
			(int) get_option( 'moksafowo_newebpay_cvs_expire_days', 7 ),
			(int) get_option( 'moksafowo_newebpay_barcode_expire_days', 7 )
		);
		$days = max( 1, min( 180, $days ) );
		// 繳費期限是台灣日期；用 UTC 算，台灣凌晨 0～8 點下單會少一天。
		return [ 'ExpireDate' => ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Taipei' ) ) )->modify( "+{$days} days" )->format( 'Ymd' ) ];
	}

	protected function build_method_title(): string {
		return __( 'NewebPay', 'moksa-for-woocommerce' );
	}

	protected function build_method_description(): string {
		return __( 'Redirect to the NewebPay checkout, where the customer picks a credit card, instalments, ATM transfer, a convenience store code, Apple Pay, LINE Pay or another method.', 'moksa-for-woocommerce' );
	}
}
