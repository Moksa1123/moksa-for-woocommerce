<?php

declare( strict_types=1 );

namespace Moksafowo\Refund;

use Moksafowo\Modules\OrderLookup\InvoiceOps;
use Moksafowo\Modules\Shared\Invoice\AllowanceGuard;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 退款後的發票處理：全額退、同一申報期、沒折讓過 → 作廢；否則折讓。沒有折讓 API 的發票商列入待處理。
 * 錢的退款不因發票失敗而回滾。
 */
final class InvoiceSync {

	public const HOOK = 'moksafowo_refund_invoice';

	private const RETRY = [ 300, 1800, 7200 ];

	// 退款時不自動開折讓的發票商：列在「待處理退款」，由人按下才送出，店家好核對結果。
	private const MANUAL_ALLOWANCE = [ 'smilepay' ];

	private const AUTO_INVALID = [
		'ecpay'    => \Moksafowo\Modules\EcpayInvoice\Operations\AutoInvalid::class,
		'ezpay'    => \Moksafowo\Modules\EzpayInvoice\Operations\AutoInvalid::class,
		'smilepay' => \Moksafowo\Modules\SmilepayInvoice\Operations\AutoInvalid::class,
		'paynow'   => \Moksafowo\Modules\PaynowInvoice\Operations\AutoInvalid::class,
		'amego'    => \Moksafowo\Modules\AmegoInvoice\Operations\AutoInvalid::class,
	];

	private const ISSUED_AT = [
		'ecpay'    => Keys::ECPAY_INVOICE_ISSUED_AT,
		'ezpay'    => Keys::EZPAY_CREATE_TIME,
		'smilepay' => Keys::SMILEPAY_INVOICE_DATE,
		'paynow'   => Keys::PAYNOW_INVOICE_ISSUED_AT,
		'amego'    => Keys::AMEGO_INVOICE_ISSUED_AT,
	];

	private const INVALID_AT = [
		'ecpay'    => Keys::ECPAY_INVOICE_INVALID_AT,
		'ezpay'    => Keys::EZPAY_INVALID_AT,
		'smilepay' => Keys::SMILEPAY_INVOICE_INVALID_AT,
		'paynow'   => Keys::PAYNOW_INVOICE_INVALID_AT,
		'amego'    => Keys::AMEGO_INVOICE_INVALID_AT,
	];

	public static function start( \WC_Order_Refund $refund ): void {
		$order = wc_get_order( $refund->get_parent_id() );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		[ $state, $ref ] = self::plan( $order, $refund );
		$refund->update_meta_data( Keys::REFUND_INVOICE_STATE, $state );
		$refund->update_meta_data( Keys::REFUND_INVOICE_REF, $ref );
		$refund->save();

		if ( in_array( $state, [ 'todo_void', 'todo_allowance', 'todo_cancel_schedule' ], true ) && self::auto( $order, $state ) ) {
			self::schedule( $refund->get_id(), 30 );
		}
		self::refresh_open( $order );
	}

