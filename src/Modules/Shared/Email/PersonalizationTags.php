<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Email;

use Moksafowo\Modules\Shared\Frontend\PaymentInfoBox;
use Moksafowo\Modules\Shared\Invoice\InvoiceNumber;
use Moksafowo\Modules\Shipping\Emails\TrackingInfo;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

// 一律走跨供應商的正規化 key，不暴露各家 meta key，商家換金流商信件才不會壞。
final class PersonalizationTags {

	// 對齊 WC Internal\EmailEditor\Integration::EMAIL_POST_TYPE；不直接引用，Internal 隨時可能改。
	private const EMAIL_POST_TYPE = 'woo_email';


	public static function register( $registry ) {
		$tag_class = '\Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tag';
		if ( ! class_exists( $tag_class ) || ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return $registry;
		}

		// 值都當純文字插入：單號、門市名稱等來自物流商或顧客，不能變成信裡的 HTML。舊版 WC 沒有這個參數，多傳會被忽略。
		$text_value = defined( $tag_class . '::VALUE_TYPE_TEXT' ) ? (string) constant( $tag_class . '::VALUE_TYPE_TEXT' ) : 'text';

		// 分類名稱用完整字詞：單字 Shipping 在別處已被翻成「運費」。
		$shipping = __( 'Shipping and pickup', 'moksa-for-woocommerce' );
		$payment  = __( 'Payment details', 'moksa-for-woocommerce' );
		$invoice  = __( 'E-invoice', 'moksa-for-woocommerce' );

		$meta_tags = [
			[ __( 'Pickup store name', 'moksa-for-woocommerce' ), 'moksafowo/cvs-store-name', $shipping, Keys::SHIPPING_CVS_STORE_NAME ],
			[ __( 'Pickup store ID', 'moksa-for-woocommerce' ), 'moksafowo/cvs-store-id', $shipping, Keys::SHIPPING_CVS_STORE_ID ],
			[ __( 'Pickup store address', 'moksa-for-woocommerce' ), 'moksafowo/cvs-store-address', $shipping, Keys::SHIPPING_CVS_STORE_ADDRESS ],
		];
		foreach ( $meta_tags as [ $label, $token, $category, $meta_key ] ) {
			$registry->register(
				new $tag_class(
					$label,
					$token,
					$category,
					static function ( array $context ) use ( $meta_key ): string {
						$order = $context['order'] ?? null;
						return $order instanceof \WC_Order ? (string) $order->get_meta( $meta_key ) : '';
					},
					[],
					null,
					[ self::EMAIL_POST_TYPE ],
					$text_value
				)
			);
		}

		// 單號、物流商、查詢連結：各家物流都有，不限綠界。
		$tracking_tags = [
			[ __( 'Tracking number', 'moksa-for-woocommerce' ), 'moksafowo/tracking-number', 'tracking_number' ],
			[ __( 'Shipping provider', 'moksa-for-woocommerce' ), 'moksafowo/shipping-provider', 'carrier' ],
			[ __( 'Tracking link', 'moksa-for-woocommerce' ), 'moksafowo/tracking-url', 'tracking_url' ],
		];
		foreach ( $tracking_tags as [ $label, $token, $field ] ) {
			$registry->register(
				new $tag_class(
					$label,
					$token,
					$shipping,
					static function ( array $context ) use ( $field ): string {
						$order = $context['order'] ?? null;
						return $order instanceof \WC_Order ? TrackingInfo::summary( $order )[ $field ] : '';
					},
					[],
					null,
					[ self::EMAIL_POST_TYPE ],
					$text_value
				)
			);
		}

		// 作廢的發票不放進信裡。
		$registry->register(
			new $tag_class(
				__( 'Invoice number', 'moksa-for-woocommerce' ),
				'moksafowo/invoice-number',
				$invoice,
				static function ( array $context ): string {
					$order = $context['order'] ?? null;
					if ( ! $order instanceof \WC_Order ) {
						return '';
					}
					$inv = InvoiceNumber::of( $order );
					return $inv['voided'] ? '' : $inv['number'];
				},
				[],
				null,
				[ self::EMAIL_POST_TYPE ],
				$text_value
			)
		);

		$payment_tags = [
			[ __( 'Bank code', 'moksa-for-woocommerce' ), 'moksafowo/atm-bank', 'atm_bank' ],
			[ __( 'ATM virtual account', 'moksa-for-woocommerce' ), 'moksafowo/atm-account', 'atm_account' ],
			[ __( 'Convenience store payment code', 'moksa-for-woocommerce' ), 'moksafowo/cvs-payment-code', 'cvs_code' ],
			[ __( 'Barcode segment 1', 'moksa-for-woocommerce' ), 'moksafowo/barcode-1', 'barcode_1' ],
			[ __( 'Barcode segment 2', 'moksa-for-woocommerce' ), 'moksafowo/barcode-2', 'barcode_2' ],
			[ __( 'Barcode segment 3', 'moksa-for-woocommerce' ), 'moksafowo/barcode-3', 'barcode_3' ],
			[ __( 'Payment deadline', 'moksa-for-woocommerce' ), 'moksafowo/payment-deadline', 'deadline' ],
		];
		foreach ( $payment_tags as [ $label, $token, $row_key ] ) {
			$registry->register(
				new $tag_class(
					$label,
					$token,
					$payment,
					static function ( array $context ) use ( $row_key ): string {
						$order = $context['order'] ?? null;
						if ( ! $order instanceof \WC_Order ) {
							return '';
						}
						foreach ( PaymentInfoBox::rows( $order ) as $row ) {
							if ( $row_key === ( $row['key'] ?? '' ) ) {
								return (string) ( $row['value'] ?? '' );
							}
						}
						return '';
					},
					[],
					null,
					[ self::EMAIL_POST_TYPE ],
					$text_value
				)
			);
		}

		return $registry;
	}
}
