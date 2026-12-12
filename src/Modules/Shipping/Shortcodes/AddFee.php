<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class AddFee {

	public static function init(): void {
		add_shortcode( 'moksafowo_addfee', [ self::class, 'render' ] );
	}

	public static function render( $atts ): string {
		$atts = shortcode_atts(
			[
				'cool'             => '0',
				'cool_2'           => '0',
				'cool_3'           => '0',
				'temp_1'           => '0',
				'temp_2'           => '0',
				'temp_3'           => '0',
				'qty'              => '0',
				'weight'           => '0',
				// 由 EvaluateCost 執行時帶入。
				'moksafowo-temps'  => '',
				'moksafowo-qty'    => '0',
				'moksafowo-weight' => '0',
			],
			is_array( $atts ) ? $atts : [],
			'moksafowo_addfee'
		);

		$temps  = '' !== $atts['moksafowo-temps']
			? array_filter( array_map( 'intval', explode( ',', $atts['moksafowo-temps'] ) ) )
			: [];
		$qty    = max( 0, (int) $atts['moksafowo-qty'] );
		$weight = max( 0.0, (float) $atts['moksafowo-weight'] );

		$add = 0.0;

		// 逐溫層計算時 moksafowo-temps 只含一個溫層。
		if ( in_array( 1, $temps, true ) && (float) $atts['temp_1'] > 0 ) {
			$add += (float) $atts['temp_1'];
		}
		if ( in_array( 2, $temps, true ) && (float) $atts['temp_2'] > 0 ) {
			$add += (float) $atts['temp_2'];
		}
		if ( in_array( 3, $temps, true ) && (float) $atts['temp_3'] > 0 ) {
			$add += (float) $atts['temp_3'];
		}
		if ( ( in_array( 2, $temps, true ) || in_array( 3, $temps, true ) ) && (float) $atts['cool'] > 0 ) {
			$add += (float) $atts['cool'];
		}
		if ( in_array( 2, $temps, true ) && (float) $atts['cool_2'] > 0 ) {
			$add += (float) $atts['cool_2'];
		}
		if ( in_array( 3, $temps, true ) && (float) $atts['cool_3'] > 0 ) {
			$add += (float) $atts['cool_3'];
		}
		if ( $qty > 0 && (float) $atts['qty'] > 0 ) {
			$add += (float) $atts['qty'] * $qty;
		}
		if ( $weight > 0 && (float) $atts['weight'] > 0 ) {
			$add += (float) $atts['weight'] * $weight;
		}

		return (string) $add;
	}
}
