<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayShipping\Operations;

use Moksafowo\Modules\SmilepayShipping\Api\Helper;
use Moksafowo\Modules\SmilepayShipping\Module;
use Moksafowo\Order\Meta\Keys;

use Moksafowo\Modules\Shared\Frontend\Interstitial;

defined( 'ABSPATH' ) || exit;

final class PrintProxy {

	private const ACTION             = 'moksafowo_smilepay_shipping_print';
	private const NONCE_ACTION       = 'moksafowo_smilepay_shipping_print';
	private const ACTION_QUICK       = 'moksafowo_smilepay_shipping_print_quick';
	private const NONCE_ACTION_QUICK = 'moksafowo_smilepay_shipping_print_quick';

	private const ENDPOINTS = [
		'tcat' => Helper::ENDPOINT_TCAT_PRINT,
		'b2c'  => Helper::ENDPOINT_B2C_PRINT,
		'c2c'  => Helper::ENDPOINT_C2C_API,
		'c2cu' => Helper::ENDPOINT_C2CU_API,
	];

	private const PASSTHROUGH = [ 'Smseid', 'smseid', 'Pay_subzg', 'types', 'print_format', 'PaperModel' ];

	/** 測試模式下黑貓和 7-11 店到店的託運單速買配不提供。 */
	public static function sandbox_cannot_print( bool $sandbox, string $endpoint_key, string $pay_subzg ): bool {
		return $sandbox && ( 'tcat' === $endpoint_key || '7NET' === $pay_subzg );
	}

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle' ] );
		add_action( 'admin_post_' . self::ACTION_QUICK, [ __CLASS__, 'handle_quick' ] );
		add_filter( 'woocommerce_admin_order_actions', [ __CLASS__, 'add_print_action' ], 25, 2 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_action_assets' ] );
	}

	public static function relay_action(): string {
		return self::ACTION;
	}

	public static function relay_url(): string {
		return admin_url( 'admin-post.php' );
	}

	public static function relay_nonce(): string {
		return wp_create_nonce( self::NONCE_ACTION );
	}

	public static function relay_form_data( string $endpoint_key, array $passthrough ): array {
		$data = [
			'action'       => self::ACTION,
			'_wpnonce'     => self::relay_nonce(),
			'endpoint_key' => $endpoint_key,
		];
		foreach ( self::PASSTHROUGH as $f ) {
			if ( isset( $passthrough[ $f ] ) && '' !== (string) $passthrough[ $f ] ) {
				$data[ $f ] = (string) $passthrough[ $f ];
			}
		}
		return $data;
	}

	public static function add_print_action( array $actions, \WC_Order $order ): array {
		$method_id = '';
		foreach ( $order->get_shipping_methods() as $m ) {
			$mid = (string) $m->get_method_id();
			if ( isset( Module::method_map()[ $mid ] ) ) {
				$method_id = $mid;
				break;
			}
		}
		if ( '' === $method_id ) {
			return $actions;
		}
		$has_records = ! empty( CreateOrder::get_records( $order ) )
			|| '' !== (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_NO );
		if ( ! $has_records ) {
			return $actions;
		}

		$url                                 = wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION_QUICK . '&order_id=' . $order->get_id() ),
			self::NONCE_ACTION_QUICK . '_' . $order->get_id()
		);
		$actions['moksafowo_smilepay_print'] = [
			'url'    => $url,
			'name'   => __( 'Print SmilePay labels', 'moksa-for-woocommerce' ),
			'action' => 'moksafowo-smilepay-print',
		];
		return $actions;
	}

	public static function enqueue_action_assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'woocommerce_page_wc-orders', 'edit-shop_order' ], true ) ) {
			return;
		}
		$css = <<<'CSS'
