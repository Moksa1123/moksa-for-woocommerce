<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 這張訂單實際開立的發票號碼，不管是哪一家開的。
 */
final class InvoiceNumber {

	/** 發票號碼 meta → 作廢時間 meta。 */
	private const SOURCES = [
		Keys::ECPAY_INVOICE_NUMBER    => Keys::ECPAY_INVOICE_INVALID_AT,
		Keys::EZPAY_INVOICE_NUMBER    => Keys::EZPAY_INVALID_AT,
		Keys::AMEGO_INVOICE_NUMBER    => Keys::AMEGO_INVOICE_INVALID_AT,
		Keys::PAYNOW_INVOICE_NUMBER   => Keys::PAYNOW_INVOICE_INVALID_AT,
		Keys::SMILEPAY_INVOICE_NUMBER => Keys::SMILEPAY_INVOICE_INVALID_AT,
	];

	/** 發票號碼 meta → 寫進 Keys::INVOICE_PROVIDER 的值。 */
	private const PROVIDERS = [
		Keys::ECPAY_INVOICE_NUMBER    => 'ecpay',
		Keys::EZPAY_INVOICE_NUMBER    => 'ezpay',
		Keys::AMEGO_INVOICE_NUMBER    => 'amego',
		Keys::PAYNOW_INVOICE_NUMBER   => 'paynow',
		Keys::SMILEPAY_INVOICE_NUMBER => 'smilepay',
	];

	/**
	 * 這張訂單上所有還有效的發票，依固定順序：本外掛各家、PAYUNi 金流隨付款開立的、
	 * 舊外掛或外部系統（ERP、POS）開的。
	 *
	 * 正常只會有 0 或 1 張；超過 1 張代表重複開立，兩張在財政部都有效，要商家作廢其中一張。
	 *
	 * @return list<array{provider: string, number: string, label: string}>
	 */
	public static function valid( \WC_Order $order ): array {
		$out = [];
		foreach ( self::SOURCES as $number_key => $invalid_key ) {
			$number = (string) $order->get_meta( $number_key );
			if ( '' === $number || in_array( $number, [ 'zero', 'negative' ], true ) ) {
				continue;
			}
			if ( '' === (string) $order->get_meta( $invalid_key ) ) {
				$out[] = [
					'provider' => self::PROVIDERS[ $number_key ],
					'number'   => $number,
					'label'    => self::label( self::PROVIDERS[ $number_key ] ),
				];
			}
		}
		$number = (string) $order->get_meta( Keys::PAYUNI_EINVOICE_NO );
		$status = (string) $order->get_meta( Keys::PAYUNI_EINVOICE_STATUS );
		if ( '' !== $number && '2' !== $status && '5' !== $status ) {
			$out[] = [
				'provider' => 'payuni',
				'number'   => $number,
				'label'    => self::label( 'payuni' ),
			];
		}
		$legacy = \Moksafowo\Modules\Shared\Compat\LegacyOrderData::invoice( $order );
		if ( null !== $legacy ) {
			$out[] = [
				'provider' => 'legacy',
				'number'   => $legacy['number'],
				'label'    => $legacy['source'],
			];
		}
		return $out;
	}

	public static function label( string $provider ): string {
		return match ( $provider ) {
			'ecpay'    => __( 'ECPay', 'moksa-for-woocommerce' ),
			'ezpay'    => __( 'ezPay', 'moksa-for-woocommerce' ),
			'amego'    => __( 'Amego', 'moksa-for-woocommerce' ),
			'paynow'   => __( 'PayNow', 'moksa-for-woocommerce' ),
			'smilepay' => __( 'SmilePay', 'moksa-for-woocommerce' ),
			'payuni'   => __( 'PAYUNi', 'moksa-for-woocommerce' ),
			default    => $provider,
		};
	}

	/**
	 * 有效的優先；商家換過發票商時，作廢的那張只在找不到有效發票時才回傳。
	 *
	 * 有效的不只一張時，取 Keys::INVOICE_PROVIDER 那家：訂單頁、作廢、退款連動處理的都是那張，
	 * 列表、客服、顧客頁面才會跟著顯示同一張。
	 *
	 * @return array{number: string, voided: bool}
	 */
	public static function of( \WC_Order $order ): array {
		$valid = self::valid( $order );
		if ( count( $valid ) > 1 ) {
			$preferred = (string) $order->get_meta( Keys::INVOICE_PROVIDER );
			foreach ( $valid as $row ) {
				if ( $row['provider'] === $preferred ) {
					return [
						'number' => $row['number'],
						'voided' => false,
					];
				}
			}
		}

		$voided = '';
		foreach ( self::SOURCES as $number_key => $invalid_key ) {
			$number = (string) $order->get_meta( $number_key );
			// 0 元／負數訂單不開票，部分服務在號碼欄留 zero／negative 當內部標記。
			if ( '' === $number || in_array( $number, [ 'zero', 'negative' ], true ) ) {
				continue;
			}
			if ( '' === (string) $order->get_meta( $invalid_key ) ) {
				return [
					'number' => $number,
					'voided' => false,
				];
			}
			$voided = '' === $voided ? $number : $voided;
		}

		// PAYUNi 金流隨付款開立的發票：狀態 1 已開立、2 開立失敗、5 已作廢。
		$number = (string) $order->get_meta( Keys::PAYUNI_EINVOICE_NO );
		$status = (string) $order->get_meta( Keys::PAYUNI_EINVOICE_STATUS );
		if ( '' !== $number && '2' !== $status ) {
			if ( '5' !== $status ) {
				return [
					'number' => $number,
					'voided' => false,
				];
			}
			$voided = '' === $voided ? $number : $voided;
		}

		$legacy = \Moksafowo\Modules\Shared\Compat\LegacyOrderData::invoice_record( $order );
		if ( null !== $legacy && ! $legacy['voided'] ) {
			return [
				'number' => $legacy['number'],
				'voided' => false,
			];
		}
		if ( null !== $legacy && '' === $voided ) {
			$voided = $legacy['number'];
		}

		return [
			'number' => $voided,
			'voided' => '' !== $voided,
		];
	}
}
