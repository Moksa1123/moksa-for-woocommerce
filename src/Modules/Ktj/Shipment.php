<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj;

use Moksafowo\Modules\Ktj\Support\Bln;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 一張訂單的嘉里大榮託運資料：讀出、驗證寫入內容、寫回訂單。
 *
 * 一張訂單同時只有一個有效單號。換號要先作廢，作廢的單號移到 history。
 */
final class Shipment {

	public const STATUS_CREATED = 'created';
	public const STATUS_VOIDED  = 'voided';

	public const SOURCE_EXTERNAL = 'external';
	public const SOURCE_LOCAL    = 'local';

	/** history 最多留幾筆。 */
	private const HISTORY_MAX = 20;

	/**
	 * 訂單目前的託運資料（REST、後台、顧客頁都讀這個）。
	 *
	 * @return array<string,mixed>
	 */
	public static function read( \WC_Order $order ): array {
		$tracking = $order->get_meta( Keys::KTJ_TRACKING );
		$history  = $order->get_meta( Keys::KTJ_HISTORY );
		$pieces   = (string) $order->get_meta( Keys::KTJ_PIECES );
		return [
			'bln'         => (string) $order->get_meta( Keys::KTJ_BLN ),
			'temperature' => (string) $order->get_meta( Keys::KTJ_TEMPERATURE ),
			'status'      => (string) $order->get_meta( Keys::KTJ_STATUS ),
			'created_at'  => (string) $order->get_meta( Keys::KTJ_CREATED_AT ),
			'ship_date'   => (string) $order->get_meta( Keys::KTJ_SHIP_DATE ),
			'con'         => (string) $order->get_meta( Keys::KTJ_CON ),
			'pieces'      => '' === $pieces ? null : (int) $pieces,
			'source'      => (string) $order->get_meta( Keys::KTJ_SOURCE ),
			'tracking'    => is_array( $tracking ) && [] !== $tracking ? self::clean_tracking( $tracking ) : null,
			'history'     => is_array( $history ) ? array_values( array_filter( $history, 'is_array' ) ) : [],
		];
	}

	public static function has_active( \WC_Order $order ): bool {
		return self::STATUS_CREATED === (string) $order->get_meta( Keys::KTJ_STATUS )
			&& '' !== (string) $order->get_meta( Keys::KTJ_BLN );
	}

