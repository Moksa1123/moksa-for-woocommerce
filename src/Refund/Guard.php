<?php

declare( strict_types=1 );

namespace Moksafowo\Refund;

use Moksafowo\Modules\Shared\Caps;
use Moksafowo\Modules\Shared\FreshOrder;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 退款前的關卡：權限 → 有結果未知的退款就擋 → 訂單編號末 4 碼 → 一次性 token → 訂單鎖（防同時的請求一起通過 WC 的可退金額檢查）。
 * 退款中金流連線失敗時 WC 會撤銷紀錄，但金流可能已退：記成「結果未知」並擋後續退款。
 */
final class Guard {

	public const AJAX_TOKEN = 'moksafowo_refund_token';

	private const LOCK_TTL  = 300;
	private const TOKEN_TTL = 600;

	private static int $active_order = 0;

	// 目前這筆不是從後台退款按鈕來的。
	private static bool $direct = false;

	private static bool $succeeded = false;

	private static string $http_problem = '';

	private static bool $api_refund = false;

	private static int $buffer_level = 0;

	private static string $captured = '';

	private static array $locks = [];

	private static string $amount = '0';

	// 這個請求裡金流已自己 flag() 的訂單，finish() 不再重記。
	private static array $flagged = [];

	public static function last4( \WC_Order $order ): string {
		$number = (string) $order->get_order_number();
		return function_exists( 'mb_substr' ) ? mb_substr( $number, -4 ) : substr( $number, -4 );
	}

	public static function unknown_list( \WC_Order $order ): array {
		$list = $order->get_meta( Keys::REFUND_UNKNOWN );
		return is_array( $list ) ? array_values( $list ) : [];
	}

	public static function issue_token( int $order_id ): string {
		$token = bin2hex( random_bytes( 16 ) ); // 只用小寫英數：sanitize_key() 會轉小寫，有持久快取時大小寫不同就查不到。
		set_transient( 'moksafowo_rtok_' . $token, get_current_user_id() . ':' . $order_id, self::TOKEN_TTL );
		return $token;
	}

	public static function ajax_new_token(): void {
		check_ajax_referer( self::AJAX_TOKEN, 'nonce' );
		$order_id = absint( wp_unslash( $_POST['order_id'] ?? 0 ) );
		if ( ! Caps::user_can( Caps::REFUND ) || ! $order_id ) {
			wp_send_json_error();
		}
		wp_send_json_success( [ 'token' => self::issue_token( $order_id ) ] );
	}

