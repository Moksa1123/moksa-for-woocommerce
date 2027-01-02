<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 已送出、還沒有明確結果的開票。
 * 送出前先記下編號，拿到明確結果才清掉。還在的話：綠界、ezPay、光貿先用原編號查回發票，查不到就沿用原編號再送；
 * 速買配、PayNow 查不到，要店家到發票服務後台看過再選「已開立」或「沒開立」。
 */
final class PendingIssue {

	private const ACTION = 'moksafowo_invoice_not_issued';

	public static function init(): void {
		add_filter( 'woocommerce_order_actions', [ self::class, 'add_action' ], 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION, [ self::class, 'release' ] );
	}

	/** @return array{}|array{ref:string,provider:string,no:string,amount:int,at:int} */
	public static function get( \WC_Order $order ): array {
		$row = $order->get_meta( Keys::INVOICE_ISSUE_PENDING );
		return is_array( $row ) && ! empty( $row['ref'] ) && ! empty( $row['provider'] ) ? $row : [];
	}

	/** 上次用過、結果不明的編號；沒有時回空字串。 */
	public static function number( \WC_Order $order, string $provider ): string {
		$row = self::get( $order );
		return $row && $row['provider'] === $provider ? (string) $row['no'] : '';
	}

	/** 只改訂單物件，由呼叫端存檔。 */
	public static function clear( \WC_Order $order ): void {
		$order->delete_meta_data( Keys::INVOICE_ISSUE_PENDING );
	}

	/**
	 * 開票前檢查上一次結果不明的開票。回 null 表示可以開；查到已開立的發票就補進訂單，回開立結果。
	 *
	 * @param \WC_Order $order    重讀過的訂單。
	 * @param string    $provider 這次要用的發票服務代號。
	 */
	public static function check( \WC_Order $order, string $provider ): ?array {
		$row = self::get( $order );
		if ( ! $row ) {
			return null;
		}
		$found = self::look_up( $order, $row );
		if ( InvoiceLookup::FOUND === $found['state'] ) {
			$same = $row['provider'] === $provider;
			return [
				'ok'             => $same,
				'message'        => $same ? $found['number'] : (string) IssueGuard::blocked_message( $order, $provider ),
				'invoice_number' => $found['number'],
			];
		}
		if ( InvoiceLookup::VOIDED === $found['state'] ) {
			self::drop( $order, $row );
			return null;
		}
		if ( $row['provider'] === $provider && InvoiceLookup::supports( $provider ) ) {
			return null;
		}
		return [
			'ok'      => false,
			'message' => self::message( $row ),
		];
	}

	/**
	 * 記下編號後送出。結果不明時寫備註，回傳帶 held；查到其實已開立時回傳帶 adopted。
	 * 成功時由呼叫端存發票號碼並 clear()。
	 *
	 * @param \WC_Order $order    訂單。
	 * @param string    $provider 發票服務代號。
	 * @param string    $no       開票編號。
	 * @param int       $amount   開票金額。
	 * @param callable  $send     不收參數，回連線程式的結果。
	 * @param bool      $again    這個編號之前送過。
	 */
	public static function send( \WC_Order $order, string $provider, string $no, int $amount, callable $send, bool $again = false ): array {
		$again = $again || self::number( $order, $provider ) === $no;
		$row   = [
			'ref'      => wp_generate_uuid4(),
			'provider' => $provider,
			'no'       => $no,
			'amount'   => $amount,
			'at'       => time(),
		];
		$order->update_meta_data( Keys::INVOICE_ISSUE_PENDING, $row );
		$order->save_meta_data();

		$result = (array) $send();
		if ( ! empty( $result['ok'] ) ) {
			return $result;
		}
		$unclear = PendingAllowance::is_unclear( $result );
		if ( ! $unclear && $again ) {
			// 編號用過才會被退：先看那張是不是已經開立。
			$found = self::look_up( $order, $row );
			if ( InvoiceLookup::FOUND === $found['state'] ) {
				return [
					'ok'             => true,
					'adopted'        => true,
					'message'        => $found['number'],
					'invoice_number' => $found['number'],
				];
			}
			if ( InvoiceLookup::VOIDED === $found['state'] ) {
				self::drop( $order, $row );
				return $result;
			}
			$unclear = InvoiceLookup::UNKNOWN === $found['state'];
		}
		if ( $unclear ) {
			$message = self::message( $row );
			$order->add_order_note( $message );
			return [
				'ok'      => false,
				'held'    => true,
				'message' => $message,
			];
		}
		self::clear( $order );
		$order->save_meta_data();
		return $result;
	}

