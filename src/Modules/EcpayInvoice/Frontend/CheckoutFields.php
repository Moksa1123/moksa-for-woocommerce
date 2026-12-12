<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayInvoice\Frontend;

use Moksafowo\Modules\EcpayInvoice\Api\Helper;
use Moksafowo\Modules\Shared\Invoice\InvoiceCheckoutFields;
use Moksafowo\Modules\Shared\Invoice\InvoiceFieldConfig;

defined( 'ABSPATH' ) || exit;

final class CheckoutFields {

	public static function init(): void {
		InvoiceCheckoutFields::boot(
			new InvoiceFieldConfig(
				provider_slug: 'ecpay',
				option_prefix: 'moksafowo_ecpay_invoice',
				member_label: __( 'Member carrier', 'moksa-for-woocommerce' ),
				carrier_api_validator: [ self::class, 'validate_carrier_via_api' ],
			)
		);
	}

	/** 向財政部查載具與愛心碼是否存在，免得偽造的載具讓開立失敗、訂單卡住。 */
	public static function validate_carrier_via_api( $data, $errors ): void {
		if ( ! ( $errors instanceof \WP_Error ) ) {
			return;
		}
		if ( 'yes' !== get_option( 'moksafowo_ecpay_invoice_carrier_api_check', 'yes' ) ) {
			return;
		}

		$type        = InvoiceCheckoutFields::field_value( $data, [ 'moksafowo_invoice_type', '_moksafowo/invoice-type', 'moksafowo/invoice-type' ] );
		$carrier     = InvoiceCheckoutFields::field_value( $data, [ 'moksafowo_invoice_carrier_type', '_moksafowo/invoice-carrier-type', 'moksafowo/invoice-carrier-type' ] );
		$carrier_num = InvoiceCheckoutFields::field_value(
			$data,
			[
				'moksafowo_invoice_carrier_num', // Classic 單一欄位
				'_moksafowo/invoice-mobile-barcode',
				'moksafowo/invoice-mobile-barcode',
				'_moksafowo/invoice-cert-code',
				'moksafowo/invoice-cert-code',
			]
		);
		$love_code   = InvoiceCheckoutFields::field_value( $data, [ 'moksafowo_invoice_love_code', '_moksafowo/invoice-love-code', 'moksafowo/invoice-love-code' ] );

		// 只有查回不存在才擋；HTTP、解密錯誤不擋（服務出問題不能擋單）。
		if ( 'b2c_carrier' === $type && 'mobile' === $carrier && '' !== $carrier_num ) {
			$result = Helper::check_barcode( $carrier_num );
			if ( $result['ok'] && ! $result['exists'] ) {
				$errors->add( 'moksafowo_ecpay_invoice_barcode_invalid', $result['message'] );
			}
			// 格式錯誤已在別處擋下。
		}

		if ( 'b2c_donate' === $type && '' !== $love_code ) {
			$result = Helper::check_love_code( $love_code );
			if ( $result['ok'] && ! $result['exists'] ) {
				$errors->add( 'moksafowo_ecpay_invoice_love_code_invalid', $result['message'] );
			}
			if ( ! $result['ok'] && in_array( $result['code'], [ '1020', '1021' ], true ) ) {
				$errors->add( 'moksafowo_ecpay_invoice_love_code_format', $result['message'] );
			}
		}
	}
}
