<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Frontend;

use Moksafowo\Modules\Shipping\Admin\CvsStoreEditor;
use Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod;

defined( 'ABSPATH' ) || exit;

/**
 * 超商取貨時藏起地址欄、改選填並清空訂單運送地址；會員存的地址保留。
 * 區塊結帳的 locale 載入後就固定，所以只在 Store API 請求放寬必填。
 */
final class CvsAddressFields {

	/** 後台勾選框的 option，預設開。 */
	public const OPTION = 'moksafowo_cvs_hide_address_fields';

	private const SCRIPT      = 'moksafowo-cvs-address-fields';
	private const BODY_CLASS  = 'moksafowo-cvs-address-hidden';
	private const FIELD_CLASS = 'moksafowo-cvs-address-field';
	private const HOME_CLASS  = 'moksafowo-cvs-required-for-home';

	/** 超商取貨時藏起來的地址欄（國家只藏不改：運送區域靠它比對）。 */
	private const HIDDEN_KEYS = [ 'country', 'postcode', 'state', 'city', 'address_1', 'address_2', 'company' ];

	/** 超商取貨時改成選填的地址欄；運送地址的這幾欄在訂單上清空。 */
	private const CLEARED_KEYS = [ 'postcode', 'state', 'city', 'address_1', 'address_2', 'company' ];

	/** @var int 這次請求下了超商單的會員 ID，寫回會員資料時要保留原地址。 */
	private static int $keep_customer_id = 0;

