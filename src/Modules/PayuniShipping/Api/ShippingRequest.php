<?php

namespace Moksafowo\Modules\PayuniShipping\Api;

use Moksafowo\Modules\PayuniShipping\PayuniShipping;
use Moksafowo\Modules\PayuniShipping\Utils\LgsType;
use Moksafowo\Modules\PayuniShipping\Utils\ShipType;
use Moksafowo\Modules\PayuniShipping\Utils\OrderMeta;
use Moksafowo\Modules\PayuniShipping\Utils\SingletonTrait;
use DOMDocument;



use Moksafowo\Modules\Shared\Frontend\Interstitial;
use Moksafowo\Modules\Shipping\Order\PackageShare;

defined( 'ABSPATH' ) || exit;

class ShippingRequest {

	use SingletonTrait;

	public const ASYNC_CREATE_HOOK = 'moksafowo_payuni_shipping_create_async';

	public static function init() {

		self::get_instance();

		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'schedule_create' ), 10, 1 );
		add_action( self::ASYNC_CREATE_HOOK, array( self::get_instance(), 'moksafowo_payuni_create_shipping' ), 10, 1 );

		add_action( 'wp_ajax_moksafowo_payuni_shipping_delivery_status', array( self::get_instance(), 'moksafowo_payuni_ajax_query_delivery_status' ), 10, 1 );
		add_action( 'wp_ajax_moksafowo_payuni_shipping_update_package_spec', array( self::get_instance(), 'moksafowo_payuni_ajax_update_package_spec' ), 10, 1 );

		add_action( 'wp_ajax_moksafowo_payuni_shipping_print_label', array( self::get_instance(), 'moksafowo_payuni_print_label' ) );
		add_action( 'wp_ajax_moksafowo_payuni_shipping_download_label', array( self::get_instance(), 'moksafowo_payuni_download_label' ) );
	}

	public static function schedule_create( $order_id ) {
		$id = is_numeric( $order_id ) ? (int) $order_id : ( is_object( $order_id ) && method_exists( $order_id, 'get_id' ) ? (int) $order_id->get_id() : 0 );
		if ( $id <= 0 ) {
			return;
		}
		$order = wc_get_order( $id );
		if ( ! $order ) {
			return;
		}
		$has_payuni = false;
		foreach ( $order->get_shipping_methods() as $sm ) {
			if ( PayuniShipping::is_payuni_shipping( $sm->get_method_id() ) ) {
				$has_payuni = true;
				break;
			}
		}
		if ( ! $has_payuni ) {
			return;
		}
		// 付款頁一起建單的訂單，物流單 PAYUNi 已建好。
		if ( 'yes' === $order->get_meta( \Moksafowo\Modules\PayuniShipping\Frontstage::ORDER_FLAG ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::ASYNC_CREATE_HOOK, [ $id ], 'moksa-for-woocommerce' );
		} else {
			wp_schedule_single_event( time(), self::ASYNC_CREATE_HOOK, [ $id ] );
		}
	}

	public static function moksafowo_payuni_create_shipping( $order = 0 ) {

		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}

		if ( ! $order ) {
			return;
		}

		$shipping_methods    = $order->get_shipping_methods();
		$has_payuni_shipping = false;
		foreach ( $shipping_methods as $shipping_method ) {
			if ( PayuniShipping::is_payuni_shipping( $shipping_method->get_method_id() ) ) {
				$has_payuni_shipping = true;
				break;
			}
		}

		PayuniShipping::log( 'has payuni shipping:' . $has_payuni_shipping );
		if ( ! $has_payuni_shipping ) {
			return;
		}

		$unified_ids = [
			\Moksafowo\Modules\PayuniShipping\Providers\TCat\HDUnified::ID,
			\Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\C2CUnified::ID,
			\Moksafowo\Modules\PayuniShipping\Providers\SevenEleven\B2CUnified::ID,
		];
		foreach ( $shipping_methods as $shipping_method ) {
			if ( in_array( $shipping_method->get_method_id(), $unified_ids, true ) ) {
				\Moksafowo\Modules\PayuniShipping\Operations\CreateOrderUnified::run( $order );
				return;
			}
		}

		if ( empty( $order->get_meta( OrderMeta::ShipType ) ) ) {
			$order->add_order_note( __( 'The PAYUNi shipping type is not set', 'moksa-for-woocommerce' ) );
			return;
		}

		// 自動觸發（狀態 hook 或非同步排程）不重複建單；手動仍可執行。
		$action = current_action();
		if ( in_array( $action, [ 'woocommerce_order_status_processing', self::ASYNC_CREATE_HOOK ], true ) && ! empty( $order->get_meta( OrderMeta::ShipTradeNo ) ) ) {
			PayuniShipping::log( 'PAYUNi shipping order ' . $order->get_id() . ' action:' . $action . ' shipping order already exists, not create again.', 'info' );
			return;
		}

		$share = PackageShare::for_provider( $order, 'moksafowo_payuni_shipping_' );
		if ( null !== $share && '' !== $share['error'] ) {
			/* translators: %s: error message */
			$order->add_order_note( sprintf( __( 'None of the PAYUNi shipments could be created: %s', 'moksa-for-woocommerce' ), $share['error'] ) );
			return;
		}

		$is_auto = in_array( $action, [ 'woocommerce_order_status_processing', self::ASYNC_CREATE_HOOK ], true );
		$result  = \Moksafowo\Modules\Shipping\Order\BookingGuard::run( $order, 'payuni', static fn( \WC_Order $fresh ): array => self::book( $fresh, $share, $is_auto ) );
		if ( '' !== (string) ( $result['message'] ?? '' ) ) {
			$order->add_order_note( $result['message'] );
		}
	}

	/**
	 * 在建單鎖裡執行，收到的是重讀過的訂單。
	 *
	 * @throws \Exception 物流商退件；在這裡接住，只寫 log.
	 */
	private static function book( \WC_Order $order, ?array $share, bool $is_auto ): array {
		if ( $is_auto && ! empty( $order->get_meta( OrderMeta::ShipTradeNo ) ) ) {
			return [ 'ok' => true ];
		}

		$has_previous_shipping_order = ! empty( $order->get_meta( OrderMeta::ShipTradeNo ) );

		try {

			$response = self::create_order( $order );
			$resp_obj = json_decode( wp_remote_retrieve_body( $response ) );
			if ( \Moksafowo\Modules\Shipping\Order\BookingGuard::unclear_response( $response ) || ! is_object( $resp_obj ) ) {
				\Moksafowo\Modules\Shipping\Order\BookingGuard::hold( $order, 'payuni' );
				return [ 'ok' => false ];
			}
			\Moksafowo\Modules\Shipping\Order\BookingGuard::clear( $order, 'payuni' );
			PayuniShipping::log( 'PAYUNi shipping order ' . $order->get_id() . ' response:' . wc_print_r( $resp_obj, true ) );

			// 有些退件只有明文狀態，沒有加密內容。
			$resp_info = empty( $resp_obj->EncryptInfo ) ? (array) $resp_obj : PayuniShipping::decrypt( $resp_obj->EncryptInfo );
			PayuniShipping::log( 'PAYUNi shipping order ' . $order->get_id() . ' response decrypted:' . wc_print_r( $resp_info, true ) );

			if ( 'SUCCESS' !== ( $resp_info['Status'] ?? '' ) ) {
				$order->add_order_note(
					sprintf(
					/* translators: 1: PAYUNi status code, 2: error message */
						__( 'PAYUNi could not create the shipment: %1$s (%2$s)', 'moksa-for-woocommerce' ),
						(string) ( $resp_info['Status'] ?? '' ),
						(string) ( $resp_info['Message'] ?? '' )
					)
				);
				throw new \Exception( (string) ( $resp_info['Message'] ?? '' ) );
			}

			$order->update_meta_data( OrderMeta::ShipTradeNo, $resp_info['ShipTradeNo'] );
			$order->update_meta_data( OrderMeta::TradeAmt, $resp_info['TradeAmt'] );
			$order->update_meta_data( OrderMeta::ServiceType, $resp_info['ServiceType'] );

			if ( $has_previous_shipping_order ) {
				$order->update_meta_data( OrderMeta::ShipNo, '' );
				$order->update_meta_data( OrderMeta::ShipStatus, '' );
				$order->update_meta_data( OrderMeta::ShipStatusDesc, '' );
				$order->update_meta_data( OrderMeta::ShipStatusTime, '' );
				$order->update_meta_data( OrderMeta::PartnerId, '' );
				$order->update_meta_data( OrderMeta::Odno, '' );
				$order->update_meta_data( OrderMeta::ValidationNo, '' );
				// 舊單的黑貓標籤檔不屬於新單，留著會讓按鈕變成下載舊標籤。
				ShippingResponse::store_file_no( $order, '' );
				$order->update_meta_data( OrderMeta::PrintDate, '' );
			}
			$order->save();

			/* translators: %s: PAYUNi ship trade number */
			$order->add_order_note( sprintf( __( 'PAYUNi shipment created, tracking number %s', 'moksa-for-woocommerce' ), $resp_info['ShipTradeNo'] ) );
			PackageShare::add_note( $order, $share );
			return [ 'ok' => true ];

		} catch ( \Exception $e ) {
			PayuniShipping::log( __( 'PAYUNi could not create the shipment:', 'moksa-for-woocommerce' ) . ' ' . $e->getMessage(), 'error' );
		}
		return [ 'ok' => false ];
	}

	public static function moksafowo_payuni_ajax_query_delivery_status() {

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'moksa-for-woocommerce' ), 403 );
		}

		if ( ! check_ajax_referer( 'moksafowo-payuni-shipping-order', 'security', false ) ) {
			$return = array(
				'success' => false,
				'result'  => __( 'Invalid security token sent.', 'moksa-for-woocommerce' ),
			);
			wp_send_json( $return );
			wp_die();
		}

		if ( ! isset( $_POST['post_id'] ) ) {
			wp_send_json_error( __( 'Missing Ajax Parameter.', 'moksa-for-woocommerce' ) );
			wp_die();
		}

		$post_id = absint( wp_unslash( $_POST['post_id'] ) );
		$order   = wc_get_order( $post_id );
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( __( 'The order could not be found.', 'moksa-for-woocommerce' ), 404 );
		}

		$resp_info = self::fetch_query_result( $order );
		if ( is_wp_error( $resp_info ) ) {
			wp_send_json(
				array(
					'success' => false,
					'result'  => $resp_info->get_error_message(),
				)
			);
		}

		$order->add_order_note(
			sprintf(
			/* translators: 1: status, 2: lgs status code, 3: description */
				__( 'PAYUNi tracking result: %1$s — %2$s %3$s', 'moksa-for-woocommerce' ),
				(string) ( $resp_info['Status'] ?? '' ),
				(string) ( $resp_info['LgsStatus'] ?? $resp_info['LgsType'] ?? '' ),
				(string) ( $resp_info['Message'] ?? '' )
			)
		);

		// 查詢失敗的回應沒有物流編號，寫進去會把訂單上的物流單號清掉。
		if ( 'SUCCESS' === (string) ( $resp_info['Status'] ?? '' ) ) {
			self::update_order_logistic_meta( $order, $resp_info );
		}

		// 貨態要走 StatusMapper 同步訂單狀態，否則 metabox 和訂單狀態會矛盾。
		$ship_status = (string) ( $resp_info['ShipStatus'] ?? '' );
		if ( '' !== $ship_status && '-' !== $ship_status ) {
			do_action(
				'moksafowo_payuni_update_shipping_order_status',
				$order,
				$ship_status,
				(string) ( $resp_info['ShipStatusDesc'] ?? '' )
			);
		}

		if ( 'SUCCESS' !== (string) ( $resp_info['Status'] ?? '' ) ) {
			$return = array(
				'success' => false,
				'result'  => (string) ( $resp_info['Message'] ?? '' ),
			);
			wp_send_json( $return );
			wp_die();
		}

		$return = array(
			'success' => true,
			'result'  => $resp_info,
		);
		wp_send_json( $return );
	}

	public static function moksafowo_payuni_ajax_update_package_spec() {

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'moksa-for-woocommerce' ), 403 );
		}

		if ( ! check_ajax_referer( 'moksafowo-payuni-shipping-order', 'security', false ) ) {
			$return = array(
				'success' => false,
				'result'  => __( 'Invalid security token sent.', 'moksa-for-woocommerce' ),
			);
			wp_send_json( $return );
			wp_die();
		}

		if ( ! isset( $_POST['order_id'] ) || ! isset( $_POST['package_spec'] ) ) {
			wp_send_json_error( __( 'Missing Ajax Parameter.', 'moksa-for-woocommerce' ) );
			wp_die();
		}

		$order_id     = absint( wp_unslash( $_POST['order_id'] ) );
		$package_spec = map_deep( wp_unslash( $_POST['package_spec'] ), 'sanitize_text_field' );
		$order        = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_send_json_error( __( 'Order not found.', 'moksa-for-woocommerce' ) );
			wp_die();
		}

		$goods_type  = $order->get_meta( OrderMeta::GoodsType );
		$valid_specs = array( '1', '2', '3' );
		if ( $goods_type === \Moksafowo\Modules\PayuniShipping\Utils\GoodsType::NORMAL ) {
			$valid_specs[] = '4'; // 150cm 僅常溫支援
		}

		if ( ! in_array( $package_spec, $valid_specs, true ) ) {
			$return = array(
				'success' => false,
				'result'  => __( 'Invalid package spec for this goods type.', 'moksa-for-woocommerce' ),
			);
			wp_send_json( $return );
			wp_die();
		}

		$order->update_meta_data( OrderMeta::PackageSpec, $package_spec );
		$order->save();

		$spec_labels = array(
			'1' => '60cm',
			'2' => '90cm',
			'3' => '120cm',
			'4' => '150cm',
		);
		$spec_label  = isset( $spec_labels[ $package_spec ] ) ? $spec_labels[ $package_spec ] : $package_spec;
		/* translators: %s: package spec label (e.g. 60cm / 90cm) */
		$order->add_order_note( sprintf( __( 'The parcel size is now %s', 'moksa-for-woocommerce' ), $spec_label ) );

		$return = array(
			'success' => true,
			'result'  => __( 'Package spec updated successfully.', 'moksa-for-woocommerce' ),
		);
		wp_send_json( $return );
	}

	public static function moksafowo_payuni_print_label() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'moksa-for-woocommerce' ), 403 );
		}
		if ( ! isset( $_GET['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['security'] ) ), 'moksafowo-payuni-shipping-order' ) ) {
			wp_die( esc_html__( 'Invalid security token.', 'moksa-for-woocommerce' ), 403 );
		}
		if ( ! isset( $_GET['orderids'] ) || ! isset( $_GET['service'] ) ) {
			esc_html_e( 'Missing Ajax Parameter.', 'moksa-for-woocommerce' );
			wp_die();
		}

		$order_ids = map_deep( wp_unslash( $_GET['orderids'] ), 'sanitize_text_field' );
		$service   = map_deep( wp_unslash( $_GET['service'] ), 'sanitize_text_field' );

		$api_url = '';
		if ( ShipType::SEVEN === $service ) {
			$api_url = PayuniShipping::$api_url . '/logistics/print_label';
		} elseif ( ShipType::TCAT === $service ) {
			$api_url = PayuniShipping::$api_url . '/home_delivery/get_obt_number_pdf';
		} else {
			esc_html_e( 'Unsupported shipping service.', 'moksa-for-woocommerce' );
			wp_die();
		}

		$order_ids = array_map( 'absint', array_filter( explode( ',', $order_ids ) ) );

		// 逐張讀：HPOS 下 wc_get_orders 會忽略 include 而回傳全站訂單。
		$orders = array_values( array_filter( array_map( 'wc_get_order', $order_ids ), static fn( $o ) => $o instanceof \WC_Order ) );

		if ( empty( $orders ) ) {
			esc_html_e( 'No such Orders', 'moksa-for-woocommerce' );
			wp_die();
		}

		// 黑貓單張訂單的標籤檔還在下載期限內就改走下載，重送取號會被 PAYUNi 擋或重複取號。
		if ( ShipType::TCAT === $service && 1 === count( $orders ) && ShippingResponse::label_file_ready( $orders[0] ) ) {
			wp_safe_redirect( self::label_url( 'moksafowo_payuni_shipping_download_label', (int) $orders[0]->get_id() ) );
			exit;
		}

		$ship_trade_nos = array();
		foreach ( $orders as $order ) {
			$ship_trade_no = $order->get_meta( OrderMeta::ShipTradeNo );
			if ( $ship_trade_no ) {
				$ship_trade_nos[] = $ship_trade_no;
			}
		}

		$reference_order    = $orders[0];
		$goods_type         = $reference_order->get_meta( OrderMeta::GoodsType );
		$ship_trade_nos_str = implode( ',', $ship_trade_nos );

		// PAYUNi 要台北日期；不動 PHP 全域時區。
		$tw_today    = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Taipei' ) ) )->format( 'Ymd' );
		$tw_tomorrow = ( new \DateTimeImmutable( 'tomorrow', new \DateTimeZone( 'Asia/Taipei' ) ) )->format( 'Ymd' );

		if ( $service === ShipType::SEVEN ) {
			$label_mode = get_option( 'moksafowo_payuni_shipping_cvs_label_mode', '1' );

			$print_request_args = array(
				'MerID'       => PayuniShipping::get_mer_id(),
				'Timestamp'   => time(),
				'ShipTradeNo' => $ship_trade_nos_str,
				'GoodsType'   => $goods_type,
				'LgsType'     => $reference_order->get_meta( OrderMeta::LgsType ),
				'ShipType'    => ShipType::SEVEN,
				'ShipDate'    => $tw_today,
				'LabelMode'   => $label_mode,
			);

			if ( $print_request_args['LgsType'] === LgsType::B2C ) {
				$print_request_args['ShipDate'] = $tw_tomorrow;
			}

			PayuniShipping::log( 'print label request args:' . wc_print_r( $print_request_args, true ) );

			$encrypted_args = PayuniShipping::encrypt( $print_request_args );

			$request_arggs = array(
				'MerID'       => PayuniShipping::get_mer_id(),
				'Version'     => '1.0',
				'EncryptInfo' => $encrypted_args,
				'HashInfo'    => PayuniShipping::hash_info( $encrypted_args ),
			);

			?>
<!DOCTYPE html>
<html>
	<head>
		<meta charset="utf-8">
		<title><?php esc_html_e( 'Sending the print request…', 'moksa-for-woocommerce' ); ?></title>
	</head>
	<body>
		<form id="moksafowo-payuni-print-label-form" action="<?php echo esc_url( $api_url ); ?>" method="post">
			<?php foreach ( $request_arggs as $k => $v ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
			<?php endforeach; ?>
			<noscript>
				<button type="submit"><?php esc_html_e( 'Send', 'moksa-for-woocommerce' ); ?></button>
			</noscript>
		</form>
			<?php wp_print_inline_script_tag( 'document.getElementById("moksafowo-payuni-print-label-form").submit();' ); ?>
	</body>
</html>
			<?php
			wp_die();

		} elseif ( $service === ShipType::TCAT ) {
			$shipping_date          = get_option( 'moksafowo_payuni_shipping_tcat_estimate_shipping_date', '1' );
			$current_date           = new \DateTime( 'now', new \DateTimeZone( 'Asia/Taipei' ) );
			$estimate_shipping_date = self::get_next_business_day( $current_date, intval( $shipping_date ) );
			$estimate_delivery_date = self::get_next_business_day( $estimate_shipping_date, 1 );

			$package_spec = $reference_order->get_meta( OrderMeta::PackageSpec );

			$print_request_args = array(
				'MerID'        => PayuniShipping::get_mer_id(),
				'Timestamp'    => time(),
				'PostType'     => '1',
				'PrintType'    => '1',
				'ShipTradeNo'  => $ship_trade_nos_str,
				'GoodsType'    => $goods_type,
				'LgsType'      => LgsType::HOME,
				'ShipType'     => ShipType::TCAT,
				'ShipDate'     => $estimate_shipping_date->format( 'Y-m-d' ),
				'DeliveryDate' => $estimate_delivery_date->format( 'Y-m-d' ),
				'Spec'         => $package_spec,
			);

			PayuniShipping::log( 'tcat print label request args:' . wc_print_r( $print_request_args, true ) );

			$encrypted_args = PayuniShipping::encrypt( $print_request_args );

			$request_arggs = array(
				'MerID'       => PayuniShipping::get_mer_id(),
				'Version'     => '1.0',
				'EncryptInfo' => $encrypted_args,
				'HashInfo'    => PayuniShipping::hash_info( $encrypted_args ),
			);

			?>
<!DOCTYPE html>
<html>
	<head>
		<meta charset="utf-8">
		<title><?php esc_html_e( 'Sending the print request…', 'moksa-for-woocommerce' ); ?></title>
	</head>
	<body>
		<form id="moksafowo-payuni-print-label-form" action="<?php echo esc_url( $api_url ); ?>" method="post">
			<?php foreach ( $request_arggs as $k => $v ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
			<?php endforeach; ?>
			<noscript>
				<button type="submit"><?php esc_html_e( 'Send', 'moksa-for-woocommerce' ); ?></button>
			</noscript>
		</form>
			<?php wp_print_inline_script_tag( 'document.getElementById("moksafowo-payuni-print-label-form").submit();' ); ?>
	</body>
</html>
			<?php
			wp_die();

		}
	}

	public static function moksafowo_payuni_download_label() {

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'moksa-for-woocommerce' ), 403 );
		}
		if ( ! isset( $_GET['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['security'] ) ), 'moksafowo-payuni-shipping-order' ) ) {
			wp_die( esc_html__( 'Invalid security token.', 'moksa-for-woocommerce' ), 403 );
		}

		if ( ! isset( $_GET['orderids'] ) || ! isset( $_GET['service'] ) ) {
			esc_html_e( 'Missing Ajax Parameter.', 'moksa-for-woocommerce' );
			wp_die();
		}

		$order_ids_param = map_deep( wp_unslash( $_GET['orderids'] ), 'sanitize_text_field' );
		$service         = map_deep( wp_unslash( $_GET['service'] ), 'sanitize_text_field' );

		if ( ShipType::TCAT !== $service ) {
			esc_html_e( 'Unsupported Ship Type', 'moksa-for-woocommerce' );
			wp_die();
		}

		$api_url = PayuniShipping::$api_url . '/home_delivery/download_pdf';

		$order = wc_get_order( absint( $order_ids_param ) );

		if ( ! $order instanceof \WC_Order ) {
			esc_html_e( 'Cant find Order.', 'moksa-for-woocommerce' );
			wp_die();
		}

		$ship_trade_no = (string) $order->get_meta( OrderMeta::ShipTradeNo );

		// 沒有標籤檔編號、已過下載期限或不知道何時收到：先向 PAYUNi 查單，有新的編號才用。只補編號，貨態留給查詢按鈕和通知。
		$file_at_known = 0 !== (int) $order->get_meta( OrderMeta::FileNoAt );
		if ( ( ! ShippingResponse::label_file_ready( $order ) || ! $file_at_known ) && '' !== $ship_trade_no ) {
			$resp_info = self::fetch_query_result( $order );
			if ( is_array( $resp_info ) && 'SUCCESS' === (string) ( $resp_info['Status'] ?? '' ) ) {
				ShippingResponse::store_numbers( $order, $resp_info );
				$fresh = ShippingResponse::filled( $resp_info['FileNo'] ?? '' );
				if ( '' !== $fresh ) {
					ShippingResponse::store_file_no( $order, $fresh );
				}
				$order->save();
			}
		}
		// 還是沒有能下載的檔案：改走列印重新取標籤，不送空的或過期的編號。
		if ( ! ShippingResponse::label_file_ready( $order ) ) {
			wp_safe_redirect( self::label_url( 'moksafowo_payuni_shipping_print_label', (int) $order->get_id() ) );
			exit;
		}
		$file_no = ShippingResponse::filled( $order->get_meta( OrderMeta::FileNo ) );

		$download_request_args = array(
			'MerID'       => PayuniShipping::get_mer_id(),
			'Timestamp'   => time(),
			'FileNo'      => $file_no,
			'ShipTradeNo' => $ship_trade_no,
		);

		PayuniShipping::log( 'label download request args:' . wc_print_r( $download_request_args, true ) );

		$encrypted_args = PayuniShipping::encrypt( $download_request_args );

		$request_arggs = array(
			'MerID'       => PayuniShipping::get_mer_id(),
			'Version'     => '1.0',
			'EncryptInfo' => $encrypted_args,
			'HashInfo'    => PayuniShipping::hash_info( $encrypted_args ),
		);

		$forms_html = '<form id="moksafowo-payuni-print-label-form" action="' . esc_url( $api_url ) . '" method="post">';
		foreach ( $request_arggs as $k => $v ) {
			$forms_html .= '<input type="hidden" name="' . esc_attr( (string) $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		$forms_html .= '</form>';

		Interstitial::render(
			__( 'Download shipping label', 'moksa-for-woocommerce' ),
			__( 'Downloading the PAYUNi shipping label…', 'moksa-for-woocommerce' ),
			[],
			$forms_html,
			'document.getElementById("moksafowo-payuni-print-label-form").submit();'
		);
			wp_die();
	}

	/**
	 * 查單並解密；連線失敗、回應不是 PAYUNi 格式都回 WP_Error，不讓 AJAX 變成 500。
	 *
	 * @return array|\WP_Error
	 */
	private static function fetch_query_result( \WC_Order $order ) {
		try {
			$response = self::query_order( $order );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'moksafowo_payuni_query_failed', $e->getMessage() );
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$resp_obj = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! is_object( $resp_obj ) || empty( $resp_obj->EncryptInfo ) || ! is_string( $resp_obj->EncryptInfo ) ) {
			PayuniShipping::log( 'PAYUNi QUERY shipping order ' . $order->get_id() . ' unexpected response, HTTP ' . wp_remote_retrieve_response_code( $response ) );
			return new \WP_Error( 'moksafowo_payuni_query_failed', __( 'PAYUNi returned an unexpected response.', 'moksa-for-woocommerce' ) );
		}
		$resp_info = PayuniShipping::decrypt( $resp_obj->EncryptInfo );
		if ( ! is_array( $resp_info ) || empty( $resp_info ) ) {
			return new \WP_Error( 'moksafowo_payuni_query_failed', __( 'PAYUNi returned an unexpected response.', 'moksa-for-woocommerce' ) );
		}
		$resp_info = map_deep( $resp_info, static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : $v );
		// 查單回應含收件人地址，log 只記序號與狀態。
		$pick = static fn( string $k ): string => is_scalar( $resp_info[ $k ] ?? null ) ? (string) $resp_info[ $k ] : '';
		PayuniShipping::log( sprintf( 'PAYUNi QUERY shipping order %d: ShipTradeNo=%s Status=%s ShipStatus=%s Message=%s', $order->get_id(), $pick( 'ShipTradeNo' ), $pick( 'Status' ), $pick( 'ShipStatus' ), $pick( 'Message' ) ) );
		return $resp_info;
	}

	/** 列印／下載標籤的 AJAX 網址（開在新分頁）。 */
	private static function label_url( string $action, int $order_id ): string {
		return add_query_arg(
			array(
				'action'   => $action,
				'orderids' => $order_id,
				'service'  => ShipType::TCAT,
				'security' => wp_create_nonce( 'moksafowo-payuni-shipping-order' ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	public static function create_order( $order ) {

		$request_args = self::build_request_args( $order );
		PayuniShipping::log( 'Create PAYUNi shipping order request args:' . wc_print_r( $request_args, true ), 'info' );
		\Moksafowo\Modules\Shipping\Order\BookingGuard::begin( $order, 'payuni', (string) ( $request_args['MerTradeNo'] ?? '' ) );
		$encrypted_args = PayuniShipping::encrypt( $request_args );
		$url            = self::get_api_url( $order, 'trade' );

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 45,
				'httpversion' => '1.0',
				'blocking'    => true,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'User-Agent'   => 'WordPress',
				),
				'body'        => array(
					'MerID'       => PayuniShipping::get_mer_id(),
					'Version'     => self::get_api_version( $order, 'trade' ),
					'EncryptInfo' => $encrypted_args,
					'HashInfo'    => PayuniShipping::hash_info( $encrypted_args ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			PayuniShipping::log( 'Create PAYUNi shipping order:' . wc_print_r( $response, true ), 'error' );
		}

		return $response;
	}

	public static function query_order( \WC_Order $order ) {

		$request_args = self::build_request_args( $order, 'query' );
		PayuniShipping::log( 'PAYUNi query shipping order request args:' . wc_print_r( $request_args, true ), 'info' );
		$encrypted_args = PayuniShipping::encrypt( $request_args );
		$url            = self::get_api_url( $order, 'query' );

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 45,
				'httpversion' => '1.0',
				'blocking'    => true,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'User-Agent'   => 'WordPress',
				),
				'body'        => array(
					'MerID'       => PayuniShipping::get_mer_id(),
					'Version'     => self::get_api_version( $order, 'query' ),
					'EncryptInfo' => $encrypted_args,
					'HashInfo'    => PayuniShipping::hash_info( $encrypted_args ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$order->add_order_note( sprintf( /* translators: %s: error message */ __( 'The PAYUNi shipment lookup failed: %s', 'moksa-for-woocommerce' ), $response->get_error_message() ) );
			PayuniShipping::log( 'Query PAYUNi shipping order:' . wc_print_r( $response, true ), 'error' );
			throw new \Exception( esc_html( $response->get_error_message() ), (int) $response->get_error_code() );
		}

		return $response;
	}

	private static function build_request_args( \WC_Order $order, $action = 'trade' ) {

		$args = array();

		$args['MerID']     = PayuniShipping::get_mer_id();
		$args['Timestamp'] = time();

		if ( $action === 'trade' ) {

			$args['MerTradeNo']  = self::get_prefixed_order_no( $order );
			$args['GoodsType']   = $order->get_meta( OrderMeta::GoodsType );
			$args['LgsType']     = $order->get_meta( OrderMeta::LgsType );
			$args['ShipType']    = $order->get_meta( OrderMeta::ShipType );
			$args['TradeAmt']    = self::get_trade_amt( $order );
			$args['ServiceType'] = ( 'cod' === $order->get_payment_method() ) ? '1' : '3';
			$args['StoreID']     = $order->get_meta( OrderMeta::StoreId );

			$args['Consignee']       = $order->get_shipping_last_name() . $order->get_shipping_first_name();
			$args['ConsigneeMail']   = $order->get_billing_email();
			$args['ConsigneeMobile'] = PayuniShipping::moksafowo_payuni_get_shipping_phone( $order );

			$args['RefundStoreID'] = '';
			$args['SenderName']    = get_option( 'moksafowo_payuni_shipping_sender_name' );
			$args['SenderMobile']  = get_option( 'moksafowo_payuni_shipping_sender_phone' );

			if ( $order->get_meta( OrderMeta::ShipType ) === ShipType::TCAT ) {
				$args['StoreID']          = '';
				$args['DeliveryTimeTag']  = PayuniShipping::get_tcat_delivery_time();
				$args['ConsigneeAddress'] = self::moksafowo_payuni_get_api_order_address( $order );
				$args['ProdDesc']         = self::get_items_infos( $order );
				$args['NotifyURL']        = wc()->api_request_url( 'moksafowo_payuni_shipping_tcat_notify' );
			} else {
				$args['NotifyURL'] = wc()->api_request_url( 'moksafowo_payuni_shipping_711_notify' );
			}
		} elseif ( $action === 'query' ) {

			$args['LgsType']     = $order->get_meta( OrderMeta::LgsType );
			$args['ShipTradeNo'] = $order->get_meta( OrderMeta::ShipTradeNo );
		}

		return apply_filters( 'moksafowo_payuni_shipping_order_request_args', $args, $order );
	}

	public static function update_order_logistic_meta( $order, $resp_obj ) {

		$resp_obj      = (array) $resp_obj;
		$value         = static fn( string $key ): string => self::filled_value( $resp_obj, $key );
		$odno          = $value( 'Odno' );
		$partner_id    = $value( 'PartnerId' );
		$validation_no = $value( 'ValidationNo' );
		$lgs_type      = $value( 'LgsType' );

		// 查詢回應沒帶物流單號時不能把訂單上的清掉，否則訂單頁的動作按鈕會消失。
		if ( '' !== $value( 'ShipTradeNo' ) ) {
			$order->update_meta_data( OrderMeta::ShipTradeNo, $value( 'ShipTradeNo' ) );
		}

		if ( '' !== $odno ) {
			$order->update_meta_data( OrderMeta::Odno, $odno );
		}

		if ( '' !== $partner_id ) {
			$order->update_meta_data( OrderMeta::PartnerId, $partner_id );
		}

		// 還沒印單時 PAYUNi 回「-」，湊出來的寄件代碼會變成「--」被當成已印。
		if ( LgsType::C2C === $lgs_type ) {
			if ( '' !== $validation_no && '' !== $odno ) {
				$order->update_meta_data( OrderMeta::ValidationNo, $validation_no );
				$order->update_meta_data( OrderMeta::ShipNo, $odno . $validation_no );
			}
		} elseif ( LgsType::B2C === $lgs_type ) {
			if ( '' !== $partner_id && '' !== $odno ) {
				$order->update_meta_data( OrderMeta::ShipNo, $partner_id . $odno );
			}
		}

		if ( ShipType::TCAT === $value( 'ShipType' ) || LgsType::HOME === $lgs_type ) {
			if ( '' !== $odno ) {
				$order->update_meta_data( OrderMeta::ShipNo, $odno );
			}
			if ( '' !== $value( 'FileNo' ) ) {
				ShippingResponse::store_file_no( $order, $value( 'FileNo' ) );
			}
		}

		if ( array_key_exists( 'ShipStatus', $resp_obj ) && '-' !== $resp_obj['ShipStatus'] ) {
			$order->update_meta_data( OrderMeta::ShipStatus, $resp_obj['ShipStatus'] );
		}

		if ( array_key_exists( 'ShipStatusDesc', $resp_obj ) && '-' !== $resp_obj['ShipStatusDesc'] ) {
			$order->update_meta_data( OrderMeta::ShipStatusDesc, $resp_obj['ShipStatusDesc'] );
		}

		if ( array_key_exists( 'ShipStatusTime', $resp_obj ) && '-' !== $resp_obj['ShipStatusTime'] ) {
			$order->update_meta_data( OrderMeta::ShipStatusTime, $resp_obj['ShipStatusTime'] );
		}

		// 列表和通知信讀的是拆單紀錄。
		ShippingResponse::store_numbers( $order, (array) $resp_obj );

		$order->save();
	}

	/** PAYUNi 用「-」表示還沒有值，跟空字串一樣處理。 */
	private static function filled_value( array $data, string $key ): string {
		$v = is_scalar( $data[ $key ] ?? null ) ? trim( (string) $data[ $key ] ) : '';
		return '-' === $v ? '' : $v;
	}

	public static function moksafowo_payuni_get_api_order_address( $order ) {
		return \Moksafowo\Modules\Address\ChineseAddress::shipping( $order );
	}

	private static function get_prefixed_order_no( $order ) {
		$prefix = apply_filters( 'moksafowo_payuni_shipping_order_prefix', '' );
		return $prefix . $order->get_order_number();
	}

	private static function get_api_url( $order, $action ) {
		$api_url = '';

		if ( $action === 'query' ) {
			$api_url = PayuniShipping::$api_url . '/logistics/' . $action;
			return $api_url;
		}

		if ( ! empty( $order->get_meta( OrderMeta::ShipType ) ) && $order->get_meta( OrderMeta::ShipType ) !== ShipType::TCAT ) {
			$api_url = PayuniShipping::$api_url . '/logistics/' . $action;
		} else {
			$api_url = PayuniShipping::$api_url . '/home_delivery/' . $action;
		}
		return $api_url;
	}

	public static function get_trade_amt( \WC_Order $order ) {
		if ( $order->get_payment_method() === 'cod' ) {
			// PAYUNi 只收整數。
			$share = PackageShare::for_provider( $order, 'moksafowo_payuni_shipping_' );
			$total = null !== $share && '' === $share['error'] ? $share['amount'] : (int) round( (float) $order->get_total() - (float) $order->get_total_refunded() );
		} else {
			if ( (float) $order->get_total() === 0.0 ) {
				$total = $order->get_subtotal() + $order->get_shipping_total() - $order->get_total_refunded();
			} else {
				$total = $order->get_total() - $order->get_total_refunded();
			}

			if ( $total < 30 ) {
				$total = 30;
			} elseif ( $total > 20000 ) {
				$total = 20000;
			}
		}

		return $total;
	}

	private static function get_api_version( $order, $action ) {
		return '1.1';
	}

	private static function get_items_infos( $order ) {
		$items     = $order->get_items();
		$item_name = '';
		foreach ( $items as $item ) {
			$item_name .= $item['name'];
			if ( end( $items )['name'] !== $item['name'] ) {
				$item_name .= ',';
			}
		}

		$cleaned_item_name = mb_substr( $item_name, 0, 20 );
		return $cleaned_item_name;
	}

	private static function get_next_business_day( \DateTime $start_date, $days_to_add ) {
		$date = clone $start_date;
		$date->modify( '+' . $days_to_add . ' days' );

		$day_of_week = (int) $date->format( 'w' );
		// PAYUNi 不收週末出貨日。
		if ( $day_of_week === 0 ) {
			$date->modify( '+1 day' );
		} elseif ( $day_of_week === 6 ) {
			$date->modify( '+2 days' );
		}

		return $date;
	}
}