	/**
	 * 驗證寫入內容。不碰資料庫，單元測試直接測這裡。
	 *
	 * @param mixed               $input   外部送來的物件。
	 * @param array<string,mixed> $current read() 的結果。
	 * @param int                 $now     現在的 Unix 時間。
	 * @return array{ok:bool,code?:string,message?:string,http?:int,action?:string,data?:array<string,mixed>}
	 */
	public static function validate( $input, array $current, int $now ): array {
		if ( ! is_array( $input ) ) {
			return self::fail( 'moksafowo_ktj_invalid', __( 'The shipment data must be an object.', 'moksa-for-woocommerce' ) );
		}
		$status = isset( $input['status'] ) && is_string( $input['status'] ) ? $input['status'] : '';
		if ( self::STATUS_CREATED !== $status && self::STATUS_VOIDED !== $status ) {
			return self::fail( 'moksafowo_ktj_invalid_status', __( 'status must be "created" or "voided".', 'moksa-for-woocommerce' ) );
		}

		$active  = self::STATUS_CREATED === ( $current['status'] ?? '' ) && '' !== (string) ( $current['bln'] ?? '' );
		$bln     = isset( $input['bln'] ) && is_string( $input['bln'] ) ? trim( $input['bln'] ) : '';
		$has_bln = array_key_exists( 'bln', $input ) && null !== $input['bln'] && '' !== $bln;

		if ( self::STATUS_VOIDED === $status ) {
			// 作廢一定要指明單號：重送的舊作廢請求不能把後來寫入的新單號作廢掉。
			if ( ! $has_bln ) {
				return self::fail( 'moksafowo_ktj_invalid_bln', __( 'To void a waybill, send its waybill number in bln.', 'moksa-for-woocommerce' ) );
			}
			if ( ! $active ) {
				return [
					'ok'     => true,
					'action' => 'noop',
				];
			}
			if ( $bln !== (string) $current['bln'] ) {
				return self::fail( 'moksafowo_ktj_bln_mismatch', __( 'The waybill number does not match the active one on this order.', 'moksa-for-woocommerce' ), 409 );
			}
			return [
				'ok'     => true,
				'action' => 'void',
			];
		}

		$temperature = isset( $input['temperature'] ) && is_string( $input['temperature'] ) ? $input['temperature'] : '';
		if ( ! Bln::is_temperature( $temperature ) ) {
			return self::fail( 'moksafowo_ktj_invalid_temperature', __( 'temperature must be "1" (ambient), "2" (chilled) or "3" (frozen).', 'moksa-for-woocommerce' ) );
		}
		if ( ! Bln::is_valid( $bln, $temperature ) ) {
			return self::fail( 'moksafowo_ktj_invalid_bln', __( 'The waybill number is not valid: ambient numbers have 11 digits; chilled and frozen numbers have 10 digits with a check digit.', 'moksa-for-woocommerce' ) );
		}
		if ( $active && $bln !== (string) $current['bln'] ) {
			return self::fail( 'moksafowo_ktj_bln_exists', __( 'This order already has an active waybill number. Void it first, then send the new one.', 'moksa-for-woocommerce' ), 409 );
		}
		if ( $active && $temperature !== (string) $current['temperature'] ) {
			return self::fail( 'moksafowo_ktj_bln_exists', __( 'The temperature of an active waybill cannot change. Void it first, then send it again.', 'moksa-for-woocommerce' ), 409 );
		}

		$data = [
			'bln'         => $bln,
			'temperature' => $temperature,
		];

		if ( isset( $input['created_at'] ) && null !== $input['created_at'] && '' !== $input['created_at'] ) {
			$ts = is_string( $input['created_at'] ) ? self::parse_iso( $input['created_at'] ) : null;
			if ( null === $ts ) {
				return self::fail( 'moksafowo_ktj_invalid_created_at', __( 'created_at must be ISO 8601 with a time zone, for example 2026-12-11T14:30:00+08:00.', 'moksa-for-woocommerce' ) );
			}
			$data['created_at'] = gmdate( 'Y-m-d\TH:i:s\Z', $ts );
		} elseif ( ! $active || '' === (string) ( $current['created_at'] ?? '' ) ) {
			$data['created_at'] = gmdate( 'Y-m-d\TH:i:s\Z', $now );
		}

		if ( isset( $input['ship_date'] ) && null !== $input['ship_date'] && '' !== $input['ship_date'] ) {
			$ship_date = is_string( $input['ship_date'] ) ? $input['ship_date'] : '';
			if ( 1 !== preg_match( '/^([0-9]{4})([0-9]{2})([0-9]{2})$/', $ship_date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return self::fail( 'moksafowo_ktj_invalid_ship_date', __( 'ship_date must be a date in yyyyMMdd format.', 'moksa-for-woocommerce' ) );
			}
			$data['ship_date'] = $ship_date;
		}

		if ( isset( $input['con'] ) && null !== $input['con'] && '' !== $input['con'] ) {
			$con = is_string( $input['con'] ) ? $input['con'] : '';
			$max = Bln::is_cold( $temperature ) ? 10 : 12;
			if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $con ) || strlen( $con ) > $max ) {
				return self::fail(
					'moksafowo_ktj_invalid_con',
					/* translators: %d: maximum length */
					sprintf( __( 'con must be letters, digits, "-" or "_", at most %d characters.', 'moksa-for-woocommerce' ), $max )
				);
			}
			$data['con'] = $con;
		}

		if ( isset( $input['pieces'] ) && null !== $input['pieces'] ) {
			$pieces = $input['pieces'];
			if ( is_string( $pieces ) && 1 === preg_match( '/^[0-9]{1,3}$/', $pieces ) ) {
				$pieces = (int) $pieces;
			}
			if ( ! is_int( $pieces ) || $pieces < 1 || $pieces > 999 ) {
				return self::fail( 'moksafowo_ktj_invalid_pieces', __( 'pieces must be a whole number from 1 to 999.', 'moksa-for-woocommerce' ) );
			}
			$data['pieces'] = $pieces;
		}

