<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping\Providers\SevenEleven;

use Moksafowo\Modules\PayuniShipping\Utils\GoodsType;
use Moksafowo\Modules\PayuniShipping\Utils\LgsType;
use Moksafowo\Modules\PayuniShipping\Utils\ShipType;
use Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;

defined( 'ABSPATH' ) || exit;

final class C2CUnified extends AbstractCvsShippingMethod {

	public const ID = 'moksafowo_payuni_shipping_711_c2c';

	public function __construct( $instance_id = 0 ) {
		$this->id                 = self::ID;
		$this->method_title       = __( 'PAYUNi — 7-ELEVEN store pickup (mixed temperature zones)', 'moksa-for-woocommerce' );
		$this->method_description = __( 'PAYUNi 7-ELEVEN store pickup, for ambient and frozen goods. 7-ELEVEN does not offer chilled delivery, so chilled products travel at ambient temperature.', 'moksa-for-woocommerce' );
		parent::__construct( $instance_id );
	}

	/** 統一金流金鑰沒填或解不開時不顯示：選門市、建物流單都要用金鑰加密。 */
	public function is_available( $package ): bool {
		return \Moksafowo\Modules\Payuni\Credentials::complete() && parent::is_available( $package );
	}

	public function carrier(): string {
		return '711';
	}

	public function carrier_label(): string {
		return __( '7-11 C2C', 'moksa-for-woocommerce' );
	}

	public function logistics_sub_type(): string {
		return 'SEVEN_C2C';
	}

	public function moksafowo_payuni_ship_type(): string {
		return ShipType::SEVEN;
	}

	public function moksafowo_payuni_lgs_type(): string {
		return LgsType::C2C;
	}

	public function moksafowo_payuni_api_endpoint(): string {
		return 'logistics';
	}

	public static function moksafowo_payuni_goods_type_for_temp( int $temp ): string {
		return match ( $temp ) {
			ProductTemp::FROZEN => GoodsType::FROZEN, // '2'
			default             => GoodsType::NORMAL,  // '1' (含冷藏 fallback)
		};
	}

	public function supported_temperatures(): array {
		return [
			ProductTemp::NORMAL => __( 'Ambient', 'moksa-for-woocommerce' ),
			ProductTemp::FROZEN => __( 'Frozen', 'moksa-for-woocommerce' ),
		];
	}
}