	/** @return array{0:string,1:string} [ 狀態, 說明或金額 ] */
	public static function plan( \WC_Order $order, \WC_Order_Refund $refund ): array {
		$p = InvoiceOps::provider_for( $order );
		if ( ! $p ) {
			return [ 'skipped', __( 'No e-invoice module is enabled.', 'moksa-for-woocommerce' ) ];
		}
		$slug   = $p['slug'];
		$number = (string) $order->get_meta( $p['number_key'] );
		// 舊外掛開的發票：這邊沒號碼，不能當成「還沒開」去取消排程。
		$legacy = \Moksafowo\Modules\Shared\Compat\LegacyOrderData::invoice( $order );
		if ( '' === $number && null !== $legacy && 'external' === $legacy['source_key'] ) {
			return [
				'todo_manual',
				sprintf(
					/* translators: %s: invoice number or marker */
					__( 'The invoice (%s) was issued by an external system. Void it or issue the allowance in that system.', 'moksa-for-woocommerce' ),
					$legacy['number']
				),
			];
		}
		if ( '' === $number && null !== $legacy ) {
			return [
				'todo_manual',
				sprintf(
					/* translators: 1: invoice number, 2: plugin name */
					__( 'Invoice %1$s was issued by the %2$s. Void it or issue an allowance from the order page (ECPay invoices) or in the invoice service dashboard.', 'moksa-for-woocommerce' ),
					$legacy['number'],
					$legacy['source']
				),
			];
		}
		$full   = (float) $order->get_remaining_refund_amount() <= 0.0;
		$amount = (int) round( (float) $refund->get_amount() );

		if ( '' !== (string) $order->get_meta( self::INVALID_AT[ $slug ] ) ) {
			return [ 'skipped', __( 'The invoice was already voided.', 'moksa-for-woocommerce' ) ];
		}
		// 不是字軌格式就當作還沒開。
		if ( ! preg_match( '/^[A-Z]{2}[0-9]{8}$/', $number ) ) {
			return $full
				? [ 'todo_cancel_schedule', '' ]
				: [ 'todo_manual', __( 'The invoice has not been issued yet. When it is issued, make sure the amount reflects this refund.', 'moksa-for-woocommerce' ) ];
		}

		// 其他退款還在等的折讓也要算，否則同一張發票會同時待折讓又待作廢。
		$prior = AllowanceGuard::allowed_so_far( $order, $slug ) + AllowanceGuard::queued( $order, $refund->get_id() );
		if ( $full && 0 === $prior && self::same_period( self::issued_at( $order, $slug ) ) ) {
			return [ 'todo_void', '' ];
		}
		if ( null === $p['allowance'] ) {
			return [ 'todo_manual', __( 'This e-invoice service has no allowance API here. Issue the allowance in its dashboard.', 'moksa-for-woocommerce' ) ];
		}
		$cap = (int) round( (float) $order->get_total() ) - $prior;
		if ( $amount > $cap ) {
			return [ 'failed', AllowanceGuard::over_message( $amount, max( 0, $cap ) ) ];
		}
		return [ 'todo_allowance', (string) $amount ];
	}

