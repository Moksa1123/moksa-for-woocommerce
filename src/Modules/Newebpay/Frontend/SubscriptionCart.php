<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Newebpay\Frontend;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Moksafowo\Compatibility\WpSubscription;
use Moksafowo\Modules\Newebpay\Gateways\CreditPeriod;
use Moksafowo\Modules\Newebpay\PeriodMath;

defined( 'ABSPATH' ) || exit;

/**
 * WPSubscription 購物車與藍新定期定額。
 *
 * 訂閱單獨結帳（設定開啟、定期定額已啟用時）：購物車只能有一個訂閱，不能和其他商品一起買。
 * WPSubscription 免費版本來就這樣擋，但 Pro 的混合購物車會把整段關掉，它的提示也沒有繁中，
 * 所以在它之前自己擋：加入購物車時擋（傳統與 Store API），結帳前再檢查一次，購物車不自動清空。
 *
 * 定期定額不符條件、其他已啟用的金流又全在 WPSubscription 的隱藏清單裡時，客人只會看到
 * 「沒有可用的付款方式」，改成在購物車與結帳頁說明原因。不把其他金流放回來：店家是刻意藏的，
 * 改用一次付清的訂閱不會自動續扣；區塊結帳時 WPSubscription 的前端腳本也會照清單把它們藏掉。
 * 隱藏清單只對有訂閱的購物車生效，所以只有一般商品的購物車不提示。
 */
final class SubscriptionCart {

	public const OPTION = 'moksafowo_newebpay_subscription_alone';

	/**
	 * 這個請求擋下結帳的原因。
	 *
	 * @var array<string,bool>
	 */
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
	 * 傳統加入購物車。比 WPSubscription（priority 10）早；這裡擋下後它收到 false 會原樣回傳，不會再出一則提示。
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
		// 直接帶款式 ID 加入時，換成購物車記的「父商品＋款式」，同一款式才會被當成同一個訂閱。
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
	 * 區塊結帳、Store API 加入購物車。
	 *
	 * @param mixed $product 要加入的商品（可變商品是款式）。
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

	/** 購物車頁與結帳前：混買（設定開啟時）或定期定額不符、又沒有別的金流可選時，說明原因並擋下結帳。 */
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
		// 傳統結帳頁載入時不擋（送出下單走 wc-ajax，那時照樣擋）：運費、折扣客人可以在頁面上改，原因改顯示在付款區（no_methods_message）。
		// 擋了的話整個結帳表單會換成「請回購物車」，反而沒辦法改。
		if ( is_checkout() && ! wp_doing_ajax() ) {
			return;
		}
		$issue = self::period_issue();
		if ( null !== $issue ) {
			self::error( self::message( $issue ) );
		}
	}

	/**
	 * 傳統結帳頁的付款區沒有任何付款方式時，把「沒有可用的付款方式」換成定期定額用不了的原因（改運費時會跟著更新）。
	 *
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

	/** 購物車有訂閱、定期定額不符，而且其他金流全被隱藏時的原因；其餘情況回 null。 */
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
		// 傳統結帳在 check_cart_items 之後才算總額，開辦費這類費用要算過才在購物車裡。
		$cart->calculate_totals();
		return CreditPeriod::wps_cart_issue();
	}

	/** 加入這件商品會不會變成混買；會的話回提示。 */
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

	/**
	 * 傳統結帳頁遇到購物車錯誤時只顯示「請回購物車處理」，錯誤內容直接清掉；這裡補上這個請求擋下結帳的原因。
	 */
	public static function print_reasons(): void {
		foreach ( array_keys( self::$reasons ) as $message ) {
			wc_print_notice( $message, 'error' );
		}
	}

	/** 藍新定期定額有掛上而且已啟用。 */
	private static function period_enabled(): bool {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
		$gateway  = $gateways[ CreditPeriod::GATEWAY_ID ] ?? null;
		return $gateway instanceof \WC_Payment_Gateway && 'yes' === $gateway->enabled;
	}

	/**
	 * 定期定額以外的已啟用金流是不是全在 WPSubscription 的隱藏清單裡（直接看設定，傳統與區塊結帳結果一致）。
	 * 清單只有 Pro 啟用時才會生效；Pro 停用後設定值還留著，這時其他金流其實都能用，不能當成被藏。
	 */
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
