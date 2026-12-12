<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\LocalPickupUtils;
use Moksafowo\Modules\Shipping\Frontend\CvsAddressFields;

defined( 'ABSPATH' ) || exit;

/** 前端下拉只是輔助，舊資料或直接送出的請求可能帶來不屬於該縣市的鄉鎮，在伺服器端擋下；超商、自取不檢查。 */
final class DistrictCheck {

	public static function init(): void {
		add_action( 'woocommerce_after_checkout_validation', [ self::class, 'validate_classic' ], 20, 2 );
		// 25：跑在寫進 city（10）與必填檢查（20）之後。
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ self::class, 'validate_block' ], 25, 1 );
		add_action( 'woocommerce_after_save_address_validation', [ self::class, 'validate_account' ], 10, 4 );
	}

	public static function validate_classic( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error || ! is_array( $data ) ) {
			return;
		}
		// 超商取貨又藏地址欄時，地址都是預填值，下單後會被清掉，不檢查。
		$cvs = CvsAddressFields::classic_is_cvs();
		if ( $cvs && CvsAddressFields::enabled() ) {
			return;
		}
		$groups = [ 'billing' ];
		if ( ! empty( $data['ship_to_different_address'] ) && ! $cvs && ! self::all_local_pickup( self::chosen_method_ids() ) ) {
			$groups[] = 'shipping';
		}
		foreach ( $groups as $group ) {
			$message = self::message(
				$group,
				(string) ( $data[ $group . '_country' ] ?? '' ),
				(string) ( $data[ $group . '_state' ] ?? '' ),
				(string) ( $data[ $group . '_city' ] ?? '' ),
				(string) ( $data[ $group . '_postcode' ] ?? '' )
			);
			if ( null !== $message ) {
				$errors->add( 'moksafowo_district_mismatch', $message );
			}
		}
	}

	/** @throws RouteException 鄉鎮市區或郵遞區號對不上時. */
	public static function validate_block( \WC_Order $order ): void {
		$cvs = CvsAddressFields::order_is_cvs( $order );
		if ( $cvs && CvsAddressFields::enabled() ) {
			return;
		}
		$checks  = [
			'billing' => [ $order->get_billing_country(), $order->get_billing_state(), $order->get_billing_city(), $order->get_billing_postcode() ],
		];
		$methods = [];
		foreach ( $order->get_shipping_methods() as $item ) {
			$methods[] = (string) $item->get_method_id();
		}
		// 自取的運送地址欄是藏起來的，比照 WooCommerce 不檢查。
		if ( $methods && ! $cvs && ! self::all_local_pickup( $methods ) ) {
			$checks['shipping'] = [ $order->get_shipping_country(), $order->get_shipping_state(), $order->get_shipping_city(), $order->get_shipping_postcode() ];
		}
		foreach ( $checks as $group => $values ) {
			$message = self::message( $group, ...array_map( 'strval', $values ) );
			if ( null !== $message ) {
				throw new RouteException( 'moksafowo_district_mismatch', esc_html( $message ), 400 );
			}
		}
	}

	/** 沒選鄉鎮由 WooCommerce 的必填檢查擋。 */
	public static function validate_account( $user_id, $address_type, $address, $customer ): void {
		unset( $user_id, $address );
		if ( ! $customer instanceof \WC_Customer || ! in_array( $address_type, [ 'billing', 'shipping' ], true ) ) {
			return;
		}
		$message = self::message(
			$address_type,
			(string) $customer->{"get_{$address_type}_country"}(),
			(string) $customer->{"get_{$address_type}_state"}(),
			(string) $customer->{"get_{$address_type}_city"}(),
			(string) $customer->{"get_{$address_type}_postcode"}()
		);
		if ( null !== $message ) {
			wc_add_notice( $message, 'error' );
		}
	}

	private static function all_local_pickup( array $method_ids ): bool {
		$method_ids = array_filter( $method_ids );
		if ( ! $method_ids ) {
			return false;
		}
		// 用 WooCommerce 的清單，含其他外掛登記的自取方式。
		$pickup = class_exists( LocalPickupUtils::class )
			? (array) LocalPickupUtils::get_local_pickup_method_ids()
			: [ 'legacy_local_pickup', 'local_pickup', 'pickup_location' ];
		foreach ( $method_ids as $raw ) {
			$id = strstr( $raw, ':', true );
			if ( ! in_array( false === $id ? $raw : $id, $pickup, true ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return array<int,string> */
	private static function chosen_method_ids(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return [];
		}
		return array_map( 'strval', (array) WC()->session->get( 'chosen_shipping_methods', [] ) );
	}

	private static function message( string $group, string $country, string $state, string $city, string $postcode ): ?string {
		if ( '' !== $country && 'TW' !== $country ) {
			return null;
		}
		$issue = DistrictRule::issue( self::cities(), $state, $city, $postcode );
		if ( null === $issue ) {
			return null;
		}
		$label = 'shipping' === $group ? __( 'Shipping address', 'moksa-for-woocommerce' ) : __( 'Billing address', 'moksa-for-woocommerce' );
		if ( 'postcode' === $issue ) {
			/* translators: %s: Billing address or Shipping address. */
			return sprintf( __( '%s: the postcode does not match the selected district. Please check the postcode.', 'moksa-for-woocommerce' ), $label );
		}
		/* translators: %s: Billing address or Shipping address. */
		return sprintf( __( '%s: the selected district is not in the selected city or county. Please select the district again.', 'moksa-for-woocommerce' ), $label );
	}

	/** @return array<string,array<int,mixed>> */
	private static function cities(): array {
		$cities = TwAddress::get_cities( 'TW' );
		return is_array( $cities ) ? $cities : [];
	}
}