	public static function run( $refund_id ): void {
		$refund = wc_get_order( (int) $refund_id );
		if ( ! $refund instanceof \WC_Order_Refund ) {
			return;
		}
		$order_id = (int) $refund->get_parent_id();
		if ( ! Guard::lock( $order_id, 'invoice' ) ) {
			self::schedule( (int) $refund_id, 60 );
			return;
		}
		try {
			$refund = wc_get_order( (int) $refund_id );
			$order  = wc_get_order( $order_id );
			$state  = (string) $refund->get_meta( Keys::REFUND_INVOICE_STATE );
			if ( ! $order instanceof \WC_Order || ! in_array( $state, [ 'todo_void', 'todo_allowance', 'todo_cancel_schedule' ], true ) ) {
				return; // 已處理過（重送、重複排程）就不再做。
			}
			$p = InvoiceOps::provider_for( $order );
			if ( ! $p ) {
				$result = [
					'ok'      => false,
					'message' => __( 'No e-invoice module is enabled.', 'moksa-for-woocommerce' ),
				];
			} elseif ( 'todo_void' === $state && '' !== (string) $order->get_meta( self::INVALID_AT[ $p['slug'] ] ) ) {
				// 發票商排隊重試時已經作廢了。
				$result = [ 'ok' => true ];
			} elseif ( 'todo_void' === $state ) {
				/* translators: %s: refund ID */
				$result = (array) call_user_func( [ $p['invalid'], 'run' ], $order, sprintf( __( 'Refund #%s', 'moksa-for-woocommerce' ), $refund->get_id() ) );
			} elseif ( 'todo_allowance' === $state ) {
				$amount = (int) $refund->get_meta( Keys::REFUND_INVOICE_REF );
				// 這裡已拿著 invoice 鎖；重讀後扣掉其他排隊中的折讓再核對上限。
				$result = AllowanceGuard::run( $order, $p['slug'], $amount, [ $p['allowance'], 'run' ], $refund->get_id() );
				if ( ! empty( $result['ok'] ) ) {
					$order = wc_get_order( $order_id );
					$order->update_meta_data( Keys::REFUND_ALLOWANCE_SUM, (int) $order->get_meta( Keys::REFUND_ALLOWANCE_SUM ) + $amount );
					$order->save();
				}
			} else {
				$class = self::AUTO_INVALID[ $p['slug'] ];
				call_user_func( [ $class, 'run' ], $order_id, true );
				// 訂單狀態被改回時 AutoInvalid 只留備註，要看排程旗標清掉了才算數。
				$key    = ( new \ReflectionMethod( $class, 'scheduled_meta_key' ) )->invoke( null );
				$after  = wc_get_order( $order_id );
				$result = '' === $key || '' === (string) $after->get_meta( $key )
					? [ 'ok' => true ]
					: [
						'ok'      => false,
						'message' => __( 'The scheduled invoice could not be cancelled. Check it in the e-invoice dashboard.', 'moksa-for-woocommerce' ),
					];
			}

			$refund = wc_get_order( (int) $refund_id );
			if ( ! empty( $result['ok'] ) ) {
				$refund->update_meta_data( Keys::REFUND_INVOICE_STATE, 'done' );
				$refund->delete_meta_data( Keys::REFUND_INVOICE_ERROR );
				Guard::audit( $refund, 'invoice', $state . ':ok' );
			} else {
				$tries = (int) $refund->get_meta( Keys::REFUND_INVOICE_TRIES ) + 1;
				$error = sanitize_text_field( (string) ( $result['message'] ?? '' ) );
				$refund->update_meta_data( Keys::REFUND_INVOICE_TRIES, $tries );
				$refund->update_meta_data( Keys::REFUND_INVOICE_ERROR, $error );
				Guard::audit( $refund, 'invoice', $state . ':fail' );
				// 折讓不自動重試：逾時時可能已開，重送會多開一張；作廢重送是安全的。
				if ( 'todo_allowance' !== $state && $tries <= count( self::RETRY ) && self::auto( $order, $state ) && ! wp_doing_ajax() ) {
					self::schedule( (int) $refund_id, self::RETRY[ $tries - 1 ] );
				} else {
					$refund->update_meta_data( Keys::REFUND_INVOICE_STATE, 'failed' );
					self::notify_failure( $order, $refund, $error );
				}
			}
			$refund->save();
			self::refresh_open( wc_get_order( $order_id ) );
		} finally {
			Guard::unlock( $order_id, 'invoice' );
		}
	}

	/** 結果不明的折讓經店家確認已開立：對應的退款記成完成，不再開第二張。 */
	public static function allowance_confirmed( int $order_id, int $refund_id, int $amount ): void {
		$refund = $refund_id > 0 ? wc_get_order( $refund_id ) : false;
		if ( ! $refund instanceof \WC_Order_Refund || (int) $refund->get_parent_id() !== $order_id ) {
			return;
		}
		$order = wc_get_order( $order_id );
		$order->update_meta_data( Keys::REFUND_ALLOWANCE_SUM, (int) $order->get_meta( Keys::REFUND_ALLOWANCE_SUM ) + $amount );
		$order->save();
		$refund->update_meta_data( Keys::REFUND_INVOICE_STATE, 'done' );
		$refund->delete_meta_data( Keys::REFUND_INVOICE_ERROR );
		Guard::audit( $refund, 'invoice', 'todo_allowance:confirmed' );
		$refund->save();
		self::refresh_open( wc_get_order( $order_id ) );
	}

