<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\AmegoInvoice;

use Moksafowo\Modules\Shared\Invoice\PayOnDelivery;
use Moksafowo\Modules\AbstractModule;
use Moksafowo\Modules\AmegoInvoice\Operations\Issue;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	public const ASYNC_ISSUE_HOOK = 'moksafowo_amego_invoice_async_issue';

	public function slug(): string {
		return 'amego_invoice';
	}

	public function label(): string {
		return __( 'Amego e-invoice — B2C and B2B, mobile barcode, Citizen Digital Certificate, member carrier and donation', 'moksa-for-woocommerce' );
	}

	public function category(): string {
		return 'invoice';
	}

	public function name(): string {
		return __( 'Amego e-invoice', 'moksa-for-woocommerce' );
	}

	public function tagline(): string {
		return __( 'B2C, B2B, carriers and donations', 'moksa-for-woocommerce' );
	}

	public function methods(): array {
		return [
			__( 'B2C standard invoice', 'moksa-for-woocommerce' ),
			__( 'B2B triplicate invoice', 'moksa-for-woocommerce' ),
			__( 'Mobile barcode', 'moksa-for-woocommerce' ),
			__( 'Citizen Digital Certificate', 'moksa-for-woocommerce' ),
			__( 'Amego member carrier', 'moksa-for-woocommerce' ),
			__( 'Donation by love code', 'moksa-for-woocommerce' ),
			__( 'Void invoice', 'moksa-for-woocommerce' ),
		];
	}

	public function settings_section(): string {
		return 'amego-invoice';
	}

	public function boot(): void {
		// 結帳欄位：只在會出現結帳、訂單資料或寄信的請求啟動（規則見 RequestScope::checkout_fields()）。
		\Moksafowo\Support\RequestScope::checkout_fields( [ Frontend\CheckoutFields::class, 'init' ] );
		if ( is_admin() ) {
			\Moksafowo\Support\RequestScope::order_screen( [ Admin\OrderMetaBox::class, 'init' ] );
			\Moksafowo\Modules\Shared\Invoice\OrderListColumn::init();
			\Moksafowo\Modules\Shared\Invoice\OrderListColumn::register_manual_issuer( 'amego', 'moksafowo_amego_invoice_issue_when', [ Operations\Issue::class, 'run' ] );
		}

		$when = (string) get_option( 'moksafowo_amego_invoice_issue_when', 'paid' );
		if ( 'paid' === $when ) {
			add_action( 'woocommerce_payment_complete', [ __CLASS__, 'maybe_issue' ], 30 );
			add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'maybe_issue' ], 30 );
			add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'maybe_issue' ], 30 );
		} elseif ( 'completed' === $when ) {
			add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'maybe_issue' ], 30 );
		}

		add_action( self::ASYNC_ISSUE_HOOK, [ __CLASS__, 'async_issue' ], 10, 1 );

		if ( 'auto_cancel' === get_option( 'moksafowo_amego_invoice_auto_cancel', 'manual' ) ) {
			add_action( 'woocommerce_order_status_cancelled', [ Operations\AutoInvalid::class, 'schedule' ] );
			add_action( 'woocommerce_order_status_refunded', [ Operations\AutoInvalid::class, 'schedule' ] );
			add_action( 'woocommerce_order_status_failed', [ Operations\AutoInvalid::class, 'schedule' ] );
		}
		add_action( Operations\AutoInvalid::HOOK, [ Operations\AutoInvalid::class, 'run_scheduled' ], 10, 2 );
		add_action( Operations\Invalid::RETRY_HOOK, [ Operations\Invalid::class, 'retry' ], 10, 4 );
	}

	public static function maybe_issue( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$when = (string) get_option( 'moksafowo_amego_invoice_issue_when', 'paid' );
		if ( PayOnDelivery::should_wait( $order, $when ) ) {
			return;
		}
		// 付款完成模式下，訂單完成只補開取貨付款的訂單。
		if ( 'paid' === $when && 'woocommerce_order_status_completed' === current_action() && ! PayOnDelivery::is_pay_on_delivery( $order ) ) {
			return;
		}
		if ( $order->get_meta( Keys::AMEGO_INVOICE_NUMBER ) ) {
			return;
		}
		$provider          = (string) $order->get_meta( Keys::INVOICE_PROVIDER );
		$other_provider_on = 'yes' === get_option( 'moksafowo_ezpay_invoice_enabled', 'no' )
			|| 'yes' === get_option( 'moksafowo_ecpay_invoice_enabled', 'no' )
			|| 'yes' === get_option( 'moksafowo_smilepay_invoice_enabled', 'no' )
			|| 'yes' === get_option( 'moksafowo_paynow_invoice_enabled', 'no' );

		if ( '' !== $provider && 'amego' !== $provider ) {
			return;
		}
		if ( '' === $provider && $other_provider_on ) {
			return;
		}
		// payment_complete 和 status_processing 都會觸發。
		if ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( self::ASYNC_ISSUE_HOOK, [ $order_id ], 'moksa-for-woocommerce' ) ) {
			return;
		}

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::ASYNC_ISSUE_HOOK, [ $order_id ], 'moksa-for-woocommerce' );
		} else {
			wp_schedule_single_event( time(), self::ASYNC_ISSUE_HOOK, [ $order_id ] );
		}
	}

	public static function async_issue( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( $order->get_meta( Keys::AMEGO_INVOICE_NUMBER ) ) {
			return;
		}
		// 排程執行前訂單可能已取消或退款。
		if ( in_array( $order->get_status(), [ 'cancelled', 'refunded', 'failed' ], true ) ) {
			$order->add_order_note( __( 'The invoice was not issued because the order was cancelled, refunded or failed before it was due.', 'moksa-for-woocommerce' ) );
			$order->save();
			return;
		}
		if ( \Moksafowo\Modules\Shared\Compat\LegacyOrderData::skip_auto_issue( $order ) ) {
			return;
		}
		\Moksafowo\Modules\Shared\Admin\LastError::record( $order, Keys::INVOICE_LAST_ERROR, 'amego', Issue::run( $order ) );
	}
}
