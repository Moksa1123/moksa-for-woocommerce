<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Modules\AmegoInvoice\Operations\Allowance as AmegoAllowance;
use Moksafowo\Modules\EcpayInvoice\Operations\Allowance as EcpayAllowance;
use Moksafowo\Modules\EcpayInvoice\Operations\LegacyAllowance;
use Moksafowo\Modules\EzpayInvoice\Operations\Allowance as EzpayAllowance;
use Moksafowo\Modules\SmilepayInvoice\Operations\Allowance as SmilepayAllowance;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Refund\InvoiceSync;

defined( 'ABSPATH' ) || exit;

/**
 * 已送出、還沒有明確結果的折讓。
 * 送出前先記下來，拿到明確結果才清掉；還在的話不再開折讓、也不作廢發票，
 * 等店家到發票服務後台查過，回來選「已開立」或「沒開立」。
 */
final class PendingAllowance {

	public const ISSUED     = 'issued';
	public const NOT_ISSUED = 'not_issued';

	private const META = [
		'ecpay'    => Keys::ECPAY_ALLOWANCE_PENDING,
		'amego'    => Keys::AMEGO_ALLOWANCE_PENDING,
		'ezpay'    => Keys::EZPAY_ALLOWANCE_PENDING,
		'smilepay' => Keys::SMILEPAY_ALLOWANCE_PENDING,
		'legacy'   => Keys::LEGACY_ALLOWANCE_PENDING, // 舊外掛開的綠界發票。
	];

	/**
	 * 待確認的折讓；沒有時回空陣列。
	 * no 是我們編的折讓單號，單號由對方編的服務是空字串；ref 用來辨認是哪一筆。
	 *
	 * @return array{}|array{ref:string,no:string,amount:int,refund_id:int,untaxed?:int,date?:string}
	 */
	public static function get( \WC_Order $order, string $provider ): array {
		$row = isset( self::META[ $provider ] ) ? $order->get_meta( self::META[ $provider ] ) : '';
		if ( ! is_array( $row ) ) {
			return [];
		}
		$row['no']  = (string) ( $row['no'] ?? '' );
		$row['ref'] = (string) ( $row['ref'] ?? $row['no'] );
		return '' !== $row['ref'] ? $row : [];
	}

	/**
	 * 送出前呼叫。
	 *
	 * @param \WC_Order $order     訂單。
	 * @param string    $provider  發票服務代號。
	 * @param int       $amount    含稅折讓金額。
	 * @param int       $refund_id 退款連動的退款 ID；手動入口給 0。
	 * @param array     $extra     各家另外要記的欄位（no、untaxed、date）。
	 */
	public static function begin( \WC_Order $order, string $provider, int $amount, int $refund_id, array $extra = [] ): void {
		$order->update_meta_data(
			self::META[ $provider ],
			array_merge(
				[
					'ref'       => wp_generate_uuid4(),
					'amount'    => $amount,
					'refund_id' => $refund_id,
				],
				$extra
			)
		);
		$order->save();
	}

	/** 只改訂單物件，由呼叫端存檔。 */
	public static function clear( \WC_Order $order, string $provider ): void {
		$order->delete_meta_data( self::META[ $provider ] );
	}

	/**
	 * 沒收到明確答覆：連線失敗或逾時、伺服器錯誤、內容讀不懂、沒有狀態碼。
	 * 4xx 是請求沒被受理，算明確失敗（408 除外）。
	 *
	 * @param array $result 各家連線程式的回傳；有 unclear 就照它，否則看 status。
	 */
	public static function is_unclear( array $result ): bool {
		if ( ! empty( $result['ok'] ) ) {
			return false;
		}
		if ( isset( $result['unclear'] ) ) {
			return (bool) $result['unclear'];
		}
		$status = (string) ( $result['status'] ?? '' );
		if ( in_array( $status, [ '', 'HTTP_ERROR', 'PARSE_FAIL' ], true ) ) {
			return true;
		}
		return 1 === preg_match( '/^HTTP_([0-9]+)$/', $status, $m ) && self::http_unclear( (int) $m[1] );
	}

