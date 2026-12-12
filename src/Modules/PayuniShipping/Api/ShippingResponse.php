<?php

namespace Moksafowo\Modules\PayuniShipping\Api;

defined( 'ABSPATH' ) || exit;

use Moksafowo\Modules\PayuniShipping\Utils\SingletonTrait;
use Moksafowo\Modules\PayuniShipping\PayuniShipping;
use Moksafowo\Modules\PayuniShipping\Utils\LgsType;
use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;
use Moksafowo\Http\Input;

class ShippingResponse {

	use SingletonTrait;

	public static function init() {
		self::get_instance();

		add_action( 'woocommerce_api_moksafowo_payuni_shipping_711_notify', array( self::get_instance(), 'moksafowo_payuni_711_receive_update' ) );
		add_action( 'woocommerce_api_moksafowo_payuni_shipping_tcat_notify', array( self::get_instance(), 'moksafowo_payuni_tcat_receive_update' ) );
		// PAYUNi 後台的通知網址可能還是舊端點；沒人接時由這裡接手，同樣先驗 HashInfo。
		if ( ! has_action( 'woocommerce_api_payuni_shipping_711_notify' ) ) {
			add_action( 'woocommerce_api_payuni_shipping_711_notify', array( self::get_instance(), 'moksafowo_payuni_711_receive_update' ) );
		}
		if ( ! has_action( 'woocommerce_api_payuni_shipping_tcat_notify' ) ) {
			add_action( 'woocommerce_api_payuni_shipping_tcat_notify', array( self::get_instance(), 'moksafowo_payuni_tcat_receive_update' ) );
		}
	}

