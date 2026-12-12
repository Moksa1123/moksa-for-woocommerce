<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\PayuniShipping\Webhook;

use Moksafowo\Modules\PayuniShipping\PayuniShipping;
use Moksafowo\Modules\PayuniShipping\Utils\ShippingStatus;
use Moksafowo\Modules\Shipping\Webhook\AbstractStatusMapper;

defined( 'ABSPATH' ) || exit;

final class StatusMapper extends AbstractStatusMapper {

	private const MAP = [
		// 92／98 是處理中、還沒出貨，不轉狀態；只有店到店 92 且說明含 AOL 才是門市已收件（轉 92AOL）。
		'92AOL' => 'moksa-shipped',
		'22'    => 'moksa-shipped',
		'31'    => 'moksa-shipped',
		'32'    => 'moksa-cvs-arrived', // 到店
		'11'    => 'completed',         // 取貨完成
		'33'    => 'failed',            // 配送異常
		'43'    => 'failed',
		'44'    => 'failed',
		'46'    => 'failed',
		// 退貨：未取件不自動轉已退費，退款由商家決定。
		'51'    => 'moksa-unclaimed',
		'52'    => 'moksa-unclaimed',
		'53'    => 'moksa-unclaimed',
		'55'    => 'moksa-unclaimed',
		'56'    => 'moksa-unclaimed',
		'82'    => 'moksa-unclaimed',
		'81'    => 'moksa-store-closed', // 門市暫歇
	];

	public static function init(): void {
		add_action( 'moksafowo_payuni_update_shipping_order_status', [ __CLASS__, 'handle_legacy_action' ], 20, 3 );
	}

	public static function handle_legacy_action( \WC_Order $order, string $code, string $desc ): void {
		if ( '92' === (string) $code && str_contains( (string) $desc, 'AOL' ) ) {
			$code = '92AOL';
		}
		( new self() )->handle_status_received( $order, (string) $code, (string) $desc );
	}

	protected function package_codes( \WC_Order $order ): array {
		$codes = [];
		foreach ( \Moksafowo\Modules\PayuniShipping\Operations\CreateOrderUnified::get_records( $order ) as $r ) {
			$codes[] = (string) ( $r['ship_status'] ?? '' );
		}
		return $codes;
	}

	protected function provider_slug(): string {
		return 'payuni';
	}

	/** 56＝C2C 退貨已宅配送回賣家。 */
	protected function returned_to_seller_codes(): array {
		return [ '56' ];
	}

	/** 商家在 PAYUNi 設定裡為貨態指定了訂單狀態時以商家為準，否則這裡會改回去，還可能先寄出「訂單完成」信。 */
	protected function code_map(): array {
		$map       = self::MAP;
		$overrides = [
			ShippingStatus::AT_LOGISTIC_CENTER => PayuniShipping::$order_status_at_logistic_center,
			'92AOL'                            => PayuniShipping::$order_status_at_sender_cvs, // 門市已收件只在 92＋AOL 時成立
			ShippingStatus::DELIVERING         => PayuniShipping::$order_status_delivering,
			ShippingStatus::AT_RECEIVER_CVS    => PayuniShipping::$order_status_at_receiver_cvs,
			ShippingStatus::CUSTOMER_PICKUP    => PayuniShipping::$order_status_pickuped,
		];
		foreach ( $overrides as $code => $status ) {
			$status = (string) $status;
			if ( '' !== $status ) {
				$map[ $code ] = str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
			}
		}
		return $map;
	}
}
