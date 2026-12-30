<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Payuni\Api\PaymentInvoice;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Modules\Shared\RetryQueue;
use Moksafowo\Refund\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * 金流、物流通知的異常彙總成一封信給店家：驗證沒過的通知、已付款的訂單又收到失敗通知；要店家自己開發票的續扣單另外一封。
 * 通知網址誰都能送，所以寫入次數和寄信次數都有上限，不會跟著請求數量增加。
 *
 * 清單格式：種類 => [ 編號 => 名稱、tab、這次登記的代碼 ]。代碼用來分辨寄出去的那筆和之後又登記的同一筆；舊資料沒有代碼。
 */
final class NoticeDigest {

	public const OPTION     = 'moksafowo_notice_digest';
	public const HOOK       = 'moksafowo_notice_digest_send';
	public const RETRY_HOOK = 'moksafowo_notice_digest_retry';
	public const CLEAR_HOOK = 'moksafowo_notice_digest_clear';

	/** 同一家累積幾次驗證沒過才通知；偶爾一次多半是別人亂送的。 */
	public const MIN_REJECTED = 3;

	private const LOCK       = 'moksafowo_notice_digest';
	private const MAX_ORDERS = 50;
	/** 續扣單是自己網站建的，不會被外人灌；上限只是讓清除的排程放得下。 */
	private const MAX_INVOICES = 300;
	/** 第一封等一小時，寄失敗再試兩次；單位是分鐘。 */
	private const DELAYS = [ 60, 10, 30 ];
	/** 拿不到清單的鎖時，每次隔幾分鐘再試。 */
	private const LOCK_DELAYS = [ 1, 5, 15 ];

	/** 通知驗證沒過。$provider 是顯示用的名稱。 */
	public static function rejected( string $provider ): void {
		$key   = 'moksafowo_notice_bad_' . md5( $provider );
		$count = (int) get_transient( $key );
		if ( $count >= self::MIN_REJECTED ) {
			return;
		}
		++$count;
		// 幾家的通知同時到，資料庫可能因死結沒寫進去，再寫一次。
		if ( ! set_transient( $key, $count, HOUR_IN_SECONDS ) ) {
			set_transient( $key, $count, HOUR_IN_SECONDS );
		}
		if ( $count === self::MIN_REJECTED && false === get_transient( self::mailed_key( $provider ) ) ) {
			self::queue( 'rejected', $provider, $provider );
		}
	}

