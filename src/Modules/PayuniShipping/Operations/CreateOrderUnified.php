<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping\Operations;

use Moksafowo\Modules\PayuniShipping\PayuniShipping;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\B2CUnified;
use Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\C2CUnified;
use Moksafowo\Modules\PayuniShipping\Providers\TCat\HDUnified;
use Moksafowo\Modules\PayuniShipping\Utils\LgsType;
use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;
use Moksafowo\Modules\PayuniShipping\Utils\ShipType;
use Moksafowo\Modules\Shipping\Order\PackageShare;
use Moksafowo\Modules\Shipping\Order\SplitByTemp;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class CreateOrderUnified {

	public static function detect_method( \WC_Order $order ): ?object {
		foreach ( $order->get_shipping_methods() as $m ) {
			$mid         = (string) $m->get_method_id();
			$instance_id = (int) $m->get_instance_id();
			$class       = null;
			if ( HDUnified::ID === $mid ) {
				$class = HDUnified::class;
			} elseif ( C2CUnified::ID === $mid ) {
				$class = C2CUnified::class;
			} elseif ( B2CUnified::ID === $mid ) {
				$class = B2CUnified::class;
			}
			if ( null === $class ) {
				continue;
			}
			$instance = new $class( $instance_id );
			$instance->init_form_fields();
			$instance->init_settings();
			return $instance;
		}
		return null;
	}


	/** 預付單的 TradeAmt 只是報值，夾在 PAYUNi 接受的 30~20000；取貨付款是實收金額，不能改。 */
	private static function trade_amt( \WC_Order $order, int $amount ): int {
		if ( 'cod' === (string) $order->get_payment_method() ) {
			return max( 1, $amount );
		}
		return min( 20000, max( 30, $amount ) );
	}

	public static function run( \WC_Order $order ): array {
		return \Moksafowo\Modules\Shipping\Order\BookingGuard::run( $order, 'payuni', static fn( \WC_Order $fresh ): array => self::book( $fresh ) );
	}

	private static function book( \WC_Order $order ): array {
		$method = self::detect_method( $order );
		if ( null === $method ) {
			return [
				'ok'      => false,
				'message' => __( 'This is not a PAYUNi unified method order.', 'moksa-for-woocommerce' ),
			];
		}

		$is_cvs = ShipType::SEVEN === $method->moksafowo_payuni_ship_type();
		if ( $is_cvs ) {
			$store_id = (string) $order->get_meta( Keys::SHIPPING_CVS_STORE_ID );
			if ( '' === $store_id ) {
				return [
					'ok'      => false,
					'message' => __( 'No pickup store has been chosen yet.', 'moksa-for-woocommerce' ),
				];
			}
		}

		$supported_temps = array_map( 'intval', array_keys( $method->supported_temperatures() ) );

		$share = PackageShare::for_provider( $order, 'moksafowo_payuni_shipping_' );
		if ( null !== $share && '' !== $share['error'] ) {
			// 自動建單不顯示回傳的訊息，要留在訂單備註。
			$order->add_order_note( sprintf( /* translators: %s: error message */ __( 'None of the PAYUNi shipments could be created: %s', 'moksa-for-woocommerce' ), $share['error'] ) );
			return [
				'ok'      => false,
				'message' => $share['error'],
			];
		}

		$unknown = SplitByTemp::unknown_message( $order, $supported_temps );
		if ( '' !== $unknown ) {
			// 訂單動作和自動建單都不顯示回傳的訊息，要留在訂單備註。
			$order->add_order_note( sprintf( /* translators: %s: error message */ __( 'None of the PAYUNi shipments could be created: %s', 'moksa-for-woocommerce' ), $unknown ) );
			return [
				'ok'      => false,
				'message' => $unknown,
			];
		}

		$packages = SplitByTemp::for_order( $order, $supported_temps, $method instanceof \Moksafowo\Modules\Shipping\Methods\AbstractShippingMethod ? $method : null, $share );
		if ( empty( $packages ) ) {
			return [
				'ok'      => false,
				'message' => __( 'The order has no items to create a shipment from.', 'moksa-for-woocommerce' ),
			];
		}

		// 取貨付款有一包超出 30~20000 就整單不建，否則那一包貨款沒人收。
		if ( 'cod' === (string) $order->get_payment_method() ) {
			foreach ( $packages as $pkg ) {
				$amt = (int) round( (float) $pkg['amount'] );
				if ( $amt < 30 || $amt > 20000 ) {
					return [
						'ok'      => false,
						'message' => sprintf(
							/* translators: %s: package amount */
							__( 'Cash on pickup only works for parcels between NT$30 and NT$20,000, but one parcel of this order is NT$%s. Change the payment or shipping method, or create the shipment manually.', 'moksa-for-woocommerce' ),
							number_format_i18n( $amt )
						),
					];
				}
			}
		}

		$existing       = self::get_records( $order );
		$existing_temps = [];
		foreach ( $existing as $r ) {
			$t = (int) ( $r['temp'] ?? 0 );
			if ( $t > 0 ) {
				$existing_temps[ $t ] = true;
			}
		}

		$created = [];
		$errors  = [];
		$now     = current_time( 'mysql' );

		foreach ( $packages as $pkg ) {
			$temp = (int) $pkg['temp'];
			if ( isset( $existing_temps[ $temp ] ) ) {
				continue;
			}

			$args = self::build_request_args_for_package( $order, $pkg, $method );
			\Moksafowo\Modules\Shipping\Order\BookingGuard::begin( $order, 'payuni', (string) $args['MerTradeNo'] );
			$response = self::call_api( $args, $method );
			if ( ! empty( $response['unclear'] ) ) {
				$errors[] = \Moksafowo\Modules\Shipping\Order\BookingGuard::hold( $order, 'payuni' );
				break;
			}
			\Moksafowo\Modules\Shipping\Order\BookingGuard::clear( $order, 'payuni' );
			if ( ! $response['ok'] ) {
				$errors[] = sprintf(
					/* translators: 1: temp label, 2: msg */
					__( 'The %1$s shipment could not be created: %2$s', 'moksa-for-woocommerce' ),
					ProductTemp::label( $temp ),
					$response['message']
				);
				continue;
			}

			$created[] = [
				'ship_trade_no' => (string) ( $response['data']['ShipTradeNo'] ?? '' ),
				'mer_trade_no'  => (string) $args['MerTradeNo'],
				'odno'          => (string) ( $response['data']['Odno'] ?? '' ),
				'partner_id'    => (string) ( $response['data']['PartnerId'] ?? '' ),
				'file_no'       => (string) ( $response['data']['FileNo'] ?? '' ),
				'file_no_at'    => '' !== \Moksafowo\Modules\PayuniShipping\Api\ShippingResponse::filled( $response['data']['FileNo'] ?? '' ) ? (string) time() : '',
				'validation_no' => (string) ( $response['data']['ValidationNo'] ?? '' ),
				'temp'          => (string) $temp,
				'goods_type'    => $method::moksafowo_payuni_goods_type_for_temp( $temp ),
				'lgs_type'      => $method->moksafowo_payuni_lgs_type(),
				'ship_type'     => $method->moksafowo_payuni_ship_type(),
				'amount'        => (string) (int) $pkg['amount'],
				'goods_name'    => (string) $pkg['goods_name'],
				'rtn_msg'       => (string) ( $response['data']['Message'] ?? 'OK' ),
				'created_at'    => $now,
			];
		}

		if ( empty( $created ) && empty( $existing ) ) {
			$msg = $errors ? implode( ' / ', $errors ) : __( 'Could not create the shipment', 'moksa-for-woocommerce' );
			$order->add_order_note( sprintf( /* translators: %s: error message */ __( 'None of the PAYUNi shipments could be created: %s', 'moksa-for-woocommerce' ), $msg ) );
			$order->save();
			return [
				'ok'      => false,
				'message' => $msg,
			];
		}

		$records = $existing;
		foreach ( $created as $r ) {
			$records[] = $r;
		}
		$order->update_meta_data( Keys::PAYUNI_SHIPPING_RECORDS, $records );

		// 舊版後台畫面讀單鍵 meta，要同步最新一筆。
		if ( ! empty( $records ) ) {
			$last = end( $records );
			self::sync_main( $order, $last );
		}

		if ( count( $created ) > 1 ) {
			$lines = [];
			foreach ( $created as $r ) {
				$lines[] = sprintf(
					/* translators: 1: temperature zone, 2: PAYUNi shipping ID, 3: sender code */
					__( '%1$s — shipping ID %2$s, sender code %3$s', 'moksa-for-woocommerce' ),
					ProductTemp::label( (int) $r['temp'] ),
					(string) $r['ship_trade_no'],
					(string) $r['odno']
				);
			}
			$order->add_order_note(
				sprintf(
				/* translators: 1: count, 2: list */
					__( 'PAYUNi created the T-Cat shipments, split into %1$d parcels by temperature zone: %2$s', 'moksa-for-woocommerce' ),
					count( $created ),
					"\n" . implode( "\n", $lines )
				)
			);
		} elseif ( ! empty( $created ) ) {
			$r = $created[0];
			$order->add_order_note(
				sprintf(
				/* translators: 1: temp label, 2: PAYUNi ship trade no, 3: pickup no */
					__( 'PAYUNi created the T-Cat home delivery shipment — %1$s (shipping ID %2$s, pickup number %3$s)', 'moksa-for-woocommerce' ),
					ProductTemp::label( (int) $r['temp'] ),
					(string) $r['ship_trade_no'],
					(string) $r['odno']
				)
			);
		}

		if ( $created ) {
			PackageShare::add_note( $order, $share );
		}

		if ( ! empty( $errors ) ) {
			$order->add_order_note( sprintf( /* translators: %s: error messages */ __( 'Some temperature zones could not be created: %s', 'moksa-for-woocommerce' ), implode( ' / ', $errors ) ) );
		}

		$order->save();

		$result = [
			'ok'              => true,
			'message'         => 'OK',
			'records_created' => count( $created ),
		];
		if ( ! empty( $errors ) ) {
			$result['warning'] = implode( ' / ', $errors );
		}
		return $result;
	}

	public static function get_records( \WC_Order $order ): array {
		$raw = $order->get_meta( Keys::PAYUNI_SHIPPING_RECORDS );
		if ( is_array( $raw ) && ! empty( $raw ) ) {
			return array_values( $raw );
		}
		return [];
	}

	/** 單一欄位跟著主單那筆紀錄；換了主單時，寄件代碼、標籤檔、貨態都改用那筆紀錄的值，紀錄沒有的就清空。 */
	private static function sync_main( \WC_Order $order, array $rec ): void {
		$resp = \Moksafowo\Modules\PayuniShipping\Api\ShippingResponse::class;
		$no   = (string) ( $rec['ship_trade_no'] ?? '' );
		$odno = $resp::filled( $rec['odno'] ?? '' );
		$lgs  = (string) ( $rec['lgs_type'] ?? '' );

		if ( (string) $order->get_meta( OrderMeta::ShipTradeNo ) !== $no ) {
			$partner_id    = $resp::filled( $rec['partner_id'] ?? '' );
			$validation_no = $resp::filled( $rec['validation_no'] ?? '' );
			if ( LgsType::HOME === $lgs ) {
				$ship_no = $odno;
			} elseif ( '' !== $odno && ( LgsType::C2C === $lgs ? '' !== $validation_no : '' !== $partner_id ) ) {
				$ship_no = (string) $resp::build_ship_no( $lgs, $partner_id, $odno, $validation_no );
			} else {
				$ship_no = '';
			}
			$order->update_meta_data( OrderMeta::ShipNo, $ship_no );
			$order->update_meta_data( OrderMeta::PartnerId, $partner_id );
			$order->update_meta_data( OrderMeta::ValidationNo, $validation_no );
			$order->update_meta_data( OrderMeta::PrintDate, '' );
			$order->update_meta_data( OrderMeta::ShipStatus, (string) ( $rec['ship_status'] ?? '' ) );
			$order->update_meta_data( OrderMeta::ShipStatusDesc, (string) ( $rec['ship_status_desc'] ?? '' ) );
			$order->update_meta_data( OrderMeta::ShipStatusTime, (string) ( $rec['ship_status_time'] ?? '' ) );
			// 標籤檔沿用紀錄裡收到的時間；沒記時間就留 0，下載前會先查一次單。
			$file_no = $resp::filled( $rec['file_no'] ?? '' );
			$order->update_meta_data( OrderMeta::FileNo, $file_no );
			$order->update_meta_data( OrderMeta::FileNoAt, '' !== $file_no ? (string) (int) ( $rec['file_no_at'] ?? 0 ) : '' );
		}
		$order->update_meta_data( OrderMeta::ShipTradeNo, $no );
		$order->update_meta_data( OrderMeta::Odno, $odno );
		$order->update_meta_data( OrderMeta::ShipType, (string) ( $rec['ship_type'] ?? '' ) );
		$order->update_meta_data( OrderMeta::LgsType, $lgs );
		$order->update_meta_data( OrderMeta::GoodsType, (string) ( $rec['goods_type'] ?? '' ) );
	}

	/** 只刪站上紀錄、不通知 PAYUNi 作廢；刪完要重新同步單鍵，否則 UI 顯示已不存在的單。 */
	public static function delete_record( \WC_Order $order, string $ship_trade_no ): bool {
		$records = self::get_records( $order );
		$kept    = array_values(
			array_filter( $records, static fn( array $r ): bool => (string) ( $r['ship_trade_no'] ?? '' ) !== $ship_trade_no )
		);
		if ( count( $kept ) === count( $records ) ) {
			return false;
		}

		if ( empty( $kept ) ) {
			$order->delete_meta_data( Keys::PAYUNI_SHIPPING_RECORDS );
			foreach ( [
				OrderMeta::ShipTradeNo,
				OrderMeta::Odno,
				OrderMeta::ShipType,
				OrderMeta::LgsType,
				OrderMeta::GoodsType,
				OrderMeta::FileNo,
				OrderMeta::FileNoAt,
				OrderMeta::ValidationNo,
				OrderMeta::ShipNo,
				OrderMeta::PrintDate,
			] as $k ) {
				$order->delete_meta_data( $k );
			}
		} else {
			$order->update_meta_data( Keys::PAYUNI_SHIPPING_RECORDS, $kept );
			self::sync_main( $order, end( $kept ) );
		}
		$order->add_order_note(
			sprintf(
			/* translators: %s: PAYUNi shipment trade number */
				__( 'Shipment record #%s was deleted from this site only. PAYUNi is not notified.', 'moksa-for-woocommerce' ),
				$ship_trade_no
			)
		);

		$order->save();
		return true;
	}


	private static function build_request_args_for_package( \WC_Order $order, array $pkg, $method ): array {
		$temp         = (int) $pkg['temp'];
		$goods_type   = $method::moksafowo_payuni_goods_type_for_temp( $temp );
		$ship_type    = $method->moksafowo_payuni_ship_type();
		$lgs_type     = $method->moksafowo_payuni_lgs_type();
		$is_cvs       = ShipType::SEVEN === $ship_type;
		$mer_trade_no = self::generate_mer_trade_no( $order, $temp, $is_cvs );

		$consignee_name = trim( $order->get_shipping_last_name() . $order->get_shipping_first_name() );
		if ( '' === $consignee_name ) {
			$consignee_name = trim( $order->get_billing_last_name() . $order->get_billing_first_name() );
		}
		$consignee_mobile = PayuniShipping::moksafowo_payuni_get_shipping_phone( $order );
		if ( '' === (string) $consignee_mobile ) {
			$consignee_mobile = $order->get_billing_phone();
		}

		$args = [
			'MerID'           => PayuniShipping::get_mer_id(),
			'Timestamp'       => time(),
			'MerTradeNo'      => $mer_trade_no,
			'GoodsType'       => $goods_type,
			'LgsType'         => $lgs_type,
			'ShipType'        => $ship_type,
			'TradeAmt'        => self::trade_amt( $order, (int) round( (float) $pkg['amount'] ) ),
			'ServiceType'     => ( 'cod' === (string) $order->get_payment_method() ) ? '1' : '3',
			'Consignee'       => mb_substr( $consignee_name, 0, 10 ),
			'ConsigneeMail'   => $order->get_billing_email(),
			'ConsigneeMobile' => $consignee_mobile,
			'RefundStoreID'   => '',
			'SenderName'      => (string) get_option( 'moksafowo_payuni_shipping_sender_name', '' ),
			'SenderMobile'    => (string) get_option( 'moksafowo_payuni_shipping_sender_phone', '' ),
		];

		if ( $is_cvs ) {
			$args['StoreID']   = (string) $order->get_meta( Keys::SHIPPING_CVS_STORE_ID );
			$args['NotifyURL'] = wc()->api_request_url( 'moksafowo_payuni_shipping_711_notify' );
		} else {
			$args['StoreID']          = '';
			$args['ConsigneeAddress'] = \Moksafowo\Modules\Address\ChineseAddress::shipping( $order );
			$args['DeliveryTimeTag']  = PayuniShipping::get_tcat_delivery_time();
			// 按顯示寬度切（全形算 2），跟業者算長度方式一致；mb_substr 會超長。
			$args['ProdDesc']  = mb_strimwidth( (string) $pkg['goods_name'], 0, 50, '', 'UTF-8' );
			$args['NotifyURL'] = wc()->api_request_url( 'moksafowo_payuni_shipping_tcat_notify' );
		}

		return apply_filters( 'moksafowo_payuni_shipping_unified_order_request_args', $args, $order, $pkg, $method );
	}

	private static function generate_mer_trade_no( \WC_Order $order, int $temp, bool $is_cvs = false ): string {
		$prefix = $is_cvs ? 'PUC' : 'PUL';
		$base   = $prefix . str_pad( (string) $order->get_id(), 6, '0', STR_PAD_LEFT ) . 'R' . substr( (string) wp_generate_uuid4(), 0, 4 );
		return mb_substr( $base, 0, 18 ) . 'T' . $temp;
	}

	private static function call_api( array $args, $method ): array {
		PayuniShipping::log( 'CreateOrderUnified request: ' . wp_json_encode( $args, JSON_UNESCAPED_UNICODE ), 'info' );

		$encrypted = PayuniShipping::encrypt( $args );
		$endpoint  = $method->moksafowo_payuni_api_endpoint();
		$url       = PayuniShipping::$api_url . '/' . $endpoint . '/trade';

		$response = wp_remote_post(
			$url,
			[
				'timeout'     => 45,
				'httpversion' => '1.0',
				'blocking'    => true,
				'headers'     => [
					'Content-Type' => 'application/x-www-form-urlencoded',
					'User-Agent'   => 'WordPress',
				],
				'body'        => [
					'MerID'       => PayuniShipping::get_mer_id(),
					'Version'     => '1.0',
					'EncryptInfo' => $encrypted,
					'HashInfo'    => PayuniShipping::hash_info( $encrypted ),
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			$msg = $response->get_error_message();
			PayuniShipping::log( 'CreateOrderUnified wp_error: ' . $msg, 'error' );
			return [
				'ok'      => false,
				'unclear' => true,
				'message' => $msg,
			];
		}

		$body = (string) wp_remote_retrieve_body( $response );
		PayuniShipping::log( 'CreateOrderUnified response body: ' . substr( $body, 0, 500 ), 'info' );

		$json = json_decode( $body, true );
		if ( ! is_array( $json ) ) {
			return [
				'ok'      => false,
				'unclear' => true,
				'message' => 'Invalid JSON response: ' . substr( $body, 0, 200 ),
			];
		}

		$status = (string) ( $json['Status'] ?? '' );
		if ( 'SUCCESS' !== $status ) {
			// 錯誤原因在 EncryptInfo 裡，明文 Message 通常空。
			$detail = (string) ( $json['Message'] ?? '' );
			$enc    = (string) ( $json['EncryptInfo'] ?? '' );
			if ( '' === $detail && '' !== $enc ) {
				$err = PayuniShipping::decrypt( $enc );
				if ( is_array( $err ) ) {
					$detail = (string) ( $err['Message'] ?? $err['ErrorMessage'] ?? $err['ErrMsg'] ?? $err['RtnMsg'] ?? '' );
				}
			}
			return [
				'ok'      => false,
				'message' => trim( $status . ': ' . ( '' !== $detail ? $detail : 'unknown' ) ),
			];
		}

		$encrypt_info = (string) ( $json['EncryptInfo'] ?? '' );
		if ( '' === $encrypt_info ) {
			return [
				'ok'      => false,
				'message' => 'EncryptInfo missing in response',
			];
		}

		$decoded = PayuniShipping::decrypt( $encrypt_info );
		if ( ! is_array( $decoded ) || empty( $decoded ) ) {
			return [
				'ok'      => false,
				'message' => 'Decrypt failed',
			];
		}

		PayuniShipping::log( 'CreateOrderUnified decoded: ' . wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE ), 'info' );

		return [
			'ok'      => true,
			'message' => 'OK',
			'data'    => $decoded,
		];
	}
}
