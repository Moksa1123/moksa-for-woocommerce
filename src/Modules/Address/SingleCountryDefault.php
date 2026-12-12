<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

defined( 'ABSPATH' ) || exit;

/** 「預設顧客位置」不預設時新訪客沒國家，區塊結帳就不算運費；只賣一國時補上那一國。 */
final class SingleCountryDefault {

	public const OPTION = 'moksafowo_single_country_default';

	public static function init(): void {
		if ( 'yes' !== get_option( self::OPTION, 'yes' ) ) {
			return;
		}
		add_filter( 'woocommerce_customer_default_location_array', [ __CLASS__, 'fill_country' ], 20 );
	}

	public static function fill_country( $location ) {
		if ( ! is_array( $location ) || ! empty( $location['country'] ) ) {
			return $location;
		}
		$country = self::only_country();
		if ( '' !== $country ) {
			$location['country'] = $country;
			$location['state']   = '';
		}
		return $location;
	}

	public static function only_country(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$allowed = array_keys( WC()->countries->get_allowed_countries() );
		if ( 1 === count( $allowed ) ) {
			return (string) $allowed[0];
		}
		if ( ! function_exists( 'wc_shipping_enabled' ) || ! wc_shipping_enabled() ) {
			return '';
		}
		$ship = array_keys( WC()->countries->get_shipping_countries() );
		if ( 1 === count( $ship ) && in_array( $ship[0], $allowed, true ) ) {
			return (string) $ship[0];
		}
		return '';
	}
}
