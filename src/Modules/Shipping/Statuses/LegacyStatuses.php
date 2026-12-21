<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Statuses;

use Moksafowo\Http\Input;

defined( 'ABSPATH' ) || exit;

/** 舊外掛停用後，它們的出貨狀態沒人註冊、訂單會從列表消失；這裡補註冊並可批次轉成 Moksa 狀態。 */
final class LegacyStatuses {

	private const BULK_ACTION = 'moksafowo_convert_ry_status';

	/** 舊狀態 => Moksa 狀態（不含 wc-）。Moksa 沒有「配送中」，一律轉已出貨。 */
	private const CONVERT = [
		'ry-at-cvs'       => 'moksa-cvs-arrived',
		'ry-out-cvs'      => 'moksa-unclaimed',
		'ry-transporting' => 'moksa-shipped',
		'wmp-shipped'     => 'moksa-shipped',
		'wmp-in-transit'  => 'moksa-shipped',
		'shipped'         => 'moksa-shipped',
	];

	/** 通用代碼：只有 Moksa 自己補註冊時才接手，免得改到別的外掛管的訂單。 */
	private const GENERIC = [ 'shipped' ];

	/** @var string[] */
	private static array $registered = [];

	public static function count(): int {
		$count = 0;
		foreach ( array_keys( self::conversions() ) as $status ) {
			$count += (int) wc_orders_count( $status );
		}
		return $count;
	}

	public static function conversions(): array {
		$out = [];
		foreach ( self::CONVERT as $from => $to ) {
			if ( self::is_handled( $from ) ) {
				$out[ $from ] = $to;
			}
		}
		return $out;
	}

	private static function is_handled( string $status ): bool {
		return ! in_array( $status, self::GENERIC, true ) || in_array( $status, self::$registered, true );
	}

	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register' ], 20 );
		add_filter( 'wc_order_statuses', [ __CLASS__, 'add_to_list' ], 20 );
		add_filter( 'woocommerce_order_is_paid_statuses', [ __CLASS__, 'add_paid' ], 20 );

