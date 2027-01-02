<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Operations;

use Moksafowo\Modules\Shipping\Statuses\Registrar;
use Moksafowo\Modules\Shipping\Statuses\StatusGuard;
use Moksafowo\Modules\Shipping\Statuses\StatusHistory;
use Moksafowo\Modules\Shipping\Webhook\ReturnedToSeller;

defined( 'ABSPATH' ) || exit;

/** 未取件退回途中轉未取件，異常、待處理、判賠、銷毀的碼不轉訂單狀態。 */
final class StatusMapper {

	/** 商品已退回廠商。 */
	private const RETURNED = '-1';

	/** 退回途中的碼：客人取貨後再退貨也會收到，已完成的訂單不改。 */
	private const RETURNING = [ '-1', '-2', '-3' ];

	/** 判賠、銷毀或拋棄：貨不會回到賣家手上，備註請商家處理。 */
	private const EXCEPTIONS = [ '-7', '-10', '-11', '15' ];

	public static function is_exception( string $retld ): bool {
		return in_array( $retld, self::EXCEPTIONS, true );
	}

	/** 照貨態更新訂單狀態；回傳 true 表示狀態已變更，備註寫在狀態變更裡。 */
	public static function apply( \WC_Order $order, string $retld, string $note = '' ): bool {
		if ( self::RETURNED === $retld && ReturnedToSeller::handle( $order, $retld ) ) {
			return false;
		}
		$target  = '' !== $retld ? (string) self::map( $retld )['wc_status'] : '';
		$current = $order->get_status();
		if ( '' === $target
			|| ( 'completed' === $current && in_array( $retld, self::RETURNING, true ) )
			|| ! Registrar::is_usable( $target )
			|| ! StatusGuard::may_transition( $current, $target )
			|| StatusHistory::is_past( $order, $target ) ) {
			return false;
		}
		StatusHistory::record( $order, $target );
		$order->update_status( $target, $note );
		if ( str_starts_with( $target, 'moksa-' ) ) {
			do_action( 'moksafowo_shipping_status_' . $target . '_notification', $order->get_id(), $order );
		}
		return true;
	}

	public static function map( string $retld ): array {
		$lookup = [
			// 待處理
			'0_1' => [
				'label'     => __( 'Order not yet processed', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'shipping',
			],
			'0_2' => [
				'label'     => __( 'Shipping number expired, request a new one', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			'0_3' => [
				'label'     => __( 'Shipment cancelled', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			// 處理中／運送中
			'1'   => [
				'label'     => __( 'Order being processed', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'shipping',
			],
			'2'   => [
				'label'     => __( 'Received by the store', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-shipped',
				'type'      => 'shipping',
			],
			'3'   => [
				'label'     => __( 'Store reselected, waiting to be shipped again', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-shipped',
				'type'      => 'shipping',
			],
			'4'   => [
				'label'     => __( 'Checked in at the distribution center', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-shipped',
				'type'      => 'shipping',
			],
			'11'  => [
				'label'     => __( 'Pickup store closed, choose another store', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-store-closed',
				'type'      => 'error',
			],
			// 待取貨／已完成
			'5'   => [
				'label'     => __( 'Arrived at the store, waiting for pickup', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-cvs-arrived',
				'type'      => 'shipping',
			],
			'6'   => [
				'label'     => __( 'Collected by the customer', 'moksa-for-woocommerce' ),
				'wc_status' => 'completed',
				'type'      => 'shipping',
			],
			'-1'  => [
				'label'     => __( 'Returned to the seller', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-unclaimed',
				'type'      => 'returning',
			],
			'-6'  => [
				'label'     => __( 'Home delivery return requested', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'returning',
			],
			'-9'  => [
				'label'     => __( 'Problem found at the distribution center, waiting for a reply', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			// 退貨／賠償
			'-2'  => [
				'label'     => __( 'Return arrived at the original store', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-unclaimed',
				'type'      => 'returning',
			],
			'-3'  => [
				'label'     => __( 'Return checked in at the distribution center', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-unclaimed',
				'type'      => 'returning',
			],
			'-4'  => [
				'label'     => __( 'Not collected, returning to the distribution center', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-unclaimed',
				'type'      => 'returning',
			],
			'-5'  => [
				'label'     => __( 'Not collected, about to be returned', 'moksa-for-woocommerce' ),
				'wc_status' => 'moksa-unclaimed',
				'type'      => 'returning',
			],
			'-7'  => [
				'label'     => __( 'Compensation claim filed or approved', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			'-10' => [
				'label'     => __( 'Parcel destroyed or discarded', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			'-11' => [
				'label'     => __( 'Parcel destroyed or discarded', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			'10'  => [
				'label'     => __( 'About to be returned', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'returning',
			],
			'12'  => [
				'label'     => __( 'Return store closed, choose another store', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			'13'  => [
				'label'     => __( 'Not collected by the seller, returning to the distribution center', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'returning',
			],
			'14'  => [
				'label'     => __( 'Request a home delivery return', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			'15'  => [
				'label'     => __( 'Parcel destroyed or discarded', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
			'16'  => [
				'label'     => __( 'Confirm the remittance account', 'moksa-for-woocommerce' ),
				'wc_status' => '',
				'type'      => 'error',
			],
		];
		return $lookup[ $retld ] ?? [
			/* translators: %s: NewebPay Retld status code */
			'label'     => sprintf( __( 'Unknown status (Retld %s)', 'moksa-for-woocommerce' ), $retld ),
			'wc_status' => '',
			'type'      => 'unknown',
		];
	}
}
