<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * 每個請求都會讀的設定名稱，交給共用層 moksa-kit 在 plugins_loaded 一開始用一次查詢載入。
 *
 * 沒存過的設定不在自動載入的那批裡，WordPress 每讀一個就要查一次資料庫才知道它不存在；
 * 一次預載後，存在的進快取、不存在的記成不存在，之後再讀都不查資料庫。
 * 只列前台和一般後台頁都會讀的；只有設定頁或單一頁面才讀的不放，免得每個請求都多載。
 *
 * LINE Pay 的設定（moksafowo_linepay_*）不放：較早安裝的站，資料庫裡的名稱是大小寫混用的
 * （Moksafowo_LinePay_*）。資料庫比對名稱不分大小寫，單筆讀取找得到；批次預載回來的鍵卻對不上
 * 小寫名稱，會把它們記成不存在，LINE Pay 就讀不到設定。
 */
final class Preload {

	public const NAMES = [
		'moksafowo_admin_order_list_phone',
		'moksafowo_admin_order_one_line_address',
		'moksafowo_advanced_order_statuses_enabled',
		'moksafowo_advanced_shipping_common_enabled',
		'moksafowo_advanced_status_colors_enabled',
		'moksafowo_advanced_status_names_enabled',
		'moksafowo_advanced_tw_address_enabled',
		'moksafowo_advanced_tw_field_layout_enabled',
		'moksafowo_ai_assistant_enabled',
		'moksafowo_ai_examples',
		'moksafowo_ai_greeting',
		'moksafowo_ai_master_migrated',
		'moksafowo_amego_invoice_enabled',
		'moksafowo_cs_storage',
		'moksafowo_customer_service_display_mode',
		'moksafowo_customer_service_enabled',
		'moksafowo_customer_service_title',
		'moksafowo_cvs_hide_address_fields',
		'moksafowo_ecpay_display_mode',
		'moksafowo_ecpay_enabled',
		'moksafowo_ecpay_enabled_methods',
		'moksafowo_ecpay_invoice_allow_b2b',
		'moksafowo_ecpay_invoice_allow_donate',
		'moksafowo_ecpay_invoice_auto_cancel',
		'moksafowo_ecpay_invoice_channel_cert',
		'moksafowo_ecpay_invoice_channel_member',
		'moksafowo_ecpay_invoice_channel_mobile',
		'moksafowo_ecpay_invoice_channel_paper',
		'moksafowo_ecpay_invoice_donate_orgs',
		'moksafowo_ecpay_invoice_enabled',
		'moksafowo_ecpay_invoice_issue_when',
		'moksafowo_ecpay_methods_seeded',
		'moksafowo_ecpay_sandbox_enabled',
		'moksafowo_ecpay_shipping_enabled',
		'moksafowo_ezpay_invoice_enabled',
		'moksafowo_ktj_enabled',
		'moksafowo_myaccount_hide_downloads',
		'moksafowo_newebpay_enabled',
		'moksafowo_newebpay_shipping_enabled',
		'moksafowo_option_keys_migrated_189',
		'moksafowo_option_registry_backfilled',
		'moksafowo_order_lookup_enabled',
		'moksafowo_order_lookup_index_enabled',
		'moksafowo_order_status_name_cancelled',
		'moksafowo_order_status_name_completed',
		'moksafowo_order_status_name_failed',
		'moksafowo_order_status_name_moksa_cvs_arrived',
		'moksafowo_order_status_name_moksa_shipped',
		'moksafowo_order_status_name_moksa_store_closed',
		'moksafowo_order_status_name_moksa_unclaimed',
		'moksafowo_order_status_name_on_hold',
		'moksafowo_order_status_name_pending',
		'moksafowo_order_status_name_processing',
		'moksafowo_order_status_name_refunded',
		'moksafowo_payment_review_orders',
		'moksafowo_paynow_enabled',
		'moksafowo_paynow_invoice_enabled',
		'moksafowo_payuni_credit_embed',
		'moksafowo_payuni_display_mode',
		'moksafowo_payuni_enabled',
		'moksafowo_payuni_enabled_methods',
		'moksafowo_payuni_methods_seeded',
		'moksafowo_payuni_payment_debug_log_enabled',
		'moksafowo_payuni_payment_einvoice_enabled',
		'moksafowo_payuni_payment_installment_number_of_payments',
		'moksafowo_payuni_shipping_create_mode',
		'moksafowo_payuni_shipping_cvs_selector_layout',
		'moksafowo_payuni_shipping_debug_log_enabled',
		'moksafowo_payuni_shipping_enabled',
		'moksafowo_payuni_shipping_order_status_at_logistic_center',
		'moksafowo_payuni_shipping_order_status_at_receiver_cvs',
		'moksafowo_payuni_shipping_order_status_at_sender_cvs',
		'moksafowo_payuni_shipping_order_status_delivering',
		'moksafowo_payuni_shipping_order_status_pickuped',
		'moksafowo_payuni_shipping_order_status_ready_shipping',
		'moksafowo_payuni_shipping_tcat_delivery_time',
		'moksafowo_pchomepay_enabled',
		'moksafowo_refund_open_orders',
		'moksafowo_secrets_sealed',
		'moksafowo_sf_enabled',
		'moksafowo_shipping_broken_costs',
		'moksafowo_shipping_bulk_print_mode_advanced',
		'moksafowo_shipping_cost_scan_version',
		'moksafowo_shipping_reconcile_enabled',
		'moksafowo_shipping_status_moksa_cvs_arrived_enabled',
		'moksafowo_shipping_status_moksa_shipped_enabled',
		'moksafowo_shipping_status_moksa_store_closed_enabled',
		'moksafowo_shipping_status_moksa_unclaimed_enabled',
		'moksafowo_shipping_unclaimed_auto_cancel',
		'moksafowo_shopline_payments_enabled',
		'moksafowo_single_country_default',
		'moksafowo_smilepay_enabled',
		'moksafowo_smilepay_invoice_enabled',
		'moksafowo_smilepay_shipping_enabled',
		'moksafowo_tappay_enabled',
		'moksafowo_tw_address_dropdown_enabled',
		'moksafowo_tw_address_field_layout',
		'moksafowo_tw_address_hide_country',
		'moksafowo_tw_address_name_swap',
		'moksafowo_tw_address_phone_validate',
		'moksafowo_tw_address_reorder_fields',
		'moksafowo_vault_unreadable',
		'woocommerce_customer_moksa_cvs_arrived_settings',
		'woocommerce_customer_moksa_shipped_settings',
		'woocommerce_customer_moksa_store_closed_settings',
		'woocommerce_moksafowo_payment_info_settings',
		'woocommerce_moksafowo-linepay_settings',
	];

