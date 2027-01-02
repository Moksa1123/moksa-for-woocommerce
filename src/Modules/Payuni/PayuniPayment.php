<?php

namespace Moksafowo\Modules\Payuni;

use Moksafowo\Modules\Payuni\Admin\OrderList;
use Moksafowo\Modules\Payuni\Admin\OrderMetaBoxes;
use Moksafowo\Modules\Payuni\Api\PaymentRequest;
use Moksafowo\Modules\Payuni\Api\PaymentResponse;
use Moksafowo\Modules\Payuni\Gateways\Aftee;
use Moksafowo\Modules\Payuni\Gateways\ApplePay;
use Moksafowo\Modules\Payuni\Gateways\Atm;
use Moksafowo\Modules\Payuni\Gateways\Credit;
use Moksafowo\Modules\Payuni\Gateways\CreditRed;
use Moksafowo\Modules\Payuni\Gateways\ICash;
use Moksafowo\Modules\Payuni\Gateways\JKoPay;
use Moksafowo\Modules\Payuni\Gateways\Unified;
use Moksafowo\Modules\Payuni\Gateways\CreditInstallment3;
use Moksafowo\Modules\Payuni\Gateways\CreditInstallment6;
use Moksafowo\Modules\Payuni\Gateways\CreditInstallment9;
use Moksafowo\Modules\Payuni\Gateways\CreditInstallment12;
use Moksafowo\Modules\Payuni\Gateways\CreditInstallment18;
use Moksafowo\Modules\Payuni\Gateways\CreditInstallment24;
use Moksafowo\Modules\Payuni\Gateways\CreditInstallment30;
use Moksafowo\Modules\Payuni\Gateways\CreditUnionPay;
use Moksafowo\Modules\Payuni\Gateways\Cvs;
use Moksafowo\Modules\Payuni\Gateways\GooglePay;
use Moksafowo\Modules\Payuni\Gateways\LinePay;
use Moksafowo\Modules\Payuni\Gateways\SamsungPay;
use Moksafowo\Modules\Payuni\Settings\SettingsTab;
use Moksafowo\Modules\Payuni\Utils\OrderMeta;



defined( 'ABSPATH' ) || exit;


class PayuniPayment {



	private static $instance;


	public static $log_enabled = false;


	public static $log = false;


	public static $allowed_payments;


	public static $available_installments;


	public static $einvoice_enabled;


	public static $order_metas;


	public static $notify_url;


	public function __construct() {}



	public static function init() {

		self::get_instance();

		add_action( 'after_setup_theme', array( self::get_instance(), 'plugin_i18n' ), 20 );
		add_action( 'woocommerce_init', array( self::get_instance(), 'plugin_init' ), 30 );

		add_filter( 'woocommerce_payment_gateways', array( self::get_instance(), 'add_payuni_payment_gateway' ) );
		add_action( 'wp_enqueue_scripts', array( self::get_instance(), 'moksafowo_payuni_checkout_enqueue_scripts' ), 9 );
		add_action( 'admin_enqueue_scripts', array( self::get_instance(), 'moksafowo_payuni_admin_scripts' ), 9 );

		add_action( 'wp_ajax_moksafowo_payuni_query', array( self::get_instance(), 'moksafowo_payuni_ajax_query_payment' ) );
	}

	public function plugin_i18n() {}

