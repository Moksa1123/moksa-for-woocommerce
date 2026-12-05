<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Admin;

defined( 'ABSPATH' ) || exit;

final class OrderInfoLayout {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_action( 'add_meta_boxes', [ __CLASS__, 'register_meta_box' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'styles' ] );
	}

	public static function register_meta_box(): void {
		$screens = [ 'shop_order', 'woocommerce_page_wc-orders' ];
		foreach ( $screens as $screen ) {
			add_meta_box(
				'moksafowo_order_info',
				__( 'Payments / shipping / e-invoicing', 'moksa-for-woocommerce' ),
				[ __CLASS__, 'render' ],
				$screen,
				'normal',
				'high'
			);
		}
	}

	private const SLOT_ORDER = [ 'payment', 'shipping', 'invoice' ];

	public static function render( $order_or_post ): void {
		$order = self::resolve_order( $order_or_post );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$cards = (array) apply_filters( 'moksafowo_order_info_cards', [], $order );

		// 依 slot 分配（同 slot 多個 callback 後者覆蓋，allow override pattern）
		$by_slot = [];
		foreach ( $cards as $card ) {
			if ( ! is_array( $card ) || empty( $card['slot'] ) ) {
				continue;
			}
			$slot = (string) $card['slot'];
			if ( ! in_array( $slot, self::SLOT_ORDER, true ) ) {
				continue;
			}
			if ( empty( $card['html'] ) ) {
				continue;
			}
			$by_slot[ $slot ] = $card;
		}

		echo wp_kses( \Moksafowo\Modules\Shared\Invoice\ConflictNotice::html( $order ), self::card_allowlist() );
		echo '<div class="moksafowo-order-info-grid">';
		foreach ( self::SLOT_ORDER as $slot ) {
			$card = $by_slot[ $slot ] ?? null;
			if ( $card ) {
				echo '<div class="moksafowo-order-info-card moksafowo-order-info-card--' . esc_attr( $slot ) . '">';
				echo '<h4 class="moksafowo-order-info-card__title">' . esc_html( (string) ( $card['title'] ?? self::default_title( $slot ) ) ) . '</h4>';
				echo wp_kses( (string) $card['html'], self::card_allowlist() );
				echo '</div>';
			} else {
				echo '<div class="moksafowo-order-info-card moksafowo-order-info-card--' . esc_attr( $slot ) . ' moksafowo-order-info-card--empty">';
				echo '<h4 class="moksafowo-order-info-card__title">' . esc_html( self::default_title( $slot ) ) . '</h4>';
				echo wp_kses( self::default_placeholder( $slot, $order ), self::card_allowlist() );
				echo '</div>';
			}
		}
		echo '</div>';
	}

	/**
	 * 卡片 HTML 的 kses allowlist — provider module 組裝的 admin 卡片
	 * （表單欄位 / 按鈕 / 表格 / 追蹤連結）允許的標籤與屬性。
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function card_allowlist(): array {
		$common = [
			'id'    => true,
			'class' => true,
			'style' => true,
			'title' => true,
		];
		$data   = [ 'data-*' => true ];
		return [
			'div'      => array_merge( $common, $data ),
			'span'     => array_merge( $common, $data ),
			'p'        => $common,
			'h4'       => $common,
			'h5'       => $common,
			'table'    => $common,
			'thead'    => $common,
			'tbody'    => $common,
			'tr'       => $common,
			'td'       => array_merge( $common, [ 'colspan' => true ] ),
			'th'       => array_merge(
				$common,
				[
					'colspan' => true,
					'scope'   => true,
				]
			),
			'ul'       => $common,
			'li'       => $common,
			'code'     => $common,
			'strong'   => [],
			'em'       => [],
			'small'    => $common,
			'br'       => [],
			'hr'       => $common,
			'a'        => array_merge(
				$common,
				$data,
				[
					'href'   => true,
					'target' => true,
					'rel'    => true,
				]
			),
			'button'   => array_merge(
				$common,
				$data,
				[
					'type'     => true,
					'disabled' => true,
				]
			),
			'form'     => array_merge(
				$common,
				[
					'method' => true,
					'action' => true,
				]
			),
			'label'    => array_merge( $common, [ 'for' => true ] ),
			'details'  => array_merge( $common, [ 'open' => true ] ),
			'summary'  => $common,
			'input'    => array_merge(
				$common,
				$data,
				[
					'type'        => true,
					'name'        => true,
					'value'       => true,
					'placeholder' => true,
					'readonly'    => true,
					'disabled'    => true,
					'checked'     => true,
					'maxlength'   => true,
					'size'        => true,
					'min'         => true,
					'max'         => true,
				]
			),
			'select'   => array_merge(
				$common,
				$data,
				[
					'name'     => true,
					'disabled' => true,
				]
			),
			'option'   => [
				'value'    => true,
				'selected' => true,
				'disabled' => true,
			],
			'textarea' => array_merge(
				$common,
				[
					'name'        => true,
					'rows'        => true,
					'cols'        => true,
					'placeholder' => true,
					'readonly'    => true,
				]
			),
			'svg'      => [
				'xmlns'       => true,
				'viewbox'     => true,
				'width'       => true,
				'height'      => true,
				'fill'        => true,
				'aria-hidden' => true,
				'style'       => true,
			],
			'path'     => [
				'd'         => true,
				'fill'      => true,
				'fill-rule' => true,
				'clip-rule' => true,
			],
			'img'      => array_merge(
				$common,
				[
					'src'    => true,
					'alt'    => true,
					'width'  => true,
					'height' => true,
				]
			),
		];
	}

	private static function default_title( string $slot ): string {
		return [
			'payment'  => __( 'Payment information', 'moksa-for-woocommerce' ),
			'shipping' => __( 'Shipping details', 'moksa-for-woocommerce' ),
			'invoice'  => __( 'Invoice details', 'moksa-for-woocommerce' ),
		][ $slot ] ?? '';
	}

	private static function default_placeholder( string $slot, \WC_Order $order ): string {
		$method       = (string) $order->get_payment_method();
		$method_title = (string) $order->get_payment_method_title();

		if ( 'payment' === $slot ) {
			// 貨到付款 — 走通用 COD 卡片
			if ( 'cod' === $method ) {
				$amount   = (int) round( (float) $order->get_total() );
				$shipping = $order->get_shipping_methods();
				$is_cvs   = false;
				foreach ( $shipping as $sm ) {
					$mid = (string) $sm->get_method_id();
					// 各家超商方式的命名不一：綠界／速買配 _cvs_、藍新 _cvs 結尾、PAYUNi 是 _711_。
					if ( str_contains( $mid, '_cvs' ) || str_contains( $mid, 'payuni_shipping_711' ) ) {
						$is_cvs = true;
						break;
					}
				}
				// CVS 取貨：顧客自己到門市付款
				// 宅配：宅配員送到家時當場付款
				$where = $is_cvs
					? __( 'The customer pays at the counter when collecting the parcel from the convenience store.', 'moksa-for-woocommerce' )
					: __( 'The customer pays the courier on delivery.', 'moksa-for-woocommerce' );
				return sprintf(
					'<p><strong>%s</strong>%s</p><p><strong>%s</strong>NT$%d</p><p style="color:#646970;font-size:12px;">%s</p>',
					esc_html__( 'Payment method:', 'moksa-for-woocommerce' ),
					esc_html__( 'Cash on delivery (COD)', 'moksa-for-woocommerce' ),
					esc_html__( 'Amount to collect:', 'moksa-for-woocommerce' ),
					$amount,
					esc_html( $where )
				);
			}
			// 其他 gateway — 區分「本外掛模組但 card 未實作」vs「完全外掛 gateway」
			if ( '' !== $method_title ) {
				$is_ours = str_starts_with( $method, 'moksafowo_' ) || 'moksafowo-linepay' === $method;
				$note    = $is_ours
					? __( 'This payment method is handled by this plugin, but there are no further details to show yet.', 'moksa-for-woocommerce' )
					: __( 'This payment method is not handled by this plugin, so there is no extra information to show.', 'moksa-for-woocommerce' );
				return sprintf(
					'<p><strong>%s</strong>%s</p><p style="color:#646970;font-size:12px;">%s</p>',
					esc_html__( 'Payment method:', 'moksa-for-woocommerce' ),
					esc_html( $method_title ),
					esc_html( $note )
				);
			}
			// 完全未付款
			return '<p style="color:#646970;font-size:12px;">' . esc_html__( 'Not paid yet.', 'moksa-for-woocommerce' ) . '</p>';
		}

		if ( 'shipping' === $slot ) {
			$methods = $order->get_shipping_methods();
			if ( empty( $methods ) ) {
				return '<p style="color:#646970;font-size:12px;">' . esc_html__( 'This order does not need shipping (virtual products or local pickup).', 'moksa-for-woocommerce' ) . '</p>';
			}
			// 區分「本外掛物流模組但 card 未實作」vs「完全外掛 method」
			$is_ours = false;
			$titles  = [];
			foreach ( $methods as $m ) {
				$mid = (string) $m->get_method_id();
				if ( str_starts_with( $mid, 'moksafowo_' ) ) {
					$is_ours = true;
				}
				$titles[] = $m->get_name();
			}
			$note = $is_ours
				? __( 'This shipment is handled by this plugin, but there are no further details to show yet.', 'moksa-for-woocommerce' )
				: __( 'This shipping method is not handled by the plugin’s shipping modules.', 'moksa-for-woocommerce' );
			return sprintf(
				'<p><strong>%s</strong>%s</p><p style="color:#646970;font-size:12px;">%s</p>',
				esc_html__( 'Shipping method:', 'moksa-for-woocommerce' ),
				esc_html( implode( ' / ', $titles ) ),
				esc_html( $note )
			);
		}

		if ( 'invoice' === $slot ) {
			return '<p style="color:#646970;font-size:12px;">' . esc_html__( 'No e-invoice module is enabled for this order.', 'moksa-for-woocommerce' ) . '</p>';
		}

		return '';
	}

	public static function styles( string $hook = '' ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, [ 'shop_order', 'woocommerce_page_wc-orders' ], true ) ) {
			return;
		}
		$css = '#moksafowo_order_info .inside { padding: 0 12px 12px; }'
			. '.moksafowo-order-info-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }'
			. '.moksafowo-order-info-card { background: #fafafa; border: 1px solid #e0e0e0; border-radius: 4px; padding: 14px 16px; min-width: 0; }'
			. '.moksafowo-order-info-card__title { margin: 0 0 10px; font-size: 12px; font-weight: 600; text-transform: uppercase; color: #1d2327; letter-spacing: 0.6px; padding-bottom: 8px; border-bottom: 1px solid #e0e0e0; }'
			. '.moksafowo-order-info-card p { margin: 0.3em 0; font-size: 13px; word-break: break-word; }'
			. '.moksafowo-order-info-card p:first-of-type { margin-top: 0; }'
			. '.moksafowo-order-info-card .button { margin-top: 6px; }'
			. '@media (max-width: 1280px) { .moksafowo-order-info-grid { grid-template-columns: 1fr 1fr; } }'
			. '@media (max-width: 782px) { .moksafowo-order-info-grid { grid-template-columns: 1fr; } }';
		wp_register_style( 'moksafowo-order-info-layout', false, [], MOKSAFOWO_VERSION );
		wp_enqueue_style( 'moksafowo-order-info-layout' );
		wp_add_inline_style( 'moksafowo-order-info-layout', $css );
	}

	private static function resolve_order( $context ): ?\WC_Order {
		if ( $context instanceof \WC_Order ) {
			return $context;
		}
		if ( $context instanceof \WP_Post ) {
			$o = wc_get_order( $context->ID );
			return $o instanceof \WC_Order ? $o : null;
		}
		if ( is_numeric( $context ) ) {
			$o = wc_get_order( (int) $context );
			return $o instanceof \WC_Order ? $o : null;
		}
		return null;
	}
}
