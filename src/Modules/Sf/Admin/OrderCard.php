<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Admin;

use Moksafowo\Modules\Sf\Api\Payloads;
use Moksafowo\Modules\Sf\Api\RouteCodes;
use Moksafowo\Modules\Sf\Config;
use Moksafowo\Modules\Sf\Methods\Home;
use Moksafowo\Modules\Sf\Shipment;
use Moksafowo\Modules\Sf\Tracking\Routes;
use Moksafowo\Modules\Shared\Admin\OrderInfoLayout;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Modules\Shipping\Order\PackageShare;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 後台訂單頁的順豐卡片：建單、重新送出、取消、面單、手動查路由。
 */
final class OrderCard {

	public const NONCE_ACTION = 'moksafowo_sf_order';
	private const CAPABILITY  = 'edit_shop_orders';

	public static function init(): void {
		OrderInfoLayout::boot();
		add_filter( 'moksafowo_order_info_cards', [ __CLASS__, 'add_card' ], 20, 2 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	public static function ajax_create(): void {
		[ $order, $input ] = self::guard();
		self::respond( Shipment::create( $order, $input ) );
	}

	public static function ajax_cancel(): void {
		[ $order ] = self::guard();
		self::respond( Shipment::cancel( $order ) );
	}

	public static function ajax_label(): void {
		[ $order ] = self::guard();
		$r         = Shipment::label( $order );
		if ( ! $r['ok'] ) {
			wp_send_json_error( [ 'message' => $r['message'] ] );
		}
		wp_send_json_success(
			[
				'pdf' => base64_encode( (string) $r['pdf'] ),
			]
		);
	}

	/** 手動查路由（GTS_QUERY_TRACK，要收件人手機末 4 碼；正式環境要先向順豐申請開通）。 */
	public static function ajax_refresh(): void {
		[ $order ] = self::guard();
		if ( ! Shipment::has_active( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'This order has no active SF Express waybill.', 'moksa-for-woocommerce' ) ] );
		}
		$phone = Payloads::digits( (string) ( method_exists( $order, 'get_shipping_phone' ) && '' !== $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone() ) );
		if ( strlen( $phone ) < 4 ) {
			wp_send_json_error( [ 'message' => __( 'The recipient phone is needed to look up the route.', 'moksa-for-woocommerce' ) ] );
		}
		$waybill = (string) $order->get_meta( Keys::SF_WAYBILL );
		$r       = Config::client()->dispatch(
			'GTS_QUERY_TRACK',
			[
				'billNoType'      => '1',
				'sfWaybillNoList' => [ $waybill ],
				'phoneNo'         => substr( $phone, -4 ),
			]
		);
		if ( ! $r->is_ok() ) {
			wp_send_json_error( [ 'message' => __( 'SF Express did not return the route. Route look-up must be enabled for your application on the Open Platform; until then the status arrives through pushes.', 'moksa-for-woocommerce' ) ] );
		}
		$events = [];
		foreach ( is_array( $r->data ) ? $r->data : [] as $row ) {
			foreach ( is_array( $row['trackDetailItems'] ?? null ) ? $row['trackDetailItems'] : [] as $item ) {
				if ( is_array( $item ) && '' === (string) ( $item['sfWaybillNo'] ?? '' ) ) {
					$item['sfWaybillNo'] = $waybill;
				}
				$e = Routes::normalize( $item );
				if ( null !== $e && $e['waybill'] === $waybill ) {
					// 查詢的結果沒有推送的唯一編號，用時間去重。
					$e['id']  = '';
					$events[] = $e;
				}
			}
		}
		$changed = Routes::apply( $order, $events );
		wp_send_json_success(
			[
				'message' => $changed
					? __( 'The delivery status has been updated.', 'moksa-for-woocommerce' )
					: __( 'No new delivery status yet.', 'moksa-for-woocommerce' ),
			]
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $cards 卡片。
	 * @return array<int,array<string,mixed>>
	 */
	public static function add_card( array $cards, \WC_Order $order ): array {
		$s = Shipment::read( $order );
		if ( '' === $s['status'] && [] === $s['history'] && ! self::uses_sf( $order ) ) {
			return $cards;
		}
		$active  = Shipment::has_active( $order );
		$pending = Shipment::is_pending( $order );

		ob_start();
		?>
		<div class="moksafowo-sf-card" data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>">
			<?php if ( ! Config::is_production() ) : ?>
				<p style="margin:0 0 6px;color:#b45309;font-size:11px;"><?php esc_html_e( 'Test environment', 'moksa-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<?php if ( $active ) : ?>
				<p style="margin:0 0 6px;font-family:monospace;font-weight:600;font-size:14px;"><?php echo esc_html( $s['waybill'] ); ?></p>
				<?php
				$rows = [
					__( 'Created', 'moksa-for-woocommerce' )   => self::local_time( $s['created_at'] ),
					__( 'Reference', 'moksa-for-woocommerce' ) => $s['order_no'],
					__( 'Cash on delivery', 'moksa-for-woocommerce' ) => $s['cod'] > 0 ? (string) $s['cod'] : '',
					__( 'Insured value', 'moksa-for-woocommerce' ) => $s['insured'] > 0 ? (string) $s['insured'] : '',
				];
				foreach ( $rows as $label => $value ) :
					if ( '' === $value ) {
						continue;
					}
					?>
					<p style="margin:.2em 0;font-size:12px;display:flex;gap:8px;"><strong style="min-width:6em;"><?php echo esc_html( $label ); ?></strong><span><?php echo esc_html( $value ); ?></span></p>
				<?php endforeach; ?>
				<div style="margin-top:8px;padding:8px 10px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;font-size:12px;">
					<strong><?php esc_html_e( 'Delivery status:', 'moksa-for-woocommerce' ); ?></strong>
					<?php echo esc_html( self::tracking_text( $s['tracking'] ) ); ?>
				</div>
				<p style="margin:8px 0 0;display:flex;gap:6px;flex-wrap:wrap;">
					<button type="button" class="button moksafowo-sf-label"><?php esc_html_e( 'Print label', 'moksa-for-woocommerce' ); ?></button>
					<button type="button" class="button moksafowo-sf-refresh"><?php esc_html_e( 'Check delivery status now', 'moksa-for-woocommerce' ); ?></button>
					<button type="button" class="button button-link-delete moksafowo-sf-cancel"><?php esc_html_e( 'Cancel waybill', 'moksa-for-woocommerce' ); ?></button>
				</p>
			<?php elseif ( $pending ) : ?>
				<div style="padding:8px 10px;background:#fff8e5;border:1px solid #f0c33c;border-radius:4px;font-size:12px;">
					<strong><?php esc_html_e( 'Waiting for confirmation', 'moksa-for-woocommerce' ); ?></strong>
					<p style="margin:4px 0;">
						<?php
						/* translators: %s: reference sent to SF Express */
						echo esc_html( sprintf( __( 'SF Express did not confirm reference %s. Send it again: if SF Express already has it, the existing waybill is linked instead of creating a second one.', 'moksa-for-woocommerce' ), $s['order_no'] ) );
						?>
					</p>
				</div>
				<p style="margin:8px 0 0;display:flex;gap:6px;flex-wrap:wrap;">
					<button type="button" class="button button-primary moksafowo-sf-create"><?php esc_html_e( 'Send again', 'moksa-for-woocommerce' ); ?></button>
					<button type="button" class="button button-link-delete moksafowo-sf-cancel"><?php esc_html_e( 'Cancel request', 'moksa-for-woocommerce' ); ?></button>
				</p>
			<?php else : ?>
				<?php if ( Shipment::STATUS_VOIDED === $s['status'] ) : ?>
					<p style="margin:0 0 6px;color:#64748b;"><?php esc_html_e( 'The SF Express waybill of this order has been cancelled.', 'moksa-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<div class="moksafowo-sf-form" style="display:grid;grid-template-columns:auto 1fr;gap:6px 8px;align-items:center;font-size:12px;">
					<label><?php esc_html_e( 'Cash on delivery', 'moksa-for-woocommerce' ); ?></label>
					<input type="number" name="cod" min="0" step="1" value="<?php echo esc_attr( (string) Shipment::default_cod( $order ) ); ?>" style="width:8em;">
					<label><?php esc_html_e( 'Insured value', 'moksa-for-woocommerce' ); ?></label>
					<input type="number" name="insured" min="0" step="1" value="0" style="width:8em;">
					<label><?php esc_html_e( 'Note', 'moksa-for-woocommerce' ); ?></label>
					<input type="text" name="remark" maxlength="100">
				</div>
				<?php $cod_error = PackageShare::for_provider( $order, Home::ID )['error'] ?? ''; ?>
				<?php if ( '' !== $cod_error ) : ?>
					<p style="margin:6px 0 0;color:#b32d2e;font-size:12px;"><?php echo esc_html( $cod_error ); ?></p>
				<?php endif; ?>
				<p style="margin:8px 0 0;"><button type="button" class="button button-primary moksafowo-sf-create"><?php esc_html_e( 'Create waybill', 'moksa-for-woocommerce' ); ?></button></p>
				<p style="margin:4px 0 0;color:#64748b;font-size:12px;"><?php esc_html_e( 'One waybill carries one parcel. Leave cash on delivery at 0 when the order is already paid.', 'moksa-for-woocommerce' ); ?></p>
			<?php endif; ?>

			<?php if ( [] !== $s['history'] ) : ?>
				<details style="margin-top:8px;font-size:12px;">
					<summary style="cursor:pointer;"><?php esc_html_e( 'Cancelled waybills', 'moksa-for-woocommerce' ); ?></summary>
					<ul style="margin:6px 0 0 16px;list-style:disc;">
						<?php foreach ( array_reverse( $s['history'] ) as $h ) : ?>
							<li>
								<span style="font-family:monospace;"><?php echo esc_html( '' !== (string) ( $h['waybill'] ?? '' ) ? (string) $h['waybill'] : (string) ( $h['order_no'] ?? '' ) ); ?></span>
								— <?php echo esc_html( self::local_time( (string) ( $h['voided_at'] ?? '' ) ) ); ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
		</div>
		<?php
		$cards[] = [
			'slot'  => 'shipping',
			'title' => __( 'SF Express', 'moksa-for-woocommerce' ),
			'html'  => (string) ob_get_clean(),
		];
		return $cards;
	}

	/**
	 * @param array<string,mixed>|null $tracking Shipment::read() 的 tracking。
	 */
	public static function tracking_text( ?array $tracking ): string {
		if ( null === $tracking || '' === (string) ( $tracking['status'] ?? '' ) ) {
			return __( 'No update yet', 'moksa-for-woocommerce' );
		}
		$labels = [
			RouteCodes::PICKED_UP        => __( 'Picked up', 'moksa-for-woocommerce' ),
			RouteCodes::IN_TRANSIT       => __( 'In transit', 'moksa-for-woocommerce' ),
			RouteCodes::OUT_FOR_DELIVERY => __( 'Out for delivery', 'moksa-for-woocommerce' ),
			RouteCodes::DELIVERED        => __( 'Delivered', 'moksa-for-woocommerce' ),
			RouteCodes::EXCEPTION        => __( 'Delivery exception', 'moksa-for-woocommerce' ),
			RouteCodes::RETURNING        => __( 'Returning to sender', 'moksa-for-woocommerce' ),
		];
		$text   = (string) ( $tracking['text'] ?? '' );
		$label  = $labels[ (string) $tracking['status'] ] ?? '';
		$out    = '' !== $label && '' !== $text ? $label . ' — ' . $text : ( '' !== $text ? $text : $label );
		$time   = (int) ( $tracking['time'] ?? 0 );
		return $time > 0 ? $out . ' (' . wp_date( 'Y-m-d H:i', $time ) . ')' : $out;
	}

	private static function local_time( string $iso ): string {
		$ts = '' !== $iso ? strtotime( $iso ) : false;
		return false === $ts ? '' : (string) wp_date( 'Y-m-d H:i', $ts );
	}

	private static function uses_sf( \WC_Order $order ): bool {
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( Home::ID === $item->get_method_id() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * nonce、權限、訂單都對才往下；同一張訂單同時只處理一個動作，鎖住後重新讀訂單。表單欄位也在這裡讀。
	 *
	 * @return array{0:\WC_Order,1:array{cod:int,insured:int,remark:string}}
	 */
	private static function guard(): array {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ] );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( [ 'message' => __( 'Order not found.', 'moksa-for-woocommerce' ) ] );
		}
		$name = Routes::LOCK_PREFIX . $order->get_id();
		if ( ! Lock::acquire( $name, Routes::LOCK_SECONDS ) ) {
			wp_send_json_error( [ 'message' => __( 'This order is being processed in another window. Please wait a moment and reload the page.', 'moksa-for-woocommerce' ) ] );
		}
		register_shutdown_function( [ Lock::class, 'release' ], $name );
		$fresh = Routes::reload( $order );
		$input = [
			'cod'     => isset( $_POST['cod'] ) ? absint( wp_unslash( $_POST['cod'] ) ) : 0,
			'insured' => isset( $_POST['insured'] ) ? absint( wp_unslash( $_POST['insured'] ) ) : 0,
			'remark'  => isset( $_POST['remark'] ) ? Payloads::clip( sanitize_text_field( wp_unslash( $_POST['remark'] ) ), 100 ) : '',
		];
		return [ $fresh, $input ];
	}

	/**
	 * @param array{ok:bool,message:string} $r 結果。
	 */
	private static function respond( array $r ): void {
		if ( $r['ok'] ) {
			wp_send_json_success( [ 'message' => $r['message'] ] );
		}
		wp_send_json_error( [ 'message' => $r['message'] ] );
	}

	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'shop_order', 'woocommerce_page_wc-orders' ], true ) ) {
			return;
		}
		wp_register_script( 'moksafowo-sf-admin', false, [ 'jquery' ], MOKSAFOWO_VERSION, true );
		wp_enqueue_script( 'moksafowo-sf-admin' );
		$strings = [
			'network'   => __( 'The request failed. Please try again.', 'moksa-for-woocommerce' ),
			'cancelAsk' => __( 'Cancel this SF Express waybill? Do not hand the parcel to the courier afterwards.', 'moksa-for-woocommerce' ),
			'popup'     => __( 'Allow pop-ups for this site to open the label.', 'moksa-for-woocommerce' ),
		];
		wp_add_inline_script( 'moksafowo-sf-admin', 'var MKSF=' . wp_json_encode( $strings ) . ';' . self::inline_js() );
	}

	private static function inline_js(): string {
		return <<<'JS'
(function($){
  function base($wrap, action){
    return { action: action, order_id: $wrap.data('order-id'), _wpnonce: $wrap.data('nonce') };
  }
  function send($btn, data){
    $btn.prop('disabled', true);
    $.post(ajaxurl, data).done(function(resp){
      var msg = resp && resp.data && resp.data.message;
      if (msg) { window.alert(msg); }
      if (resp && resp.success) { window.location.reload(); return; }
      $btn.prop('disabled', false);
    }).fail(function(){
      window.alert(MKSF.network);
      $btn.prop('disabled', false);
    });
  }
  $(document).on('click', '.moksafowo-sf-card .moksafowo-sf-create', function(e){
    e.preventDefault();
    var $btn = $(this), $wrap = $btn.closest('.moksafowo-sf-card'), $f = $wrap.find('.moksafowo-sf-form');
    var data = base($wrap, 'moksafowo_sf_create');
    data.cod = $f.find('[name=cod]').val() || 0;
    data.insured = $f.find('[name=insured]').val() || 0;
    data.remark = $f.find('[name=remark]').val() || '';
    send($btn, data);
  });
  $(document).on('click', '.moksafowo-sf-card .moksafowo-sf-cancel', function(e){
    e.preventDefault();
    if (!window.confirm(MKSF.cancelAsk)) { return; }
    var $btn = $(this);
    send($btn, base($btn.closest('.moksafowo-sf-card'), 'moksafowo_sf_cancel'));
  });
  $(document).on('click', '.moksafowo-sf-card .moksafowo-sf-refresh', function(e){
    e.preventDefault();
    var $btn = $(this);
    send($btn, base($btn.closest('.moksafowo-sf-card'), 'moksafowo_sf_refresh'));
  });
  $(document).on('click', '.moksafowo-sf-card .moksafowo-sf-label', function(e){
    e.preventDefault();
    var $btn = $(this), $wrap = $btn.closest('.moksafowo-sf-card');
    var win = window.open('', '_blank');
    if (!win) { window.alert(MKSF.popup); return; }
    $btn.prop('disabled', true);
    $.post(ajaxurl, base($wrap, 'moksafowo_sf_label')).done(function(resp){
      $btn.prop('disabled', false);
      if (!resp || !resp.success || !resp.data || !resp.data.pdf) {
        win.close();
        window.alert((resp && resp.data && resp.data.message) || MKSF.network);
        return;
      }
      var bin = atob(resp.data.pdf), bytes = new Uint8Array(bin.length);
      for (var i = 0; i < bin.length; i++) { bytes[i] = bin.charCodeAt(i); }
      win.location.href = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
    }).fail(function(){
      $btn.prop('disabled', false);
      win.close();
      window.alert(MKSF.network);
    });
  });
})(jQuery);
JS;
	}

	private function __construct() {}
}
