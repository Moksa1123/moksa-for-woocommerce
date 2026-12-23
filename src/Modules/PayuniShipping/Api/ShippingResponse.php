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

	/** 標籤檔編號的下載期限抓 23 小時，留一小時給時鐘誤差。 */
	public const FILE_NO_TTL = 82800;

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
		// 商戶後台常把通知網址多貼一層 /wc-api/，WC 會當成沒人接而回 400；照樣接手，一樣先驗 HashInfo。
		add_action( 'woocommerce_api_request', array( __CLASS__, 'accept_doubled_path' ) );
	}

	/** 通知網址多一層以上 /wc-api/ 時，把那個路徑也掛上同一個處理器。 */
	public static function accept_doubled_path( $api_request ): void {
		$action = self::doubled_path_handler( is_string( $api_request ) ? $api_request : '' );
		if ( '' === $action || has_action( 'woocommerce_api_' . $api_request ) ) {
			return;
		}
		add_action( 'woocommerce_api_' . $api_request, array( self::get_instance(), $action ) );
	}

	/** 回傳該接手的方法名稱；不是多一層 /wc-api/ 的 PAYUNi 物流通知就回空字串。 */
	public static function doubled_path_handler( string $api_request ): string {
		if ( ! preg_match( '#^(?:wc-api/)+(?:moksafowo_)?payuni_shipping_(711|tcat)_notify/?$#', strtolower( $api_request ), $m ) ) {
			return '';
		}
		return '711' === $m[1] ? 'moksafowo_payuni_711_receive_update' : 'moksafowo_payuni_tcat_receive_update';
	}

	public static function moksafowo_payuni_711_receive_update() {
		// 外部通知無法帶 nonce，解密前先驗 HashInfo。
		$posted = wc_clean( Input::all_post() );

		$encrypt_info = is_string( $posted['EncryptInfo'] ?? null ) ? $posted['EncryptInfo'] : '';
		$posted_hash  = is_string( $posted['HashInfo'] ?? null ) ? $posted['HashInfo'] : '';

		if ( '' === $encrypt_info || '' === $posted_hash || ! hash_equals( PayuniShipping::hash_info( $encrypt_info ), strtoupper( $posted_hash ) ) ) {
			PayuniShipping::log( '7-11 notify HashInfo mismatch — rejected.' );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'PAYUNi' );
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

		$encrypt_info = is_string( $posted['EncryptInfo'] ?? null ) ? $posted['EncryptInfo'] : '';
		$posted_hash  = is_string( $posted['HashInfo'] ?? null ) ? $posted['HashInfo'] : '';

		if ( '' === $encrypt_info || '' === $posted_hash || ! hash_equals( PayuniShipping::hash_info( $encrypt_info ), strtoupper( $posted_hash ) ) ) {
			PayuniShipping::log( 'TCat notify HashInfo mismatch — rejected.' );
			\Moksafowo\Modules\Shared\Gateways\NoticeDigest::rejected( 'PAYUNi' );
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

	/** PAYUNi 用「-」表示還沒有值，跟空字串一樣處理。 */
	public static function filled( $value ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		return '-' === $value ? '' : $value;
	}

	/** PAYUNi 的標籤檔編號只在 24 小時內能下載；換了新編號才重記時間，同一個編號重送不算。 */
	public static function store_file_no( \WC_Order $order, $file_no ): void {
		$file_no = self::filled( $file_no );
		if ( self::filled( $order->get_meta( OrderMeta::FileNo ) ) === $file_no ) {
			return;
		}
		$order->update_meta_data( OrderMeta::FileNo, $file_no );
		$order->update_meta_data( OrderMeta::FileNoAt, '' === $file_no ? '' : (string) time() );
	}

	/** 拆單紀錄的標籤檔編號與收到時間；編號沒變就不動，免得重送通知延長期限。 */
	private static function record_file_fields( \WC_Order $order, string $ship_trade_no, string $file_no ): array {
		if ( '' === $file_no ) {
			return [];
		}
		foreach ( \Moksafowo\Modules\PayuniShipping\Operations\CreateOrderUnified::get_records( $order ) as $r ) {
			if ( ( $r['ship_trade_no'] ?? '' ) === $ship_trade_no && self::filled( $r['file_no'] ?? '' ) === $file_no ) {
				return [];
			}
		}
		return [
			'file_no'    => $file_no,
			'file_no_at' => (string) time(),
		];
	}

	/** 有標籤檔編號而且還在下載期限內；沒記時間的舊訂單照舊當成可下載。 */
	public static function label_file_ready( \WC_Order $order ): bool {
		if ( '' === self::filled( $order->get_meta( OrderMeta::FileNo ) ) ) {
			return false;
		}
		$at = (int) $order->get_meta( OrderMeta::FileNoAt );
		return 0 === $at || ( time() - $at ) < self::FILE_NO_TTL;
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

					$ship_trade_no = (string) $decrypted_info['ShipTradeNo'];
					$obt_number    = self::filled( $decrypted_info['OBTNumber'] ?? '' );
					$file_no       = self::filled( $decrypted_info['FileNo'] ?? '' );

					// 拆單時單一欄位只放主單那包；其他包只寫拆單紀錄，免得蓋掉主單的單號。
					if ( $order->get_meta( OrderMeta::ShipTradeNo ) === $ship_trade_no ) {
						// 有些貨態通知不帶單號，空值不能蓋掉已拿到的黑貓單號。
						if ( '' !== $obt_number ) {
							$order->update_meta_data( OrderMeta::ShipNo, $obt_number );
							$order->update_meta_data( OrderMeta::Odno, $obt_number );
						}
						$order->update_meta_data( OrderMeta::ShipStatus, (string) ( $decrypted_info['ShipStatus'] ?? '' ) );
						$order->update_meta_data( OrderMeta::ShipStatusDesc, (string) ( $decrypted_info['ShipStatusDesc'] ?? '' ) );
						$order->update_meta_data( OrderMeta::ShipStatusTime, (string) ( $decrypted_info['ShipStatusTime'] ?? '' ) );
						if ( '' !== $file_no ) {
							self::store_file_no( $order, $file_no );
						}
					}
					$record = [
						'ship_status'      => (string) ( $decrypted_info['ShipStatus'] ?? '' ),
						'ship_status_desc' => (string) ( $decrypted_info['ShipStatusDesc'] ?? '' ),
						'ship_status_time' => (string) ( $decrypted_info['ShipStatusTime'] ?? '' ),
					];
					if ( '' !== $obt_number ) {
						$record['odno'] = $obt_number;
					}
					// 拆單紀錄也要記，刪掉其他包時單一欄位會從這裡同步回來。
					$record += self::record_file_fields( $order, $ship_trade_no, $file_no );
					self::update_record( $order, $ship_trade_no, $record );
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
						$file_no = self::filled( $print_result['FileNo'] ?? '' );
						if ( $order->get_meta( OrderMeta::ShipTradeNo ) === $ship_trade_no ) {
							if ( '' !== $file_no ) {
								self::store_file_no( $order, $file_no );
							}
							$order->update_meta_data( OrderMeta::PrintDate, (string) ( $print_result['PrintDate'] ?? '' ) );
						}
						$fields = self::record_file_fields( $order, $ship_trade_no, $file_no );
						if ( ! empty( $fields ) ) {
							self::update_record( $order, $ship_trade_no, $fields );
						}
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