	/** 這個 HTTP 狀態（不是 200）看不出請求有沒有被處理。 */
	public static function http_unclear( int $http ): bool {
		return 408 === $http || $http < 400 || $http >= 500;
	}

	/** 有待確認的折讓時，回給呼叫端的失敗結果；沒有時回 null。 */
	public static function blocked( \WC_Order $order, string $provider ): ?array {
		$row = self::get( $order, $provider );
		return $row ? [
			'ok'      => false,
			'message' => self::message( $provider, $row ),
		] : null;
	}

	/** 作廢發票前檢查：那張折讓可能已開立，這裡沒有它的紀錄，所以不作廢，並寫備註。 */
	public static function blocks_void( \WC_Order $order, string $provider ): ?array {
		$blocked = self::blocked( $order, $provider );
		if ( null !== $blocked ) {
			$order->add_order_note( $blocked['message'] );
			$order->save();
		}
		return $blocked;
	}

	/** 結果不明：保留紀錄、寫備註，回失敗結果。 */
	public static function hold( \WC_Order $order, string $provider ): array {
		$message = self::message( $provider, self::get( $order, $provider ) );
		$order->add_order_note( $message );
		$order->save();
		return [
			'ok'      => false,
			'message' => $message,
		];
	}

	/** 顯示給店家的說明。 */
	private static function message( string $provider, array $row ): string {
		$amount = (int) ( $row['amount'] ?? 0 );
		$label  = self::label( $provider );
		if ( '' === (string) ( $row['no'] ?? '' ) ) {
			return sprintf(
				/* translators: 1: e-invoice service name, 2: amount */
				__( '%1$s has not confirmed an allowance of NT$%2$d, so it may or may not have been issued. Look up this invoice\'s allowances in the %1$s dashboard, then choose "It was issued" or "It was not issued" in the invoice box on the order page. Until then no other allowance can be issued and the invoice cannot be voided here.', 'moksa-for-woocommerce' ),
				$label,
				$amount
			);
		}
		return sprintf(
			/* translators: 1: e-invoice service name, 2: allowance number, 3: amount */
			__( '%1$s has not confirmed allowance %2$s (NT$%3$d), so it may or may not have been issued. Look it up in the %1$s dashboard, then choose "It was issued" or "It was not issued" in the invoice box on the order page. Until then no other allowance can be issued and the invoice cannot be voided here.', 'moksa-for-woocommerce' ),
			$label,
			(string) $row['no'],
			$amount
		);
	}

	/** 訂單頁發票區塊：說明和兩個按鈕；單號由對方編的服務多一格填單號。 */
	public static function render( \WC_Order $order, string $provider ): void {
		$row = self::get( $order, $provider );
		if ( ! $row ) {
			return;
		}
		echo '<div class="moksafowo-inv-allowance-pending" data-allowance-ref="' . esc_attr( $row['ref'] ) . '" style="margin-top:.6em;">';
		echo '<p style="margin:0 0 .4em;color:#b32d2e;">' . esc_html( self::message( $provider, $row ) ) . '</p>';
		if ( '' === $row['no'] ) {
			$label = __( 'Allowance number (needed if it was issued)', 'moksa-for-woocommerce' );
			echo '<input type="text" class="moksafowo-inv-allowance-issued-no" maxlength="20" style="display:block;width:100%;margin-bottom:.4em;" aria-label="' . esc_attr( $label ) . '" placeholder="' . esc_attr( $label ) . '">';
		}
		echo '<button type="button" class="button moksafowo-inv-allowance-resolve" data-outcome="issued">' . esc_html__( 'It was issued', 'moksa-for-woocommerce' ) . '</button> ';
		echo '<button type="button" class="button moksafowo-inv-allowance-resolve" data-outcome="not_issued">' . esc_html__( 'It was not issued', 'moksa-for-woocommerce' ) . '</button>';
		echo '</div>';
	}

