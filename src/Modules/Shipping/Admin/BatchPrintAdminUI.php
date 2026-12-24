<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Admin;

use Moksafowo\Order\Meta\Keys;
use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

final class BatchPrintAdminUI {

	private const NONCE_ACTION = 'moksafowo_shipping_batch_print';
	private const CAPABILITY   = 'edit_shop_orders';
	private const BULK_ACTION  = 'moksafowo_batchprint_labels';

	public static function init(): void {
		add_filter( 'manage_woocommerce_page_wc-orders_columns', [ __CLASS__, 'register_column' ] );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ __CLASS__, 'render_column' ], 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', [ __CLASS__, 'register_column' ] );
		add_action( 'manage_shop_order_posts_custom_column', [ __CLASS__, 'render_column_classic' ], 10, 2 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_columns_css' ] );
		add_action( 'wp_ajax_moksafowo_shipping_batch_print_output', [ __CLASS__, 'render_print_output' ] );

		if ( self::is_advanced() ) {
			add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
			add_action( 'admin_footer', [ __CLASS__, 'render_modal' ] );
			add_action( 'wp_ajax_moksafowo_shipping_batch_print_list', [ __CLASS__, 'ajax_list' ] );
			add_action( 'wp_ajax_moksafowo_shipping_batch_print_run', [ __CLASS__, 'ajax_run' ] );
		} else {
			add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ __CLASS__, 'register_bulk_actions' ] );
			add_filter( 'bulk_actions-edit-shop_order', [ __CLASS__, 'register_bulk_actions' ] );
			add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', [ __CLASS__, 'handle_bulk_action' ], 10, 3 );
			add_filter( 'handle_bulk_actions-edit-shop_order', [ __CLASS__, 'handle_bulk_action' ], 10, 3 );
			add_action( 'admin_notices', [ __CLASS__, 'bulk_notices' ] );
		}
	}

	public static function is_advanced(): bool {
		return 'yes' === get_option( 'moksafowo_shipping_bulk_print_mode_advanced', 'no' );
	}

	public static function admin_columns_css( string $hook = '' ): void {
		if ( ! self::is_orders_screen( $hook ) ) {
			return;
		}
		$css = '.wp-list-table .column-moksafowo_shipping_method{width:8em;white-space:nowrap;}'
			. '.wp-list-table .column-moksafowo_shipping_method .moksafowo-shipping-method{display:inline-block;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:middle;}'
			. '.wp-list-table .column-moksafowo_shipping_label_no{width:7em;white-space:nowrap;}'
			. '.wp-list-table .column-order_total{white-space:nowrap;}'
			. '.wp-list-table .column-wc_actions{white-space:nowrap;}';
		wp_register_style( 'moksafowo-shipping-cols', false, [], MOKSAFOWO_VERSION );
		wp_enqueue_style( 'moksafowo-shipping-cols' );
		wp_add_inline_style( 'moksafowo-shipping-cols', $css );
	}

	public static function register_column( array $cols ): array {
		$new = [];
		foreach ( $cols as $k => $v ) {
			$new[ $k ] = $v;
			if ( 'order_status' === $k ) {
				$new['moksafowo_shipping_method']   = __( 'Shipping method', 'moksa-for-woocommerce' );
				$new['moksafowo_shipping_label_no'] = __( 'Shipping ID', 'moksa-for-woocommerce' );
			}
		}
		if ( ! isset( $new['moksafowo_shipping_label_no'] ) ) {
			$new['moksafowo_shipping_method']   = __( 'Shipping method', 'moksa-for-woocommerce' );
			$new['moksafowo_shipping_label_no'] = __( 'Shipping ID', 'moksa-for-woocommerce' );
		}
		return $new;
	}

	public static function render_column( string $column, $order ): void {
		if ( ! in_array( $column, [ 'moksafowo_shipping_label_no', 'moksafowo_shipping_method' ], true ) ) {
			return;
		}
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order instanceof \WC_Order ) {
			echo '—';
			return;
		}
		if ( 'moksafowo_shipping_method' === $column ) {
			$label = self::find_method_label( $order ) ?: '—';
			printf( '<span class="moksafowo-shipping-method" title="%s">%s</span>', esc_attr( $label ), esc_html( $label ) );
			return;
		}
		echo wp_kses_post( self::label_cell( $order ) );
	}

	public static function render_column_classic( string $column, int $post_id ): void {
		if ( ! in_array( $column, [ 'moksafowo_shipping_label_no', 'moksafowo_shipping_method' ], true ) ) {
			return;
		}
		self::prime_classic_list();
		$order = wc_get_order( $post_id );
		if ( ! $order instanceof \WC_Order ) {
			echo '—';
			return;
		}
		if ( 'moksafowo_shipping_method' === $column ) {
			$label = self::find_method_label( $order ) ?: '—';
			printf( '<span class="moksafowo-shipping-method" title="%s">%s</span>', esc_attr( $label ), esc_html( $label ) );
			return;
		}
		echo wp_kses_post( self::label_cell( $order ) );
	}

	/** 傳統訂單列表不會預載訂單品項，每張單要各查幾次；第一次畫欄位時整頁一次讀完。HPOS 列表由 WooCommerce 自己預載。 */
	private static function prime_classic_list(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done  = true;
		$query = $GLOBALS['wp_query'] ?? null;
		$ids   = $query instanceof \WP_Query ? array_map( 'intval', wp_list_pluck( array_filter( (array) $query->posts, static fn( $post ): bool => $post instanceof \WP_Post && 'shop_order' === $post->post_type ), 'ID' ) ) : [];
		if ( count( $ids ) < 2 ) {
			return;
		}
		$store = \WC_Data_Store::load( 'order' );
		if ( $store->has_callable( 'prime_caches_for_orders' ) ) {
			$store->prime_caches_for_orders( array_values( $ids ), [] );
		}
	}

	private static function find_method_label( \WC_Order $order ): string {
		$registry    = BatchPrintRegistry::all();
		$id_to_title = [];
		foreach ( $registry as $entry ) {
			foreach ( $entry['method_titles'] ?? [] as $mid => $title ) {
				$id_to_title[ $mid ] = $title;
			}
		}
		foreach ( $order->get_shipping_methods() as $m ) {
			$mid = (string) $m->get_method_id();
			if ( isset( $id_to_title[ $mid ] ) ) {
				return $id_to_title[ $mid ];
			}
			$name = (string) $m->get_name();
			if ( '' !== $name && $name !== $mid ) {
				return $name;
			}
		}
		return '';
	}

	private static function label_cell( \WC_Order $order ): string {
		$no = self::find_label_no( $order );
		if ( '' === $no ) {
			$button = ListCreateButton::render_cell( $order );
			if ( '' === $button ) {
				$button = ListCreateButton::render_print_cell( $order );
			}
			if ( '' !== $button ) {
				return $button;
			}
		}
		return self::format_label_no( $no );
	}

	private static function format_label_no( string $no ): string {
		if ( '' === $no ) {
			return '—';
		}
		return '<span style="font-family:monospace;word-break:break-all;">' . esc_html( $no ) . '</span>';
	}

	public static function find_label_no( \WC_Order $order ): string {
		// 先用各家登記的追蹤資料（跟物流通知信同一份）。
		foreach ( $order->get_shipping_methods() as $method ) {
			$entries = (array) apply_filters( 'moksafowo_shipping_tracking_entries', [], $order, (string) $method->get_method_id() );
			if ( '' !== (string) ( $entries[0]['tracking_no'] ?? '' ) ) {
				return (string) $entries[0]['tracking_no'];
			}
			break;
		}
		$ecpay_records = $order->get_meta( Keys::ECPAY_LOGISTIC_RECORDS );
		if ( is_array( $ecpay_records ) && ! empty( $ecpay_records ) ) {
			$latest = end( $ecpay_records );
			if ( ! empty( $latest['id'] ) ) {
				return (string) $latest['id'];
			}
		}
		$id = (string) $order->get_meta( Keys::ECPAY_LOGISTIC_ID );
		if ( '' !== $id ) {
			return $id;
		}
		$payuni_ship_no = (string) $order->get_meta( Keys::PAYUNI_SHIPPING_SNO );
		if ( '' !== $payuni_ship_no ) {
			return $payuni_ship_no;
		}
		// PAYUNi 的物流交易序號是內部編號，不是物流編號；還沒取得就留空。
		return \Moksafowo\Modules\Shared\Compat\LegacyOrderData::tracking_no( $order );
	}

	/** HPOS 的列表與單筆編輯頁共用同一個 hook，要再看 action，否則按鈕會跑到單筆頁。 */
	private static function is_orders_screen( string $hook = '' ): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = '' !== $hook ? $hook : ( $screen ? $screen->id : '' );
		if ( 'edit-shop_order' === ( $screen ? $screen->id : '' ) ) {
			return true;
		}
		if ( 'woocommerce_page_wc-orders' !== $id ) {
			return false;
		}
		$action = sanitize_key( Input::get( 'action' ) );
		return ! in_array( $action, [ 'edit', 'new' ], true );
	}

	public static function enqueue( string $hook ): void {
		if ( ! self::is_orders_screen( $hook ) ) {
			return;
		}
		$providers = BatchPrintRegistry::all();
		if ( empty( $providers ) ) {
			return;
		}

		$handle  = 'moksafowo-shipping-batch-print';
		$js_path = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/Shipping/assets/js/batch-print.js';
		$ver     = file_exists( $js_path ) ? (string) filemtime( $js_path ) : MOKSAFOWO_VERSION;
		wp_register_script( $handle, MOKSAFOWO_PLUGIN_URL . 'src/Modules/Shipping/assets/js/batch-print.js', [ 'jquery' ], $ver, true );
		wp_localize_script(
			$handle,
			'moksafowo_shipping_batch_print',
			[
				'ajax_url'  => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
				'providers' => array_map(
					static function ( array $p ): array {
						return [
							'key'         => $p['key'],
							'label'       => $p['label'],
							'category'    => $p['category'],
							'paper_modes' => $p['paper_modes'] ?? [ '1', '2' ],
						];
					},
					array_values( $providers )
				),
				'i18n'      => [
					'modal_title' => __( 'Bulk print', 'moksa-for-woocommerce' ),
					'order_no'    => __( 'Orders', 'moksa-for-woocommerce' ),
					'recipient'   => __( 'Recipient', 'moksa-for-woocommerce' ),
					'method'      => __( 'Shipping method', 'moksa-for-woocommerce' ),
					'status'      => __( 'Order status', 'moksa-for-woocommerce' ),
					'printable'   => __( 'Printable', 'moksa-for-woocommerce' ),
					'no_orders'   => __( 'There are no printable orders.', 'moksa-for-woocommerce' ),
					'select_one'  => __( 'Select at least one.', 'moksa-for-woocommerce' ),
					/* translators: %d: number of selected orders to print */
					'print'       => __( 'Print (%d)', 'moksa-for-woocommerce' ),
					'cancel'      => __( 'Cancel', 'moksa-for-woocommerce' ),
					/* translators: %d: number of print tabs the browser blocked */
					'blocked'     => __( 'Your browser blocked print tabs: %d. Allow pop-ups for this site, then print again.', 'moksa-for-woocommerce' ),
					'loading'     => __( 'Loading…', 'moksa-for-woocommerce' ),
					'error'       => __( 'Loading failed.', 'moksa-for-woocommerce' ),
					'yes'         => __( '✓', 'moksa-for-woocommerce' ),
					'no'          => __( '—', 'moksa-for-woocommerce' ),
					'paper_size'  => __( 'Paper:', 'moksa-for-woocommerce' ),
					'a4'          => __( 'A4 standard', 'moksa-for-woocommerce' ),
					'a6'          => __( 'A6 label printer', 'moksa-for-woocommerce' ),
					'unsupported' => __( '(not supported by this carrier)', 'moksa-for-woocommerce' ),
					/* translators: %s: paper size such as A4 */
					'no_paper'    => __( '(%s not supported)', 'moksa-for-woocommerce' ),
					/* translators: %d: number of parcels */
					'parcels'     => __( '%d parcels', 'moksa-for-woocommerce' ),
					'ambient'     => __( 'Ambient', 'moksa-for-woocommerce' ),
					'chilled'     => __( 'Chilled', 'moksa-for-woocommerce' ),
					'frozen'      => __( 'Frozen', 'moksa-for-woocommerce' ),
				],
			]
		);
		wp_enqueue_script( $handle );

		$css_path = MOKSAFOWO_PLUGIN_DIR . 'src/Modules/Shipping/assets/css/batch-print.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : MOKSAFOWO_VERSION;
		wp_register_style( $handle, MOKSAFOWO_PLUGIN_URL . 'src/Modules/Shipping/assets/css/batch-print.css', [], $css_ver );
		wp_enqueue_style( $handle );
	}

	public static function render_modal(): void {
		if ( ! self::is_orders_screen() ) {
			return;
		}
		if ( empty( BatchPrintRegistry::all() ) ) {
			return;
		}
		?>
		<div id="moksafowo-shipping-batch-print-modal" class="moksafowo-batch-modal" style="display:none;">
			<div class="moksafowo-batch-modal__panel">
				<div class="moksafowo-batch-modal__header">
					<h2 class="moksafowo-batch-modal__title"></h2>
					<button type="button" class="moksafowo-batch-modal__close" aria-label="<?php esc_attr_e( 'Close', 'moksa-for-woocommerce' ); ?>">×</button>
				</div>
				<div class="moksafowo-batch-modal__body"></div>
				<div class="moksafowo-batch-modal__footer">
					<label class="moksafowo-batch-mode" style="margin-right:auto;display:flex;align-items:center;gap:8px;font-size:13px;">
						<span><?php esc_html_e( 'Paper:', 'moksa-for-woocommerce' ); ?></span>
						<select class="moksafowo-batch-mode__select">
							<option value="1"><?php esc_html_e( 'A4 standard', 'moksa-for-woocommerce' ); ?></option>
							<option value="2"><?php esc_html_e( 'A6 label printer', 'moksa-for-woocommerce' ); ?></option>
						</select>
					</label>
					<button type="button" class="button button-primary moksafowo-batch-modal__print" disabled></button>
					<button type="button" class="button moksafowo-batch-modal__cancel"></button>
				</div>
			</div>
		</div>
		<?php
	}

	public static function ajax_list(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ], 403 );
		}
		$key      = sanitize_key( Input::post( 'provider' ) );
		$provider = BatchPrintRegistry::get( $key );
		if ( null === $provider ) {
			wp_send_json_error( [ 'message' => __( 'That shipping module could not be found.', 'moksa-for-woocommerce' ) ], 404 );
		}

		// 只列處理中／保留中（filter 可覆寫）。
		$statuses = apply_filters(
			'moksafowo_shipping_batch_print_statuses',
			[
				'processing',
				'on-hold',
				// 已出貨也列入，方便補印標籤。
				'moksa-shipped',
			]
		);

		$method_ids     = $provider['method_ids'];
		$method_titles  = $provider['method_titles'] ?? [];
		$provider_modes = (array) ( $provider['paper_modes'] ?? [ '1', '2' ] );
		$row_modes_fn   = $provider['row_paper_modes'] ?? null;
		$temps_fn       = $provider['record_temps'] ?? null;
		$rows           = [];
		// 物流方式無法在查詢裡篩，分頁往下掃，湊滿 200 筆或掃完 1000 張為止。
		$page = 1;
		do {
			$orders  = wc_get_orders(
				[
					'status'  => $statuses,
					'limit'   => 100,
					'page'    => $page,
					'order'   => 'DESC',
					'orderby' => 'date',
				]
			);
			$fetched = count( $orders );
			foreach ( $orders as $order ) {
				if ( count( $rows ) >= 200 ) {
					break 2;
				}
				$method_obj = self::detect_method( $order, $method_ids );
				if ( null === $method_obj ) {
					continue;
				}
				$mid          = (string) $method_obj->get_method_id();
				$item_name    = (string) $method_obj->get_name();
				$record_count = self::record_count( $order, $provider['record_counter'] ?? null );

				$row_modes = $provider_modes;
				if ( is_callable( $row_modes_fn ) ) {
					$dynamic = (array) call_user_func( $row_modes_fn, $order );
					// 取交集：provider 沒開的模式不會被 row fn 打開。
					$row_modes = array_values( array_intersect( $provider_modes, $dynamic ) );
					if ( empty( $row_modes ) ) {
						$row_modes = $provider_modes;
					}
				}

				$temps = is_callable( $temps_fn )
					? array_values( array_unique( array_map( 'intval', (array) call_user_func( $temps_fn, $order ) ) ) )
					: [];
				sort( $temps );

				$rows[] = [
					'id'          => $order->get_id(),
					'name'        => trim( $order->get_shipping_last_name() . ' ' . $order->get_shipping_first_name() ) ?: trim( $order->get_billing_last_name() . ' ' . $order->get_billing_first_name() ),
					'method'      => self::resolve_method_title( $mid, $item_name, $method_titles ),
					'status'      => wc_get_order_status_name( $order->get_status() ),
					'records'     => $record_count,
					'printable'   => $record_count > 0,
					'paper_modes' => $row_modes,
					'temps'       => $temps,
				];
			}
			++$page;
		} while ( 100 === $fetched && $page <= 10 );
		wp_send_json_success( [ 'rows' => $rows ] );
	}

	private static function resolve_method_title( string $method_id, string $item_name, array $titles_map ): string {
		if ( isset( $titles_map[ $method_id ] ) && '' !== $titles_map[ $method_id ] ) {
			return $titles_map[ $method_id ];
		}
		return ( '' !== $item_name && $item_name !== $method_id ) ? $item_name : $method_id;
	}

	public static function ajax_run(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ], 403 );
		}
		$key      = sanitize_key( Input::post( 'provider' ) );
		$provider = BatchPrintRegistry::get( $key );
		if ( null === $provider ) {
			wp_send_json_error( [ 'message' => __( 'That shipping module could not be found.', 'moksa-for-woocommerce' ) ], 404 );
		}
		$ids = isset( $_POST['order_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['order_ids'] ) ) : [];
		$ids = array_values( array_filter( $ids ) );
		if ( empty( $ids ) ) {
			wp_send_json_error( [ 'message' => __( 'Select at least one order.', 'moksa-for-woocommerce' ) ], 400 );
		}

		$mode     = isset( $_POST['mode'] ) && '2' === sanitize_text_field( wp_unslash( $_POST['mode'] ) ) ? '2' : '1';
		$problems = self::problems( $provider, $ids );
		if ( $problems ) {
			wp_send_json_error( [ 'message' => implode( "\n", $problems ) ], 400 );
		}
		$forms = self::run_provider( $provider, $ids, $mode );
		if ( empty( $forms ) ) {
			wp_send_json_error( [ 'message' => __( 'There is nothing to print.', 'moksa-for-woocommerce' ) ], 400 );
		}
		wp_send_json_success( [ 'forms' => $forms ] );
	}

	/** @return string[] 送出前就知道印不出來的原因；有一張印不出來就整批先停，免得漏印沒發現。 */
	private static function problems( array $provider, array $ids ): array {
		return is_callable( $provider['checker'] ?? null ) ? array_values( (array) call_user_func( $provider['checker'], $ids ) ) : [];
	}

	/** @return array<int,array{api_url:string,form_data:array}> */
	private static function run_provider( array $provider, array $ids, string $mode ): array {
		$options = [ 'mode' => '2' === $mode ? '2' : '1' ];
		try {
			$ref   = new \ReflectionFunction( \Closure::fromCallable( $provider['handler'] ) );
			$forms = $ref->getNumberOfParameters() >= 2
				? call_user_func( $provider['handler'], $ids, $options )
				: call_user_func( $provider['handler'], $ids );
		} catch ( \Throwable $e ) {
			$forms = call_user_func( $provider['handler'], $ids );
		}
		return is_array( $forms ) ? array_values( $forms ) : [];
	}

	/**
	 * 給 AI ability 用：分組建列印表單、存一次性 token，回傳列印頁 URL。
	 *
	 * @return array{ok:bool, url?:string, count?:int, skipped?:int, message?:string}
	 */
	public static function build_print_url( array $order_ids, string $mode = '1' ): array {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return [
				'ok'      => false,
				'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ),
			];
		}
		$ids = array_values( array_filter( array_map( 'absint', $order_ids ) ) );
		if ( empty( $ids ) ) {
			return [
				'ok'      => false,
				'message' => __( 'No order was specified.', 'moksa-for-woocommerce' ),
			];
		}
		$mode     = '2' === $mode ? '2' : '1';
		$registry = BatchPrintRegistry::all();

		[ $by_provider, $skipped, $unshipped ] = self::group_by_provider( $ids, $registry );

		$forms   = [];
		$printed = 0;
		foreach ( $by_provider as $key => $oids ) {
			$problems = self::problems( $registry[ $key ], $oids );
			if ( $problems ) {
				return [
					'ok'      => false,
					'message' => implode( ' ', $problems ),
				];
			}
			$printed += count( $oids );
			$forms    = array_merge( $forms, self::run_provider( $registry[ $key ], $oids, $mode ) );
		}

		if ( empty( $forms ) ) {
			return [
				'ok'      => false,
				'skipped' => $skipped + $unshipped,
				'message' => __( 'The selected orders have no printable shipping labels — the shipments may not have been created yet.', 'moksa-for-woocommerce' ),
			];
		}

		$token = wp_generate_password( 24, false );
		set_transient( 'moksafowo_bp_' . $token, $forms, 5 * MINUTE_IN_SECONDS );
		// 外部 AI 用應用程式密碼呼叫時沒有登入 session，nonce 在瀏覽器驗不過；記下是誰產生的，同一個帳號打開就放行。
		set_transient( 'moksafowo_bp_owner_' . $token, get_current_user_id(), 5 * MINUTE_IN_SECONDS );

		$url = add_query_arg(
			[
				'action'    => 'moksafowo_shipping_batch_print_output',
				'token'     => rawurlencode( $token ),
				'skipped'   => $skipped,
				'unshipped' => $unshipped,
				'printed'   => $printed,
				'_wpnonce'  => wp_create_nonce( 'moksafowo_bp_print_' . $token ),
			],
			admin_url( 'admin-ajax.php' )
		);

		return [
			'ok'      => true,
			'url'     => $url,
			'count'   => $printed,
			'skipped' => $skipped + $unshipped,
		];
	}


	public static function register_bulk_actions( array $actions ): array {
		if ( ! empty( BatchPrintRegistry::all() ) ) {
			$actions[ self::BULK_ACTION ] = __( 'Print shipping labels (carrier detected automatically)', 'moksa-for-woocommerce' );
		}
		return $actions;
	}

	public static function handle_bulk_action( $redirect_to, $action, $ids ) {
		if ( self::BULK_ACTION !== $action ) {
			return $redirect_to;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-for-woocommerce' ), 403 );
		}

		$ids      = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
		$registry = BatchPrintRegistry::all();

		[ $by_provider, $skipped, $unshipped ] = self::group_by_provider( $ids, $registry );

		$forms   = [];
		$printed = 0;
		foreach ( $by_provider as $key => $oids ) {
			$problems = self::problems( $registry[ $key ], $oids );
			if ( $problems ) {
				set_transient( 'moksafowo_bp_problems_' . get_current_user_id(), $problems, MINUTE_IN_SECONDS );
				return $redirect_to;
			}
			$printed += count( $oids );
			$forms    = array_merge( $forms, self::run_provider( $registry[ $key ], $oids, '1' ) ); // 基本模式固定 A4
		}

		if ( empty( $forms ) ) {
			// 用 transient 而非 URL 參數，避免重整時一直跳通知。
			set_transient( 'moksafowo_bp_skipped_' . get_current_user_id(), max( 1, $skipped + $unshipped ), MINUTE_IN_SECONDS );
			return $redirect_to;
		}

		$token = wp_generate_password( 24, false );
		set_transient( 'moksafowo_bp_' . $token, $forms, 5 * MINUTE_IN_SECONDS );

		return add_query_arg(
			[
				'action'    => 'moksafowo_shipping_batch_print_output',
				'token'     => rawurlencode( $token ),
				'skipped'   => $skipped,
				'unshipped' => $unshipped,
				'printed'   => $printed,
				'_wpnonce'  => wp_create_nonce( 'moksafowo_bp_print_' . $token ),
			],
			admin_url( 'admin-ajax.php' )
		);
	}

	public static function bulk_notices(): void {
		// 讀完即刪，避免重整時重複跳通知。
		if ( ! self::is_orders_screen() ) {
			return;
		}
		$user = get_current_user_id();
		if ( ! wp_using_ext_object_cache() ) {
			\Moksafowo\Settings\Preload::prime(
				[
					'_transient_moksafowo_bp_problems_' . $user,
					'_transient_timeout_moksafowo_bp_problems_' . $user,
					'_transient_moksafowo_bp_skipped_' . $user,
					'_transient_timeout_moksafowo_bp_skipped_' . $user,
				]
			);
		}
		$key      = 'moksafowo_bp_problems_' . $user;
		$problems = get_transient( $key );
		if ( is_array( $problems ) ) {
			delete_transient( $key );
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p><ul>%s</ul></div>',
				esc_html__( 'The shipping labels were not printed:', 'moksa-for-woocommerce' ),
				wp_kses_post( implode( '', array_map( static fn( $line ): string => '<li>' . esc_html( (string) $line ) . '</li>', $problems ) ) )
			);
		}
		$key = 'moksafowo_bp_skipped_' . $user;
		if ( false === get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html__( 'None of the selected orders has a printable label for this carrier, so all of them were skipped.', 'moksa-for-woocommerce' )
		);
	}

	public static function render_print_output(): void {
		$token = sanitize_text_field( Input::get( 'token' ) );
		if ( '' === $token ) {
			wp_die( esc_html__( 'The print link has expired. Please try again.', 'moksa-for-woocommerce' ), 403 );
		}
		$nonce = sanitize_text_field( Input::get( '_wpnonce' ) );
		$owner = (int) get_transient( 'moksafowo_bp_owner_' . $token );
		$mine  = $owner > 0 && get_current_user_id() === $owner;
		if ( ! $mine && ! wp_verify_nonce( $nonce, 'moksafowo_bp_print_' . $token ) ) {
			wp_die( esc_html__( 'The print link has expired. Please try again.', 'moksa-for-woocommerce' ), 403 );
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-for-woocommerce' ), 403 );
		}
		$forms = get_transient( 'moksafowo_bp_' . $token );
		delete_transient( 'moksafowo_bp_' . $token );
		delete_transient( 'moksafowo_bp_owner_' . $token );
		if ( ! is_array( $forms ) || empty( $forms ) ) {
			wp_die( esc_html__( 'There is nothing to print, or the link has expired.', 'moksa-for-woocommerce' ) );
		}
		$skipped   = isset( $_GET['skipped'] ) ? absint( wp_unslash( $_GET['skipped'] ) ) : 0;
		$unshipped = isset( $_GET['unshipped'] ) ? absint( wp_unslash( $_GET['unshipped'] ) ) : 0;
		$count     = count( $forms );
		$printed   = isset( $_GET['printed'] ) ? absint( wp_unslash( $_GET['printed'] ) ) : $count;
		$single    = ( 1 === $count );

		wp_register_style( 'moksafowo-bp-print', false, array(), MOKSAFOWO_VERSION );
		wp_enqueue_style( 'moksafowo-bp-print' );
		wp_add_inline_style( 'moksafowo-bp-print', 'body{font-family:-apple-system,"PingFang TC","Microsoft JhengHei",sans-serif;padding:40px;color:#1d2327;}h2{margin:0 0 4px;}p{color:#646970;margin:4px 0 20px;}button{font-size:15px;padding:10px 20px;margin:6px 8px 6px 0;cursor:pointer;border:1px solid #2271b1;background:#2271b1;color:#fff;border-radius:4px;}button:hover{background:#135e96;}form{display:none;}' );

		nocache_headers();
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php esc_html_e( 'Bulk print shipping labels', 'moksa-for-woocommerce' ); ?></title>
			<?php wp_print_styles( 'moksafowo-bp-print' ); ?>
		</head>
		<body>
			<h2><?php esc_html_e( 'Bulk print shipping labels', 'moksa-for-woocommerce' ); ?></h2>
			<p>
				<?php
				/* translators: 1: number of orders printed, 2: number of print pages */
				printf( esc_html( _n( '%1$d order sent to print (%2$d print pages).', '%1$d orders sent to print (%2$d print pages).', $printed, 'moksa-for-woocommerce' ) ), (int) $printed, (int) $count );
				if ( $unshipped > 0 ) {
					echo ' ';
					/* translators: %d: number of orders without a shipment */
					printf( esc_html( _n( '%d order skipped because its shipment has not been created yet.', '%d orders skipped because their shipments have not been created yet.', $unshipped, 'moksa-for-woocommerce' ) ), (int) $unshipped );
				}
				if ( $skipped > 0 ) {
					echo ' ';
					/* translators: %d: number of orders shipped by another carrier */
					printf( esc_html( _n( '%d order skipped because it uses another carrier.', '%d orders skipped because they use another carrier.', $skipped, 'moksa-for-woocommerce' ) ), (int) $skipped );
				}
				?>
			</p>

			<?php if ( ! $single ) : ?>
				<p><?php esc_html_e( 'Click the buttons below to open each label — this stops the browser from blocking pop-ups:', 'moksa-for-woocommerce' ); ?></p>
				<?php foreach ( $forms as $i => $spec ) : ?>
					<?php /* translators: %d: label sequence number */ ?>
					<button type="button" data-bp-target="moksafowo-bp-f<?php echo (int) $i; ?>"><?php printf( esc_html__( 'Print label %d', 'moksa-for-woocommerce' ), (int) $i + 1 ); ?></button>
				<?php endforeach; ?>
			<?php endif; ?>

			<?php foreach ( $forms as $i => $spec ) : ?>
				<form id="moksafowo-bp-f<?php echo (int) $i; ?>" method="post" action="<?php echo esc_url( (string) ( $spec['api_url'] ?? '' ) ); ?>" target="<?php echo $single ? '_self' : '_blank'; ?>">
					<?php foreach ( (array) ( $spec['form_data'] ?? [] ) as $k => $v ) : ?>
						<input type="hidden" name="<?php echo esc_attr( (string) $k ); ?>" value="<?php echo esc_attr( (string) $v ); ?>">
					<?php endforeach; ?>
				</form>
			<?php endforeach; ?>

			<?php if ( $single ) : ?>
				<?php wp_print_inline_script_tag( 'document.getElementById("moksafowo-bp-f0").submit();' ); ?>
			<?php else : ?>
				<?php wp_print_inline_script_tag( 'document.querySelectorAll("[data-bp-target]").forEach(function(b){b.addEventListener("click",function(){var f=document.getElementById(b.getAttribute("data-bp-target"));if(f){f.submit();}});});' ); ?>
			<?php endif; ?>
		</body>
		</html>
		<?php
		exit;
	}

	private static function detect_method( \WC_Order $order, array $method_ids ): ?\WC_Order_Item_Shipping {
		foreach ( $order->get_shipping_methods() as $method ) {
			if ( in_array( $method->get_method_id(), $method_ids, true ) ) {
				return $method;
			}
		}
		return null;
	}

	/**
	 * 還沒建物流單的訂單印不出來，不送去列印、另外計數。
	 *
	 * @return array{0: array<string,int[]>, 1: int, 2: int} 分組、其他物流筆數、未建單筆數。
	 */
	private static function group_by_provider( array $ids, array $registry ): array {
		$by_provider = [];
		$other       = 0;
		$unshipped   = 0;
		foreach ( array_values( array_unique( $ids ) ) as $oid ) {
			$order = wc_get_order( $oid );
			if ( ! $order instanceof \WC_Order ) {
				++$other;
				continue;
			}
			$matched = false;
			foreach ( $registry as $key => $provider ) {
				if ( null !== self::detect_method( $order, $provider['method_ids'] ) ) {
					$matched = true;
					if ( 0 === self::record_count( $order, $provider['record_counter'] ?? null ) ) {
						++$unshipped;
					} else {
						$by_provider[ $key ][] = $oid;
					}
					break;
				}
			}
			if ( ! $matched ) {
				++$other;
			}
		}
		return [ $by_provider, $other, $unshipped ];
	}

	private static function record_count( \WC_Order $order, ?callable $counter ): int {
		if ( null === $counter ) {
			return 1;
		}
		return max( 0, (int) call_user_func( $counter, $order ) );
	}
}
