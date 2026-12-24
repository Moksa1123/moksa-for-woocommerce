<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Payuni\Api;

use Moksafowo\Modules\Payuni\PayuniPayment;
use Moksafowo\Modules\Shared\Compat\LegacyOrderData;
use Moksafowo\Modules\Shared\Gateways\PaymentReview;
use Moksafowo\Modules\Shared\Invoice\InvoiceNumber;
use Moksafowo\Modules\Shared\Invoice\IssueGuard;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * PAYUNi 隨付款開立的發票，跟其他發票服務不要開到兩張。
 * 送出付款時已請 PAYUNi 開票的訂單，等到 PAYUNi 通知結果之前，不從別的服務開；
 * 訂單已有有效發票時，付款就不請 PAYUNi 開票。
 */
final class PaymentInvoice {

	/** 付款後這麼久還沒收到發票通知，就放行讓店家自己開，免得一直開不了票。 */
	public const WAIT = DAY_IN_SECONDS;

	public const CHECK_HOOK = 'moksafowo_payuni_invoice_check';

	private const FIELDS = [
		Keys::PAYUNI_EINVOICE_NO     => 'InvoiceNo',
		Keys::PAYUNI_EINVOICE_AMT    => 'TradeAmt',
		Keys::PAYUNI_EINVOICE_TIME   => 'InvoiceTime',
		Keys::PAYUNI_EINVOICE_TYPE   => 'InvoiceNotifyType',
		Keys::PAYUNI_EINVOICE_INFO   => 'InvoiceInfo',
		Keys::PAYUNI_EINVOICE_STATUS => 'InvoiceStatus',
	];

	public static function init(): void {
		add_action( self::CHECK_HOOK, [ self::class, 'check' ] );
		add_action( 'woocommerce_order_payment_status_changed', [ self::class, 'on_paid' ] );
	}

	/** 這筆付款要不要請 PAYUNi 開票；要的話先在訂單記下。送出付款前呼叫。 */
	public static function request( \WC_Order $order ): bool {
		$row = self::row( $order );
		if ( ! PayuniPayment::$einvoice_enabled ) {
			unset( $row['at'] );
			self::mark( $order, $row );
			return false;
		}
		$lock = IssueGuard::lock_name( $order->get_id() );
		// 拿不到鎖表示別的服務正在開這張單的發票，就不請 PAYUNi 開。
		if ( ! Lock::acquire_wait( $lock, 30, 20, 250 ) ) {
			return false;
		}
		try {
			$fresh = IssueGuard::fresh( $order );
			$row   = self::row( $fresh );
			unset( $row['at'], $row['failed'] );
			$ask = [] === InvoiceNumber::valid( $fresh );
			if ( $ask ) {
				$row['at'] = time();
			}
			self::mark( $order, $row );
			return $ask;
		} finally {
			Lock::release( $lock );
		}
	}

