<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Gateways;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Shared\FreshOrder;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

// WC 允許已取消訂單被標成已付款；這裡改成保留並寫備註，之後同一張單的通知都不動。
final class PaidOrder {

	// 測試模式的通知一律轉保留：公開測試金鑰讓簽章擋不住。回 true 表示真的標成已付款。
	public static function complete( \WC_Order $order, string $transaction_id = '', bool $sandbox = false ): bool {
		// 背景通知和顧客返回可能同時到，不鎖會各自入帳（庫存扣兩次）；測試模式也鎖，備註和信才不會重複。
		$lock = 'moksafowo_paid_' . $order->get_id();
		$mine = isset( self::$locks[ $lock ] );
		if ( $sandbox ) {
			if ( ! $mine && ! \Moksafowo\Modules\Shared\Lock::acquire_wait( $lock, 120, 50, 200 ) ) {
				return false;
			}
			try {
				self::hold_sandbox( self::reload( $order ), $transaction_id );
			} finally {
				if ( ! $mine ) {
					\Moksafowo\Modules\Shared\Lock::release( $lock );
				}
			}
			return false;
		}
		return self::record( $order, $transaction_id, 0 );
	}

	/** $attempt：第幾次背景重試，0 是金流通知當下。$amount：通知當下核對過的金額，重試時才給。 */
	private static function record( \WC_Order $order, string $transaction_id, int $attempt, ?float $amount = null ): bool {
		$lock = 'moksafowo_paid_' . $order->get_id();
		$mine = isset( self::$locks[ $lock ] );
		if ( ! $mine && ! \Moksafowo\Modules\Shared\Lock::acquire_wait( $lock, 120, 50, 200 ) ) {
			// 已回應金流商就不會再送，所以自己排重試，以防持鎖的請求中途中斷。
			Logger::warning(
				'payment-callback',
				'payment already being recorded by another request — will retry',
				[
					'order_id' => $order->get_id(),
					'attempt'  => $attempt,
				]
			);
			// 記住是哪個付款方式收的錢：等待期間顧客可能換了付款方式。
			$key     = [ $order->get_id(), $transaction_id, (string) $order->get_payment_method() ];
			$checked = (string) ( $amount ?? (float) $order->get_total() );
			if ( ! \Moksafowo\Modules\Shared\RetryQueue::next( self::RETRY_HOOK, $key, $attempt + 1, self::RETRY_DELAYS, [ $checked ] ) ) {
				$fresh = self::reload( $order );
				if ( ! $fresh->is_paid() && ! self::is_received( $fresh, $transaction_id ) ) {
					self::leave_to_store( $fresh, $transaction_id, (float) $checked );
				}
			}
			return false;
		}
		try {
			$fresh                  = self::reload( $order );
			[ $provider, $sandbox ] = self::provider( $order );
			if ( self::second_payment( $fresh, $provider, $transaction_id, $sandbox ) ) {
				return false;
			}
			if ( $fresh->is_paid() ) {
				self::received_after_paid( $fresh, $transaction_id, (float) $order->get_total() );
				return false;
			}
			if ( $attempt > 0 ) {
				return self::record_late( $fresh, $transaction_id, $amount );
			}
			$held = 'yes' === $fresh->get_meta( Keys::PAID_AFTER_CANCEL ) && $fresh->has_status( 'on-hold' );
			if ( ! $held && ! $fresh->has_status( 'cancelled' ) ) {
				self::remember( $order, $transaction_id, $fresh, (float) $order->get_total() );
				$order->payment_complete( $transaction_id );
				return true;
			}
			self::hold_after_cancel( $order, $held, $transaction_id );
			return false;
		} finally {
			if ( ! $mine ) {
				\Moksafowo\Modules\Shared\Lock::release( $lock );
			}
		}
	}

	/** 隔了一段時間才補記：店家可能已經處理過，只有還在等付款的單才入帳，其他的不改狀態、請店家核對。 */
	private static function record_late( \WC_Order $order, string $transaction_id, ?float $amount ): bool {
		if ( self::is_received( $order, $transaction_id ) ) {
			return false;
		}
		if ( ! $order->has_status( [ 'pending', 'on-hold', 'failed' ] ) ) {
			self::leave_to_store( $order, $transaction_id, $amount );
			return false;
		}
		if ( null !== $amount && round( $amount, 2 ) !== round( (float) $order->get_total(), 2 ) ) {
			self::hold_mismatch( $order, $transaction_id, self::mismatch_note( $order, $transaction_id, $amount ), false, $amount );
			return false;
		}
		self::remember( $order, $transaction_id, null, (float) $order->get_total() );
		$order->payment_complete( $transaction_id );
		return true;
	}

