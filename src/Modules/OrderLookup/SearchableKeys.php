<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

// 某組要被搜，需「該號碼類型有勾」且「產出模組已啟用」。
final class SearchableKeys {

	const FIELD_OPTION_PREFIX = 'moksafowo_order_lookup_field_';

	public static function field_defaults(): array {
		return [
			'invoice'  => 'yes',
			'shipping' => 'yes',
			'payment'  => 'yes',
			'ubn'      => 'no',
			'atm'      => 'no',
			'cvs'      => 'no',
			'card'     => 'no',
			'tcat'     => 'no',
		];
	}

	/** @return array<int, array{field:string, label:string, slug:string, keys:string[]}> */
	private static function groups(): array {
		return [
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'ecpay',
				'keys'  => [ Keys::ECPAY_TRADE_NO, Keys::ECPAY_MERCHANT_TRADE_NO ],
			],
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'newebpay',
				'keys'  => [ Keys::NEWEBPAY_TRADE_NO, Keys::NEWEBPAY_MERCHANT_ORDER_NO ],
			],
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'payuni',
				'keys'  => [ Keys::PAYUNI_ORDER_NO, Keys::PAYUNI_TRADE_NO ],
			],
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'smilepay',
				'keys'  => [ Keys::SMILEPAY_PAY_SMILEPAY_NO ],
			],
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'linepay',
				'keys'  => [ Keys::LINEPAY_TRANSACTION_ID ],
			],
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'paynow',
				'keys'  => [ Keys::PAYNOW_ORDER_NO ],
			],
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'pchomepay',
				'keys'  => [ Keys::PCHOMEPAY_ORDER_ID ],
			],
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'tappay',
				'keys'  => [ Keys::TAPPAY_REC_TRADE_ID, Keys::TAPPAY_ORDER_NUMBER, Keys::TAPPAY_SENT_ORDER_NUMBER ],
			],
			[
				'field' => 'payment',
				'label' => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
				'slug'  => 'shopline_payments',
				'keys'  => [ Keys::SLP_TRADE_ORDER_ID ],
			],
			[
				'field' => 'shipping',
				'label' => __( 'Tracking number', 'moksa-for-woocommerce' ),
				'slug'  => 'ecpay_shipping',
				'keys'  => [ Keys::ECPAY_LOGISTIC_ID, Keys::ECPAY_LOGISTIC_CVS_PAYMENT_NO ],
			],
			[
				'field' => 'shipping',
				'label' => __( 'Tracking number', 'moksa-for-woocommerce' ),
				'slug'  => 'newebpay_shipping',
				'keys'  => [ Keys::NEWEBPAY_SHIPPING_LGS_NO ],
			],
			[
				'field' => 'shipping',
				'label' => __( 'Tracking number', 'moksa-for-woocommerce' ),
				'slug'  => 'payuni_shipping',
				'keys'  => [ Keys::PAYUNI_SHIPPING_TRADE_NO, Keys::PAYUNI_SHIPPING_SNO ],
			],
			[
				'field' => 'shipping',
				'label' => __( 'Tracking number', 'moksa-for-woocommerce' ),
				'slug'  => 'smilepay_shipping',
				'keys'  => [ Keys::SMILEPAY_SHIPPING_NO, Keys::SMILEPAY_SHIPPING_PAY_NO ],
			],
			[
				'field' => 'invoice',
				'label' => __( 'Invoice number', 'moksa-for-woocommerce' ),
				'slug'  => 'ecpay_invoice',
				'keys'  => [ Keys::ECPAY_INVOICE_NUMBER ],
			],
			[
				'field' => 'invoice',
				'label' => __( 'Invoice number', 'moksa-for-woocommerce' ),
				'slug'  => 'ezpay_invoice',
				'keys'  => [ Keys::EZPAY_INVOICE_NUMBER ],
			],
			[
				'field' => 'invoice',
				'label' => __( 'Invoice number', 'moksa-for-woocommerce' ),
				'slug'  => 'smilepay_invoice',
				'keys'  => [ Keys::SMILEPAY_INVOICE_NUMBER ],
			],
			[
				'field' => 'invoice',
				'label' => __( 'Invoice number', 'moksa-for-woocommerce' ),
				'slug'  => 'paynow_invoice',
				'keys'  => [ Keys::PAYNOW_INVOICE_NUMBER ],
			],
			[
				'field' => 'invoice',
				'label' => __( 'Invoice number', 'moksa-for-woocommerce' ),
				'slug'  => 'amego_invoice',
				'keys'  => [ Keys::AMEGO_INVOICE_NUMBER ],
			],
			[
				'field' => 'invoice',
				'label' => __( 'Invoice number', 'moksa-for-woocommerce' ),
				'slug'  => 'payuni',
				'keys'  => [ Keys::PAYUNI_EINVOICE_NO ],
			],
			[
				'field' => 'ubn',
				'label' => __( 'Tax ID', 'moksa-for-woocommerce' ),
				'slug'  => 'ecpay_invoice',
				'keys'  => [ Keys::INVOICE_BUYER_UBN ],
			],
			[
				'field' => 'atm',
				'label' => __( 'ATM virtual account', 'moksa-for-woocommerce' ),
				'slug'  => 'ecpay',
				'keys'  => [ Keys::ECPAY_ATM_V_ACCOUNT ],
			],
			[
				'field' => 'atm',
				'label' => __( 'ATM virtual account', 'moksa-for-woocommerce' ),
				'slug'  => 'newebpay',
				'keys'  => [ Keys::NEWEBPAY_ATM_CODE_NO ],
			],
			[
				'field' => 'atm',
				'label' => __( 'ATM virtual account', 'moksa-for-woocommerce' ),
				'slug'  => 'smilepay',
				'keys'  => [ Keys::SMILEPAY_PAY_ATM_NO ],
			],
			[
				'field' => 'atm',
				'label' => __( 'ATM virtual account', 'moksa-for-woocommerce' ),
				'slug'  => 'payuni',
				'keys'  => [ Keys::PAYUNI_ATM_PAYNO ],
			],
			[
				'field' => 'cvs',
				'label' => __( 'Convenience store payment code', 'moksa-for-woocommerce' ),
				'slug'  => 'ecpay',
				'keys'  => [ Keys::ECPAY_CVS_PAYMENT_NO ],
			],
			[
				'field' => 'cvs',
				'label' => __( 'Convenience store payment code', 'moksa-for-woocommerce' ),
				'slug'  => 'newebpay',
				'keys'  => [ Keys::NEWEBPAY_CVS_CODE_NO ],
			],
			[
				'field' => 'card',
				'label' => __( 'Last four card digits', 'moksa-for-woocommerce' ),
				'slug'  => 'ecpay',
				'keys'  => [ Keys::ECPAY_CARD_LAST4 ],
			],
			[
				'field' => 'card',
				'label' => __( 'Last four card digits', 'moksa-for-woocommerce' ),
				'slug'  => 'tappay',
				'keys'  => [ Keys::TAPPAY_CARD_LAST4 ],
			],
			[
				'field' => 'tcat',
				'label' => __( 'T-Cat tracking number', 'moksa-for-woocommerce' ),
				'slug'  => 'smilepay_shipping',
				'keys'  => [ Keys::SMILEPAY_SHIPPING_TRACK_NO ],
			],
		];
	}

	public static function field_on( string $field ): bool {
		$defaults = self::field_defaults();
		$default  = $defaults[ $field ] ?? 'no';
		return 'yes' === get_option( self::FIELD_OPTION_PREFIX . $field, $default );
	}

	public static function index_matched_label( \WC_Order $order, string $term ): string {
		$term = mb_strtolower( trim( $term ) );
		$on   = self::query_fields();
		foreach ( self::index_pairs( $order ) as $pair ) {
			if ( ! in_array( $pair['field'], $on, true ) ) {
				continue;
			}
			$val = mb_strtolower( $pair['num'] );
			if ( $val === $term || 0 === mb_strpos( $val, $term ) ) {
				return self::field_label( $pair['field'] );
			}
		}
		return '';
	}

	// 索引只存 field 不存 slug，所以另給 field 的標籤。
	public static function field_labels(): array {
		return [
			'invoice'  => __( 'Invoice number', 'moksa-for-woocommerce' ),
			'shipping' => __( 'Tracking number', 'moksa-for-woocommerce' ),
			'payment'  => __( 'Payment transaction ID', 'moksa-for-woocommerce' ),
			'ubn'      => __( 'Tax ID', 'moksa-for-woocommerce' ),
			'atm'      => __( 'ATM virtual account', 'moksa-for-woocommerce' ),
			'cvs'      => __( 'Convenience store payment code', 'moksa-for-woocommerce' ),
			'card'     => __( 'Last four card digits', 'moksa-for-woocommerce' ),
			'tcat'     => __( 'T-Cat tracking number', 'moksa-for-woocommerce' ),
		];
	}

	public static function field_label( string $field ): string {
		return self::field_labels()[ $field ] ?? '';
	}

	// 不看模組啟用：停用某金流模組後仍可查到舊單的號碼。
	public static function query_fields(): array {
		$out = [];
		foreach ( array_keys( self::field_defaults() ) as $field ) {
			if ( self::field_on( $field ) ) {
				$out[] = $field;
			}
		}
		return $out;
	}

	// 索引全部號碼類型，開關在查詢時才看，之後開啟某類型不必重建索引。
	public static function index_pairs( \WC_Order $order ): array {
		$seen = [];
		$out  = [];
		foreach ( self::groups() as $group ) {
			$field = $group['field'];
			foreach ( $group['keys'] as $key ) {
				$value = trim( (string) $order->get_meta( $key ) );
				if ( '' === $value ) {
					continue;
				}
				$value = mb_substr( $value, 0, 64 );
				$dedup = $field . "\0" . mb_strtolower( $value );
				if ( isset( $seen[ $dedup ] ) ) {
					continue;
				}
				$seen[ $dedup ] = true;
				$out[]          = [
					'field' => $field,
					'num'   => $value,
				];
			}
		}
		return $out;
	}

	private static function group_active( array $group ): bool {
		return self::field_on( $group['field'] )
			&& 'yes' === get_option( sprintf( 'moksafowo_%s_enabled', $group['slug'] ), 'no' );
	}

	public static function enabled_keys(): array {
		$keys = [];
		foreach ( self::groups() as $group ) {
			if ( self::group_active( $group ) ) {
				array_push( $keys, ...$group['keys'] );
			}
		}
		return array_values( array_unique( $keys ) );
	}

	public static function add( $keys ): array {
		$keys = is_array( $keys ) ? $keys : [];
		return array_merge( $keys, self::enabled_keys() );
	}

	public static function matched_label( \WC_Order $order, string $term ): string {
		$term = mb_strtolower( $term );
		foreach ( self::groups() as $group ) {
			if ( ! self::group_active( $group ) ) {
				continue;
			}
			foreach ( $group['keys'] as $key ) {
				$value = (string) $order->get_meta( $key );
				if ( '' !== $value && false !== mb_strpos( mb_strtolower( $value ), $term ) ) {
					return $group['label'];
				}
			}
		}
		return '';
	}

	// 明細顯示用，不受搜尋開關影響。
	public static function field_value( \WC_Order $order, string $field ): string {
		foreach ( self::groups() as $group ) {
			if ( $group['field'] !== $field ) {
				continue;
			}
			foreach ( $group['keys'] as $key ) {
				$value = trim( (string) $order->get_meta( $key ) );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}
		return '';
	}
}
