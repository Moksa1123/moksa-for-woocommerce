<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

defined( 'ABSPATH' ) || exit;

/** 區塊結帳的驗證 action 不能改值，所以另外在建立訂單時寫入洗過的號碼。 */
final class PhoneValidator {

	public static function init(): void {
		add_filter( 'woocommerce_checkout_posted_data', [ __CLASS__, 'normalize_posted_data' ] );
		add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'validate_classic' ], 10, 2 );

		add_action( 'woocommerce_blocks_validate_location_address_fields', [ __CLASS__, 'validate_block_address' ], 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'normalize_order' ], 10, 1 );

		add_action( 'woocommerce_after_save_address_validation', [ __CLASS__, 'validate_account_address' ], 10, 4 );
	}

	public static function normalize_posted_data( array $data ): array {
		foreach ( [ 'billing_phone', 'shipping_phone' ] as $key ) {
			if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$data[ $key ] = PhoneRule::normalize( $data[ $key ] );
			}
		}
		return $data;
	}

	public static function validate_classic( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error || ! is_array( $data ) ) {
			return;
		}
		// 空值由「必填」設定決定。
		foreach ( [ 'billing_phone', 'shipping_phone' ] as $key ) {
			$value = isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
			if ( '' === $value ) {
				continue;
			}
			if ( ! PhoneRule::is_valid( PhoneRule::normalize( $value ) ) ) {
				$errors->add( 'moksafowo_phone', PhoneRule::message() );
				return;
			}
		}
	}

	public static function validate_block_address( $errors, $fields, $group ): void {
		if ( ! $errors instanceof \WP_Error || ! is_array( $fields ) ) {
			return;
		}
		$value = isset( $fields['phone'] ) && is_string( $fields['phone'] ) ? $fields['phone'] : '';
		if ( '' === $value ) {
			return;
		}
		if ( ! PhoneRule::is_valid( PhoneRule::normalize( $value ) ) ) {
			$errors->add( 'moksafowo_phone_' . sanitize_key( (string) $group ), PhoneRule::message() );
		}
	}

	public static function normalize_order( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$billing = (string) $order->get_billing_phone();
		if ( '' !== $billing ) {
			$order->set_billing_phone( PhoneRule::normalize( $billing ) );
		}
		$shipping = (string) $order->get_shipping_phone();
		if ( '' !== $shipping ) {
			$order->set_shipping_phone( PhoneRule::normalize( $shipping ) );
		}
	}

	public static function validate_account_address( $user_id, $address_type, $address, $customer ): void {
		$key   = $address_type . '_phone';
		$value = isset( $address[ $key ] ) && is_string( $address[ $key ] ) ? $address[ $key ] : '';
		if ( '' === $value ) {
			return;
		}
		$clean = PhoneRule::normalize( $value );
		if ( ! PhoneRule::is_valid( $clean ) ) {
			wc_add_notice( PhoneRule::message(), 'error' );
			return;
		}
		if ( $clean !== $value && $customer instanceof \WC_Customer ) {
			$setter = 'set_' . $key;
			if ( method_exists( $customer, $setter ) ) {
				$customer->{$setter}( $clean );
			}
		}
	}
}