	public static function before_refund(): void {
		if ( ! check_ajax_referer( 'order-item', 'security', false ) ) {
			return;
		}
		$order_id = absint( wp_unslash( $_POST['order_id'] ?? 0 ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( ! Caps::user_can( Caps::REFUND ) ) {
			self::reject( __( 'You do not have permission to refund orders.', 'moksa-for-woocommerce' ) );
		}
		if ( self::unknown_list( $order ) ) {
			self::reject( __( 'An earlier refund on this order has an unconfirmed result. Check it under WooCommerce > Refunds to review before refunding again.', 'moksa-for-woocommerce' ) );
		}

		$confirm = sanitize_text_field( wp_unslash( $_POST['moksafowo_refund_confirm'] ?? '' ) );
		if ( '' === $confirm || ! hash_equals( self::last4( $order ), $confirm ) ) {
			self::reject( __( 'Enter the last 4 characters of the order number to confirm this refund.', 'moksa-for-woocommerce' ) );
		}

		$token = sanitize_key( wp_unslash( $_POST['moksafowo_refund_token'] ?? '' ) );
		if ( ! self::consume_token( $token, $order_id ) ) {
			self::reject( __( 'This refund was already sent, or the page has expired. Reload the order page and check the refunds before trying again.', 'moksa-for-woocommerce' ) );
		}

		if ( ! self::lock( $order_id ) ) {
			self::reject( __( 'Another refund on this order is being processed. Wait a moment and reload the page.', 'moksa-for-woocommerce' ) );
		}

		// 清快取，WC 算可退金額時才看得到剛完成的退款。
		FreshOrder::forget( $order_id );

		// 失敗時一律留訂單備註（有些金流自己不留）。
		ob_start(
			static function ( string $chunk ): string {
				self::$captured .= $chunk;
				return $chunk;
			}
		);
		self::$buffer_level = ob_get_level();
		self::$active_order = $order_id;
		self::$api_refund   = 'true' === sanitize_key( wp_unslash( $_POST['api_refund'] ?? '' ) );
		self::$amount       = (string) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['refund_amount'] ?? '0' ) ) );
		add_action( 'http_api_debug', [ __CLASS__, 'watch_http' ], 10, 5 );
		add_action( 'shutdown', [ __CLASS__, 'finish' ], 0 );
	}

	/** WC 會撤銷退款，但金流可能已經退了，所以要記下失敗的請求。 */
	public static function watch_http( $response, $context, $klass, $args, $url ): void {
		if ( 'response' !== $context || false !== strpos( (string) $url, wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return;
		}
		if ( is_wp_error( $response ) ) {
			self::$http_problem = $response->get_error_message();
		} elseif ( (int) wp_remote_retrieve_response_code( $response ) >= 500 ) {
			self::$http_problem = 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
		}
	}

	/** 所有退款來源（後台、綠界卡片、REST）成功後都經過這裡。 */
	public static function after_refund( $order_id, $refund_id ): void {
		$refund = wc_get_order( (int) $refund_id );
		$order  = wc_get_order( (int) $order_id );
		if ( ! $refund instanceof \WC_Order_Refund || ! $order instanceof \WC_Order ) {
			return;
		}
		if ( (int) $order_id === self::$active_order ) {
			self::$succeeded = true;
		}

		$refund->update_meta_data( Keys::REFUND_STATE, $refund->get_refunded_payment() ? 'gateway_done' : 'manual_done' );
		self::audit( $refund, 'refund', $refund->get_refunded_payment() ? 'gateway' : 'manual' );
		$refund->save();

		$order->update_meta_data( Keys::REFUND_FLOW, 'yes' );
		$order->save();

		InvoiceSync::start( $refund );
	}

	public static function finish(): void {
		$order_id = self::$active_order;
		if ( ! $order_id ) {
			return;
		}
		self::$active_order = 0;
		self::$direct       = false;

		// WC 的回應可能在之後開的緩衝裡，先倒進我們這層。
		if ( self::$buffer_level > 0 ) {
			while ( ob_get_level() > self::$buffer_level ) {
				ob_end_flush();
			}
			if ( ob_get_level() === self::$buffer_level ) {
				ob_end_flush();
			}
		}
		$response = self::$captured;
		if ( ! self::$succeeded && self::$api_refund && '' === self::$http_problem ) {
			$json  = json_decode( $response, true );
			$error = is_array( $json ) && empty( $json['success'] ) ? sanitize_text_field( (string) ( $json['data']['error'] ?? '' ) ) : '';
			$order = '' !== $error ? wc_get_order( $order_id ) : false;
			if ( $order instanceof \WC_Order ) {
				/* translators: 1: amount, 2: error message */
				$order->add_order_note( sprintf( __( 'The refund of %1$s did not go through: %2$s', 'moksa-for-woocommerce' ), self::money( (float) self::$amount, $order ), $error ) );
			}
		}

		if ( ! self::$succeeded && '' !== self::$http_problem && self::$api_refund && empty( self::$flagged[ $order_id ] ) ) {
			FreshOrder::forget( $order_id );
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				$list   = self::unknown_list( $order );
				$amount = self::$amount;
				$list[] = [
					'amount'  => $amount,
					'time'    => time(),
					'user'    => get_current_user_id(),
					'message' => sanitize_text_field( self::$http_problem ),
				];
				$order->update_meta_data( Keys::REFUND_UNKNOWN, $list );
				$order->update_meta_data( Keys::REFUND_OPEN, 'yes' );
				$order->add_order_note(
					sprintf(
						/* translators: %s: amount */
						__( 'The refund of %s could not be confirmed with the payment provider (connection problem). It may have been refunded already. New refunds on this order are blocked until it is checked under WooCommerce > Refunds to review.', 'moksa-for-woocommerce' ),
						self::money( (float) $amount, $order )
					)
				);
				$order->save();
				PendingPage::mark( $order_id, true );
			}
		}
		self::unlock( $order_id );
	}

	public static function enqueue( string $hook ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'shop_order', 'woocommerce_page_wc-orders' ], true ) || ! Caps::user_can( Caps::REFUND ) ) {
			return;
		}
		$order_id = absint( filter_input( INPUT_GET, 'id', FILTER_SANITIZE_NUMBER_INT ) ?: filter_input( INPUT_GET, 'post', FILTER_SANITIZE_NUMBER_INT ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		wp_enqueue_script( 'moksafowo-refund-guard', MOKSAFOWO_PLUGIN_URL . 'assets/admin/moksafowo-refund-guard.js', [ 'jquery', 'wc-admin-order-meta-boxes' ], MOKSAFOWO_VERSION, true );
		wp_localize_script(
			'moksafowo-refund-guard',
			'moksafowoRefundGuard',
			[
				'orderId' => $order_id,
				'token'   => self::issue_token( $order_id ),
				'nonce'   => wp_create_nonce( self::AJAX_TOKEN ),
				'label'   => __( 'To confirm, enter the last 4 characters of the order number', 'moksa-for-woocommerce' ),
				'unknown' => self::unknown_list( $order ) ? __( 'An earlier refund on this order has an unconfirmed result. Review it under WooCommerce > Refunds to review before refunding again.', 'moksa-for-woocommerce' ) : '',
			]
		);
	}

	/** 只記使用者 ID 與 IP 雜湊。 */
	public static function audit( \WC_Order_Refund $refund, string $step, string $result ): void {
		$log   = $refund->get_meta( Keys::REFUND_AUDIT );
		$log   = is_array( $log ) ? $log : [];
		$ip    = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$log[] = [
			'step'    => $step,
			'result'  => $result,
			'user'    => get_current_user_id(),
			'time'    => time(),
			'source'  => wp_doing_ajax() ? 'admin' : ( wp_doing_cron() ? 'cron' : ( defined( 'REST_REQUEST' ) && REST_REQUEST ? 'rest' : 'other' ) ),
			'ip_hash' => '' === $ip ? '' : substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 16 ),
		];
		$refund->update_meta_data( Keys::REFUND_AUDIT, $log );
	}

	/**
	 * 鎖名由 lock_name() 決定，其他直接用 Lock 的地方（例如折讓）拿同一把。
	 * 記下取得時寫入的時間，放鎖時只刪還是自己的那把（逾時被別人接手後就不刪）。
	 * LOCK_TTL 要比最長的退款流程長（統一金流最多 5 次請求 × 30 秒）。
	 */
	public static function lock( int $order_id, string $kind = 'refund' ): bool {
		$name = self::lock_name( $order_id, $kind );
		if ( ! Lock::acquire( $name, self::LOCK_TTL ) ) {
			return false;
		}
		// 讀不回寫入的時間（例如讀到還沒同步的從庫）就記成「不比對」，放鎖時照放，不會卡到逾時。
		$held                 = (string) self::fresh_option( $name . '.lock' );
		self::$locks[ $name ] = '' === $held ? '*' : $held;
		return true;
	}

	public static function unlock( int $order_id, string $kind = 'refund' ): void {
		$name = self::lock_name( $order_id, $kind );
		if ( isset( self::$locks[ $name ] ) && ( '*' === self::$locks[ $name ] || (string) self::fresh_option( $name . '.lock' ) === self::$locks[ $name ] ) ) {
			Lock::release( $name );
		}
		unset( self::$locks[ $name ] );
	}

	public static function lock_name( int $order_id, string $kind = 'refund' ): string {
		return 'moksafowo_lock_' . $kind . '_' . $order_id;
	}

	/** 後台按鈕先拿了鎖，WC 建退款時不重拿。 */
	public static function holds( int $order_id, string $kind = 'refund' ): bool {
		return isset( self::$locks[ 'moksafowo_lock_' . $kind . '_' . $order_id ] );
	}

	/** 請求一開始記下的「不存在」可能已經過時，清掉再讀，才是資料庫現在的值。 */
	public static function fresh_option( string $name ) {
		wp_cache_delete( $name, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
		return get_option( $name, false );
	}

	/**
	 * 所有退款來源在 WC 建紀錄前都經過。
	 *
	 * @throws \Exception 擋下時，WC 會回失敗、不建紀錄.
	 */
	public static function before_create_refund( $refund, $args ): void {
		$order_id = absint( $args['order_id'] ?? 0 );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// 同一個請求退好幾張（批次）時，先結算上一張。
		if ( self::$direct ) {
			self::finish();
		}
		$problem = self::not_ready( $order );
		if ( null !== $problem ) {
			throw new \Exception( esc_html( $problem ) );
		}
		if ( ! self::$active_order && ! empty( $args['refund_payment'] ) ) {
			self::watch_direct( $order_id, (string) wc_format_decimal( $args['amount'] ?? 0 ) );
		}
	}

	/** 不是從後台退款按鈕來的（REST API、其他外掛）：一樣要留意連線失敗，請求結束時記成結果未知。 */
	private static function watch_direct( int $order_id, string $amount ): void {
		self::$direct       = true;
		self::$active_order = $order_id;
		self::$api_refund   = true;
		self::$amount       = $amount;
		self::$succeeded    = false;
		self::$http_problem = '';
		add_action( 'http_api_debug', [ __CLASS__, 'watch_http' ], 10, 5 );
		add_action( 'shutdown', [ __CLASS__, 'finish' ], 0 );
	}

	/** 回傳擋下的原因；可以退就拿鎖並回 null。 */
	public static function not_ready( \WC_Order $order ): ?string {
		if ( self::unknown_list( $order ) ) {
			return __( 'An earlier refund on this order has an unconfirmed result. Check it under WooCommerce > Refunds to review before refunding again.', 'moksa-for-woocommerce' );
		}
		if ( ! self::holds( $order->get_id() ) ) {
			if ( ! self::lock( $order->get_id() ) ) {
				return __( 'Another refund on this order is being processed. Wait a moment and reload the page.', 'moksa-for-woocommerce' );
			}
			$id = $order->get_id();
			add_action( 'shutdown', static fn() => self::unlock( $id ), 1 );
		}
		return null;
	}

	/** 金流多步流程停在不確定狀態：比照結果未知處理並通知管理員。 */
	public static function flag( \WC_Order $order, string $amount, string $message ): void {
		self::$flagged[ $order->get_id() ] = true;
		$list                              = self::unknown_list( $order );
		$list[]                            = [
			'amount'  => $amount,
			'time'    => time(),
			'user'    => get_current_user_id(),
			'message' => sanitize_text_field( $message ),
		];
		$order->update_meta_data( Keys::REFUND_UNKNOWN, $list );
		$order->update_meta_data( Keys::REFUND_OPEN, 'yes' );
		$order->save();
		PendingPage::mark( $order->get_id(), true );
		wp_mail(
			(string) get_option( 'admin_email' ),
			/* translators: %s: order number */
			sprintf( __( 'A refund needs your attention (order #%s)', 'moksa-for-woocommerce' ), $order->get_order_number() ),
			$message . "\n\n" . admin_url( 'admin.php?page=' . PendingPage::SLUG )
		);
	}

	/** 一次性憑證：同一個只能用一次，重送、連按兩下都擋掉。 */
	public static function consume_token( string $token, int $order_id ): bool {
		if ( '' === $token ) {
			return false;
		}
		$owner = get_transient( 'moksafowo_rtok_' . $token );
		if ( get_current_user_id() . ':' . $order_id !== $owner ) {
			return false;
		}
		// 同一 token 同時送兩次，只有搶到「已用」鎖的算數；鎖留到 token 過期，不提早放。
		if ( ! Lock::acquire( self::token_lock( $token ), self::TOKEN_TTL ) ) {
			return false;
		}
		delete_transient( 'moksafowo_rtok_' . $token );
		wp_schedule_single_event( time() + self::TOKEN_TTL + 60, 'moksafowo_refund_token_cleanup', [ $token ] );
		return true;
	}

	private static function token_lock( string $token ): string {
		return 'moksafowo_rtok_' . substr( hash( 'sha256', $token ), 0, 32 );
	}

	/** 只清已過期的「已用」鎖；還在有效期內就晚點再清。 */
	public static function cleanup_token( string $token ): void {
		$token = sanitize_key( $token );
		delete_option( 'moksafowo_rtok_used_' . $token );
		$name  = self::token_lock( $token ) . '.lock';
		$since = (int) self::fresh_option( $name );
		if ( 0 === $since ) {
			return;
		}
		if ( time() - $since < self::TOKEN_TTL ) {
			wp_schedule_single_event( $since + self::TOKEN_TTL + 60, 'moksafowo_refund_token_cleanup', [ $token ] );
			return;
		}
		Lock::clear( self::token_lock( $token ) );
	}

	/** wc_price 拿掉標籤後還是 HTML 實體，備註要純文字。 */
	private static function money( float $amount, \WC_Order $order ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, [ 'currency' => $order->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function reject( string $message ): void {
		wp_send_json_error( [ 'error' => $message ] );
	}
}
