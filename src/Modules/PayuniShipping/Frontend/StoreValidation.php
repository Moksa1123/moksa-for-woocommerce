<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping\Frontend;

use Moksafowo\Modules\PayuniShipping\PayuniShipping;

defined( 'ABSPATH' ) || exit;

final class StoreValidation {


	/** 海外站可用 moksafowo_payuni_shipping_phone_valid filter 放寬。 */
	private static function phone_valid( string $phone ): bool {
		$valid = (bool) preg_match( '/^[0][1-9]{1,3}[0-9]{6,8}$/', $phone )
			&& strlen( $phone ) >= 10 && strlen( $phone ) <= 11;
		return (bool) apply_filters( 'moksafowo_payuni_shipping_phone_valid', $valid, $phone );
	}

	private static function phone_message(): string {
		return __( 'The recipient\'s phone number is not valid. Please enter a working mobile or landline number.', 'moksa-for-woocommerce' );
	}

	/**
	 * 區塊結帳不跑 checkout_process；電話錯要到建物流單才被 PAYUNi 退件，所以送單時先擋。
	 *
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the phone number is not valid.
	 */
	public static function validate_block_phone( \WC_Order $order ): void {
		$need_cvs = false;
		foreach ( $order->get_shipping_methods() as $method ) {
			if ( array_key_exists( (string) $method->get_method_id(), PayuniShipping::$cvs_methods ) ) {
				$need_cvs = true;
				break;
			}
		}
		if ( ! $need_cvs ) {
			return;
		}
		$phone = (string) $order->get_shipping_phone();
		if ( '' === $phone ) {
			$phone = (string) $order->get_billing_phone();
		}
		if ( ! self::phone_valid( $phone ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'moksafowo_payuni_phone_invalid', esc_html( self::phone_message() ), 400 );
		}
	}

	public static function classic_fields_validation(): void {
		if ( ! isset( $_POST['woocommerce-process-checkout-nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['woocommerce-process-checkout-nonce'] ) ), 'woocommerce-process_checkout' ) ) {
			return;
		}
		$shipping_methods = isset( $_POST['shipping_method'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['shipping_method'] ) ) : [];

		$need_cvs = false;
		$need_hd  = false;
		foreach ( $shipping_methods as $method ) {
			$base = strstr( $method, ':', true );
			if ( array_key_exists( $base, PayuniShipping::$cvs_methods ) ) {
				$need_cvs = true;
			}
			if ( array_key_exists( $base, PayuniShipping::$hd_methods ) ) {
				$need_hd = true;
			}
		}

		// 未選門市的擋單在 Shipping\Frontend\CvsStoreRequired。

		$shipping_phone = isset( $_POST['shipping_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_phone'] ) ) : '';
		if ( empty( $shipping_phone ) ) {
			$shipping_phone = isset( $_POST['billing_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_phone'] ) ) : '';
		}
		if ( $need_cvs && ! self::phone_valid( $shipping_phone ) ) {
			wc_add_notice( self::phone_message(), 'error' );
		}

		if ( empty( $_POST['shipping_country'] ) ) {
			$_POST['shipping_country'] = 'TW';
		}

		$instance = PayuniShipping::get_instance();
		if ( $need_cvs && StoreSelector::all_packages_cvs( $shipping_methods ) && \Moksafowo\Modules\Shipping\Frontend\CvsAddressFields::enabled() ) {
			add_filter( 'woocommerce_checkout_fields', [ $instance, 'setup_cvs_shipping_fields_requirements' ], 9999 );
		} elseif ( $need_cvs ) {
			// 不隱藏地址欄、或另有宅配包裹時，地址照常必填，只加收件人手機必填。
			add_filter( 'woocommerce_checkout_fields', [ $instance, 'setup_hd_shipping_fields_requirements' ], 9999 );
		} else {
			add_filter( 'woocommerce_checkout_fields', [ $instance, 'remove_shipping_phone_required' ], 9999 );
		}
	}
}