	/**
	 * 金流確定收到錢，但沒能入帳：列入核對，並記下這筆（不算入帳），之後又用別筆付清才會提醒。
	 * 列過的記在這筆上：店家核對完，同一筆的通知再來也不重列。沒有交易編號的分不出是不是同一筆，會再列。
	 */
	private static function leave_to_store( \WC_Order $order, string $transaction_id, ?float $amount ): void {
		$known = '' !== $transaction_id ? TradeLog::all( $order )[ $transaction_id ] ?? null : null;
		if ( ! empty( $known['listed'] ) ) {
			return;
		}
		PaymentReview::add( $order, $transaction_id );
		if ( '' === $transaction_id ) {
			return;
		}
		$row = [ 'listed' => true ];
		if ( null === $known ) {
			[ $via, $sandbox ] = self::provider( $order );
			$row              += [
				'via'    => $via,
				'amount' => $amount ?? (float) $order->get_total(),
			];
			if ( $sandbox ) {
				$row['test'] = true;
			}
		}
		TradeLog::note( $order, $transaction_id, $row );
		$order->save_meta_data();
	}

	/** 收款之後訂單金額才改過，要店家核對的備註。 */
	public static function mismatch_note( \WC_Order $order, string $transaction_id, float $amount ): string {
		return \Moksafowo\Order\Note::build(
			/* translators: %s: order number */
			sprintf( __( 'Check the payment amount of order #%s', 'moksa-for-woocommerce' ), $order->get_order_number() ),
			[
				__( 'Amount', 'moksa-for-woocommerce' ) => wc_format_decimal( $amount, '', true ),
				__( 'Order total', 'moksa-for-woocommerce' ) => wc_format_decimal( $order->get_total(), '', true ),
				__( 'Transaction ID', 'moksa-for-woocommerce' ) => $transaction_id,
			]
		);
	}

	/** 這筆早就收過，之後才取消或退款；別筆的不算，退款後重付也要記得到。 */
	private static function is_received( \WC_Order $order, string $transaction_id ): bool {
		if ( '' !== $transaction_id && ( null !== TradeLog::booked( $order ) || $order->get_refunds() ) ) {
			return in_array( $transaction_id, self::received_trades( $order ), true );
		}
		return ( $order->get_date_paid() || 'yes' === $order->get_meta( Keys::PAID_AFTER_CANCEL ) )
			&& in_array( $transaction_id, [ '', (string) $order->get_transaction_id() ], true );
	}

	/** 等核對的訂單離開保留，表示店家處理完了：之後重付取號又變保留，不能還當成在等核對。收過的那筆仍記在清單裡。 */
	public static function leave_hold( $order_id, $from, $to, $order = null ): void {
		if ( 'on-hold' !== $from || ! $order instanceof \WC_Order || 'yes' !== $order->get_meta( Keys::PAID_AFTER_CANCEL ) ) {
			return;
		}
		$received = (string) $order->get_transaction_id();
		// 較早保留的訂單沒存交易編號；PAYUNi 另有欄位記著那筆。
		if ( '' === $received && str_starts_with( (string) $order->get_payment_method(), 'moksafowo_payuni' )
			&& \Moksafowo\Modules\Payuni\Utils\TradeStatus::PAID === (string) $order->get_meta( Keys::PAYUNI_TRADE_STATUS ) ) {
			$received = (string) $order->get_meta( Keys::PAYUNI_TRADE_NO );
		}
		self::remember( $order, $received );
		$order->delete_meta_data( Keys::PAID_AFTER_CANCEL );
		$order->save_meta_data();
	}

	/**
	 * 收到錢但金額和訂單不同：轉保留請店家核對，並記下這筆；核對前又收到另一筆會提醒，不會當成正常付清。
	 * 測試模式的通知簽章擋不住偽造，只轉保留。$amount 是實收金額，讀不到就不給。
	 */
	public static function hold_mismatch( \WC_Order $order, string $transaction_id, string $note, bool $sandbox = false, ?float $amount = null ): void {
		if ( ! $sandbox && '' !== $transaction_id && ! $order->is_paid() ) {
			self::remember( $order, $transaction_id, null, $amount );
			$order->set_transaction_id( $transaction_id );
			$order->update_meta_data( Keys::PAID_AFTER_CANCEL, 'yes' );
			// 已經是保留時，改狀態不會寫備註。
			if ( $order->has_status( 'on-hold' ) ) {
				$order->add_order_note( $note );
				$order->save();
				return;
			}
		}
		$order->update_status( 'on-hold', $note );
	}

	/** 退款成功就能確定這筆收過錢；沒有清單的訂單從這裡補記。 */
	public static function remember_refunded( \WC_Order $order, string $transaction_id ): void {
		self::remember( $order, $transaction_id );
		$order->save_meta_data();
	}

	/** @var array<string,true>|null 這個請求拿著的鎖；null 表示還沒拿過。 */
	private static ?array $locks = null;

