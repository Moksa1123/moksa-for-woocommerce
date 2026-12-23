<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayInvoice\Operations;

use Moksafowo\Modules\SmilepayInvoice\Api\Helper;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class Issue {


	public static function run( \WC_Order $order ): array {
		return \Moksafowo\Modules\Shared\Invoice\IssueGuard::run( $order, 'smilepay', static fn( \WC_Order $o ): array => self::issue( $o ) );
	}

	private static function issue( \WC_Order $order ): array {
		$existing = (string) $order->get_meta( Keys::SMILEPAY_INVOICE_NUMBER );
		if ( '' !== $existing ) {
			return [
				'ok'      => false,
				'message' => __( 'This order already has an invoice, so another cannot be issued.', 'moksa-for-woocommerce' ),
			];
		}

		$type = (string) $order->get_meta( Keys::INVOICE_TYPE );
		if ( '' === $type ) {
			return [
				'ok'      => false,
				'message' => __( 'No invoice type is set on this order.', 'moksa-for-woocommerce' ),
			];
		}

		$args = self::build_args( $order );

		if ( 0 === (int) $args['AllAmount'] ) {
			$order->update_meta_data( Keys::SMILEPAY_INVOICE_NUMBER, 'zero' );
			$order->add_order_note( __( 'The order total is 0, so no SmilePay invoice was issued.', 'moksa-for-woocommerce' ) );
			$order->save();
			return [
				'ok'             => true,
				'message'        => __( 'The order total is 0, so nothing was issued.', 'moksa-for-woocommerce' ),
				'invoice_number' => 'zero',
			];
		}
		if ( (int) $args['AllAmount'] < 0 ) {
			$order->update_meta_data( Keys::SMILEPAY_INVOICE_NUMBER, 'negative' );
			$order->add_order_note( __( 'The order total is negative, so a SmilePay invoice cannot be issued.', 'moksa-for-woocommerce' ) );
			$order->save();
			return [
				'ok'             => false,
				'message'        => __( 'The order total is negative, so nothing can be issued.', 'moksa-for-woocommerce' ),
				'invoice_number' => 'negative',
			];
		}

		foreach ( [ 'Description', 'Quantity', 'UnitPrice', 'Unit', 'Amount' ] as $k ) {
			if ( isset( $args[ $k ] ) && is_array( $args[ $k ] ) ) {
				$args[ $k ] = implode( '|', $args[ $k ] );
			}
		}

		Helper::log(
			'issue request',
			[
				'order_id'     => $order->get_id(),
				'order_id_str' => $args['orderid'],
			]
		);

		$result = Helper::post( Helper::PATH_ISSUE, $args );

		if ( ! $result['ok'] ) {
			$msg = sprintf(
				/* translators: 1: error message, 2: status code */
				__( 'The SmilePay invoice could not be issued: %1$s (%2$s)', 'moksa-for-woocommerce' ),
				$result['message'] ?? '',
				$result['status'] ?? ''
			);
			$order->add_order_note( $msg );
			$order->save();
			return [
				'ok'      => false,
				'message' => $msg,
			];
		}

		$data       = $result['data'] ?? [];
		$invoice_no = (string) ( $data['InvoiceNumber'] ?? '' );
		$random     = (string) ( $data['RandomNumber'] ?? '' );
		$inv_date   = (string) ( $data['InvoiceDate'] ?? '' );
		$inv_time   = (string) ( $data['InvoiceTime'] ?? '' );

		if ( '' === $invoice_no ) {
			$order->add_order_note( __( 'SmilePay reported success but returned no invoice number. Please check the SmilePay dashboard.', 'moksa-for-woocommerce' ) );
			$order->save();
			return [
				'ok'      => false,
				'message' => 'no invoice number returned',
			];
		}

		$issue_at = '';
		if ( '' !== $inv_date ) {
			try {
				$dt = new \DateTime( str_replace( '/', '-', $inv_date ) );
				if ( '' !== $inv_time ) {
					$tparts = explode( ':', $inv_time );
					if ( count( $tparts ) === 3 ) {
						$dt->setTime( (int) $tparts[0], (int) $tparts[1], (int) $tparts[2] );
					}
				}
				$issue_at = $dt->format( 'Y-m-d H:i:s' );
			} catch ( \Throwable $e ) {
				$issue_at = current_time( 'mysql' );
			}
		} else {
			$issue_at = current_time( 'mysql' );
		}

		$order->update_meta_data( Keys::SMILEPAY_INVOICE_NUMBER, $invoice_no );
		$order->update_meta_data( Keys::INVOICE_PROVIDER, 'smilepay' );
		$order->update_meta_data( Keys::SMILEPAY_INVOICE_RANDOM, $random );
		$order->update_meta_data( Keys::SMILEPAY_INVOICE_DATE, $issue_at );
		$order->update_meta_data( Keys::SMILEPAY_INVOICE_ORDER_ID, (string) $args['orderid'] );
		$order->delete_meta_data( Keys::SMILEPAY_INVOICE_SCHEDULED_AT );

		$order->add_order_note(
			sprintf(
			/* translators: 1: invoice number, 2: random number, 3: create time */
				__( 'SmilePay invoice issued — number %1$s, random code %2$s (%3$s)', 'moksa-for-woocommerce' ),
				$invoice_no,
				$random,
				$issue_at
			)
		);
		$order->save();

		return [
			'ok'             => true,
			'message'        => $invoice_no,
			'invoice_number' => $invoice_no,
		];
	}

	/**
	 * 載具欄位。自然人憑證、手機條碼的 CarrierID 和 CarrierID2 都帶載具號碼，照速買配規格。
	 * 紙本或不認得的載具回空陣列，由呼叫端改寄送地址。
	 *
	 * @return array<string,string>
	 */
	public static function carrier_args( string $carrier, string $cnum ): array {
		switch ( $carrier ) {
			case 'member':  // SmilePay 會員載具
				return [ 'CarrierType' => 'EJ0113' ];
			case 'cert':    // 自然人憑證
				return [
					'CarrierType' => 'CQ0001',
					'CarrierID'   => $cnum,
					'CarrierID2'  => $cnum,
				];
			case 'mobile':  // 手機條碼
				return [
					'CarrierType' => '3J0002',
					'CarrierID'   => $cnum,
					'CarrierID2'  => $cnum,
				];
			default:
				return [];
		}
	}

	private static function build_args( \WC_Order $order ): array {
		$now = new \DateTime( 'now', new \DateTimeZone( 'Asia/Taipei' ) );

		$tw_address = \Moksafowo\Modules\Address\ChineseAddress::billing( $order );
		if ( 'TW' === $order->get_billing_country() || ( '' === $order->get_billing_country() && '' !== $tw_address ) ) {
			$buyer_address = '台灣' . $tw_address;
		} else {
			$buyer_country = WC()->countries->countries[ $order->get_billing_country() ] ?? $order->get_billing_country();
			$buyer_states  = WC()->countries->get_states( $order->get_billing_country() );
			$buyer_state   = $buyer_states[ $order->get_billing_state() ] ?? $order->get_billing_state();
			$buyer_address = $buyer_country . $buyer_state . $order->get_billing_city() . $order->get_billing_address_1() . $order->get_billing_address_2();
		}
		$buyer_name = trim( $order->get_billing_last_name() . $order->get_billing_first_name() );

		$total = (int) round( (float) $order->get_total() - (float) $order->get_total_refunded(), 0 );

		$args = [
			'Grvc'               => Helper::grvc(),
			'Verify_key'         => Helper::verify_key(),
			'InvoiceDate'        => $now->format( 'Y/m/d' ),
			'InvoiceTime'        => $now->format( 'H:i:s' ),
			'TrackSystemID'      => Helper::track_system_id(),
			'Intype'             => '07',  // 07 = 一般稅額
			'TaxType'            => '1',
			'DonateMark'         => '0',
			'LoveKey'            => '',
			'orderid'            => Helper::generate_order_id( $order->get_id() ),
			'MainRemark'         => '',
			'Certificate_Remark' => '#' . $order->get_order_number(),

			'Description'        => [],
			'Quantity'           => [],
			'UnitPrice'          => [],
			'Unit'               => [],
			'Amount'             => [],
			'AllAmount'          => $total,

			'Name'               => $buyer_name,
			'Address'            => '',  // 選填，只有紙本與統編發票才送（下面設定）
			'Phone'              => \Moksafowo\Modules\Shared\Invoice\BuyerPhone::digits( (string) $order->get_billing_phone() ),
			'Email'              => $order->get_billing_email(),
		];

		$type    = (string) $order->get_meta( Keys::INVOICE_TYPE );
		$carrier = (string) $order->get_meta( Keys::INVOICE_CARRIER_TYPE );
		$cnum    = (string) $order->get_meta( Keys::INVOICE_CARRIER_NUM );

		switch ( $type ) {
			case 'b2c_carrier':
				$carrier_args = self::carrier_args( $carrier, $cnum );
				$args         = array_merge( $args, [] === $carrier_args ? [ 'Address' => $buyer_address ] : $carrier_args );
				break;
			case 'b2b':
				$args['Address']  = $buyer_address;
				$args['Buyer_id'] = (string) $order->get_meta( Keys::INVOICE_BUYER_UBN );
				$args['UnitTAX']  = 'Y';
				$buyer_company    = (string) $order->get_meta( Keys::INVOICE_BUYER_NAME );
				if ( '' !== $buyer_company ) {
					$args['CompanyName'] = $buyer_company;
				}
				break;
			case 'b2c_donate':
				$args['DonateMark'] = '1';
				$args['LoveKey']    = (string) $order->get_meta( Keys::INVOICE_LOVE_CODE );
				break;
		}

		$total_refunded = (float) $order->get_total_refunded();
		foreach ( $order->get_items( [ 'line_item' ] ) as $item ) {
			$item_total      = (float) $item->get_total();
			$item_refunded   = (float) $order->get_total_refunded_for_item( $item->get_id(), $item->get_type() );
			$total_refunded -= $item_refunded;
			$line_total      = $item_total - $item_refunded;
			$qty             = $item->get_quantity() + $order->get_qty_refunded_for_item( $item->get_id(), $item->get_type() );
			if ( 0.0 === $line_total && 0 === $qty ) {
				continue;
			}
			$args['Description'][] = mb_substr( str_replace( '|', '', (string) $item->get_name() ), 0, 80 );
			$args['Quantity'][]    = $qty <= 0 ? 1 : (string) $qty;
			$args['Amount'][]      = $line_total;
		}

		$shipping_fee    = (float) $order->get_shipping_total() - (float) $order->get_total_shipping_refunded();
		$total_refunded -= (float) $order->get_total_shipping_refunded();
		if ( 0.0 !== $shipping_fee ) {
			$args['Description'][] = __( 'Shipping', 'moksa-for-woocommerce' );
			$args['Quantity'][]    = '1';
			$args['Amount'][]      = $shipping_fee;
		}

		// AllAmount 含費用項目，明細不列會驗算錯誤（-10066）。
		foreach ( $order->get_items( [ 'fee' ] ) as $fee ) {
			$fee_refunded    = (float) $order->get_total_refunded_for_item( $fee->get_id(), 'fee' );
			$total_refunded -= $fee_refunded;
			$fee_total       = (float) $fee->get_total() - $fee_refunded;
			if ( 0.0 === $fee_total ) {
				continue;
			}
			$args['Description'][] = mb_substr( str_replace( '|', '', (string) $fee->get_name() ), 0, 80 );
			$args['Quantity'][]    = '1';
			$args['Amount'][]      = $fee_total;
		}

		if ( 0.0 !== $total_refunded ) {
			$args['Description'][] = __( 'Refund', 'moksa-for-woocommerce' );
			$args['Quantity'][]    = '1';
			$args['Amount'][]      = -$total_refunded;
		}

		foreach ( $args['Description'] as $i => $name ) {
			$amt                     = (float) $args['Amount'][ $i ];
			$count                   = (float) $args['Quantity'][ $i ];
			$price                   = $count > 0 ? round( $amt / $count, 6 ) : 0;
			$args['UnitPrice'][ $i ] = (string) $price;
			$args['Amount'][ $i ]    = (string) (int) round( $count * $price, 0 );
			$args['Quantity'][ $i ]  = (string) $count;
			$args['Unit'][ $i ]      = '件'; // 送給財政部的品項單位，不隨網站語系變動。
		}

		$args['MainRemark']         = mb_substr( $args['MainRemark'], 0, 100 );
		$args['Certificate_Remark'] = mb_substr( $args['Certificate_Remark'], 0, 30 );

		return $args;
	}
}
