<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Emails;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

abstract class AbstractShippingEmail extends \WC_Email {

	abstract protected function get_status_slug(): string;

	public function __construct() {
		$slug = $this->get_status_slug();

		$this->id             = 'customer_' . str_replace( '-', '_', $slug );
		$this->customer_email = true;
		$this->template_html  = 'emails/' . $slug . '.php';
		$this->template_plain = 'emails/plain/' . $slug . '.php';
		$this->template_base  = MOKSAFOWO_PLUGIN_DIR . 'templates/';

		$this->placeholders = [
			'{site_title}'      => $this->get_blogname(),
			'{order_date}'      => '',
			'{order_number}'    => '',
			'{store_name}'      => '',
			'{store_id}'        => '',
			'{tracking_number}' => '',
			'{carrier}'         => '',
			'{tracking_url}'    => '',
		];

		parent::__construct();

		add_action( $this->notification_hook(), [ $this, 'trigger' ], 10, 2 );
	}

	/** 預設由物流貨態更新觸發。 */
	protected function notification_hook(): string {
		return 'moksafowo_shipping_status_' . $this->get_status_slug() . '_notification';
	}

	protected function may_send( \WC_Order $order ): bool {
		return true;
	}

	protected function after_send( \WC_Order $order ): void {}

	/** 預設關閉，既有站台升級後才不會突然寄信給顧客。 */
	public function init_form_fields() {
		parent::init_form_fields();
		if ( isset( $this->form_fields['enabled'] ) ) {
			$this->form_fields['enabled']['default'] = 'no';
		}
	}

	public function trigger( $order_id, $order = false ): void {
		$this->setup_locale();

		if ( $order_id && ! is_a( $order, 'WC_Order' ) ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! is_a( $order, 'WC_Order' ) || ! $this->may_send( $order ) ) {
			$this->restore_locale();
			return;
		}

		$this->object                         = $order;
		$this->recipient                      = $order->get_billing_email();
		$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{order_number}'] = $order->get_order_number();
		$this->placeholders['{store_name}']   = (string) $order->get_meta( Keys::SHIPPING_CVS_STORE_NAME );
		$this->placeholders['{store_id}']     = (string) $order->get_meta( Keys::SHIPPING_CVS_STORE_ID );

		$tracking                                = TrackingInfo::summary( $order );
		$this->placeholders['{tracking_number}'] = $tracking['tracking_number'];
		$this->placeholders['{carrier}']         = $tracking['carrier'];
		$this->placeholders['{tracking_url}']    = $tracking['tracking_url'];

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$sent = $this->send(
				$this->get_recipient(),
				$this->get_subject(),
				$this->get_content(),
				$this->get_headers(),
				$this->get_attachments()
			);
			if ( $sent ) {
				$this->after_send( $order );
			}
		}

		$this->restore_locale();
	}

	/** 一定要傳 additional_content，否則後台填的「額外內容」不會出現在信裡。 */
	public function get_content_html(): string {
		return wc_get_template_html(
			$this->template_html,
			[
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this,
			],
			'',
			$this->template_base
		);
	}

	public function get_content_plain(): string {
		return wc_get_template_html(
			$this->template_plain,
			[
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => true,
				'email'              => $this,
			],
			'',
			$this->template_base
		);
	}
}