	public function plugin_init() {
		self::$log_enabled      = 'yes' === get_option( 'moksafowo_payuni_payment_debug_log_enabled', 'no' );
		self::$einvoice_enabled = 'yes' === get_option( 'moksafowo_payuni_payment_einvoice_enabled', 'no' );

		OrderList::init();
		\Moksafowo\Support\RequestScope::order_screen( [ OrderMetaBoxes::class, 'init' ] );
		\Moksafowo\Support\RequestScope::front( [ PaymentResponse::class, 'init' ] );

		self::$allowed_payments = array(
			'moksafowo_payuni_unified'    => '\Moksafowo\Modules\Payuni\Gateways\Unified',
			'moksafowo_payuni_credit'     => '\Moksafowo\Modules\Payuni\Gateways\Credit',
			'moksafowo_payuni_cvs'        => '\Moksafowo\Modules\Payuni\Gateways\Cvs',
			'moksafowo_payuni_atm'        => '\Moksafowo\Modules\Payuni\Gateways\Atm',
			'moksafowo_payuni_aftee'      => '\Moksafowo\Modules\Payuni\Gateways\Aftee',
			'moksafowo_payuni_applepay'   => '\Moksafowo\Modules\Payuni\Gateways\ApplePay',
			'moksafowo_payuni_googlepay'  => '\Moksafowo\Modules\Payuni\Gateways\GooglePay',
			'moksafowo_payuni_samsungpay' => '\Moksafowo\Modules\Payuni\Gateways\SamsungPay',
			'moksafowo_payuni_linepay'    => '\Moksafowo\Modules\Payuni\Gateways\LinePay',
			'moksafowo_payuni_unionpay'   => '\Moksafowo\Modules\Payuni\Gateways\CreditUnionPay',
			'moksafowo_payuni_icash'      => '\Moksafowo\Modules\Payuni\Gateways\ICash',
			'moksafowo_payuni_jkopay'     => '\Moksafowo\Modules\Payuni\Gateways\JKoPay',
			'moksafowo_payuni_credit_red' => '\Moksafowo\Modules\Payuni\Gateways\CreditRed',
			'moksafowo_payuni_pickup_pay' => '\Moksafowo\Modules\Payuni\Gateways\PickupPay',
			'moksafowo_payuni_clicktopay' => '\Moksafowo\Modules\Payuni\Gateways\ClickToPay',
		);

		$number_of_payments = get_option( 'moksafowo_payuni_payment_installment_number_of_payments', array() );

		self::$available_installments = array(
			'moksafowo_payuni_installment_3'  => '\Moksafowo\Modules\Payuni\Gateways\CreditInstallment3',
			'moksafowo_payuni_installment_6'  => '\Moksafowo\Modules\Payuni\Gateways\CreditInstallment6',
			'moksafowo_payuni_installment_9'  => '\Moksafowo\Modules\Payuni\Gateways\CreditInstallment9',
			'moksafowo_payuni_installment_12' => '\Moksafowo\Modules\Payuni\Gateways\CreditInstallment12',
			'moksafowo_payuni_installment_18' => '\Moksafowo\Modules\Payuni\Gateways\CreditInstallment18',
			'moksafowo_payuni_installment_24' => '\Moksafowo\Modules\Payuni\Gateways\CreditInstallment24',
			'moksafowo_payuni_installment_30' => '\Moksafowo\Modules\Payuni\Gateways\CreditInstallment30',
		);

		foreach ( self::$available_installments as $key => $installment ) {
			if ( in_array( $key, $number_of_payments, true ) ) {
				self::$allowed_payments[ $key ] = $installment;
			}
		}

		self::$order_metas = array(
			OrderMeta::UNI_NO       => __( 'Trade No', 'moksa-for-woocommerce' ),
			OrderMeta::TRADE_AMOUNT => __( 'Trade Amount', 'moksa-for-woocommerce' ),
			OrderMeta::TRADE_STATUS => __( 'Trade Status', 'moksa-for-woocommerce' ),
			OrderMeta::MESSAGE      => __( 'Message', 'moksa-for-woocommerce' ),
			OrderMeta::PAID_AT      => __( 'Paid At', 'moksa-for-woocommerce' ),
			OrderMeta::CLOSE_STATUS => __( 'Close Status', 'moksa-for-woocommerce' ),
			OrderMeta::CLOSE_TIME   => __( 'Close Time', 'moksa-for-woocommerce' ),
			OrderMeta::CLOSE_AUTH   => __( 'Close Auth', 'moksa-for-woocommerce' ),
			OrderMeta::REFUND_NO    => __( 'Refund No', 'moksa-for-woocommerce' ),
			OrderMeta::REFUND_AMT   => __( 'Refund Amount', 'moksa-for-woocommerce' ),
			OrderMeta::REFUND_TIME  => __( 'Refund Time', 'moksa-for-woocommerce' ),
		);
	}