	public static function moksafowo_payuni_711_receive_update() {
		// 外部通知無法帶 nonce，解密前先驗 HashInfo。
		$posted = wc_clean( Input::all_post() );

		$encrypt_info = array_key_exists( 'EncryptInfo', $posted ) ? $posted['EncryptInfo'] : '';
		$posted_hash  = array_key_exists( 'HashInfo', $posted ) ? $posted['HashInfo'] : '';

		if ( '' === $encrypt_info || '' === $posted_hash || ! hash_equals( PayuniShipping::hash_info( $encrypt_info ), strtoupper( $posted_hash ) ) ) {
			PayuniShipping::log( '7-11 notify HashInfo mismatch — rejected.' );
			status_header( 403 );
			return;
		}

		$decrypted_info = PayuniShipping::decrypt( $encrypt_info );
		if ( is_array( $decrypted_info ) ) {
			$decrypted_info = map_deep( $decrypted_info, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		}
		PayuniShipping::log( 'PAYUNi 7-11 notify decrypted: ShipTradeNo=' . ( $decrypted_info['ShipTradeNo'] ?? '?' ) . ', Status=' . ( $decrypted_info['ShipStatus'] ?? '?' ) );

		if ( is_array( $decrypted_info ) ) {
			self::handle_711( $decrypted_info );
		}
	}

	public static function moksafowo_payuni_tcat_receive_update() {
		// 外部通知無法帶 nonce，解密前先驗 HashInfo。
		$posted = wc_clean( Input::all_post() );

		$encrypt_info = array_key_exists( 'EncryptInfo', $posted ) ? $posted['EncryptInfo'] : '';
		$posted_hash  = array_key_exists( 'HashInfo', $posted ) ? $posted['HashInfo'] : '';

		if ( '' === $encrypt_info || '' === $posted_hash || ! hash_equals( PayuniShipping::hash_info( $encrypt_info ), strtoupper( $posted_hash ) ) ) {
			PayuniShipping::log( 'TCat notify HashInfo mismatch — rejected.' );
			status_header( 403 );
			return;
		}

		$decrypted_info = PayuniShipping::decrypt( $encrypt_info );
		if ( is_array( $decrypted_info ) ) {
			$decrypted_info = map_deep( $decrypted_info, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		}
		PayuniShipping::log( 'PAYUNi TCat notify decrypted: ShipTradeNo=' . ( $decrypted_info['ShipTradeNo'] ?? '?' ) . ', Status=' . ( $decrypted_info['ShipStatus'] ?? '?' ) );

		if ( is_array( $decrypted_info ) ) {
			self::handle_tcat( $decrypted_info );
		}
		exit;
	}

	/** 已驗章解密的通知；付款頁一起建的物流單，貨態可能從付款通知網址進來，也走這裡。 */
	public static function handle_711( array $decrypted_info ): void {
		if ( 'SUCCESS' === (string) ( $decrypted_info['Status'] ?? '' ) ) {

			if ( ! array_key_exists( 'ApiType', $decrypted_info ) ) {
				// 建單確認，建單時已處理；不記整包（含收件人個資）。
				PayuniShipping::log( 'PAYUNi shipment creation notice received: ShipTradeNo=' . ( $decrypted_info['ShipTradeNo'] ?? '?' ) );
				return;
			}

			if ( 'ShipStatus' === (string) ( $decrypted_info['ApiType'] ?? '' ) && self::is_return_notice( $decrypted_info ) ) {
				self::handle_return_notice( $decrypted_info );
				return;
			}

			if ( 'ShipStatus' === (string) ( $decrypted_info['ApiType'] ?? '' ) ) {
				$order = self::find_order_by_ship_trade_no( (string) ( $decrypted_info['ShipTradeNo'] ?? '' ) );

				if ( $order instanceof \WC_Order ) {

					if ( array_key_exists( 'ShipStatus', $decrypted_info ) ) {
						$order->update_meta_data( OrderMeta::ShipStatus, $decrypted_info['ShipStatus'] );
						$order->update_meta_data( OrderMeta::ShipStatusDesc, (string) ( $decrypted_info['ShipStatusDesc'] ?? '' ) );
						$order->update_meta_data( OrderMeta::ShipStatusTime, (string) ( $decrypted_info['ShipStatusTime'] ?? '' ) );
						self::update_record(
							$order,
							(string) $decrypted_info['ShipTradeNo'],
							[
								'ship_status'      => (string) $decrypted_info['ShipStatus'],
								'ship_status_desc' => (string) ( $decrypted_info['ShipStatusDesc'] ?? '' ),
								'ship_status_time' => (string) ( $decrypted_info['ShipStatusTime'] ?? '' ),
							]
						);
						$order->save();

						do_action( 'moksafowo_payuni_update_shipping_order_status', $order, (string) $decrypted_info['ShipStatus'], (string) ( $decrypted_info['ShipStatusDesc'] ?? '' ) );
						// 狀態有變時 mapper 已寫一則備註；沒變才補這則。
						if ( ! \Moksafowo\Modules\Shipping\Webhook\AbstractStatusMapper::wrote_note( $order ) ) {
							$order->add_order_note( self::status_note( $decrypted_info ) );
						}
					}
				}
			} elseif ( 'Print' === (string) ( $decrypted_info['ApiType'] ?? '' ) ) {
				$order = self::find_order_by_ship_trade_no( (string) ( $decrypted_info['ShipTradeNo'] ?? '' ) );

				if ( $order instanceof \WC_Order ) {

					if ( array_key_exists( 'Odno', $decrypted_info ) ) {
						$validation_no = array_key_exists( 'ValidationNo', $decrypted_info ) ? $decrypted_info['ValidationNo'] : '';
						// 單一欄位只存最新一包，其他包記在拆單紀錄。
						if ( $order->get_meta( OrderMeta::ShipTradeNo ) === $decrypted_info['ShipTradeNo'] ) {
							$order->update_meta_data( OrderMeta::PartnerId, (string) ( $decrypted_info['PartnerId'] ?? '' ) );
							$order->update_meta_data( OrderMeta::ShipNo, self::build_ship_no( (string) ( $decrypted_info['LgsType'] ?? '' ), (string) ( $decrypted_info['PartnerId'] ?? '' ), (string) $decrypted_info['Odno'], (string) $validation_no ) );
							$order->update_meta_data( OrderMeta::Odno, $decrypted_info['Odno'] );
							$order->update_meta_data( OrderMeta::ValidationNo, $validation_no );
						}
						self::update_record(
							$order,
							(string) $decrypted_info['ShipTradeNo'],
							[
								'odno'          => (string) $decrypted_info['Odno'],
								'partner_id'    => (string) ( $decrypted_info['PartnerId'] ?? '' ),
								'validation_no' => (string) $validation_no,
							]
						);
						$order->save();
					}

					$order->add_order_note(
						self::print_note( $decrypted_info )
					);

				}
			} else {
				PayuniShipping::log( 'PAYUNi NotifyURL response ApiType unknown:' . (string) ( $decrypted_info['ApiType'] ?? '' ) );
			}
		} else {
			PayuniShipping::log( 'PAYUNi NotifyURL response fail: ' . self::log_summary( $decrypted_info ) );
		}
	}

	/** 只記序號、狀態、訊息；整包含收件人個資不進 log。 */
	private static function log_summary( array $info ): string {
		$pick = static fn( string $k ): string => is_scalar( $info[ $k ] ?? null ) ? (string) $info[ $k ] : '';
		return sprintf( 'ShipTradeNo=%s Status=%s Message=%s', $pick( 'ShipTradeNo' ), $pick( 'Status' ), $pick( 'Message' ) );
	}

	public static function handle_tcat( array $decrypted_info ): void {
		if ( 'SUCCESS' === (string) ( $decrypted_info['Status'] ?? '' ) ) {

			if ( ! array_key_exists( 'ApiType', $decrypted_info ) ) {
				// 建單確認，建單時已處理；不記整包（含收件人個資）。
				PayuniShipping::log( 'PAYUNi shipment creation notice received: ShipTradeNo=' . ( $decrypted_info['ShipTradeNo'] ?? '?' ) );
				return;
			}

			if ( 'ShipStatus' === (string) ( $decrypted_info['ApiType'] ?? '' ) && self::is_return_notice( $decrypted_info ) ) {
				self::handle_return_notice( $decrypted_info );
				return;
			}

			if ( 'ShipStatus' === (string) ( $decrypted_info['ApiType'] ?? '' ) ) {
				$order = self::find_order_by_ship_trade_no( (string) ( $decrypted_info['ShipTradeNo'] ?? '' ) );

				if ( $order instanceof \WC_Order ) {

					if ( 'ShipStatus' === $decrypted_info['ApiType'] ) {
						$order->update_meta_data( OrderMeta::ShipNo, (string) ( $decrypted_info['OBTNumber'] ?? '' ) );
						$order->update_meta_data( OrderMeta::ShipStatus, (string) ( $decrypted_info['ShipStatus'] ?? '' ) );
						$order->update_meta_data( OrderMeta::ShipStatusDesc, (string) ( $decrypted_info['ShipStatusDesc'] ?? '' ) );
						$order->update_meta_data( OrderMeta::ShipStatusTime, (string) ( $decrypted_info['ShipStatusTime'] ?? '' ) );
					}

					if ( array_key_exists( 'FileNo', $decrypted_info ) ) {
						$order->update_meta_data( OrderMeta::FileNo, $decrypted_info['FileNo'] );
					}
					$order->save();

					if ( array_key_exists( 'ShipStatus', $decrypted_info ) ) {

						do_action( 'moksafowo_payuni_update_shipping_order_status', $order, (string) $decrypted_info['ShipStatus'], (string) ( $decrypted_info['ShipStatusDesc'] ?? '' ) );
						// 狀態有變時 mapper 已寫一則備註；沒變才補這則。
						if ( ! \Moksafowo\Modules\Shipping\Webhook\AbstractStatusMapper::wrote_note( $order ) ) {
							$order->add_order_note( self::status_note( $decrypted_info ) );
						}
					}
				} else {
					PayuniShipping::log( 'PAYUNi NotifyURL response fail: can not find order by ShipTradeNo:' . (string) ( $decrypted_info['ShipTradeNo'] ?? '' ) );
				}
			} elseif ( 'Print' === (string) ( $decrypted_info['ApiType'] ?? '' ) ) {
				$raw_json  = is_string( $decrypted_info['JsonData'] ?? null ) ? $decrypted_info['JsonData'] : '';
				$json_data = $raw_json !== '' ? json_decode( $raw_json, true ) : null;
				if ( ! is_array( $json_data ) || ! isset( $json_data[0] ) || ! is_array( $json_data[0] ) ) {
					PayuniShipping::log( 'PAYUNi NotifyURL tcat print: JsonData parse failed' );
					return;
				}
				$json_data    = map_deep( $json_data, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
				$print_result = $json_data[0];
				if ( 'SUCCESS' === (string) ( $print_result['Status'] ?? '' ) ) {
					$ship_trade_no = (string) ( $print_result['ShipTradeNo'] ?? '' );
					$order         = self::find_order_by_ship_trade_no( $ship_trade_no );

					if ( $order instanceof \WC_Order ) {
						$order->update_meta_data( OrderMeta::FileNo, (string) ( $print_result['FileNo'] ?? '' ) );
						$order->update_meta_data( OrderMeta::PrintDate, (string) ( $print_result['PrintDate'] ?? '' ) );
						$order->save();

						$order->add_order_note(
							self::print_note( [ 'ShipTradeNo' => $ship_trade_no ] + $decrypted_info )
						);

					} else {
						PayuniShipping::log( 'PAYUNi NotifyURL response tcat print fail: can not find order by ShipTradeNo:' . $ship_trade_no );
					}
				} else {
					PayuniShipping::log( 'PAYUNi NotifyURL response tcat print fail: ' . self::log_summary( $print_result ) );
				}
			}
		} else {
			PayuniShipping::log( 'PAYUNi NotifyURL response fail: ' . self::log_summary( $decrypted_info ) );
		}
	}

	/** 7-11 退貨便帶 RefundODNO，黑貓逆物流 TradeType=2。 */
	public static function is_return_notice( array $info ): bool {
		return '' !== (string) ( $info['RefundODNO'] ?? '' )
			|| 'C2B' === (string) ( $info['LgsType'] ?? '' )
			|| '2' === (string) ( $info['TradeType'] ?? '' );
	}

	/** 退貨貨態不碰出貨狀態，否則退貨送達會被當成出貨送達。 */
	private static function handle_return_notice( array $info ): void {
		\Moksafowo\Modules\PayuniShipping\Returns\Notice::handle(
			$info,
			static fn( string $no ): ?\WC_Order => self::find_order_by_ship_trade_no( $no )
		);
	}

	private static function status_note( array $info ): string {
		$desc  = (string) ( $info['ShipStatusDesc'] ?? '' );
		$code  = (string) ( $info['ShipStatus'] ?? '' );
		$label = '' !== $desc ? $desc : $code;
		// 92 的說明是商家看不懂的代碼；含 AOL 才是門市已收件。
		if ( '92' === $code ) {
			$label = str_contains( $desc, 'AOL' )
				? __( 'Received at the drop-off store', 'moksa-for-woocommerce' )
				: __( 'Waiting for the parcel to be dropped off', 'moksa-for-woocommerce' );
		}
		return \Moksafowo\Order\Note::build(
			/* translators: %s: shipping status description */
			sprintf( __( 'PAYUNi shipping status: %s', 'moksa-for-woocommerce' ), $label ),
			[
				__( 'Shipping transaction ID', 'moksa-for-woocommerce' ) => $info['ShipTradeNo'] ?? '',
				__( 'Status code', 'moksa-for-woocommerce' )             => '' !== $desc && $desc !== $label ? $code . ' / ' . $desc : $code,
				__( 'Status updated', 'moksa-for-woocommerce' )          => $info['ShipStatusTime'] ?? '',
			]
		);
	}

	private static function print_note( array $info ): string {
		return \Moksafowo\Order\Note::build(
			/* translators: %s: PAYUNi message */
			sprintf( __( 'PAYUNi label print notice: %s', 'moksa-for-woocommerce' ), (string) ( $info['Message'] ?? '' ) ),
			[
				__( 'Shipping transaction ID', 'moksa-for-woocommerce' ) => $info['ShipTradeNo'] ?? '',
				__( 'Status code', 'moksa-for-woocommerce' )             => $info['Status'] ?? '',
			]
		);
	}

	/** 拆單時單一欄位只存最後一包，其他包要從拆單紀錄找。 */
	private static function find_order_by_ship_trade_no( string $no ): ?\WC_Order {
		if ( '' === $no ) {
			return null;
		}
		$ids = \Moksafowo\Order\Lookup::orders(
			[
				'limit'                            => 1,
				'return'                           => 'ids',
				'type'                             => 'shop_order',
				// 停在 moksa-* 狀態的訂單不在預設 status 範圍內。
				'status'                           => 'all',
				\Moksafowo\Order\Lookup::QUERY_VAR => [
					'key'   => OrderMeta::ShipTradeNo,
					'value' => $no,
				],
			]
		);
		if ( empty( $ids ) ) {
			$ids = \Moksafowo\Order\Lookup::orders(
				[
					'limit'                            => 5,
					'return'                           => 'ids',
					'type'                             => 'shop_order',
					'status'                           => 'all',
					\Moksafowo\Order\Lookup::QUERY_VAR => [
						'key'     => \Moksafowo\Order\Meta\Keys::PAYUNI_SHIPPING_RECORDS,
						'value'   => $no,
						'compare' => 'LIKE',
					],
				]
			);
		}
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			if ( $order->get_meta( OrderMeta::ShipTradeNo ) === $no ) {
				return $order;
			}
			foreach ( \Moksafowo\Modules\PayuniShipping\Operations\CreateOrderUnified::get_records( $order ) as $r ) {
				if ( ( $r['ship_trade_no'] ?? '' ) === $no ) {
					return $order;
				}
			}
		}
		PayuniShipping::log( 'PAYUNi notify: no order for ShipTradeNo ' . $no );
		return null;
	}

	private static function update_record( \WC_Order $order, string $no, array $fields ): void {
		$records = \Moksafowo\Modules\PayuniShipping\Operations\CreateOrderUnified::get_records( $order );
		if ( empty( $records ) ) {
			return;
		}
		foreach ( $records as &$r ) {
			if ( ( $r['ship_trade_no'] ?? '' ) === $no ) {
				$r = array_merge( $r, $fields );
				break;
			}
		}
		unset( $r );
		$order->update_meta_data( \Moksafowo\Order\Meta\Keys::PAYUNI_SHIPPING_RECORDS, $records );
	}

	public static function build_ship_no( $lgs_type, $partner_id = '', $odno = '', $validation_no = '' ) {
		if ( $lgs_type === LgsType::C2C ) {
			return $odno . $validation_no;
		} elseif ( $lgs_type === LgsType::B2C ) {
			return $partner_id . $odno;
		}
		return '';
	}

	/** 列印通知沒到時由查詢補回編號，7-11 要湊齊才寫；回傳是否有寫入，呼叫端負責 save。 */
	public static function store_numbers( \WC_Order $order, array $info ): bool {
		$no   = (string) ( $info['ShipTradeNo'] ?? '' );
		$odno = (string) ( $info['Odno'] ?? '' );
		if ( '' === $no || '' === $odno || '-' === $odno ) {
			return false;
		}
		$lgs_type      = (string) ( $info['LgsType'] ?? '' );
		$partner_id    = '-' === (string) ( $info['PartnerId'] ?? '' ) ? '' : (string) ( $info['PartnerId'] ?? '' );
		$validation_no = '-' === (string) ( $info['ValidationNo'] ?? '' ) ? '' : (string) ( $info['ValidationNo'] ?? '' );

		if ( LgsType::HOME === $lgs_type ) {
			$ship_no = $odno;
		} else {
			$ship_no = self::build_ship_no( $lgs_type, $partner_id, $odno, $validation_no );
			if ( strlen( $ship_no ) !== ( LgsType::C2C === $lgs_type ? 12 : 11 ) ) {
				return false;
			}
		}

		$changed = false;
		if ( $order->get_meta( OrderMeta::ShipTradeNo ) === $no && (string) $order->get_meta( OrderMeta::ShipNo ) !== $ship_no ) {
			if ( LgsType::HOME !== $lgs_type ) {
				$order->update_meta_data( OrderMeta::PartnerId, $partner_id );
				$order->update_meta_data( OrderMeta::ValidationNo, $validation_no );
			}
			$order->update_meta_data( OrderMeta::Odno, $odno );
			$order->update_meta_data( OrderMeta::ShipNo, $ship_no );
			$changed = true;
		}
		foreach ( \Moksafowo\Modules\PayuniShipping\Operations\CreateOrderUnified::get_records( $order ) as $r ) {
			if ( ( $r['ship_trade_no'] ?? '' ) !== $no ) {
				continue;
			}
			if ( (string) ( $r['odno'] ?? '' ) !== $odno || (string) ( $r['validation_no'] ?? '' ) !== $validation_no ) {
				self::update_record(
					$order,
					$no,
					[
						'odno'          => $odno,
						'partner_id'    => $partner_id,
						'validation_no' => $validation_no,
					]
				);
				$changed = true;
			}
			break;
		}
		return $changed;
	}
}
