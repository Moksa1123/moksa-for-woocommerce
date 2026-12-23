<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Admin;

use Moksafowo\Modules\Shipping\Temp\ProductTemp;

defined( 'ABSPATH' ) || exit;

/** 商品溫層在結帳後改過：在訂單的出貨區塊提示，這張單仍照結帳時的溫層出貨。 */
final class TempChangeNotice {

	public static function init(): void {
		// 排在各物流的卡片之後，加在它們的最上面。
		add_filter( 'moksafowo_order_info_cards', [ self::class, 'add' ], 90, 2 );
	}

	/**
	 * @param array     $cards 訂單頁的卡片。
	 * @param \WC_Order $order 訂單。
	 */
	public static function add( array $cards, \WC_Order $order ): array {
		$html = self::html( $order );
		if ( '' === $html ) {
			return $cards;
		}
		foreach ( $cards as $i => $card ) {
			if ( 'shipping' === ( $card['slot'] ?? '' ) && '' !== (string) ( $card['html'] ?? '' ) ) {
				$cards[ $i ]['html'] = $html . $card['html'];
				return $cards;
			}
		}
		$cards[] = [
			'slot'  => 'shipping',
			'title' => __( 'Shipping details', 'moksa-for-woocommerce' ),
			'html'  => $html,
		];
		return $cards;
	}

	private static function html( \WC_Order $order ): string {
		if ( $order->has_status( [ 'completed', 'cancelled', 'refunded', 'failed' ] ) ) {
			return '';
		}
		$method = self::method( $order );
		$temps  = $method ? array_map( 'intval', array_keys( $method->supported_temperatures() ) ) : [];
		// 只有一種溫層的運送方式，怎麼改都照那一種寄。
		$items = count( $temps ) > 1 ? ProductTemp::changed_items( $order ) : [];
		if ( ! $items ) {
			return '';
		}
		$html = '';
		foreach ( $items as $row ) {
			$ship  = in_array( $row['kept'], $temps, true ) ? $row['kept'] : ProductTemp::NORMAL;
			$html .= '<p>' . esc_html(
				sprintf(
					/* translators: 1: product name, 2: temperature zone at checkout, 3: current temperature zone, 4: temperature zone used for shipping */
					__( '%1$s was %2$s at checkout and is now %3$s. This order ships as %4$s.', 'moksa-for-woocommerce' ),
					$row['name'],
					ProductTemp::label( $row['kept'] ),
					ProductTemp::label( $row['now'] ),
					ProductTemp::label( $ship )
				)
			) . '</p>';
		}
		$choose = \Moksafowo\Modules\Ktj\Methods\Home::ID === $method->id && \Moksafowo\Modules\Ktj\Module::MODE_LOCAL === \Moksafowo\Modules\Ktj\Module::mode();
		$html  .= '<p>' . esc_html(
			$choose
				? __( 'To use another temperature, choose it when you create the waybill.', 'moksa-for-woocommerce' )
				: __( 'To use another temperature, create the shipment in the carrier dashboard instead of here.', 'moksa-for-woocommerce' )
		) . '</p>';
		return '<div class="notice notice-warning inline moksafowo-temp-changed">' . $html . '</div>';
	}

	private static function method( \WC_Order $order ): ?\Moksafowo\Modules\Shipping\Methods\AbstractShippingMethod {
		$all = WC()->shipping() ? WC()->shipping()->get_shipping_methods() : [];
		foreach ( $order->get_shipping_methods() as $item ) {
			$method = $all[ $item->get_method_id() ] ?? null;
			if ( $method instanceof \Moksafowo\Modules\Shipping\Methods\AbstractShippingMethod ) {
				return $method;
			}
		}
		return null;
	}

	private function __construct() {}
}