	/** @var string[] 這個請求登記的付款方式的設定名稱。 */
	private static array $gateways = [];

	/** 主檔在載入 moksa-kit 之後呼叫。 */
	public static function register(): void {
		add_filter( 'woocommerce_payment_gateways', [ __CLASS__, 'prime_gateways' ], PHP_INT_MAX );
		if ( function_exists( 'moksa_kit_register_options' ) ) {
			moksa_kit_register_options( 'moksafowo', self::NAMES );
		}
	}

	/**
	 * 各家登記付款方式時呼叫。沒存過設定的付款方式，建立物件時每個都要查一次資料庫。
	 *
	 * @param string[] $ids 付款方式代號。
	 */
	public static function add_gateways( array $ids ): void {
		foreach ( $ids as $id ) {
			self::$gateways[ $id ] = 'woocommerce_' . $id . '_settings';
		}
	}

	/**
	 * 所有付款方式都登記完、WooCommerce 建立物件之前，用一次查詢讀完設定。
	 *
	 * @param mixed $gateways 付款方式清單，原樣傳回。
	 * @return mixed
	 */
	public static function prime_gateways( $gateways ) {
		self::prime( array_values( self::$gateways ) );
		return $gateways;
	}

	/**
	 * 一頁要讀一整組設定時，用一次查詢先載入（例如訂單列表的狀態顏色）。
	 *
	 * @param string[] $names 要一起載入的設定名稱。
	 */
	public static function prime( array $names ): void {
		if ( $names && function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( $names );
		}
	}

	private function __construct() {}
}
