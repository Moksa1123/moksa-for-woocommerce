<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Settings;

use Moksafowo\Modules\Sf\Config;
use Moksafowo\Modules\Sf\Tracking\StatusMapper;
use Moksafowo\Modules\Sf\Webhook\RoutePush;

defined( 'ABSPATH' ) || exit;

final class SettingsTab {

	/** @return array<string,string> */
	private static function status_options(): array {
		$options = [ '' => __( 'Do not change the order status', 'moksa-for-woocommerce' ) ];
		$all     = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : [];
		foreach ( StatusMapper::ALLOWED as $slug ) {
			if ( isset( $all[ 'wc-' . $slug ] ) ) {
				$options[ 'wc-' . $slug ] = $all[ 'wc-' . $slug ];
			}
		}
		return $options;
	}

	public function get_settings(): array {
		$push_url = add_query_arg( 'wc-api', RoutePush::API, home_url( '/' ) );
		$secret   = [ 'autocomplete' => 'off' ];
		return [
			[
				'title' => __( 'SF Express Open Platform application', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Create an application for this store on the SF Express Open Platform (openapi-portal.sf.global) and copy its App Key, App Secret and AES key here. Use an application of its own for the live environment. Each App Key has only one valid access token at a time: when another system using the same App Key requests a new one, the token this store holds stops working. The plugin then requests a new token and sends the request again, once; if it fails again, try again later.', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_sf_app_section',
			],
			[
				'title'   => __( 'Live environment', 'moksa-for-woocommerce' ),
				'id'      => Config::OPT_PRODUCTION,
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Create real waybills. While this is off, the SF Express test environment and the test application below are used.', 'moksa-for-woocommerce' ),
			],
			[
				'title'             => __( 'App Key (live)', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_APP_KEY,
				'type'              => 'password',
				'custom_attributes' => $secret,
			],
			[
				'title'             => __( 'App Secret (live)', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_APP_SECRET,
				'type'              => 'password',
				'custom_attributes' => $secret,
			],
			[
				'title'             => __( 'AES key (live)', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_AES_KEY,
				'type'              => 'password',
				'desc'              => __( '43 characters.', 'moksa-for-woocommerce' ),
				'custom_attributes' => $secret,
			],
			[
				'title'             => __( 'App Key (test)', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_SB_APP_KEY,
				'type'              => 'password',
				'desc'              => __( 'Copy the full test values from the Open Platform guide (Test environment authorisation); the debugging tool only shows them masked. The test values are shared by everyone who uses the test environment, so a request may occasionally fail and need to be sent again.', 'moksa-for-woocommerce' ),
				'custom_attributes' => $secret,
			],
			[
				'title'             => __( 'App Secret (test)', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_SB_APP_SECRET,
				'type'              => 'password',
				'custom_attributes' => $secret,
			],
			[
				'title'             => __( 'AES key (test)', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_SB_AES_KEY,
				'type'              => 'password',
				'custom_attributes' => $secret,
			],
			[
				'type' => 'sectionend',
				'id'   => 'moksafowo_sf_app_section',
			],

			[
				'title' => __( 'Account', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Issued by SF Express Taiwan with your contract.', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_sf_account_section',
			],
			[
				'title'             => __( 'Customer code', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_CUSTOMER_CODE,
				'type'              => 'text',
				'custom_attributes' => $secret,
			],
			[
				'title'             => __( 'Monthly account number', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_MONTHLY_CARD,
				'type'              => 'password',
				'desc'              => __( 'Used to pay the shipping fee and to receive cash on delivery.', 'moksa-for-woocommerce' ),
				'custom_attributes' => $secret,
			],
			[
				'title'       => __( 'Product code', 'moksa-for-woocommerce' ),
				'id'          => Config::OPT_PRODUCT_CODE,
				'type'        => 'text',
				'placeholder' => Config::DEFAULT_PRODUCT,
				'desc'        => __( 'The service on your contract. Leave empty to use INT0005 (SF Express home delivery within Taiwan).', 'moksa-for-woocommerce' ),
			],
			[
				'title'       => __( 'Description of goods', 'moksa-for-woocommerce' ),
				'id'          => Config::OPT_GOODS_NAME,
				'type'        => 'text',
				'placeholder' => __( 'Goods', 'moksa-for-woocommerce' ),
				'desc'        => __( 'Printed on the waybill as the contents.', 'moksa-for-woocommerce' ),
			],
			[
				'type' => 'sectionend',
				'id'   => 'moksafowo_sf_account_section',
			],

			[
				'title' => __( 'Sender details', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Empty fields use the store name and address from WooCommerce → Settings → General; the phone must be filled in here. The address must start with the city or county and the district.', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_sf_sender_section',
			],
			[
				'title' => __( 'Company name', 'moksa-for-woocommerce' ),
				'id'    => Config::OPT_SENDER_COMPANY,
				'type'  => 'text',
				'desc'  => __( 'SF Express requires a company name for business shipments. Empty uses the sender name.', 'moksa-for-woocommerce' ),
			],
			[
				'title' => __( 'Sender name', 'moksa-for-woocommerce' ),
				'id'    => Config::OPT_SENDER_NAME,
				'type'  => 'text',
			],
			[
				'title' => __( 'Sender phone', 'moksa-for-woocommerce' ),
				'id'    => Config::OPT_SENDER_PHONE,
				'type'  => 'text',
			],
			[
				'title' => __( 'Sender postcode', 'moksa-for-woocommerce' ),
				'id'    => Config::OPT_SENDER_POST,
				'type'  => 'text',
			],
			[
				'title' => __( 'Sender address', 'moksa-for-woocommerce' ),
				'id'    => Config::OPT_SENDER_ADDRESS,
				'type'  => 'text',
			],
			[
				'type' => 'sectionend',
				'id'   => 'moksafowo_sf_sender_section',
			],

			[
				'title' => __( 'Delivery status', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				/* translators: %s: URL that receives SF Express route pushes */
				'desc'  => sprintf( __( 'SF Express pushes each delivery update to this address: %s. Send it to your SF Express account manager to register it; if another system already receives the pushes for your customer code, have it forward them here unchanged, including the sign header.', 'moksa-for-woocommerce' ), '<code>' . esc_html( $push_url ) . '</code>' ),
				'id'    => 'moksafowo_sf_tracking_section',
			],
			[
				'title'             => __( 'Push sign key (live)', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_PUSH_KEY,
				'type'              => 'password',
				'desc'              => __( 'Pushes signed with this key update the orders.', 'moksa-for-woocommerce' ),
				'custom_attributes' => $secret,
			],
			[
				'title'             => __( 'Push sign key (test)', 'moksa-for-woocommerce' ),
				'id'                => Config::OPT_PUSH_TEST_KEY,
				'type'              => 'password',
				'desc'              => __( 'Pushes signed with the test key are only logged and never change an order. Pushes with any other signature are rejected.', 'moksa-for-woocommerce' ),
				'custom_attributes' => $secret,
			],
			[
				'title'   => __( 'Order status once shipped', 'moksa-for-woocommerce' ),
				'id'      => StatusMapper::OPTION_SHIPPED,
				'type'    => 'select',
				'default' => StatusMapper::DEFAULT_SHIPPED,
				'options' => self::status_options(),
				'desc'    => __( 'Used when SF Express has picked the parcel up, or it is in transit or out for delivery.', 'moksa-for-woocommerce' ),
			],
			[
				'title'   => __( 'Order status once delivered', 'moksa-for-woocommerce' ),
				'id'      => StatusMapper::OPTION_DELIVERED,
				'type'    => 'select',
				'default' => StatusMapper::DEFAULT_DELIVERED,
				'options' => self::status_options(),
				'desc'    => __( 'Delivery exceptions and parcels on their way back only add an order note. When the parcel is back with you, an unpaid cash-on-delivery order is cancelled and its stock restored; a paid order gets a note for you to refund or reship. The status never moves backwards.', 'moksa-for-woocommerce' ),
			],
			[
				'title'   => __( 'Debug log', 'moksa-for-woocommerce' ),
				'id'      => Config::OPT_DEBUG_LOG,
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Turn this on when investigating a problem shipment. The log lives under WooCommerce → Status → Logs.', 'moksa-for-woocommerce' ),
			],
			[
				'type' => 'sectionend',
				'id'   => 'moksafowo_sf_tracking_section',
			],
		];
	}
}