		// 轉成 Moksa 狀態要 Moksa 自己的訂單狀態有開。
		if ( is_admin() && \Moksafowo\Settings\AdvancedSections::is_on( \Moksafowo\Settings\AdvancedSections::ORDER_STATUSES ) ) {
			add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ __CLASS__, 'add_bulk_action' ], 30 );
			add_filter( 'bulk_actions-edit-shop_order', [ __CLASS__, 'add_bulk_action' ], 30 );
			add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', [ __CLASS__, 'handle_bulk_action' ], 10, 3 );
			add_filter( 'handle_bulk_actions-edit-shop_order', [ __CLASS__, 'handle_bulk_action' ], 10, 3 );
			\Moksafowo\Support\RequestScope::order_screen_hook( 'admin_notices', [ __CLASS__, 'notice' ] );
		}
	}

	public static function add_bulk_action( array $actions ): array {
		if ( self::count() > 0 ) {
			$actions[ self::BULK_ACTION ] = __( 'Switch earlier plugin statuses to Moksa statuses', 'moksa-for-woocommerce' );
		}
		return $actions;
	}

	/** 轉換時不寄信，避免舊訂單顧客又收到通知。 */
	public static function handle_bulk_action( $redirect_to, $action, $ids ) {
		if ( self::BULK_ACTION !== $action ) {
			return $redirect_to;
		}
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-for-woocommerce' ), 403 );
		}
		$done = 0;
		$map  = self::conversions();
		add_filter( 'pre_wp_mail', '__return_false', 999 );
		try {
			foreach ( (array) $ids as $id ) {
				$order = wc_get_order( absint( $id ) );
				if ( ! $order instanceof \WC_Order || ! isset( $map[ $order->get_status() ] ) ) {
					continue;
				}
				// 先標記再改狀態：延後寄信的站，信是在請求結束時才寄，那時已拿掉上面的擋信。
				if ( 'moksa-shipped' === $map[ $order->get_status() ] ) {
					\Moksafowo\Modules\Shipping\Emails\ShippedEmailOnce::mark( $order, \Moksafowo\Modules\Shipping\Emails\ShippedEmailOnce::LEGACY );
				}
				$order->update_status(
					$map[ $order->get_status() ],
					__( 'Switched from an earlier plugin\'s status (no email sent).', 'moksa-for-woocommerce' )
				);
				++$done;
			}
		} finally {
			// 中途出錯也要拿掉，不然整個請求後面的信都寄不出去。
			remove_filter( 'pre_wp_mail', '__return_false', 999 );
		}
		return add_query_arg( 'moksafowo_ry_converted', $done, $redirect_to );
	}

	public static function notice(): void {
		if ( ! Input::has_get( 'moksafowo_ry_converted' ) ) {
			return;
		}
		$count = absint( Input::get( 'moksafowo_ry_converted' ) );
		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of orders */
					_n( '%d order was switched to a Moksa status.', '%d orders were switched to Moksa statuses.', $count, 'moksa-for-woocommerce' ),
					$count
				)
			)
		);
	}

	private static function statuses(): array {
		return [
			'wc-ry-at-cvs'       => _x( 'Awaiting pickup at store', 'Order status', 'moksa-for-woocommerce' ),
			'wc-ry-out-cvs'      => _x( 'Not picked up at store', 'Order status', 'moksa-for-woocommerce' ),
			'wc-ry-transporting' => _x( 'In transit', 'Order status', 'moksa-for-woocommerce' ),
			'wc-wmp-shipped'     => _x( 'Shipped (woomp)', 'Order status', 'moksa-for-woocommerce' ),
			'wc-wmp-in-transit'  => _x( 'Out for delivery (woomp)', 'Order status', 'moksa-for-woocommerce' ),
			'wc-shipped'         => _x( 'Shipped (earlier plugin)', 'Order status', 'moksa-for-woocommerce' ),
		];
	}

	private static function label_counts(): array {
		return [
			/* translators: %s: number of orders */
			'wc-ry-at-cvs'       => _n_noop( 'Awaiting pickup at store <span class="count">(%s)</span>', 'Awaiting pickup at store <span class="count">(%s)</span>', 'moksa-for-woocommerce' ),
			/* translators: %s: number of orders */
			'wc-ry-out-cvs'      => _n_noop( 'Not picked up at store <span class="count">(%s)</span>', 'Not picked up at store <span class="count">(%s)</span>', 'moksa-for-woocommerce' ),
			/* translators: %s: number of orders */
			'wc-ry-transporting' => _n_noop( 'In transit <span class="count">(%s)</span>', 'In transit <span class="count">(%s)</span>', 'moksa-for-woocommerce' ),
			/* translators: %s: number of orders */
			'wc-wmp-shipped'     => _n_noop( 'Shipped (woomp) <span class="count">(%s)</span>', 'Shipped (woomp) <span class="count">(%s)</span>', 'moksa-for-woocommerce' ),
			/* translators: %s: number of orders */
			'wc-wmp-in-transit'  => _n_noop( 'Out for delivery (woomp) <span class="count">(%s)</span>', 'Out for delivery (woomp) <span class="count">(%s)</span>', 'moksa-for-woocommerce' ),
			/* translators: %s: number of orders */
			'wc-shipped'         => _n_noop( 'Shipped (earlier plugin) <span class="count">(%s)</span>', 'Shipped (earlier plugin) <span class="count">(%s)</span>', 'moksa-for-woocommerce' ),
		];
	}

	public static function register(): void {
		foreach ( self::statuses() as $slug => $label ) {
			if ( null !== get_post_status_object( $slug ) ) {
				continue;
			}
			self::$registered[] = substr( $slug, 3 );
			register_post_status(
				$slug,
				[
					'label'                     => $label,
					'public'                    => false,
					'exclude_from_search'       => false,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					'label_count'               => self::label_counts()[ $slug ],
				]
			);
		}
	}

	public static function add_to_list( array $statuses ): array {
		foreach ( self::statuses() as $slug => $label ) {
			if ( ! isset( $statuses[ $slug ] ) && self::is_handled( substr( $slug, 3 ) ) ) {
				$statuses[ $slug ] = $label;
			}
		}
		return $statuses;
	}

	public static function add_paid( array $statuses ): array {
		foreach ( array_keys( self::statuses() ) as $slug ) {
			$bare = substr( $slug, 3 );
			if ( self::is_handled( $bare ) && ! in_array( $bare, $statuses, true ) ) {
				$statuses[] = $bare;
			}
		}
		return $statuses;
	}
}
