<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Emails;

defined( 'ABSPATH' ) || exit;

final class EmailShipped extends AbstractShippingEmail {

	public function __construct() {
		$this->title       = __( 'Shipping: order shipped', 'moksa-for-woocommerce' );
		$this->description = __( 'Sent to the customer once when the order status changes to Shipped, whoever changes it: a carrier update, the order screen, the REST API or another system. Orders switched from an earlier plugin\'s status do not get it.', 'moksa-for-woocommerce' );
		parent::__construct();
	}

	protected function get_status_slug(): string {
		return 'moksa-shipped';
	}

	/**
	 * 訂單一進已出貨就寄，不管是物流通知、REST、後台或外部系統改的。
	 * 這個 hook 由 Module::email_actions() 交給 WooCommerce 寄信流程；物流通知另外發的貨態事件不接，才不會寄兩次。
	 */
	protected function notification_hook(): string {
		return 'woocommerce_order_status_moksa-shipped_notification';
	}

	protected function may_send( \WC_Order $order ): bool {
		return ! ShippedEmailOnce::done( $order );
	}

	protected function after_send( \WC_Order $order ): void {
		ShippedEmailOnce::mark( $order );
		$order->save();
	}

	/** 區塊信的內文存在資料庫，樣板裡不能判斷；沒有單號時，把內建那句換成不提單號的說法，店家自己改過的不動。 */
	public function get_content() {
		$content = (string) parent::get_content();
		if ( ! $this->object instanceof \WC_Order || TrackingInfo::numbered( $this->object ) ) {
			return $content;
		}
		return str_replace(
			esc_html__( 'Your order has shipped and is on its way. The tracking number and shipping status are below.', 'moksa-for-woocommerce' ),
			esc_html__( 'Your order has shipped and is on its way.', 'moksa-for-woocommerce' ),
			$content
		);
	}

	public function get_default_subject(): string {
		return __( 'Your {site_title} order #{order_number} has shipped', 'moksa-for-woocommerce' );
	}

	public function get_default_heading(): string {
		return __( 'Order shipped', 'moksa-for-woocommerce' );
	}
}