	/** 店家查過後的選擇。 */
	public static function resolve( \WC_Order $order, string $outcome, string $ref, string $number = '' ): array {
		if ( ! in_array( $outcome, [ PendingAllowance::ISSUED, PendingAllowance::NOT_ISSUED ], true ) ) {
			return self::fail( __( 'Please choose whether the invoice was issued.', 'moksa-for-woocommerce' ) );
		}
		$lock = IssueGuard::lock_name( $order->get_id() );
		if ( ! Lock::acquire_wait( $lock, IssueGuard::lock_timeout(), 12, 250 ) ) {
			return self::fail( InvoiceLock::busy_message() );
		}
		try {
			$current = IssueGuard::fresh( $order );
			$row     = self::get( $current );
			if ( ! $row || $row['ref'] !== $ref ) {
				return self::fail( __( 'This invoice is no longer waiting to be confirmed. Reload the page.', 'moksa-for-woocommerce' ) );
			}
			if ( PendingAllowance::NOT_ISSUED === $outcome ) {
				self::release_row( $current, $row );
			} else {
				$number = strtoupper( trim( $number ) );
				if ( 1 !== preg_match( '/^[A-Z]{2}[0-9]{8}$/', $number ) ) {
					return self::fail( __( 'Please enter the invoice number shown in the e-invoice dashboard: two letters and eight digits.', 'moksa-for-woocommerce' ) );
				}
				self::adopt( $current, $row, [ 'number' => $number ] );
			}
			return [
				'ok'      => true,
				'message' => 'OK',
			];
		} finally {
			Lock::release( $lock );
		}
	}

	public static function add_action( $actions, $order = null ) {
		if ( is_array( $actions ) && $order instanceof \WC_Order && self::get( $order ) ) {
			$actions[ self::ACTION ] = __( 'Invoice was not issued: allow issuing it again', 'moksa-for-woocommerce' );
		}
		return $actions;
	}

	public static function release( $order ): void {
		if ( $order instanceof \WC_Order && self::get( $order ) ) {
			self::release_row( $order, self::get( $order ) );
		}
	}

	/** 訂單頁發票區塊的說明；查不到的服務多一格填發票號碼和兩個按鈕。回 true 表示要先處理完才能開票。 */
	public static function render( \WC_Order $order ): bool {
		$row = self::get( $order );
		if ( ! $row ) {
			return false;
		}
		echo '<div class="moksafowo-inv-allowance-pending" data-allowance-ref="' . esc_attr( $row['ref'] ) . '" style="margin-top:.6em;">';
		echo '<p style="margin:0 0 .4em;color:#b32d2e;">' . esc_html( self::message( $row ) ) . '</p>';
		$manual = ! InvoiceLookup::supports( $row['provider'] );
		if ( $manual ) {
			$label = __( 'Invoice number (needed if it was issued)', 'moksa-for-woocommerce' );
			echo '<input type="text" class="moksafowo-inv-allowance-issued-no" maxlength="10" style="display:block;width:100%;margin-bottom:.4em;" aria-label="' . esc_attr( $label ) . '" placeholder="' . esc_attr( $label ) . '">';
			echo '<button type="button" class="button moksafowo-inv-allowance-resolve" data-outcome="issued">' . esc_html__( 'It was issued', 'moksa-for-woocommerce' ) . '</button> ';
			echo '<button type="button" class="button moksafowo-inv-allowance-resolve" data-outcome="not_issued">' . esc_html__( 'It was not issued', 'moksa-for-woocommerce' ) . '</button>';
		}
		echo '</div>';
		return $manual;
	}

	/** 查回發票；查到有效的就補進訂單。 */
	private static function look_up( \WC_Order $order, array $row ): array {
		$found = InvoiceLookup::by_order_no( $row['provider'], (string) $row['no'], (int) $row['amount'] );
		if ( InvoiceLookup::FOUND === $found['state'] ) {
			self::adopt( $order, $row, $found );
		}
		return $found;
	}

	/** 那個編號的發票已作廢，之後要用新編號。 */
	private static function drop( \WC_Order $order, array $row ): void {
		self::clear( $order );
		if ( 'ecpay' === $row['provider'] ) {
			$order->delete_meta_data( Keys::ECPAY_INVOICE_RELATE_NUMBER );
		}
		$order->save_meta_data();
	}

	private static function release_row( \WC_Order $order, array $row ): void {
		self::clear( $order );
		$order->save_meta_data();
		$order->add_order_note(
			sprintf(
				/* translators: 1: user name, 2: e-invoice service name, 3: submission number */
				__( '%1$s checked the %2$s dashboard: invoice request %3$s was not issued. The invoice can be issued again.', 'moksa-for-woocommerce' ),
				wp_get_current_user()->display_name,
				InvoiceNumber::label( $row['provider'] ),
				(string) $row['no']
			)
		);
	}

