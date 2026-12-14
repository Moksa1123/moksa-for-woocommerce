<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Admin;

use Moksafowo\Modules\Ktj\Local\Actions;
use Moksafowo\Modules\Ktj\Module;

defined( 'ABSPATH' ) || exit;

/**
 * 訂單列表的批次動作：一次印嘉里大榮 A4 標籤、10x10 標籤、託運明細表（本站開單才有）。
 *
 * 選好動作按「套用」時由瀏覽器呼叫 moksafowo_ktj_batch 取 PDF，不送出表單。
 */
final class BulkPrint {

	private const ACTIONS = [
		'moksafowo_ktj_print_a4'     => 'a4',
		'moksafowo_ktj_print_10x10'  => '10x10',
		'moksafowo_ktj_print_detail' => 'detail',
	];

	public static function init(): void {
		if ( Module::MODE_LOCAL !== Module::mode() ) {
			return;
		}
		foreach ( [ 'woocommerce_page_wc-orders', 'edit-shop_order' ] as $screen ) {
			add_filter( 'bulk_actions-' . $screen, [ __CLASS__, 'add_actions' ], 30 );
			add_filter( 'handle_bulk_actions-' . $screen, [ __CLASS__, 'passthrough' ], 10, 2 );
		}
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	/**
	 * @param array<string,string> $actions 批次動作。
	 * @return array<string,string>
	 */
	public static function add_actions( array $actions ): array {
		$actions['moksafowo_ktj_print_a4']     = __( 'Kerry TJ: print A4 labels', 'moksa-for-woocommerce' );
		$actions['moksafowo_ktj_print_10x10']  = __( 'Kerry TJ: print 10x10 labels', 'moksa-for-woocommerce' );
		$actions['moksafowo_ktj_print_detail'] = __( 'Kerry TJ: print shipment list', 'moksa-for-woocommerce' );
		return $actions;
	}

	/**
	 * 瀏覽器關掉 JavaScript 時表單會照常送出：什麼都不做，回到列表。
	 *
	 * @param mixed  $redirect 回到的網址。
	 * @param string $action   批次動作。
	 */
	public static function passthrough( $redirect, string $action ): string {
		return (string) $redirect;
	}

	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'woocommerce_page_wc-orders', 'edit-shop_order' ], true ) ) {
			return;
		}
		// HPOS 的列表與編輯頁共用同一個畫面 id；編輯頁沒有批次「套用」鈕，這段不會動作。
		wp_register_script( 'moksafowo-ktj-bulk', false, [ 'jquery' ], MOKSAFOWO_VERSION, true );
		wp_enqueue_script( 'moksafowo-ktj-bulk' );
		$data = [
			'nonce'   => wp_create_nonce( Actions::NONCE_ACTION ),
			'actions' => self::ACTIONS,
			'none'    => __( 'Select the orders to print first.', 'moksa-for-woocommerce' ),
			'popup'   => __( 'Allow pop-ups for this site to open the label.', 'moksa-for-woocommerce' ),
			'network' => __( 'The request failed. Please try again.', 'moksa-for-woocommerce' ),
			'wait'    => __( 'Getting the PDF from Kerry TJ…', 'moksa-for-woocommerce' ),
			'files'   => __( 'Kerry TJ PDFs', 'moksa-for-woocommerce' ),
			/* translators: %s: order numbers */
			'skipped' => __( 'Skipped (no active waybill created on this site): %s', 'moksa-for-woocommerce' ),
		];
		wp_add_inline_script( 'moksafowo-ktj-bulk', 'var MKKTJB=' . wp_json_encode( $data ) . ';' . self::inline_js() );
	}

	private static function inline_js(): string {
		return <<<'JS'
(function($){
  function toUrl(b64){
    var bin = atob(b64), bytes = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) { bytes[i] = bin.charCodeAt(i); }
    return URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
  }
  function write(win, title, files, skipped){
    var doc = win.document;
    doc.title = title;
    doc.body.textContent = '';
    doc.body.style.fontFamily = 'sans-serif';
    doc.body.style.padding = '24px';
    var h = doc.createElement('h2'); h.textContent = title; doc.body.appendChild(h);
    var ul = doc.createElement('ul');
    files.forEach(function(f){
      var li = doc.createElement('li'), a = doc.createElement('a');
      a.href = toUrl(f.pdf); a.target = '_blank'; a.download = f.filename; a.textContent = f.filename;
      li.appendChild(a); li.appendChild(doc.createTextNode(' (' + f.orders + ')'));
      ul.appendChild(li);
    });
    doc.body.appendChild(ul);
    if (skipped.length) {
      var p = doc.createElement('p'); p.textContent = MKKTJB.skipped.replace('%s', skipped.join(', ')); doc.body.appendChild(p);
    }
  }
  $(document).on('click', '#doaction, #doaction2', function(e){
    var $form = $(this).closest('form');
    var action = $form.find($(this).is('#doaction') ? 'select[name=action]' : 'select[name=action2]').val();
    var kind = MKKTJB.actions[action];
    if (!kind) { return; }
    e.preventDefault();
    var ids = $form.find('input[name="id[]"]:checked, input[name="post[]"]:checked').map(function(){ return this.value; }).get();
    if (!ids.length) { window.alert(MKKTJB.none); return; }
    var win = window.open('', '_blank');
    if (!win) { window.alert(MKKTJB.popup); return; }
    win.document.title = MKKTJB.wait;
    win.document.body.textContent = MKKTJB.wait;
    $.post(ajaxurl, { action: 'moksafowo_ktj_batch', kind: kind, order_ids: ids.join(','), _wpnonce: MKKTJB.nonce }).done(function(resp){
      var d = resp && resp.data;
      if (!resp || !resp.success || !d || !d.files || !d.files.length) {
        win.close();
        window.alert((d && d.message) || MKKTJB.network);
        return;
      }
      if (d.files.length === 1 && !d.skipped.length) { win.location.href = toUrl(d.files[0].pdf); return; }
      write(win, MKKTJB.files, d.files, d.skipped);
    }).fail(function(){
      win.close();
      window.alert(MKKTJB.network);
    });
  });
})(jQuery);
JS;
	}

	private function __construct() {}
}
