<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\SmilepayShipping\Admin;

use Moksafowo\Modules\Shared\Admin\OrderInfoLayout;
use Moksafowo\Modules\SmilepayShipping\Module;
use Moksafowo\Modules\SmilepayShipping\Operations\CreateOrder;
use Moksafowo\Modules\Shipping\Tracking\TrackingLink;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class OrderMetaBox {

	private const NONCE_ACTION = 'moksafowo_smilepay_shipping_create';
	private const CAPABILITY   = 'edit_shop_orders';

	private static bool $booted = false;

	public static function init(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		OrderInfoLayout::boot();
		add_filter( 'moksafowo_order_info_cards', [ __CLASS__, 'add_card' ], 20, 2 );
		add_action( 'wp_ajax_moksafowo_smilepay_shipping_create', [ __CLASS__, 'ajax_create_shipment' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'print_inline_js' ] );
	}

	public static function ajax_create_shipment(): void {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ] );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( [ 'message' => __( 'The order does not exist.', 'moksa-for-woocommerce' ) ] );
		}

		$existing = CreateOrder::get_records( $order );
		$force    = isset( $_POST['force'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force'] ) );
		if ( ! empty( $existing ) ) {
			if ( ! $force ) {
				wp_send_json_error(
					[
						'code'    => 'existing',
						'message' => __( 'This order already has shipments. Only the temperature zones without one will be created, and nothing is booked twice. To rebuild them all, delete the existing records first. Continue?', 'moksa-for-woocommerce' ),
					]
				);
			}
		}

		$result = CreateOrder::run( $order, $force );
		if ( $result['ok'] ) {
			wp_send_json_success(
				[
					'message' => sprintf(
						/* translators: %s: sender code or waybill number */
						__( 'SmilePay shipment created. Shipment number: %s', 'moksa-for-woocommerce' ),
						$result['payment_no'] ?? $result['track_num'] ?? '-'
					),
				]
			);
		}
		if ( 'address' === ( $result['code'] ?? '' ) ) {
			wp_send_json_error(
				[
					'code'    => 'address',
					'message' => $result['message'] . "\n\n" . __( 'Have you checked the address in the SmilePay dashboard? Choose OK to create the shipment.', 'moksa-for-woocommerce' ),
				]
			);
		}
		wp_send_json_error( [ 'message' => $result['message'] ?? __( 'Something went wrong', 'moksa-for-woocommerce' ) ] );
	}

	public static function add_card( array $cards, \WC_Order $order ): array {
		$is_smilepay = false;
		foreach ( $order->get_shipping_methods() as $method ) {
			if ( isset( Module::method_map()[ $method->get_method_id() ] ) ) {
				$is_smilepay = true;
				break;
			}
		}
		if ( ! $is_smilepay ) {
			return $cards;
		}

		$records = CreateOrder::get_records( $order );
		// 超商與單溫層黑貓沒有 records，用單鍵組一筆。
		$single_no = (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_NO );
		$single_pn = (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_PAY_NO );
		$single_tn = (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_TRACK_NO );
		if ( empty( $records ) && ( '' !== $single_pn || '' !== $single_tn ) ) {
			$type      = (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_TYPE );
			$records[] = [
				'smseid'     => $single_no,
				'payment_no' => $single_pn,
				'track_num'  => $single_tn,
				'subtype'    => str_starts_with( $type, '711' ) ? 'UNIMART' : ( str_starts_with( $type, 'FAMI' ) ? 'FAMI' : ( 'TCAT' === $type ? 'TCAT' : '' ) ),
			];
		}
		$ship_status = (string) $order->get_meta( Keys::SMILEPAY_SHIPPING_STATUS );
		$nonce       = wp_create_nonce( self::NONCE_ACTION );

		ob_start();
		?>
		<div class="moksafowo-smilepay-shipping-meta"
			data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>"
			data-nonce="<?php echo esc_attr( $nonce ); ?>">

			<?php if ( '' !== $ship_status ) : ?>
				<p style="margin:0 0 8px;"><strong><?php esc_html_e( 'Shipping status:', 'moksa-for-woocommerce' ); ?></strong><?php echo esc_html( $ship_status ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $records ) ) : ?>
				<div class="moksafowo-smilepay-records" style="display:flex;flex-direction:column;gap:8px;margin:0 0 8px;">
					<?php
					foreach ( $records as $r ) :
						$smseid          = (string) ( $r['smseid'] ?? '' );
						$pay_no          = (string) ( $r['payment_no'] ?? '' );
						$track_num       = (string) ( $r['track_num'] ?? '' );
						$method_id       = (string) ( $r['method_id'] ?? '' );
						$temp            = isset( $r['temp'] ) ? (int) $r['temp'] : 0;
						$created_at      = (string) ( $r['created_at'] ?? '' );
						$status_msg      = (string) ( $r['status_msg'] ?? '' );
						$temp_label      = $temp ? \Moksafowo\Modules\Shipping\Temp\ProductTemp::label( $temp ) : '';
						$temp_pill_color = match ( $temp ) {
							2       => [ '#dbeafe', '#1e40af' ],
							3       => [ '#ede9fe', '#6d28d9' ],
							default => [ '#e5e7eb', '#374151' ],
						};
						?>
					<div style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:10px 12px;font-size:12px;">
						<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
							<?php if ( '' !== $smseid ) : ?>
								<span style="font-family:monospace;font-weight:600;color:#0f172a;"><?php echo esc_html( $smseid ); ?></span>
							<?php endif; ?>
							<?php if ( '' !== $temp_label ) : ?>
								<span style="background:<?php echo esc_attr( $temp_pill_color[0] ); ?>;color:<?php echo esc_attr( $temp_pill_color[1] ); ?>;padding:1px 8px;border-radius:3px;font-size:11px;"><?php echo esc_html( $temp_label ); ?></span>
							<?php endif; ?>
							<?php if ( '' !== $status_msg ) : ?>
								<span style="margin-left:auto;color:#64748b;font-size:11px;"><?php echo esc_html( $status_msg ); ?></span>
							<?php endif; ?>
						</div>
						<?php if ( '' !== $pay_no ) : ?>
							<p style="margin:.2em 0;"><strong><?php esc_html_e( 'Shipping number:', 'moksa-for-woocommerce' ); ?></strong><span style="font-family:monospace;word-break:break-all;"><?php echo esc_html( $pay_no ); ?></span></p>
						<?php endif; ?>
						<?php if ( '' !== $track_num ) : ?>
							<p style="margin:.2em 0;"><strong><?php esc_html_e( 'Waybill number:', 'moksa-for-woocommerce' ); ?></strong><span style="font-family:monospace;word-break:break-all;"><?php echo esc_html( $track_num ); ?></span></p>
						<?php endif; ?>
						<?php if ( '' !== $created_at ) : ?>
							<p style="margin:.2em 0;color:#64748b;font-size:11px;"><?php echo esc_html( $created_at ); ?></p>
						<?php endif; ?>
						<?php
						$tracking_info = TrackingLink::for_smilepay_record(
							[
								'subtype'   => (string) ( $r['subtype'] ?? '' ),
								'pay_no'    => $pay_no,
								'track_num' => $track_num,
							]
						);
						if ( null !== $tracking_info ) :
							?>
							<div style="margin-top:6px;"><?php echo wp_kses( TrackingLink::render_button_html( $tracking_info ), TrackingLink::kses_allowlist() ); ?></div>
						<?php endif; ?>
					</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<div class="moksafowo-smilepay-shipping-actions">
				<button type="button"
					class="button button-primary moksafowo-smilepay-shipping-create">
					<?php echo esc_html( empty( $records ) ? __( 'Create shipment', 'moksa-for-woocommerce' ) : __( 'Recreate shipment', 'moksa-for-woocommerce' ) ); ?>
				</button>
			</div>
		</div>
		<?php
		$html = (string) ob_get_clean();

		$cards[] = [
			'slot'  => 'shipping',
			'title' => __( 'Shipping details', 'moksa-for-woocommerce' ),
			'html'  => $html,
		];
		return $cards;
	}

	public static function print_inline_js(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'shop_order', 'woocommerce_page_wc-orders' ], true ) ) {
			return;
		}
		wp_register_script( 'moksafowo-smilepay-shipping-admin', false, [ 'jquery' ], MOKSAFOWO_VERSION, true );
		wp_enqueue_script( 'moksafowo-smilepay-shipping-admin' );
		$strings = [
			'missing'  => __( 'The page is missing order details. Please reload it.', 'moksa-for-woocommerce' ),
			'created'  => __( 'Shipment created.', 'moksa-for-woocommerce' ),
			'existing' => __( 'This order already has a shipment. Create another one?', 'moksa-for-woocommerce' ),
			'failed'   => __( 'The shipment could not be created: ', 'moksa-for-woocommerce' ),
			'unknown'  => __( 'unknown error', 'moksa-for-woocommerce' ),
			'network'  => __( 'The request failed. Please try again.', 'moksa-for-woocommerce' ),
		];
		wp_add_inline_script( 'moksafowo-smilepay-shipping-admin', 'var MKSP=' . wp_json_encode( $strings ) . ';' . self::inline_js() );
	}

	private static function inline_js(): string {
		return <<<'JS'
(function($){
  // 只處理本模組版面裡的按鈕；共用物流卡片的同名按鈕由 ShippingCardSection 處理，避免一次點擊送兩次。
  $(document).on('click', '.moksafowo-smilepay-shipping-meta .moksafowo-smilepay-shipping-create', function(e){
    e.preventDefault();
    var $btn = $(this);
    var $wrap = $btn.closest('.moksafowo-smilepay-shipping-meta');
    var orderId = $wrap.data('order-id');
    var nonce   = $wrap.data('nonce');
    if (!orderId || !nonce) { window.alert(MKSP.missing); return; }
    function send(force){
      $btn.prop('disabled', true);
      $.post(ajaxurl, {
        action: 'moksafowo_smilepay_shipping_create',
        order_id: orderId,
        _wpnonce: nonce,
        force: force ? '1' : '0'
      }).done(function(resp){
        if (resp && resp.success) {
          window.alert((resp.data && resp.data.message) || MKSP.created);
          window.location.reload();
        } else {
          var d = resp && resp.data || {};
          if (d.code === 'existing' || d.code === 'address') {
            if (window.confirm(d.message || MKSP.existing)) {
              send(true);
              return;
            }
          } else {
            window.alert(MKSP.failed + ((d.message) || MKSP.unknown));
          }
          $btn.prop('disabled', false);
        }
      }).fail(function(){
        window.alert(MKSP.network);
        $btn.prop('disabled', false);
      });
    }
    send(false);
  });
})(jQuery);
JS;
	}
}
