<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\CustomerService;

use Moksafowo\Modules\OrderLookup\SearchableKeys;

defined( 'ABSPATH' ) || exit;

/** 顧客視角的訂單摘要，只回去敏欄位；不重用後台的 OrderDetails（店家視角、含敏感欄位）。 */
final class CustomerView {

	/** @return array<string,mixed>|null */
	public static function summary( int $order_id ): ?array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return null;
		}

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'name' => (string) $item->get_name(),
				'qty'  => (int) $item->get_quantity(),
			);
		}

		$paid = $order->is_paid();
		$data = array(
			'number'         => (string) $order->get_order_number(),
			'status'         => wc_get_order_status_name( $order->get_status() ),
			'date'           => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y-m-d' ) : '',
			'total'          => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
			'paid'           => $paid,
			'items'          => $items,
			'payment_method' => (string) $order->get_payment_method_title(),
		);

		// 未付款且沒取消／失敗／退款時才回繳費資訊。
		$awaiting = ! $paid && ! $order->has_status( [ 'cancelled', 'failed', 'refunded' ] );
		$pay_rows = $awaiting ? \Moksafowo\Modules\Shared\Frontend\PaymentInfoBox::rows( $order ) : [];
		foreach ( $pay_rows as $pay_row ) {
			if ( '' !== (string) ( $pay_row['value'] ?? '' ) ) {
				$data['payment_info'][] = [
					'label' => (string) ( $pay_row['label'] ?? '' ),
					'value' => (string) $pay_row['value'],
				];
			}
		}
		if ( $awaiting && empty( $data['payment_info'] ) ) {
			$atm = SearchableKeys::field_value( $order, 'atm' );
			$cvs = SearchableKeys::field_value( $order, 'cvs' );
			if ( '' !== $atm ) {
				$data['atm_code'] = $atm;
			}
			if ( '' !== $cvs ) {
				$data['cvs_code'] = $cvs;
			}
		}

		$ship_method = '';
		foreach ( $order->get_shipping_methods() as $method ) {
			$ship_method = (string) $method->get_method_title();
			break;
		}
		if ( '' !== $ship_method ) {
			$data['shipping_method'] = $ship_method;
		}
		// 優先給顧客查得到的號碼；拿不到才退回內部編號並標成參考編號，不冒充物流單號。
		$method_id = '';
		foreach ( $order->get_shipping_methods() as $method ) {
			$method_id = (string) $method->get_method_id();
			break;
		}
		// 外部系統寫回單號的訂單可能沒選運送方式，method_id 為空仍要問各物流有沒有單號。
		$entries = (array) apply_filters( 'moksafowo_shipping_tracking_entries', [], $order, $method_id );
		$entry   = is_array( $entries[0] ?? null ) ? $entries[0] : [];
		if ( '' !== (string) ( $entry['tracking_no'] ?? '' ) ) {
			$data['shipping_number']  = (string) $entry['tracking_no'];
			$data['shipping_carrier'] = (string) ( $entry['carrier'] ?? '' );
			if ( str_starts_with( (string) ( $entry['url'] ?? '' ), 'https://' ) ) {
				$data['tracking_url'] = (string) $entry['url'];
			}
		} else {
			$ship_no = SearchableKeys::field_value( $order, 'shipping' );
			if ( '' !== $ship_no ) {
				$data['shipping_number']   = $ship_no;
				$data['shipping_internal'] = true;
			}
		}

		// 不回買受人與載具明細；已作廢的不當成已開立。
		$inv = \Moksafowo\Modules\Shared\Invoice\InvoiceNumber::of( $order );
		if ( '' !== $inv['number'] && ! $inv['voided'] ) {
			$data['invoice_number'] = $inv['number'];
			$data['invoice_issued'] = true;
		}

		return $data;
	}
}
