<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Paynow\Api;

use Moksafowo\Http\Response;
use Moksafowo\Order\Lookup;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	private const PAY_TYPES = [
		'moksafowo_paynow_credit'             => '01',
		'moksafowo_paynow_webatm'             => '02',
		'moksafowo_paynow_atm'                => '03',
		'moksafowo_paynow_ibon'               => '05',
		'moksafowo_paynow_famiport'           => '05',
		'moksafowo_paynow_icash'              => '05',
		'moksafowo_paynow_unionpay'           => '09',
		'moksafowo_paynow_cvs'                => '10',
		'moksafowo_paynow_credit_installment' => '11',
	];

	private const IMMEDIATE_TYPES = [ '01', '02', '09', '11' ];

	public static function handle(): void {
		// 外部伺服器帶不了 nonce；改狀態前先驗 PassCode。
		$post   = Input::all_post();
		$source = [] !== $post ? $post : Input::all_get();

		if ( empty( $source ) || ! is_array( $source ) ) {
			Helper::warn( 'callback empty — rejected' );
			self::reply( 400, 'EMPTY' );
		}

		$posted = array_map(
			static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v,
			$source
		);

		// 驗 PassCode 前內容不可信，只記欄位名稱。
		Helper::log( 'callback received', [ 'fields' => array_map( 'sanitize_key', array_keys( $posted ) ) ] );

		$order_no   = self::pick( $posted, [ 'OrderNo' ] );
		$total      = self::pick( $posted, [ 'TotalPrice' ] );
		$pay_type   = self::pick( $posted, [ 'PayType' ] );
		$tran       = self::pick( $posted, [ 'TranStatus' ] );
		$pass_code  = self::pick( $posted, [ 'PassCode' ] );
		$buysafe_no = self::pick( $posted, [ 'BuysafeNo', 'BuySafeNo' ] );

		if ( '' === $order_no || '' === $pass_code || '' === $pay_type ) {
			Helper::warn( 'callback missing OrderNo / PassCode / PayType — rejected' );
			self::reply( 400, 'MISSING' );
		}

		$order_id = Helper::parse_order_id( $order_no );
		if ( ! $order_id ) {
			$order_id = Lookup::by_meta( Keys::PAYNOW_ORDER_NO, $order_no );
		}
		if ( ! $order_id ) {
			Helper::log( 'callback order not found', [ 'order_no' => $order_no ] );
			self::reply( 404, 'ORDER_NOT_FOUND' );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			self::reply( 404, 'ORDER_NOT_LOADABLE' );
		}

		// PayType 不在簽章範圍，四欄 PassCode 顧客又看得到：不檢查的話可以自己送別種付款方式的取號通知。
		$expected_type = self::PAY_TYPES[ $order->get_payment_method() ] ?? '';
		if ( '' === $expected_type || $expected_type !== $pay_type ) {
			Helper::warn(
				'callback PayType does not match the order payment method — rejected',
				[
					'order_no' => $order_no,
					'pay_type' => $pay_type,
				]
			);
			self::reply( 400, 'PAYTYPE_MISMATCH' );
		}

		$is_success = 'S' === strtoupper( $tran );

		if ( ! self::verify_pass_code( $pay_type, $order_no, $total, $tran, $is_success, $pass_code ) ) {
			Helper::log(
				'callback PassCode mismatch — possible forgery',
				[
					'order_no' => $order_no,
					'pay_type' => $pay_type,
				]
			);
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'PayNow' );
			self::reply( 400, 'PASSCODE_MISMATCH' );
		}

		if ( '05' === $pay_type && $is_success ) {
			$pass_code2 = self::pick( $posted, [ 'PassCode2' ] );
			$email      = (string) $order->get_billing_email();
			// 沒帶或不符一律拒絕。
			if ( '' === $pass_code2 || '' === $email
				|| ! Signature::verify( Signature::make_pass_code2( $pass_code, $email ), $pass_code2 ) ) {
				Helper::warn( 'callback PassCode2 mismatch — rejected', [ 'order_no' => $order_no ] );
				self::reply( 400, 'PASSCODE2_MISMATCH' );
			}
		}

		$order = \Moksafowo\Modules\Shared\Gateways\PaidOrder::take_turn( $order );
		// 收過、之後退款的那筆又來通知（成功、失敗都算）：不動訂單。
		if ( \Moksafowo\Modules\Shared\Gateways\PaidOrder::is_closed( $order, $buysafe_no ) ) {
			self::reply( 200, 'OK' );
		}
		// 已收到一筆錢、等店家核對的單，別筆沒付成或取號的通知不影響它。
		if ( ! $is_success && \Moksafowo\Modules\Shared\Gateways\PaidOrder::holds_other_payment( $order, $buysafe_no ) ) {
			Helper::log( 'callback for another unpaid trade on an order held for review — order not changed', [ 'order_id' => $order->get_id() ] );
			self::reply( 200, 'OK' );
		}
		// 晚到的通知只留備註，不覆寫交易資料（退款要用原本那筆）。
		if ( $order->is_paid() && ! $is_success ) {
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::late_failure( $order, 'PayNow', Helper::is_sandbox() );
			$order->add_order_note(
				sprintf(
					/* translators: %s: PayNow transaction status */
					__( 'A late PayNow notice (status %s) arrived for an order that is already paid. The order was left unchanged.', 'moksa-for-woocommerce' ),
					'' !== $tran ? $tran : '-'
				)
			);
			self::reply( 200, 'OK' );
		}

		if ( ! $is_success && ! \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::applies( $order, 'PayNow', \Moksafowo\Modules\Shared\Gateways\UnpaidNotice::latest( $order, Keys::PAYNOW_ORDER_NO ), $order_no, '' !== $tran ? $tran : $pay_type ) ) {
			self::reply( 200, 'OK' );
		}

		$unpaid = $is_success && self::is_unpaid_number( $order );
		if ( $is_success && ! $unpaid && \Moksafowo\Modules\Shared\Gateways\PaidOrder::second_payment( $order, 'PayNow', $buysafe_no, Helper::is_sandbox() ) ) {
			self::reply( 200, 'OK' );
		}

		// 取號後訂單金額可能被改過。
		$differs = $is_success && (int) $total !== (int) ceil( (float) $order->get_total() );
		if ( $differs && ! $order->is_paid() ) {
			// 退款用的是這個欄位，要指向真的收到錢的那筆。
			$order->update_meta_data( Keys::PAYNOW_BUYSAFE_NO, $buysafe_no );
			\Moksafowo\Modules\Shared\Gateways\PaidOrder::hold_mismatch(
				$order,
				$buysafe_no,
				sprintf(
					/* translators: 1: paid amount, 2: order total */
					__( 'PayNow reported a payment of %1$s, which does not match the order total of %2$s. Please check the payment before fulfilling the order.', 'moksa-for-woocommerce' ),
					(int) $total,
					$order->get_total()
				),
				Helper::is_sandbox(),
				(float) $total
			);
			self::reply( 200, 'OK' );
		}

		self::write_common_meta( $order, $order_no, $pay_type, $tran, $buysafe_no, $posted );
		self::write_paytype_meta( $order, $pay_type, $posted );
		self::apply_status( $order, $pay_type, $is_success, $posted );
		$order->save();
		if ( $unpaid && $differs ) {
			// 店家先改成已付款，錢現在才收到：金額不符要提醒。
			\Moksafowo\Modules\Shared\Gateways\PaidOrder::amount_mismatch( $order, 'PayNow', $buysafe_no, (int) $total );
		}

		\Moksafowo\Modules\Shared\Email\PaymentInfoEmailDispatcher::maybe_dispatch( $order );

		self::reply( 200, 'OK' );
	}

	private static function verify_pass_code(
		string $pay_type,
		string $order_no,
		string $total,
		string $tran,
		bool $is_success,
		string $actual
	): bool {
		$web_no = Helper::web_no();
		$pass   = Helper::trade_password();
		if ( '' === $web_no || '' === $pass ) {
			return false;
		}

		$total = (string) (int) $total;

		$base = [ $web_no, $order_no, $total, $pass ];

		if ( in_array( $pay_type, self::IMMEDIATE_TYPES, true ) ) {
			$expected = Signature::make( ...array_merge( $base, [ strtoupper( $tran ) ] ) );
			return Signature::verify( $expected, $actual );
		}

		// 成功通知一定是五欄；四欄的值顧客看得到，接受的話任何人都能送「付款成功」。
		if ( $is_success ) {
			$with_status = Signature::make( ...array_merge( $base, [ strtoupper( $tran ) ] ) );
			return Signature::verify( $with_status, $actual );
		}
		$four = Signature::make( ...$base );
		return Signature::verify( $four, $actual );
	}

	/** 店家手動改成已付款，但訂單上那筆只取過號或沒付成：之後收到的另一筆不是重複付款。看不出來的當成付過。 */
	private static function is_unpaid_number( \WC_Order $order ): bool {
		$number = (string) $order->get_transaction_id();
		return ! Helper::is_sandbox() && $order->is_paid() && '' !== $number && $number === (string) $order->get_meta( Keys::PAYNOW_BUYSAFE_NO )
			&& 'S' !== (string) $order->get_meta( Keys::PAYNOW_TRAN_STATUS )
			&& ! isset( \Moksafowo\Modules\Shared\Gateways\TradeLog::all( $order )[ $number ] );
	}

	private static function write_common_meta(
		\WC_Order $order,
		string $order_no,
		string $pay_type,
		string $tran,
		string $buysafe_no,
		array $posted
	): void {
		$order->update_meta_data( Keys::PAYNOW_ORDER_NO, $order_no );
		$order->update_meta_data( Keys::PAYNOW_PAY_TYPE, $pay_type );
		if ( '' !== $tran ) {
			$order->update_meta_data( Keys::PAYNOW_TRAN_STATUS, strtoupper( $tran ) );
		}
		if ( '' !== $buysafe_no ) {
			$order->update_meta_data( Keys::PAYNOW_BUYSAFE_NO, $buysafe_no );
			$order->set_transaction_id( $buysafe_no );
		}
		$new_date = self::pick( $posted, [ 'NewDate' ] );
		if ( '' !== $new_date ) {
			$order->update_meta_data( Keys::PAYNOW_NEW_DATE, $new_date );
		}
		$err = self::pick( $posted, [ 'ErrDesc' ] );
		if ( '' !== $err ) {
			$order->update_meta_data( Keys::PAYNOW_ERR_DESC, $err );
		}
		$note1 = self::pick( $posted, [ 'Note1' ] );
		$note2 = self::pick( $posted, [ 'Note2' ] );
		if ( '' !== $note1 || '' !== $note2 ) {
			$order->update_meta_data( Keys::PAYNOW_NOTE, trim( $note1 . ' ' . $note2 ) );
		}
	}

	private static function write_paytype_meta( \WC_Order $order, string $pay_type, array $posted ): void {
		switch ( $pay_type ) {
			case '01':
			case '11':
				$last4 = self::pick( $posted, [ 'pan_no4' ] );
				if ( '' !== $last4 ) {
					$order->update_meta_data( Keys::PAYNOW_CARD_LAST4, $last4 );
				}
				$foreign = self::pick( $posted, [ 'Card_Foreign' ] );
				if ( '' !== $foreign ) {
					$order->update_meta_data( Keys::PAYNOW_CARD_FOREIGN, $foreign );
				}
				$inst = self::pick( $posted, [ 'installment' ] );
				if ( '' !== $inst ) {
					$order->update_meta_data( Keys::PAYNOW_INSTALLMENT, $inst );
				}
				break;

			case '03':
				$atm = self::code( self::pick( $posted, [ 'ATMNo' ] ) );
				if ( '' !== $atm ) {
					$order->update_meta_data( Keys::PAYNOW_ATM_NO, $atm );
				}
				$bank = self::code( self::pick( $posted, [ 'BankCode' ] ) );
				if ( '' !== $bank ) {
					$order->update_meta_data( Keys::PAYNOW_ATM_BANK_CODE, $bank );
				}
				$branch = self::code( self::pick( $posted, [ 'BranchCode' ] ) );
				if ( '' !== $branch ) {
					$order->update_meta_data( Keys::PAYNOW_ATM_BRANCH_CODE, $branch );
				}
				$due = self::pick( $posted, [ 'DueDate' ] );
				if ( '' !== $due ) {
					$order->update_meta_data( Keys::PAYNOW_ATM_DUE_DATE, $due );
				}
				break;

			case '10':
				foreach ( [
					'BarCode1' => Keys::PAYNOW_BARCODE_1,
					'BarCode2' => Keys::PAYNOW_BARCODE_2,
					'BarCode3' => Keys::PAYNOW_BARCODE_3,
				] as $f => $k ) {
					$v = self::code( self::pick( $posted, [ $f ] ) );
					if ( '' !== $v ) {
						$order->update_meta_data( $k, $v );
					}
				}
				$due = self::pick( $posted, [ 'DueDate' ] );
				if ( '' !== $due ) {
					$order->update_meta_data( Keys::PAYNOW_BARCODE_DUE_DATE, $due );
				}
				break;

			case '05':
				$ibon = self::code( self::pick( $posted, [ 'IBONNO' ] ) );
				if ( '' !== $ibon ) {
					$order->update_meta_data( Keys::PAYNOW_IBON_NO, $ibon );
				}
				$fami = self::code( self::pick( $posted, [ 'FamiPortNo' ] ) );
				if ( '' !== $fami ) {
					$order->update_meta_data( Keys::PAYNOW_FAMIPORT_NO, $fami );
				}
				$icash = self::code( self::pick( $posted, [ 'icashpayno' ] ) );
				if ( '' !== $icash ) {
					$order->update_meta_data( Keys::PAYNOW_ICASH_NO, $icash );
				}
				$icash_url = esc_url_raw( self::pick( $posted, [ 'icashpayurl' ] ), [ 'https' ] );
				if ( '' !== $icash_url ) {
					$order->update_meta_data( Keys::PAYNOW_ICASH_PAY_URL, $icash_url );
				}
				$code_type = self::pick( $posted, [ 'CodeType' ] );
				if ( '' !== $code_type ) {
					$order->update_meta_data( Keys::PAYNOW_CODE_TYPE, $code_type );
				}
				$due = self::pick( $posted, [ 'DueDate' ] );
				if ( '' !== $due ) {
					$order->update_meta_data( Keys::PAYNOW_CODE_DUE_DATE, $due );
				}
				break;
		}
	}

	/** 只收英數字：取號通知的 PassCode 顧客看得到，不合格式的值不寫進訂單。 */
	private static function code( string $value ): string {
		return 1 === preg_match( '/^[A-Za-z0-9-]{1,30}$/', $value ) ? $value : '';
	}

	private static function apply_status( \WC_Order $order, string $pay_type, bool $is_success, array $posted ): void {
		$label = self::pay_type_label( $pay_type );

		if ( $is_success ) {
			// 重送的成功通知不再重複寫備註。
			if ( $order->is_paid() ) {
				\Moksafowo\Modules\Shared\Gateways\PaidOrder::received_after_paid( $order, (string) $order->get_transaction_id(), (float) self::pick( $posted, [ 'TotalPrice' ] ) );
			} elseif ( \Moksafowo\Modules\Shared\Gateways\PaidOrder::complete( $order, (string) $order->get_meta( Keys::PAYNOW_BUYSAFE_NO ) ) ) {
				$order->add_order_note(
					sprintf(
					/* translators: %s: payment type */
						__( 'PayNow payment completed — %s', 'moksa-for-woocommerce' ),
						$label
					)
				);
			}
			return;
		}

		$err = self::pick( $posted, [ 'ErrDesc' ] );

		if ( ! in_array( $pay_type, self::IMMEDIATE_TYPES, true ) && '' === $err ) {
			$order->update_status(
				'on-hold',
				sprintf(
				/* translators: %s: payment type */
					__( 'PayNow issued the %s payment details and is waiting for the customer to pay.', 'moksa-for-woocommerce' ),
					$label
				)
			);
			return;
		}

		$order->update_status(
			'failed',
			sprintf(
			/* translators: 1: payment type, 2: error */
				__( 'The PayNow %1$s payment failed: %2$s', 'moksa-for-woocommerce' ),
				$label,
				'' !== $err ? $err : __( 'No reason given', 'moksa-for-woocommerce' )
			)
		);
	}

	private static function pick( array $src, array $keys ): string {
		foreach ( $keys as $k ) {
			if ( isset( $src[ $k ] ) && '' !== (string) $src[ $k ] ) {
				return sanitize_text_field( (string) $src[ $k ] );
			}
		}
		return '';
	}

	private static function pay_type_label( string $type ): string {
		return \Moksafowo\Modules\Paynow\PaymentTypeCatalog::label( $type, $type );
	}

	private static function reply( int $status, string $body ): void {
		Response::send_plain( $status, $body );
	}
}
