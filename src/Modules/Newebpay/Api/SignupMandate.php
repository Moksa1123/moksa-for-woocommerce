<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Api;

use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Http\Input;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 有開辦費的訂單：首期先用一般刷卡收全額，付款後再用十元驗證建委託，第 1 次扣款在下一期。
 * 委託單號在一段時間內重用，藍新對已建過的單號會拒絕，不會建出第二張。
 */
final class SignupMandate {

	private const ENDPOINT = 'moksafowo_newebpay_period_setup';

	/** 涵蓋上一頁、重新整理、開兩個分頁。 */
	private const SETUP_REUSE = 30 * MINUTE_IN_SECONDS;

	/** 藍新：這個單號已經建過委託。 */
	public const DUPLICATE_STATUS = 'PER10032';

	public static function boot(): void {
		add_action( 'woocommerce_api_' . self::ENDPOINT, [ self::class, 'handle_setup' ] );
		add_action( 'woocommerce_order_details_after_order_table', [ self::class, 'render_setup_button' ], 12, 1 );
	}

	public static function setup_url( \WC_Order $order ): string {
		return add_query_arg(
			[
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			],
			home_url( '/wc-api/' . self::ENDPOINT )
		);
	}

	public static function upfront_order( \WC_Order $order ): bool {
		if ( CreditPeriod::GATEWAY_ID !== $order->get_payment_method() ) {
			return false;
		}
		$schedule = CreditPeriod::schedule_for_order( $order );
		return null !== $schedule && $schedule['upfront'] > 0;
	}

	public static function pending( \WC_Order $order ): bool {
		return '' === (string) $order->get_meta( Keys::NEWEBPAY_PERIOD_NO ) && self::upfront_order( $order );
	}

	/** 已有續訂單或離下一期不到一天時，委託的期數與起扣日會對不上，不能再補建。 */
	public static function can_set_up( \WC_Order $order ): bool {
		if ( ! self::pending( $order ) ) {
			return false;
		}
		foreach ( WpSubscription::subscription_ids( $order->get_id() ) as $subscription_id ) {
			if ( ! in_array( WpSubscription::status( $subscription_id ), [ 'pending', 'active' ], true )
				|| [] !== WpSubscription::renewal_order_ids( $subscription_id ) ) {
				return false;
			}
			$next = WpSubscription::next_date( $subscription_id );
			if ( $next > 0 && $next <= time() + DAY_IN_SECONDS ) {
				return false;
			}
		}
		return true;
	}

	/** 先收首期後建的委託，第 1 次扣款就是第 2 期。 */
	public static function is_upfront( \WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( Keys::NEWEBPAY_PERIOD_UPFRONT );
	}

