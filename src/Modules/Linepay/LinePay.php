<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Linepay;

use Exception;
use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Linepay\Admin\OrderMetaBox;
use Moksafowo\Modules\Linepay\Api\PaymentRequest;
use Moksafowo\Modules\Linepay\Api\PaymentResponse;
use Moksafowo\Modules\Linepay\Gateways\Credit;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class LinePay {

	private static $instance;

	/** 都是未付款狀態。 */
	public const FAIL_STATUSES = [ 'wc-failed', 'wc-cancelled', 'wc-pending', 'wc-on-hold' ];

	/*
	 * 下面這些設定值第一次用到時才讀進來（load_settings）；外掛內部用，
	 * 要讀請用 fail_order_status()、detail_note_enabled()、env_status()、get_channel_info()。
	 */
	public static $fail_order_status;
	public static $detail_payment_status_note_enabled;
	public static $log_enabled = false;
	public static $log         = false;
	public static $allowed_payments;
	public static $enable_sandbox;
	public static $env_status;
	public static $channel_info;
	public static $currency_scales;

	/**
	 * 設定讀過沒有。
	 *
	 * @var bool
	 */
	private static bool $settings_loaded = false;

	/**
	 * LINE Pay 的設定只有付款、退款、記錄與後台卡片用得到，第一次用到時才一次讀進來，
	 * 一般頁面不必為它查資料庫。
	 */
	public static function load_settings(): void {
		if ( self::$settings_loaded ) {
			return;
		}
		self::$settings_loaded = true;

		self::$fail_order_status = (string) get_option( 'moksafowo_linepay_payment_fail_order_status', 'wc-failed' );
		if ( ! in_array( self::$fail_order_status, self::FAIL_STATUSES, true ) ) {
			self::$fail_order_status = 'wc-failed';
		}
		self::$detail_payment_status_note_enabled = wc_string_to_bool( get_option( 'moksafowo_linepay_detail_status_note_enabled' ) );
		self::$log_enabled                        = 'yes' === get_option( 'moksafowo_linepay_debug_log_enabled', 'no' );
		self::$enable_sandbox                     = wc_string_to_bool( get_option( 'moksafowo_linepay_sandboxmode_enabled' ) );
		self::$env_status                         = self::$enable_sandbox ? Constants::ENV_SANDBOX : Constants::ENV_REAL;

		self::$channel_info = array(
			Constants::ENV_REAL    => array(
				'channel_id'     => (string) get_option( 'moksafowo_linepay_channel_id', '' ),
				'channel_secret' => (string) get_option( 'moksafowo_linepay_channel_secret', '' ),
			),
			Constants::ENV_SANDBOX => array(
				'channel_id'     => (string) get_option( 'moksafowo_linepay_sandbox_channel_id', '' ),
				'channel_secret' => (string) get_option( 'moksafowo_linepay_sandbox_channel_secret', '' ),
			),
		);
	}

	public static function fail_order_status(): string {
		self::load_settings();
		return (string) self::$fail_order_status;
	}

	public static function detail_note_enabled(): bool {
		self::load_settings();
		return (bool) self::$detail_payment_status_note_enabled;
	}

	public static function env_status(): string {
		self::load_settings();
		return (string) self::$env_status;
	}

	public static function is_sandbox(): bool {
		return Constants::ENV_SANDBOX === self::env_status();
	}

	public static function init(): void {

		self::get_instance();

		self::$currency_scales = array(
			'TWD' => 0,
		);

		self::$allowed_payments = array(
			'moksafowo-linepay' => Credit::class,
		);

		\Moksafowo\Support\RequestScope::front( [ PaymentResponse::class, 'init' ] );
		add_action( 'woocommerce_order_status_pending', [ Api\PaymentRequest::class, 'forget_unclear' ], 10, 2 );
		\Moksafowo\Support\RequestScope::order_screen( [ OrderMetaBox::class, 'init' ] );

		add_filter( 'woocommerce_payment_gateways', array( self::get_instance(), 'add_moksafowo_linepay_payment_gateway' ) );
		add_action( 'wp_enqueue_scripts', array( self::get_instance(), 'enqueue_scripts' ), 9 );
		add_action( 'admin_enqueue_scripts', array( self::get_instance(), 'admin_scripts' ), 9 );

		add_action( 'wp_ajax_moksafowo_linepay_confirm', array( self::get_instance(), 'ajax_confirm_payment' ) );
	}

	public function ajax_confirm_payment(): void {

		check_ajax_referer( 'moksafowo-linepay-confirm', 'security' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ), 403 );
		}

		$order_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order instanceof \WC_Order || ! str_starts_with( (string) $order->get_payment_method(), 'moksafowo-linepay' ) ) {
			wp_send_json_error( array( 'message' => __( 'That order could not be found.', 'moksa-for-woocommerce' ) ), 404 );
		}

		// 跟退款共用訂單鎖；有結果未知的退款或請款要先處理完。
		$not_ready = \Moksafowo\Refund\Guard::not_ready( $order );
		if ( null !== $not_ready ) {
			wp_send_json_error( array( 'message' => $not_ready ), 409 );
		}

		$gateway = new Credit();
		$request = new PaymentRequest( $gateway );

		try {
			$authorized = Constants::PAYMENT_STATUS_AUTHED === $order->get_meta( Keys::LINEPAY_PAYMENT_STATUS )
				&& wc_string_to_bool( $order->get_meta( Keys::LINEPAY_CONFIRMED ) );
			if ( $authorized ? $request->capture( $order ) : $request->confirm( $order->get_id(), false ) ) {
				$order->add_order_note( __( 'LINE Pay confirmed the payment', 'moksa-for-woocommerce' ) );
				wp_send_json(
					array(
						'success' => true,
						'message' => __( 'The payment was confirmed.', 'moksa-for-woocommerce' ),
					)
				);
			}
		} catch ( Exception $e ) {

			$order->add_order_note( sprintf( /* translators: %s: error message */ __( 'LINE Pay could not confirm the payment: %s', 'moksa-for-woocommerce' ), $e->getMessage() ) );
			wp_send_json(
				array(
					'success' => false,
					'message' => $e->getMessage(),
				)
			);
		}
	}

	public static function get_channel_info(): array {
		self::load_settings();
		return self::$channel_info[ self::$env_status ];
	}

	public function add_moksafowo_linepay_payment_gateway( $methods ) {
		return array_merge( $methods, self::$allowed_payments );
	}

	public function enqueue_scripts(): void {
		if ( ! is_checkout() && ! is_cart() && ! is_wc_endpoint_url( 'view-order' ) && ! is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		wp_enqueue_style( 'moksafowo-linepay-public', MOKSAFOWO_PLUGIN_URL . 'src/Modules/Linepay/assets/css/moksafowo-linepay-public.css', array(), MOKSAFOWO_VERSION );
	}

	public function admin_scripts( $hook = '' ): void {
		$hook = (string) $hook;
		if ( ! \Moksafowo\Modules\Shared\Admin\AdminScreen::is_order_edit( $hook ) && ! \Moksafowo\Modules\Shared\Admin\AdminScreen::is_moksa_settings( $hook ) ) {
			return;
		}

		wp_enqueue_script( 'moksafowo-linepay-admin', MOKSAFOWO_PLUGIN_URL . 'src/Modules/Linepay/assets/js/moksafowo-linepay-admin.js', array(), MOKSAFOWO_VERSION, true );
		wp_enqueue_style( 'moksafowo-linepay-admin', MOKSAFOWO_PLUGIN_URL . 'src/Modules/Linepay/assets/css/moksafowo-linepay-admin.css', array(), MOKSAFOWO_VERSION );

		wp_localize_script(
			'moksafowo-linepay-admin',
			'moksafowo_linepay',
			array(
				'ajax_url'      => admin_url( 'admin-ajax.php' ),
				'confirm_nonce' => wp_create_nonce( 'moksafowo-linepay-confirm' ),
				'confirm_msg'   => __( 'Capture the payment on this LINE Pay order? This cannot be undone.', 'moksa-for-woocommerce' ),
				'error_msg'     => __( 'Connection error. Please try again later.', 'moksa-for-woocommerce' ),
			)
		);
	}

	public static function log( $message, string $level = 'info' ): void {
		self::load_settings();
		if ( ! self::$log_enabled ) {
			return;
		}
		$msg    = is_string( $message ) ? $message : (string) wp_json_encode( $message );
		$method = in_array( $level, array( 'info', 'warning', 'error', 'debug' ), true ) ? $level : 'info';
		Logger::{$method}( 'linepay', $msg );
	}

	public function __construct() {}


	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}
}
