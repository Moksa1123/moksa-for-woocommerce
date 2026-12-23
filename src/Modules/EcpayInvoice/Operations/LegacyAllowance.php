<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayInvoice\Operations;

use Moksafowo\Modules\EcpayInvoice\Api\Helper;
use Moksafowo\Modules\Shared\Caps;
use Moksafowo\Modules\Shared\Compat\LegacyOrderData;
use Moksafowo\Modules\Shared\FreshOrder;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Refund\Guard;

defined( 'ABSPATH' ) || exit;

/** 對舊外掛開的發票開折讓。用 Moksa 綠界發票設定的帳號送出，紀錄存在自己的 meta，不改舊外掛資料。 */
final class LegacyAllowance {

	public const AJAX_ISSUE = 'moksafowo_ecpay_legacy_invoice_allowance';
	public const AJAX_VOID  = 'moksafowo_ecpay_legacy_allowance_void';

	public const AJAX_RESOLVE = 'moksafowo_ecpay_legacy_allowance_resolve';

	public static function init(): void {
		add_action( 'wp_ajax_' . self::AJAX_ISSUE, [ __CLASS__, 'ajax_issue' ] );
		add_action( 'wp_ajax_' . self::AJAX_VOID, [ __CLASS__, 'ajax_void' ] );
		add_action( 'wp_ajax_' . self::AJAX_RESOLVE, [ __CLASS__, 'ajax_resolve' ] );
	}

	/** @return array<int, array{no: string, amount: int, voided: bool}> */
	public static function allowances( \WC_Order $order ): array {
		$list = $order->get_meta( Keys::LEGACY_INVOICE_ALLOWANCES );
		return is_array( $list ) ? array_values( $list ) : [];
	}

	public static function open_total( \WC_Order $order ): int {
		$sum = 0;
		foreach ( self::allowances( $order ) as $row ) {
			if ( empty( $row['voided'] ) ) {
				$sum += (int) ( $row['amount'] ?? 0 );
			}
		}
		return $sum;
	}

	public static function ajax_issue(): void {
		check_ajax_referer( self::AJAX_ISSUE, 'nonce' );
		$order = self::ajax_order( isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0, Caps::INVOICE_ALLOWANCE );
		// 只收純數字，「1,000」「-300」之類一律退回。
		$raw    = isset( $_POST['amount'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : '';
		$amount = ctype_digit( $raw ) ? (int) $raw : 0;
		$result = self::locked( $order->get_id(), static fn( \WC_Order $fresh ) => self::run( $fresh, $amount ) );
		$result['ok'] ? wp_send_json_success( $result ) : wp_send_json_error( $result );
	}

	public static function ajax_void(): void {
		check_ajax_referer( self::AJAX_VOID, 'nonce' );
		$order  = self::ajax_order( isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0, Caps::INVOICE_VOID );
		$no     = isset( $_POST['allowance_no'] ) ? sanitize_text_field( wp_unslash( $_POST['allowance_no'] ) ) : '';
		$result = self::locked( $order->get_id(), static fn( \WC_Order $fresh ) => self::void( $fresh, $no ) );
		$result['ok'] ? wp_send_json_success( $result ) : wp_send_json_error( $result );
	}

	public static function ajax_resolve(): void {
		check_ajax_referer( self::AJAX_RESOLVE, 'nonce' );
		$fields = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$order  = self::ajax_order( absint( $fields['order_id'] ?? 0 ), Caps::INVOICE_ALLOWANCE );
		$result = PendingAllowance::resolve( $order, 'legacy', (string) ( $fields['outcome'] ?? '' ), (string) ( $fields['allowance_ref'] ?? '' ), (string) ( $fields['issued_no'] ?? '' ) );
		$result['ok'] ? wp_send_json_success( $result ) : wp_send_json_error( $result );
	}

	private static function ajax_order( int $order_id, string $cap ): \WC_Order {
		if ( ! Caps::user_can( $cap ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ], 403 );
		}
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( [ 'message' => __( 'The order could not be found.', 'moksa-for-woocommerce' ) ], 404 );
		}
		return $order;
	}

	/**
	 * 同一張單的發票動作一次只跑一個；拿到鎖之後才重讀訂單。
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function locked( int $order_id, callable $action ): array {
		if ( ! Guard::lock( $order_id, 'invoice' ) ) {
			return [
				'ok'      => false,
				'message' => __( 'Another invoice action is running on this order. Please try again in a moment.', 'moksa-for-woocommerce' ),
			];
		}
		try {
			FreshOrder::forget( $order_id );
			$fresh = wc_get_order( $order_id );
			if ( ! $fresh instanceof \WC_Order ) {
				return [
					'ok'      => false,
					'message' => __( 'The order could not be found.', 'moksa-for-woocommerce' ),
				];
			}
			return $action( $fresh );
		} finally {
			Guard::unlock( $order_id, 'invoice' );
		}
	}

	/** @return array{ok: bool, message: string, allowance_no?: string} */
	public static function run( \WC_Order $order, int $amount ): array {
		$legacy = LegacyOrderData::invoice( $order );
		if ( null === $legacy || ! LegacyOrderData::ecpay_actionable( $legacy ) ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no ECPay invoice from an earlier plugin that can take an allowance here.', 'moksa-for-woocommerce' ),
			];
		}
		$pending = PendingAllowance::blocked( $order, 'legacy' );
		if ( null !== $pending ) {
			return $pending;
		}
		$left = (int) round( (float) $order->get_total() ) - self::open_total( $order );
		if ( $amount <= 0 || $amount > $left ) {
			return [
				'ok'      => false,
				/* translators: %d: amount still available for allowances */
				'message' => sprintf( __( 'Enter an allowance amount between 1 and %d.', 'moksa-for-woocommerce' ), max( 0, $left ) ),
			];
		}
		$date = LegacyInvoiceDate::resolve( $order, $legacy );
		if ( '' === $date ) {
			return [
				'ok'      => false,
				'message' => __( 'The issue date of this invoice could not be found, and ECPay needs it. Handle this invoice in the ECPay dashboard instead.', 'moksa-for-woocommerce' ),
			];
		}

