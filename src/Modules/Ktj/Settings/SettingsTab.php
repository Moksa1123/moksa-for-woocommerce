<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Settings;

use Moksafowo\Modules\Ktj\Support\Range;
use Moksafowo\Modules\Ktj\Tracking\StatusMapper;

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

	/** 區間現況：下一號、還剩幾號，或哪裡沒設好。 */
	private static function range_status( string $kind ): string {
		$s = Range::status( $kind );
		if ( $s['ok'] ) {
			return sprintf(
				/* translators: 1: next waybill number, 2: how many numbers are left */
				__( 'Next number: %1$s (%2$s left).', 'moksa-for-woocommerce' ),
				$s['next'],
				number_format_i18n( $s['remaining'] )
			);
		}
		if ( 'missing' === ( $s['error'] ?? '' ) && '' === $s['start'] && '' === $s['end'] ) {
			return '';
		}
		return Range::error_message( $kind, (string) ( $s['error'] ?? '' ) );
	}

	public function get_settings(): array {
		return [
			[
				'title' => __( 'How waybills are created', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Kerry TJ Logistics waybill numbers come from a range you apply for with Kerry TJ.', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_mode_section',
			],
			[
				'title'   => __( 'Waybill source', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_ktj_mode',
				'type'    => 'select',
				'default' => 'local',
				'options' => [
					'local'    => __( 'This site creates waybills from the order page and prints the labels', 'moksa-for-woocommerce' ),
					'external' => __( 'An external system (such as an ERP) creates the waybill and writes the number back to the order', 'moksa-for-woocommerce' ),
				],
				'desc'    => __( 'Most stores create waybills on this site. Choose the external option only if another system already creates them; it then writes the waybill number through the WooCommerce REST API (the moksafowo_ktj field on the order).', 'moksa-for-woocommerce' ),
			],
			[
				'title'             => __( 'First waybill number', 'moksa-for-woocommerce' ),
				'id'                => 'moksafowo_ktj_range_start',
				'type'              => 'text',
				'desc'              => __( 'The ambient (room temperature) range Kerry TJ assigned to you, 11 digits. Waybill numbers are taken from it in order.', 'moksa-for-woocommerce' ),
				'custom_attributes' => [
					'inputmode'    => 'numeric',
					'autocomplete' => 'off',
				],
			],
			[
				'title'             => __( 'Last waybill number', 'moksa-for-woocommerce' ),
				'id'                => 'moksafowo_ktj_range_end',
				'type'              => 'text',
				'desc'              => self::range_status( Range::AMBIENT ),
				'custom_attributes' => [
					'inputmode'    => 'numeric',
					'autocomplete' => 'off',
				],
			],
			[
				'title'             => __( 'First chilled/frozen number', 'moksa-for-woocommerce' ),
				'id'                => 'moksafowo_ktj_cold_range_start',
				'type'              => 'text',
				'desc'              => __( 'The chilled and frozen range is a separate one, 9 digits without the check digit. Leave it empty if you only ship at room temperature.', 'moksa-for-woocommerce' ),
				'custom_attributes' => [
					'inputmode'    => 'numeric',
					'autocomplete' => 'off',
				],
			],
			[
				'title'             => __( 'Last chilled/frozen number', 'moksa-for-woocommerce' ),
				'id'                => 'moksafowo_ktj_cold_range_end',
				'type'              => 'text',
				'desc'              => self::range_status( Range::COLD ),
				'custom_attributes' => [
					'inputmode'    => 'numeric',
					'autocomplete' => 'off',
				],
			],
			[
				'type' => 'sectionend',
				'id'   => 'moksafowo_ktj_mode_section',
			],

			[
				'title' => __( 'Sender details', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Printed on the label of waybills this site creates. Empty fields use the store name and address from WooCommerce → Settings → General; the phone must be filled in here.', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_sender_section',
			],
			[
				'title' => __( 'Sender name', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_sender_name',
				'type'  => 'text',
				'desc'  => __( 'Up to 30 characters; the label prints the first 15.', 'moksa-for-woocommerce' ),
			],
			[
				'title' => __( 'Sender phone', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_sender_phone',
				'type'  => 'text',
			],
			[
				'title' => __( 'Sender postcode', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_sender_postcode',
				'type'  => 'text',
			],
			[
				'title' => __( 'Sender address', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_sender_address',
				'type'  => 'text',
			],
			[
				'type' => 'sectionend',
				'id'   => 'moksafowo_ktj_sender_section',
			],

			[
				'title' => __( 'API account', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'The customer number, account and password issued by Kerry TJ. The account and password are used to look up the delivery status; the customer number is printed on waybills the site creates itself.', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_creds_section',
			],
			[
				'title'             => __( 'Customer number', 'moksa-for-woocommerce' ),
				'id'                => 'moksafowo_ktj_customer_no',
				'type'              => 'text',
				'custom_attributes' => [
					'inputmode'    => 'numeric',
					'autocomplete' => 'off',
				],
			],
			[
				'title' => __( 'Account', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_username',
				'type'  => 'text',
			],
			[
				'title' => __( 'Password', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ktj_password',
				'type'  => 'password',
			],
			[
				'title'   => __( 'Test environment', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_ktj_sandbox',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Create waybills and labels on the Kerry TJ test system. Use the test account and test range while this is on; turn it off before shipping real parcels. Before creating real waybills on this site for the first time, create, print and void one waybill here in the test environment to check your account, range and sender details. Delivery status is always looked up on the live system.', 'moksa-for-woocommerce' ),
			],
			[
				'type' => 'sectionend',
				'id'   => 'moksafowo_ktj_creds_section',
			],

			[
				'title' => __( 'Delivery status', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'moksafowo_ktj_tracking_section',
			],
			[
				'title'   => __( 'Look up the delivery status automatically', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_ktj_tracking_enabled',
				'type'    => 'checkbox',
				'default' => 'yes',
				'desc'    => __( 'Every hour, orders with a waybill that has not been delivered yet are looked up, up to 100 at a time. Orders older than 30 days are skipped.', 'moksa-for-woocommerce' ),
			],
			[
				'title'   => __( 'Order status once shipped', 'moksa-for-woocommerce' ),
				'id'      => StatusMapper::OPTION_SHIPPED,
				'type'    => 'select',
				'default' => StatusMapper::DEFAULT_SHIPPED,
				'options' => self::status_options(),
				'desc'    => __( 'Used when Kerry TJ has picked the parcel up, or it is in transit or out for delivery.', 'moksa-for-woocommerce' ),
			],
			[
				'title'   => __( 'Order status once delivered', 'moksa-for-woocommerce' ),
				'id'      => StatusMapper::OPTION_DELIVERED,
				'type'    => 'select',
				'default' => StatusMapper::DEFAULT_DELIVERED,
				'options' => self::status_options(),
				'desc'    => __( 'Delivery exceptions and parcels on their way back only add an order note. When the parcel is back with you, an unpaid pay-on-delivery order is cancelled and its stock restored; a paid order gets a note for you to refund or reship. Orders that are refunded, cancelled or failed are never changed, and the status never moves backwards.', 'moksa-for-woocommerce' ),
			],
			[
				'title'   => __( 'Debug log', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_ktj_debug_log_enabled',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Turn this on when investigating a problem shipment. The log lives under WooCommerce → Status → Logs.', 'moksa-for-woocommerce' ),
			],
			[
				'type' => 'sectionend',
				'id'   => 'moksafowo_ktj_tracking_section',
			],
		];
	}
}