	private static function adopt( \WC_Order $order, array $row, array $found ): void {
		$at     = (int) $row['at'];
		$local  = (string) wp_date( 'Y-m-d H:i:s', $at, new \DateTimeZone( 'Asia/Taipei' ) );
		$no     = (string) $row['no'];
		$number = (string) $found['number'];
		$random = (string) ( $found['random'] ?? '' );
		$issued = (string) ( $found['issued_at'] ?? '' );
		$meta   = match ( $row['provider'] ) {
			'ecpay'    => [
				Keys::ECPAY_INVOICE_NUMBER    => $number,
				Keys::ECPAY_INVOICE_RANDOM    => $random,
				Keys::ECPAY_INVOICE_ISSUED_AT => $issued ?: $local,
				Keys::ECPAY_INVOICE_TAX_TYPE  => '1',
			],
			'ezpay'    => [
				Keys::EZPAY_INVOICE_NUMBER    => $number,
				Keys::EZPAY_RANDOM_NUM        => $random,
				Keys::EZPAY_INVOICE_TRANS_NO  => (string) ( $found['trans_no'] ?? '' ),
				Keys::EZPAY_MERCHANT_ORDER_NO => $no,
				Keys::EZPAY_CREATE_TIME       => $issued ?: $local,
				Keys::EZPAY_SCHEDULED_AT      => '',
			],
			'amego'    => [
				Keys::AMEGO_INVOICE_NUMBER       => $number,
				Keys::AMEGO_INVOICE_ORDER_ID     => $no,
				Keys::AMEGO_INVOICE_RANDOM_NUM   => $random,
				Keys::AMEGO_INVOICE_ISSUED_AT    => $issued ?: gmdate( 'Y-m-d H:i:s', $at ),
				Keys::AMEGO_INVOICE_STATUS       => '99',
				Keys::AMEGO_INVOICE_SCHEDULED_AT => '',
			],
			'smilepay' => [
				Keys::SMILEPAY_INVOICE_NUMBER       => $number,
				Keys::SMILEPAY_INVOICE_ORDER_ID     => $no,
				Keys::SMILEPAY_INVOICE_RANDOM       => '',
				Keys::SMILEPAY_INVOICE_DATE         => $local,
				Keys::SMILEPAY_INVOICE_SCHEDULED_AT => '',
			],
			'paynow'   => [
				Keys::PAYNOW_INVOICE_NUMBER       => $number,
				Keys::PAYNOW_INVOICE_ORDER_NO     => $no,
				Keys::PAYNOW_INVOICE_STATUS       => 'S',
				Keys::PAYNOW_INVOICE_ISSUED_AT    => $local,
				Keys::PAYNOW_INVOICE_SCHEDULED_AT => '',
			],
			default    => [],
		};
		foreach ( $meta as $key => $value ) {
			if ( '' === $value ) {
				$order->delete_meta_data( $key );
			} else {
				$order->update_meta_data( $key, $value );
			}
		}
		$order->update_meta_data( Keys::INVOICE_PROVIDER, $row['provider'] );
		self::clear( $order );
		$order->add_order_note(
			sprintf(
				/* translators: 1: e-invoice service name, 2: invoice number, 3: amount */
				__( '%1$s had already issued invoice %2$s (NT$%3$d) for this order. It has been added to the order, and no second invoice was issued.', 'moksa-for-woocommerce' ),
				InvoiceNumber::label( $row['provider'] ),
				$number,
				(int) $row['amount']
			)
		);
		$order->save();
	}

	private static function message( array $row ): string {
		$label = InvoiceNumber::label( $row['provider'] );
		if ( InvoiceLookup::supports( $row['provider'] ) ) {
			return sprintf(
				/* translators: 1: e-invoice service name, 2: submission number */
				__( '%1$s did not confirm invoice request %2$s, so the invoice may or may not have been issued. Issue the invoice again in a few minutes: the same request is looked up first, so no second invoice is issued.', 'moksa-for-woocommerce' ),
				$label,
				(string) $row['no']
			);
		}
		return sprintf(
			/* translators: 1: e-invoice service name, 2: submission number */
			__( '%1$s did not confirm invoice request %2$s, so the invoice may or may not have been issued. Look it up in the %1$s dashboard, then choose "It was issued" or "It was not issued" in the invoice box on the order page. Until then no invoice can be issued for this order.', 'moksa-for-woocommerce' ),
			$label,
			(string) $row['no']
		);
	}

	private static function fail( string $message ): array {
		return [
			'ok'      => false,
			'message' => $message,
		];
	}

	private function __construct() {}
}