	public static function init(): void {
		add_filter( 'woocommerce_checkout_fields', [ __CLASS__, 'classic_fields' ], 120 );
		add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'validate_classic_method' ], 10, 2 );
		add_action( 'woocommerce_checkout_update_customer', [ __CLASS__, 'keep_customer_address' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order', [ __CLASS__, 'clear_classic_order_address' ], 110, 2 );
		add_filter( 'woocommerce_get_country_locale', [ __CLASS__, 'relax_locale' ], 210 );
		add_filter( 'woocommerce_get_country_locale_default', [ __CLASS__, 'relax_locale_default' ], 210 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'clear_block_order_address' ], 110 );
		add_action( 'woocommerce_before_customer_object_save', [ __CLASS__, 'keep_block_customer_address' ] );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ __CLASS__, 'stop_keeping_customer_address' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	/** 預設看後台設定，可用 moksafowo_cvs_hide_address_fields 覆寫。 */
	public static function enabled(): bool {
		$on = wc_string_to_bool( (string) get_option( self::OPTION, 'yes' ) );
		return (bool) apply_filters( 'moksafowo_cvs_hide_address_fields', $on );
	}

	public static function cvs_method_ids(): array {
		$ids = [];
		foreach ( CvsStoreEditor::providers() as $provider ) {
			foreach ( array_keys( (array) ( $provider['methods'] ?? [] ) ) as $mid ) {
				$ids[] = (string) $mid;
			}
		}
		foreach ( (array) apply_filters( 'moksafowo_cvs_shipping_method_ids', [] ) as $mid ) {
			$ids[] = (string) $mid;
		}
		if ( function_exists( 'WC' ) && WC()->shipping() ) {
			foreach ( WC()->shipping()->get_shipping_methods() as $mid => $method ) {
				if ( $method instanceof AbstractCvsShippingMethod ) {
					$ids[] = (string) $mid;
				}
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	public static function store_address( \WC_Order $order ): string {
		$match = CvsStoreEditor::match( $order );
		$key   = null !== $match ? (string) ( $match['provider']['meta']['address'] ?? '' ) : '';
		if ( '' === $key ) {
			$key = \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ADDRESS;
		}
		return trim( (string) $order->get_meta( $key ) );
	}

	/** 多包裹裡有一個宅配，地址就還是要填。 */
	private static function all_cvs( array $chosen ): bool {
		$chosen = array_filter( array_map( 'strval', $chosen ) );
		if ( empty( $chosen ) ) {
			return false;
		}
		$ids = self::cvs_method_ids();
		foreach ( $chosen as $raw ) {
			$mid = strstr( $raw, ':', true );
			$mid = false === $mid ? $raw : $mid;
			if ( ! in_array( $mid, $ids, true ) ) {
				return false;
			}
		}
		return true;
	}

	private static function session_is_cvs(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}
		return self::all_cvs( (array) WC()->session->get( 'chosen_shipping_methods', [] ) );
	}

	/** 送單時以送出的運送方式為準，否則看 session。 */
	public static function classic_is_cvs(): bool {
		$posted = self::posted_methods();
		return null !== $posted ? self::all_cvs( $posted ) : self::session_is_cvs();
	}

	private static function posted_methods(): ?array {
		if ( ! isset( $_POST['woocommerce-process-checkout-nonce'], $_POST['shipping_method'] ) || ! is_string( $_POST['woocommerce-process-checkout-nonce'] ) ) {
			return null;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce-process-checkout-nonce'] ) ), 'woocommerce-process_checkout' ) ) {
			return null;
		}
		return array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['shipping_method'] ) );
	}

	/** 送出的與重算後的運送方式不一致就擋下，免得建出沒有地址的宅配單。 */
	public static function validate_classic_method( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error || ! self::enabled() ) {
			return;
		}
		$posted = self::posted_methods();
		if ( null === $posted || ! self::all_cvs( $posted ) || self::session_is_cvs() ) {
			return;
		}
		$errors->add( 'shipping', __( 'The shipping options have changed. Please check your shipping method and address, then place the order again.', 'moksa-for-woocommerce' ) );
	}

	/** 在區塊結帳寫回會員資料之後才觸發。 */
	public static function stop_keeping_customer_address(): void {
		self::$keep_customer_id = 0;
	}

	public static function order_is_cvs( \WC_Order $order ): bool {
		$chosen = [];
		foreach ( $order->get_shipping_methods() as $item ) {
			$chosen[] = (string) $item->get_method_id();
		}
		return self::all_cvs( $chosen );
	}

	public static function classic_fields( $fields ) {
		if ( ! is_array( $fields ) || ! self::enabled() || empty( self::cvs_method_ids() ) ) {
			return $fields;
		}
		$is_cvs = self::classic_is_cvs();
		foreach ( [ 'billing', 'shipping' ] as $type ) {
			foreach ( self::HIDDEN_KEYS as $key ) {
				$name = $type . '_' . $key;
				if ( ! isset( $fields[ $type ][ $name ] ) || ! is_array( $fields[ $type ][ $name ] ) ) {
					continue;
				}
				$field            = $fields[ $type ][ $name ];
				$field['class']   = (array) ( $field['class'] ?? [] );
				$field['class'][] = self::FIELD_CLASS;
				if ( ! empty( $field['required'] ) ) {
					// 前端切回宅配時要知道哪幾欄原本必填。
					$field['class'][] = self::HOME_CLASS;
					if ( $is_cvs && 'country' !== $key ) {
						$field['required'] = false;
					}
				}
				// 藏起來的欄位裡可能是舊的預填值，格式不對時錯誤會指向顧客看不到的欄位。
				if ( $is_cvs && 'country' !== $key && ! empty( $field['validate'] ) ) {
					$field['validate'] = array_values( array_diff( (array) $field['validate'], [ 'postcode', 'state' ] ) );
				}
				$fields[ $type ][ $name ] = $field;
			}
		}
		return $fields;
	}

	/** 超商取貨時送出的地址可能是空的，把會員原本的地址放回去。 */
	public static function keep_customer_address( $customer, $data = [] ): void {
		if ( ! $customer instanceof \WC_Customer || ! $customer->get_id() || ! self::enabled() ) {
			return;
		}
		if ( ! self::all_cvs( (array) ( $data['shipping_method'] ?? [] ) ) ) {
			return;
		}
		self::restore_saved_address( $customer );
	}

	/** 區塊結帳會把已清空的訂單地址複製回會員，只對這次下超商單的會員還原。 */
	public static function keep_block_customer_address( $customer ): void {
		if ( 0 === self::$keep_customer_id || ! $customer instanceof \WC_Customer || $customer->get_id() !== self::$keep_customer_id ) {
			return;
		}
		self::restore_saved_address( $customer );
	}

	private static function restore_saved_address( \WC_Customer $customer ): void {
		try {
			$saved = new \WC_Customer( $customer->get_id() );
		} catch ( \Exception $e ) {
			return;
		}
		foreach ( [ 'billing', 'shipping' ] as $type ) {
			foreach ( self::CLEARED_KEYS as $key ) {
				$getter = "get_{$type}_{$key}";
				$setter = "set_{$type}_{$key}";
				if ( is_callable( [ $customer, $setter ] ) && is_callable( [ $saved, $getter ] ) ) {
					$customer->$setter( (string) $saved->$getter() );
				}
			}
		}
	}

	public static function clear_classic_order_address( $order, $data = [] ): void {
		if ( $order instanceof \WC_Order && self::enabled() && self::order_is_cvs( $order ) ) {
			self::clear_order_address( $order );
		}
	}

	public static function clear_block_order_address( $order ): void {
		if ( $order instanceof \WC_Order && self::enabled() && self::order_is_cvs( $order ) ) {
			self::clear_order_address( $order );
			self::$keep_customer_id = (int) $order->get_customer_id();
		}
	}

	/** 藏起來的欄位只剩預填值，不採用：運送地址清空，帳單地址會員用帳號存的、訪客清空。 */
	private static function clear_order_address( \WC_Order $order ): void {
		$saved = null;
		if ( $order->get_customer_id() ) {
			try {
				$saved = new \WC_Customer( $order->get_customer_id() );
			} catch ( \Exception $e ) {
				$saved = null;
			}
		}
		foreach ( self::CLEARED_KEYS as $key ) {
			$setter = "set_shipping_{$key}";
			if ( is_callable( [ $order, $setter ] ) ) {
				$order->$setter( '' );
			}
			$setter = "set_billing_{$key}";
			$getter = "get_billing_{$key}";
			if ( is_callable( [ $order, $setter ] ) ) {
				$order->$setter( null !== $saved && is_callable( [ $saved, $getter ] ) ? (string) $saved->$getter() : '' );
			}
		}
	}

	public static function relax_locale( $locale ) {
		if ( ! is_array( $locale ) || ! self::block_relax_applies() ) {
			return $locale;
		}
		$locale['TW'] = (array) ( $locale['TW'] ?? [] );
		foreach ( array_keys( $locale ) as $country ) {
			if ( ! is_array( $locale[ $country ] ) ) {
				continue;
			}
			$locale[ $country ] = self::relax_fields( $locale[ $country ] );
		}
		return $locale;
	}

	public static function relax_locale_default( $fields ) {
		if ( ! is_array( $fields ) || ! self::block_relax_applies() ) {
			return $fields;
		}
		return self::relax_fields( $fields );
	}

	private static function relax_fields( array $fields ): array {
		foreach ( self::CLEARED_KEYS as $key ) {
			$fields[ $key ]             = (array) ( $fields[ $key ] ?? [] );
			$fields[ $key ]['required'] = false;
		}
		return $fields;
	}

	/** 只放寬 Store API：結帳頁本身放寬的話，改選宅配時欄位仍會標「選填」。 */
	private static function block_relax_applies(): bool {
		return self::enabled() && \Moksafowo\Http\StoreApi::is_request() && self::session_is_cvs();
	}

	public static function enqueue(): void {
		if ( ! self::enabled() || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->cart->needs_shipping() ) {
			return;
		}
		$post     = get_post();
		$is_block = $post instanceof \WP_Post && has_block( 'woocommerce/checkout', $post );
		if ( ! $is_block && ! is_checkout() ) {
			return;
		}
		// 區塊放在網站範本時 has_block 看不到；頁面放傳統短代碼就是傳統結帳。
		$is_classic_page = $post instanceof \WP_Post
			&& ( has_shortcode( $post->post_content, 'woocommerce_checkout' ) || has_block( 'woocommerce/classic-shortcode', $post ) );
		if ( ! $is_block && ! $is_classic_page && class_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils' )
			&& method_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils', 'is_checkout_block_default' ) ) {
			$is_block = (bool) \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default();
		}
		$ids = self::cvs_method_ids();
		if ( empty( $ids ) ) {
			return;
		}
		$base = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/Shipping/assets/';
		$url  = MOKSAFOWO_PLUGIN_URL . 'src/Modules/Shipping/assets/';
		wp_enqueue_style(
			self::SCRIPT,
			$url . 'css/cvs-address-fields.css',
			[],
			file_exists( $base . 'css/cvs-address-fields.css' ) ? (string) filemtime( $base . 'css/cvs-address-fields.css' ) : MOKSAFOWO_VERSION
		);
		wp_enqueue_script(
			self::SCRIPT,
			$url . 'js/cvs-address-fields.js',
			$is_block ? [ 'wp-data' ] : [ 'jquery' ],
			file_exists( $base . 'js/cvs-address-fields.js' ) ? (string) filemtime( $base . 'js/cvs-address-fields.js' ) : MOKSAFOWO_VERSION,
			true
		);
		wp_localize_script(
			self::SCRIPT,
			'moksafowoCvsAddress',
			[
				'methods'    => $ids,
				'mode'       => $is_block ? 'block' : 'classic',
				'bodyClass'  => self::BODY_CLASS,
				'fieldClass' => self::FIELD_CLASS,
				'homeClass'  => self::HOME_CLASS,
			]
		);
	}
}