	/** 已付款的訂單收到失敗或逾期通知；訂單備註由呼叫端寫。測試模式不通知。 */
	public static function late_failure( \WC_Order $order, string $provider, bool $sandbox = false ): void {
		$key = 'moksafowo_notice_late_' . $order->get_id();
		if ( $sandbox || false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		self::queue( 'late', (string) $order->get_id(), $provider );
	}

	/** 續扣沒有請 PAYUNi 開發票，要店家自己開。$first 是首期的發票類別。 */
	public static function renewal_invoice( \WC_Order $order, string $first ): void {
		self::queue( 'invoice', (string) $order->get_id(), $first );
	}

	/** 登記一筆。拿不到鎖就改由背景補上，最後一次還是拿不到才直接寫。 */
	private static function queue( string $kind, string $id, string $provider, int $attempt = 1 ): void {
		$edit = static function ( array $rows ) use ( $kind, $id, $provider ): array {
			if ( count( $rows[ $kind ] ?? [] ) < ( 'invoice' === $kind ? self::MAX_INVOICES : self::MAX_ORDERS ) ) {
				$rows[ $kind ][ $id ] = $provider . "\t" . uniqid();
			}
			return $rows;
		};
		$then = static function (): void {
			if ( ! RetryQueue::next( self::HOOK, [], 1, self::DELAYS ) ) {
				Logger::warning( 'payment-callback', 'notice digest could not be scheduled' );
			}
		};
		if ( ! self::change( $edit, $then ) && ! RetryQueue::next( self::RETRY_HOOK, [ $kind, $id, $provider ], $attempt, self::LOCK_DELAYS ) ) {
			self::change( $edit, $then, true );
		}
	}

	/** 排程呼叫：補登記當時拿不到鎖的那筆。 */
	public static function retry( $kind, $id = '', $provider = '', $attempt = 1 ): void {
		if ( in_array( $kind, [ 'rejected', 'late', 'invoice' ], true ) && '' !== (string) $id ) {
			self::queue( $kind, (string) $id, (string) $provider, max( 1, (int) $attempt ) + 1 );
		}
	}

	/** 排程呼叫：把累積的寄出去，發票和通知各一封。寄成功才從清單拿掉；失敗就留著再試，次數用完留到下次有新通知時一起寄。 */
	public static function send( $attempt = 1 ): void {
		$rows     = self::rows();
		$names    = array_map( static fn( array $items ): array => array_map( [ self::class, 'name' ], $items ), $rows );
		$rejected = $names['rejected'] ?? [];
		$sent     = $rows;
		if ( ! self::mail( __( 'Please check your payment and shipping notices', 'moksa-for-woocommerce' ), self::rejected_html( $rejected ) . self::late_html( $names['late'] ?? [] ) ) ) {
			unset( $sent['rejected'], $sent['late'] );
			$rejected = [];
		}
		if ( ! self::mail( __( 'Please issue the invoices for these renewals', 'moksa-for-woocommerce' ), self::invoice_html( $names['invoice'] ?? [] ) ) ) {
			unset( $sent['invoice'] );
		}
		foreach ( $rejected as $provider ) {
			set_transient( self::mailed_key( $provider ), 1, DAY_IN_SECONDS );
		}
		if ( $sent ) {
			self::clear( array_merge( ...array_values( array_map( [ self::class, 'tags' ], array_keys( $sent ), $sent ) ) ), 0 );
		}
		if ( count( $sent ) < count( $rows ) ) {
			$again = RetryQueue::next( self::HOOK, [], max( 1, (int) $attempt ) + 1, self::DELAYS );
			Logger::warning( 'payment-callback', 'notice digest email could not be sent', [ 'retry' => $again ] );
		}
	}

	/**
	 * 把寄出去的從清單拿掉；寄信期間新進來的，包括又登記一次的同一筆，都留到下一封。
	 * 拿不到鎖就改由背景清，最後一次還是拿不到才直接寫，免得下一封又列一次。
	 *
	 * @param string[] $sent    寄出去的那幾筆，見 tags()。
	 * @param int      $attempt 背景的第幾次；0 是剛寄完。
	 */
	public static function clear( $sent, $attempt = 1 ): void {
		$sent = array_map( 'strval', (array) $sent );
		$edit = static function ( array $rows ) use ( $sent ): array {
			foreach ( $rows as $kind => $list ) {
				$rows[ $kind ] = array_diff_key( $list, array_intersect( self::tags( $kind, $list ), $sent ) );
			}
			return array_filter( $rows );
		};
		if ( ! self::change( $edit ) && ! RetryQueue::next( self::CLEAR_HOOK, [ $sent ], max( 0, (int) $attempt ) + 1, self::LOCK_DELAYS ) ) {
			self::change( $edit, null, true );
		}
	}

	/**
	 * 每一筆各自的短代號，同一筆再登記一次就不同；排程的參數長度有限，不能帶整份清單。
	 *
	 * @param string                   $kind 種類。
	 * @param array<int|string,string> $rows 編號 => 內容。
	 * @return array<int|string,string> 編號 => 代號。
	 */
	private static function tags( string $kind, array $rows ): array {
		$tags = [];
		foreach ( $rows as $id => $value ) {
			$tags[ $id ] = substr( md5( "{$kind}\t{$id}\t{$value}" ), 0, 12 );
		}
		return $tags;
	}

	private static function name( string $value ): string {
		return explode( "\t", $value )[0];
	}

	/** 沒有內容就不用寄，算成功。 */
	private static function mail( string $subject, string $body ): bool {
		if ( '' === $body ) {
			return true;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return false;
		}
		$mailer = WC()->mailer();
		return (bool) $mailer->send( (string) get_option( 'admin_email' ), $subject, $mailer->wrap_message( $subject, $body ) );
	}

	/** @param array<string,string> $providers */
	private static function rejected_html( array $providers ): string {
		if ( ! $providers ) {
			return '';
		}
		return '<p>' . esc_html(
			sprintf(
				/* translators: %s: comma-separated provider names */
				__( 'Several notices claiming to be from these providers could not be verified, so they were ignored: %s.', 'moksa-for-woocommerce' ),
				implode( ', ', $providers )
			)
		) . '</p><p>' . esc_html__( 'If orders are not updating after customers pay or parcels move, check that the keys in the plugin settings match the provider dashboard. If orders are updating normally, someone else probably sent these notices and you can ignore this email.', 'moksa-for-woocommerce' ) . '</p>';
	}

	/** @param array<int|string,string> $orders 訂單編號 => 金流名稱。 */
	private static function late_html( array $orders ): string {
		$items = '';
		foreach ( $orders as $id => $provider ) {
			$order = wc_get_order( absint( $id ) );
			if ( $order instanceof \WC_Order ) {
				$items .= sprintf( '<li><a href="%s">#%s</a> %s</li>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ), esc_html( $provider ) );
			}
		}
		if ( '' === $items ) {
			return '';
		}
		return '<p>' . esc_html__( 'These orders are already paid, but the provider then sent a failed or expired payment notice. The orders were not changed. It is usually an earlier attempt by the customer; if you are not sure, check the payment in the provider dashboard before shipping.', 'moksa-for-woocommerce' ) . '</p><ul>' . $items . '</ul>';
	}

	/** @param array<int|string,string> $orders 訂單編號 => 首期的發票類別。 */
	private static function invoice_html( array $orders ): string {
		$items = '';
		foreach ( $orders as $id => $first ) {
			$order = wc_get_order( absint( $id ) );
			// 寄信前已經開好、或訂單取消了，就不用列。
			if ( $order instanceof \WC_Order && PaymentInvoice::lacks_invoice( $order ) ) {
				$items .= sprintf( '<li><a href="%s">#%s</a> %s</li>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ), esc_html( PaymentInvoice::renewal_message( $order, $first ) ) );
			}
		}
		if ( '' === $items ) {
			return '';
		}
		return '<p>' . esc_html__( 'These subscription renewals were paid, but no invoice was issued for them. Please issue the invoices yourself.', 'moksa-for-woocommerce' ) . '</p><ul>' . $items . '</ul>';
	}

	private static function mailed_key( string $provider ): string {
		return 'moksafowo_notice_mailed_' . md5( $provider );
	}

	/** @return array<string,array<int|string,string>> 資料庫現在的清單，不用這個請求先前讀到的。 */
	private static function rows(): array {
		$rows = Guard::fresh_option( self::OPTION );
		return is_array( $rows ) ? array_filter( $rows, 'is_array' ) : [];
	}

	/**
	 * 幾個請求同時改清單會互相蓋掉，先鎖再重讀。$then 在鎖裡接著做，排程才不會重複。
	 *
	 * @return bool 有沒有寫；$force 是拿不到鎖也寫。
	 */
	private static function change( callable $edit, ?callable $then = null, bool $force = false ): bool {
		$locked = Lock::acquire_wait( self::LOCK, 10, $force ? 1 : 20, 100 );
		if ( $locked || $force ) {
			update_option( self::OPTION, $edit( self::rows() ), false );
			if ( null !== $then ) {
				$then();
			}
		}
		if ( $locked ) {
			Lock::release( self::LOCK );
		}
		return $locked || $force;
	}

	private function __construct() {}
}