		PendingAllowance::begin( $order, 'legacy', $amount, 0 );
		$result = Helper::post(
			'/B2CInvoice/Allowance',
			[
				'MerchantID'      => Helper::merchant_id(),
				'InvoiceNo'       => $legacy['number'],
				'InvoiceDate'     => $date,
				'AllowanceNotify' => '' !== (string) $order->get_billing_email() ? 'E' : 'N',
				'CustomerName'    => trim( $order->get_billing_last_name() . $order->get_billing_first_name() ),
				'NotifyMail'      => $order->get_billing_email(),
				'AllowanceAmount' => $amount,
				'Items'           => [
					[
						'ItemSeq'     => 1,
						'ItemName'    => __( 'Refund', 'moksa-for-woocommerce' ),
						'ItemCount'   => 1,
						'ItemWord'    => '式',
						'ItemPrice'   => $amount,
						'ItemTaxType' => '1',
						'ItemAmount'  => $amount,
					],
				],
			]
		);
		// 成功卻沒回折讓單號，之後無法作廢，也請店家查單號補上。
		if ( PendingAllowance::is_unclear( $result ) || ( $result['ok'] && empty( $result['data']['IA_Allow_No'] ) ) ) {
			return PendingAllowance::hold( $order, 'legacy' );
		}
		PendingAllowance::clear( $order, 'legacy' );
		if ( ! $result['ok'] ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: invoice number, 2: plugin name, 3: error message */
					__( 'The allowance on invoice %1$s from the %2$s failed: %3$s', 'moksa-for-woocommerce' ),
					$legacy['number'],
					$legacy['source'],
					$result['message']
				)
			);
			$order->save();
			return [
				'ok'      => false,
				'message' => (string) $result['message'],
			];
		}

		$no = sanitize_text_field( (string) ( $result['data']['IA_Allow_No'] ?? '' ) );
		self::remember( $order, $no, $amount );
		$order->add_order_note(
			sprintf(
				/* translators: 1: allowance number, 2: amount, 3: invoice number */
				__( 'ECPay allowance %1$s was issued for %2$d on invoice %3$s', 'moksa-for-woocommerce' ),
				$no,
				$amount,
				$legacy['number']
			)
		);
		$order->save();
		return [
			'ok'           => true,
			'message'      => (string) $result['message'],
			'allowance_no' => $no,
		];
	}

	/** 把已成立的折讓記進清單，由呼叫端存檔。 */
	public static function remember( \WC_Order $order, string $allowance_no, int $amount ): void {
		$list   = self::allowances( $order );
		$list[] = [
			'no'     => $allowance_no,
			'amount' => $amount,
			'voided' => false,
		];
		$order->update_meta_data( Keys::LEGACY_INVOICE_ALLOWANCES, $list );
	}

	/** @return array{ok: bool, message: string} */
	public static function void( \WC_Order $order, string $allowance_no ): array {
		$legacy = LegacyOrderData::invoice( $order );
		$found  = false;
		foreach ( self::allowances( $order ) as $row ) {
			$found = $found || ( (string) ( $row['no'] ?? '' ) === $allowance_no && empty( $row['voided'] ) );
		}
		// 外部標記的號碼不是真的字軌，不能拿去打綠界。
		if ( null === $legacy || ! LegacyOrderData::ecpay_actionable( $legacy ) || '' === $allowance_no || ! $found ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no allowance to void.', 'moksa-for-woocommerce' ),
			];
		}
		$result = Helper::post(
			'/B2CInvoice/AllowanceInvalid',
			[
				'MerchantID'  => Helper::merchant_id(),
				'InvoiceNo'   => $legacy['number'],
				'AllowanceNo' => $allowance_no,
				'Reason'      => 'void',
			]
		);
		if ( ! $result['ok'] ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: allowance number, 2: error message */
					__( 'ECPay allowance %1$s could not be voided: %2$s', 'moksa-for-woocommerce' ),
					$allowance_no,
					$result['message']
				)
			);
			return [
				'ok'      => false,
				'message' => (string) $result['message'],
			];
		}
		$list = self::allowances( $order );
		foreach ( $list as &$row ) {
			if ( (string) ( $row['no'] ?? '' ) === $allowance_no ) {
				$row['voided'] = true;
			}
		}
		unset( $row );
		$order->update_meta_data( Keys::LEGACY_INVOICE_ALLOWANCES, $list );
		$order->add_order_note(
			sprintf(
				/* translators: %s: allowance number */
				__( 'ECPay allowance %s was voided', 'moksa-for-woocommerce' ),
				$allowance_no
			)
		);
		$order->save();
		return [
			'ok'      => true,
			'message' => (string) $result['message'],
		];
	}
}
