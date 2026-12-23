<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayInvoice\Admin;

use Moksafowo\Modules\Shared\Invoice\AbstractAdminMetaBox;
use Moksafowo\Modules\SmilepayInvoice\Operations\Allowance;
use Moksafowo\Modules\SmilepayInvoice\Operations\AllowanceInvalid;
use Moksafowo\Modules\SmilepayInvoice\Operations\Invalid;
use Moksafowo\Modules\SmilepayInvoice\Operations\Issue;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class OrderMetaBox extends AbstractAdminMetaBox {

	protected static function provider_key(): string {
		return 'smilepay';
	}

	protected static function provider_label(): string {
		return __( 'SmilePay', 'moksa-for-woocommerce' );
	}

	protected static function nonce_action(): string {
		return 'moksafowo_smilepay_invoice_admin';
	}

	protected static function ajax_action_prefix(): string {
		return 'moksafowo_smilepay_invoice';
	}

	protected static function invoice_number_meta_key(): string {
		return Keys::SMILEPAY_INVOICE_NUMBER;
	}

	protected static function issued_at_meta_key(): string {
		return Keys::SMILEPAY_INVOICE_DATE;
	}

	protected static function invalid_at_meta_key(): string {
		return Keys::SMILEPAY_INVOICE_INVALID_AT;
	}

	protected static function issue_callable(): callable {
		return [ Issue::class, 'run' ];
	}

	protected static function invalid_callable(): callable {
		return [ Invalid::class, 'run' ];
	}

	protected static function supports_allowance(): bool {
		return true;
	}

	protected static function allowance_callable(): ?callable {
		return [ Allowance::class, 'run' ];
	}

	protected static function allowance_rows( \WC_Order $order ): array {
		return AllowanceInvalid::allowances( $order );
	}

	protected static function allowance_no_meta_key(): string {
		return Keys::SMILEPAY_INVOICE_ALLOWANCE_NO;
	}

	protected static function allowance_amt_meta_key(): string {
		return Keys::SMILEPAY_INVOICE_ALLOWANCE_AMT;
	}

	protected static function extra_card_meta( \WC_Order $order ): array {
		return [
			__( 'Random code', 'moksa-for-woocommerce' ) => (string) $order->get_meta( Keys::SMILEPAY_INVOICE_RANDOM ),
		];
	}
}