	public function add_payuni_payment_gateway( $methods ) {
		if ( ! is_array( self::$allowed_payments ) || empty( self::$allowed_payments ) ) {
			return $methods;
		}

		$all = \Moksafowo\Modules\Shared\Admin\RefundContext::needs_all_gateways();
		$ids = array();
		foreach ( self::$allowed_payments as $id => $class ) {
			if ( ! $all && ! self::should_register_gateway( $id ) ) {
				continue;
			}
			$methods[ $id ] = $class;
			$ids[]          = $id;
		}
		\Moksafowo\Settings\Preload::add_gateways( $ids );
		return $methods;
	}


	public static function should_register_gateway( string $id ): bool {
		$mode    = \Moksafowo\Settings\Memo::get( 'moksafowo_payuni_display_mode', 'multi' );
		$unified = Gateways\Unified::GATEWAY_ID;

		if ( 'single' === $mode ) {
			return $id === $unified;
		}

		if ( $id === $unified ) {
			return false;
		}

		if ( strpos( $id, 'moksafowo_payuni_installment_' ) === 0 ) {
			return true;
		}

		$allowlist = (array) \Moksafowo\Settings\Memo::get( 'moksafowo_payuni_enabled_methods', array() );
		return in_array( $id, $allowlist, true );
	}


	public static function moksafowo_payuni_checkout_enqueue_scripts() {

		if ( ! is_checkout() ) {
			return;
		}

		wp_enqueue_style( 'moksafowo-payuni-public', ( MOKSAFOWO_PLUGIN_URL . 'src/Modules/Payuni/' ) . 'assets/css/styles-public.css', array(), MOKSAFOWO_VERSION, 'all' );

		wp_enqueue_script( 'moksafowo-payuni-public', ( MOKSAFOWO_PLUGIN_URL . 'src/Modules/Payuni/' ) . 'assets/js/scripts.js', array(), MOKSAFOWO_VERSION, true );
	}


	public function moksafowo_payuni_admin_scripts( $hook = '' ) {
		$hook = (string) $hook;
		if ( ! \Moksafowo\Modules\Shared\Admin\AdminScreen::is_order_edit( $hook ) && ! \Moksafowo\Modules\Shared\Admin\AdminScreen::is_moksa_settings( $hook ) ) {
			return;
		}

		wp_enqueue_style( 'moksafowo-payuni-admin', ( MOKSAFOWO_PLUGIN_URL . 'src/Modules/Payuni/' ) . 'assets/css/styles-admin.css', array(), MOKSAFOWO_VERSION, 'all' );

		wp_enqueue_script( 'moksafowo-payuni-admin', ( MOKSAFOWO_PLUGIN_URL . 'src/Modules/Payuni/' ) . 'assets/js/scripts-admin.js', array(), MOKSAFOWO_VERSION, true );
		wp_localize_script(
			'moksafowo-payuni-admin',
			'moksafowo_payuni',
			array(
				'ajax_url'    => admin_url( 'admin-ajax.php' ),
				'query_nonce' => wp_create_nonce( 'moksafowo-payuni-query' ),
				'error_msg'   => __( 'Connection error. Please try again later.', 'moksa-for-woocommerce' ),
			)
		);
	}


