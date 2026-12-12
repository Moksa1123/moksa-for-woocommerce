<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayShipping\Methods;

use Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod;

defined( 'ABSPATH' ) || exit;

final class CvsOkmart extends AbstractCvsShippingMethod {

	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'moksafowo_ecpay_shipping_cvs_okmart';
		$this->method_title       = __( 'ECPay — OK Mart pickup', 'moksa-for-woocommerce' );
		$this->method_description = __( 'ECPay ended OK Mart store-to-store shipping on 1 July 2026, so this method is no longer offered at checkout. Existing orders still display normally.', 'moksa-for-woocommerce' );
		parent::__construct( $instance_id );
	}

	public function carrier(): string {
		return 'ok';
	}

	public function carrier_label(): string {
		return __( 'OK', 'moksa-for-woocommerce' );
	}

	public function logistics_sub_type(): string {
		return 'OKMARTC2C';
	}

	/** 綠界已停止 OK 店到店，結帳不提供；類別保留讓舊設定與舊訂單照常顯示。 */
	public function is_available( $package ): bool {
		return false;
	}
}
