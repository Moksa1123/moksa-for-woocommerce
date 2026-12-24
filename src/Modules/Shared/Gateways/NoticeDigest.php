<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Modules\Shared\RetryQueue;

defined( 'ABSPATH' ) || exit;

/**
 * 金流、物流通知的異常彙總成一封信給店家：驗證沒過的通知、已付款的訂單又收到失敗通知。
 * 通知網址誰都能送，所以寫入次數和寄信次數都有上限，不會跟著請求數量增加。
 */
final class NoticeDigest {

	public const OPTION = 'moksafowo_notice_digest';
	public const HOOK   = 'moksafowo_notice_digest_send';

	/** 同一家累積幾次驗證沒過才通知；偶爾一次多半是別人亂送的。 */
	public const MIN_REJECTED = 3;

	private const LOCK       = 'moksafowo_notice_digest';
	private const MAX_ORDERS = 50;
	/** 第一封等一小時，寄失敗再試兩次；單位是分鐘。 */
	private const DELAYS = [ 60, 10, 30 ];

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

	private static function queue( string $kind, string $id, string $provider ): void {
		self::change(
			static function ( array $rows ) use ( $kind, $id, $provider ): array {
				if ( count( $rows[ $kind ] ?? [] ) < self::MAX_ORDERS ) {
					$rows[ $kind ][ $id ] = $provider;
				}
				return $rows;
			},
			static function (): void {
				if ( ! RetryQueue::next( self::HOOK, [], 1, self::DELAYS ) ) {
					Logger::warning( 'payment-callback', 'notice digest could not be scheduled' );
				}
			}
		);
	}

	/** 排程呼叫：把累積的寄成一封。寄成功才從清單拿掉；失敗就留著再試，次數用完留到下次有新通知時一起寄。 */
	public static function send( $attempt = 1 ): void {
		wp_cache_delete( self::OPTION, 'options' );
		$rows     = self::rows();
		$rejected = $rows['rejected'] ?? [];
		$body     = self::rejected_html( $rejected ) . self::late_html( $rows['late'] ?? [] );
		if ( '' !== $body && ! self::mail( $body ) ) {
			$again = RetryQueue::next( self::HOOK, [], max( 1, (int) $attempt ) + 1, self::DELAYS );
			Logger::warning( 'payment-callback', 'notice digest email could not be sent', [ 'retry' => $again ] );
			return;
		}
		foreach ( $rejected as $provider ) {
			set_transient( self::mailed_key( (string) $provider ), 1, DAY_IN_SECONDS );
		}
		if ( ! $rows ) {
			return;
		}
		// 寄信期間新進來的留到下一封。
		self::change(
			static function ( array $current ) use ( $rows ): array {
				foreach ( $rows as $kind => $sent ) {
					$current[ $kind ] = array_diff_key( $current[ $kind ] ?? [], $sent );
				}
				return array_filter( $current );
			}
		);
	}

	private static function mail( string $body ): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return false;
		}
		$mailer  = WC()->mailer();
		$subject = __( 'Please check your payment and shipping notices', 'moksa-for-woocommerce' );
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

	private static function mailed_key( string $provider ): string {
		return 'moksafowo_notice_mailed_' . md5( $provider );
	}

	/** @return array<string,array<int|string,string>> */
	private static function rows(): array {
		$rows = get_option( self::OPTION, [] );
		return is_array( $rows ) ? array_filter( $rows, 'is_array' ) : [];
	}

	/** 幾個請求同時改清單會互相蓋掉，先鎖再重讀。$then 在鎖裡接著做，排程才不會重複。 */
	private static function change( callable $edit, ?callable $then = null ): void {
		$locked = Lock::acquire_wait( self::LOCK, 10, 50, 100 );
		wp_cache_delete( self::OPTION, 'options' );
		update_option( self::OPTION, $edit( self::rows() ), false );
		if ( null !== $then ) {
			$then();
		}
		if ( $locked ) {
			Lock::release( self::LOCK );
		}
	}

	private function __construct() {}
}
