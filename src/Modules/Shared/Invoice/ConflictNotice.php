<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 訂單頁提示：同一張單有不只一張有效發票時，告訴商家是哪幾張、這一頁處理的是哪一張。
 *
 * 只提示，不作廢：要留哪一張由商家決定。
 */
final class ConflictNotice {

	public static function html( \WC_Order $order ): string {
		$valid = InvoiceNumber::valid( $order );
		if ( count( $valid ) < 2 ) {
			return '';
		}
		$items     = [];
		$preferred = (string) $order->get_meta( Keys::INVOICE_PROVIDER );
		$shown     = '';
		foreach ( $valid as $row ) {
			$items[] = $row['label'] . ' ' . $row['number'];
			// 那家模組關掉時，本頁沒有它的發票卡片，退款也不會走它，就不說「本頁處理的是哪張」。
			if ( $row['provider'] === $preferred && 'yes' === get_option( 'moksafowo_' . $preferred . '_invoice_enabled', 'no' ) ) {
				$shown = $row['label'];
			}
		}

		$out  = '<div class="notice notice-error inline moksafowo-invoice-conflict"><p><strong>';
		$out .= esc_html(
			sprintf(
				/* translators: %s: list of e-invoice services and invoice numbers */
				__( 'This order has more than one valid e-invoice: %s.', 'moksa-for-woocommerce' ),
				implode( __( ', ', 'moksa-for-woocommerce' ), $items )
			)
		);
		$out .= '</strong></p><p>';
		$out .= esc_html__( 'All of them are valid with the tax authority. Keep one and void the others. Nothing is voided automatically.', 'moksa-for-woocommerce' );
		if ( '' !== $shown ) {
			$out .= '</p><p>' . esc_html(
				sprintf(
					/* translators: %s: e-invoice service name */
					__( 'The invoice details, the Void button and refunds on this page work on the %s invoice. To void an invoice from another service, use that service’s dashboard.', 'moksa-for-woocommerce' ),
					$shown
				)
			);
		}
		$out .= '</p></div>';
		return $out;
	}

	private function __construct() {}
}