.wc-action-button.moksafowo-smilepay-print{position:relative;}
.wc-action-button.moksafowo-smilepay-print::before{
	content:"\f193" !important;
	font-family:dashicons !important;
	font-size:16px !important;
	line-height:1 !important;
	text-indent:0 !important;
	position:absolute !important;
	top:0 !important;left:0 !important;right:0 !important;bottom:0 !important;
	display:flex !important;
	align-items:center !important;
	justify-content:center !important;
	color:#16a34a !important;
	background:none !important;
	margin:0 !important;
	padding:0 !important;
	width:auto !important;height:auto !important;
	mask:none !important;-webkit-mask:none !important;
}
.wc-action-button.moksafowo-smilepay-print:hover{background:#f1f5f9;}
CSS;
		wp_register_style( 'moksafowo-smilepay-print-actions', false, [ 'dashicons' ], MOKSAFOWO_VERSION );
		wp_enqueue_style( 'moksafowo-smilepay-print-actions' );
		wp_add_inline_style( 'moksafowo-smilepay-print-actions', $css );
	}

	public static function handle_quick(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-for-woocommerce' ), '', 403 );
		}
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		check_admin_referer( self::NONCE_ACTION_QUICK . '_' . $order_id );

		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_die( esc_html__( 'The order could not be found.', 'moksa-for-woocommerce' ), '', 404 );
		}

		$smseids = [];
		foreach ( CreateOrder::get_records( $order ) as $r ) {
			$smseid = (string) ( $r['smseid'] ?? '' );
			if ( '' !== $smseid ) {
				$smseids[] = $smseid;
			}
		}
		if ( empty( $smseids ) ) {
			$legacy = (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_NO );
			if ( '' !== $legacy ) {
				$smseids[] = $legacy;
			}
		}
		$smseids = array_values( array_unique( $smseids ) );
		if ( empty( $smseids ) ) {
			wp_die( esc_html__( 'This order has no shipment yet.', 'moksa-for-woocommerce' ), '', 400 );
		}

		$relay_url = self::relay_url();

		$paragraphs = [];
		if ( count( $smseids ) > 1 ) {
			/* translators: %d: number of packages and print windows that will open */
			$paragraphs[] = sprintf( __( 'This order is split into %d parcels, so a print window opens for each of them.', 'moksa-for-woocommerce' ), count( $smseids ) );
			$paragraphs[] = __( 'If the browser blocks the pop-ups, allow them and click Print SmilePay labels again.', 'moksa-for-woocommerce' );
		}

		$forms_html = '';
		foreach ( $smseids as $idx => $smseid ) {
			$form_data   = self::relay_form_data(
				'tcat',
				[
					'Smseid'       => $smseid,
					'print_format' => '1',
				]
			);
			$forms_html .= '<form id="f' . (int) $idx . '" method="post" action="' . esc_url( $relay_url ) . '"' . ( $idx > 0 ? ' target="_blank"' : '' ) . '>';
			foreach ( $form_data as $k => $v ) {
				$forms_html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
			$forms_html .= '</form>';
		}

		Interstitial::render(
			__( 'Print SmilePay labels', 'moksa-for-woocommerce' ),
			/* translators: %d: number of shipping labels being printed */
			sprintf( __( 'Printing %d SmilePay shipping labels…', 'moksa-for-woocommerce' ), count( $smseids ) ),
			$paragraphs,
			$forms_html,
			'var forms=document.querySelectorAll("form[id^=f]");forms.forEach(function(f,i){setTimeout(function(){f.submit();},i*800);});'
		);
		exit;
	}

	public static function handle(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-for-woocommerce' ), '', 403 );
		}
		check_admin_referer( self::NONCE_ACTION );

		$key = isset( $_POST['endpoint_key'] ) ? sanitize_key( wp_unslash( $_POST['endpoint_key'] ) ) : '';
		if ( ! isset( self::ENDPOINTS[ $key ] ) ) {
			wp_die( esc_html__( 'Unsupported print channel.', 'moksa-for-woocommerce' ), '', 400 );
		}
		$endpoint = self::ENDPOINTS[ $key ];

		$body = [];
		foreach ( self::PASSTHROUGH as $f ) {
			if ( isset( $_POST[ $f ] ) ) {
				$val = sanitize_text_field( wp_unslash( $_POST[ $f ] ) );
				if ( '' !== $val ) {
					$body[ $f ] = $val;
				}
			}
		}

		// 憑證只在伺服器端注入。
		$body['Dcvc']       = Helper::dcvc();
		$body['Verify_key'] = Helper::verify_key();
		if ( 'tcat' === $key ) {
			$body['Rvg2c'] = Helper::rvg2c();
			if ( empty( $body['print_format'] ) ) {
				$body['print_format'] = '1';
			}
		} elseif ( 'b2c' === $key ) {
			$body['Rvg2c'] = '1';
			if ( empty( $body['PaperModel'] ) ) {
				$body['PaperModel'] = '1';
			}
		}

		if ( empty( $body['Smseid'] ) && empty( $body['smseid'] ) ) {
			wp_die( esc_html__( 'The tracking number is missing.', 'moksa-for-woocommerce' ), '', 400 );
		}

		// 速買配測試環境不提供黑貓、7-11 的託運單，送出只會拿到看不懂的錯誤碼。
		if ( self::sandbox_cannot_print( Helper::is_sandbox(), $key, (string) ( $body['Pay_subzg'] ?? '' ) ) ) {
			wp_die( esc_html__( 'SmilePay test mode cannot print T-Cat or 7-ELEVEN labels; SmilePay only provides them in live mode. FamilyMart labels can be printed in test mode.', 'moksa-for-woocommerce' ), '', 400 );
		}

		$response = wp_remote_post(
			$endpoint,
			[
				'timeout' => 40,
				'body'    => $body,
			]
		);

		if ( is_wp_error( $response ) ) {
			Helper::log( 'print relay wp_error', [ 'msg' => $response->get_error_message() ] );
			wp_die( esc_html( $response->get_error_message() ) );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$html = (string) wp_remote_retrieve_body( $response );
		if ( 200 !== (int) $code ) {
			Helper::log( 'print relay http error', [ 'code' => $code ] );
			wp_die( esc_html( sprintf( 'SmilePay HTTP %d', $code ) ) );
		}

		header( 'Content-Type: text/html; charset=utf-8' );
		// 回應可能是中繼轉址頁：wp_kses 會拿掉自動送出，所以保留表單、由我們補送出，沒有表單就直接列印。
		$allow          = Interstitial::label_allowlist();
		$allow['form']  = [
			'method'         => true,
			'id'             => true,
			'name'           => true,
			'action'         => true,
			'target'         => true,
			'enctype'        => true,
			'accept-charset' => true,
		];
		$allow['input'] = [
			'type'  => true,
			'name'  => true,
			'value' => true,
			'id'    => true,
		];
		echo wp_kses( $html, $allow );
		wp_print_inline_script_tag(
			'window.addEventListener("load",function(){'
			. 'var f=document.forms["PostForm"]||document.getElementById("PostForm");'
			. 'if(!f){var fs=document.querySelectorAll("form");f=fs.length?fs[fs.length-1]:null;}'
			. 'if(f&&f.querySelector("input")){try{f.submit();return;}catch(e){}}'
			. 'window.print();'
			. '});'
		);
		exit;
	}
}
