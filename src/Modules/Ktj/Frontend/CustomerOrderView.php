<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Frontend;

use Moksafowo\Modules\Ktj\Shipment;
use Moksafowo\Modules\Ktj\Support\Bln;
use Moksafowo\Modules\Ktj\Support\View;

defined( 'ABSPATH' ) || exit;

/**
 * 顧客「我的帳號 → 訂單」與感謝頁：有有效的嘉里大榮單號就顯示單號和最新貨況。
 */
final class CustomerOrderView {

	public static function init(): void {
		add_action( 'woocommerce_order_details_before_order_table', [ __CLASS__, 'render' ], 6, 1 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ], 20 );
	}

	public static function enqueue(): void {
		if ( ! function_exists( 'is_account_page' ) || ! ( is_account_page() || is_order_received_page() ) ) {
			return;
		}
		wp_enqueue_style( 'moksafowo-shipping-card' );
	}

	/** @param mixed $order 訂單。 */
	public static function render( $order ): void {
		if ( ! $order instanceof \WC_Order || ! Shipment::has_active( $order ) ) {
			return;
		}
		$s = Shipment::read( $order );
		?>
		<section class="moksafowo-shipping-card" aria-label="<?php esc_attr_e( 'Shipping details', 'moksa-for-woocommerce' ); ?>">
			<header class="moksafowo-shipping-card__head">
				<h2 class="moksafowo-shipping-card__title">
					<span class="moksafowo-shipping-card__title-text"><?php esc_html_e( 'Shipping details', 'moksa-for-woocommerce' ); ?></span>
					<span class="moksafowo-shipping-card__subtitle">
						<?php
						/* translators: %s: temperature (ambient, chilled or frozen) */
						echo esc_html( sprintf( __( 'Kerry TJ Logistics — %s', 'moksa-for-woocommerce' ), Bln::temperature_label( $s['temperature'] ) ) );
						?>
					</span>
				</h2>
			</header>
			<div class="moksafowo-shipping-card__body">
				<div class="moksafowo-shipping-card__row">
					<span class="moksafowo-shipping-card__label"><?php esc_html_e( 'Waybill number', 'moksa-for-woocommerce' ); ?></span>
					<span class="moksafowo-shipping-card__value"><span class="moksafowo-shipping-card__code"><?php echo esc_html( $s['bln'] ); ?></span></span>
				</div>
				<div class="moksafowo-shipping-card__row">
					<span class="moksafowo-shipping-card__label"><?php esc_html_e( 'Delivery status', 'moksa-for-woocommerce' ); ?></span>
					<span class="moksafowo-shipping-card__value"><?php echo esc_html( View::tracking_text( $s['tracking'] ) ); ?></span>
				</div>
			</div>
		</section>
		<?php
	}

	private function __construct() {}
}
