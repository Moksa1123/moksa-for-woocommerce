<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\ShoplinePayments\Api;

use Moksafowo\Modules\Shared\Api\AbstractCredentialHelper;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class Helper extends AbstractCredentialHelper {

	// 沒有公開測試帳號，商家要自己申請沙箱憑證。
	public const BASE_SANDBOX = 'https://api-sandbox.shoplinepayments.com';
	public const BASE_PROD    = 'https://api.shoplinepayments.com';

	public const PATH_SESSION_CREATE = '/api/v1/trade/sessions/create';
	public const PATH_SESSION_QUERY  = '/api/v1/trade/sessions/query';
	public const PATH_REFUND_CREATE  = '/api/v1/trade/refund/create';
	public const PATH_PAYMENT_CREATE = '/api/v1/trade/payment/create';
	public const PATH_PAYMENT_GET    = '/api/v1/trade/payment/get';
	public const PATH_INSTRUMENTS    = '/api/v1/customer/paymentInstrument/query';

	// 官方只提供 CDN，不可打包進外掛。
	public const SDK_URL = 'https://cdn.shoplinepayments.com/sdk/v1/payment-web.js';

	protected static function option_prefix(): string {
		return 'moksafowo_shopline_payments';
	}

	public static function method_label( string $method ): string {
		return [
			'CreditCard'     => __( 'Credit card', 'moksa-for-woocommerce' ),
			'VirtualAccount' => __( 'Virtual account (ATM)', 'moksa-for-woocommerce' ),
			'ApplePay'       => __( 'Apple Pay', 'moksa-for-woocommerce' ),
			'LinePay'        => __( 'LINE Pay', 'moksa-for-woocommerce' ),
			'JKOPay'         => __( 'JKOPAY', 'moksa-for-woocommerce' ),
			'ChaileaseBNPL'  => __( 'Zingala instalments', 'moksa-for-woocommerce' ),
		][ $method ] ?? $method;
	}

	public static function status_label( string $status ): string {
		return [
			'CREATED'        => __( 'Awaiting payment', 'moksa-for-woocommerce' ),
			'PROCESSING'     => __( 'Processing', 'moksa-for-woocommerce' ),
			'SUCCEEDED'      => __( 'Paid', 'moksa-for-woocommerce' ),
			'FAILED'         => __( 'Payment failed', 'moksa-for-woocommerce' ),
			'EXPIRED'        => __( 'Expired', 'moksa-for-woocommerce' ),
			'CANCELLED'      => __( 'Cancelled', 'moksa-for-woocommerce' ),
			'PENDING_REFUND' => __( 'Refund in progress', 'moksa-for-woocommerce' ),
			'REFUNDED'       => __( 'Refunded', 'moksa-for-woocommerce' ),
		][ $status ] ?? $status;
	}

	protected static function log_source(): string {
		return 'shopline-payments';
	}

	public static function is_sandbox(): bool {
		return 'yes' === get_option( 'moksafowo_shopline_payments_sandbox_enabled', 'no' );
	}

	public static function merchant_id(): string {
		if ( self::is_sandbox() ) {
			return (string) get_option( 'moksafowo_shopline_payments_sandbox_merchant_id', '' );
		}
		return (string) get_option( 'moksafowo_shopline_payments_merchant_id', '' );
	}

	public static function api_key(): string {
		if ( self::is_sandbox() ) {
			return (string) get_option( 'moksafowo_shopline_payments_sandbox_api_key', '' );
		}
		return (string) get_option( 'moksafowo_shopline_payments_api_key', '' );
	}

	public static function client_key(): string {
		if ( self::is_sandbox() ) {
			return (string) get_option( 'moksafowo_shopline_payments_sandbox_client_key', '' );
		}
		return (string) get_option( 'moksafowo_shopline_payments_client_key', '' );
	}

	public static function sdk_env(): string {
		return self::is_sandbox() ? 'sandbox' : 'production';
	}

	public static function sign_key(): string {
		if ( self::is_sandbox() ) {
			return (string) get_option( 'moksafowo_shopline_payments_sandbox_sign_key', '' );
		}
		return (string) get_option( 'moksafowo_shopline_payments_sign_key', '' );
	}

	public static function platform_id(): string {
		if ( self::is_sandbox() ) {
			return (string) get_option( 'moksafowo_shopline_payments_sandbox_platform_id', '' );
		}
		return (string) get_option( 'moksafowo_shopline_payments_platform_id', '' );
	}

	public static function allowed_payment_methods(): array {
		$raw = get_option( 'moksafowo_shopline_payments_payment_methods', [] );
		if ( ! is_array( $raw ) ) {
			return [];
		}
		return array_values( array_filter( array_map( 'strval', $raw ), static fn ( string $v ): bool => '' !== $v ) );
	}

	public static function has_credentials(): bool {
		return '' !== self::merchant_id() && '' !== self::api_key();
	}

	public static function base_url(): string {
		return self::is_sandbox() ? self::BASE_SANDBOX : self::BASE_PROD;
	}

	public static function session_create_url(): string {
		return self::base_url() . self::PATH_SESSION_CREATE;
	}

	public static function session_query_url(): string {
		return self::base_url() . self::PATH_SESSION_QUERY;
	}

	public static function payment_create_url(): string {
		return self::base_url() . self::PATH_PAYMENT_CREATE;
	}

	public static function payment_get_url(): string {
		return self::base_url() . self::PATH_PAYMENT_GET;
	}

	public static function instruments_url(): string {
		return self::base_url() . self::PATH_INSTRUMENTS;
	}

	public static function refund_create_url(): string {
		return self::base_url() . self::PATH_REFUND_CREATE;
	}

	public static function request_id(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	public static function idempotent_key( string $seed ): string {
		return substr( hash( 'sha256', $seed ), 0, 32 );
	}

	public static function build_reference_id( int $order_id, bool $retry = false ): string {
		$base = (string) $order_id;
		if ( $retry ) {
			$base .= '-' . time();
		}
		return preg_replace( '/[^A-Za-z0-9_-]/', '', $base ) ?? (string) $order_id;
	}

	/** 送出前先記下編號，通知比回應早到也認得。沒有清單、但送出過的舊訂單不建清單：更早的編號已無從得知，建了會認不得。 */
	public static function remember_reference( \WC_Order $order, string $reference_id ): void {
		$sent = $order->get_meta( Keys::SLP_SENT_REFS );
		if ( ! is_array( $sent ) && '' !== (string) $order->get_meta( Keys::SLP_REFERENCE_ID ) ) {
			return;
		}
		$sent   = is_array( $sent ) ? $sent : [];
		$sent[] = $reference_id;
		$order->update_meta_data( Keys::SLP_SENT_REFS, array_slice( array_values( array_unique( $sent ) ), -20 ) );
		$order->save();
	}

	/** 送退款前先記下編號：連線失敗時 WooCommerce 會刪掉退款單，之後的通知只能靠這份清單認。 */
	public static function remember_refund( \WC_Order $order, string $reference_id ): void {
		$sent   = $order->get_meta( Keys::SLP_REFUND_REFS );
		$sent   = is_array( $sent ) ? $sent : [];
		$sent[] = $reference_id;
		$order->update_meta_data( Keys::SLP_REFUND_REFS, array_slice( array_values( array_unique( $sent ) ), -20 ) );
		$order->save();
	}

	/** 編號是不是這張單送出的退款；清單沒有的，看 R 後面的退款單是不是屬於這張單。 */
	public static function order_sent_refund( \WC_Order $order, string $reference_id ): bool {
		$sent = $order->get_meta( Keys::SLP_REFUND_REFS );
		if ( is_array( $sent ) && in_array( $reference_id, $sent, true ) ) {
			return true;
		}
		if ( ! preg_match( '/^(\d+)-R(\d+)$/', $reference_id, $m ) || (int) $m[1] !== $order->get_id() ) {
			return false;
		}
		$refund = wc_get_order( (int) $m[2] );
		return $refund instanceof \WC_Order_Refund && $refund->get_parent_id() === $order->get_id();
	}

	public static function order_sent_reference( \WC_Order $order, string $reference_id ): bool {
		$sent = $order->get_meta( Keys::SLP_SENT_REFS );
		return '' !== $reference_id
			&& ( $reference_id === (string) $order->get_meta( Keys::SLP_REFERENCE_ID ) || ( is_array( $sent ) && in_array( $reference_id, $sent, true ) ) );
	}

	public static function parse_order_id( string $reference_id ): ?int {
		if ( ! preg_match( '/^(\d+)/', $reference_id, $m ) ) {
			return null;
		}
		$id = (int) $m[1];
		return $id > 0 ? $id : null;
	}
}
