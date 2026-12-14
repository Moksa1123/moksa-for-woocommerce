<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 後台與顧客頁共用的顯示文字。
 */
final class View {

	/** UTC ISO 8601 → 網站時區的「年-月-日 時:分」。 */
	public static function local_time( string $iso ): string {
		if ( '' === $iso ) {
			return '';
		}
		$ts = strtotime( $iso );
		return false === $ts ? '' : (string) wp_date( 'Y-m-d H:i', $ts );
	}

	/** yyyyMMdd → 年-月-日。 */
	public static function ship_date( string $ymd ): string {
		if ( 1 !== preg_match( '/^([0-9]{4})([0-9]{2})([0-9]{2})$/', $ymd, $m ) ) {
			return '';
		}
		return $m[1] . '-' . $m[2] . '-' . $m[3];
	}

	/**
	 * 最新貨況一行文字：狀態（站所，時間）。
	 *
	 * @param array<string,mixed>|null $tracking Shipment::read() 的 tracking。
	 */
	public static function tracking_text( ?array $tracking ): string {
		if ( null === $tracking || '' === (string) ( $tracking['text'] ?? '' ) ) {
			return __( 'No delivery status yet', 'moksa-for-woocommerce' );
		}
		$station = (string) ( $tracking['station'] ?? '' );
		$time    = self::local_time( (string) ( $tracking['time'] ?? '' ) );
		$text    = (string) $tracking['text'];
		// 退回途中出現的「配達」「站止領回」是貨送回站所或寄件人，不是收件人收到，不照原文顯示。
		if ( ! empty( $tracking['returning'] ) ) {
			$text = __( 'Being returned to the sender', 'moksa-for-woocommerce' );
		}
		if ( '' !== $station && '' !== $time ) {
			/* translators: 1: station, 2: date and time */
			$extra = sprintf( __( '%1$s, %2$s', 'moksa-for-woocommerce' ), $station, $time );
		} else {
			$extra = $station . $time;
		}
		if ( '' === $extra ) {
			return $text;
		}
		/* translators: 1: delivery status, 2: station and time, e.g. "Hsinchu, 2026-12-11 14:30" */
		return sprintf( __( '%1$s (%2$s)', 'moksa-for-woocommerce' ), $text, $extra );
	}

	private function __construct() {}
}
