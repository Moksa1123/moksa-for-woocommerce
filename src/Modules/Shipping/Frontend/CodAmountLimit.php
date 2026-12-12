<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * 取貨付款有金額範圍，超出物流商會拒絕建單，所以結帳時不在範圍內就拿掉 cod。
 * 可用 moksafowo_cod_amount_limits 調整。
 */
final class CodAmountLimit {

	public static function init(): void {
		add_filter( 'woocommerce_available_payment_gateways', [ __CLASS__, 'filter' ], 20 );
	}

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
		// 重付頁的購物車是空的，改用那張訂單的運送方式與金額。
		$pay_order = is_wc_endpoint_url( 'order-pay' ) ? wc_get_order( absint( get_query_var( 'order-pay' ) ) ) : null;
		if ( $pay_order instanceof \WC_Order ) {
			$method = '';
			foreach ( $pay_order->get_shipping_methods() as $item ) {
				$method = (string) $item->get_method_id();
				break;
			}
			$total = (float) $pay_order->get_total();
		} else {
			if ( ! WC()->session || ! WC()->cart ) {
				return $gateways;
			}
			$chosen = (array) WC()->session->get( 'chosen_shipping_methods', [] );
			$method = (string) ( $chosen[0] ?? '' );
			$total  = (float) WC()->cart->get_total( 'edit' );
		}
		if ( '' === $method ) {
			return $gateways;
		}
		foreach ( self::limits() as $prefix => $range ) {
			if ( str_starts_with( $method, (string) $prefix ) ) {
				if ( $total < (float) $range[0] || $total > (float) $range[1] ) {
					unset( $gateways['cod'] );
				}
				break;
			}
		}
		return $gateways;
	}
}
