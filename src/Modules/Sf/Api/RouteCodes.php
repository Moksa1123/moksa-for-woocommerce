<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf\Api;

defined( 'ABSPATH' ) || exit;

/**
 * 順豐路由操作碼（opCode）→ 共用貨態。只歸類台灣本島件會遇到、意思明確的代碼；
 * 清關、航空、倉儲類只記歷程。表外的新代碼回 UNKNOWN，呼叫端記警告、不改訂單狀態。
 * 只有 80 算送達。
 */
final class RouteCodes {

	public const PICKED_UP        = 'PICKED_UP';
	public const IN_TRANSIT       = 'IN_TRANSIT';
	public const OUT_FOR_DELIVERY = 'OUT_FOR_DELIVERY';
	public const DELIVERED        = 'DELIVERED';
	public const EXCEPTION        = 'EXCEPTION';
	public const RETURNING        = 'RETURNING';
	public const HISTORY          = 'HISTORY';
	public const UNKNOWN          = 'UNKNOWN';

	private const MAP = [
		'50'   => self::PICKED_UP,
		'54'   => self::PICKED_UP,
		'43'   => self::PICKED_UP,
		'655'  => self::PICKED_UP,
		'700'  => self::PICKED_UP,
		'950'  => self::PICKED_UP,
		'30'   => self::IN_TRANSIT,
		'31'   => self::IN_TRANSIT,
		'302'  => self::IN_TRANSIT,
		'304'  => self::IN_TRANSIT,
		'36'   => self::IN_TRANSIT,
		'46'   => self::IN_TRANSIT,
		'47'   => self::IN_TRANSIT,
		'634'  => self::IN_TRANSIT,
		'845'  => self::IN_TRANSIT,
		'830'  => self::IN_TRANSIT,
		'831'  => self::IN_TRANSIT,
		'130'  => self::IN_TRANSIT,
		'642'  => self::IN_TRANSIT,
		'643'  => self::IN_TRANSIT,
		'44'   => self::OUT_FOR_DELIVERY,
		'204'  => self::OUT_FOR_DELIVERY,
		'880'  => self::OUT_FOR_DELIVERY,
		'122'  => self::OUT_FOR_DELIVERY,
		'123'  => self::OUT_FOR_DELIVERY,
		'630'  => self::OUT_FOR_DELIVERY,
		'80'   => self::DELIVERED,
		'70'   => self::EXCEPTION,
		'33'   => self::EXCEPTION,
		'833'  => self::EXCEPTION,
		'77'   => self::EXCEPTION,
		'631'  => self::RETURNING,
		'648'  => self::RETURNING,
		'8000' => self::HISTORY,
		'135'  => self::HISTORY,
		'84'   => self::HISTORY,
		'98'   => self::HISTORY,
		'51'   => self::HISTORY,
		'951'  => self::HISTORY,
	];

	/** 進度先後；同一批路由取最後發生、或進度最前面的。 */
	public const RANK = [
		self::PICKED_UP        => 1,
		self::IN_TRANSIT       => 2,
		self::OUT_FOR_DELIVERY => 3,
		self::DELIVERED        => 4,
	];

	/**
	 * @param mixed $op_code 操作碼（數字或字串都可能）。
	 * @param mixed $attach  99 的補充說明（extendAttach4／otherInfo）：2、4、46 退回，1、3、45 轉寄。
	 */
	public static function status( $op_code, $attach = '' ): string {
		$code = is_scalar( $op_code ) ? trim( (string) $op_code ) : '';
		if ( '99' === $code ) {
			$extra = is_scalar( $attach ) ? trim( (string) $attach ) : '';
			if ( in_array( $extra, [ '2', '4', '46' ], true ) ) {
				return self::RETURNING;
			}
			if ( in_array( $extra, [ '1', '3', '45' ], true ) ) {
				return self::IN_TRANSIT;
			}
			return self::UNKNOWN;
		}
		return self::MAP[ $code ] ?? self::UNKNOWN;
	}
}
