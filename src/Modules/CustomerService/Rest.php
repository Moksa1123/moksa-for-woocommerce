<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\CustomerService;

defined( 'ABSPATH' ) || exit;

/** 顧客自助查單必須讓未登入訪客存取，所以 permission_callback 為 __return_true；verify 以外的端點都要帶驗證核發的 token。 */
final class Rest {

	const NS = 'moksa-for-woocommerce/v1';

	public static function register(): void {
		register_rest_route(
			self::NS,
			'/cs/verify',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'verify' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'order'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'phone3' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'email'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/cs/order',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'order' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/cs/message',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'message' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'body'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/cs/messages',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'messages' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public static function message( \WP_REST_Request $request ): \WP_REST_Response {
		$token    = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$order_id = Verify::order_for_token( $token );
		$body     = trim( sanitize_textarea_field( (string) $request->get_param( 'body' ) ) );
		if ( $order_id <= 0 ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'message' => __( 'The session has expired. Please verify again.', 'moksa-for-woocommerce' ),
				),
				200
			);
		}
		if ( '' === $body ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'message' => __( 'Please write a message.', 'moksa-for-woocommerce' ),
				),
				200
			);
		}
		// token 有效 30 分鐘，沒有上限就能無限寫入對話並觸發通知信。
		if ( ! RateLimit::take( 'moksafowo_cs_msg_rl_' . $order_id, 30, HOUR_IN_SECONDS ) ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'message' => __( 'You have sent a lot of messages. Please wait a while before sending more.', 'moksa-for-woocommerce' ),
				),
				200
			);
		}

		$body      = mb_substr( $body, 0, 2000 );
		$order     = wc_get_order( $order_id );
		$ref       = $order instanceof \WC_Order ? '#' . $order->get_order_number() : '#' . $order_id;
		$thread_id = Threads::open_or_get( $order_id, $ref );

		$history = Threads::get_messages( $thread_id );
		Threads::add_message( $thread_id, 'customer', $body );

		$ai = null;
		if ( AiReply::enabled() && AiReply::rate_ok( $order_id, self::ip() ) ) {
			$ai = AiReply::generate( $order_id, $history, $body );
		}
		if ( null !== $ai ) {
			Threads::add_message( $thread_id, 'ai', $ai );
		}
		// AI 會在不確定時說「已轉交專人」，沒通知就沒人跟進。
		self::notify_staff( $order_id, $ref );

		return new \WP_REST_Response(
			array(
				'ok'       => true,
				'messages' => Threads::get_messages( $thread_id ),
			),
			200
		);
	}

	public static function messages( \WP_REST_Request $request ): \WP_REST_Response {
		$token    = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$order_id = Verify::order_for_token( $token );
		if ( $order_id <= 0 ) {
			return new \WP_REST_Response( array( 'ok' => false ), 200 );
		}
		$thread_id = Threads::thread_id_for_order( $order_id );
		return new \WP_REST_Response(
			array(
				'ok'       => true,
				'messages' => $thread_id > 0 ? Threads::get_messages( $thread_id ) : array(),
			),
			200
		);
	}

	private static function notify_staff( int $order_id, string $ref ): void {
		$to = (string) get_option( 'admin_email' );
		if ( '' === $to ) {
			return;
		}
		$sent_key = 'moksafowo_cs_notified_' . $order_id;
		if ( get_transient( $sent_key ) ) {
			return;
		}
		set_transient( $sent_key, 1, 15 * MINUTE_IN_SECONDS );
		$subject = sprintf(
			/* translators: %s: order ref */
			__( '[Support] New message on order %s', 'moksa-for-woocommerce' ),
			$ref
		);
		$link = admin_url( 'admin.php?page=moksafowo-ai&tab=inbox' );
		$line = sprintf(
			/* translators: 1: order ref, 2: inbox url */
			__( 'The customer on order %1$s left a message in storefront support. Reply from the support messages screen: %2$s', 'moksa-for-woocommerce' ),
			$ref,
			$link
		);
		wp_mail( $to, $subject, $line );
	}

	public static function verify( \WP_REST_Request $request ): \WP_REST_Response {
		$order_ref = sanitize_text_field( (string) $request->get_param( 'order' ) );
		$phone3    = sanitize_text_field( (string) $request->get_param( 'phone3' ) );
		$email     = sanitize_email( (string) $request->get_param( 'email' ) );

		$result = Verify::attempt( $order_ref, $phone3, $email, self::ip() );
		if ( empty( $result['ok'] ) ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'message' => __( 'That order was not found, or the details did not match. Please check the order number, the last three digits of your billing phone and your billing email, then try again.', 'moksa-for-woocommerce' ),
				),
				200
			);
		}

		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'token'   => (string) $result['token'],
				'summary' => CustomerView::summary( (int) $result['order_id'] ),
			),
			200
		);
	}

	public static function order( \WP_REST_Request $request ): \WP_REST_Response {
		$token    = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$order_id = Verify::order_for_token( $token );
		if ( $order_id <= 0 ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'message' => __( 'The session has expired. Please enter your order number again.', 'moksa-for-woocommerce' ),
				),
				200
			);
		}

		$summary = CustomerView::summary( $order_id );
		if ( null === $summary ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'message' => __( 'No order details were found.', 'moksa-for-woocommerce' ),
				),
				200
			);
		}

		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'summary' => $summary,
			),
			200
		);
	}

	private static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = ( $ip && filter_var( $ip, FILTER_VALIDATE_IP ) ) ? $ip : '0.0.0.0';
		/** 站台在反向代理後面時回傳真實 IP；只能信任自己代理加上的標頭。 */
		$filtered = (string) apply_filters( 'moksafowo_customer_service_client_ip', $ip );
		return filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : $ip;
	}
}
