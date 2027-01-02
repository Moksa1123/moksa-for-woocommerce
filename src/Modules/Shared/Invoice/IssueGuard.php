<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Modules\Payuni\Api\PaymentInvoice;
use Moksafowo\Modules\Shared\FreshOrder;
use Moksafowo\Modules\Shared\Lock;

defined( 'ABSPATH' ) || exit;

// 各家開立程式只看得到自家號碼，多個入口可能同時開同一張單，所以在這一層上鎖並重讀。
final class IssueGuard {

	// 比各家開立 API 的逾時長，程式中斷時也會自己失效。
	private const LOCK_TIMEOUT = 120;

	// 擋下時回 [ 'ok' => false, 'blocked' => true, 'message' => … ]。
	public static function run( \WC_Order $order, string $provider, callable $issue ): array {
		$lock = self::lock_name( $order->get_id() );
		if ( ! Lock::acquire_wait( $lock, self::LOCK_TIMEOUT, 40, 250 ) ) {
			return [
				'ok'      => false,
				'message' => __( 'Another invoice request for this order is still running. Please try again in a moment.', 'moksa-for-woocommerce' ),
			];
		}
		try {
			$current = self::fresh( $order );
			$blocked = self::blocked_message( $current, $provider );
			if ( null !== $blocked ) {
				PaymentInvoice::note_waiting( $current, $blocked );
				return [
					'ok'      => false,
					'blocked' => true,
					'message' => $blocked,
				];
			}
			$earlier = PendingIssue::check( $current, $provider );
			if ( null !== $earlier ) {
				$order->read_meta_data( true );
				return $earlier;
			}
			// 用重讀的物件開：上一個開立可能已存了自訂編號等欄位，沿用它才不會換新編號重開。
			$result = (array) $issue( $current );
			// 呼叫端的物件跟著重讀，之後再存檔才不會寫回開立前的舊值。
			$order->read_meta_data( true );
			return $result;
		} finally {
			Lock::release( $lock );
		}
	}

	public static function blocked_message( \WC_Order $order, string $provider ): ?string {
		foreach ( InvoiceNumber::valid( $order ) as $row ) {
			if ( $row['provider'] === $provider ) {
				return __( 'This order already has an invoice.', 'moksa-for-woocommerce' );
			}
			return sprintf(
				/* translators: 1: invoice number, 2: e-invoice service name, 3: e-invoice service name */
				__( 'This order already has a valid invoice %1$s from %2$s, so no invoice was issued through %3$s. If the invoice should come from another service, void that one first.', 'moksa-for-woocommerce' ),
				$row['number'],
				$row['label'],
				InvoiceNumber::label( $provider )
			);
		}
		return PaymentInvoice::pending( $order ) ? PaymentInvoice::waiting_message( $order, $provider ) : null;
	}

	public static function lock_name( int $order_id ): string {
		return 'moksafowo_invoice_issue_' . $order_id;
	}

	public static function lock_timeout(): int {
		return self::LOCK_TIMEOUT;
	}

	/** 直接從資料庫重讀訂單。 */
	public static function fresh( \WC_Order $order ): \WC_Order {
		return FreshOrder::get( $order );
	}

	private function __construct() {}
}