	public static function handle_setup(): void {
		$order_id = absint( Input::get( 'order_id' ) );
		$key      = sanitize_text_field( Input::get( 'key' ) );
		$order    = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		if ( ! self::can_set_up( $order ) ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		if ( ! $order->is_paid() ) {
			$state = self::payment_state( $order );
			if ( 'failed' === $state ) {
				wc_add_notice( __( 'The card payment did not go through. Please check the card and try again.', 'moksa-for-woocommerce' ), 'error' );
				wp_safe_redirect( $order->get_checkout_payment_url() );
				exit;
			}
			if ( 'paid' !== $state ) {
				// 結果還不確定時不能送回付款頁，否則顧客可能再刷一次。
				wc_add_notice( __( 'We are still confirming your card payment. Once it is confirmed, this page shows a button to set up automatic payments.', 'moksa-for-woocommerce' ), 'notice' );
				wp_safe_redirect( $order->get_checkout_order_received_url() );
				exit;
			}
		}

		$schedule = CreditPeriod::schedule_for_order( $order );
		if ( null === $schedule ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		$mtn = self::setup_order_no( $order );

		$form = Period::create_form(
			[
				'LangType'        => 'zh-Tw',
				'MerOrderNo'      => $mtn,
				'ProdDesc'        => CreditPeriod::prod_desc( $order ),
				'PeriodAmt'       => $schedule['amount'],
				'PeriodType'      => $schedule['type'],
				'PeriodPoint'     => $schedule['point'],
				'PeriodStartType' => 1,
				'PeriodTimes'     => (string) $schedule['times'],
				'ReturnURL'       => add_query_arg(
					[
						'order_id' => $order->get_id(),
						'key'      => $order->get_order_key(),
					],
					home_url( '/wc-api/moksafowo_newebpay_period_return' )
				),
				'NotifyURL'       => home_url( '/wc-api/moksafowo_newebpay_period_notify' ),
				'BackURL'         => $order->get_checkout_order_received_url(),
				'PayerEmail'      => (string) $order->get_billing_email(),
				'EmailModify'     => 0,
				'PaymentInfo'     => 'N',
				'OrderInfo'       => 'N',
			]
		);
		Helper::log(
			'period upfront create redirect',
			[
				'order_id' => $order->get_id(),
				'mtn'      => $mtn,
				'amount'   => $schedule['amount'],
				'times'    => $schedule['times'],
			]
		);

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title><?php esc_html_e( 'Set up automatic payments', 'moksa-for-woocommerce' ); ?></title></head>
<body style="font-family:sans-serif;text-align:center;padding:48px 16px">
<p><?php esc_html_e( 'Your payment is complete. Taking you to NewebPay to set up automatic payments for the next billing dates. Please enter your card again there.', 'moksa-for-woocommerce' ); ?></p>
<form method="post" id="moksafowo-newebpay-period-form" action="<?php echo esc_url( Period::create_url() ); ?>">
		<?php foreach ( $form as $k => $v ) : ?>
<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( (string) $v ); ?>">
		<?php endforeach; ?>
<button type="submit"><?php esc_html_e( 'Continue to NewebPay', 'moksa-for-woocommerce' ); ?></button>
</form>
		<?php wp_print_inline_script_tag( 'document.getElementById("moksafowo-newebpay-period-form").submit();' ); ?>
</body>
</html>
		<?php
		exit;
	}

	/** 一段時間內沿用同一個單號，藍新只會建一張委託；退款仍用付款那筆單號。 */
	private static function setup_order_no( \WC_Order $order ): string {
		$saved = explode( '|', (string) $order->get_meta( Keys::NEWEBPAY_PERIOD_SETUP ) );
		if ( 2 === count( $saved ) && '' !== $saved[0] && time() - (int) $saved[1] < self::SETUP_REUSE ) {
			$order->update_meta_data( Keys::NEWEBPAY_PERIOD_SETUP, $saved[0] . '|' . time() );
			$order->save();
			return $saved[0];
		}
		$mtn = Helper::generate_merchant_order_no( $order->get_id() );
		Helper::remember_related_mtn( $order, $mtn );
		$order->update_meta_data( Keys::NEWEBPAY_PERIOD_SETUP, $mtn . '|' . time() );
		$order->update_meta_data( Keys::NEWEBPAY_PERIOD_ORDER_NO, $mtn );
		$order->save();
		return $mtn;
	}

	/**
	 * 導回時幕後通知可能還沒到，先查單（只讀，不改訂單）。
	 *
	 * @return string paid、failed 或 unknown。
	 */
	private static function payment_state( \WC_Order $order ): string {
		$mtn = (string) $order->get_meta( Keys::NEWEBPAY_MERCHANT_ORDER_NO );
		if ( '' === $mtn ) {
			return 'unknown';
		}
		$amount = (int) ceil( (float) $order->get_total() );
		$query  = PaymentRequest::query( $mtn, $amount );
		if ( empty( $query['ok'] ) ) {
			return 'unknown';
		}
		$status = (string) ( $query['data']['TradeStatus'] ?? '' );
		if ( '1' === $status ) {
			return $amount === (int) ( $query['data']['Amt'] ?? 0 ) ? 'paid' : 'unknown';
		}
		return in_array( $status, [ '2', '3' ], true ) ? 'failed' : 'unknown';
	}

	/** 查詢失敗時委託可能已在扣款，仍先記下並請商家確認，避免再建第二張。 */
	public static function apply_creation( \WC_Order $order, array $result, string $period_no, string $mer_order_no ): void {
		$query = Period::query( $mer_order_no, $period_no );
		if ( $query['ok'] && in_array( (int) ( $query['data']['Status'] ?? -1 ), [ 2, 3 ], true ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: NewebPay mandate number */
					__( 'A NewebPay notice for mandate %s did not match the mandate status at NewebPay, so automatic payments were not set up. Check it in the NewebPay dashboard.', 'moksa-for-woocommerce' ),
					$period_no
				)
			);
			return;
		}

		$date_array = (string) ( $result['DateArray'] ?? '' );
		self::record( $order, $period_no, $mer_order_no, $date_array );

		$dates = array_values( array_filter( array_map( 'trim', explode( ',', $date_array ) ) ) );
		$order->add_order_note(
			sprintf(
				/* translators: 1: NewebPay mandate number, 2: first charge date, 3: amount per payment, 4: number of payments */
				__( 'NewebPay automatic payments set up — mandate %1$s. Starting %2$s, NewebPay charges %3$s each time, %4$d payments. This order already paid the sign-up fee and the first payment.', 'moksa-for-woocommerce' ),
				$period_no,
				$dates[0] ?? '-',
				(string) (int) ( $result['PeriodAmt'] ?? 0 ),
				(int) ( $result['AuthTimes'] ?? count( $dates ) )
			)
		);
		if ( ! $query['ok'] ) {
			self::alert(
				$order,
				sprintf(
					/* translators: %s: NewebPay mandate number */
					__( 'NewebPay could not be reached to confirm mandate %s. It was recorded on this order so no second mandate is created; check in the NewebPay dashboard that it is active. Each renewal is still confirmed with NewebPay before a renewal order is created.', 'moksa-for-woocommerce' ),
					$period_no
				)
			);
		}
		// 首期已付清，第一個扣款日不在今天之後就會重複扣款。
		if ( isset( $dates[0] ) && $dates[0] <= wp_date( 'Y-m-d' ) ) {
			self::alert(
				$order,
				sprintf(
					/* translators: 1: NewebPay mandate number, 2: first charge date */
					__( 'NewebPay scheduled the first charge of mandate %1$s on %2$s, but this order already paid the first payment. Check the mandate in the NewebPay dashboard and refund a double charge if there is one.', 'moksa-for-woocommerce' ),
					$period_no,
					$dates[0]
				)
			);
		}
	}

	/** 沒收到建立通知、扣款通知卻來了：查單確認後才補記委託。 */
	public static function adopt_from_charge( \WC_Order $order, array $result, string $period_no, int $times ): bool {
		$mer_order_no = (string) ( $result['MerchantOrderNo'] ?? '' );
		$query        = '' !== $mer_order_no && '' !== $period_no ? Period::query( $mer_order_no, $period_no ) : [ 'ok' => false ];
		if ( ! $query['ok'] || in_array( (int) ( $query['data']['Status'] ?? -1 ), [ 2, 3 ], true ) || (int) ( $query['data']['AlreadyTimes'] ?? 0 ) < $times ) {
			self::alert(
				$order,
				sprintf(
					/* translators: %s: NewebPay mandate number */
					__( 'NewebPay sent a charge for mandate %s, which is not recorded on this order and could not be confirmed with NewebPay. No renewal order was created. Check the mandate in the NewebPay dashboard.', 'moksa-for-woocommerce' ),
					'' !== $period_no ? $period_no : '-'
				)
			);
			return false;
		}
		self::record( $order, $period_no, $mer_order_no, '' );
		$order->add_order_note(
			sprintf(
				/* translators: %s: NewebPay mandate number */
				__( 'NewebPay automatic payments recorded from the first charge of mandate %s. This order already paid the sign-up fee and the first payment.', 'moksa-for-woocommerce' ),
				$period_no
			)
		);
		return true;
	}

	private static function record( \WC_Order $order, string $period_no, string $mer_order_no, string $date_array ): void {
		$order->update_meta_data( Keys::NEWEBPAY_PERIOD_NO, $period_no );
		$order->update_meta_data( Keys::NEWEBPAY_PERIOD_ORDER_NO, $mer_order_no );
		$order->update_meta_data( Keys::NEWEBPAY_PERIOD_UPFRONT, '1' );
		$order->delete_meta_data( Keys::NEWEBPAY_PERIOD_SETUP );
		$order->save();

		WpsPeriod::on_creation( $order, $period_no, $mer_order_no, $date_array, true );
		foreach ( WpSubscription::subscription_ids( $order->get_id() ) as $subscription_id ) {
			update_post_meta( $subscription_id, Keys::NEWEBPAY_PERIOD_UPFRONT, '1' );
		}
	}

	/** 首張訂單已付款，不改狀態；重複單號表示已建過委託，不算失敗。 */
	public static function creation_failed( \WC_Order $order, string $status, string $message ): void {
		if ( self::DUPLICATE_STATUS === $status || ! self::pending( $order ) ) {
			return;
		}
		$order->delete_meta_data( Keys::NEWEBPAY_PERIOD_SETUP );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: 1: NewebPay status, 2: message */
				__( 'NewebPay automatic payments were not set up (%1$s): %2$s. The customer can try again from the order page.', 'moksa-for-woocommerce' ),
				$status,
				$message
			)
		);
	}

	private static function alert( \WC_Order $order, string $note ): void {
		$order->add_order_note( $note );
		wp_mail(
			(string) get_option( 'admin_email' ),
			sprintf(
				/* translators: %s: order number */
				__( '[NewebPay] Order #%s: check the automatic payment mandate', 'moksa-for-woocommerce' ),
				$order->get_order_number()
			),
			$note . "\n\n" . $order->get_edit_order_url()
		);
	}

	public static function render_setup_button( $order ): void {
		if ( ! $order instanceof \WC_Order || ! $order->is_paid() || ! self::can_set_up( $order ) ) {
			return;
		}
		?>
		<section class="woocommerce-notice woocommerce-info moksafowo-newebpay-period-setup">
			<p><?php esc_html_e( 'Automatic payments for the next billing dates are not set up yet. Set them up now so the subscription keeps running.', 'moksa-for-woocommerce' ); ?></p>
			<p><a class="button" href="<?php echo esc_url( self::setup_url( $order ) ); ?>"><?php esc_html_e( 'Set up automatic payments', 'moksa-for-woocommerce' ); ?></a></p>
		</section>
		<?php
	}
}
