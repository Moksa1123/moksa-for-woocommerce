<?php

namespace Moksafowo\Modules\PayuniShipping\Utils;

defined( 'ABSPATH' ) || exit;

trait CVSTrait {

	public function calculate_shipping( $package = array() ) {
		$rate = array(
			'id'      => $this->get_rate_id(),
			'label'   => $this->title,
			'cost'    => $this->get_cost(),
			'taxes'   => true,
			'package' => $package,
		);
		$this->add_rate( $rate );
	}

	public function is_available( $package ) {

		// 選門市、建物流單都要用金鑰加密，金鑰不能用時不顯示。
		$is_available = $this->is_enabled() && \Moksafowo\Modules\Payuni\Credentials::complete();

		$chosen_payment_method = WC()->session->get( 'chosen_payment_method' );
		$is_cod                = $chosen_payment_method === 'cod';
		$total                 = WC()->cart->get_cart_contents_total();
		if ( $is_cod && ( $total < 1 || $total > 20000 ) ) {
			$is_available = false;
		}

		return apply_filters( 'moksafowo_shipping_' . $this->id . '_is_available', $is_available, $package, $this );
	}
}
