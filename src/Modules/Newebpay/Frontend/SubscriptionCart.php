<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Frontend;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Modules\Newebpay\PeriodMath;

defined( 'ABSPATH' ) || exit;

/**
 * WPSubscription 購物車：訂閱單獨結帳（Pro 的混合購物車會關掉原本的限制），
 * 以及定期定額不符、其他金流又被隱藏時說明原因，而不是只顯示「沒有可用的付款方式」。
 */
final class SubscriptionCart {

	public const OPTION = 'moksafowo_newebpay_subscription_alone';

	/** @var array<string,bool> */
	private static array $reasons = [];

	public static function boot(): void {
		if ( ! WpSubscription::active() ) {
			return;
		}
		add_action( 'woocommerce_check_cart_items', [ self::class, 'check_cart' ], 20 );
		add_action( 'woocommerce_cart_has_errors', [ self::class, 'print_reasons' ] );
		add_filter( 'woocommerce_no_available_payment_methods_message', [ self::class, 'no_methods_message' ] );
		if ( 'yes' !== get_option( self::OPTION, 'no' ) ) {
			return;
		}
		add_filter( 'woocommerce_add_to_cart_validation', [ self::class, 'validate_add' ], 5, 5 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', [ self::class, 'validate_store_api' ], 5, 1 );
	}

	/**
	 * 比 WPSubscription（priority 10）早，擋下後它不會再出一則提示。
	 *
	 * @param mixed $passed       前面的驗證結果。
	 * @param mixed $product_id   商品。
	 * @param mixed $quantity     數量。
	 * @param mixed $variation_id 款式。
	 * @param mixed $variation    款式屬性。
	 * @return mixed
	 */
	public static function validate_add( $passed, $product_id, $quantity = 1, $variation_id = 0, $variation = [] ) {
		unset( $quantity, $variation );
		if ( ! $passed || ! self::period_enabled() ) {
			return $passed;
		}
		$product_id   = absint( $product_id );
		$variation_id = absint( $variation_id );
		// 換成購物車記的「父商品＋款式」，同一款式才會被當成同一個訂閱。
		if ( 0 === $variation_id ) {
			$product = wc_get_product( $product_id );
			if ( $product instanceof \WC_Product && $product->is_type( 'variation' ) ) {
				$variation_id = $product_id;
				$product_id   = (int) $product->get_parent_id();
			}
		}
		$message = self::add_conflict( $product_id, $variation_id );
		if ( null === $message ) {
			return $passed;
		}
		wc_add_notice( $message, 'error' );
		return false;
	}

	/**
	 * @param mixed $product 可變商品是款式。
	 * @throws RouteException 不能和購物車裡的商品一起結帳時.
	 */
	public static function validate_store_api( $product ): void {
		if ( ! $product instanceof \WC_Product || ! self::period_enabled() ) {
			return;
		}
		$is_variation = $product->is_type( 'variation' );
		$message      = self::add_conflict(
			$is_variation ? (int) $product->get_parent_id() : (int) $product->get_id(),
			$is_variation ? (int) $product->get_id() : 0
		);
		if ( null !== $message ) {
			throw new RouteException( 'moksafowo_subscription_alone', esc_html( $message ), 400 );
		}
	}

	public static function check_cart(): void {
		$cart = WC()->cart;
		if ( ! $cart || ! self::period_enabled() ) {
			return;
		}
		$subscriptions = 0;
		$others        = 0;
		foreach ( $cart->get_cart() as $item ) {
			if ( isset( $item['subscription'] ) ) {
				++$subscriptions;
			} else {
				++$others;
			}
		}
		if ( 0 === $subscriptions ) {
			return;
		}
		if ( ( $subscriptions > 1 || $others > 0 ) && 'yes' === get_option( self::OPTION, 'no' ) ) {
			self::error( self::message( 'mixed' ) );
			return;
		}
		// 結帳頁載入時擋會把表單換成「請回購物車」，客人就沒辦法改運費；下單時（wc-ajax）照樣擋。
		if ( is_checkout() && ! wp_doing_ajax() ) {
			return;
		}
		$issue = self::period_issue();
		if ( null !== $issue ) {
			self::error( self::message( $issue ) );
		}
	}

	/**
	 * @param mixed $message 原本的訊息（已逸出）。
	 * @return mixed
	 */
	public static function no_methods_message( $message ) {
		if ( ! WC()->cart || ! self::period_enabled() ) {
			return $message;
		}
		$issue = self::period_issue();
		return null === $issue ? $message : esc_html( self::message( $issue ) );
	}

	private static function period_issue(): ?string {
		$cart = WC()->cart;
		$has  = false;
		foreach ( $cart->get_cart() as $item ) {
			if ( isset( $item['subscription'] ) ) {
				$has = true;
				break;
			}
		}
		if ( ! $has || ! self::only_period_left() ) {
			return null;
		}
		// 這時總額還沒算，開辦費要算過才在購物車裡。
		$cart->calculate_totals();
		return CreditPeriod::wps_cart_issue();
	}

	private static function add_conflict( int $product_id, int $variation_id ): ?string {
		$cart = WC()->cart;
		if ( ! $cart || $product_id <= 0 ) {
			return null;
		}
		$kind = PeriodMath::cart_conflict( $cart->get_cart(), WpSubscription::is_subscription_product( $product_id, $variation_id ), $product_id, $variation_id );
		switch ( $kind ) {
			case 'subscription_in_cart':
				return __( 'Subscriptions are checked out on their own. Check out the subscription in your cart first, or remove it, before adding this product.', 'moksa-for-woocommerce' );
			case 'another_subscription':
				return __( 'Only one subscription can be checked out at a time. Check out the subscription in your cart first, or remove it.', 'moksa-for-woocommerce' );
			case 'products_in_cart':
				return __( 'Subscriptions are checked out on their own. Check out or remove the other products in your cart first, then add this subscription.', 'moksa-for-woocommerce' );
			default:
				return null;
		}
	}

	private static function message( string $issue ): string {
		switch ( $issue ) {
			case 'mixed':
				return __( 'Subscriptions are checked out on their own. Remove the other products from your cart and order them separately.', 'moksa-for-woocommerce' );
			case 'shipping':
				return __( 'This subscription is paid by automatic card payments and cannot include a shipping fee. Choose a free shipping option.', 'moksa-for-woocommerce' );
			case 'amount':
				return __( 'A discount or extra fee in your cart changes the first payment of this subscription, so it cannot be paid by automatic card payments. Remove it and try again.', 'moksa-for-woocommerce' );
			default:
				return __( 'This subscription plan cannot be paid by automatic card payments. Please contact us.', 'moksa-for-woocommerce' );
		}
	}

	private static function error( string $message ): void {
		self::$reasons[ $message ] = true;
		if ( ! wc_has_notice( $message, 'error' ) ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/** 傳統結帳頁遇到購物車錯誤時會清掉錯誤內容，這裡補印原因。 */
	public static function print_reasons(): void {
		foreach ( array_keys( self::$reasons ) as $message ) {
			wc_print_notice( $message, 'error' );
		}
	}

	private static function period_enabled(): bool {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
		$gateway  = $gateways[ CreditPeriod::GATEWAY_ID ] ?? null;
		return $gateway instanceof \WC_Payment_Gateway && 'yes' === $gateway->enabled;
	}

	/** 隱藏清單只在 Pro 啟用時生效，Pro 停用後設定值還留著。 */
	private static function only_period_left(): bool {
		if ( ! function_exists( 'subscrpt_pro_activated' ) || ! subscrpt_pro_activated() ) {
			return false;
		}
		$hidden = get_option( 'hidden_payment_gateways', [] );
		if ( ! is_array( $hidden ) ) {
			return false;
		}
		$enabled = [];
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			if ( 'yes' === $gateway->enabled ) {
				$enabled[] = (string) $id;
			}
		}
		return PeriodMath::others_all_hidden( $enabled, $hidden, CreditPeriod::GATEWAY_ID );
	}
}
