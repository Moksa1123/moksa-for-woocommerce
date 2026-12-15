<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Support;

use Moksafowo\Modules\Shared\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * 嘉里大榮申請到的託運單號區間：常溫 11 碼流水號；低溫 9 碼貨號（單號再加 1 碼檢查碼）。
 *
 * 取號上鎖、照順序往後拿，拿過的號碼不再發（上傳失敗也一樣），所以兩張訂單不會拿到同一號。
 */
final class Range {

	public const AMBIENT = 'ambient';
	public const COLD    = 'cold';

	private const LOCK = 'moksafowo_lock_ktj_range';

	/** @var array<string,array{start:string,end:string,next:string,digits:int}> */
	private const OPTIONS = [
		self::AMBIENT => [
			'start'  => 'moksafowo_ktj_range_start',
			'end'    => 'moksafowo_ktj_range_end',
			'next'   => 'moksafowo_ktj_range_next',
			'digits' => 11,
		],
		self::COLD    => [
			'start'  => 'moksafowo_ktj_cold_range_start',
			'end'    => 'moksafowo_ktj_cold_range_end',
			'next'   => 'moksafowo_ktj_cold_range_next',
			'digits' => 9,
		],
	];

	public static function kind_for( string $temperature ): string {
		return Bln::is_cold( $temperature ) ? self::COLD : self::AMBIENT;
	}

	public static function digits( string $kind ): int {
		return self::OPTIONS[ $kind ]['digits'] ?? 11;
	}

	/** 設定頁存檔用：只收空白或對的位數。 */
	public static function is_valid_number( string $value, string $kind ): bool {
		return 1 === preg_match( '/^[0-9]{' . self::digits( $kind ) . '}$/', $value );
	}

	/**
	 * 區間現況。
	 *
	 * @return array{ok:bool,start:string,end:string,next:string,remaining:int,error?:string}
	 */
	public static function status( string $kind ): array {
		$o     = self::OPTIONS[ $kind ] ?? self::OPTIONS[ self::AMBIENT ];
		$start = trim( (string) get_option( $o['start'], '' ) );
		$end   = trim( (string) get_option( $o['end'], '' ) );
		return self::evaluate( $start, $end, self::stored_next( $o['next'], $start, $end ), $kind );
	}

	/**
	 * 這個區間接下來要發的號碼。換回用過的區間、改起號或迄號，都會跳過已經發過的號碼，不會重發。
	 */
	private static function stored_next( string $option, string $start, string $end ): string {
		$value = get_option( $option, [] );
		return self::resolve_next( is_array( $value ) ? $value : [ $value ], $start, $end );
	}

	/**
	 * 純計算，單元測試直接測。
	 *
	 * 記錄的鍵是「起號-迄號」、值是那段發到的下一號，所以每筆記錄代表一段已發號碼（起號～下一號－1）。
	 * 從起號開始，碰到落在已發號碼裡的就跳到那段的下一號，一直到沒發過為止；超過迄號就回傳迄號＋1（用完）。
	 * 沒有鍵的舊資料只當「下一號」候選。
	 *
	 * @param array<int|string,mixed> $map 記過的下一號。
	 */
	public static function resolve_next( array $map, string $start, string $end ): string {
		if ( 1 !== preg_match( '/^[0-9]{1,12}$/', $start ) || 1 !== preg_match( '/^[0-9]{1,12}$/', $end ) ) {
			return '';
		}
		$used = [];
		foreach ( $map as $key => $next ) {
			$next = trim( (string) $next );
			if ( 1 === preg_match( '/^([0-9]{1,12})-[0-9]{1,12}$/', (string) $key, $m ) && 1 === preg_match( '/^[0-9]{1,12}$/', $next ) && (int) $next > (int) $m[1] ) {
				$used[] = [ (int) $m[1], (int) $next - 1 ];
			}
		}
		$picked    = self::pick_next( array_values( $map ), $start, $end );
		$candidate = '' !== $picked ? (int) $picked : (int) $start;
		do {
			$moved = false;
			foreach ( $used as [ $from, $to ] ) {
				if ( $candidate >= $from && $candidate <= $to ) {
					$candidate = $to + 1;
					$moved     = true;
				}
			}
		} while ( $moved && $candidate <= (int) $end );
		if ( $candidate <= (int) $start ) {
			return '';
		}
		$width = max( strlen( $start ), strlen( $end ) );
		return str_pad( (string) min( $candidate, (int) $end + 1 ), $width, '0', STR_PAD_LEFT );
	}

	/**
	 * 純計算，單元測試直接測。
	 *
	 * @param array<int,mixed> $candidates 記過的下一號。
	 */
	public static function pick_next( array $candidates, string $start, string $end ): string {
		if ( 1 !== preg_match( '/^[0-9]{1,12}$/', $start ) || 1 !== preg_match( '/^[0-9]{1,12}$/', $end ) ) {
			return '';
		}
		$best = '';
		foreach ( $candidates as $c ) {
			$c = trim( (string) $c );
			if ( 1 === preg_match( '/^[0-9]{1,12}$/', $c ) && (int) $c > (int) $start && (int) $c <= (int) $end + 1 && ( '' === $best || (int) $c > (int) $best ) ) {
				$best = $c;
			}
		}
		return $best;
	}