	public function moksafowo_payuni_ajax_query_payment() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ), 403 );
		}
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['security'] ) ), 'moksafowo-payuni-query' ) ) {
			wp_send_json_error( array( 'message' => __( 'The security check failed. Please refresh the page and try again.', 'moksa-for-woocommerce' ) ), 403 );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'That order could not be found.', 'moksa-for-woocommerce' ) ), 404 );
		}

		$reserved_transaction_id = $order->get_transaction_id();
		$request                 = new PaymentRequest();
		try {

			if ( $request->query( $order->get_id() ) !== false ) {
				$return = array(
					'success' => true,
					'message' => __( 'The PAYUNi order lookup succeeded.', 'moksa-for-woocommerce' ),
				);
				wp_send_json( $return );
			} else {
				$return = array(
					'success' => false,
					'message' => __( 'The PAYUNi order lookup failed. See the order notes for details.', 'moksa-for-woocommerce' ),
				);
				wp_send_json( $return );
			}
		} catch ( \Exception $e ) {

			$order->add_order_note( sprintf( /* translators: %s: error message */ __( 'The PAYUNi order lookup failed: %s', 'moksa-for-woocommerce' ), $e->getMessage() ) );
			$return = array(
				'success' => false,
				'message' => $e->getMessage(),
			);
			wp_send_json( $return );

		}
	}


	public static function encrypt( $encrypt_info ) {

		$hashkey = Credentials::hashkey();
		$hashiv  = Credentials::hashiv();
		// 回空字串讓 PAYUNi 拒收，呼叫端照 API 失敗處理。
		if ( '' === $hashkey || '' === $hashiv ) {
			return '';
		}

		$tag       = '';
		$encrypted = openssl_encrypt( http_build_query( $encrypt_info ), 'aes-256-gcm', $hashkey, 0, $hashiv, $tag );
		if ( false === $encrypted ) {
			throw new \RuntimeException( 'PAYUNi AES-256-GCM encrypt failed' );
		}
		return trim( bin2hex( $encrypted . ':::' . base64_encode( $tag ) ) );
	}


	public static function decrypt( string $encrypt_str = '' ) {

		$hashkey = Credentials::hashkey();
		$hashiv  = Credentials::hashiv();
		if ( '' === $hashkey || '' === $hashiv ) {
			return [];
		}

		$blob = \Moksafowo\Http\Decode::hex( $encrypt_str );
		if ( false === $blob ) {
			return [];
		}
		// 密文本身可能含 ':::'，從後面找。
		$sep_pos = strrpos( $blob, ':::' );
		if ( false === $sep_pos ) {
			return [];
		}
		$encrypt_data = substr( $blob, 0, $sep_pos );
		$tag          = base64_decode( substr( $blob, $sep_pos + 3 ), true );
		if ( false === $tag || \Moksafowo\Crypto\Aes::TAG_BYTES !== strlen( $tag ) ) {
			return [];
		}
		$encrypt_info = openssl_decrypt( $encrypt_data, 'aes-256-gcm', $hashkey, 0, $hashiv, $tag );
		if ( false === $encrypt_info ) {
			return [];
		}
		parse_str( $encrypt_info, $encrypt_arr );
		return $encrypt_arr;
	}


	public static function hash_info( string $encrypt_str = '' ) {
		// 沒金鑰時雜湊人人算得出來，回傳不可能相符的值。
		if ( '' === Credentials::hashkey() || '' === Credentials::hashiv() ) {
			return 'NO-CREDENTIALS-' . wp_generate_password( 32, false );
		}
		return strtoupper( hash( 'sha256', Credentials::hashkey() . $encrypt_str . Credentials::hashiv() ) );
	}


	public static function build_payuni_order_no( $order_id ) {

		$order = wc_get_order( $order_id );

		$payuni_order_no = $order_id;

		$order_serial_no = $order->get_meta( OrderMeta::ORDER_SERIAL_NO );

		if ( $order_serial_no && $order_serial_no < 999 ) {
			++$order_serial_no;
			$payuni_order_no = $payuni_order_no . '-' . $order_serial_no;
		} else {
			$order_serial_no = 1;
			$payuni_order_no = $payuni_order_no . '-' . $order_serial_no;
		}

		$order->update_meta_data( OrderMeta::ORDER_SERIAL_NO, $order_serial_no );
		// 通知沒送到時查單要用它。
		$order->update_meta_data( OrderMeta::PAYUNI_ORDER_NO, $payuni_order_no );
		\Moksafowo\Modules\Shared\Gateways\UnpaidNotice::started( $order, $payuni_order_no );
		$order->update_meta_data( OrderMeta::PLUGIN_VERSION, MOKSAFOWO_VERSION );
		$order->save();

		return $payuni_order_no;
	}


	/** 只採用真的送出過這個編號的訂單，免得兩站共用帳號時通知套到別站同號訂單。 */
	public static function order_for_trade_no( string $payuni_order_no ): ?\WC_Order {
		$order = self::order_that_sent( $payuni_order_no );
		return $order && str_starts_with( (string) $order->get_payment_method(), 'moksafowo_payuni_' ) ? $order : null;
	}

	/** 送出過這個編號的訂單，不管現在用哪種付款方式。 */
	public static function order_that_sent( string $payuni_order_no ): ?\WC_Order {
		$order = wc_get_order( (int) self::parse_payuni_order_no_to_woo_order_id( $payuni_order_no ) );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		if ( hash_equals( (string) $order->get_meta( OrderMeta::PAYUNI_ORDER_NO ), $payuni_order_no ) ) {
			return $order;
		}
		$parts  = explode( '-', $payuni_order_no );
		$serial = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? (int) $parts[1] : 0;
		return 2 === count( $parts ) && $serial >= 1 && $serial <= (int) $order->get_meta( OrderMeta::ORDER_SERIAL_NO ) ? $order : null;
	}

	public static function parse_payuni_order_no_to_woo_order_id( $payuni_order_no ) {

		if ( strpos( $payuni_order_no, '-' ) !== false ) {
			return explode( '-', $payuni_order_no )[0];
		}

		return $payuni_order_no;
	}


	public static function get_refund_api_url( $payment_method ) {

		$base_api_url = Credentials::test_mode_enabled() ? 'https://sandbox-api.payuni.com.tw/api' : 'https://api.payuni.com.tw/api';

		if ( 'moksafowo-payuni-credit' === $payment_method || 'moksafowo-payuni-applepay' === $payment_method ) {
			$base_api_url .= '/trade/cancel';
		} elseif ( 'moksafowo-payuni-aftee' === $payment_method ) {
			$base_api_url .= '/trade/common/refund/aftee';
		}
		return $base_api_url;
	}

	public static function get_allowed_payments( $order = null ) {
		if ( ! $order ) {
			return self::$allowed_payments;
		}

		$plugin_version = $order->get_meta( OrderMeta::PLUGIN_VERSION );
		if ( \version_compare( $plugin_version, '1.5.0' ) >= 0 ) {
			return self::$allowed_payments;
		} else {
			$old_allowed_payments = array();
			foreach ( self::$allowed_payments as $key => $value ) {
				$old_payment_id                          = str_replace( 'upp-', '', $key );
				$old_allowed_payments[ $old_payment_id ] = $value;
			}
			return $old_allowed_payments;
		}
	}


	public static function get_allowed_install_payments( $order = null ) {
		if ( ! $order ) {
			return self::$available_installments;
		}

		$plugin_version = $order->get_meta( OrderMeta::PLUGIN_VERSION );
		if ( \version_compare( $plugin_version, '1.5.0' ) >= 0 ) {
			return self::$available_installments;
		} else {
			$old_available_payments = array();
			foreach ( self::$available_installments as $key => $value ) {
				$old_payment_id                            = str_replace( 'upp-', '', $key );
				$old_available_payments[ $old_payment_id ] = $value;
			}
			return $old_available_payments;
		}
	}


	public static function get_order_meta_key( $order, $key ) {
		$plugin_version = $order->get_meta( OrderMeta::PLUGIN_VERSION );
		if ( \version_compare( $plugin_version, '1.5.0' ) >= 0 ) {
			return $key;
		} else {
			return str_replace( '_moksafowo_payuni_', '_payuni_', $key );
		}
	}


	/** 可疑事件不受除錯開關影響，一律記錄並附來源 IP。 */
	public static function warn( string $message ): void {
		$context = [];
		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) : false;
		if ( false !== $ip ) {
			$context['remote_ip'] = $ip;
		}
		\Moksafowo\Logging\Logger::warning( 'payuni-payment', $message, $context );
	}

	public static function log( $message, $level = 'info' ) {
		if ( ! self::$log_enabled ) {
			return;
		}
		$msg    = is_string( $message ) ? $message : (string) wp_json_encode( $message );
		$method = in_array( $level, [ 'info', 'warning', 'error', 'debug' ], true ) ? $level : 'info';
		\Moksafowo\Logging\Logger::{$method}( 'payuni-payment', $msg );
	}


	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
