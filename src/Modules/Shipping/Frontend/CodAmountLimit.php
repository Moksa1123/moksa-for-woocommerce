<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * 取貨付款有金額範圍，超出物流商會拒絕建單，所以結帳時不在範圍內就拿掉 cod。
 * 可用 moksafowo_cod_amount_limits 調整。
 */
final class CodAmountLimit {


	/** @return array<string,array{0:int,1:int}> 運送方式 ID 前綴 => [下限, 上限] */
	private static function limits(): array {
		return (array) apply_filters(
			'moksafowo_cod_amount_limits',
			[
				'moksafowo_ecpay_shipping_cvs_'      => [ 1, 20000 ],
				'moksafowo_ecpay_shipping_home_tcat' => [ 30, 20000 ],
				'moksafowo_newebpay_shipping_cvs'    => [ 1, 20000 ],
				'moksafowo_smilepay_shipping_cvs_'   => [ 13, 19999 ],
				'moksafowo_payuni_shipping_'         => [ 30, 20000 ],
			]
		);
	}

	public static function filter( $gateways ) {
		if ( ! is_array( $gateways ) || ! isset( $gateways['cod'] ) || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $gateways;
		}
		foreach ( CodPackages::amounts() as $method => $amount ) {
			foreach ( self::limits() as $prefix => $range ) {
				if ( str_starts_with( $method, (string) $prefix ) ) {
					if ( $amount < (float) $range[0] || $amount > (float) $range[1] ) {
						unset( $gateways['cod'] );
					}
					break;
				}
			}
		}
		return $gateways;
	}
}
