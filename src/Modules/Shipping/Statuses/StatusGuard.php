<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Statuses;

defined( 'ABSPATH' ) || exit;

/** 物流通知改狀態的共用規則：進度不倒退，已退款／取消／失敗只留備註。 */
final class StatusGuard {

	private const PROGRESS = [
		'moksa-shipped'     => 1,
		'moksa-cvs-arrived' => 2,
		'completed'         => 3,
	];

	private const TERMINAL = [ 'refunded', 'cancelled', 'failed' ];

	public static function is_terminal( string $current ): bool {
		return in_array( $current, self::TERMINAL, true );
	}

	public static function is_regression( string $current, string $target ): bool {
		return isset( self::PROGRESS[ $current ], self::PROGRESS[ $target ] )
			&& self::PROGRESS[ $current ] > self::PROGRESS[ $target ];
	}

	public static function may_transition( string $current, string $target ): bool {
		return $current !== $target && ! self::is_terminal( $current ) && ! self::is_regression( $current, $target );
	}

	private function __construct() {}
}
