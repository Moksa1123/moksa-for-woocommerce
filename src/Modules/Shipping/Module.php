<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping;

use Moksafowo\Modules\Shipping\Admin\BatchPrintAdminUI;
use Moksafowo\Modules\Shipping\Admin\CvsStoreEditor;
use Moksafowo\Modules\Shipping\Admin\ShippingCardSection;
use Moksafowo\Modules\Shipping\Frontend\CartTempLabel;
use Moksafowo\Modules\Shipping\Shortcodes\AddFee;
use Moksafowo\Modules\Shipping\Statuses\Registrar;
use Moksafowo\Modules\Shipping\Temp\ProductTempField;

defined( 'ABSPATH' ) || exit;

final class Module {

	public static function boot(): void {
		Registrar::init();
		Statuses\LegacyStatuses::init();
		Statuses\StatusNames::init();
		\Moksafowo\Modules\Shared\Compat\LegacyStoreAddress::init();
		Webhook\StatusReconciler::init();
		if ( \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::SHIPPING_COMMON ) ) {
			BatchPrintAdminUI::init();
			Admin\ListCreateButton::init();
		}
		ShippingCardSection::init();
		AddFee::init();
		CartTempLabel::init();
		if ( is_admin() ) {
			ProductTempField::init();
			CvsStoreEditor::init();
			Admin\BrokenCostNotice::init();
		}
		// CSV hooks 在 WP-CLI／cron／REST 也要能觸發，放在 admin 判斷外。
		ProductTempField::init_csv_hooks();
		add_filter( 'woocommerce_email_classes', [ __CLASS__, 'register_email_classes' ] );
		// 沒加進區塊信件編輯器白名單，商家就不能編輯／預覽信件。
		add_filter( 'woocommerce_transactional_emails_for_block_editor', [ __CLASS__, 'register_block_editor_emails' ] );
		Emails\EmailTrackingSection::init();
		Frontend\CvsStoreRequired::init();
		Frontend\CvsAddressFields::init();
		Frontend\CodAmountLimit::init();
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

	public static function register_email_classes( array $emails ): array {
		$emails['moksafowo_shipping_shipped']      = new Emails\EmailShipped();
		$emails['moksafowo_shipping_cvs_arrived']  = new Emails\EmailCvsArrived();
		$emails['moksafowo_shipping_store_closed'] = new Emails\EmailStoreClosed();
		return $emails;
	}
}
