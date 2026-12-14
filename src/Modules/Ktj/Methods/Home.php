<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Methods;

use Moksafowo\Modules\Shipping\Methods\AbstractHomeShippingMethod;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;

defined( 'ABSPATH' ) || exit;

/**
 * 結帳頁的嘉里大榮宅配。常溫、冷藏、冷凍都收；運費公式可依溫層加價。
 */
final class Home extends AbstractHomeShippingMethod {

	public const ID = 'moksafowo_ktj_home';

	/**
	 * @param int $instance_id 運送區域裡的方式編號。
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = self::ID;
		$this->method_title       = __( 'Kerry TJ home delivery', 'moksa-for-woocommerce' );
		$this->method_description = __( 'Kerry TJ Logistics home delivery, covering ambient, chilled and frozen goods.', 'moksa-for-woocommerce' );
		parent::__construct( $instance_id );
	}

	public function carrier(): string {
		return 'ktj';
	}

	public function carrier_label(): string {
		return __( 'Kerry TJ home delivery', 'moksa-for-woocommerce' );
	}

	public function supported_temperatures(): array {
		return [
			ProductTemp::NORMAL       => __( 'Ambient', 'moksa-for-woocommerce' ),
			ProductTemp::REFRIGERATED => __( 'Chilled', 'moksa-for-woocommerce' ),
			ProductTemp::FROZEN       => __( 'Frozen', 'moksa-for-woocommerce' ),
		];
	}

	/**
	 * 一張訂單只記一個託運單號，不同溫層要分開託運，所以混溫層購物車不提供本方式。
	 *
	 * @param array<string,mixed> $package 運送包裹。
	 */
	public function is_available( $package ): bool {
		if ( count( ProductTemp::temps_in_package( $package ) ) > 1 ) {
			return false;
		}
		return parent::is_available( $package );
	}

	public function supported_package_specs(): array {
		return [
			'1' => __( '60cm', 'moksa-for-woocommerce' ),
			'2' => __( '90cm', 'moksa-for-woocommerce' ),
			'3' => __( '120cm', 'moksa-for-woocommerce' ),
		];
	}
}