	/**
	 * 店家查過後的選擇：已開立就補進折讓清單，沒開立就解除。
	 *
	 * @param \WC_Order $order     訂單。
	 * @param string    $provider  發票服務代號。
	 * @param string    $outcome   ISSUED 或 NOT_ISSUED。
	 * @param string    $ref       畫面上那筆的 ref；跟目前待確認的不同就不處理。
	 * @param string    $issued_no 店家查到的折讓單號；單號由對方編的服務才需要。
	 */
	public static function resolve( \WC_Order $order, string $provider, string $outcome, string $ref, string $issued_no = '' ): array {
		if ( ! in_array( $outcome, [ self::ISSUED, self::NOT_ISSUED ], true ) ) {
			return self::fail( __( 'Please choose whether the allowance was issued.', 'moksa-for-woocommerce' ) );
		}
		$result = InvoiceLock::with(
			$order->get_id(),
			static function () use ( $order, $provider, $outcome, $ref, $issued_no ): array {
				$current = IssueGuard::fresh( $order );
				$row     = self::get( $current, $provider );
				if ( ! $row || $row['ref'] !== $ref ) {
					return self::fail( __( 'This allowance is no longer waiting to be confirmed. Reload the page.', 'moksa-for-woocommerce' ) );
				}
				$no     = '' !== $row['no'] ? $row['no'] : trim( $issued_no );
				$amount = (int) ( $row['amount'] ?? 0 );
				$user   = wp_get_current_user()->display_name;
				if ( self::ISSUED === $outcome ) {
					if ( 1 !== preg_match( '/^[A-Za-z0-9]{1,20}$/', $no ) ) {
						return self::fail( __( 'Please enter the allowance number shown in the e-invoice dashboard. It is needed to void the allowance later.', 'moksa-for-woocommerce' ) );
					}
					if ( AllowanceGuard::is_recorded( $current, $provider, $no ) ) {
						return self::fail( __( 'This allowance number is already recorded on the order. Look for the other allowance in the e-invoice dashboard.', 'moksa-for-woocommerce' ) );
					}
					self::remember( $current, $provider, $no, $row );
					/* translators: 1: user name, 2: e-invoice service name, 3: allowance number, 4: amount */
					$note = sprintf( __( '%1$s checked the %2$s dashboard: allowance %3$s (NT$%4$d) was issued. It has been added to this order.', 'moksa-for-woocommerce' ), $user, self::label( $provider ), $no, $amount );
				} else {
					/* translators: 1: user name, 2: e-invoice service name, 3: amount */
					$note = sprintf( __( '%1$s checked the %2$s dashboard: the allowance of NT$%3$d was not issued. Allowances can be issued again.', 'moksa-for-woocommerce' ), $user, self::label( $provider ), $amount );
				}
				self::clear( $current, $provider );
				$current->add_order_note( $note );
				$current->save();
				if ( self::ISSUED === $outcome ) {
					InvoiceSync::allowance_confirmed( $current->get_id(), (int) ( $row['refund_id'] ?? 0 ), $amount );
				}
				return [
					'ok'      => true,
					'message' => 'OK',
				];
			}
		);
		return $result ?? self::fail( InvoiceLock::busy_message() );
	}

	private static function remember( \WC_Order $order, string $provider, string $no, array $row ): void {
		$amount = (int) ( $row['amount'] ?? 0 );
		switch ( $provider ) {
			case 'ecpay':
				EcpayAllowance::remember( $order, $no, $amount );
				break;
			case 'legacy':
				LegacyAllowance::remember( $order, $no, $amount );
				break;
			case 'amego':
				AmegoAllowance::remember( $order, $no, $amount );
				break;
			case 'ezpay':
				EzpayAllowance::remember( $order, $no, $amount );
				break;
			case 'smilepay':
				SmilepayAllowance::remember( $order, $no, $amount, (int) ( $row['untaxed'] ?? 0 ), (string) ( $row['date'] ?? '' ) );
				break;
		}
	}

	private static function label( string $provider ): string {
		return InvoiceNumber::label( 'legacy' === $provider ? 'ecpay' : $provider );
	}

	private static function fail( string $message ): array {
		return [
			'ok'      => false,
			'message' => $message,
		];
	}

	private function __construct() {}
}
