<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * 解析嘉里大榮貨況回應：每個單號取最新一筆認得的貨況，判斷送達、是否不用再查。
 *
 * 代碼對照以外部系統（ERP）那份為準，這裡照抄；改這裡的代碼表要同步通知外部系統，反之亦然（對照表在設計文件）。
 * - 三張表：常溫正物流（StatusCodeType 1）、常溫逆物流（2）、低溫（回應沒有 type，記成 0）。
 * - 值是共用貨態；null＝只留在歷程、不改貨態；表上沒有的代碼一律不參加判斷。
 * - 同一秒有多筆：貨態排名高的優先，排名一樣取後面那筆。
 * - 出現過「退回中」之後的「送達」不算送達，繼續查到已退回（77、C1）為止。
 */
final class Parser {

	public const TYPE_COLD    = 0;
	public const TYPE_FORWARD = 1;
	public const TYPE_REVERSE = 2;

	public const PICKED_UP        = 'PICKED_UP';
	public const IN_TRANSIT       = 'IN_TRANSIT';
	public const OUT_FOR_DELIVERY = 'OUT_FOR_DELIVERY';
	public const EXCEPTION        = 'EXCEPTION';
	public const DELIVERED        = 'DELIVERED';
	public const RETURNING        = 'RETURNING';
	public const RETURNED         = 'RETURNED';

	/** 同一秒多筆時比較用。 */
	private const RANK = [
		self::PICKED_UP        => 10,
		self::IN_TRANSIT       => 20,
		self::OUT_FOR_DELIVERY => 30,
		self::EXCEPTION        => 35,
		self::DELIVERED        => 40,
		self::RETURNING        => 50,
		self::RETURNED         => 60,
	];

	/**
	 * 不用再查的異常（貨態仍是 EXCEPTION，只影響要不要繼續查）：常溫正物流 64 丟棄、逆物流 C2 取消結案。
	 */
	private const STOP = [
		self::TYPE_FORWARD => [ '64' ],
		self::TYPE_REVERSE => [ 'C2' ],
		self::TYPE_COLD    => [],
	];

	/** 附錄 A：常溫正物流。 */
	private const FORWARD = [
		'00' => self::EXCEPTION,
		'01' => self::PICKED_UP,
		'02' => self::DELIVERED,
		'03' => self::IN_TRANSIT,
		'04' => null,
		'05' => self::EXCEPTION,
		'06' => self::EXCEPTION,
		'08' => self::EXCEPTION,
		'09' => self::DELIVERED,
		'10' => self::EXCEPTION,
		'11' => self::EXCEPTION,
		'12' => self::EXCEPTION,
		'13' => self::EXCEPTION,
		'14' => self::EXCEPTION,
		'15' => self::EXCEPTION,
		'16' => self::EXCEPTION,
		'17' => self::EXCEPTION,
		'18' => self::EXCEPTION,
		'19' => self::OUT_FOR_DELIVERY,
		'22' => self::EXCEPTION,
		'24' => self::OUT_FOR_DELIVERY,
		'25' => self::IN_TRANSIT,
		'26' => self::EXCEPTION,
		'29' => self::EXCEPTION,
		'30' => self::DELIVERED,
		'31' => self::IN_TRANSIT,
		'32' => self::EXCEPTION,
		'33' => self::IN_TRANSIT,
		'34' => self::EXCEPTION,
		'35' => self::EXCEPTION,
		'36' => self::DELIVERED,
		'37' => self::IN_TRANSIT,
		'38' => self::DELIVERED,
		'39' => self::IN_TRANSIT,
		'40' => self::EXCEPTION,
		'41' => self::IN_TRANSIT,
		'42' => self::EXCEPTION,
		'43' => self::EXCEPTION,
		'45' => self::IN_TRANSIT,
		'46' => self::EXCEPTION,
		'49' => self::PICKED_UP,
		'50' => self::EXCEPTION,
		'51' => self::IN_TRANSIT,
		'52' => self::IN_TRANSIT,
		'53' => self::RETURNING,
		'54' => self::IN_TRANSIT,
		'55' => self::IN_TRANSIT,
		'56' => self::IN_TRANSIT,
		'57' => self::IN_TRANSIT,
		'58' => self::RETURNING,
		'59' => self::IN_TRANSIT,
		'62' => self::DELIVERED,
		'63' => null,
		'64' => self::EXCEPTION,
		'65' => self::RETURNING,
		'66' => self::EXCEPTION,
		'67' => self::RETURNING,
		'68' => null,
		'69' => self::EXCEPTION,
		'72' => self::OUT_FOR_DELIVERY,
		'73' => self::OUT_FOR_DELIVERY,
		'74' => self::OUT_FOR_DELIVERY,
		'75' => self::IN_TRANSIT,
		'76' => self::IN_TRANSIT,
		'77' => self::RETURNED,
		'78' => self::DELIVERED,
		'79' => self::EXCEPTION,
		'82' => self::EXCEPTION,
		'83' => self::IN_TRANSIT,
		'84' => self::IN_TRANSIT,
		'85' => self::IN_TRANSIT,
		'86' => self::IN_TRANSIT,
		'87' => self::IN_TRANSIT,
		'88' => self::OUT_FOR_DELIVERY,
		'89' => self::EXCEPTION,
		'90' => self::IN_TRANSIT,
		'91' => self::IN_TRANSIT,
		'92' => self::IN_TRANSIT,
		'93' => self::IN_TRANSIT,
		'94' => self::IN_TRANSIT,
		'95' => self::IN_TRANSIT,
		'96' => self::EXCEPTION,
		'97' => self::RETURNING,
		'99' => self::IN_TRANSIT,
		'A1' => null,
		'A2' => self::IN_TRANSIT,
		'A3' => self::IN_TRANSIT,
		'A4' => self::EXCEPTION,
		'B1' => self::OUT_FOR_DELIVERY,
		'B2' => self::EXCEPTION,
		'B3' => self::EXCEPTION,
		'F0' => self::IN_TRANSIT,
		'F1' => self::OUT_FOR_DELIVERY,
		'F2' => self::EXCEPTION,
		'F3' => self::EXCEPTION,
	];

