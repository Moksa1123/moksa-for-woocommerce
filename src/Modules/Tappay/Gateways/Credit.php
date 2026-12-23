<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Tappay\Gateways;

use Moksafowo\Compatibility\Subscriptions;
use Moksafowo\Modules\Tappay\Api\Client;
use Moksafowo\Modules\Tappay\Api\Helper;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\CheckoutInput;

defined( 'ABSPATH' ) || exit;

final class Credit extends \WC_Payment_Gateway {

	public const GATEWAY_ID = 'moksafowo_tappay_credit';

	private const SUBSCRIPTION_FEATURES = [
		'subscriptions',
		'subscription_cancellation',
		'subscription_suspension',
		'subscription_reactivation',
		'subscription_amount_changes',
		'subscription_date_changes',
		'subscription_payment_method_change',
		'subscription_payment_method_change_customer',
		'subscription_payment_method_change_admin',
		'multiple_subscriptions',
	];

	public function __construct() {
		$this->id                 = self::GATEWAY_ID;
		$this->has_fields         = true;
		$this->method_title       = __( 'TapPay credit card', 'moksa-for-woocommerce' );
		$this->method_description = __( 'Secure card payments with 3-D Secure. Card details never pass through this site.', 'moksa-for-woocommerce' );
		$this->supports           = [ 'products', 'refunds' ];

		$this->init_form_fields();
		$this->init_settings();

		if ( Subscriptions::active() ) {
			$this->supports = array_merge( $this->supports, self::SUBSCRIPTION_FEATURES );
			// 顧客換卡不經 3D 驗證，可能被拿來試卡號，預設關閉。
			if ( ! self::customer_card_change_enabled() ) {
				$this->supports = array_values( array_diff( $this->supports, [ 'subscription_payment_method_change', 'subscription_payment_method_change_customer' ] ) );
			}
		}

		$this->title       = (string) $this->get_option( 'title', __( 'TapPay credit card', 'moksa-for-woocommerce' ) );
		$this->description = (string) $this->get_option( 'description', __( 'Pay securely by card, handled by TapPay.', 'moksa-for-woocommerce' ) );
		$this->enabled     = (string) $this->get_option( 'enabled', 'no' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
	}

	public function init_form_fields(): void {
		$this->form_fields = [
			'enabled'              => [
				'title'   => __( 'Enable this payment method', 'moksa-for-woocommerce' ),
				'type'    => 'checkbox',
				'default' => 'no',
			],
			'title'                => [
				'title'       => __( 'Title', 'moksa-for-woocommerce' ),
				'type'        => 'text',
				'default'     => __( 'TapPay credit card', 'moksa-for-woocommerce' ),
				'description' => __( 'The name customers see at checkout.', 'moksa-for-woocommerce' ),
				'desc_tip'    => true,
			],
			'description'          => [
				'title'       => __( 'Description', 'moksa-for-woocommerce' ),
				'type'        => 'textarea',
				'default'     => __( 'Pay securely by card, handled by TapPay.', 'moksa-for-woocommerce' ),
				'description' => __( 'The payment method description shown at checkout.', 'moksa-for-woocommerce' ),
				'desc_tip'    => true,
			],
			'customer_card_change' => [
				'title'       => __( 'Customers change cards themselves', 'moksa-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Let customers change the card on their subscriptions under My account', 'moksa-for-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'The new card is saved without 3-D Secure, so it could be misused to test stolen card numbers. Each customer can try at most 3 times a day. Not available when 3-D Secure is required. When off, change cards from the subscription edit screen instead.', 'moksa-for-woocommerce' ),
			],
		];
	}

	public static function customer_card_change_enabled(): bool {
		$settings = get_option( 'woocommerce_' . self::GATEWAY_ID . '_settings', [] );
		return is_array( $settings ) && 'yes' === ( $settings['customer_card_change'] ?? 'no' ) && ! Helper::three_domain_secure_enabled();
	}

	public function is_available(): bool {
		if ( ! parent::is_available() || ! \Moksafowo\Modules\Shared\Gateways\TwdOnly::ok() ) {
			return false;
		}
		// 首期 0 元只能綁卡，綁卡沒有 3D 驗證。
		if ( Helper::three_domain_secure_enabled() && WC()->cart && 0 >= $this->get_order_total() && class_exists( 'WC_Subscriptions_Cart' ) && \WC_Subscriptions_Cart::cart_contains_subscription() ) {
			return false;
		}
		return Helper::has_credentials();
	}

	public function payment_fields(): void {
		if ( '' !== $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
		?>
		<div class="moksafowo-tappay-fields" data-moksafowo-tappay-gateway="<?php echo esc_attr( $this->id ); ?>">
			<p class="form-row form-row-wide">
				<label for="moksafowo-tappay-card-number"><?php esc_html_e( 'Card number', 'moksa-for-woocommerce' ); ?>&nbsp;<span class="required">*</span></label>
				<span id="moksafowo-tappay-card-number" class="moksafowo-tappay-field input-text"></span>
			</p>
			<p class="form-row form-row-first">
				<label for="moksafowo-tappay-card-expiry"><?php esc_html_e( 'Expiry (MM / YY)', 'moksa-for-woocommerce' ); ?>&nbsp;<span class="required">*</span></label>
				<span id="moksafowo-tappay-card-expiry" class="moksafowo-tappay-field input-text"></span>
			</p>
			<p class="form-row form-row-last">
				<label for="moksafowo-tappay-card-ccv"><?php esc_html_e( 'CVC', 'moksa-for-woocommerce' ); ?>&nbsp;<span class="required">*</span></label>
				<span id="moksafowo-tappay-card-ccv" class="moksafowo-tappay-field input-text"></span>
			</p>
			<input type="hidden" name="moksafowo_tappay_prime" class="moksafowo-tappay-prime" value="" />
			<input type="hidden" name="moksafowo_tappay_bin" class="moksafowo-tappay-bin" value="" />
			<input type="hidden" name="moksafowo_tappay_last_four" class="moksafowo-tappay-last-four" value="" />
			<input type="hidden" name="moksafowo_tappay_issuer" class="moksafowo-tappay-issuer" value="" />
			<p class="moksafowo-tappay-error" role="alert" style="display:none;color:#b32d2e;"></p>
		</div>
		<?php
	}


	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			throw new \Exception( esc_html__( 'The order could not be found', 'moksa-for-woocommerce' ) );
		}

		$prime = CheckoutInput::post( 'moksafowo_tappay_prime' );
		$bin   = CheckoutInput::post( 'moksafowo_tappay_bin' );
		$last4 = CheckoutInput::post( 'moksafowo_tappay_last_four' );
		$bank  = CheckoutInput::post( 'moksafowo_tappay_issuer' );

		if ( '' === $prime ) {
			wc_add_notice( __( 'TapPay did not return a payment token. Please enter the card details again.', 'moksa-for-woocommerce' ), 'error' );
			return [
				'result'   => 'failure',
				'redirect' => '',
			];
		}

		$for_subscription = Subscriptions::order_has_subscription( $order );
		if ( $for_subscription && ( Subscriptions::is_changing_payment_method( $order ) || (float) $order->get_total() <= 0 ) ) {
			if ( Subscriptions::is_changing_payment_method( $order ) ) {
				// 直接 POST 也會進到這裡，不能只靠 supports。
				if ( ! self::customer_card_change_enabled() ) {
					wc_add_notice( __( 'Changing the card yourself is not available for this payment method. Please contact the store.', 'moksa-for-woocommerce' ), 'error' );
					return [
						'result'   => 'failure',
						'redirect' => '',
					];
				}
				if ( ! Subscriptions::take_card_change_slot( get_current_user_id(), self::GATEWAY_ID ) ) {
					wc_add_notice( __( 'You have changed or tried to change your card too many times today. Please try again tomorrow or contact the store.', 'moksa-for-woocommerce' ), 'error' );
					return [
						'result'   => 'failure',
						'redirect' => '',
					];
				}
			}
			if ( Helper::three_domain_secure_enabled() ) {
				wc_add_notice( __( 'This store requires 3-D Secure, so a card cannot be saved without a payment. Please choose another payment method.', 'moksa-for-woocommerce' ), 'error' );
				return [
					'result'   => 'failure',
					'redirect' => '',
				];
			}
			return $this->bind_card_only( $order, $prime, $last4 );
		}

		// 重試要換編號，TapPay 會拒重複。
		$retry        = '' !== (string) $order->get_meta( Keys::TAPPAY_ORDER_NUMBER );
		$order_number = Helper::build_order_number( $order, $retry );

		$use_3ds    = Helper::three_domain_secure_enabled();
		$result_url = add_query_arg(
			[
				'order_number' => rawurlencode( $order_number ),
				'k'            => Helper::result_token( $order ),
			],
			home_url( '/wc-api/moksafowo_tappay_result' )
		);
		$notify_url = home_url( '/wc-api/moksafowo_tappay_notify' );

		$payload = [
			'prime'               => $prime,
			'partner_key'         => Helper::partner_key(),
			'merchant_id'         => Helper::merchant_id(),
			'amount'              => (int) round( (float) $order->get_total() ),
			'currency'            => 'TWD',
			'order_number'        => $order_number,
			'details'             => self::build_details( $order ),
			'cardholder'          => [
				'phone_number' => (string) $order->get_billing_phone(),
				'name'         => trim( $order->get_formatted_billing_full_name() ),
				'email'        => (string) $order->get_billing_email(),
			],
			'three_domain_secure' => $use_3ds,
			'result_url'          => [
				'frontend_redirect_url' => $result_url,
				'backend_notify_url'    => $notify_url,
			],
		];
		if ( $for_subscription ) {
			$payload['remember'] = true;
		}

		Helper::remember_order_number( $order, $order_number );
		$resp = Client::pay_by_prime( $payload );

		Helper::log(
			'pay-by-prime',
			[
				'order_id'     => $order_id,
				'order_number' => $order_number,
				'status'       => $resp['status'],
				'msg'          => $resp['msg'],
				'needs_3ds'    => $resp['needs_3ds'],
			]
		);

		// 結果不明：先查一次，查不到才轉保留。
		$unknown = false;
		if ( ! empty( $resp['unknown'] ) ) {
			$resolved = \Moksafowo\Modules\Tappay\Api\IpnHandler::resolve_unknown_charge( $order_number, (int) $payload['amount'] );
			if ( 'paid' === $resolved['state'] ) {
				$resp = [
					'ok'          => true,
					'unknown'     => false,
					'status'      => 0,
					'msg'         => '',
					'needs_3ds'   => false,
					'payment_url' => '',
					'data'        => $resolved['record'],
				];
			} elseif ( 'unknown' === $resolved['state'] ) {
				$unknown = true;
			} else {
				$resp['msg'] = (string) ( $resolved['record']['bank_result_msg'] ?? ( $resolved['record']['msg'] ?? '' ) );
			}
		}

		// 等 TapPay 回應時，訂單可能已由另一個分頁或通知付清。
		$order = \Moksafowo\Modules\Shared\Gateways\PaidOrder::take_turn( $order );
		if ( \Moksafowo\Modules\Tappay\Api\IpnHandler::already_paid( $order, $resp['ok'] && empty( $resp['needs_3ds'] ) ? (string) ( $resp['data']['rec_trade_id'] ?? '' ) : '' ) ) {
			return [
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			];
		}

		$order->update_meta_data( Keys::TAPPAY_ORDER_NUMBER, $order_number );
		$order->update_meta_data( Keys::TAPPAY_THREE_DOMAIN_SECURE, $use_3ds ? 'yes' : 'no' );
		if ( '' !== $bin ) {
			$order->update_meta_data( Keys::TAPPAY_CARD_BIN, $bin );
		}
		if ( '' !== $last4 ) {
			$order->update_meta_data( Keys::TAPPAY_CARD_LAST4, $last4 );
		}
		if ( '' !== $bank ) {
			$order->update_meta_data( Keys::TAPPAY_CARD_ISSUER, $bank );
		}
		$rec_trade_id = (string) ( $resp['data']['rec_trade_id'] ?? '' );
		if ( '' !== $rec_trade_id ) {
			$order->update_meta_data( Keys::TAPPAY_REC_TRADE_ID, $rec_trade_id );
		}
		// 卡片在 3D 驗證前就回傳，付款確認後才寫進訂閱，免得換成沒驗證過的卡。
		if ( $for_subscription && $resp['ok'] && empty( $resp['data']['card_secret'] ) ) {
			$order->add_order_note( __( 'The card was not saved for subscription renewals because TapPay did not return it. Ask the customer to change the payment method on the subscription.', 'moksa-for-woocommerce' ) );
		} elseif ( $for_subscription && $resp['ok'] ) {
			$secret = (array) ( $resp['data']['card_secret'] ?? [] );
			if ( $resp['needs_3ds'] ) {
				$order->update_meta_data( Keys::TAPPAY_PENDING_CARD_KEY, (string) ( $secret['card_key'] ?? '' ) );
				$order->update_meta_data( Keys::TAPPAY_PENDING_CARD_TOKEN, (string) ( $secret['card_token'] ?? '' ) );
			} else {
				$this->store_card_secret( $order, $secret, $last4 );
			}
		}

		if ( $unknown ) {
			$order->update_meta_data( Keys::TAPPAY_TRANSACTION_STATUS, '-1' );
			if ( $for_subscription ) {
				$order->add_order_note( __( 'If this payment turns out to be successful, the card was not saved for subscription renewals. Ask the customer to change the payment method on the subscription.', 'moksa-for-woocommerce' ) );
			}
			return \Moksafowo\Modules\Tappay\Api\IpnHandler::hold_unknown_charge( $order, $this->get_title() );
		}

		if ( ! $resp['ok'] ) {
			$order->update_meta_data( Keys::TAPPAY_TRANSACTION_STATUS, (string) $resp['status'] );
			$order->save();
			wc_add_notice(
				sprintf(
					/* translators: 1: status code, 2: message */
					__( 'The TapPay payment failed (status code %1$d): %2$s', 'moksa-for-woocommerce' ),
					$resp['status'],
					$resp['msg']
				),
				'error'
			);
			return [
				'result'   => 'failure',
				'redirect' => '',
			];
		}

		if ( $resp['needs_3ds'] ) {
			$order->update_meta_data( Keys::TAPPAY_PAYMENT_URL, $resp['payment_url'] );
			\Moksafowo\Modules\Tappay\Api\IpnHandler::schedule_pending_check( $order );
			$order->update_status( 'pending', __( 'Waiting for the customer to finish the TapPay 3-D Secure check.', 'moksa-for-woocommerce' ) );
			$order->save();
			return [
				'result'   => 'success',
				'redirect' => $resp['payment_url'],
			];
		}

		$bank_txn  = (string) ( $resp['data']['bank_transaction_id'] ?? '' );
		$auth_code = (string) ( $resp['data']['auth_code'] ?? '' );
		if ( '' !== $bank_txn ) {
			$order->update_meta_data( Keys::TAPPAY_BANK_TRANSACTION_ID, $bank_txn );
		}
		if ( '' !== $auth_code ) {
			$order->update_meta_data( Keys::TAPPAY_AUTH_CODE, $auth_code );
		}
		$order->update_meta_data( Keys::TAPPAY_TRANSACTION_STATUS, '0' );
		if ( \Moksafowo\Modules\Shared\Gateways\PaidOrder::complete( $order, $rec_trade_id, Helper::is_sandbox() ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: rec_trade_id, 2: card last4 */
					__( 'TapPay card payment completed — transaction ID %1$s (card ending %2$s)', 'moksa-for-woocommerce' ),
					$rec_trade_id,
					$last4
				)
			);
		}
		$order->save();

		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return [
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		];
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'moksafowo_tappay_invalid_order', __( 'The order does not exist.', 'moksa-for-woocommerce' ) );
		}
		$rec_trade_id = (string) $order->get_meta( Keys::TAPPAY_REC_TRADE_ID );
		if ( '' === $rec_trade_id ) {
			return new \WP_Error( 'moksafowo_tappay_missing_rec_trade_id', __( 'The order has no TapPay transaction ID.', 'moksa-for-woocommerce' ) );
		}

		$amt = (int) round( (float) $amount );
		if ( $amt <= 0 ) {
			return new \WP_Error( 'moksafowo_tappay_invalid_amount', __( 'The refund amount must be greater than 0.', 'moksa-for-woocommerce' ) );
		}

		$result = Client::refund( $rec_trade_id, $amt );
		Helper::log(
			'refund',
			[
				'order_id'     => $order_id,
				'rec_trade_id' => $rec_trade_id,
				'amount'       => $amt,
				'status'       => $result['status'],
				'msg'          => $result['msg'],
			]
		);

		if ( ! $result['ok'] && 10024 === (int) $result['status'] && $amt < (int) round( (float) $order->get_total() ) ) {
			return new \WP_Error(
				'moksafowo_tappay_refund_fail',
				__( 'This payment has not been captured yet, so TapPay can only refund the full amount. Refund the full amount, or wait until the payment is captured.', 'moksa-for-woocommerce' )
			);
		}
		if ( ! $result['ok'] ) {
			return new \WP_Error(
				'moksafowo_tappay_refund_fail',
				sprintf(
					/* translators: 1: status code, 2: message */
					__( 'The TapPay refund failed (status code %1$d): %2$s', 'moksa-for-woocommerce' ),
					$result['status'],
					$result['msg']
				)
			);
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: rec_trade_id, 3: reason */
				__( 'The TapPay refund of NT$%1$s was submitted (transaction ID %2$s) — %3$s', 'moksa-for-woocommerce' ),
				$amt,
				$rec_trade_id,
				'' !== $reason ? $reason : __( 'No reason given', 'moksa-for-woocommerce' )
			)
		);
		$order->save();
		return true;
	}

	private function bind_card_only( \WC_Order $order, string $prime, string $last4 ): array {
		$resp = Client::bind_card(
			[
				'prime'               => $prime,
				'partner_key'         => Helper::partner_key(),
				'merchant_id'         => Helper::merchant_id(),
				'currency'            => 'TWD',
				'details'             => self::build_details( $order ),
				'three_domain_secure' => false,
				'cardholder'          => [
					'phone_number' => (string) $order->get_billing_phone(),
					'name'         => trim( $order->get_formatted_billing_full_name() ),
					'email'        => (string) $order->get_billing_email(),
				],
			]
		);
		Helper::log(
			'bind-card',
			[
				'order_id' => $order->get_id(),
				'status'   => $resp['status'],
				'msg'      => $resp['msg'],
			]
		);

		$secret = (array) ( $resp['data']['card_secret'] ?? [] );
		if ( ! $resp['ok'] || empty( $secret['card_key'] ) || empty( $secret['card_token'] ) ) {
			wc_add_notice(
				sprintf(
					/* translators: 1: status code, 2: message */
					__( 'The card could not be saved with TapPay (status code %1$d): %2$s', 'moksa-for-woocommerce' ),
					$resp['status'],
					$resp['msg']
				),
				'error'
			);
			return [
				'result'   => 'failure',
				'redirect' => '',
			];
		}

		$last4 = (string) ( $resp['data']['card_info']['last_four'] ?? $last4 );
		$this->store_card_secret( $order, $secret, $last4 );
		$order->add_order_note(
			sprintf(
				/* translators: %s: card last four digits */
				__( 'Card ending %s saved with TapPay for subscription renewals.', 'moksa-for-woocommerce' ),
				$last4
			)
		);

		if ( Subscriptions::is_changing_payment_method( $order ) ) {
			// WCS 預設會先切付款方式，這裡綁卡成功才切。
			Subscriptions::finish_payment_method_change( $order, self::GATEWAY_ID );
			return [
				'result'   => 'success',
				'redirect' => $order->get_view_order_url(),
			];
		}

		$order->payment_complete();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return [
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		];
	}

	private function store_card_secret( \WC_Order $order, array $secret, string $last4 ): void {
		$key   = (string) ( $secret['card_key'] ?? '' );
		$token = (string) ( $secret['card_token'] ?? '' );
		if ( '' === $key || '' === $token ) {
			return;
		}
		$meta = [
			Keys::TAPPAY_CARD_KEY   => $key,
			Keys::TAPPAY_CARD_TOKEN => $token,
		];
		if ( '' !== $last4 ) {
			$meta[ Keys::TAPPAY_CARD_LAST4 ] = $last4;
		}
		Subscriptions::store_payment_meta( $order, $meta );
	}

	public static function build_details( \WC_Order $order ): string {
		$names = [];
		foreach ( $order->get_items() as $item ) {
			$names[] = (string) $item->get_name();
		}
		$detail = '' !== implode( ',', $names )
			? implode( ',', $names )
			/* translators: %s: site name */
			: sprintf( __( '%s order', 'moksa-for-woocommerce' ), get_bloginfo( 'name' ) );
		return mb_substr( $detail, 0, 100 );
	}
}
