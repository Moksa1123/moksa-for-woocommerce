<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Rest;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Ktj\Module;
use Moksafowo\Modules\Ktj\Shipment;
use Moksafowo\Modules\Ktj\Support\Bln;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce REST 訂單的 moksafowo_ktj 欄位：外部系統（例如 ERP）回寫託運單號。
 *
 * 權限：WooCommerce 先檢查 API 金鑰可寫、使用者可編輯這張訂單；這裡再要求 edit_shop_orders，
 * 而且只有「外部開單」模式才收。
 *
 * 驗證在 woocommerce_rest_pre_insert_shop_order_object（訂單存檔前）：不合格就回 WP_Error，
 * 整筆請求不存。WooCommerce 對 meta_data 不驗 key 和值，所以 meta_data 帶本模組的 key 一律拒絕，
 * 只能經過這個欄位寫入。
 */
final class OrderField {

	public const FIELD = 'moksafowo_ktj';

	private const META_PREFIX = '_moksafowo_ktj_';

	/** @var \WeakMap<\WP_REST_Request,true>|null 已在存檔前處理過本欄位的請求（批次的每個子請求各自一個物件）。 */
	private static ?\WeakMap $applied = null;

	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register' ] );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', [ __CLASS__, 'pre_insert' ], 10, 3 );
	}

	public static function register(): void {
		register_rest_field(
			'shop_order',
			self::FIELD,
			[
				'get_callback'    => [ __CLASS__, 'get_value' ],
				'update_callback' => [ __CLASS__, 'update_value' ],
				'schema'          => self::schema(),
			]
		);
	}

	/**
	 * @param array<string,mixed> $data 回應資料。
	 * @return array<string,mixed>|null
	 */
	public static function get_value( $data ) {
		$id    = is_array( $data ) ? absint( $data['id'] ?? 0 ) : 0;
		$order = $id ? wc_get_order( $id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$shipment = Shipment::read( $order );
		if ( '' === $shipment['status'] && [] === $shipment['history'] ) {
			return null;
		}
		return $shipment;
	}

	/**
	 * 存檔前驗證並寫進訂單物件。
	 *
	 * @param \WC_Data|\WP_Error $order   訂單物件。
	 * @param \WP_REST_Request   $request 請求。
	 * @param bool               $creating 是否為新建訂單。
	 * @return \WC_Data|\WP_Error
	 */
	public static function pre_insert( $order, $request, $creating = false ) {
		if ( ! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request ) {
			return $order;
		}
		$blocked = self::blocked_meta_key( $request['meta_data'] ?? null );
		if ( '' !== $blocked ) {
			return new \WP_Error(
				'moksafowo_ktj_meta_forbidden',
				__( 'Kerry TJ shipment data cannot be written through meta_data. Use the moksafowo_ktj field instead.', 'moksa-for-woocommerce' ),
				[ 'status' => 400 ]
			);
		}
		// 跟 WordPress 決定要不要呼叫 update_callback 用同一套讀法（JSON、表單、批次子請求的 body 都涵蓋）；
		// 送 null 等於沒帶這個欄位。
		$value = $request->get_param( self::FIELD );
		if ( null === $value ) {
			return $order;
		}
		$error = self::write( $order, $value );
		if ( $error instanceof \WP_Error ) {
			return $error;
		}
		self::applied()[ $request ] = true;
		return $order;
	}

	/**
	 * WooCommerce 存檔後才呼叫，這時訂單其他欄位已經存進去，不能在這裡才驗證、寫入，
	 * 否則驗證失敗只會留下一半的變更。這裡只確認存檔前已處理；沒有就回錯誤讓問題浮出來。
	 *
	 * @param mixed $value      欄位值。
	 * @param mixed $object     訂單物件。
	 * @param mixed $field_name 欄位名稱。
	 * @param mixed $request    請求。
	 * @return true|\WP_Error
	 */
	public static function update_value( $value, $object, $field_name = '', $request = null ) {
		if ( $request instanceof \WP_REST_Request && isset( self::applied()[ $request ] ) ) {
			return true;
		}
		Logger::error(
			'ktj',
			'rest field reached update_callback without pre_insert',
			[ 'order_id' => $object instanceof \WC_Order ? $object->get_id() : 0 ]
		);
		return new \WP_Error(
			'moksafowo_ktj_not_applied',
			__( 'The Kerry TJ shipment data was not processed before the order was saved, so it was not written. Please report this to the site administrator.', 'moksa-for-woocommerce' ),
			[ 'status' => 500 ]
		);
	}

	/** @return \WeakMap<\WP_REST_Request,true> */
	private static function applied(): \WeakMap {
		if ( null === self::$applied ) {
			self::$applied = new \WeakMap();
		}
		return self::$applied;
	}

	/**
	 * 權限、模式、驗證都過了就寫進訂單物件（不存檔）。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param mixed     $value 欄位值。
	 */
	private static function write( \WC_Order $order, $value ): ?\WP_Error {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return new \WP_Error( 'moksafowo_ktj_forbidden', __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ), [ 'status' => 403 ] );
		}
		if ( Module::MODE_EXTERNAL !== Module::mode() ) {
			return new \WP_Error( 'moksafowo_ktj_mode', __( 'This store creates Kerry TJ waybills itself, so waybill numbers cannot be written from outside.', 'moksa-for-woocommerce' ), [ 'status' => 403 ] );
		}
		$now    = time();
		$before = Shipment::read( $order );
		$result = Shipment::validate( $value, $before, $now );
		if ( ! $result['ok'] ) {
			Logger::info(
				'ktj',
				'rest write rejected',
				[
					'order_id' => $order->get_id(),
					'code'     => (string) ( $result['code'] ?? '' ),
				]
			);
			return new \WP_Error( (string) $result['code'], (string) $result['message'], [ 'status' => (int) $result['http'] ] );
		}
		Shipment::apply( $order, $result, Shipment::SOURCE_EXTERNAL, $now );
		self::note( $order, (string) $result['action'], $before );
		return null;
	}

	/**
	 * @param \WC_Order           $order  訂單。
	 * @param string              $action validate() 的動作。
	 * @param array<string,mixed> $before 寫入前的資料。
	 */
	private static function note( \WC_Order $order, string $action, array $before ): void {
		if ( 'create' === $action ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: waybill number, 2: temperature (ambient, chilled or frozen) */
					__( 'Kerry TJ waybill %1$s (%2$s) was written back by an external system.', 'moksa-for-woocommerce' ),
					(string) $order->get_meta( \Moksafowo\Order\Meta\Keys::KTJ_BLN ),
					Bln::temperature_label( (string) $order->get_meta( \Moksafowo\Order\Meta\Keys::KTJ_TEMPERATURE ) )
				)
			);
		} elseif ( 'void' === $action ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: waybill number */
					__( 'Kerry TJ waybill %s was voided by an external system.', 'moksa-for-woocommerce' ),
					(string) $before['bln']
				)
			);
		}
	}

	/**
	 * meta_data 裡第一個屬於本模組的 key；沒有回空字串。
	 *
	 * @param mixed $meta_data 請求的 meta_data。
	 */
	public static function blocked_meta_key( $meta_data ): string {
		if ( ! is_array( $meta_data ) ) {
			return '';
		}
		foreach ( $meta_data as $meta ) {
			$key = is_array( $meta ) && isset( $meta['key'] ) && is_string( $meta['key'] ) ? $meta['key'] : '';
			if ( 0 === stripos( ltrim( $key ), self::META_PREFIX ) ) {
				return $key;
			}
		}
		return '';
	}

	/** @return array<string,mixed> */
	private static function schema(): array {
		return [
			'description' => __( 'Kerry TJ shipment written back by an external system.', 'moksa-for-woocommerce' ),
			'type'        => [ 'object', 'null' ],
			'context'     => [ 'view', 'edit' ],
			'properties'  => [
				'bln'         => [ 'type' => [ 'string', 'null' ] ],
				'temperature' => [
					'type' => [ 'string', 'null' ],
					'enum' => [ Bln::AMBIENT, Bln::CHILLED, Bln::FROZEN, null ],
				],
				'status'      => [
					'type' => 'string',
					'enum' => [ Shipment::STATUS_CREATED, Shipment::STATUS_VOIDED ],
				],
				'created_at'  => [ 'type' => [ 'string', 'null' ] ],
				'ship_date'   => [ 'type' => [ 'string', 'null' ] ],
				'con'         => [ 'type' => [ 'string', 'null' ] ],
				'pieces'      => [ 'type' => [ 'integer', 'string', 'null' ] ],
				'source'      => [
					'type'     => 'string',
					'readonly' => true,
				],
				'tracking'    => [
					'type'     => [ 'object', 'null' ],
					'readonly' => true,
				],
				'history'     => [
					'type'     => 'array',
					'readonly' => true,
				],
			],
		];
	}

	private function __construct() {}
}
