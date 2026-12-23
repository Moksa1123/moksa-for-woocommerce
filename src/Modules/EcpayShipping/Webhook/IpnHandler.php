<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\EcpayShipping\Webhook;

use Moksafowo\Modules\EcpayShipping\Api\Helper;
use Moksafowo\Modules\EcpayShipping\Operations\CreateOrder;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	public static function handle(): void {
		// 沒有 nonce，先驗 CheckMacValue 才動訂單；要用未清理的原始值驗，簽章才對得上。
		$raw = Input::all_post();

		if ( empty( $raw ) ) {
			status_header( 400 );
			echo 'Empty';
			exit;
		}

		if ( ! Helper::verify_check_mac_value( $raw ) ) {
			Helper::warn( 'shipping IPN CheckMacValue mismatch — rejected' );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'ECPay' );
			status_header( 400 );
			echo 'CheckMacValue mismatch';
			exit;
		}

		$posted = array_map(
			static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v,
			$raw
		);

		Helper::log( 'shipping IPN received', [ 'data' => $posted ] );

		$merchant_trade_no = isset( $posted['MerchantTradeNo'] ) ? wc_clean( wp_unslash( $posted['MerchantTradeNo'] ) ) : '';
		$order_id          = self::lookup_order_id( $merchant_trade_no );

		if ( ! $order_id ) {
			Helper::log( 'shipping IPN order_id not found', [ 'merchant_trade_no' => $merchant_trade_no ] );
			status_header( 404 );
			echo 'Order not found';
			exit;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			status_header( 404 );
			echo 'Order not loadable';
			exit;
		}

		$rtn_code     = (string) ( $posted['RtnCode'] ?? '' );
		$rtn_msg      = (string) ( $posted['RtnMsg'] ?? '' );
		$logistics_id = (string) ( $posted['AllPayLogisticsID'] ?? '' );
		// 選店地圖的參數也用同一套簽章，沒有這兩欄就不是貨態通知。
		if ( '' === $rtn_code || '' === $logistics_id ) {
			Helper::warn( 'shipping IPN without RtnCode / AllPayLogisticsID — rejected', [ 'order_id' => $order_id ] );
			status_header( 400 );
			echo 'Not a status notice';
			exit;
		}

		// 物流交易編號與廠商交易編號都要是這張訂單建過的。
		$record = null;
		foreach ( CreateOrder::get_records( $order ) as $r ) {
			$record_mtn = (string) ( $r['mtn'] ?? '' );
			if ( (string) ( $r['id'] ?? '' ) === $logistics_id && ( '' === $record_mtn || $record_mtn === $merchant_trade_no ) ) {
				$record = $r;
				break;
			}
		}
		if ( null === $record ) {
			Helper::warn( 'shipping IPN for a shipment this order never created — rejected', [ 'order_id' => $order_id ] );
			status_header( 400 );
			echo 'Unknown shipment';
			exit;
		}

		$order->update_meta_data( Keys::ECPAY_LOGISTIC_ID, $logistics_id );

		$previous = (string) ( $record['rtn_code'] ?? '' );
		CreateOrder::update_record_status( $order, $logistics_id, $rtn_code, $rtn_msg );
		if ( $previous === $rtn_code ) {
			$order->save();
			echo '1|OK';
			exit;
		}

		do_action( 'moksafowo_ecpay_shipping_status_received', $order, $rtn_code, $rtn_msg );

		if ( ! \Moksafowo\Modules\Shipping\Webhook\AbstractStatusMapper::wrote_note( $order ) ) {
			$order->add_order_note(
				\Moksafowo\Order\Note::build(
					__( 'ECPay shipping status update', 'moksa-for-woocommerce' ),
					[
						__( 'Shipping status', 'moksa-for-woocommerce' ) => $rtn_msg,
						__( 'ECPay shipping ID', 'moksa-for-woocommerce' ) => $logistics_id,
						__( 'Status code', 'moksa-for-woocommerce' )     => $rtn_code,
					]
				)
			);
		}

		$order->save();

		echo '1|OK';
		exit;
	}

	private static function lookup_order_id( string $merchant_trade_no ): ?int {
		if ( '' === $merchant_trade_no ) {
			return null;
		}

		// MTN：前綴＋訂單 ID（至少 6 位）＋R＋hex［＋T溫層］
		if ( preg_match( '/^[A-Za-z]+(\d{6,})R[a-f0-9]+(?:T\d)?$/', $merchant_trade_no, $m ) ) {
			$order_id = (int) ltrim( $m[1], '0' );
			if ( $order_id > 0 && wc_get_order( $order_id ) ) {
				return $order_id;
			}
		}

		$found = \Moksafowo\Order\Lookup::orders(
			[
				'limit'                            => 1,
				'status'                           => 'all',
				\Moksafowo\Order\Lookup::QUERY_VAR => [
					'key'   => Keys::ECPAY_LOGISTIC_MERCHANT_TRADE_NO,
					'value' => $merchant_trade_no,
				],
			]
		);
		if ( ! empty( $found ) ) {
			$order = $found[0];
			return $order instanceof \WC_Order ? $order->get_id() : null;
		}

		$candidates = \Moksafowo\Order\Lookup::orders(
			[
				'limit'                            => 5,
				'status'                           => 'all',
				\Moksafowo\Order\Lookup::QUERY_VAR => [
					'key'     => Keys::ECPAY_LOGISTIC_RECORDS,
					'value'   => $merchant_trade_no,
					'compare' => 'LIKE',
				],
			]
		);
		foreach ( $candidates as $candidate ) {
			$records = $candidate->get_meta( Keys::ECPAY_LOGISTIC_RECORDS );
			if ( ! is_array( $records ) ) {
				continue;
			}
			foreach ( $records as $r ) {
				if ( ( $r['mtn'] ?? '' ) === $merchant_trade_no ) {
					return (int) $candidate->get_id();
				}
			}
		}
		return null;
	}
}
