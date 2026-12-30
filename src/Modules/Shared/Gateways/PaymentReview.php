<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Payuni\Api\PaymentInvoice;
use Moksafowo\Modules\Shared\Invoice\InvoiceNumber;
use Moksafowo\Modules\Shared\Invoice\PendingAllowance;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Modules\Shared\RetryQueue;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Refund\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * 需要店家處理的訂單：付款沒能記上、可能重複付款、發票沒能自動作廢、漏開或多開。在後台列出來，訂單狀態不動。
 *
 * 清單格式：訂單編號 => [ 原因 => 字串 ]。付款沒能記上、可能重複付款的字串一行一筆交易；
 * 付款沒能記上的，交易編號後面接 tab 和 1（列入時訂單已有付款日期）或 0（還沒有），沒有這段的是不知道。
 */
final class PaymentReview {

	public const OPTION     = 'moksafowo_payment_review_orders';
	public const RETRY_HOOK = 'moksafowo_payment_review_retry';

	private const ACTION = 'moksafowo_payment_reviewed';
	private const CAP    = 'edit_shop_orders';
	private const LOCK   = 'moksafowo_payment_review';
	private const SHOWN  = 10;
	/** 拿不到鎖時，每次隔幾分鐘再補。 */
	private const RETRY_DELAYS = [ 1, 5, 15 ];

	private const UNRECORDED = 'unrecorded';
	private const DUPLICATE  = 'duplicate';
	private const UNVOIDED   = 'unvoided';
	private const UNINVOICED = 'uninvoiced';
	private const EXTRA      = 'extra_invoice';
	private const LEGACY     = 'legacy_buyer';
	private const RENEWAL    = 'renewal_invoice';
	private const REASONS    = [ self::UNRECORDED, self::DUPLICATE, self::UNVOIDED, self::UNINVOICED, self::EXTRA, self::LEGACY, self::RENEWAL ];
	/** 同一張單可以有多筆的原因，一行一筆；其他的只留最新的。 */
	private const LISTED = [ self::UNRECORDED, self::DUPLICATE ];

	public static function init(): void {
		add_action( 'admin_notices', [ self::class, 'render' ] );
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
	}

