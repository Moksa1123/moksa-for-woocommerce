<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Modules\AmegoInvoice\Operations\AllowanceInvalid as AmegoAllowances;
use Moksafowo\Modules\EcpayInvoice\Operations\AllowanceInvalid as EcpayAllowances;
use Moksafowo\Modules\EcpayInvoice\Operations\LegacyAllowance;
use Moksafowo\Modules\EzpayInvoice\Operations\Allowance as EzpayAllowance;
use Moksafowo\Modules\SmilepayInvoice\Operations\AllowanceInvalid as SmilepayAllowances;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

// 折讓不可逆：所有入口（後台按鈕、AI 確認、退款連動）都經過這裡，鎖住訂單後重讀，確認累計不超過可折讓金額。
// 這裡不檢查權限，呼叫端要先確認使用者有折讓權限（Caps::INVOICE_ALLOWANCE）。
final class AllowanceGuard {

	/**
	 * $allowance 收（訂單, 金額, 退款 ID），回各家 Allowance::run 的結果陣列。
	 * $refund_id 是退款連動自己那筆退款，計算時不把它當成「還在排隊的折讓」。
	 *
	 * @param \WC_Order $order     訂單。
	 * @param string    $provider  發票服務代號。
	 * @param int       $amount    折讓金額。
	 * @param callable  $allowance 開折讓的程式。
	 * @param int       $refund_id 退款連動的退款 ID；手動入口給 0。
	 */
	public static function run( \WC_Order $order, string $provider, int $amount, callable $allowance, int $refund_id = 0 ): array {
		if ( $amount <= 0 ) {
			return [
				'ok'      => false,
				'message' => __( 'Please provide an allowance amount greater than 0.', 'moksa-for-woocommerce' ),
			];
		}
		$result = InvoiceLock::with(
			$order->get_id(),
			static function () use ( $order, $provider, $amount, $allowance, $refund_id ): array {
				$current = IssueGuard::fresh( $order );
				if ( ! self::has_valid_invoice( $current, $provider ) ) {
					return [
						'ok'      => false,
						'blocked' => true,
						'message' => __( 'This order has no valid invoice to raise an allowance against.', 'moksa-for-woocommerce' ),
					];
				}
				// 前一張結果不明時不送新的，避免同一筆金額開兩張。
				$pending = PendingAllowance::blocked( $current, $provider );
				if ( null !== $pending ) {
					return $pending;
				}
				$left = self::remaining( $current, $provider, $refund_id );
				if ( $amount > $left ) {
					return [
						'ok'      => false,
						'blocked' => true,
						'message' => self::over_message( $amount, $left ),
					];
				}
				$done = (array) $allowance( $current, $amount, $refund_id );
				$order->read_meta_data( true );
				return $done;
			}
		);
		if ( null === $result ) {
			return [
				'ok'      => false,
				'message' => InvoiceLock::busy_message(),
			];
		}
		return $result;
	}

	/** 店家在訂單頁手動開：同一張訂單、同一個金額，一分鐘內只送一次，連按或重送不會開兩張。 */
	public static function run_manual( \WC_Order $order, string $provider, int $amount, callable $allowance ): array {
		$lock = 'moksafowo_allowance_' . $order->get_id() . '_' . $amount;
		if ( ! \Moksafowo\Modules\Shared\Lock::acquire( $lock, MINUTE_IN_SECONDS ) ) {
			return [
				'ok'      => false,
				'message' => __( 'An allowance for the same amount was just sent for this order. Reload the page and check the allowance list. If you need another one, wait a minute and try again.', 'moksa-for-woocommerce' ),
			];
		}
		$result = self::run( $order, $provider, $amount, $allowance );
		if ( empty( $result['ok'] ) ) {
			\Moksafowo\Modules\Shared\Lock::release( $lock );
		}
		return $result;
	}

	// 可折讓金額＝訂單總額（取整數元）− 已成立的折讓 − 其他退款還在排隊的折讓。
	public static function remaining( \WC_Order $order, string $provider, int $refund_id = 0 ): int {
		$total = (int) round( (float) $order->get_total() );
		return max( 0, $total - self::allowed_so_far( $order, $provider ) - self::queued( $order, $refund_id ) );
	}

	/**
	 * 已成立的折讓累計：
	 * 綠界、Amego 加總折讓清單裡沒作廢的（只存最後一筆的舊訂單以那筆補上）；
	 * ezPay 加總折讓清單，沒有清單的舊訂單用最後一筆金額；
	 * 再跟退款連動記下的累計取大的，清單不完整時不會少算。
	 */
	public static function allowed_so_far( \WC_Order $order, string $provider ): int {
		$sum   = (int) $order->get_meta( Keys::REFUND_ALLOWANCE_SUM );
		$total = 0;
		foreach ( self::rows( $order, $provider ) as $row ) {
			if ( is_array( $row ) && empty( $row['voided'] ) ) {
				$total += (int) ( $row['amount'] ?? 0 );
			}
		}
		return max( $sum, $total );
	}

	/** 這個折讓單號是不是已經記在訂單上。 */
	public static function is_recorded( \WC_Order $order, string $provider, string $no ): bool {
		foreach ( self::rows( $order, $provider ) as $row ) {
			if ( is_array( $row ) && 0 === strcasecmp( (string) ( $row['no'] ?? '' ), $no ) ) {
				return true;
			}
		}
		return false;
	}

	private static function rows( \WC_Order $order, string $provider ): array {
		switch ( $provider ) {
			case 'ecpay':
				return EcpayAllowances::allowances( $order );
			case 'amego':
				return AmegoAllowances::allowances( $order );
			case 'smilepay':
				return SmilepayAllowances::allowances( $order );
			case 'ezpay':
				return EzpayAllowance::allowances( $order );
			case 'legacy':
				return LegacyAllowance::allowances( $order );
		}
		return [];
	}

	// 同一張訂單其他退款已排定、還沒開出的折讓金額。
	public static function queued( \WC_Order $order, int $refund_id = 0 ): int {
		$sum = 0;
		foreach ( $order->get_refunds() as $refund ) {
			if ( $refund->get_id() !== $refund_id && 'todo_allowance' === (string) $refund->get_meta( Keys::REFUND_INVOICE_STATE ) ) {
				$sum += (int) $refund->get_meta( Keys::REFUND_INVOICE_REF );
			}
		}
		return $sum;
	}

	public static function over_message( int $amount, int $left ): string {
		return sprintf(
			/* translators: 1: requested allowance amount, 2: amount still available for allowances */
			__( 'The allowance of NT$%1$d is more than the NT$%2$d this invoice can still take. Allowances already issued and refund allowances still waiting to be issued both count. If you have checked that the amount is right, issue the allowance directly in your e-invoice provider\'s dashboard.', 'moksa-for-woocommerce' ),
			$amount,
			$left
		);
	}

	private static function has_valid_invoice( \WC_Order $order, string $provider ): bool {
		foreach ( InvoiceNumber::valid( $order ) as $row ) {
			if ( $provider === $row['provider'] ) {
				return true;
			}
		}
		return false;
	}

	private function __construct() {}
}
