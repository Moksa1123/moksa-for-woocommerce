<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Webhook;

defined( 'ABSPATH' ) || exit;

abstract class AbstractStatusMapper {

	abstract protected function provider_slug(): string;

	abstract protected function code_map(): array;

	/** @var array<int, bool> 這次請求 mapper 已寫過貨態備註的訂單。 */
	private static array $noted = [];

	/** 有的話呼叫端不要再寫，一次轉換只留一則備註。 */
	public static function wrote_note( \WC_Order $order ): bool {
		return isset( self::$noted[ $order->get_id() ] );
	}

	/** 出貨進度的先後；不在表內的（異常、未取、關轉）一律照通知處理。 */
	private const PROGRESS = [
		'moksa-shipped'     => 1,
		'moksa-cvs-arrived' => 2,
		'completed'         => 3,
	];

	/** @return string[] 包裹已回到賣家手上的貨態代碼。 */
	protected function returned_to_seller_codes(): array {
		return [];
	}

	/** @return string[] 包裹正寄回給賣家、之後不會再通知送達的貨態代碼：不取消訂單，留備註請店家收到後處理。 */
	protected function on_the_way_back_codes(): array {
		return [];
	}

	/** @return string[] 配送異常的貨態代碼：不改訂單狀態，只留備註請商家處理。 */
	protected function exception_codes(): array {
		return [];
	}

	/** @return bool true＝已取消，不再照對應表改狀態。 */
	private function handle_returned_to_seller( \WC_Order $order, string $code ): bool {
		$returned = [];
		foreach ( $this->package_codes( $order ) as $package_code ) {
			$returned[] = in_array( $package_code, $this->returned_to_seller_codes(), true );
		}
		// 只有一包時以這次收到的代碼為準：補查只更新訂單欄位，包裹紀錄可能還是舊的。
		if ( ! ReturnedToSeller::handle( $order, $code, count( $returned ) > 1 ? $returned : [] ) ) {
			return false;
		}
		self::$noted[ $order->get_id() ] = true;
		return true;
	}

	/** @return string[] 每一包的貨態代碼；空陣列表示單一包裹。 */
	protected function package_codes( \WC_Order $order ): array {
		return [];
	}

	/** 多包時整單只走到最慢那一包的進度，也不讓進度倒退。 */
	private function aggregate_slug( \WC_Order $order, ?string $slug ): ?string {
		if ( null === $slug || ! isset( self::PROGRESS[ $slug ] ) ) {
			return $slug;
		}
		$codes = $this->package_codes( $order );
		if ( count( $codes ) > 1 ) {
			$min = $slug;
			foreach ( $codes as $code ) {
				$pkg_slug = $this->code_map()[ (string) $code ] ?? null;
				$pkg_slug = apply_filters( 'moksafowo_shipping_lgs_status_map', $pkg_slug, (string) $code, $order, $this->provider_slug() );
				if ( ! is_string( $pkg_slug ) || ! isset( self::PROGRESS[ $pkg_slug ] ) ) {
					// 有一包還沒任何進度（或停在異常），整單不往前推。
					return null;
				}
				if ( self::PROGRESS[ $pkg_slug ] < self::PROGRESS[ $min ] ) {
					$min = $pkg_slug;
				}
			}
			$slug = $min;
		}
		if ( \Moksafowo\Modules\Shipping\Statuses\StatusGuard::is_regression( $order->get_status(), $slug ) ) {
			return null;
		}
		return $slug;
	}

	public function handle_status_received( \WC_Order $order, string $code, string $desc = '' ): void {
		$provider = $this->provider_slug();
		unset( self::$noted[ $order->get_id() ] );

		do_action( "moksafowo_shipping_status_received_{$provider}_{$code}", $order, $desc );
		do_action( 'moksafowo_shipping_status_received', $order, $code, $desc, $provider );

		if ( in_array( $code, $this->returned_to_seller_codes(), true ) && $this->handle_returned_to_seller( $order, $code ) ) {
			return;
		}

		if ( in_array( $code, $this->on_the_way_back_codes(), true ) ) {
			ReturnedToSeller::note_on_the_way_back( $order, $code );
			self::$noted[ $order->get_id() ] = true;
		}

		$slug = $this->code_map()[ $code ] ?? null;
		$slug = apply_filters( 'moksafowo_shipping_lgs_status_map', $slug, $code, $order, $provider );

		$slug = $this->aggregate_slug( $order, $slug );
		if ( null !== $slug && \Moksafowo\Modules\Shipping\Statuses\StatusHistory::is_past( $order, $slug ) ) {
			return;
		}

		$is_exception = null === $slug && in_array( $code, $this->exception_codes(), true );
		if ( ! $is_exception && ( null === $slug || $order->get_status() === $slug ) ) {
			return;
		}

		$provider_label_map = [
			'ecpay'  => __( 'ECPay', 'moksa-for-woocommerce' ),
			'payuni' => __( 'PAYUNi', 'moksa-for-woocommerce' ),
			'ktj'    => __( 'Kerry TJ', 'moksa-for-woocommerce' ),
			'sf'     => __( 'SF Express', 'moksa-for-woocommerce' ),
		];
		$provider_label     = $provider_label_map[ $provider ] ?? strtoupper( $provider );
		// 補查與手動查詢拿不到說明文字時，用目標狀態的名稱，不要印出空白；異常沒有目標狀態，只印代碼。
		$note = \Moksafowo\Order\Note::build(
			/* translators: %s: provider label */
			sprintf( __( '%s shipping status update', 'moksa-for-woocommerce' ), $provider_label ),
			[
				__( 'Shipping status', 'moksa-for-woocommerce' ) => '' !== $desc || $is_exception ? $desc : wc_get_order_status_name( $slug ),
				__( 'Status code', 'moksa-for-woocommerce' )     => $code,
			] + ( $is_exception ? DeliveryException::note_row() : [] )
		);
		self::$noted[ $order->get_id() ] = true;
		if ( $is_exception ) {
			$order->add_order_note( $note );
			return;
		}
		// 目標狀態被關掉時硬改，WC 會把訂單改成等待付款；已退款／取消／失敗的也只記備註。
		if ( ! \Moksafowo\Modules\Shipping\Statuses\Registrar::is_usable( $slug )
			|| \Moksafowo\Modules\Shipping\Statuses\StatusGuard::is_terminal( $order->get_status() ) ) {
			$order->add_order_note( $note );
			return;
		}
		\Moksafowo\Modules\Shipping\Statuses\StatusHistory::record( $order, $slug );
		$order->update_status( $slug, $note );

		do_action( "moksafowo_shipping_status_changed_{$slug}", $order, $provider, $code );

		if ( str_starts_with( $slug, 'moksa-' ) ) {
			do_action( 'moksafowo_shipping_status_' . $slug . '_notification', $order->get_id(), $order );
		}
	}
}
