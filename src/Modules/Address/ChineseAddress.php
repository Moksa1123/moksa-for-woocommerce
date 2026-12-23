<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Address;

defined( 'ABSPATH' ) || exit;

/** 送給物流商、發票商的地址：縣市一律中文，不隨網站或後台語言改變。 */
final class ChineseAddress {

	/** 郵遞區號和「台灣」，先後順序都有人寫。 */
	public const LEAD = '/^(?:[台臺]灣)?\s*(?:\d{3,6})?\s*(?:[台臺]灣)?\s*/u';

	/** 開頭寫「臺」的縣市。 */
	private const TAI = '/^臺(?=北市|中市|南市|東縣)/u';

	/** 縣市代碼換成中文，「臺」一律寫成「台」；不認得的原樣傳回。 */
	public static function state( string $state ): string {
		$name = $state;
		foreach ( LegacyStateMap::map() as $label => $code ) {
			if ( $code === $state ) {
				$name = $label;
			}
		}
		return (string) preg_replace( self::TAI, '台', $name );
	}

	/** 台灣地址接成一串；顧客把縣市、鄉鎮也打進街道欄時不重複。 */
	public static function compose( string $state, string $district, string $street, string $extra = '' ): string {
		$state = self::state( trim( $state ) );
		// 鄉鎮只有臺西鄉有這個字。
		$district = str_replace( '臺', '台', trim( $district ) );
		if ( self::same( $state, $district ) ) {
			$district = '';
		}
		$street = self::strip_lead( trim( $street ), $state );
		$street = self::strip_prefix( $street, $state );
		$street = self::strip_prefix( $street, $district );
		// 沒選縣市、整串打在街道欄的，開頭的縣市也一樣；街名（臺灣大道）照顧客寫的。
		if ( '' === $state ) {
			$street = (string) preg_replace( self::TAI, '台', $street );
		}
		return $state . $district . $street . trim( $extra );
	}

	public static function billing( \WC_Order $order ): string {
		return self::join(
			(string) $order->get_billing_country(),
			(string) $order->get_billing_state(),
			self::district( $order, 'billing' ),
			(string) $order->get_billing_address_1(),
			(string) $order->get_billing_address_2()
		);
	}

	public static function shipping( \WC_Order $order ): string {
		return self::join(
			(string) $order->get_shipping_country(),
			(string) $order->get_shipping_state(),
			self::district( $order, 'shipping' ),
			(string) $order->get_shipping_address_1(),
			(string) $order->get_shipping_address_2()
		);
	}

	/** WooCommerce「一般」設定裡的商店地址。 */
	public static function store(): string {
		$parts = explode( ':', (string) get_option( 'woocommerce_default_country', '' ), 2 );
		return self::join(
			$parts[0],
			$parts[1] ?? '',
			(string) get_option( 'woocommerce_store_city', '' ),
			(string) get_option( 'woocommerce_store_address', '' ),
			(string) get_option( 'woocommerce_store_address_2', '' )
		);
	}

	/** 區塊結帳的鄉鎮可能只存在附加欄位。 */
	public static function district( \WC_Order $order, string $type ): string {
		$city = (string) ( 'billing' === $type ? $order->get_billing_city() : $order->get_shipping_city() );
		// 同名鄉鎮存成「鄉鎮|縣市代碼」。
		return '' !== trim( $city ) ? $city : explode( '|', (string) $order->get_meta( '_wc_' . $type . '/moksafowo/district' ), 2 )[0];
	}

	public static function same( string $a, string $b ): bool {
		return str_replace( '臺', '台', $a ) === str_replace( '臺', '台', $b );
	}

	/** 去重複只適用台灣地址：國外街名可能剛好以城市名開頭。 */
	private static function join( string $country, string $state, string $city, string $street, string $extra ): string {
		return '' === $country || 'TW' === $country
			? self::compose( $state, $city, $street, $extra )
			: trim( $state . $city . $street . $extra );
	}

	/** 街道欄以郵遞區號、「台灣」開頭又接著縣市時，先拿掉前面那段。 */
	private static function strip_lead( string $street, string $state ): string {
		$clean = (string) preg_replace( self::LEAD, '', $street );
		return '' !== $state && $clean !== self::strip_prefix( $clean, $state ) ? $clean : $street;
	}

	private static function strip_prefix( string $text, string $prefix ): string {
		$length = mb_strlen( $prefix );
		if ( 0 === $length || ! self::same( mb_substr( $text, 0, $length ), $prefix ) ) {
			return $text;
		}
		$rest = trim( mb_substr( $text, $length ) );
		// 「東區街」「中正路」是街名，不是重複的鄉鎮。
		return 1 === preg_match( '/^(?:[街路巷弄]|大道)/u', $rest ) ? $text : $rest;
	}
}