	/**
	 * 續扣、免跳轉沒有付款頁可填發票，送出付款前由這裡決定發票參數；空陣列代表不請 PAYUNi 開票。
	 * 買受人資料只有舊外掛記得時也不請它開，寫備註並列入核對。
	 *
	 * @return array<string,string>
	 */
	public static function direct_args( \WC_Order $order ): array {
		\Moksafowo\Compatibility\WpSubscription::fill_invoice_buyer( $order );
		$buyer = PayuniPayment::$einvoice_enabled && [] === InvoiceNumber::valid( $order ) ? LegacyOrderData::unread_buyer( $order ) : [];
		if ( ! $buyer ) {
			return self::request( $order ) ? PaymentRequest::renewal_invoice_args( $order ) : [];
		}
		self::mark( $order, array_diff_key( self::row( $order ), [ 'at' => 1 ] ) );
		if ( PaymentReview::add_legacy_buyer( $order ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: invoice details saved by the previous plugin, such as type and tax ID */
					__( 'PAYUNi was not asked to issue an invoice for this payment, because the invoice details were saved by another plugin: %s. After the payment succeeds, issue the invoice on this page or in the PAYUNi dashboard.', 'moksa-for-woocommerce' ),
					implode( ', ', $buyer )
				)
			);
		}
		return [];
	}

	/** 已請 PAYUNi 開票、還沒收到結果。 */
	public static function pending( \WC_Order $order ): bool {
		if ( empty( self::row( $order )['at'] ) || ! self::is_payuni( $order ) ) {
			return false;
		}
		$paid = $order->get_date_paid();
		// 店家手動改成已付款的沒有交易序號：PAYUNi 沒收到錢，不會開票。
		if ( $paid && '' === (string) $order->get_transaction_id() ) {
			return false;
		}
		// 還沒付款：付款頁或繳費帳號仍有效，顧客付了 PAYUNi 就會開票。
		return $paid ? time() - $paid->getTimestamp() < self::WAIT : $order->has_status( [ 'pending', 'on-hold' ] );
	}

	/** 自動開票被擋下時店家看不到訊息，寫一次備註，之後再檢查有沒有開好。 */
	public static function note_waiting( \WC_Order $order, string $message ): void {
		$row = self::row( $order );
		if ( ! empty( $row['noted'] ) || ! self::pending( $order ) ) {
			return;
		}
		self::mark( $order, [ 'noted' => 1 ] + $row );
		$order->add_order_note( $message );
		self::follow_up( $order );
	}

	public static function waiting_message( \WC_Order $order, string $provider ): string {
		if ( ! $order->get_date_paid() ) {
			return sprintf(
				/* translators: %s: e-invoice service name */
				__( 'PAYUNi will issue the invoice for this order when the customer pays, so no invoice was issued through %s. To issue one here now, first cancel the order or change its payment method.', 'moksa-for-woocommerce' ),
				InvoiceNumber::label( $provider )
			);
		}
		return sprintf(
			/* translators: %s: e-invoice service name */
			__( 'PAYUNi was asked to issue the invoice for this order and has not sent the result yet, so no invoice was issued through %s. This site waits for one day after the payment. After that, check the PAYUNi dashboard first, and issue the invoice here only if PAYUNi did not.', 'moksa-for-woocommerce' ),
			InvoiceNumber::label( $provider )
		);
	}

	/**
	 * 訂單變成已付款：曾經擋下自動開票的，要確認最後有沒有發票。
	 *
	 * @param mixed $order_id 訂單編號。
	 */
	public static function on_paid( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( $order instanceof \WC_Order && self::is_payuni( $order ) ) {
			self::follow_up( IssueGuard::fresh( $order ) );
		}
	}

	/**
	 * 付款滿一天的檢查。
	 *
	 * @param mixed $order_id 訂單編號。
	 */
	public static function check( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( $order instanceof \WC_Order ) {
			self::follow_up( $order );
		}
	}

	/** 已付款、該開卻還沒有發票。 */
	public static function lacks_invoice( \WC_Order $order ): bool {
		return $order->get_date_paid() && ! $order->has_status( [ 'cancelled', 'refunded', 'failed' ] ) && [] === InvoiceNumber::valid( $order );
	}

	/**
	 * 同時有效的發票，含 PAYUNi 多開的；只有一張就回空陣列。
	 *
	 * @return string[] 每一項是「服務名稱 發票號碼」。
	 */
	public static function duplicates( \WC_Order $order ): array {
		$list = array_map( static fn( array $row ): string => $row['label'] . ' ' . $row['number'], InvoiceNumber::valid( $order ) );
		foreach ( array_keys( self::list_meta( $order, Keys::PAYUNI_EINVOICE_EXTRA ) ) as $number ) {
			$list[] = InvoiceNumber::label( 'payuni' ) . ' ' . $number;
		}
		return count( $list ) > 1 ? $list : [];
	}

	/**
	 * 收到發票通知：記下號碼和狀態。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param array     $info  已驗章、已解密的通知內容。
	 * @return bool 有沒有新的內容；重複或過時的通知回 false。
	 */
	public static function apply_notice( \WC_Order $order, array $info ): bool {
		$lock = IssueGuard::lock_name( $order->get_id() );
		// 等不到鎖也要記，通知不一定會重送。
		$held = Lock::acquire_wait( $lock, 30, 20, 250 );
		try {
			return self::record( IssueGuard::fresh( $order ), $info );
		} finally {
			if ( $held ) {
				Lock::release( $lock );
			}
		}
	}

	private static function record( \WC_Order $order, array $info ): bool {
		$number     = (string) ( $info['InvoiceNo'] ?? '' );
		$status     = (string) ( $info['InvoiceStatus'] ?? '' );
		$old_number = (string) $order->get_meta( Keys::PAYUNI_EINVOICE_NO );
		$old_status = (string) $order->get_meta( Keys::PAYUNI_EINVOICE_STATUS );
		$seen       = self::list_meta( $order, Keys::PAYUNI_EINVOICE_NOTICES );
		$extra      = self::list_meta( $order, Keys::PAYUNI_EINVOICE_EXTRA );
		$same       = '' !== $number && $number === $old_number;
		// 同一張訂單換付款頁再付，付款單號不同，不算重送。
		$key = implode( '|', [ (string) ( $info['MerTradeNo'] ?? '' ), $number, $status ] );
		if ( in_array( $key, $seen, true ) || self::was_voided( $seen, $number ) || ( $same && in_array( $old_status, [ $status, '5' ], true ) ) ) {
			return false;
		}
		$seen[] = $key;
		$order->update_meta_data( Keys::PAYUNI_EINVOICE_NOTICES, $seen );

		$failed = '2' === $status;
		$void   = '5' === $status;
		$valid  = '' !== $old_number && ! in_array( $old_status, [ '2', '5' ], true );
		$issued = ! $failed && ! $void;
		$second = $valid && ! $same && $issued;
		if ( $second ) {
			$extra[ $number ] = array_intersect_key( $info, array_flip( self::FIELDS ) );
		} else {
			unset( $extra[ $number ] );
		}
		// 已開立的發票不會因為「失敗」通知，或別張發票的通知而失效。
		if ( ! $valid || ( $same && ! $failed ) ) {
			// 作廢的是訂單上這張時，換成還有效的另一張。
			self::store( $order, $void && $extra ? (array) array_pop( $extra ) : $info );
		}
		if ( $extra ) {
			$order->update_meta_data( Keys::PAYUNI_EINVOICE_EXTRA, $extra );
		} else {
			$order->delete_meta_data( Keys::PAYUNI_EINVOICE_EXTRA );
		}
		$row = $failed && ! $valid ? array_diff_key( self::row( $order ), [ 'at' => 1 ] ) + [ 'failed' => 1 ] : [];
		if ( $row ) {
			$order->update_meta_data( Keys::PAYUNI_EINVOICE_REQUESTED, $row );
		} else {
			$order->delete_meta_data( Keys::PAYUNI_EINVOICE_REQUESTED );
		}
		$order->save();
		$double = $issued ? self::duplicates( $order ) : [];
		$order->add_order_note(
			\Moksafowo\Order\Note::build(
				$double
					/* translators: %s: e-invoice services and invoice numbers */
					? sprintf( __( 'PAYUNi issued an invoice, so this order now has more than one valid invoice: %s. Void the one that is not needed.', 'moksa-for-woocommerce' ), implode( ', ', $double ) )
					: __( 'PAYUNi sent an e-invoice notice.', 'moksa-for-woocommerce' ),
				[
					__( 'Invoice number', 'moksa-for-woocommerce' ) => $number,
					__( 'Status code', 'moksa-for-woocommerce' ) => $status,
				]
			)
		);
		if ( $double ) {
			PaymentReview::add_extra_invoice( $order );
		}
		self::follow_up( $order );
		return true;
	}

	/** 擋下過自動開票、已付款的訂單：確定沒有發票就列入後台提醒，還在等的排到付款滿一天再看。 */
	private static function follow_up( \WC_Order $order ): void {
		$row = self::row( $order );
		if ( empty( $row['noted'] ) || ! self::is_payuni( $order ) || '' === (string) $order->get_transaction_id() || ! self::lacks_invoice( $order ) ) {
			return;
		}
		if ( ! self::pending( $order ) ) {
			PaymentReview::add_uninvoiced( $order, ! empty( $row['failed'] ) );
			return;
		}
		$args = [ $order->get_id() ];
		if ( function_exists( 'as_schedule_single_action' ) && ! as_next_scheduled_action( self::CHECK_HOOK, $args ) ) {
			as_schedule_single_action( $order->get_date_paid()->getTimestamp() + self::WAIT + MINUTE_IN_SECONDS, self::CHECK_HOOK, $args, 'moksa-for-woocommerce' );
		}
	}

	private static function store( \WC_Order $order, array $info ): void {
		foreach ( self::FIELDS as $key => $field ) {
			$order->update_meta_data( $key, (string) ( $info[ $field ] ?? '' ) );
		}
	}

	private static function was_voided( array $seen, string $number ): bool {
		foreach ( $seen as $key ) {
			if ( '' !== $number && str_ends_with( (string) $key, '|' . $number . '|5' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_payuni( \WC_Order $order ): bool {
		return str_starts_with( (string) $order->get_payment_method(), 'moksafowo_payuni' );
	}

	private static function list_meta( \WC_Order $order, string $key ): array {
		$value = $order->get_meta( $key );
		return is_array( $value ) ? $value : [];
	}

	private static function row( \WC_Order $order ): array {
		return self::list_meta( $order, Keys::PAYUNI_EINVOICE_REQUESTED );
	}

	private static function mark( \WC_Order $order, array $row ): void {
		if ( ! $row && ! self::row( $order ) ) {
			return;
		}
		if ( $row ) {
			$order->update_meta_data( Keys::PAYUNI_EINVOICE_REQUESTED, $row );
		} else {
			$order->delete_meta_data( Keys::PAYUNI_EINVOICE_REQUESTED );
		}
		$order->save_meta_data();
	}

	private function __construct() {}
}