	/** 附錄 B：常溫逆物流（退貨取件）。 */
	private const REVERSE = [
		'01' => self::EXCEPTION,
		'02' => self::RETURNING,
		'03' => self::RETURNING,
		'04' => null,
		'05' => self::EXCEPTION,
		'06' => self::EXCEPTION,
		'07' => self::EXCEPTION,
		'08' => self::EXCEPTION,
		'09' => self::EXCEPTION,
		'99' => null,
		'C1' => self::RETURNED,
		'C2' => self::EXCEPTION,
		'D1' => null,
		'D2' => null,
		'P1' => null,
		'P2' => self::RETURNING,
	];

	/** 附錄 C：低溫（冷藏、冷凍）。 */
	private const COLD = [
		'13' => self::PICKED_UP,
		'15' => self::IN_TRANSIT,
		'22' => self::PICKED_UP,
		'38' => self::IN_TRANSIT,
		'40' => self::IN_TRANSIT,
		'41' => self::IN_TRANSIT,
		'43' => self::IN_TRANSIT,
		'47' => self::IN_TRANSIT,
		'53' => self::IN_TRANSIT,
		'54' => self::IN_TRANSIT,
		'58' => self::IN_TRANSIT,
		'63' => self::IN_TRANSIT,
		'71' => self::OUT_FOR_DELIVERY,
		'73' => self::OUT_FOR_DELIVERY,
		'8E' => self::EXCEPTION,
		'80' => self::EXCEPTION,
		'81' => self::EXCEPTION,
		'82' => self::EXCEPTION,
		'83' => self::EXCEPTION,
		'84' => self::EXCEPTION,
		'85' => self::RETURNING,
		'86' => self::EXCEPTION,
		'87' => self::EXCEPTION,
		'88' => self::EXCEPTION,
		'89' => self::EXCEPTION,
		'90' => self::DELIVERED,
		'91' => self::DELIVERED,
		'92' => self::DELIVERED,
		'93' => self::RETURNING,
		'94' => self::IN_TRANSIT,
		'95' => self::IN_TRANSIT,
		'96' => self::EXCEPTION,
		'97' => self::EXCEPTION,
	];

