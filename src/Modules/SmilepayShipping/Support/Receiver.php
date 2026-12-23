<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayShipping\Support;

use Moksafowo\Modules\Address\ChineseAddress;
use Moksafowo\Modules\Address\LegacyStateMap;
use Moksafowo\Modules\Sf\Api\Address;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/** 宅配託運單的收件人與地址。 */
final class Receiver {

	public static function name( \WC_Order $order ): string {
		$name = trim( $order->get_shipping_last_name() . $order->get_shipping_first_name() );
		return '' !== $name ? $name : trim( $order->get_billing_last_name() . $order->get_billing_first_name() );
	}

	public static function phone( \WC_Order $order ): string {
		$phone = trim( (string) $order->get_shipping_phone() );
		return '' !== $phone ? $phone : (string) $order->get_billing_phone();
	}

	public static function address( \WC_Order $order ): string {
		return ChineseAddress::compose( ...self::parts( $order ) );
	}

	/** 只給店家看的備註：建單後還查得到當時送出的地址。 */
	public static function add_note( \WC_Order $order, string $address ): void {
		$order->add_order_note(
			sprintf(
				/* translators: %s: delivery address */
				__( 'Delivery address sent to SmilePay: %s', 'moksa-for-woocommerce' ),
				$address
			)
		);
	}

	/** 地址不完整時回給店家看的說明，完整回空字串。 */
	public static function incomplete_message( \WC_Order $order ): string {
		$parts = self::parts( $order );
		if ( self::conflicts( $parts[0], $parts[1], $parts[2] ) ) {
			return __( 'The street field contains a city or district that differs from the one selected for this order. Open the order, correct the shipping address, save the order, then create the shipment again.', 'moksa-for-woocommerce' );
		}
		$missing = self::missing( ...$parts );
		if ( ! $missing ) {
			return '';
		}
		$labels = [
			'state'    => __( 'city or county', 'moksa-for-woocommerce' ),
			'district' => __( 'district or township', 'moksa-for-woocommerce' ),
			'street'   => __( 'street and number', 'moksa-for-woocommerce' ),
		];
		return sprintf(
			/* translators: %s: list of the missing address parts */
			__( 'The delivery address is missing: %s. Open the order, fill in the shipping address, save the order, then create the shipment again.', 'moksa-for-woocommerce' ),
			implode( _x( ', ', 'separator between missing address parts', 'moksa-for-woocommerce' ), array_intersect_key( $labels, array_flip( $missing ) ) )
		);
	}

	/**
	 * 取號時送出的地址跟訂單現在的不同時的說明，相同回空字串。
	 * 取號後再建單只送序號，速買配那邊的地址不會跟著改。
	 */
	public static function changed_message( \WC_Order $order ): string {
		$current = self::address( $order );
		// 沒有記錄的是只送帳單街道時取的號。
		$sent = (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_SENT_ADDR );
		$sent = '' !== $sent ? $sent : trim( (string) $order->get_billing_address_1() );
		if ( ChineseAddress::same( $sent, $current ) ) {
			return '';
		}
		// 訊息會存進訂單、也會回給 AI 助手，不放地址。
		return __( 'SmilePay already received a delivery address for this order earlier, and it may not match the current one. Creating the shipment now does not update it. Check the address in the SmilePay dashboard first, then create the shipment from the order page.', 'moksa-for-woocommerce' );
	}

	/**
	 * 先看整串地址拆不拆得出縣市、鄉鎮、街道；拆不出來（例如英文地址）才看三個欄位有沒有值。
	 *
	 * @return string[]
	 */
	public static function missing( string $state, string $district, string $street, string $extra = '' ): array {
		$fields  = [
			'state'    => trim( $state ),
			'district' => trim( $district ),
			'street'   => trim( $street ),
		];
		$missing = array_keys( $fields, '', true );
		$split   = Address::split( ChineseAddress::compose( $state, $district, $street, $extra ) );
		if ( null === $split || ! isset( LegacyStateMap::map()[ $split['city'] ] ) ) {
			return $missing;
		}
		return '' === $split['rest'] ? [ 'street' ] : [];
	}

	/** 街道欄自己寫的縣市、鄉鎮跟選的不同：不知道哪個才對，不能送。 */
	public static function conflicts( string $state, string $district, string $street ): bool {
		$own = Address::split( (string) preg_replace( ChineseAddress::LEAD, '', trim( $street ) ) );
		if ( null === $own || ! isset( LegacyStateMap::map()[ $own['city'] ] ) ) {
			return false;
		}
		$state    = ChineseAddress::state( trim( $state ) );
		$district = trim( $district );
		if ( isset( LegacyStateMap::map()[ $state ] ) && ! ChineseAddress::same( $own['city'], $state ) ) {
			return true;
		}
		// 市底下只有區：「新北市新市一路」拆出來的「新市」是路名。
		if ( str_ends_with( $own['city'], '市' ) && ! str_ends_with( $own['district'], '區' ) ) {
			return false;
		}
		// 英文鄉鎮名沒辦法跟中文比。
		return 1 === preg_match( '/\p{Han}/u', $district ) && ! ChineseAddress::same( $district, $state ) && ! ChineseAddress::same( $own['district'], $district );
	}

	/**
	 * 收件地址沒有街道才整組改用帳單地址，兩邊的欄位不混用。
	 *
	 * @return array{0:string,1:string,2:string,3:string}
	 */
	private static function parts( \WC_Order $order ): array {
		$shipping = [
			(string) $order->get_shipping_state(),
			ChineseAddress::district( $order, 'shipping' ),
			(string) $order->get_shipping_address_1(),
			(string) $order->get_shipping_address_2(),
		];
		$billing  = [
			(string) $order->get_billing_state(),
			ChineseAddress::district( $order, 'billing' ),
			(string) $order->get_billing_address_1(),
			(string) $order->get_billing_address_2(),
		];
		if ( '' === trim( $shipping[2] ) ) {
			return $billing;
		}
		// 同一個地址只是收件少了鄉鎮，才拿帳單的補。
		if ( '' === $shipping[1] && [ $shipping[0], $shipping[2], $shipping[3] ] === [ $billing[0], $billing[2], $billing[3] ] ) {
			$shipping[1] = $billing[1];
		}
		return $shipping;
	}
}