	/** 沒有明確釋放的，請求結束時釋放。 */
	private static function lock( string $lock, int $tries ): bool {
		if ( isset( self::$locks[ $lock ] ) ) {
			return true;
		}
		if ( ! \Moksafowo\Modules\Shared\Lock::acquire_wait( $lock, 120, $tries, 200 ) ) {
			return false;
		}
		if ( null === self::$locks ) {
			register_shutdown_function( [ self::class, 'unlock_all' ] );
		}
		self::$locks[ $lock ] = true;
		return true;
	}

	private static function unlock( string $lock ): void {
		if ( isset( self::$locks[ $lock ] ) ) {
			unset( self::$locks[ $lock ] );
			\Moksafowo\Modules\Shared\Lock::release( $lock );
		}
	}

	public static function unlock_all(): void {
		foreach ( array_keys( self::$locks ?? [] ) as $lock ) {
			self::unlock( $lock );
		}
	}

	/** 要主動扣款的金流先拿入帳用的鎖：拿著的期間別家不能把這張單標成已付款，complete() 也不會再等一次。 */
	public static function hold( \WC_Order $order ): bool {
		return self::lock( 'moksafowo_paid_' . $order->get_id(), 50 );
	}

	public static function let_go( \WC_Order $order ): void {
		self::unlock( 'moksafowo_paid_' . $order->get_id() );
	}

	/**
	 * 同一張單的付款通知排隊處理，回傳重新讀過的訂單。
	 * 等不到也照樣處理：通知不一定會重送，入帳時還有另一道鎖。
	 */
	public static function take_turn( \WC_Order $order ): \WC_Order {
		self::lock( 'moksafowo_notice_' . $order->get_id(), 75 );
		return self::reload( $order );
	}

	/** 處理完提早釋放；沒呼叫的在請求結束時釋放。 */
	public static function end_turn( \WC_Order $order ): void {
		self::unlock( 'moksafowo_notice_' . $order->get_id() );
	}

	/**
	 * 這筆收過錢，而且不是訂單現在付清用的那筆（多半已退款）：它的通知再來都不能改訂單。
	 */
	public static function is_closed( \WC_Order $order, string $transaction_id ): bool {
		return '' !== $transaction_id && in_array( $transaction_id, self::received_trades( $order ), true )
			&& ! ( $order->is_paid() && $transaction_id === (string) $order->get_transaction_id() );
	}

	/** 這筆的錢已經退完，或本來就沒收到。清單沒有這筆的，看退款合計有沒有達到訂單金額。 */
	private static function is_returned( \WC_Order $order, string $transaction_id ): bool {
		$state = TradeLog::state( $order, $transaction_id )[0];
		if ( '' !== $state ) {
			return in_array( $state, [ TradeLog::RETURNED, TradeLog::UNPAID ], true );
		}
		$returned = round( (float) $order->get_total_refunded(), 2 );
		return $returned > 0 && $returned >= round( (float) $order->get_total(), 2 );
	}

	/**
	 * 入帳時記下這筆，由呼叫端儲存訂單。
	 *
	 * @param \WC_Order      $order          訂單。
	 * @param string         $transaction_id 交易編號。
	 * @param \WC_Order|null $from           從哪一份訂單讀之前記過的，預設就是 $order。
	 * @param float|null     $amount         實收金額；不知道就不給，不要拿訂單金額代替。
	 */
	public static function remember( \WC_Order $order, string $transaction_id, ?\WC_Order $from = null, ?float $amount = null ): void {
		$from ??= $order;
		$trades = self::received_trades( $from );
		if ( '' === $transaction_id || in_array( $transaction_id, $trades, true ) ) {
			return;
		}
		[ $via, $sandbox ] = self::provider( $order );
		$row               = [ 'via' => $via ];
		if ( $sandbox ) {
			$row['test'] = true;
		}
		if ( null !== $amount ) {
			$row['amount'] = $amount;
		}
		TradeLog::book( $order, $transaction_id, $row, $trades, $from );
	}

	/** @return string[] 這張單收過錢的交易編號。 */
	private static function received_trades( \WC_Order $order ): array {
		$booked = TradeLog::booked( $order );
		if ( null !== $booked ) {
			return $booked;
		}
		// 沒有清單、付款後退過款的訂單：綠界和 TapPay 的交易編號只在入帳時寫入，就是收過錢的那筆。
		// 藍新取號、Shopline 建立交易時就會寫入，不能這樣推斷，否則會漏掉還沒入帳的付款。
		$method = (string) $order->get_payment_method();
		$sure   = str_starts_with( $method, 'moksafowo_ecpay' ) || str_starts_with( $method, 'moksafowo_tappay' );
		$txn    = (string) $order->get_transaction_id();
		return $sure && '' !== $txn && $order->get_date_paid() && $order->get_refunds() ? [ $txn ] : [];
	}

