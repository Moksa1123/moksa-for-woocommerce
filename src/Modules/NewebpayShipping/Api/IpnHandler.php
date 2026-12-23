<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Api;

use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class IpnHandler {

	public static function handle(): void {
		// 外部伺服器帶不了 nonce：先驗 TradeSha 再解密、改狀態。貨態通知用 EncryptData_／HashData_，舊格式也收。
		$trade_info = sanitize_text_field( Input::post( 'EncryptData_' ) );
		$trade_sha  = sanitize_text_field( Input::post( 'HashData_' ) );
		if ( '' === $trade_info ) {
			// 官方範例讀的是沒底線的欄位名。
			$trade_info = sanitize_text_field( Input::post( 'EncryptData' ) );
			$trade_sha  = sanitize_text_field( Input::post( 'HashData' ) );
		}
		if ( '' === $trade_info ) {
			$trade_info = sanitize_text_field( Input::post( 'TradeInfo' ) );
			$trade_sha  = sanitize_text_field( Input::post( 'TradeSha' ) );
		}
		$post_status = sanitize_text_field( Input::post( 'Status' ) );

		if ( '' === $trade_info || '' === $trade_sha ) {
			Helper::log( 'missing TradeInfo / TradeSha' );
			status_header( 400 );
			exit( '0|MissingPayload' );
		}

		if ( ! Helper::verify_trade_sha( $trade_info, $trade_sha ) ) {
			Helper::warn( 'TradeSha mismatch' );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'NewebPay' );
			status_header( 400 );
			exit( '0|BadHash' );
		}

		$decrypted = Helper::decrypt_trade_info( $trade_info );
		if ( null === $decrypted ) {
			Helper::log( 'decrypt failed' );
			status_header( 400 );
			exit( '0|DecryptFail' );
		}

		$decrypted = map_deep( $decrypted, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );

		// 新格式欄位直接在加密內容裡；舊格式包在 Result 底下。
		$data = isset( $decrypted['Result'] ) ? $decrypted['Result'] : $decrypted;
		if ( ! is_array( $data ) ) {
			status_header( 400 );
			exit( '0|BadResult' );
		}

		// 顧客瀏覽器拿得到同金鑰簽的付款結果封包，所以沒有貨態碼的一律不處理。
		if ( '' === (string) ( $data['Retld'] ?? $data['RetId'] ?? '' ) ) {
			Helper::log( 'notice without a shipping status ignored' );
			exit( '1|Ignored' );
		}
		if ( isset( $data['MerchantID'] ) && (string) $data['MerchantID'] !== Helper::merchant_id() ) {
			Helper::warn( 'notice for another merchant rejected' );
			status_header( 400 );
			exit( '0|MerchantMismatch' );
		}

		$merchant_order_no = (string) ( $data['MerchantOrderNo'] ?? '' );
		if ( '' === $merchant_order_no ) {
			status_header( 400 );
			exit( '0|MissingOrderNo' );
		}

		$order_id = Helper::parse_order_id( $merchant_order_no );
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			Helper::log( 'order not found', [ 'merchant_order_no' => $merchant_order_no ] );
			status_header( 404 );
			exit( '0|OrderNotFound' );
		}

		$status     = (string) ( $decrypted['Status'] ?? $post_status );
		$lgs_no     = (string) ( $data['LgsNo'] ?? '' );
		$lgs_type   = (string) ( $data['LgsType'] ?? '' );
		$store_id   = (string) ( $data['StoreCode'] ?? $data['StoreID'] ?? '' );
		$store_name = (string) ( $data['StoreName'] ?? '' );
		$store_addr = (string) ( $data['StoreAddr'] ?? $data['StoreAddress'] ?? '' );
		$retld      = (string) ( $data['Retld'] ?? $data['RetId'] ?? '' );
		$ret_string = (string) ( $data['RetString'] ?? '' );
		$mapped     = '' !== $retld ? \Moksafowo\Modules\NewebpayShipping\Operations\StatusMapper::map( $retld ) : null;

		if ( '' !== $lgs_no ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_NO, $lgs_no );
		}
		if ( '' !== $lgs_type ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_TYPE, $lgs_type );
		}
		if ( '' !== $store_id ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_ID, $store_id );
		}
		if ( '' !== $store_name ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_NAME, $store_name );
		}
		if ( '' !== $store_addr ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STORE_ADDR, $store_addr );
		}
		// Status 是通知本身的處理結果，不是貨態。
		$status_label = null !== $mapped ? (string) $mapped['label'] : $ret_string;
		if ( '' !== $status_label ) {
			$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_STATUS, $status_label );
		}

		// 狀態有變就寫在狀態變更裡，沒變才單獨加備註。
		$note    = \Moksafowo\Order\Note::build(
			__( 'NewebPay shipping status update', 'moksa-for-woocommerce' ),
			[
				__( 'Shipping status', 'moksa-for-woocommerce' ) => '' !== $status_label ? $status_label : $retld,
				__( 'Tracking number', 'moksa-for-woocommerce' ) => $lgs_no,
				__( 'Pickup store', 'moksa-for-woocommerce' )    => $store_name,
				__( 'Status code', 'moksa-for-woocommerce' )     => $retld,
			]
		);
		$target  = null !== $mapped ? (string) $mapped['wc_status'] : '';
		$current = $order->get_status();
		if ( '' !== $target
			&& \Moksafowo\Modules\Shipping\Statuses\Registrar::is_usable( $target )
			&& \Moksafowo\Modules\Shipping\Statuses\StatusGuard::may_transition( $current, $target ) ) {
			$order->update_status( $target, $note );
			if ( str_starts_with( $target, 'moksa-' ) ) {
				do_action( 'moksafowo_shipping_status_' . $target . '_notification', $order->get_id(), $order );
			}
		} else {
			$order->add_order_note( $note );
		}
		$order->save();

		do_action( 'moksafowo_newebpay_shipping_status_received', $order, $data, $status );

		status_header( 200 );
		exit( '1|OK' );
	}
}
