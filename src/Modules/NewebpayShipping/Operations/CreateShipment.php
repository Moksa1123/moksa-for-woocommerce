<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Operations;

use Moksafowo\Modules\NewebpayShipping\Api\Helper;
use Moksafowo\Modules\NewebpayShipping\Api\ShippingRequest;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class CreateShipment {


	public static function run( \WC_Order $order ): array {
		$store_id = (string) $order->get_meta( Keys::NEWEBPAY_SHIPPING_STORE_ID );
		if ( '' === $store_id ) {
			$store_id = (string) $order->get_meta( Keys::SHIPPING_CVS_STORE_ID );
		}
		if ( '' === $store_id ) {
			return [
				'ok'      => false,
				'message' => __( 'This order has no pickup store. Ask the customer to choose one, or set it yourself.', 'moksa-for-woocommerce' ),
			];
		}

		$lgs_type  = (string) $order->get_meta( Keys::NEWEBPAY_SHIPPING_LGS_TYPE ) ?: \Moksafowo\Modules\NewebpayShipping\Api\Helper::lgs_type();
		$ship_type = (string) $order->get_meta( Keys::NEWEBPAY_SHIPPING_SHIP_TYPE ) ?: '1'; // default 7-11
		$is_cod    = 'cod' === $order->get_payment_method();
		// 扣掉已退款；沒錢要收時不能用取貨付款，否則顧客會被多收。
		$due = (int) ceil( (float) $order->get_total() - (float) $order->get_total_refunded() );
		if ( $is_cod && $due <= 0 ) {
			$is_cod = false;
		}
		// UserName 純中文 1-5 字、不可有空格。
		$user_name = $order->get_shipping_last_name() . $order->get_shipping_first_name();
		if ( '' === trim( $user_name ) ) {
			$user_name = $order->get_billing_last_name() . $order->get_billing_first_name();
		}
		$user_name = preg_replace( '/\s+/u', '', (string) $user_name );

		$sender_name      = trim( (string) get_option( 'moksafowo_newebpay_shipping_sender_name', '' ) );
		$sender_phone     = trim( (string) get_option( 'moksafowo_newebpay_shipping_sender_phone', '' ) );
		$sender_cellphone = trim( (string) get_option( 'moksafowo_newebpay_shipping_sender_cellphone', '' ) );
		$sender_email     = trim( (string) get_option( 'moksafowo_newebpay_shipping_sender_email', '' ) );
		if ( '' === $sender_name || ( '' === $sender_phone && '' === $sender_cellphone ) ) {
			return [
				'ok'      => false,
				'message' => __( 'First fill in a name and phone number under WooCommerce → Moksa → NewebPay shipping → Sender details.', 'moksa-for-woocommerce' ),
			];
		}

		// 取貨不付款的物流單要掛在藍新金流已付款的那筆交易上，商店訂單編號必須相同，否則藍新回 1107。
		if ( $is_cod ) {
			$mtn = self::generate_mtn( $order->get_id() );
		} else {
			[ $mtn, $reason ] = self::paid_newebpay_mtn( $order );
			if ( '' === $mtn ) {
				$messages = [
					'other'  => __( 'NewebPay only creates pickup-without-payment shipments for orders paid through NewebPay. This order was paid another way, so use cash on pickup or another shipping service.', 'moksa-for-woocommerce' ),
					'cvscom' => __( 'The customer chose to pay at store pickup on the NewebPay payment page, so this order cannot be sent as a pickup-without-payment shipment. Manage its shipment in the NewebPay merchant dashboard.', 'moksa-for-woocommerce' ),
					'unpaid' => __( 'The NewebPay payment for this order has not been completed, so a pickup-without-payment shipment cannot be created yet.', 'moksa-for-woocommerce' ),
				];
				return [
					'ok'      => false,
					'message' => $messages[ $reason ] ?? $messages['other'],
				];
			}
		}
		$args = [
			'MerchantOrderNo' => $mtn,
			'TradeType'       => $is_cod ? 1 : 3, // 1=取貨付款 / 3=取貨不付款
			'UserName'        => mb_substr( $user_name, 0, 10 ),
			'UserTel'         => \Moksafowo\Modules\NewebpayShipping\Module::normalize_mobile( (string) $order->get_shipping_phone() ?: (string) $order->get_billing_phone() ),
			'UserEmail'       => $order->get_billing_email(),
			'StoreID'         => $store_id,
			// 不付款時 Amt 只是報值，上限 20,000；取貨付款是實收金額。
			'Amt'             => $is_cod ? $due : min( 20000, max( 1, $due ) ),
			'NotifyURL'       => home_url( '/wc-api/moksafowo_newebpay_shipping_status' ),
			'ItemDesc'        => mb_substr( self::build_item_desc( $order ), 0, 50 ),
			'LgsType'         => $lgs_type,
			'ShipType'        => $ship_type,
			'SenderName'      => mb_substr( $sender_name, 0, 10 ),
			'SenderTel'       => $sender_phone !== '' ? $sender_phone : $sender_cellphone,
			'SenderCellPhone' => $sender_cellphone,
			'SenderEmail'     => $sender_email,
		];

		Helper::log(
			'createShipment request',
			[
				'order_id'  => $order->get_id(),
				'mtn'       => $mtn,
				'lgs_type'  => $lgs_type,
				'ship_type' => $ship_type,
				'cod'       => $is_cod,
			]
		);

		$result = ShippingRequest::create_shipment( $args );
		if ( ! $result['ok'] ) {
			$order->add_order_note(
				sprintf(
				/* translators: %s: error */
					__( 'The NewebPay shipment could not be created: %s', 'moksa-for-woocommerce' ),
					$result['message']
				)
			);
			$order->save();
			return [
				'ok'      => false,
				'message' => $result['message'],
			];
		}

		$data     = $result['data'];
		$lgs_no   = (string) ( $data['TradeNo'] ?? '' );  // NewebPay 物流單號
		$trade_no = (string) ( $data['TradeNo'] ?? '' );

		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_NO, $lgs_no );
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_LGS_TYPE, (string) ( $data['LgsType'] ?? $lgs_type ) );
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_MERCHANT_ORDER_NO, $mtn );
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_SHIP_TYPE, (string) ( $data['ShipType'] ?? $ship_type ) );
		$order->update_meta_data( Keys::NEWEBPAY_SHIPPING_TRADE_TYPE, (string) ( $data['TradeType'] ?? '' ) );

		$order->add_order_note(
			sprintf(
			/* translators: 1: shipping tracking number, 2: logistics service type */
				__( 'NewebPay shipment created — tracking number %1$s (service type %2$s)', 'moksa-for-woocommerce' ),
				$lgs_no,
				$lgs_type
			)
		);
		$order->save();

		return [
			'ok'       => true,
			'message'  => 'OK',
			'lgs_no'   => $lgs_no,
			'trade_no' => $trade_no,
		];
	}

	private static function generate_mtn( int $order_id ): string {
		$prefix = (string) get_option( 'moksafowo_newebpay_shipping_order_prefix', '' );
		$prefix = preg_replace( '/[^A-Za-z0-9]/', '', $prefix ) ?? '';
		$rand   = bin2hex( random_bytes( 3 ) );
		return substr( $prefix . $order_id . 'R' . $rand, 0, 30 );
	}

	/**
	 * 藍新金流（單次付款）付款成功那筆的商店訂單編號。
	 * 用不了時編號是空字串，第二個值是原因：other 非藍新付款、cvscom 超商取貨付款、unpaid 藍新還沒回報付款成功。
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function paid_newebpay_mtn( \WC_Order $order ): array {
		$method = (string) $order->get_payment_method();
		if ( 0 !== strpos( $method, 'moksafowo_newebpay_' ) || false !== strpos( $method, '_period' ) ) {
			return [ '', 'other' ];
		}
		if ( 'CVSCOM' === (string) $order->get_meta( Keys::NEWEBPAY_PAYMENT_TYPE ) ) {
			return [ '', 'cvscom' ];
		}
		// 有交易序號不代表收到錢（取號、手動改狀態）；以藍新回報的付款時間與實付金額為準。
		if ( ! $order->is_paid() || '' === (string) $order->get_meta( Keys::NEWEBPAY_PAY_TIME ) || (int) $order->get_meta( Keys::NEWEBPAY_PAID_AMT ) <= 0 ) {
			return [ '', 'unpaid' ];
		}
		// 顧客重付時目前編號會換掉；付款成功那筆另外存。沒存過的舊訂單用目前編號。
		$mtn = (string) $order->get_meta( Keys::NEWEBPAY_PAID_MTN );
		if ( '' === $mtn ) {
			$mtn = (string) $order->get_meta( Keys::NEWEBPAY_MERCHANT_ORDER_NO );
		}
		return '' !== $mtn ? [ $mtn, '' ] : [ '', 'unpaid' ];
	}

	private static function build_item_desc( \WC_Order $order ): string {
		$items = [];
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_name();
		}
		$desc = implode( ',', $items );
		return '' !== $desc ? $desc : '訂單 #' . $order->get_id();
	}
}