	/**
	 * 訂單剛變成已付款：前面收過的錢還沒退，就提醒店家。
	 * 這時訂單正在儲存，只用傳進來的這份，不重讀、不拿鎖、不改狀態。
	 */
	public static function check_earlier( $order_id, $from, $to, $order = null ): void {
		if ( ! $order instanceof \WC_Order || ! $order->is_paid() || in_array( $from, wc_get_is_paid_statuses(), true ) ) {
			return;
		}
		self::remember_checked_card( $order );
		self::remind_all_earlier( $order );
	}

	/** 速買配刷卡的授權結果無法自動驗證，訂單會保留；店家核對後改成已付款，才確定這筆有收到。 */
	private static function remember_checked_card( \WC_Order $order ): void {
		$txn = (string) $order->get_transaction_id();
		if ( '' === $txn || ! str_starts_with( (string) $order->get_payment_method(), 'moksafowo_smilepay_credit' )
			|| $txn !== (string) $order->get_meta( Keys::SMILEPAY_PAY_SMILEPAY_NO ) || isset( TradeLog::all( $order )[ $txn ] ) ) {
			return;
		}
		$amount = (string) $order->get_meta( Keys::SMILEPAY_PAY_AMOUNT );
		self::remember( $order, $txn, null, is_numeric( $amount ) ? (float) $amount : null );
		$order->save_meta_data();
	}

	/** 收到錢之前就把交易編號寫進訂單的金流；其他家的交易編號，都是收到錢或授權成功才寫。 */
	private const NUMBER_FIRST = [ 'moksafowo_newebpay', 'moksafowo_paynow', 'moksafowo_shopline' ];

	/** 訂單現在的交易編號只是取號或沒付成的，還沒收到錢。 */
	private static function is_only_number( \WC_Order $order ): bool {
		$method = (string) $order->get_payment_method();
		foreach ( self::NUMBER_FIRST as $prefix ) {
			if ( str_starts_with( $method, $prefix ) ) {
				return ! isset( TradeLog::all( $order )[ (string) $order->get_transaction_id() ] );
			}
		}
		return false;
	}

	/**
	 * 店家先把訂單改成已付款，這筆取過號的錢才真的收到：記下來，前面那筆還沒退就提醒。
	 * 還沒有清單、但已經開過退款單的不記：看不出退的是不是這筆。
	 */
	public static function received_after_paid( \WC_Order $order, string $transaction_id, ?float $amount = null ): void {
		if ( '' === $transaction_id || $transaction_id !== (string) $order->get_transaction_id() || ! $order->is_paid()
			|| ! self::is_only_number( $order ) || self::provider( $order )[1] || ( ! TradeLog::all( $order ) && $order->get_refunds() ) ) {
			return;
		}
		self::remember( $order, $transaction_id, null, $amount );
		$order->save_meta_data();
		self::remind_all_earlier( $order );
	}

	private static function remind_all_earlier( \WC_Order $order ): void {
		$current = (string) $order->get_transaction_id();
		$list    = TradeLog::all( $order );
		unset( $list[ $current ] );
		// 現在付清的這筆提醒過，就是店家已經知道有兩筆；測試模式付清的、這筆還沒收到錢的不提醒。
		if ( '' === $current || ! $list || in_array( $current, self::alerted( $order ), true ) || self::provider( $order )[1] || self::is_only_number( $order ) ) {
			return;
		}
		// 訂單上的交易編號可能還是退完的那筆，之後收到的只列入核對；清單裡沒退的那筆才是要留的錢。
		if ( TradeLog::RETURNED === TradeLog::state( $order, $current )[0] ) {
			return;
		}
		foreach ( array_filter( $list, static fn( array $row ): bool => empty( $row['test'] ) ) as $id => $row ) {
			self::remind_earlier( $order, (string) $id, (string) ( $row['via'] ?? '' ) );
		}
	}

