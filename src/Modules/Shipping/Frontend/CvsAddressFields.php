<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Frontend;

use Moksafowo\Modules\Shipping\Admin\CvsStoreEditor;
use Moksafowo\Modules\Shipping\Methods\AbstractCvsShippingMethod;

defined( 'ABSPATH' ) || exit;

/**
 * 選了超商取貨就不用填地址：傳統與區塊結帳都把地址欄藏起來、改成選填，
 * 訂單上的運送地址清空，收件處由各家的門市資料顯示。
 *
 * 帳單地址也藏起來，但會員帳號裡存的帳單地址會帶進訂單，紙本與統編發票要寄送時才有地址可用。
 *
 * 四家物流共用：超商方式的清單來自後台改門市的登記、moksafowo_cvs_shipping_method_ids，
 * 以及繼承共用超商類別的運送方式。
 *
 * - 傳統結帳：欄位在伺服器端依當下選的運送方式改選填，前端腳本依勾選切換顯示。
 * - 區塊結帳：結帳頁的 locale 載入後就固定，所以只在 Store API 請求放寬必填；
 *   頁面上藏起來的欄位，前端驗證錯誤由腳本清掉。
 * - 會員存的地址不動：只清訂單上的運送地址。WC 下單時會把送出的地址（傳統）或訂單地址（區塊）
 *   寫回會員資料，這兩個時間點都把地址欄還原成資料庫裡原本的值。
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

	/**
	 * 這次請求裡下了超商單的會員 ID：寫回會員資料時要保留原本的地址。
	 *
	 * @var int
	 */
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

	/**
	 * 後台設定（物流進階設定「超商取貨結帳」）決定預設值，
	 * 再經 moksafowo_cvs_hide_address_fields 讓程式可以覆寫。
	 */
	public static function enabled(): bool {
		$on = wc_string_to_bool( (string) get_option( self::OPTION, 'yes' ) );
		return (bool) apply_filters( 'moksafowo_cvs_hide_address_fields', $on );
	}

	/**
	 * 所有超商取貨的運送方式 ID（不含 instance 編號）。
	 *
	 * @return string[]
	 */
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

	/**
	 * 超商單的取貨門市地址（各家存在自己登記的 meta）；不是超商單或沒有地址回空字串。
	 */
	public static function store_address( \WC_Order $order ): string {
		$match = CvsStoreEditor::match( $order );
		$key   = null !== $match ? (string) ( $match['provider']['meta']['address'] ?? '' ) : '';
		if ( '' === $key ) {
			$key = \Moksafowo\Order\Meta\Keys::SHIPPING_CVS_STORE_ADDRESS;
		}
		return trim( (string) $order->get_meta( $key ) );
	}

	/**
	 * 選的運送方式全都是超商取貨才算（多個包裹裡有一個宅配，地址就還是要填）。
	 *
	 * @param string[] $chosen 運送方式，可帶 :instance 編號。
	 */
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

	/**
	 * 傳統結帳送單時，以送出的運送方式為準（跟 WC 核心驗同一顆 nonce）；其餘情況看 session。
	 */
	public static function classic_is_cvs(): bool {
		$posted = self::posted_methods();
		return null !== $posted ? self::all_cvs( $posted ) : self::session_is_cvs();
	}

	/**
	 * 傳統結帳送單時送出的運送方式；不是送單請求回 null。
	 *
	 * @return string[]|null
	 */
	private static function posted_methods(): ?array {
		if ( ! isset( $_POST['woocommerce-process-checkout-nonce'], $_POST['shipping_method'] ) || ! is_string( $_POST['woocommerce-process-checkout-nonce'] ) ) {
			return null;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce-process-checkout-nonce'] ) ), 'woocommerce-process_checkout' ) ) {
			return null;
		}
		return array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['shipping_method'] ) );
	}

	/**
	 * 欄位依「送出的」運送方式放寬，但訂單用的是重算後 session 裡的運送方式。
	 * 兩邊不一致（例如送出的超商費率已失效被換成宅配）就擋下，請顧客重新確認，
	 * 免得建出一張沒有地址的宅配單。
	 *
	 * @param array<string,mixed> $data   送出的結帳資料。
	 * @param \WP_Error|mixed     $errors 錯誤。
	 */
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

	/**
	 * 區塊結帳寫回會員資料之後才觸發，之後同一請求裡的會員存檔照常。
	 */
	public static function stop_keeping_customer_address(): void {
		self::$keep_customer_id = 0;
	}

	/** 訂單的運送方式全都是超商取貨。 */
	public static function order_is_cvs( \WC_Order $order ): bool {
		$chosen = [];
		foreach ( $order->get_shipping_methods() as $item ) {
			$chosen[] = (string) $item->get_method_id();
		}
		return self::all_cvs( $chosen );
	}

	/**
	 * 傳統結帳：地址欄加上標記讓前端切換；目前選超商就改成選填。
	 *
	 * @param array<string,array<string,array<string,mixed>>>|mixed $fields 結帳欄位。
	 * @return array<string,array<string,array<string,mixed>>>|mixed
	 */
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

	/**
	 * 傳統結帳送單時 WC 會用送出的地址覆蓋會員資料；超商取貨時地址欄是藏起來的，
	 * 送出的可能是空值，所以把會員原本存的地址放回去。
	 *
	 * @param \WC_Customer|mixed  $customer 會員。
	 * @param array<string,mixed> $data     送出的結帳資料。
	 */
	public static function keep_customer_address( $customer, $data = [] ): void {
		if ( ! $customer instanceof \WC_Customer || ! $customer->get_id() || ! self::enabled() ) {
			return;
		}
		if ( ! self::all_cvs( (array) ( $data['shipping_method'] ?? [] ) ) ) {
			return;
		}
		self::restore_saved_address( $customer );
	}

	/**
	 * 區塊結帳下單後，WC 會把訂單上的地址複製回會員資料；超商單的訂單地址已清空，
	 * 所以只在這次請求下了超商單的那位會員存檔時，把地址欄放回原本的值。
	 *
	 * @param \WC_Customer|mixed $customer 會員。
	 */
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

	/**
	 * @param \WC_Order|mixed     $order 訂單。
	 * @param array<string,mixed> $data  送出的結帳資料。
	 */
	public static function clear_classic_order_address( $order, $data = [] ): void {
		if ( $order instanceof \WC_Order && self::enabled() && self::order_is_cvs( $order ) ) {
			self::clear_order_address( $order );
		}
	}

	/**
	 * @param \WC_Order|mixed $order 訂單。
	 */
	public static function clear_block_order_address( $order ): void {
		if ( $order instanceof \WC_Order && self::enabled() && self::order_is_cvs( $order ) ) {
			self::clear_order_address( $order );
			self::$keep_customer_id = (int) $order->get_customer_id();
		}
	}

	/**
	 * 藏起來的欄位裡只剩預填值（會員存的宅配地址、網站預設縣市），送出的值也可能不完整，
	 * 所以不採用：運送地址清空；帳單地址會員用帳號裡存的那一份，訪客清空。
	 */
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

	/**
	 * 區塊結帳：Store API 依當下選的運送方式驗證地址，選超商時地址改選填。
	 *
	 * @param array<string,array<string,array<string,mixed>>>|mixed $locale 各國欄位設定。
	 * @return array<string,array<string,array<string,mixed>>>|mixed
	 */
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

	/**
	 * @param array<string,array<string,mixed>>|mixed $fields 預設欄位設定。
	 * @return array<string,array<string,mixed>>|mixed
	 */
	public static function relax_locale_default( $fields ) {
		if ( ! is_array( $fields ) || ! self::block_relax_applies() ) {
			return $fields;
		}
		return self::relax_fields( $fields );
	}

	/**
	 * @param array<string,mixed> $fields 單一國家的欄位設定。
	 * @return array<string,mixed>
	 */
	private static function relax_fields( array $fields ): array {
		foreach ( self::CLEARED_KEYS as $key ) {
			$fields[ $key ]             = (array) ( $fields[ $key ] ?? [] );
			$fields[ $key ]['required'] = false;
		}
		return $fields;
	}

	/**
	 * 只放寬 Store API 請求：結帳頁本身若放寬，顧客改選宅配時欄位仍會標「選填」。
	 */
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
		// 結帳區塊放在網站編輯器的範本裡、不在頁面內容時，has_block 看不到。
		// 頁面本身放的是傳統結帳短代碼時就是傳統結帳，不看網站預設的結帳頁。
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
