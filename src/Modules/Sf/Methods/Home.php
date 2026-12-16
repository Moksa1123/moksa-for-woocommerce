<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Methods;

use Moksafowo\Modules\Shipping\Methods\AbstractHomeShippingMethod;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;

defined( 'ABSPATH' ) || exit;

/**
 * 結帳頁的順豐宅配（台灣本島）。只有常溫，一張運單一件。
 */
final class Home extends AbstractHomeShippingMethod {

	public const ID = 'moksafowo_sf_home';

	/**
	 * @param int $instance_id 運送區域裡的方式編號。
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = self::ID;
		$this->method_title       = __( 'SF Express home delivery', 'moksa-for-woocommerce' );
		$this->method_description = __( 'SF Express home delivery within Taiwan, room temperature only.', 'moksa-for-woocommerce' );
		parent::__construct( $instance_id );
	}

	public function carrier(): string {
		return 'sf';
	}

	public function carrier_label(): string {
		return __( 'SF Express home delivery', 'moksa-for-woocommerce' );
	}

	/** 順豐本島件沒有冷藏冷凍：購物車有低溫商品時，父類別就不提供本方式。 */
	public function supported_temperatures(): array {
		return [
			ProductTemp::NORMAL => __( 'Ambient', 'moksa-for-woocommerce' ),
		];
	}

	public function supported_package_specs(): array {
		return [];
	}
}
