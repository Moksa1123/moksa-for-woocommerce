<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Modules\Shared\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * 各家發票的開立都從這裡進：同一張訂單一次只讓一個開立在跑，開之前重讀訂單，
 * 已經有任何一家的有效發票就不開。
 *
 * 自動開立、後台按鈕、訂單列表、AI／MCP 可能在同一時間對同一張單各開一次，
 * 各家的開立程式只看得到自己那家的號碼，所以要在這一層擋。
 */
final class IssueGuard {

	/** 鎖的殘留上限（秒）：比各家開立 API 的逾時長，程式中斷時也會自己失效。 */
	private const LOCK_TIMEOUT = 120;

	/**
	 * @param \WC_Order $order    訂單。
	 * @param string    $provider 要開立的那家（ecpay、ezpay、amego、paynow、smilepay）。
	 * @param callable  $issue    該家實際開立的程式：收訂單、回結果陣列。
	 * @return array<mixed> 該家開立的結果；擋下時回 [ 'ok' => false, 'blocked' => true, 'message' => … ]。
	 */
	public static function run( \WC_Order $order, string $provider, callable $issue ): array {
		$lock = 'moksafowo_invoice_issue_' . $order->get_id();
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
				return [
					'ok'      => false,
					'blocked' => true,
					'message' => $blocked,
				];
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

	/**
	 * 這張訂單不能再用 $provider 開立的原因；可以開就回 null。
	 */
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
		return null;
	}

	/**
	 * 從資料庫重讀訂單：呼叫端手上的物件可能是另一個請求開立之前讀的。
	 */
	private static function fresh( \WC_Order $order ): \WC_Order {
		$id = $order->get_id();
		clean_post_cache( $id );
		// HPOS 另有訂單列與 meta 的資料快取（WC 設定的「HPOS 資料快取」），要從 data store 清。
		$store = $order->get_data_store();
		if ( is_object( $store ) && method_exists( $store, 'get_current_class_name' ) && method_exists( (string) $store->get_current_class_name(), 'clear_cached_data' ) ) {
			try {
				$store->clear_cached_data( [ $id ] );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) && function_exists( 'wc_get_container' ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$fresh = wc_get_order( $id );
		if ( ! $fresh instanceof \WC_Order ) {
			return $order;
		}
		// meta 另有本請求內的快取，不強制重讀會拿到開立前的舊值。
		$fresh->read_meta_data( true );
		return $fresh;
	}

	private function __construct() {}
}
