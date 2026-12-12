<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

use Moksafowo\Modules\AmegoInvoice\Operations\Allowance as AmegoAllowance;
use Moksafowo\Modules\AmegoInvoice\Operations\Invalid as AmegoInvalid;
use Moksafowo\Modules\AmegoInvoice\Operations\Issue as AmegoIssue;
use Moksafowo\Modules\EcpayInvoice\Operations\Allowance as EcpayAllowance;
use Moksafowo\Modules\EcpayInvoice\Operations\Invalid as EcpayInvalid;
use Moksafowo\Modules\EcpayInvoice\Operations\Issue as EcpayIssue;
use Moksafowo\Modules\EzpayInvoice\Operations\Allowance as EzpayAllowance;
use Moksafowo\Modules\EzpayInvoice\Operations\Invalid as EzpayInvalid;
use Moksafowo\Modules\EzpayInvoice\Operations\Issue as EzpayIssue;
use Moksafowo\Modules\PaynowInvoice\Operations\Invalid as PaynowInvalid;
use Moksafowo\Modules\PaynowInvoice\Operations\Issue as PaynowIssue;
use Moksafowo\Modules\SmilepayInvoice\Operations\Invalid as SmilepayInvalid;
use Moksafowo\Modules\SmilepayInvoice\Operations\Issue as SmilepayIssue;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class InvoiceOps {

	const CAP = 'manage_woocommerce';

	// provider => [ Issue 類, Invalid 類, 發票號 meta key, 顯示名, Allowance 類|null ]
	private static function providers(): array {
		return array(
			'ecpay'    => array( EcpayIssue::class, EcpayInvalid::class, Keys::ECPAY_INVOICE_NUMBER, __( 'ECPay', 'moksa-for-woocommerce' ), EcpayAllowance::class ),
			'ezpay'    => array( EzpayIssue::class, EzpayInvalid::class, Keys::EZPAY_INVOICE_NUMBER, __( 'ezPay', 'moksa-for-woocommerce' ), EzpayAllowance::class ),
			'smilepay' => array( SmilepayIssue::class, SmilepayInvalid::class, Keys::SMILEPAY_INVOICE_NUMBER, __( 'SmilePay', 'moksa-for-woocommerce' ), null ),
			'paynow'   => array( PaynowIssue::class, PaynowInvalid::class, Keys::PAYNOW_INVOICE_NUMBER, __( 'PayNow', 'moksa-for-woocommerce' ), null ),
			'amego'    => array( AmegoIssue::class, AmegoInvalid::class, Keys::AMEGO_INVOICE_NUMBER, __( 'Amego', 'moksa-for-woocommerce' ), AmegoAllowance::class ),
		);
	}

	private static function enabled( string $provider ): bool {
		return 'yes' === get_option( 'moksafowo_' . $provider . '_invoice_enabled', 'no' );
	}

	private static function resolve_provider( \WC_Order $order ): string {
		$map  = self::providers();
		$meta = (string) $order->get_meta( Keys::INVOICE_PROVIDER );
		if ( '' !== $meta && isset( $map[ $meta ] ) && self::enabled( $meta ) ) {
			return $meta;
		}
		foreach ( array( 'ecpay', 'ezpay', 'smilepay', 'paynow', 'amego' ) as $p ) {
			if ( self::enabled( $p ) ) {
				return $p;
			}
		}
		return '';
	}

	// 給退款連動用；沒有啟用的發票模組回空陣列。
	public static function provider_for( \WC_Order $order ): array {
		$slug = self::resolve_provider( $order );
		if ( '' === $slug ) {
			return [];
		}
		$row = self::providers()[ $slug ];
		return [
			'slug'       => $slug,
			'invalid'    => $row[1],
			'number_key' => $row[2],
			'label'      => $row[3],
			'allowance'  => $row[4],
		];
	}

	private static function order_from( $args ): ?\WC_Order {
		$ref   = is_array( $args ) && isset( $args['order'] ) ? (string) $args['order'] : '';
		$id    = absint( preg_replace( '/[^0-9]/', '', $ref ) );
		$order = $id ? wc_get_order( $id ) : false;
		return ( $order && 'shop_order' === $order->get_type() ) ? $order : null;
	}

	private static function type_label( \WC_Order $order ): string {
		return match ( (string) $order->get_meta( Keys::INVOICE_TYPE ) ) {
			'b2b'        => __( 'Company (tax ID)', 'moksa-for-woocommerce' ),
			'b2c_donate' => __( 'Donation', 'moksa-for-woocommerce' ),
			'paper'      => __( 'Paper', 'moksa-for-woocommerce' ),
			default      => __( 'Individual (carrier)', 'moksa-for-woocommerce' ),
		};
	}

	public static function issue_prepare( $args ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$order = self::order_from( $args );
		if ( ! $order ) {
			return new \WP_Error( 'moksafowo_ai_no_order', __( 'The order could not be found.', 'moksa-for-woocommerce' ) );
		}
		$provider = self::resolve_provider( $order );
		if ( '' === $provider ) {
			return new \WP_Error( 'moksafowo_ai_no_invoice_module', __( 'No e-invoice module is enabled.', 'moksa-for-woocommerce' ) );
		}
		$legacy = \Moksafowo\Modules\Shared\Compat\LegacyOrderData::invoice( $order );
		if ( null !== $legacy ) {
			/* translators: 1: invoice number, 2: plugin name */
			return new \WP_Error( 'moksafowo_ai_legacy_invoice', sprintf( __( 'This order already has invoice %1$s, issued by the %2$s. Void it there first if you need a new one.', 'moksa-for-woocommerce' ), $legacy['number'], $legacy['source'] ) );
		}
		// 確認畫面就先說清楚，不要等按下套用才被擋。
		$blocked = \Moksafowo\Modules\Shared\Invoice\IssueGuard::blocked_message( $order, $provider );
		if ( null !== $blocked ) {
			return new \WP_Error( 'moksafowo_ai_invoice_exists', $blocked );
		}
		$map      = self::providers();
		$existing = (string) $order->get_meta( $map[ $provider ][2] );

		$summary = sprintf(
			/* translators: 1: order number, 2: provider name, 3: invoice type */
			__( 'Issue an e-invoice for order #%1$s through %2$s, type %3$s.', 'moksa-for-woocommerce' ),
			$order->get_order_number(),
			$map[ $provider ][3],
			self::type_label( $order )
		);
		if ( '' !== $existing ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: existing invoice number */
				__( '(Note: this order already has invoice number %s. A new one is only issued if that has been voided.)', 'moksa-for-woocommerce' ),
				$existing
			);
		}

		return array(
			'order_id' => $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'provider' => $provider,
			'summary'  => $summary,
		);
	}

	public static function issue_apply( array $params ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$order    = wc_get_order( (int) ( $params['order_id'] ?? 0 ) );
		$provider = (string) ( $params['provider'] ?? '' );
		$map      = self::providers();
		if ( ! $order || ! isset( $map[ $provider ] ) ) {
			return new \WP_Error( 'moksafowo_ai_no_order', __( 'The order or the invoice service could not be found.', 'moksa-for-woocommerce' ) );
		}

		// 確認視窗開著時 ERP 可能才寫入外部已開立標記，送出前再擋一次。
		$legacy = \Moksafowo\Modules\Shared\Compat\LegacyOrderData::invoice( $order );
		if ( null !== $legacy ) {
			/* translators: 1: invoice number, 2: plugin name */
			return new \WP_Error( 'moksafowo_ai_legacy_invoice', sprintf( __( 'This order already has invoice %1$s, issued by the %2$s. Void it there first if you need a new one.', 'moksa-for-woocommerce' ), $legacy['number'], $legacy['source'] ) );
		}
		$result = call_user_func( array( $map[ $provider ][0], 'run' ), $order );
		if ( empty( $result['ok'] ) ) {
			/* translators: %s: error message */
			return new \WP_Error( 'moksafowo_ai_issue_failed', sprintf( __( 'Could not issue: %s', 'moksa-for-woocommerce' ), (string) ( $result['message'] ?? '' ) ) );
		}
		$inv = (string) ( $result['invoice_no'] ?? $order->get_meta( $map[ $provider ][2] ) );
		return sprintf(
			/* translators: 1: order number, 2: invoice number, 3: provider */
			__( '✅ E-invoice %2$s was issued for order #%1$s through %3$s.', 'moksa-for-woocommerce' ),
			$order->get_order_number(),
			$inv,
			$map[ $provider ][3]
		);
	}

	public static function void_prepare( $args ) {
		if ( ! \Moksafowo\Modules\Shared\Caps::user_can( \Moksafowo\Modules\Shared\Caps::INVOICE_VOID ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$order = self::order_from( $args );
		if ( ! $order ) {
			return new \WP_Error( 'moksafowo_ai_no_order', __( 'The order could not be found.', 'moksa-for-woocommerce' ) );
		}
		// 原因由模型提供、會原樣送到發票商並顯示在確認視窗：去掉換行與標籤，限制長度。
		$reason = is_array( $args ) && isset( $args['reason'] ) ? mb_substr( sanitize_text_field( (string) $args['reason'] ), 0, 100 ) : '';
		if ( '' === $reason ) {
			return new \WP_Error( 'moksafowo_ai_no_reason', __( 'Please provide a reason for voiding.', 'moksa-for-woocommerce' ) );
		}

		$map      = self::providers();
		$provider = (string) $order->get_meta( Keys::INVOICE_PROVIDER );
		if ( '' === $provider || ! isset( $map[ $provider ] ) ) {
			return new \WP_Error( 'moksafowo_ai_no_invoice', __( 'This order has no invoice to void.', 'moksa-for-woocommerce' ) );
		}
		$inv = (string) $order->get_meta( $map[ $provider ][2] );
		if ( '' === $inv ) {
			return new \WP_Error( 'moksafowo_ai_no_invoice', __( 'This order has no invoice to void.', 'moksa-for-woocommerce' ) );
		}

		return array(
			'order_id' => $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'provider' => $provider,
			'invoice'  => $inv,
			'reason'   => $reason,
			'summary'  => sprintf(
				/* translators: 1: order number, 2: invoice number, 3: provider, 4: reason */
				__( 'Void e-invoice %2$s on order #%1$s through %3$s. Reason: %4$s.', 'moksa-for-woocommerce' ),
				$order->get_order_number(),
				$inv,
				$map[ $provider ][3],
				$reason
			),
		);
	}

	public static function void_apply( array $params ) {
		if ( ! \Moksafowo\Modules\Shared\Caps::user_can( \Moksafowo\Modules\Shared\Caps::INVOICE_VOID ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$order    = wc_get_order( (int) ( $params['order_id'] ?? 0 ) );
		$provider = (string) ( $params['provider'] ?? '' );
		$reason   = (string) ( $params['reason'] ?? '' );
		$map      = self::providers();
		if ( ! $order || ! isset( $map[ $provider ] ) ) {
			return new \WP_Error( 'moksafowo_ai_no_order', __( 'The order or the invoice service could not be found.', 'moksa-for-woocommerce' ) );
		}

		$result = call_user_func( array( $map[ $provider ][1], 'run' ), $order, $reason );
		if ( empty( $result['ok'] ) ) {
			/* translators: %s: error message */
			return new \WP_Error( 'moksafowo_ai_void_failed', sprintf( __( 'Could not void: %s', 'moksa-for-woocommerce' ), (string) ( $result['message'] ?? '' ) ) );
		}
		return sprintf(
			/* translators: 1: order number, 2: invoice number */
			__( '✅ E-invoice %2$s on order #%1$s was voided.', 'moksa-for-woocommerce' ),
			$order->get_order_number(),
			(string) ( $params['invoice'] ?? '' )
		);
	}

	public static function allowance_prepare( $args ) {
		if ( ! \Moksafowo\Modules\Shared\Caps::user_can( \Moksafowo\Modules\Shared\Caps::INVOICE_ALLOWANCE ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$order = self::order_from( $args );
		if ( ! $order ) {
			return new \WP_Error( 'moksafowo_ai_no_order', __( 'The order could not be found.', 'moksa-for-woocommerce' ) );
		}
		$amount = is_array( $args ) && isset( $args['amount'] ) ? absint( preg_replace( '/[^0-9]/', '', (string) $args['amount'] ) ) : 0;
		if ( $amount <= 0 ) {
			return new \WP_Error( 'moksafowo_ai_bad_amount', __( 'Please provide an allowance amount greater than 0.', 'moksa-for-woocommerce' ) );
		}

		$map      = self::providers();
		$provider = (string) $order->get_meta( Keys::INVOICE_PROVIDER );
		if ( '' === $provider || ! isset( $map[ $provider ] ) ) {
			return new \WP_Error( 'moksafowo_ai_no_invoice', __( 'This order has no invoice.', 'moksa-for-woocommerce' ) );
		}
		if ( null === $map[ $provider ][4] ) {
			/* translators: %s: provider name */
			return new \WP_Error( 'moksafowo_ai_no_allowance', sprintf( __( '%s does not support allowances.', 'moksa-for-woocommerce' ), $map[ $provider ][3] ) );
		}
		$inv = (string) $order->get_meta( $map[ $provider ][2] );
		if ( '' === $inv ) {
			return new \WP_Error( 'moksafowo_ai_no_invoice', __( 'This order has no issued invoice to raise an allowance against.', 'moksa-for-woocommerce' ) );
		}
		$total = (int) round( (float) $order->get_total() );
		if ( $amount > $total ) {
			return new \WP_Error(
				'moksafowo_ai_amount_over',
				sprintf(
					/* translators: 1: amount, 2: order total */
					__( 'The allowance amount %1$d is larger than the order total %2$d.', 'moksa-for-woocommerce' ),
					$amount,
					$total
				)
			);
		}

		return array(
			'order_id' => $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'provider' => $provider,
			'invoice'  => $inv,
			'amount'   => $amount,
			'summary'  => sprintf(
				/* translators: 1: order number, 2: invoice number, 3: amount, 4: provider */
				__( 'Issue an allowance of NT$%3$d against invoice %2$s on order #%1$s through %4$s.', 'moksa-for-woocommerce' ),
				$order->get_order_number(),
				$inv,
				$amount,
				$map[ $provider ][3]
			),
		);
	}

	public static function allowance_apply( array $params ) {
		if ( ! \Moksafowo\Modules\Shared\Caps::user_can( \Moksafowo\Modules\Shared\Caps::INVOICE_ALLOWANCE ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$order    = wc_get_order( (int) ( $params['order_id'] ?? 0 ) );
		$provider = (string) ( $params['provider'] ?? '' );
		$amount   = (int) ( $params['amount'] ?? 0 );
		$map      = self::providers();
		if ( ! $order || ! isset( $map[ $provider ] ) || null === $map[ $provider ][4] || $amount <= 0 ) {
			return new \WP_Error( 'moksafowo_ai_bad_input', __( 'The details are incomplete, so no allowance was issued.', 'moksa-for-woocommerce' ) );
		}

		$result = call_user_func( array( $map[ $provider ][4], 'run' ), $order, $amount );
		if ( empty( $result['ok'] ) ) {
			/* translators: %s: error message */
			return new \WP_Error( 'moksafowo_ai_allowance_failed', sprintf( __( 'Could not issue the allowance: %s', 'moksa-for-woocommerce' ), (string) ( $result['message'] ?? '' ) ) );
		}
		return sprintf(
			/* translators: 1: order number, 2: amount */
			__( '✅ An allowance of NT$%2$d was issued for order #%1$s.', 'moksa-for-woocommerce' ),
			$order->get_order_number(),
			$amount
		);
	}
}
