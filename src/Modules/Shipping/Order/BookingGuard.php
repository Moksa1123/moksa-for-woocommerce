<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Order;

use Moksafowo\Modules\Shared\FreshOrder;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 建物流單的共用保護：同一張訂單同時只有一個請求在建，結果不明時不再建第二張。
 * 送出前先記下單號，拿到明確答覆才清掉；還在的話要店家到物流商後台查過，再從訂單動作放行。
 */
final class BookingGuard {

	private const ACTION = 'moksafowo_shipment_not_booked';

	// 分溫層時一次會送好幾個請求，每個最多等 45 秒。
	private const LOCK_TIMEOUT = 300;

	private const LABELS = [
		'ecpay'    => 'ECPay',
		'newebpay' => 'NewebPay',
		'payuni'   => 'PAYUNi',
		'smilepay' => 'SmilePay',
	];

	public static function init(): void {
		add_filter( 'woocommerce_order_actions', [ self::class, 'add_action' ], 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION, [ self::class, 'release' ] );
	}

	/**
	 * @param \WC_Order $order    訂單。
	 * @param string    $provider 物流商代號。
	 * @param callable  $book     收到重讀過的訂單，回 [ 'ok' => bool, 'message' => string, … ]。
	 */
	public static function run( \WC_Order $order, string $provider, callable $book ): array {
		$lock = 'moksafowo_booking_' . $provider . '_' . $order->get_id();
		if ( ! Lock::acquire( $lock, self::LOCK_TIMEOUT ) ) {
			return [
				'ok'      => false,
				'message' => __( 'A shipment for this order is already being created. Wait a moment, then reload the page.', 'moksa-for-woocommerce' ),
			];
		}
		try {
			$fresh  = FreshOrder::get( $order );
			$row    = self::pending( $fresh, $provider );
			$result = $row
				? [
					'ok'      => false,
					'message' => self::message( $provider, $row ),
				]
				: (array) $book( $fresh );
			// 呼叫端的物件跟著重讀，之後再存檔才不會寫回建單前的舊值。
			$order->read_meta_data( true );
			return $result;
		} finally {
			Lock::release( $lock );
		}
	}

	/** 送出前呼叫。 */
	public static function begin( \WC_Order $order, string $provider, string $number ): void {
		$rows              = self::rows( $order );
		$rows[ $provider ] = [
			'no' => $number,
			'at' => time(),
		];
		self::store( $order, $rows );
	}

	/** 拿到明確答覆後呼叫。 */
	public static function clear( \WC_Order $order, string $provider ): void {
		$rows = self::rows( $order );
		if ( isset( $rows[ $provider ] ) ) {
			unset( $rows[ $provider ] );
			self::store( $order, $rows );
		}
	}

	/** 結果不明：保留紀錄、寫備註（呼叫端自己會寫就關掉），回給店家看的說明。 */
	public static function hold( \WC_Order $order, string $provider, bool $note = true ): string {
		$message = self::message( $provider, self::pending( $order, $provider ) );
		if ( $note ) {
			$order->add_order_note( $message );
		}
		return $message;
	}

	/** 這次連線看不出對方有沒有收下：沒有回應、逾時、對方系統錯誤。 */
	public static function unclear_response( $response ): bool {
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		return 200 !== $code && \Moksafowo\Modules\Shared\Invoice\PendingAllowance::http_unclear( $code );
	}

	/** @return array{}|array{no:string,at:int} */
	public static function pending( \WC_Order $order, string $provider ): array {
		return self::rows( $order )[ $provider ] ?? [];
	}

	public static function add_action( $actions, $order = null ) {
		if ( is_array( $actions ) && $order instanceof \WC_Order && self::rows( $order ) ) {
			$actions[ self::ACTION ] = __( 'Shipment was not created: allow creating it again', 'moksa-for-woocommerce' );
		}
		return $actions;
	}

	/** 店家查過物流商後台、確定沒有那張單，放行重建。 */
	public static function release( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$rows = self::rows( $order );
		if ( ! $rows ) {
			return;
		}
		// 速買配黑貓上次取的序號也不再用。
		$order->delete_meta_data( Keys::SMILEPAY_SHIPPING_SERIALS );
		self::store( $order, [] );
		$order->add_order_note(
			sprintf(
				/* translators: 1: user name, 2: shipment numbers */
				__( '%1$s checked that shipment %2$s was not created. It can be created again.', 'moksa-for-woocommerce' ),
				wp_get_current_user()->display_name,
				implode( ', ', array_column( $rows, 'no' ) )
			)
		);
	}

	private static function message( string $provider, array $row ): string {
		return sprintf(
			/* translators: 1: shipping service name, 2: shipment number */
			__( '%1$s did not confirm shipment %2$s, so it may or may not have been created. Look it up in the %1$s dashboard. If it is there, send the parcel with it and do not create another. If it is not there, choose "Shipment was not created: allow creating it again" under Order actions.', 'moksa-for-woocommerce' ),
			self::LABELS[ $provider ] ?? $provider,
			(string) ( $row['no'] ?? '' )
		);
	}

	private static function rows( \WC_Order $order ): array {
		$rows = $order->get_meta( Keys::SHIPMENT_PENDING );
		return is_array( $rows ) ? $rows : [];
	}

	/** 只寫這一個欄位，不動建單途中物流通知寫入的其他欄位。 */
	private static function store( \WC_Order $order, array $rows ): void {
		if ( $rows ) {
			$order->update_meta_data( Keys::SHIPMENT_PENDING, $rows );
		} else {
			$order->delete_meta_data( Keys::SHIPMENT_PENDING );
		}
		$order->save_meta_data();
	}

	private function __construct() {}
}