	public static function skip( \WC_Order_Refund $refund, string $reason ): void {
		$refund->update_meta_data( Keys::REFUND_INVOICE_STATE, 'skipped' );
		$refund->update_meta_data( Keys::REFUND_INVOICE_REF, $reason );
		Guard::audit( $refund, 'invoice', 'skipped' );
		$refund->save();
		self::refresh_open( wc_get_order( $refund->get_parent_id() ) );
	}

	public static function refresh_open( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$open = (bool) Guard::unknown_list( $order );
		foreach ( $order->get_refunds() as $refund ) {
			if ( in_array( (string) $refund->get_meta( Keys::REFUND_INVOICE_STATE ), [ 'todo_void', 'todo_allowance', 'todo_cancel_schedule', 'todo_manual', 'failed' ], true ) ) {
				$open = true;
				break;
			}
		}
		if ( $open ) {
			$order->update_meta_data( Keys::REFUND_OPEN, 'yes' );
		} else {
			$order->delete_meta_data( Keys::REFUND_OPEN );
		}
		$order->save();
		PendingPage::mark( $order->get_id(), $open );
	}

	/** 光貿存的開立時間是 UTC，其他家是台灣時間；標明時區，申報期才不會差一天。 */
	private static function issued_at( \WC_Order $order, string $slug ): string {
		$at = (string) $order->get_meta( self::ISSUED_AT[ $slug ] );
		return 'amego' === $slug && '' !== $at ? $at . ' UTC' : $at;
	}

	/** 是否同一個雙月申報期。 */
	public static function same_period( string $issued_at, ?int $now = null ): bool {
		if ( '' === $issued_at ) {
			return false;
		}
		// 申報期固定用台北時區。
		$tz = new \DateTimeZone( 'Asia/Taipei' );
		try {
			$issued = ctype_digit( $issued_at ) ? ( new \DateTimeImmutable( '@' . $issued_at ) )->setTimezone( $tz ) : ( new \DateTimeImmutable( $issued_at, $tz ) )->setTimezone( $tz );
		} catch ( \Exception $e ) {
			return false;
		}
		$today = ( new \DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( $tz );
		$key   = static fn( \DateTimeImmutable $d ): int => (int) $d->format( 'Y' ) * 6 + intdiv( (int) $d->format( 'n' ) - 1, 2 );
		return $key( $issued ) === $key( $today );
	}

	private static function auto( \WC_Order $order, string $state ): bool {
		$p = InvoiceOps::provider_for( $order );
		if ( $p && 'todo_allowance' === $state && in_array( $p['slug'], self::MANUAL_ALLOWANCE, true ) ) {
			return false;
		}
		return $p && 'auto_cancel' === get_option( 'moksafowo_' . $p['slug'] . '_invoice_auto_cancel', 'manual' );
	}

	private static function schedule( int $refund_id, int $delay ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::HOOK, [ $refund_id ], 'moksa-for-woocommerce' );
		}
	}

	private static function notify_failure( \WC_Order $order, \WC_Order_Refund $refund, string $error ): void {
		$order->add_order_note(
			/* translators: 1: refund ID, 2: error message */
			sprintf( __( 'The e-invoice step for refund #%1$s failed: %2$s. It is listed under WooCommerce > Refunds to review.', 'moksa-for-woocommerce' ), $refund->get_id(), $error )
		);
		if ( 'yes' !== get_option( 'moksafowo_refund_invoice_fail_email', 'yes' ) ) {
			return;
		}
		wp_mail(
			(string) get_option( 'admin_email' ),
			/* translators: %s: order number */
			sprintf( __( 'Refund invoice needs attention (order #%s)', 'moksa-for-woocommerce' ), $order->get_order_number() ),
			sprintf(
				/* translators: 1: order number, 2: error message, 3: admin URL */
				__( "The e-invoice step for a refund on order #%1\$s failed: %2\$s\n\nThe refund itself went through. Review it here: %3\$s", 'moksa-for-woocommerce' ),
				$order->get_order_number(),
				$error,
				admin_url( 'admin.php?page=' . PendingPage::SLUG )
			)
		);
	}
}