	/** 付款成功但沒能記到訂單上：寫備註並列入核對。 */
	public static function add( \WC_Order $order, string $transaction_id ): void {
		$id = $order->get_id();
		if ( ! self::mark( $id, self::UNRECORDED, $transaction_id . "\t" . ( $order->get_date_paid() ? '1' : '0' ) ) ) {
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

	/**
	 * 續扣沒有請 PAYUNi 開發票，要店家自己開：備註由呼叫端寫，這裡只列入核對。
	 *
	 * @param \WC_Order $order 續扣單。
	 * @param string    $first 首期的發票類別。
	 * @return bool 是不是第一次列入。
	 */
	public static function add_renewal_invoice( \WC_Order $order, string $first ): bool {
		return self::mark( $order->get_id(), self::RENEWAL, $first );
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

	/**
	 * 列入一筆；同一筆交易不重複列。拿不到鎖就改由背景補上。
	 *
	 * @param int    $id     訂單編號。
	 * @param string $reason 原因。
	 * @param string $value  要記的內容。
	 * @return bool 這一筆是不是第一次列入。
	 */
	private static function mark( int $id, string $reason, string $value ): bool {
		$new  = false;
		$edit = static function ( array $rows ) use ( $id, $reason, $value, &$new ): array {
			$added = self::with( $rows[ $id ] ?? [], $reason, $value );
			$new   = ( $rows[ $id ] ?? [] ) !== $added;

			$rows[ $id ] = $added;
			return $rows;
		};
		if ( self::change( $edit ) ) {
			return $new;
		}
		$edit( self::fresh_rows() );
		// 已經排了背景要補的，不算第一次。
		$new = $new && ! RetryQueue::waiting( self::RETRY_HOOK, self::retry_key( $id, $reason, $value ), self::RETRY_DELAYS );
		if ( $new && ! self::later( $id, $reason, $value, 1 ) ) {
			self::change( $edit, 1, true );
		}
		return $new;
	}

	private static function later( int $id, string $reason, string $value, int $attempt ): bool {
		return RetryQueue::next( self::RETRY_HOOK, self::retry_key( $id, $reason, $value ), $attempt, self::RETRY_DELAYS );
	}

	/**
	 * 內容只放補清單用得到的。發票服務回的原因長短不一、可能帶到買受人資料，所以不放，訂單備註已經有。
	 *
	 * @return array{int,string,string}
	 */
	private static function retry_key( int $id, string $reason, string $value ): array {
		return [ $id, $reason, self::UNVOIDED === $reason ? self::first_line( $value ) . "\n" : $value ];
	}

	private static function first_line( string $value ): string {
		return explode( "\n", $value, 2 )[0];
	}

	/** 背景補上當時沒列入的；最後一次還是拿不到鎖就直接寫，免得整筆不見。 */
	public static function retry( $id, $reason = '', $value = '', $attempt = 1 ): void {
		$id     = absint( $id );
		$reason = (string) $reason;
		$value  = (string) $value;
		if ( 0 === $id || ! in_array( $reason, self::REASONS, true ) ) {
			return;
		}
		$edit = static function ( array $rows ) use ( $id, $reason, $value ): array {
			// 只留最新的那幾種，清單上已經有的就比較新。
			if ( in_array( $reason, self::LISTED, true ) || ! isset( $rows[ $id ][ $reason ] ) ) {
				$rows[ $id ] = self::with( $rows[ $id ] ?? [], $reason, $value );
			}
			return $rows;
		};
		if ( ! self::change( $edit ) && ! self::later( $id, $reason, $value, max( 1, (int) $attempt ) + 1 ) ) {
			self::change( $edit, 1, true );
		}
	}

	/**
	 * 一張訂單加上一筆之後的內容。
	 *
	 * @param array<string,string> $reasons 原因 => 內容。
	 * @return array<string,string>
	 */
	private static function with( array $reasons, string $reason, string $value ): array {
		if ( isset( $reasons[ $reason ] ) && in_array( $reason, self::LISTED, true ) ) {
			$lines = self::lines( $reasons[ $reason ] );
			if ( in_array( self::trade( $value ), array_map( [ self::class, 'trade' ], $lines ), true ) ) {
				return $reasons;
			}
			$value = implode( "\n", [ ...$lines, $value ] );
		}
		$reasons[ $reason ] = $value;
		return $reasons;
	}

	/** @return string[] 清單裡同一個原因的每一筆。 */
	private static function lines( string $value ): array {
		return explode( "\n", $value );
	}

	private static function trade( string $line ): string {
		return explode( "\t", $line )[0];
	}

	/**
	 * 這筆後來已經記到訂單上，不用再核對。
	 * 有付款日期不代表付的是這筆：日期可能是前一筆留下的，也可能是後來別筆付清的。
	 */
	private static function is_settled( \WC_Order $order, string $line ): bool {
		if ( ! $order->get_date_paid() ) {
			return false;
		}
		[ $trade, $paid_before ] = array_pad( explode( "\t", $line ), 2, '' );
		// 有的金流在入帳前就寫入交易編號，所以看有沒有入過帳，不看訂單上的編號。
		if ( '' !== $trade && 'yes' !== $order->get_meta( Keys::PAID_AFTER_CANCEL ) && in_array( $trade, (array) TradeLog::booked( $order ), true ) ) {
			return true;
		}
		// 列入時還沒付款，後來店家自己改成已付款；訂單上是別筆交易的，這筆錢還沒有著落。
		return '0' === $paid_before && in_array( (string) $order->get_transaction_id(), [ '', $trade ], true );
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
				$done[ $id ] = array_fill_keys( self::REASONS, null );
				continue;
			}
			// 後來已記成付款的就不用再核對；重複付款要店家自己確認。
			if ( isset( $reasons[ self::UNRECORDED ] ) ) {
				$lines   = self::lines( $reasons[ self::UNRECORDED ] );
				$settled = array_filter( $lines, static fn( string $line ): bool => self::is_settled( $order, $line ) );
				if ( $settled ) {
					$done[ $id ][ self::UNRECORDED ] = $settled;
				}
				// 同一筆也列在重複付款時，只說重複付款。
				$twice = isset( $reasons[ self::DUPLICATE ] ) ? self::lines( $reasons[ self::DUPLICATE ] ) : [];
				$left  = array_diff( array_map( [ self::class, 'trade' ], array_diff( $lines, $settled ) ), $twice );
				unset( $reasons[ self::UNRECORDED ] );
				if ( $left ) {
					$reasons[ self::UNRECORDED ] = implode( "\n", $left );
				}
			}
			if ( isset( $reasons[ self::UNVOIDED ] ) && '' === self::unvoided_provider( $order, self::first_line( $reasons[ self::UNVOIDED ] ) ) ) {
				$done[ $id ][ self::UNVOIDED ] = null;
				unset( $reasons[ self::UNVOIDED ] );
			}
			if ( isset( $reasons[ self::UNINVOICED ] ) && ! PaymentInvoice::lacks_invoice( $order ) ) {
				$done[ $id ][ self::UNINVOICED ] = null;
				unset( $reasons[ self::UNINVOICED ] );
			}
			if ( isset( $reasons[ self::EXTRA ] ) && ! PaymentInvoice::duplicates( $order ) ) {
				$done[ $id ][ self::EXTRA ] = null;
				unset( $reasons[ self::EXTRA ] );
			}
			if ( isset( $reasons[ self::LEGACY ] ) && ! self::needs_legacy_invoice( $order ) ) {
				$done[ $id ][ self::LEGACY ] = null;
				unset( $reasons[ self::LEGACY ] );
			}
			if ( isset( $reasons[ self::RENEWAL ] ) && ! PaymentInvoice::lacks_invoice( $order ) ) {
				$done[ $id ][ self::RENEWAL ] = null;
				unset( $reasons[ self::RENEWAL ] );
			}
			if ( ! $reasons ) {
				continue;
			}
			$items .= self::item( $order, $reasons, self::version( self::without( $rows[ $id ], $done[ $id ] ?? [] ) ) );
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
	 * @param array<string,string> $reasons 原因 => 交易序號（一行一筆）、發票號碼或結果。
	 * @param string               $version 店家看到的是哪一份內容。
	 */
	private static function item( \WC_Order $order, array $reasons, string $version ): string {
		$text = [];
		if ( isset( $reasons[ self::UNRECORDED ] ) ) {
			$text[] = sprintf(
				/* translators: %s: transaction IDs, separated by commas */
				__( 'The customer may have paid, but the payment could not be recorded on this order. Check it in the payment provider dashboard. Transaction: %s.', 'moksa-for-woocommerce' ),
				self::trades_text( $reasons[ self::UNRECORDED ] )
			);
		}
		if ( isset( $reasons[ self::DUPLICATE ] ) ) {
			$text[] = sprintf(
				/* translators: %s: transaction IDs, separated by commas */
				__( 'The customer may have paid more than once. Check it in the payment provider dashboard. Transaction: %s.', 'moksa-for-woocommerce' ),
				self::trades_text( $reasons[ self::DUPLICATE ] )
			);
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
		if ( isset( $reasons[ self::RENEWAL ] ) ) {
			$text[] = PaymentInvoice::renewal_message( $order, $reasons[ self::RENEWAL ] );
		}
		$id = $order->get_id();
		return sprintf(
			'<li><a href="%s">#%s</a> %s <a href="%s">%s</a></li>',
			esc_url( $order->get_edit_order_url() ),
			esc_html( $order->get_order_number() ),
			esc_html( implode( ' ', $text ) ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&order_id=' . $id . '&seen=' . $version ), self::ACTION . $id ) ),
			esc_html__( 'I have checked it', 'moksa-for-woocommerce' )
		);
	}

	private static function trades_text( string $value ): string {
		return implode( ', ', array_map( static fn( string $trade ): string => '' !== $trade ? $trade : '—', self::lines( $value ) ) );
	}

	public static function handle(): void {
		$id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		check_admin_referer( self::ACTION . $id );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-for-woocommerce' ), '', [ 'response' => 403 ] );
		}
		$seen = isset( $_GET['seen'] ) ? sanitize_key( wp_unslash( $_GET['seen'] ) ) : '';
		// 畫面打開後又有新的一筆，就先不移除，回去讓店家看到。
		$saved = self::change(
			static function ( array $rows ) use ( $id, $seen ): array {
				if ( isset( $rows[ $id ] ) && self::version( $rows[ $id ] ) === $seen ) {
					unset( $rows[ $id ] );
				}
				return $rows;
			}
		);
		if ( ! $saved ) {
			wp_die(
				esc_html__( 'This was not saved, because the list was being updated at the same time. Go back and click “I have checked it” again.', 'moksa-for-woocommerce' ),
				'',
				[
					'response'  => 409,
					'back_link' => true,
				]
			);
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=wc-orders' ) );
		exit;
	}

	/**
	 * 開後台時順便清掉；拿不到鎖就下次再清，不讓後台等。
	 *
	 * @param array<int,array<string,string[]|null>> $done 訂單編號 => [ 原因 => 不用再核對的那幾筆，null 是整個原因 ]。
	 */
	private static function forget( array $done ): void {
		self::change(
			static function ( array $rows ) use ( $done ): array {
				foreach ( $done as $id => $reasons ) {
					$rows[ $id ] = self::without( $rows[ $id ] ?? [], $reasons );
					if ( ! $rows[ $id ] ) {
						unset( $rows[ $id ] );
					}
				}
				return $rows;
			},
			1
		);
	}

	/**
	 * 一張訂單去掉不用再核對的，剩下的內容。
	 *
	 * @param array<string,string>        $reasons 原因 => 內容。
	 * @param array<string,string[]|null> $done    原因 => 不用再核對的那幾筆，null 是整個原因。
	 * @return array<string,string>
	 */
	private static function without( array $reasons, array $done ): array {
		foreach ( $done as $reason => $lines ) {
			$left = null === $lines || ! isset( $reasons[ $reason ] ) ? [] : array_diff( self::lines( $reasons[ $reason ] ), $lines );
			if ( $left ) {
				$reasons[ $reason ] = implode( "\n", $left );
			} else {
				unset( $reasons[ $reason ] );
			}
		}
		return $reasons;
	}

	/** @param array<string,string> $reasons 一張訂單的內容；內容不同，回的字串就不同。 */
	private static function version( array $reasons ): string {
		return md5( http_build_query( $reasons ) );
	}

	/** @return array<int,array<string,string>> 訂單編號 => [ 原因 => 交易序號或發票號碼 ] */
	private static function rows(): array {
		return self::valid( get_option( self::OPTION, [] ) );
	}

	/** @return array<int,array<string,string>> 資料庫現在的清單，不用這個請求先前讀到的。 */
	private static function fresh_rows(): array {
		wp_cache_delete( 'alloptions', 'options' );
		return self::valid( Guard::fresh_option( self::OPTION ) );
	}

	/** @param mixed $rows 存的內容。 */
	private static function valid( $rows ): array {
		return is_array( $rows ) ? array_filter( $rows, 'is_array' ) : [];
	}

	/**
	 * 兩個請求同時改清單會互相蓋掉，先鎖再重讀。
	 *
	 * @param callable $edit  收到現在的清單，回改好的。
	 * @param int      $tries 鎖最多試幾次，每次隔 0.1 秒。
	 * @param bool     $force 拿不到鎖也寫。
	 * @return bool 有沒有寫。
	 */
	private static function change( callable $edit, int $tries = 20, bool $force = false ): bool {
		$locked = Lock::acquire_wait( self::LOCK, 10, $tries, 100 );
		if ( $locked || $force ) {
			update_option( self::OPTION, $edit( self::fresh_rows() ), true );
		}
		if ( $locked ) {
			Lock::release( self::LOCK );
		}
		return $locked || $force;
	}

	private function __construct() {}
}
