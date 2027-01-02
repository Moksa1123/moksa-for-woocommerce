<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Admin;

use Moksafowo\Modules\Ktj\Local\Actions;
use Moksafowo\Modules\Ktj\Local\Waybill;
use Moksafowo\Modules\Ktj\Methods\Home;
use Moksafowo\Modules\Ktj\Module;
use Moksafowo\Modules\Ktj\Shipment;
use Moksafowo\Order\Meta\Keys;
use Moksafowo\Modules\Ktj\Support\Bln;
use Moksafowo\Modules\Ktj\Support\View;
use Moksafowo\Modules\Ktj\Tracking\Tracker;
use Moksafowo\Modules\Shared\Admin\OrderInfoLayout;

defined( 'ABSPATH' ) || exit;

/**
 * 後台訂單頁的嘉里大榮卡片：單號、溫層、開單資料、最新貨況、作廢紀錄，加「重新查詢貨況」。
 */
final class OrderCard {

	private const NONCE_ACTION = 'moksafowo_ktj_refresh';
	private const CAPABILITY   = 'edit_shop_orders';

	public static function init(): void {
		OrderInfoLayout::boot();
		add_filter( 'moksafowo_order_info_cards', [ __CLASS__, 'add_card' ], 20, 2 );
		add_action( 'wp_ajax_moksafowo_ktj_refresh', [ __CLASS__, 'ajax_refresh' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	public static function ajax_refresh(): void {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ] );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || ! Shipment::has_active( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'This order has no active Kerry TJ waybill.', 'moksa-for-woocommerce' ) ] );
		}
		$stats = Tracker::refresh( [ $order->get_id() ] );
		if ( $stats['errors'] > 0 ) {
			wp_send_json_error( [ 'message' => __( 'Kerry TJ could not be reached, or the API account is wrong. Please check the settings and try again later.', 'moksa-for-woocommerce' ) ] );
		}
		wp_send_json_success(
			[
				'message' => $stats['changed'] > 0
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
		$s     = Shipment::read( $order );
		$local = Module::MODE_LOCAL === Module::mode();
		if ( '' === $s['status'] && [] === $s['history'] && ! ( $local && self::uses_ktj( $order ) ) ) {
			return $cards;
		}
		$active       = Shipment::STATUS_CREATED === $s['status'] && '' !== $s['bln'];
		$local_active = $active && Actions::is_local_active( $order );

		ob_start();
		?>
		<div class="moksafowo-ktj-card" data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>" data-local-nonce="<?php echo esc_attr( wp_create_nonce( Actions::NONCE_ACTION ) ); ?>">
			<?php if ( $active ) : ?>
				<p style="margin:0 0 6px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
					<span style="font-family:monospace;font-weight:600;font-size:14px;"><?php echo esc_html( $s['bln'] ); ?></span>
					<span style="background:#e5e7eb;color:#374151;padding:1px 8px;border-radius:3px;font-size:11px;"><?php echo esc_html( Bln::temperature_label( $s['temperature'] ) ); ?></span>
					<?php if ( Shipment::SOURCE_EXTERNAL === $s['source'] ) : ?>
						<span style="color:#64748b;font-size:11px;"><?php esc_html_e( 'Created by an external system', 'moksa-for-woocommerce' ); ?></span>
					<?php endif; ?>
				</p>
				<?php
				$rows = [
					__( 'Created', 'moksa-for-woocommerce' )         => View::local_time( $s['created_at'] ),
					__( 'Ship date', 'moksa-for-woocommerce' )       => View::ship_date( $s['ship_date'] ),
					__( 'Dispatch reference', 'moksa-for-woocommerce' ) => $s['con'],
					__( 'Pieces', 'moksa-for-woocommerce' )          => null === $s['pieces'] ? '' : (string) $s['pieces'],
				];
				foreach ( $rows as $label => $value ) :
					if ( '' === $value ) {
						continue;
					}
					?>
					<p style="margin:.2em 0;font-size:12px;display:flex;gap:8px;"><strong style="min-width:5em;"><?php echo esc_html( $label ); ?></strong><span><?php echo esc_html( $value ); ?></span></p>
				<?php endforeach; ?>

				<div style="margin-top:8px;padding:8px 10px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;font-size:12px;">
					<strong><?php esc_html_e( 'Delivery status:', 'moksa-for-woocommerce' ); ?></strong>
					<?php echo esc_html( View::tracking_text( $s['tracking'] ) ); ?>
				</div>
				<p style="margin:8px 0 0;display:flex;gap:6px;flex-wrap:wrap;">
					<button type="button" class="button moksafowo-ktj-refresh"><?php esc_html_e( 'Check delivery status now', 'moksa-for-woocommerce' ); ?></button>
					<?php if ( $local_active ) : ?>
						<button type="button" class="button moksafowo-ktj-label" data-size="10x10"><?php esc_html_e( 'Label 10x10', 'moksa-for-woocommerce' ); ?></button>
						<button type="button" class="button moksafowo-ktj-label" data-size="a4"><?php esc_html_e( 'Label A4', 'moksa-for-woocommerce' ); ?></button>
					<?php endif; ?>
				</p>
				<?php if ( $local_active ) : ?>
					<details style="margin-top:8px;font-size:12px;">
						<summary style="cursor:pointer;"><?php esc_html_e( 'Change or void this waybill', 'moksa-for-woocommerce' ); ?></summary>
						<?php self::form( $order, $s ); ?>
						<p style="margin:6px 0 0;display:flex;gap:6px;flex-wrap:wrap;">
							<button type="button" class="button moksafowo-ktj-update"><?php esc_html_e( 'Update waybill with current order details', 'moksa-for-woocommerce' ); ?></button>
							<?php if ( ! Actions::picked_up( $order ) ) : ?>
								<button type="button" class="button button-link-delete moksafowo-ktj-void"><?php esc_html_e( 'Void waybill', 'moksa-for-woocommerce' ); ?></button>
							<?php endif; ?>
						</p>
						<p style="margin:4px 0 0;color:#64748b;"><?php esc_html_e( 'Changes are only accepted before the driver picks the parcel up.', 'moksa-for-woocommerce' ); ?></p>
					</details>
				<?php endif; ?>
				<?php if ( $local && ! Bln::is_cold( $s['temperature'] ) ) : ?>
					<details style="margin-top:8px;font-size:12px;">
						<summary style="cursor:pointer;"><?php esc_html_e( 'Request a return pickup', 'moksa-for-woocommerce' ); ?></summary>
						<div class="moksafowo-ktj-return-form" style="display:grid;grid-template-columns:auto 1fr;gap:6px 8px;align-items:center;margin-top:6px;">
							<label><?php esc_html_e( 'Pieces', 'moksa-for-woocommerce' ); ?></label>
							<input type="number" name="return_pieces" min="1" max="999" step="1" value="<?php echo esc_attr( null === $s['pieces'] ? '1' : (string) $s['pieces'] ); ?>" style="width:6em;">
							<label><?php esc_html_e( 'Note', 'moksa-for-woocommerce' ); ?></label>
							<input type="text" name="return_remark" maxlength="<?php echo esc_attr( (string) Waybill::PICKUP_REMARK_MAX ); ?>">
						</div>
						<p style="margin:6px 0 0;"><button type="button" class="button moksafowo-ktj-return"><?php esc_html_e( 'Request return pickup', 'moksa-for-woocommerce' ); ?></button></p>
						<p style="margin:4px 0 0;color:#64748b;"><?php esc_html_e( 'The driver collects the parcel from the shipping address and brings it back to the sender address. Uses the next ambient number in your range; requests after 12:00 are dispatched the next day.', 'moksa-for-woocommerce' ); ?></p>
					</details>
				<?php endif; ?>
			<?php elseif ( $local ) : ?>
				<?php if ( '' !== $s['status'] ) : ?>
					<p style="margin:0 0 6px;color:#64748b;"><?php esc_html_e( 'The Kerry TJ waybill of this order has been voided.', 'moksa-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php self::form( $order, $s ); ?>
				<p style="margin:8px 0 0;">
					<button type="button" class="button button-primary moksafowo-ktj-create"><?php esc_html_e( 'Create waybill', 'moksa-for-woocommerce' ); ?></button>
				</p>
			<?php else : ?>
				<p style="margin:0;color:#64748b;"><?php esc_html_e( 'The Kerry TJ waybill of this order has been voided.', 'moksa-for-woocommerce' ); ?></p>
			<?php endif; ?>

			<?php
			$waiting = $local ? array_filter( Actions::uncertain( $order ), static fn( array $u ): bool => 'return' === $u['kind'] || ! $active ) : [];
			if ( [] !== $waiting ) :
				?>
				<div style="margin-top:8px;padding:8px 10px;background:#fff8e5;border:1px solid #f0c33c;border-radius:4px;font-size:12px;">
					<strong><?php esc_html_e( 'Waiting for confirmation', 'moksa-for-woocommerce' ); ?></strong>
					<p style="margin:4px 0;"><?php esc_html_e( 'Kerry TJ did not answer when these were sent. If you find the number in the Kerry TJ system, register it here instead of creating a new one.', 'moksa-for-woocommerce' ); ?></p>
					<?php foreach ( array_reverse( $waiting ) as $u ) : ?>
						<p style="margin:4px 0 0;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
							<span style="font-family:monospace;"><?php echo esc_html( $u['bln'] ); ?></span>
							<span><?php echo esc_html( 'return' === $u['kind'] ? __( 'Return pickup', 'moksa-for-woocommerce' ) : __( 'Waybill', 'moksa-for-woocommerce' ) ); ?></span>
							<span style="color:#64748b;"><?php echo esc_html( View::local_time( $u['at'] ) ); ?></span>
							<button type="button" class="button button-small moksafowo-ktj-register" data-bln="<?php echo esc_attr( $u['bln'] ); ?>"><?php esc_html_e( 'Register to this order', 'moksa-for-woocommerce' ); ?></button>
						</p>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php
			$returns = $order->get_meta( Keys::KTJ_RETURNS );
			if ( is_array( $returns ) && [] !== $returns ) :
				?>
				<div style="margin-top:8px;font-size:12px;">
					<strong><?php esc_html_e( 'Return pickups', 'moksa-for-woocommerce' ); ?></strong>
					<ul style="margin:4px 0 0 16px;list-style:disc;">
						<?php foreach ( array_reverse( $returns ) as $r ) : ?>
							<li>
								<span style="font-family:monospace;"><?php echo esc_html( (string) ( $r['bln'] ?? '' ) ); ?></span>
								— <?php echo esc_html( View::local_time( (string) ( $r['requested_at'] ?? '' ) ) ); ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php if ( [] !== $s['history'] ) : ?>
				<details style="margin-top:8px;font-size:12px;">
					<summary style="cursor:pointer;"><?php esc_html_e( 'Voided waybills', 'moksa-for-woocommerce' ); ?></summary>
					<ul style="margin:6px 0 0 16px;list-style:disc;">
						<?php foreach ( array_reverse( $s['history'] ) as $h ) : ?>
							<li>
								<span style="font-family:monospace;"><?php echo esc_html( (string) ( $h['bln'] ?? '' ) ); ?></span>
								<?php echo esc_html( Bln::temperature_label( (string) ( $h['temperature'] ?? '' ) ) ); ?>
								— <?php echo esc_html( View::local_time( (string) ( $h['voided_at'] ?? '' ) ) ); ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
		</div>
		<?php
		$cards[] = [
			'slot'  => 'shipping',
			'title' => __( 'Kerry TJ Logistics', 'moksa-for-woocommerce' ),
			'html'  => (string) ob_get_clean(),
		];
		return $cards;
	}

	/** 訂單選的是嘉里大榮宅配。 */
	private static function uses_ktj( \WC_Order $order ): bool {
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( Home::ID === $item->get_method_id() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 開單／修改表單：溫層、件數、出貨日、備註。
	 *
	 * @param \WC_Order           $order 訂單。
	 * @param array<string,mixed> $s     Shipment::read() 的結果。
	 */
	private static function form( \WC_Order $order, array $s ): void {
		$active  = Shipment::STATUS_CREATED === $s['status'] && '' !== $s['bln'];
		$temp    = $active ? (string) $s['temperature'] : Waybill::default_temperature( $order );
		$pieces  = null === $s['pieces'] ? 1 : (int) $s['pieces'];
		$payload = $order->get_meta( Keys::KTJ_PAYLOAD );
		$remark  = $active && is_array( $payload ) ? (string) ( $payload['Remark'] ?? '' ) : Waybill::default_remark( $order );
		$date    = $active && '' !== (string) $s['ship_date'] ? (string) $s['ship_date'] : wp_date( 'Ymd' );
		$date    = substr( $date, 0, 4 ) . '-' . substr( $date, 4, 2 ) . '-' . substr( $date, 6, 2 );
		$cod     = Waybill::cod_amount( $order );
		$error   = Waybill::cod_error( $order );
		?>
		<div class="moksafowo-ktj-form" style="display:grid;grid-template-columns:auto 1fr;gap:6px 8px;align-items:center;margin-top:6px;font-size:12px;">
			<label><?php esc_html_e( 'Temperature', 'moksa-for-woocommerce' ); ?></label>
			<select name="temperature" <?php disabled( $active ); ?>>
				<?php if ( '' === $temp ) : ?>
					<option value=""><?php esc_html_e( 'Choose a temperature', 'moksa-for-woocommerce' ); ?></option>
				<?php endif; ?>
				<?php foreach ( Bln::temperatures() as $t ) : ?>
					<option value="<?php echo esc_attr( $t ); ?>" <?php selected( $temp, $t ); ?>><?php echo esc_html( Bln::temperature_label( $t ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<label><?php esc_html_e( 'Pieces', 'moksa-for-woocommerce' ); ?></label>
			<input type="number" name="pieces" min="1" max="999" step="1" value="<?php echo esc_attr( (string) $pieces ); ?>" style="width:6em;">
			<label><?php esc_html_e( 'Ship date', 'moksa-for-woocommerce' ); ?></label>
			<input type="date" name="ship_date" value="<?php echo esc_attr( $date ); ?>">
			<label><?php esc_html_e( 'Note on the label', 'moksa-for-woocommerce' ); ?></label>
			<input type="text" name="remark" value="<?php echo esc_attr( $remark ); ?>" data-max="<?php echo esc_attr( (string) Waybill::REMARK_MAX ); ?>">
		</div>
		<?php if ( '' !== $error ) : ?>
			<p style="margin:6px 0 0;color:#b32d2e;font-size:12px;"><?php echo esc_html( $error ); ?></p>
		<?php endif; ?>
		<?php if ( $cod > 0 ) : ?>
			<p style="margin:6px 0 0;font-size:12px;">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: amount */
						__( 'Kerry TJ collects %s on delivery (pay on delivery).', 'moksa-for-woocommerce' ),
						wp_strip_all_tags( wc_price( $cod, [ 'decimals' => 0 ] ) )
					)
				);
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'shop_order', 'woocommerce_page_wc-orders' ], true ) ) {
			return;
		}
		wp_register_script( 'moksafowo-ktj-admin', false, [ 'jquery' ], MOKSAFOWO_VERSION, true );
		wp_enqueue_script( 'moksafowo-ktj-admin' );
		$strings = [
			'network'     => __( 'The request failed. Please try again.', 'moksa-for-woocommerce' ),
			'voidAsk'     => __( 'Void this waybill? Kerry TJ has no void API: do not hand the parcel to the driver, and throw away its label. The number will not be used again.', 'moksa-for-woocommerce' ),
			'remarkLong'  => __( 'The label can only print about 20 characters of the note. Please shorten it.', 'moksa-for-woocommerce' ),
			'popup'       => __( 'Allow pop-ups for this site to open the label.', 'moksa-for-woocommerce' ),
			'returnAsk'   => __( 'Ask Kerry TJ to pick this parcel up from the customer and bring it back? This uses one number from your ambient range.', 'moksa-for-woocommerce' ),
			'registerAsk' => __( 'Register this number to the order? Only do this after you have found it in the Kerry TJ system.', 'moksa-for-woocommerce' ),
		];
		wp_add_inline_script( 'moksafowo-ktj-admin', 'var MKKTJ=' . wp_json_encode( $strings ) . ';' . self::inline_js() );
	}

	private static function inline_js(): string {
		return <<<'JS'
(function($){
  $(document).on('click', '.moksafowo-ktj-card .moksafowo-ktj-refresh', function(e){
    e.preventDefault();
    var $btn = $(this), $wrap = $btn.closest('.moksafowo-ktj-card');
    $btn.prop('disabled', true);
    $.post(ajaxurl, {
      action: 'moksafowo_ktj_refresh',
      order_id: $wrap.data('order-id'),
      _wpnonce: $wrap.data('nonce')
    }).done(function(resp){
      var msg = resp && resp.data && resp.data.message;
      if (msg) { window.alert(msg); }
      if (resp && resp.success) { window.location.reload(); return; }
      $btn.prop('disabled', false);
    }).fail(function(){
      window.alert(MKKTJ.network);
      $btn.prop('disabled', false);
    });
  });

  function formData($wrap, action){
    var $f = $wrap.find('.moksafowo-ktj-form').last();
    return {
      action: action,
      order_id: $wrap.data('order-id'),
      _wpnonce: $wrap.data('local-nonce'),
      temperature: $f.find('[name=temperature]').val(),
      pieces: $f.find('[name=pieces]').val(),
      ship_date: $f.find('[name=ship_date]').val(),
      remark: $f.find('[name=remark]').val()
    };
  }

  function send($btn, data){
    $btn.prop('disabled', true);
    $.post(ajaxurl, data).done(function(resp){
      var d = resp && resp.data, msg = d && d.message;
      if (d && d.warnings && d.warnings.length) { msg = (msg ? msg + '\n' : '') + d.warnings.join('\n'); }
      if (msg) { window.alert(msg); }
      if (resp && resp.success) { window.location.reload(); return; }
      $btn.prop('disabled', false);
    }).fail(function(){
      window.alert(MKKTJ.network);
      $btn.prop('disabled', false);
    });
  }

  $(document).on('click', '.moksafowo-ktj-card .moksafowo-ktj-create, .moksafowo-ktj-card .moksafowo-ktj-update', function(e){
    e.preventDefault();
    var $btn = $(this), $wrap = $btn.closest('.moksafowo-ktj-card');
    var data = formData($wrap, $btn.hasClass('moksafowo-ktj-create') ? 'moksafowo_ktj_create' : 'moksafowo_ktj_update');
    var max = parseInt($wrap.find('[name=remark]').last().data('max'), 10) || 20;
    if (data.remark && Array.from(data.remark).length > max) { window.alert(MKKTJ.remarkLong); return; }
    send($btn, data);
  });

  $(document).on('click', '.moksafowo-ktj-card .moksafowo-ktj-void', function(e){
    e.preventDefault();
    if (!window.confirm(MKKTJ.voidAsk)) { return; }
    var $btn = $(this), $wrap = $btn.closest('.moksafowo-ktj-card');
    send($btn, { action: 'moksafowo_ktj_void', order_id: $wrap.data('order-id'), _wpnonce: $wrap.data('local-nonce') });
  });

  $(document).on('click', '.moksafowo-ktj-card .moksafowo-ktj-return', function(e){
    e.preventDefault();
    if (!window.confirm(MKKTJ.returnAsk)) { return; }
    var $btn = $(this), $wrap = $btn.closest('.moksafowo-ktj-card'), $f = $wrap.find('.moksafowo-ktj-return-form');
    send($btn, {
      action: 'moksafowo_ktj_return',
      order_id: $wrap.data('order-id'),
      _wpnonce: $wrap.data('local-nonce'),
      pieces: $f.find('[name=return_pieces]').val(),
      remark: $f.find('[name=return_remark]').val()
    });
  });

  $(document).on('click', '.moksafowo-ktj-card .moksafowo-ktj-register', function(e){
    e.preventDefault();
    if (!window.confirm(MKKTJ.registerAsk)) { return; }
    var $btn = $(this), $wrap = $btn.closest('.moksafowo-ktj-card');
    send($btn, { action: 'moksafowo_ktj_register', order_id: $wrap.data('order-id'), _wpnonce: $wrap.data('local-nonce'), bln: String($btn.data('bln')) });
  });

  $(document).on('click', '.moksafowo-ktj-card .moksafowo-ktj-label', function(e){
    e.preventDefault();
    var $btn = $(this), $wrap = $btn.closest('.moksafowo-ktj-card');
    var win = window.open('', '_blank');
    if (!win) { window.alert(MKKTJ.popup); return; }
    $btn.prop('disabled', true);
    $.post(ajaxurl, {
      action: 'moksafowo_ktj_label',
      order_ids: String($wrap.data('order-id')),
      size: $btn.data('size'),
      _wpnonce: $wrap.data('local-nonce')
    }).done(function(resp){
      $btn.prop('disabled', false);
      if (!resp || !resp.success || !resp.data || !resp.data.pdf) {
        win.close();
        window.alert((resp && resp.data && resp.data.message) || MKKTJ.network);
        return;
      }
      var bin = atob(resp.data.pdf), bytes = new Uint8Array(bin.length);
      for (var i = 0; i < bin.length; i++) { bytes[i] = bin.charCodeAt(i); }
      win.location.href = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
    }).fail(function(){
      $btn.prop('disabled', false);
      win.close();
      window.alert(MKKTJ.network);
    });
  });
})(jQuery);
JS;
	}

	private function __construct() {}
}