	/** @return string[] 已提醒過的交易編號。 */
	private static function alerted( \WC_Order $order ): array {
		return array_filter( explode( ',', (string) $order->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) ) );
	}

	/** 前面那筆還沒退：備註、寄信、列入核對；看不出退了沒有：不寄信。記號和 duplicate_payment() 共用，同一筆只提醒一次。 */
	private static function remind_earlier( \WC_Order $order, string $transaction_id, string $provider ): void {
		[ $state, $left ] = TradeLog::state( $order, $transaction_id );
		$provider         = '' !== $provider ? $provider : __( 'provider not recorded', 'moksa-for-woocommerce' );
		if ( TradeLog::UNSURE === $state ) {
			$message = sprintf(
				/* translators: 1: payment provider name, 2: transaction ID of the earlier payment, 3: transaction ID the order is now paid with */
				__( 'This order was paid before (%1$s, transaction %2$s) and has now been paid again with transaction %3$s. Some refunds were made, but it is not clear whether the earlier payment was fully refunded. Please check it.', 'moksa-for-woocommerce' ),
				$provider,
				$transaction_id,
				(string) $order->get_transaction_id()
			);
			if ( self::note_once( $order, $transaction_id, $message ) ) {
				PaymentReview::add_duplicate( $order, $transaction_id );
			}
			return;
		}
		if ( TradeLog::KEPT !== $state ) {
			return;
		}
		$message = sprintf(
			/* translators: 1: payment provider name, 2: transaction ID of the earlier payment, 3: amount not refunded yet, 4: transaction ID the order is now paid with */
			__( 'The customer may have been charged twice: an earlier payment on this order (%1$s, transaction %2$s, not refunded: %3$s) is still there, and the order has now been paid again with transaction %4$s. Check both payments and refund the extra one. If you already refunded it in the payment provider dashboard, add a manual refund to this order.', 'moksa-for-woocommerce' ),
			$provider,
			$transaction_id,
			null === $left ? __( 'amount not recorded', 'moksa-for-woocommerce' ) : wc_format_decimal( $left, wc_get_price_decimals(), true ),
			(string) $order->get_transaction_id()
		);
		if ( self::note_once( $order, $transaction_id, $message ) ) {
			PaymentReview::add_duplicate( $order, $transaction_id );
			/* translators: %s: order number */
			self::mail( $order, sprintf( __( 'Order #%s may have been charged twice', 'moksa-for-woocommerce' ), $order->get_order_number() ), $message );
		}
	}

	/** 訂單取消後才收到錢、保留中等店家核對，而且收到的不是這筆。 */
	public static function holds_other_payment( \WC_Order $order, string $transaction_id ): bool {
		$received = (string) $order->get_transaction_id();
		return '' !== $received && $received !== $transaction_id
			&& 'yes' === $order->get_meta( Keys::PAID_AFTER_CANCEL ) && $order->has_status( 'on-hold' );
	}

	/**
	 * 已收到錢的訂單又收到「另一筆」付款成功：通知店家並回 true，呼叫端就不要再寫入交易資料（退款要用原本那筆）。
	 * 序號相同是重送；任一邊沒有序號就無從判斷，都回 false。
	 */
	public static function second_payment( \WC_Order $order, string $provider, string $transaction_id, bool $sandbox = false ): bool {
		if ( self::is_closed( $order, $transaction_id ) ) {
			Logger::info( 'payment-callback', 'notice for a payment this order received earlier — order not changed', [ 'order_id' => $order->get_id() ] );
			return true;
		}
		$paid_with = (string) $order->get_transaction_id();
		if ( '' === $transaction_id || '' === $paid_with || $paid_with === $transaction_id
			|| ! ( $order->is_paid() || $order->has_status( 'refunded' ) || self::holds_other_payment( $order, $transaction_id ) ) ) {
			return false;
		}
		self::duplicate_payment( $order, $provider, $transaction_id, $sandbox );
		return true;
	}

	/**
	 * 訂單已改用別的付款方式，卻收到這家的付款成功（呼叫端已驗過簽章）：訂單不動，通知店家核對。
	 * 記過的那筆，是訂單現在的付款、或已經退掉的，不用提醒；沒退款就又用別家付清的，錢收了兩次，要提醒。
	 * $recorded：這筆有沒有記過。取號時就寫入交易編號、或自己有收款清單的金流，以呼叫端的判斷為準。
	 */
	public static function other_method_payment( \WC_Order $order, string $provider, string $transaction_id, bool $sandbox = false, ?bool $recorded = null ): void {
		$order      = self::take_turn( $order );
		$same       = $transaction_id === (string) $order->get_transaction_id();
		$recorded ??= $same || self::is_closed( $order, $transaction_id );
		if ( '' === $transaction_id || ( $recorded && ( $same || self::is_returned( $order, $transaction_id ) ) ) ) {
			return;
		}
		// 看不出退了沒有的，備註並列入核對，不寄信。
		if ( ! $sandbox && ! $same && $order->is_paid() && TradeLog::UNSURE === TradeLog::state( $order, $transaction_id )[0] ) {
			self::remind_earlier( $order, $transaction_id, $provider );
			return;
		}
		if ( ! $same && ( $order->is_paid() || $order->has_status( 'refunded' ) || self::holds_other_payment( $order, $transaction_id ) ) ) {
			self::duplicate_payment( $order, $provider, $transaction_id, $sandbox );
			return;
		}
		self::ask_to_check(
			$order,
			$transaction_id,
			sprintf(
				/* translators: 1: payment provider name, 2: transaction ID, 3: payment method now set on the order */
				__( '%1$s reported a successful payment (transaction %2$s), but the payment method of this order has since been changed to %3$s. The order was not changed. Check the payment in the %1$s dashboard, then update the order or refund the payment.', 'moksa-for-woocommerce' ),
				$provider,
				$transaction_id,
				self::method_label( $order )
			),
			$sandbox
		);
	}

	/** 第一筆的錢已經收到、訂單還在等店家核對，又收到另一筆：不看訂單狀態，訂單不動，通知店家。 */
	public static function another_payment( \WC_Order $order, string $provider, string $earlier_id, string $transaction_id, bool $sandbox = false ): void {
		$message = sprintf(
			/* translators: 1: payment provider name, 2: order number, 3: transaction ID of the extra payment, 4: transaction ID received earlier */
			__( '%1$s reported another successful payment for order #%2$s (transaction %3$s), but an earlier payment (transaction %4$s) had already been received. The customer may have been charged twice. The order was not changed. Check both payments in the %1$s dashboard and refund the extra one.', 'moksa-for-woocommerce' ),
			$provider,
			$order->get_order_number(),
			$transaction_id,
			$earlier_id
		);
		// 和 duplicate_payment() 用同一個記號，店家之後把訂單改成已付款也不會再提醒一次。
		if ( self::note_once( $order, $transaction_id, $message, $sandbox ) ) {
			PaymentReview::add_duplicate( $order, $transaction_id );
			/* translators: %s: order number */
			self::mail( $order, sprintf( __( 'Order #%s may have been charged twice', 'moksa-for-woocommerce' ), $order->get_order_number() ), $message );
		}
	}

	/** 寫備註並寄信請店家核對，同一筆只做一次；測試模式只記 log。 */
	public static function ask_to_check( \WC_Order $order, string $transaction_id, string $message, bool $sandbox = false ): void {
		if ( ! self::note_once( $order, 'check:' . $transaction_id, $message, $sandbox ) ) {
			return;
		}
		/* translators: %s: order number */
		self::mail( $order, sprintf( __( 'Please check the payment for order #%s', 'moksa-for-woocommerce' ), $order->get_order_number() ), $message );
	}

	/** 同一個 $key 只寫一次備註；有寫才回 true。測試模式只記 log。 */
	public static function note_once( \WC_Order $order, string $key, string $message, bool $sandbox = false ): bool {
		Logger::warning(
			'payment-callback',
			'payment needs a check',
			[
				'order_id' => $order->get_id(),
				'key'      => $key,
			]
		);
		$seen = array_filter( explode( ',', (string) $order->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) ) );
		if ( $sandbox || in_array( $key, $seen, true ) || count( $seen ) >= 20 ) {
			return false;
		}
		$seen[] = $key;
		$order->update_meta_data( Keys::DUPLICATE_PAYMENT_ALERTED, implode( ',', $seen ) );
		$order->add_order_note( $message );
		$order->save();
		return true;
	}

	/** 付款方式代碼開頭 => 金流名稱、設定類別。 */
	private const PROVIDERS = [
		'moksafowo-linepay'   => [ 'LINE Pay', \Moksafowo\Modules\Linepay\LinePay::class ],
		'moksafowo_ecpay'     => [ 'ECPay', \Moksafowo\Modules\Ecpay\Api\Helper::class ],
		'moksafowo_newebpay'  => [ 'NewebPay', \Moksafowo\Modules\Newebpay\Api\Helper::class ],
		'moksafowo_paynow'    => [ 'PayNow', \Moksafowo\Modules\Paynow\Api\Helper::class ],
		'moksafowo_payuni'    => [ 'PAYUNi', \Moksafowo\Modules\Payuni\Credentials::class ],
		'moksafowo_pchomepay' => [ 'PChomePay', \Moksafowo\Modules\Pchomepay\Api\Helper::class ],
		'moksafowo_shopline'  => [ 'Shopline Payments', \Moksafowo\Modules\ShoplinePayments\Api\Helper::class ],
		'moksafowo_smilepay'  => [ 'SmilePay', \Moksafowo\Modules\Smilepay\Api\Helper::class ],
		'moksafowo_tappay'    => [ 'TapPay', \Moksafowo\Modules\Tappay\Api\Helper::class ],
	];

	/** @return array{0:string,1:bool} 這張單的付款方式是哪家金流、目前是不是測試模式。 */
	private static function provider( \WC_Order $order, string $method = '' ): array {
		$method = '' !== $method ? $method : (string) $order->get_payment_method();
		foreach ( self::PROVIDERS as $prefix => [ $name, $settings ] ) {
			if ( str_starts_with( $method, $prefix ) ) {
				$check = 'PAYUNi' === $name ? 'test_mode_enabled' : 'is_sandbox';
				return [ $name, (bool) call_user_func( [ $settings, $check ] ) ];
			}
		}
		return [ self::method_label( $order ), false ];
	}

	private static function method_label( \WC_Order $order ): string {
		return (string) ( $order->get_payment_method_title() ?: $order->get_payment_method() );
	}

	public const RETRY_HOOK = 'moksafowo_paid_order_retry';

	/** 每次重試前等幾分鐘；第一次要等鎖過期（120 秒）之後。 */
	private const RETRY_DELAYS = [ 3, 10, 30, 120, 360 ];

	// 簽章與金額已在呼叫前驗過。
	public static function retry( $order_id, $transaction_id = '', $method = '', $attempt = 1, $amount = null ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$method                 = (string) $method;
		[ $provider, $sandbox ] = self::provider( $order, $method );
		if ( self::second_payment( $order, $provider, (string) $transaction_id, $sandbox ) ) {
			return;
		}
		if ( '' !== $method && $method !== (string) $order->get_payment_method() ) {
			// 藍新在入帳前就寫入交易編號，不能只比編號，要看有沒有真的記過。
			self::other_method_payment( $order, $provider, (string) $transaction_id, $sandbox, in_array( (string) $transaction_id, self::received_trades( $order ), true ) );
			// 背景工作一次可能跑很多筆，不要佔著鎖到最後。
			self::end_turn( $order );
			return;
		}
		if ( self::record( $order, (string) $transaction_id, max( 1, (int) $attempt ), is_numeric( $amount ) ? (float) $amount : null ) ) {
			$order->add_order_note( __( 'The payment was recorded by a scheduled retry because another request was handling this order when the payment notice arrived.', 'moksa-for-woocommerce' ) );
		}
	}

	// 顧客被扣兩次：訂單不動，寫備註並寄信給站長；測試模式只記 log。
	public static function duplicate_payment( \WC_Order $order, string $provider, string $transaction_id, bool $sandbox = false ): void {
		if ( '' !== $transaction_id && self::holds_other_payment( $order, $transaction_id ) ) {
			self::another_payment( $order, $provider, (string) $order->get_transaction_id(), $transaction_id, $sandbox );
			return;
		}
		$context = [
			'order_id'       => $order->get_id(),
			'transaction_id' => $transaction_id,
		];
		if ( $sandbox ) {
			Logger::warning( 'payment-callback', 'test-mode notice reported another successful payment for a paid order — logged only', $context );
			return;
		}
		$seen = array_filter( explode( ',', (string) $order->get_meta( Keys::DUPLICATE_PAYMENT_ALERTED ) ) );
		if ( '' === $transaction_id || in_array( $transaction_id, $seen, true ) ) {
			return;
		}
		if ( count( $seen ) >= 20 ) {
			Logger::warning( 'payment-callback', 'too many extra payments reported for one order — not recorded', $context );
			return;
		}
		$seen[] = $transaction_id;
		$order->update_meta_data( Keys::DUPLICATE_PAYMENT_ALERTED, implode( ',', $seen ) );
		$message = sprintf(
			/* translators: 1: payment provider name, 2: order number, 3: transaction ID of the extra payment, 4: transaction ID the order was paid with */
			__( '%1$s reported another successful payment for order #%2$s, which was already paid. The customer may have been charged twice. Extra transaction: %3$s (the order was paid with %4$s). The order was not changed. Check the payment in the %1$s dashboard and refund the extra one.', 'moksa-for-woocommerce' ),
			$provider,
			$order->get_order_number(),
			$transaction_id,
			(string) ( $order->get_transaction_id() ?: self::method_label( $order ) )
		);
		$order->add_order_note( $message );
		$order->save();
		PaymentReview::add_duplicate( $order, $transaction_id );
		Logger::warning( 'payment-callback', 'another successful payment reported for a paid order', $context );
		/* translators: %s: order number */
		self::mail( $order, sprintf( __( 'Order #%s may have been charged twice', 'moksa-for-woocommerce' ), $order->get_order_number() ), $message );
	}

	/** 同一張單一小時最多寄一封；之後的每一筆都已寫在訂單備註。 */
	private static function mail( \WC_Order $order, string $subject, string $message ): void {
		$mail_key = 'moksafowo_dup_mail_' . $order->get_id();
		if ( false !== get_transient( $mail_key ) ) {
			return;
		}
		set_transient( $mail_key, 1, HOUR_IN_SECONDS );
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$mailer = WC()->mailer();
			$body   = '<p>' . esc_html( $message ) . '</p><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'moksa-for-woocommerce' ) . '</a></p>';
			$mailer->send( (string) get_option( 'admin_email' ), $subject, $mailer->wrap_message( $subject, $body ) );
		}
	}

	/** 已付款訂單的同一筆交易金額不同：訂單不動，寫備註並通知站長（測試模式不寄信）。 */
	public static function amount_mismatch( \WC_Order $order, string $provider, string $transaction_id, int $amount, bool $sandbox = false ): void {
		$context = [
			'order_id'       => $order->get_id(),
			'transaction_id' => $transaction_id,
			'amount'         => $amount,
		];
		$entry   = $transaction_id . ':' . $amount;
		$seen    = array_filter( explode( ',', (string) $order->get_meta( Keys::AMOUNT_MISMATCH_ALERTED ) ) );
		if ( in_array( $entry, $seen, true ) ) {
			return;
		}
		if ( count( $seen ) >= 20 ) {
			Logger::warning( 'payment-callback', 'too many amount mismatches reported for one order — not recorded', $context );
			return;
		}
		$seen[] = $entry;
		$order->update_meta_data( Keys::AMOUNT_MISMATCH_ALERTED, implode( ',', $seen ) );
		$message = sprintf(
			/* translators: 1: payment provider name, 2: order number, 3: transaction ID, 4: amount in the notice, 5: order total */
			__( '%1$s sent a successful payment notice for order #%2$s, which was already paid, with the same transaction %3$s but an amount of %4$s instead of the order total of %5$s. The order was not changed. Check the transaction in the %1$s dashboard.', 'moksa-for-woocommerce' ),
			$provider,
			$order->get_order_number(),
			'' !== $transaction_id ? $transaction_id : '—',
			$amount,
			$order->get_total()
		);
		$order->add_order_note( $message );
		$order->save();
		Logger::warning( 'payment-callback', 'paid order received a notice with a different amount', $context );
		if ( $sandbox ) {
			return;
		}
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$mailer  = WC()->mailer();
			$subject = sprintf(
				/* translators: %s: order number */
				__( 'Check the payment amount of order #%s', 'moksa-for-woocommerce' ),
				$order->get_order_number()
			);
			$body = '<p>' . esc_html( $message ) . '</p><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'moksa-for-woocommerce' ) . '</a></p>';
			$mailer->send( (string) get_option( 'admin_email' ), $subject, $mailer->wrap_message( $subject, $body ) );
		}
	}

	/** 從資料庫重讀訂單，不用記憶體裡可能過期的那份。 */
	public static function reload( \WC_Order $order ): \WC_Order {
		return FreshOrder::get( $order );
	}

	/** 已取消的訂單收到付款：轉保留並寫備註；之後同一張單再來的通知只記 log。 */
	private static function hold_after_cancel( \WC_Order $order, bool $held, string $transaction_id ): void {
		$context = [
			'order_id'       => $order->get_id(),
			'payment_method' => $order->get_payment_method(),
			'transaction_id' => $transaction_id,
		];
		if ( $held ) {
			Logger::warning( 'payment-callback', 'payment reported again for an order held after cancellation — ignored', $context );
			return;
		}

		if ( '' !== $transaction_id ) {
			self::remember( $order, $transaction_id, self::reload( $order ), (float) $order->get_total() );
			$order->set_transaction_id( $transaction_id );
		}
		$order->update_meta_data( Keys::PAID_AFTER_CANCEL, 'yes' );
		$order->update_status(
			'on-hold',
			sprintf(
				/* translators: %s: payment method title */
				__( '%s reported a payment for this order after it was cancelled. The order was not marked as paid. Check the payment, then fulfil the order or refund the customer.', 'moksa-for-woocommerce' ),
				$order->get_payment_method_title() ?: $order->get_payment_method()
			)
		);
		Logger::warning( 'payment-callback', 'payment reported for a cancelled order — put on hold', $context );
	}

	private static function hold_sandbox( \WC_Order $order, string $transaction_id ): void {
		$context = [
			'order_id'       => $order->get_id(),
			'payment_method' => $order->get_payment_method(),
			'transaction_id' => $transaction_id,
		];
		// 同一張單重送的通知只記 log，不再重複寫備註。
		if ( 'yes' === $order->get_meta( Keys::SANDBOX_PAYMENT_HELD ) ) {
			Logger::warning( 'payment-callback', 'test-mode payment reported again — ignored', $context );
			return;
		}
		$order->update_meta_data( Keys::SANDBOX_PAYMENT_HELD, 'yes' );
		$note = sprintf(
			/* translators: %s: payment method title */
			__( '%s reported a successful payment while in test mode. Test payments are not real, so the order was not marked as paid. If this is a real order, turn off test mode in the payment settings and check the payment before fulfilling it.', 'moksa-for-woocommerce' ),
			$order->get_payment_method_title() ?: $order->get_payment_method()
		);
		// 已經是保留中（例如 ATM 取號後）時 WC 沒有狀態轉換，update_status 不會寫備註。
		if ( $order->has_status( 'on-hold' ) ) {
			$order->add_order_note( $note );
			$order->save();
		} else {
			$order->update_status( 'on-hold', $note );
		}
		Logger::warning( 'payment-callback', 'test-mode payment reported — put on hold', $context );
	}

	private function __construct() {}
}
