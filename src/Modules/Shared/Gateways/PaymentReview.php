<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Payuni\Api\PaymentInvoice;
use Moksafowo\Modules\Shared\Invoice\InvoiceNumber;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Modules\Shared\Lock;

defined( 'ABSPATH' ) || exit;

/** 需要店家處理的訂單：付款沒能記上、可能重複付款、發票沒能自動作廢、漏開或多開。在後台列出來，訂單狀態不動。 */
final class PaymentReview {

	public const OPTION = 'moksafowo_payment_review_orders';

	private const ACTION = 'moksafowo_payment_reviewed';
	private const CAP    = 'edit_shop_orders';
	private const LOCK   = 'moksafowo_payment_review';
	private const SHOWN  = 10;

	private const UNRECORDED = 'unrecorded';
	private const DUPLICATE  = 'duplicate';
	private const UNVOIDED   = 'unvoided';
	private const UNINVOICED = 'uninvoiced';
	private const EXTRA      = 'extra_invoice';
	private const LEGACY     = 'legacy_buyer';
	private const REASONS    = [ self::UNRECORDED, self::DUPLICATE, self::UNVOIDED, self::UNINVOICED, self::EXTRA, self::LEGACY ];

	public static function init(): void {
		add_action( 'admin_notices', [ self::class, 'render' ] );
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
	}

	/** 付款成功但沒能記到訂單上：寫備註並列入核對。 */
	public static function add( \WC_Order $order, string $transaction_id ): void {
		$id = $order->get_id();
		if ( ! self::mark( $id, self::UNRECORDED, $transaction_id ) ) {
			return;
		}
		Logger::warning(
			'payment-callback',
			'payment notice could not be recorded — needs review',
			[
				'order_id'       => $id,
				'transaction_id' => $transaction_id,
			]
		);
		$order->add_order_note(
			sprintf(
				/* translators: %s: transaction ID */
				__( 'The customer may have paid: the payment provider reported a successful payment (transaction %s), but it could not be recorded on this order. The order was not changed. Check the payment in the provider dashboard.', 'moksa-for-woocommerce' ),
				'' !== $transaction_id ? $transaction_id : '—'
			)
		);
	}

	/** 可能重複付款：備註和信由呼叫端處理，這裡只列入核對。 */
	public static function add_duplicate( \WC_Order $order, string $transaction_id ): void {
		self::mark( $order->get_id(), self::DUPLICATE, $transaction_id );
	}

	/**
	 * 取消的訂單，發票沒能自動作廢：備註由呼叫端寫，這裡只列入核對。
	 *
	 * @param \WC_Order $order      訂單。
	 * @param string    $invoice_no 發票號碼。
	 * @param string    $error      發票服務回的原因；因為訂單一直被佔用而沒作廢的給空字串。
	 */
	public static function add_unvoided( \WC_Order $order, string $invoice_no, string $error = '' ): void {
		if ( '' !== self::unvoided_provider( $order, $invoice_no ) ) {
			self::mark( $order->get_id(), self::UNVOIDED, $invoice_no . "\n" . $error );
		}
	}

	/** 已付款，PAYUNi 沒開成發票，也沒有別的發票；$failed 是 PAYUNi 回開立失敗，否則是一直沒收到結果。 */
	public static function add_uninvoiced( \WC_Order $order, bool $failed ): void {
		self::mark( $order->get_id(), self::UNINVOICED, $failed ? 'failed' : 'silent' );
	}

	/** PAYUNi 開立後，這張訂單有不只一張有效發票（同是 PAYUNi 或別家開的）。 */
	public static function add_extra_invoice( \WC_Order $order ): void {
		self::mark( $order->get_id(), self::EXTRA, implode( ', ', PaymentInvoice::duplicates( $order ) ) );
	}

	/**
	 * 買受人資料只有舊外掛記得，沒有自動開票：備註由呼叫端寫，這裡只列入核對。
	 *
	 * @return bool 是不是第一次列入。
	 */
	public static function add_legacy_buyer( \WC_Order $order ): bool {
		return self::mark( $order->get_id(), self::LEGACY, 'skipped' );
	}

