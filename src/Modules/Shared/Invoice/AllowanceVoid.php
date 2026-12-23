<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * 作廢發票前逐張作廢折讓：任何一張失敗就停，發票不作廢，備註記下已作廢和失敗的折讓單。
 * 綠界、光貿、速買配共用。
 */
final class AllowanceVoid {

	/**
	 * 還沒作廢的折讓。
	 *
	 * @param array $rows 折讓清單 [{no, amount, voided}]。
	 */
	public static function open( array $rows ): array {
		return array_values(
			array_filter(
				$rows,
				static fn( $row ): bool => is_array( $row ) && '' !== (string) ( $row['no'] ?? '' ) && empty( $row['voided'] )
			)
		);
	}

	/**
	 * 依序作廢；回傳 ok、message、done（已作廢的單號）、failed（失敗的單號）。
	 *
	 * @param array    $rows   折讓清單。
	 * @param callable $runner 作廢一張：fn( string $no ): array{ok:bool,message?:string}。
	 */
	public static function run_all( array $rows, callable $runner ): array {
		$done = [];
		foreach ( self::open( $rows ) as $row ) {
			$no  = (string) $row['no'];
			$res = (array) $runner( $no );
			if ( empty( $res['ok'] ) ) {
				return [
					'ok'      => false,
					'message' => (string) ( $res['message'] ?? '' ),
					'done'    => $done,
					'failed'  => $no,
					'retry'   => ! empty( $res['retry'] ),
				];
			}
			$done[] = $no;
		}
		return [
			'ok'      => true,
			'message' => 'OK',
			'done'    => $done,
			'failed'  => '',
		];
	}

	/**
	 * 停下來時的訂單備註。
	 *
	 * @param array $result run_all() 的回傳。
	 */
	public static function stop_note( array $result ): string {
		$done = (array) ( $result['done'] ?? [] );
		return sprintf(
			/* translators: 1: allowance number that failed, 2: error message, 3: allowance numbers already voided */
			__( 'The invoice was not voided because allowance %1$s could not be voided (%2$s). Allowances already voided: %3$s.', 'moksa-for-woocommerce' ),
			(string) ( $result['failed'] ?? '' ),
			(string) ( $result['message'] ?? '' ),
			empty( $done ) ? __( 'none', 'moksa-for-woocommerce' ) : implode( ', ', array_map( 'strval', $done ) )
		);
	}

	/**
	 * 作廢區塊上的提醒；沒有未作廢的折讓時回空字串。
	 *
	 * @param array $rows 折讓清單。
	 */
	public static function warning( array $rows ): string {
		$open = self::open( $rows );
		if ( empty( $open ) ) {
			return '';
		}
		return sprintf(
			/* translators: 1: number of allowances, 2: allowance numbers */
			_n(
				'This invoice has %1$d allowance (%2$s). Voiding the invoice voids the allowance first.',
				'This invoice has %1$d allowances (%2$s). Voiding the invoice voids all of them first.',
				count( $open ),
				'moksa-for-woocommerce'
			),
			count( $open ),
			implode( ', ', array_map( static fn( $row ): string => (string) $row['no'], $open ) )
		);
	}

	private function __construct() {}
}