	/**
	 * 純計算（不碰資料庫），單元測試直接測。
	 *
	 * @return array{ok:bool,start:string,end:string,next:string,remaining:int,error?:string}
	 */
	public static function evaluate( string $start, string $end, string $next, string $kind ): array {
		$out = [
			'ok'        => false,
			'start'     => $start,
			'end'       => $end,
			'next'      => '',
			'remaining' => 0,
		];
		if ( '' === $start || '' === $end ) {
			$out['error'] = 'missing';
			return $out;
		}
		if ( ! self::is_valid_number( $start, $kind ) || ! self::is_valid_number( $end, $kind ) ) {
			$out['error'] = 'format';
			return $out;
		}
		if ( (int) $start > (int) $end ) {
			$out['error'] = 'order';
			return $out;
		}
		// 「下一號」只在這個區間裡（或剛好用完、等於最後一號＋1）才接著用；換成別的區間就從頭拿。
		$candidate = (int) $start;
		if ( 1 === preg_match( '/^[0-9]{1,12}$/', $next ) && (int) $next > (int) $start && (int) $next <= (int) $end + 1 ) {
			$candidate = (int) $next;
		}
		if ( $candidate > (int) $end ) {
			$out['error'] = 'used_up';
			return $out;
		}
		$out['ok']        = true;
		$out['next']      = str_pad( (string) $candidate, self::digits( $kind ), '0', STR_PAD_LEFT );
		$out['remaining'] = (int) $end - $candidate + 1;
		return $out;
	}

	/**
	 * 拿下一個號碼並往後推。回傳完整託運單號（低溫已加檢查碼），區間沒設或用完回 WP_Error。
	 *
	 * @return string|\WP_Error
	 */
	public static function take( string $temperature ) {
		$kind = self::kind_for( $temperature );
		if ( ! Lock::acquire_wait( self::LOCK, 30, 20, 250 ) ) {
			return new \WP_Error( 'moksafowo_ktj_range_busy', __( 'Another waybill is being created right now. Please try again in a moment.', 'moksa-for-woocommerce' ) );
		}
		try {
			$status = self::status( $kind );
			if ( ! $status['ok'] ) {
				return new \WP_Error( 'moksafowo_ktj_range_' . ( $status['error'] ?? 'missing' ), self::error_message( $kind, (string) ( $status['error'] ?? 'missing' ) ) );
			}
			$number = $status['next'];
			$after  = str_pad( (string) ( (int) $number + 1 ), self::digits( $kind ), '0', STR_PAD_LEFT );
			$option = self::OPTIONS[ $kind ]['next'];
			$map    = get_option( $option, [] );
			$map    = is_array( $map ) ? $map : [];
			$map[ $status['start'] . '-' . $status['end'] ] = $after;
			update_option( $option, $map, false );
			return self::COLD === $kind ? $number . Bln::cold_check_digit( $number ) : $number;
		} finally {
			Lock::release( self::LOCK );
		}
	}

	public static function error_message( string $kind, string $error ): string {
		$cold = self::COLD === $kind;
		switch ( $error ) {
			case 'used_up':
				return $cold
					? __( 'The chilled/frozen waybill range is used up. Apply for a new range with Kerry TJ and enter it in the settings.', 'moksa-for-woocommerce' )
					: __( 'The ambient waybill range is used up. Apply for a new range with Kerry TJ and enter it in the settings.', 'moksa-for-woocommerce' );
			case 'format':
			case 'order':
				return $cold
					? __( 'The chilled/frozen waybill range in the settings is not valid: enter 9-digit numbers, the first one not larger than the last.', 'moksa-for-woocommerce' )
					: __( 'The ambient waybill range in the settings is not valid: enter 11-digit numbers, the first one not larger than the last.', 'moksa-for-woocommerce' );
			default:
				return $cold
					? __( 'Enter the chilled/frozen waybill range from Kerry TJ in the settings before creating chilled or frozen waybills.', 'moksa-for-woocommerce' )
					: __( 'Enter the ambient waybill range from Kerry TJ in the settings before creating waybills.', 'moksa-for-woocommerce' );
		}
	}

	/**
	 * 設定頁存檔：位數不對就不存，留原值並顯示錯誤。
	 *
	 * @param mixed               $value  消毒後的值。
	 * @param array<string,mixed> $option 欄位定義。
	 * @return mixed
	 */
	public static function sanitize_setting( $value, $option ) {
		self::$saving = true;

		$id    = (string) ( $option['id'] ?? '' );
		$kind  = str_contains( $id, '_cold_' ) ? self::COLD : self::AMBIENT;
		$value = preg_replace( '/\s+/', '', (string) $value ) ?? '';
		if ( '' === $value || self::is_valid_number( $value, $kind ) ) {
			return $value;
		}
		if ( class_exists( '\WC_Admin_Settings' ) ) {
			\WC_Admin_Settings::add_error(
				self::COLD === $kind
					? __( 'Chilled/frozen waybill numbers must be 9 digits (without the check digit). The old value was kept.', 'moksa-for-woocommerce' )
					: __( 'Ambient waybill numbers must be 11 digits. The old value was kept.', 'moksa-for-woocommerce' )
			);
		}
		return (string) get_option( $id, '' );
	}

	/** @var bool 這次存檔有沒有送出區間欄位。 */
	private static bool $saving = false;

	/**
	 * 區間存好後，號碼已經全部發過（例如迄號改到已發號碼以下）就馬上在設定頁說，不等開單才發現。
	 * 已發過的號碼一律不會再發。
	 */
	public static function after_save(): void {
		if ( ! self::$saving || ! class_exists( '\WC_Admin_Settings' ) ) {
			return;
		}
		foreach ( array_keys( self::OPTIONS ) as $kind ) {
			$status = self::status( $kind );
			if ( 'used_up' === ( $status['error'] ?? '' ) ) {
				\WC_Admin_Settings::add_error( self::error_message( $kind, 'used_up' ) );
			}
		}
	}

	/** @return array<int,string> 設定欄位 id。 */
	public static function setting_ids(): array {
		$ids = [];
		foreach ( self::OPTIONS as $o ) {
			$ids[] = $o['start'];
			$ids[] = $o['end'];
		}
		return $ids;
	}

	private function __construct() {}
}
