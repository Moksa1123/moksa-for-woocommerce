<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\LocalPickupUtils;
use Moksafowo\Modules\Shipping\Frontend\CvsAddressFields;

defined( 'ABSPATH' ) || exit;

/**
 * 伺服器端確認台灣地址的鄉鎮市區屬於所選縣市、郵遞區號對得上；對不上就擋下，請顧客重選。
 *
 * 前端的下拉只是輔助：舊資料、其他外掛或直接送出的請求都可能帶來不屬於該縣市的鄉鎮，
 * 貨就會寄到別的鄉鎮。傳統結帳、區塊結帳（Store API）、我的帳號的編輯地址都在這裡把關。
 * 超商取貨、自取的運送地址不是收件地址，不檢查。
 */
final class DistrictCheck {

	public static function init(): void {
		add_action( 'woocommerce_after_checkout_validation', [ self::class, 'validate_classic' ], 20, 2 );
		// 25：跑在 BlockField 把鄉鎮欄位寫進 city（10）與必填檢查（20）之後。
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ self::class, 'validate_block' ], 25, 1 );
		add_action( 'woocommerce_after_save_address_validation', [ self::class, 'validate_account' ], 10, 4 );
	}

	/**
	 * 傳統結帳送出。
	 *
	 * @param mixed $data   已整理的結帳資料。
	 * @param mixed $errors 錯誤集合。
	 */
	public static function validate_classic( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error || ! is_array( $data ) ) {
			return;
		}
		// 超商取貨又開了「藏地址欄」時，帳單、運送地址都是顧客看不到的預填值，下單後會被清掉，不檢查。
		$cvs = CvsAddressFields::classic_is_cvs();
		if ( $cvs && CvsAddressFields::enabled() ) {
			return;
		}
		$groups = [ 'billing' ];
		if ( ! empty( $data['ship_to_different_address'] ) && ! $cvs && ! self::all_local_pickup( self::chosen_method_ids() ) ) {
			$groups[] = 'shipping';
		}
		foreach ( $groups as $group ) {
			$message = self::message(
				$group,
				(string) ( $data[ $group . '_country' ] ?? '' ),
				(string) ( $data[ $group . '_state' ] ?? '' ),
				(string) ( $data[ $group . '_city' ] ?? '' ),
				(string) ( $data[ $group . '_postcode' ] ?? '' )
			);
			if ( null !== $message ) {
				$errors->add( 'moksafowo_district_mismatch', $message );
			}
		}
	}

	/**
	 * 區塊結帳送出：訂單已帶入地址，鄉鎮欄位也寫進 city 了。
	 *
	 * @param \WC_Order $order 訂單。
	 * @throws RouteException 鄉鎮市區或郵遞區號對不上時.
	 */
	public static function validate_block( \WC_Order $order ): void {
		// 跟傳統結帳一樣：超商取貨又藏了地址欄時，地址都是預填值，稍後會被清掉或換回會員資料。
		$cvs = CvsAddressFields::order_is_cvs( $order );
		if ( $cvs && CvsAddressFields::enabled() ) {
			return;
		}
		$checks  = [
			'billing' => [ $order->get_billing_country(), $order->get_billing_state(), $order->get_billing_city(), $order->get_billing_postcode() ],
		];
		$methods = [];
		foreach ( $order->get_shipping_methods() as $item ) {
			$methods[] = (string) $item->get_method_id();
		}
		// 自取的運送地址欄是藏起來的，比照 WooCommerce 不檢查運送地址。
		if ( $methods && ! $cvs && ! self::all_local_pickup( $methods ) ) {
			$checks['shipping'] = [ $order->get_shipping_country(), $order->get_shipping_state(), $order->get_shipping_city(), $order->get_shipping_postcode() ];
		}
		foreach ( $checks as $group => $values ) {
			$message = self::message( $group, ...array_map( 'strval', $values ) );
			if ( null !== $message ) {
				throw new RouteException( 'moksafowo_district_mismatch', esc_html( $message ), 400 );
			}
		}
	}

	/**
	 * 我的帳號 → 編輯地址存檔。沒選鄉鎮由 WooCommerce 的必填檢查擋（TwAddress::set_city_field_type() 在這頁標必填）。
	 *
	 * @param mixed $user_id      會員。
	 * @param mixed $address_type billing 或 shipping。
	 * @param mixed $address      欄位定義。
	 * @param mixed $customer     已套用送出值、還沒存的顧客。
	 */
	public static function validate_account( $user_id, $address_type, $address, $customer ): void {
		unset( $user_id, $address );
		if ( ! $customer instanceof \WC_Customer || ! in_array( $address_type, [ 'billing', 'shipping' ], true ) ) {
			return;
		}
		$message = self::message(
			$address_type,
			(string) $customer->{"get_{$address_type}_country"}(),
			(string) $customer->{"get_{$address_type}_state"}(),
			(string) $customer->{"get_{$address_type}_city"}(),
			(string) $customer->{"get_{$address_type}_postcode"}()
		);
		if ( null !== $message ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * 運送方式全都是自取。
	 *
	 * @param array<int,string> $method_ids 運送方式，可帶 :instance 編號。
	 */
	private static function all_local_pickup( array $method_ids ): bool {
		$method_ids = array_filter( $method_ids );
		if ( ! $method_ids ) {
			return false;
		}
		// 用 WooCommerce 自己的清單（含其他外掛登記的自取方式）。
		$pickup = class_exists( LocalPickupUtils::class )
			? (array) LocalPickupUtils::get_local_pickup_method_ids()
			: [ 'legacy_local_pickup', 'local_pickup', 'pickup_location' ];
		foreach ( $method_ids as $raw ) {
			$id = strstr( $raw, ':', true );
			if ( ! in_array( false === $id ? $raw : $id, $pickup, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 購物車目前選的運送方式。
	 *
	 * @return array<int,string>
	 */
	private static function chosen_method_ids(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return [];
		}
		return array_map( 'strval', (array) WC()->session->get( 'chosen_shipping_methods', [] ) );
	}

	/** 對不上時給顧客看的說明；對得上或不是台灣地址回 null。 */
	private static function message( string $group, string $country, string $state, string $city, string $postcode ): ?string {
		if ( '' !== $country && 'TW' !== $country ) {
			return null;
		}
		$issue = DistrictRule::issue( self::cities(), $state, $city, $postcode );
		if ( null === $issue ) {
			return null;
		}
		$label = 'shipping' === $group ? __( 'Shipping address', 'moksa-for-woocommerce' ) : __( 'Billing address', 'moksa-for-woocommerce' );
		if ( 'postcode' === $issue ) {
			/* translators: %s: Billing address or Shipping address. */
			return sprintf( __( '%s: the postcode does not match the selected district. Please check the postcode.', 'moksa-for-woocommerce' ), $label );
		}
		/* translators: %s: Billing address or Shipping address. */
		return sprintf( __( '%s: the selected district is not in the selected city or county. Please select the district again.', 'moksa-for-woocommerce' ), $label );
	}

	/**
	 * 台灣各縣市的鄉鎮市區清單。
	 *
	 * @return array<string,array<int,mixed>>
	 */
	private static function cities(): array {
		$cities = TwAddress::get_cities( 'TW' );
		return is_array( $cities ) ? $cities : [];
	}
}
