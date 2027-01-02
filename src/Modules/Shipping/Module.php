<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping;

use Moksafowo\Modules\Shipping\Admin\BatchPrintAdminUI;
use Moksafowo\Modules\Shipping\Admin\CvsStoreEditor;
use Moksafowo\Modules\Shipping\Admin\ShippingCardSection;
use Moksafowo\Modules\Shipping\Frontend\CartTempLabel;
use Moksafowo\Modules\Shipping\Shortcodes\AddFee;
use Moksafowo\Modules\Shipping\Statuses\Registrar;
use Moksafowo\Modules\Shipping\Temp\ProductTemp;
use Moksafowo\Modules\Shipping\Temp\ProductTempField;

defined( 'ABSPATH' ) || exit;

final class Module {

	public static function boot(): void {
		Registrar::init();
		Statuses\LegacyStatuses::init();
		Statuses\StatusNames::init();
		add_filter( 'woocommerce_order_get_formatted_shipping_address', [ \Moksafowo\Modules\Shared\Compat\LegacyStoreAddress::class, 'filter' ], 20, 3 );
		add_action( 'woocommerce_before_order_object_save', [ Webhook\ReturnedToSeller::class, 'mark_entered' ] );
		add_action( 'moksafowo_shipping_reconcile_statuses', [ Webhook\StatusReconciler::class, 'run' ] );
		// 排程在跑排程的請求、WC 設定頁（開關在這裡改）與訂單畫面對一次就好，不必每個請求都查排程表。
		if ( wp_doing_cron() ) {
			add_action( 'init', [ Webhook\StatusReconciler::class, 'maybe_schedule' ] );
		}
		// 只用 WP-CLI 或外部程式跑 Action Scheduler、不走 wp-cron 的站，佇列一開始跑也對一次。
		add_action( 'action_scheduler_before_process_queue', [ Webhook\StatusReconciler::class, 'maybe_schedule' ] );
		\Moksafowo\Support\RequestScope::screen_hook( [ 'wc-settings', 'wc-orders', 'shop_order' ], 'current_screen', [ Webhook\StatusReconciler::class, 'maybe_schedule' ] );
		if ( \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::SHIPPING_COMMON ) ) {
			// 欄位、批次動作、腳本、通知都只在訂單列表用得到。
			\Moksafowo\Support\RequestScope::order_screen( [ BatchPrintAdminUI::class, 'init' ] );
			\Moksafowo\Support\RequestScope::order_screen( [ Admin\ListCreateButton::class, 'init' ] );
		}
		\Moksafowo\Support\RequestScope::order_screen( [ ShippingCardSection::class, 'init' ] );
		\Moksafowo\Support\RequestScope::order_screen( [ Admin\TempChangeNotice::class, 'init' ] );
		\Moksafowo\Support\RequestScope::order_screen( [ Order\BookingGuard::class, 'init' ] );
		add_shortcode( 'moksafowo_addfee', [ AddFee::class, 'render' ] );
		// 傳統結帳和區塊結帳都會觸發。
		add_action( 'woocommerce_checkout_create_order_line_item', [ ProductTemp::class, 'remember' ], 10, 4 );
		add_action( 'woocommerce_checkout_create_order_line_item', [ Order\PackageShare::class, 'remember_item' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order_shipping_item', [ Order\PackageShare::class, 'remember_package' ], 10, 3 );
		add_filter( 'wcs_renewal_order_created', [ ProductTemp::class, 'forget' ] );
		add_filter( 'subscrpt_before_saving_renewal_order', [ ProductTemp::class, 'forget' ] );
		if ( ! \Moksafowo\Support\RequestScope::is_admin_page() ) {
			add_filter( 'woocommerce_package_rates', [ CartTempLabel::class, 'filter_unsupported_temp_methods' ], 100, 2 );
			add_filter( 'woocommerce_package_rates', [ CartTempLabel::class, 'append_breakdown_to_rates' ], 110, 2 );
		}
		if ( is_admin() ) {
			add_filter( 'woocommerce_hidden_order_itemmeta', [ ProductTemp::class, 'hide_item_meta' ] );
			add_action( 'woocommerce_product_options_shipping', [ ProductTempField::class, 'render_simple_field' ] );
			add_action( 'woocommerce_admin_process_product_object', [ ProductTempField::class, 'save_simple_field' ] );
			add_action( 'woocommerce_variation_options', [ ProductTempField::class, 'render_variation_field' ], 10, 3 );
			add_action( 'woocommerce_save_product_variation', [ ProductTempField::class, 'save_variation_field' ], 10, 2 );
			add_filter( 'manage_edit-product_columns', [ ProductTempField::class, 'add_list_column' ], 20 );
			add_action( 'manage_product_posts_custom_column', [ ProductTempField::class, 'render_list_column' ], 10, 2 );
			\Moksafowo\Support\RequestScope::screen_hook( [ 'edit-product' ], 'admin_enqueue_scripts', [ ProductTempField::class, 'list_column_styles' ] );
			// restrict_manage_posts 每個文章列表都會觸發；篩選只放在商品列表。
			\Moksafowo\Support\RequestScope::screen_hook( [ 'edit-product' ], 'restrict_manage_posts', [ ProductTempField::class, 'render_list_filter' ] );
			\Moksafowo\Support\RequestScope::screen_hook( [ 'edit-product' ], 'parse_query', [ ProductTempField::class, 'apply_list_filter' ] );
			add_action( 'woocommerce_product_quick_edit_end', [ ProductTempField::class, 'render_wc_quick_edit_field' ] );
			add_action( 'woocommerce_product_bulk_edit_end', [ ProductTempField::class, 'render_wc_bulk_edit_field' ] );
			add_action( 'woocommerce_product_quick_edit_save', [ ProductTempField::class, 'save_wc_quick_edit' ] );
			add_action( 'woocommerce_product_bulk_edit_save', [ ProductTempField::class, 'save_wc_bulk_edit' ] );
			\Moksafowo\Support\RequestScope::screen_hook( [ 'edit-product' ], 'admin_enqueue_scripts', [ ProductTempField::class, 'inline_quick_edit_js' ] );
			\Moksafowo\Support\RequestScope::order_screen( [ CvsStoreEditor::class, 'init' ] );
			// 每版掃一次運費公式；沒有壞掉的公式就不掛提醒。
			if ( MOKSAFOWO_VERSION !== get_option( 'moksafowo_shipping_cost_scan_version' ) ) {
				add_action( 'admin_init', [ Admin\BrokenCostNotice::class, 'maybe_scan' ] );
			}
			// 同一個請求存運費時清單才剛寫入，所以到印通知時才看清單。
			add_action(
				'admin_notices',
				static function (): void {
					if ( ! empty( get_option( 'moksafowo_shipping_broken_costs', [] ) ) ) {
						Admin\BrokenCostNotice::render();
					}
				}
			);
		}
		// CSV hooks 在 WP-CLI／cron／REST 也要能觸發，放在 admin 判斷外。
		add_filter( 'woocommerce_product_export_column_names', [ ProductTempField::class, 'csv_add_column' ] );
		add_filter( 'woocommerce_product_export_product_default_columns', [ ProductTempField::class, 'csv_add_column' ] );
		add_filter( 'woocommerce_product_export_product_column_moksafowo_product_temp', [ ProductTempField::class, 'csv_export_value' ], 10, 2 );
		add_filter( 'woocommerce_csv_product_import_mapping_options', [ ProductTempField::class, 'csv_import_mapping_options' ] );
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', [ ProductTempField::class, 'csv_import_mapping_defaults' ] );
		add_filter( 'woocommerce_product_importer_parsed_data', [ ProductTempField::class, 'csv_import_parse_value' ], 10, 2 );
		add_action( 'woocommerce_product_import_inserted_product_object', [ ProductTempField::class, 'csv_import_save_value' ], 10, 2 );
		add_filter( 'woocommerce_email_classes', [ __CLASS__, 'register_email_classes' ] );
		add_filter( 'woocommerce_email_actions', [ __CLASS__, 'email_actions' ] );
		// 沒加進區塊信件編輯器白名單，商家就不能編輯／預覽信件。
		add_filter( 'woocommerce_transactional_emails_for_block_editor', [ __CLASS__, 'register_block_editor_emails' ] );
		add_action( 'moksafowo_shipping_email_tracking_info', [ Emails\EmailTrackingSection::class, 'render' ], 10, 2 );
		add_action( 'woocommerce_email_general_block_content', [ Emails\EmailTrackingSection::class, 'render_for_block_email' ], 10, 3 );
		if ( ! \Moksafowo\Support\RequestScope::is_admin_page() ) {
			add_action( 'woocommerce_checkout_process', [ Frontend\CvsStoreRequired::class, 'validate_classic' ] );
			// 一定要在各家 save_to_order（20）之後，否則讀不到門市。
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ Frontend\CvsStoreRequired::class, 'validate_block' ], 30, 2 );
		}
		add_filter( 'woocommerce_checkout_fields', [ Frontend\CvsAddressFields::class, 'classic_fields' ], 120 );
		add_action( 'woocommerce_after_checkout_validation', [ Frontend\CvsAddressFields::class, 'validate_classic_method' ], 10, 2 );
		add_action( 'woocommerce_checkout_update_customer', [ Frontend\CvsAddressFields::class, 'keep_customer_address' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order', [ Frontend\CvsAddressFields::class, 'clear_classic_order_address' ], 110, 2 );
		add_filter( 'woocommerce_get_country_locale', [ Frontend\CvsAddressFields::class, 'relax_locale' ], 210 );
		add_filter( 'woocommerce_get_country_locale_default', [ Frontend\CvsAddressFields::class, 'relax_locale_default' ], 210 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ Frontend\CvsAddressFields::class, 'clear_block_order_address' ], 110 );
		add_action( 'woocommerce_before_customer_object_save', [ Frontend\CvsAddressFields::class, 'keep_block_customer_address' ] );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ Frontend\CvsAddressFields::class, 'stop_keeping_customer_address' ] );
		add_action( 'wp_enqueue_scripts', [ Frontend\CvsAddressFields::class, 'enqueue' ] );
		add_filter( 'woocommerce_available_payment_gateways', [ Frontend\CodAmountLimit::class, 'filter' ], 20 );
		add_filter( 'woocommerce_email_order_shipping_show_free_label', [ __CLASS__, 'free_label_for_zero_cost' ], 10, 2 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'register_frontend_assets' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'register_admin_assets' ] );
	}

	/** 運費 0 元時比照 free_shipping 顯示「免費！」，否則標籤與金額欄都印方式名稱。 */
	public static function free_label_for_zero_cost( $show, $order ): bool {
		if ( $show || ! $order instanceof \WC_Order || (float) $order->get_shipping_total() > 0 ) {
			return (bool) $show;
		}
		foreach ( $order->get_shipping_methods() as $method ) {
			if ( str_starts_with( (string) $method->get_method_id(), 'moksafowo_' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function register_frontend_assets(): void {
		wp_register_style(
			'moksafowo-shipping-card',
			MOKSAFOWO_PLUGIN_URL . 'assets/public/moksafowo-shipping-card.css',
			[],
			MOKSAFOWO_VERSION
		);
		wp_register_script(
			'moksafowo-tracking-copy',
			MOKSAFOWO_PLUGIN_URL . 'assets/public/moksafowo-tracking-copy.js',
			[],
			MOKSAFOWO_VERSION,
			true
		);
		wp_localize_script( 'moksafowo-tracking-copy', 'moksafowoTrackingCopy', [ 'copied' => __( 'Copied', 'moksa-for-woocommerce' ) ] );
	}

	public static function register_admin_assets(): void {
		wp_register_script(
			'moksafowo-tracking-copy',
			MOKSAFOWO_PLUGIN_URL . 'assets/public/moksafowo-tracking-copy.js',
			[],
			MOKSAFOWO_VERSION,
			true
		);
		wp_localize_script( 'moksafowo-tracking-copy', 'moksafowoTrackingCopy', [ 'copied' => __( 'Copied', 'moksa-for-woocommerce' ) ] );
	}

	/** 白名單比對的是 WC_Email::$id，不是 register_email_classes() 的陣列 key。 */
	public static function register_block_editor_emails( array $emails ): array {
		// 不要在這裡 new 信件類別：建構子會掛通知 hook，多一份實例就寄兩次。
		return array_merge(
			$emails,
			[ 'customer_moksa_shipped', 'customer_moksa_cvs_arrived', 'customer_moksa_store_closed' ]
		);
	}

	/** 交給 WooCommerce 寄信流程：狀態一改就載入信件類別，再觸發 {action}_notification。 */
	public static function email_actions( array $actions ): array {
		$actions[] = 'woocommerce_order_status_moksa-shipped';
		return array_values( array_unique( $actions ) );
	}

	public static function register_email_classes( array $emails ): array {
		$emails['moksafowo_shipping_shipped']      = new Emails\EmailShipped();
		$emails['moksafowo_shipping_cvs_arrived']  = new Emails\EmailCvsArrived();
		$emails['moksafowo_shipping_store_closed'] = new Emails\EmailStoreClosed();
		return $emails;
	}
}
