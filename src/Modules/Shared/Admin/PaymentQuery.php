<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Admin;

defined( 'ABSPATH' ) || exit;

// 模組用 moksafowo_payment_query_handlers 接上：payment_method 前綴 => callable( \WC_Order ): array{ok, message, lines}，lines 會顯示並寫進訂單備註。
final class PaymentQuery {

	public const ACTION     = 'moksafowo_payment_query';
	public const NONCE      = 'moksafowo_payment_query';
	public const CAPABILITY = 'edit_shop_orders';

	public static function boot(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ __CLASS__, 'handle' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	/** @return array<string,callable> payment_method 前綴 => 查詢 callable */
	public static function handlers(): array {
		$out = [];
		foreach ( (array) apply_filters( 'moksafowo_payment_query_handlers', [] ) as $prefix => $cb ) {
			if ( is_callable( $cb ) ) {
				$out[ (string) $prefix ] = $cb;
			}
		}
		return $out;
	}

	private static function handler_for( \WC_Order $order ): ?callable {
		$method = (string) $order->get_payment_method();
		foreach ( self::handlers() as $prefix => $cb ) {
			if ( '' !== $prefix && str_starts_with( $method, $prefix ) ) {
				return $cb;
			}
		}
		return null;
	}

	public static function render_button( \WC_Order $order ): string {
		if ( null === self::handler_for( $order ) ) {
			return '';
		}
		return sprintf(
			'<p style="margin-top:10px;"><button type="button" class="button button-small moksafowo-payment-query" data-order-id="%1$s" data-nonce="%2$s">%3$s</button></p>',
			esc_attr( (string) $order->get_id() ),
			esc_attr( wp_create_nonce( self::NONCE ) ),
			esc_html__( 'Look up payment status', 'moksa-for-woocommerce' )
		);
	}

	public static function handle(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ], 403 );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( [ 'message' => __( 'The order could not be found.', 'moksa-for-woocommerce' ) ], 404 );
		}

		$cb = self::handler_for( $order );
		if ( null === $cb ) {
			wp_send_json_error( [ 'message' => __( 'This payment method cannot be looked up.', 'moksa-for-woocommerce' ) ], 400 );
		}

		try {
			$res = (array) $cb( $order );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ], 502 );
		}

		if ( empty( $res['ok'] ) ) {
			wp_send_json_error(
				[
					'message' => (string) ( $res['message'] ?? __( 'The payment provider could not be reached.', 'moksa-for-woocommerce' ) ),
				],
				502
			);
		}

		$lines = [];
		foreach ( (array) ( $res['lines'] ?? [] ) as $k => $v ) {
			$lines[ sanitize_text_field( (string) $k ) ] = sanitize_text_field( (string) $v );
		}
		if ( empty( $lines ) && '' !== (string) ( $res['message'] ?? '' ) ) {
			$lines[ __( 'Result', 'moksa-for-woocommerce' ) ] = sanitize_text_field( (string) $res['message'] );
		}
		$order->add_order_note( \Moksafowo\Order\Note::build( __( 'Payment status looked up', 'moksa-for-woocommerce' ), $lines ) );
		$order->save();

		wp_send_json_success(
			[
				'message' => (string) ( $res['message'] ?? '' ),
				'lines'   => $lines,
			]
		);
	}

	public static function enqueue( string $hook ): void {
		if ( ! AdminScreen::is_order_edit( $hook ) ) {
			return;
		}
		wp_register_script( 'moksafowo-payment-query', false, [ 'jquery' ], MOKSAFOWO_VERSION, true );
		wp_enqueue_script( 'moksafowo-payment-query' );
		wp_localize_script(
			'moksafowo-payment-query',
			'moksafowo_payment_query',
			[
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'action'   => self::ACTION,
				'i18n'     => [
					'running' => __( 'Looking up…', 'moksa-for-woocommerce' ),
					'ok'      => __( 'Payment provider reports:', 'moksa-for-woocommerce' ),
					'fail'    => __( 'The payment status could not be looked up: ', 'moksa-for-woocommerce' ),
					'neterr'  => __( 'Connection error. Please try again later.', 'moksa-for-woocommerce' ),
				],
			]
		);
		wp_add_inline_script( 'moksafowo-payment-query', self::inline_js() );
	}

	private static function inline_js(): string {
		return <<<'JS'
jQuery( function ( $ ) {
	var cfg = window.moksafowo_payment_query || {};
	$( document ).on( 'click', '.moksafowo-payment-query', function ( e ) {
		e.preventDefault();
		var $btn = $( this );
		var original = $btn.text();
		$btn.prop( 'disabled', true ).text( cfg.i18n.running );
		$.post( cfg.ajax_url, {
			action: cfg.action,
			order_id: $btn.data( 'order-id' ),
			nonce: $btn.data( 'nonce' )
		} ).done( function ( resp ) {
			if ( resp && resp.success && resp.data ) {
				// 備註已寫入，重載讓商家直接在訂單備註看到完整結果。
				window.location.reload();
				return;
			}
			window.alert( cfg.i18n.fail + ( ( resp && resp.data && resp.data.message ) || '' ) );
			$btn.prop( 'disabled', false ).text( original );
		} ).fail( function () {
			window.alert( cfg.i18n.fail + cfg.i18n.neterr );
			$btn.prop( 'disabled', false ).text( original );
		} );
	} );
} );
JS;
	}
}