	private static function needs_legacy_invoice( \WC_Order $order ): bool {
		return ! $order->has_status( [ 'cancelled', 'refunded', 'failed' ] ) && [] === InvoiceNumber::valid( $order );
	}

	/** 訂單還是取消、退款或失敗，而且這張發票還有效時，回它的發票服務；不用再處理就回空字串。 */
	private static function unvoided_provider( \WC_Order $order, string $invoice_no ): string {
		if ( $order->has_status( [ 'cancelled', 'refunded', 'failed' ] ) ) {
			foreach ( InvoiceNumber::valid( $order ) as $row ) {
				if ( $row['number'] === $invoice_no ) {
					return $row['provider'];
				}
			}
		}
		return '';
	}

	/** 發票沒作廢的說明；$value 是「發票號碼、換行、原因」。 */
	private static function unvoided_text( \WC_Order $order, string $value ): string {
		[ $number, $error ] = array_pad( explode( "\n", $value, 2 ), 2, '' );
		if ( PendingAllowance::get( $order, self::unvoided_provider( $order, $number ) ) ) {
			/* translators: %s: invoice number */
			return sprintf( __( 'The order was cancelled or refunded, but invoice %s was not voided because one of its allowances is waiting to be confirmed. Confirm the allowance on the order page first.', 'moksa-for-woocommerce' ), $number );
		}
		if ( '' !== $error ) {
			/* translators: 1: invoice number, 2: error message from the e-invoice service */
			return sprintf( __( 'The order was cancelled or refunded, but invoice %1$s could not be voided: %2$s', 'moksa-for-woocommerce' ), $number, $error );
		}
		/* translators: %s: invoice number */
		return sprintf( __( 'The order was cancelled or refunded, but invoice %s was not voided. Void it on the order page.', 'moksa-for-woocommerce' ), $number );
	}

	/** @return bool 這一筆是不是第一次列入。 */
	private static function mark( int $id, string $reason, string $transaction_id ): bool {
		$new = false;
		self::change(
			static function ( array $rows ) use ( $id, $reason, $transaction_id, &$new ): array {
				$new = ( $rows[ $id ][ $reason ] ?? null ) !== $transaction_id;

				$rows[ $id ][ $reason ] = $transaction_id;
				return $rows;
			}
		);
		return $new;
	}