		return [
			'ok'     => true,
			'action' => $active ? 'update' : 'create',
			'data'   => $data,
		];
	}

	/**
	 * 把 validate() 通過的結果寫進訂單（呼叫端負責 save）。
	 *
	 * @param \WC_Order           $order  訂單。
	 * @param array<string,mixed> $result validate() 的結果。
	 * @param string              $source 來源（external／local）。
	 * @param int                 $now    現在的 Unix 時間。
	 */
	public static function apply( \WC_Order $order, array $result, string $source, int $now ): void {
		$action = (string) ( $result['action'] ?? '' );
		if ( 'void' === $action ) {
			self::void( $order, $now );
			return;
		}
		if ( 'create' !== $action && 'update' !== $action ) {
			return;
		}
		$data = (array) ( $result['data'] ?? [] );
		$order->update_meta_data( Keys::KTJ_BLN, (string) $data['bln'] );
		$order->update_meta_data( Keys::KTJ_TEMPERATURE, (string) $data['temperature'] );
		$order->update_meta_data( Keys::KTJ_STATUS, self::STATUS_CREATED );
		$order->update_meta_data( Keys::KTJ_SOURCE, $source );
		$map = [
			'created_at' => Keys::KTJ_CREATED_AT,
			'ship_date'  => Keys::KTJ_SHIP_DATE,
			'con'        => Keys::KTJ_CON,
			'pieces'     => Keys::KTJ_PIECES,
		];
		foreach ( $map as $field => $key ) {
			if ( array_key_exists( $field, $data ) ) {
				$order->update_meta_data( $key, (string) $data[ $field ] );
			}
		}
		if ( 'create' === $action ) {
			$order->delete_meta_data( Keys::KTJ_TRACKING );
			$order->update_meta_data( Keys::KTJ_OPEN, '1' );
		}
	}

	/** 作廢目前單號：移進 history，清掉單號與貨況。 */
	public static function void( \WC_Order $order, int $now ): void {
		$bln = (string) $order->get_meta( Keys::KTJ_BLN );
		if ( '' !== $bln ) {
			$history   = $order->get_meta( Keys::KTJ_HISTORY );
			$history   = is_array( $history ) ? array_values( array_filter( $history, 'is_array' ) ) : [];
			$history[] = [
				'bln'         => $bln,
				'temperature' => (string) $order->get_meta( Keys::KTJ_TEMPERATURE ),
				'voided_at'   => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			];
			$order->update_meta_data( Keys::KTJ_HISTORY, array_slice( $history, -self::HISTORY_MAX ) );
		}
		$order->update_meta_data( Keys::KTJ_STATUS, self::STATUS_VOIDED );
		foreach ( [ Keys::KTJ_BLN, Keys::KTJ_TEMPERATURE, Keys::KTJ_CREATED_AT, Keys::KTJ_SHIP_DATE, Keys::KTJ_CON, Keys::KTJ_PIECES, Keys::KTJ_TRACKING, Keys::KTJ_OPEN, Keys::KTJ_PAYLOAD ] as $key ) {
			$order->delete_meta_data( $key );
		}
	}

	/**
	 * ISO 8601 含時區 → Unix 時間；格式不對或沒時區回 null。
	 */
	public static function parse_iso( string $value ): ?int {
		if ( 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]+)?(Z|[+-][0-9]{2}:[0-9]{2})$/', $value ) ) {
			return null;
		}
		try {
			$dt = new \DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}
		$errors = \DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return null;
		}
		return $dt->getTimestamp();
	}

	/**
	 * @param array<string,mixed> $tracking 存著的貨況。
	 * @return array<string,mixed>
	 */
	private static function clean_tracking( array $tracking ): array {
		return [
			'code'       => (string) ( $tracking['code'] ?? '' ),
			'text'       => (string) ( $tracking['text'] ?? '' ),
			'type'       => (int) ( $tracking['type'] ?? 0 ),
			'station'    => (string) ( $tracking['station'] ?? '' ),
			'time'       => (string) ( $tracking['time'] ?? '' ),
			'checked_at' => (string) ( $tracking['checked_at'] ?? '' ),
			'status'     => (string) ( $tracking['status'] ?? '' ),
			'returning'  => ! empty( $tracking['returning'] ),
			'delivered'  => ! empty( $tracking['delivered'] ),
			'final'      => ! empty( $tracking['final'] ),
		];
	}

	/**
	 * @return array{ok:false,code:string,message:string,http:int}
	 */
	private static function fail( string $code, string $message, int $http = 400 ): array {
		return [
			'ok'      => false,
			'code'    => $code,
			'message' => $message,
			'http'    => $http,
		];
	}

	private function __construct() {}
}
