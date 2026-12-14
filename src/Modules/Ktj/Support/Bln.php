<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 嘉里大榮託運單號與溫層。
 *
 * 常溫：11 碼流水號。冷藏、冷凍：9 碼貨號＋1 碼檢查碼（前 9 碼除以 7 的餘數），共 10 碼。
 */
final class Bln {

	public const AMBIENT = '1';
	public const CHILLED = '2';
	public const FROZEN  = '3';

	/** @return array<int,string> */
	public static function temperatures(): array {
		return [ self::AMBIENT, self::CHILLED, self::FROZEN ];
	}

	public static function is_temperature( string $temperature ): bool {
		return in_array( $temperature, self::temperatures(), true );
	}

	public static function is_cold( string $temperature ): bool {
		return self::CHILLED === $temperature || self::FROZEN === $temperature;
	}

	/**
	 * 單號格式對不對（含低溫檢查碼）。
	 */
	public static function is_valid( string $bln, string $temperature ): bool {
		if ( ! self::is_temperature( $temperature ) || 1 !== preg_match( '/^[0-9]+$/', $bln ) ) {
			return false;
		}
		if ( ! self::is_cold( $temperature ) ) {
			return 11 === strlen( $bln );
		}
		if ( 10 !== strlen( $bln ) ) {
			return false;
		}
		return self::cold_check_digit( substr( $bln, 0, 9 ) ) === $bln[9];
	}

	/**
	 * 低溫貨號（9 碼）的檢查碼。
	 */
	public static function cold_check_digit( string $nine ): string {
		return (string) ( ( (int) $nine ) % 7 );
	}

	public static function temperature_label( string $temperature ): string {
		switch ( $temperature ) {
			case self::CHILLED:
				return __( 'Chilled', 'moksa-for-woocommerce' );
			case self::FROZEN:
				return __( 'Frozen', 'moksa-for-woocommerce' );
			case self::AMBIENT:
				return __( 'Ambient', 'moksa-for-woocommerce' );
			default:
				return '';
		}
	}

	private function __construct() {}
}