	public static function render(): void {
		$rows = self::rows();
		if ( ! $rows || ! current_user_can( self::CAP ) ) {
			return;
		}
		$items = '';
		$shown = 0;
		$done  = [];
		foreach ( array_reverse( $rows, true ) as $id => $reasons ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				$done[ $id ] = self::REASONS;
				continue;
			}
			// 後來已記成付款的就不用再核對；重複付款要店家自己確認。
			if ( isset( $reasons[ self::UNRECORDED ] ) && $order->get_date_paid() ) {
				$done[ $id ][] = self::UNRECORDED;
				unset( $reasons[ self::UNRECORDED ] );
			}
			if ( isset( $reasons[ self::UNVOIDED ] ) && '' === self::unvoided_provider( $order, (string) strtok( $reasons[ self::UNVOIDED ], "\n" ) ) ) {
				$done[ $id ][] = self::UNVOIDED;
				unset( $reasons[ self::UNVOIDED ] );
			}
			if ( isset( $reasons[ self::UNINVOICED ] ) && ! PaymentInvoice::lacks_invoice( $order ) ) {
				$done[ $id ][] = self::UNINVOICED;
				unset( $reasons[ self::UNINVOICED ] );
			}
			if ( isset( $reasons[ self::EXTRA ] ) && ! PaymentInvoice::duplicates( $order ) ) {
				$done[ $id ][] = self::EXTRA;
				unset( $reasons[ self::EXTRA ] );
			}
			if ( isset( $reasons[ self::LEGACY ] ) && ! self::needs_legacy_invoice( $order ) ) {
				$done[ $id ][] = self::LEGACY;
				unset( $reasons[ self::LEGACY ] );
			}
			if ( ! $reasons ) {
				continue;
			}
			$items .= self::item( $order, $reasons );
			++$shown;
			if ( $shown >= self::SHOWN ) {
				break;
			}
		}
		if ( $done ) {
			self::forget( $done );
		}
		if ( '' === $items ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p><ul>%s</ul></div>',
			esc_html__( 'Please check these orders:', 'moksa-for-woocommerce' ),
			wp_kses_post( $items )
		);
	}

	/**
	 * @param \WC_Order            $order   訂單。
	 * @param array<string,string> $reasons 原因 => 交易序號、發票號碼或結果。
	 */
	private static function item( \WC_Order $order, array $reasons ): string {
		$text = [];
		if ( isset( $reasons[ self::UNRECORDED ] ) ) {
			$text[] = __( 'The customer may have paid, but the payment could not be recorded. Check it in the payment provider dashboard.', 'moksa-for-woocommerce' );
		}
		if ( isset( $reasons[ self::DUPLICATE ] ) ) {
			$text[] = __( 'The customer may have paid twice. Check it in the payment provider dashboard.', 'moksa-for-woocommerce' );
		}
		if ( isset( $reasons[ self::UNVOIDED ] ) ) {
			$text[] = self::unvoided_text( $order, $reasons[ self::UNVOIDED ] );
		}
		if ( isset( $reasons[ self::UNINVOICED ] ) ) {
			$text[] = 'failed' === $reasons[ self::UNINVOICED ]
				? __( 'This order is paid but has no invoice: PAYUNi reported that it could not issue one. Issue the invoice on the order page.', 'moksa-for-woocommerce' )
				: __( 'This order is paid but has no invoice: PAYUNi has not sent the result for more than a day. Check the PAYUNi dashboard first, and issue the invoice on the order page only if PAYUNi did not.', 'moksa-for-woocommerce' );
		}
		if ( isset( $reasons[ self::EXTRA ] ) ) {
			$text[] = sprintf(
				/* translators: %s: e-invoice services and invoice numbers */
				__( 'This order has more than one valid invoice: %s. Void the one that is not needed. PAYUNi invoices are voided in the PAYUNi dashboard.', 'moksa-for-woocommerce' ),
				implode( ', ', PaymentInvoice::duplicates( $order ) )
			);
		}
		if ( isset( $reasons[ self::LEGACY ] ) ) {
			$text[] = __( 'The invoice was not issued automatically, because its details were saved by another plugin. See the order notes, then issue the invoice on the order page.', 'moksa-for-woocommerce' );
		}
		$id = $order->get_id();
		return sprintf(
			'<li><a href="%s">#%s</a> %s <a href="%s">%s</a></li>',
			esc_url( $order->get_edit_order_url() ),
			esc_html( $order->get_order_number() ),
			esc_html( implode( ' ', $text ) ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&order_id=' . $id ), self::ACTION . $id ) ),
			esc_html__( 'I have checked it', 'moksa-for-woocommerce' )
		);
	}

	public static function handle(): void {
		$id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		check_admin_referer( self::ACTION . $id );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-for-woocommerce' ), '', [ 'response' => 403 ] );
		}
		self::forget( [ $id => self::REASONS ] );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=wc-orders' ) );
		exit;
	}

	/** @param array<int,string[]> $done 訂單編號 => 不用再核對的原因。 */
	private static function forget( array $done ): void {
		self::change(
			static function ( array $rows ) use ( $done ): array {
				foreach ( $done as $id => $reasons ) {
					$left = array_diff_key( $rows[ $id ] ?? [], array_flip( $reasons ) );
					if ( $left ) {
						$rows[ $id ] = $left;
					} else {
						unset( $rows[ $id ] );
					}
				}
				return $rows;
			}
		);
	}

	/** @return array<int,array<string,string>> 訂單編號 => [ 原因 => 交易序號或發票號碼 ] */
	private static function rows(): array {
		$rows = get_option( self::OPTION, [] );
		return is_array( $rows ) ? array_filter( $rows, 'is_array' ) : [];
	}

	/** 兩個請求同時改清單會互相蓋掉，先鎖再重讀。 */
	private static function change( callable $edit ): void {
		$locked = Lock::acquire_wait( self::LOCK, 10, 50, 100 );
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		update_option( self::OPTION, $edit( self::rows() ), true );
		if ( $locked ) {
			Lock::release( self::LOCK );
		}
	}

	private function __construct() {}
}