	/**
	 * 代碼的共用貨態；null＝不改貨態（含表上沒有的代碼，見 is_known()）。
	 */
	public static function status( int $type, string $code ): ?string {
		$table = self::table( $type );
		$code  = strtoupper( trim( $code ) );
		return array_key_exists( $code, $table ) ? $table[ $code ] : null;
	}

	public static function is_known( int $type, string $code ): bool {
		return array_key_exists( strtoupper( trim( $code ) ), self::table( $type ) );
	}

	/** @return array<string,string|null> */
	private static function table( int $type ): array {
		if ( self::TYPE_COLD === $type ) {
			return self::COLD;
		}
		return self::TYPE_REVERSE === $type ? self::REVERSE : self::FORWARD;
	}

	/**
	 * @param array<string,mixed> $body 貨況 API 回應。
	 * @param bool                $cold 是否為低溫查詢。
	 * @return array<string,array<string,mixed>|null> 單號 => 最新貨況；有查到單號但沒有認得的貨況時為 null。
	 */
	public static function latest( array $body, bool $cold ): array {
		$out = [];
		foreach ( (array) ( $body['Result'] ?? [] ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$bln = self::str( $row['BLN'] ?? '' );
			if ( '' === $bln ) {
				continue;
			}
			$best         = null;
			$best_key     = '';
			$first_return = null;
			foreach ( (array) ( $row['CargoTracing'] ?? [] ) as $ev ) {
				if ( ! is_array( $ev ) ) {
					continue;
				}
				$date = self::str( $ev['Date'] ?? '' );
				$time = self::str( $ev['Time'] ?? '' );
				if ( 1 !== preg_match( '/^[0-9]{8}$/', $date ) ) {
					continue;
				}
				if ( 1 !== preg_match( '/^[0-9]{6}$/', $time ) ) {
					$time = '000000';
				}
				$type   = $cold ? self::TYPE_COLD : ( 2 === (int) ( $ev['StatusCodeType'] ?? 1 ) ? self::TYPE_REVERSE : self::TYPE_FORWARD );
				$code   = strtoupper( self::str( $ev['StatusCode'] ?? '' ) );
				$status = self::status( $type, $code );
				if ( null === $status ) {
					continue;
				}
				$key = $date . $time;
				if ( self::RETURNING === $status && ( null === $first_return || $key < $first_return ) ) {
					$first_return = $key;
				}
				if ( null !== $best ) {
					if ( $key < $best_key ) {
						continue;
					}
					if ( $key === $best_key && self::RANK[ $status ] < self::RANK[ (string) $best['status'] ] ) {
						continue;
					}
				}
				$best_key = $key;
				$best     = [
					'code'    => $code,
					'text'    => self::str( $ev['Status'] ?? '' ),
					'type'    => $type,
					'status'  => $status,
					'station' => self::str( $ev['Station'] ?? '' ),
					'time'    => self::taipei_to_utc( $date, $time ),
				];
			}
			if ( null !== $best ) {
				$after_return      = self::DELIVERED === $best['status'] && null !== $first_return && $first_return <= $best_key;
				$best['returning'] = null !== $first_return && self::RETURNED !== $best['status'];
				$best['delivered'] = self::DELIVERED === $best['status'] && ! $after_return;
				$best['final']     = $best['delivered']
					|| self::RETURNED === $best['status']
					|| in_array( $best['code'], self::STOP[ $best['type'] ] ?? [], true );
			}
			$out[ $bln ] = $best;
		}
		return $out;
	}

	/**
	 * 貨況時間是台灣時間（yyyyMMdd、HHmmss），轉成 UTC ISO 8601。
	 */
	public static function taipei_to_utc( string $date, string $time ): string {
		$dt = \DateTimeImmutable::createFromFormat( '!YmdHis', $date . $time, new \DateTimeZone( 'Asia/Taipei' ) );
		if ( false === $dt ) {
			return '';
		}
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/** 回應欄位只取純文字，長度設上限。 */
	private static function str( $value ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		$value = (string) preg_replace( '/[\x00-\x1F\x7F<>]/u', '', $value );
		return mb_substr( $value, 0, 60 );
	}

	private function __construct() {}
}
