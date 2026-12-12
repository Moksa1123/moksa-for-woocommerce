<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Helpers;

use Moksafowo\Modules\Shipping\Shortcodes\AddFee;

defined( 'ABSPATH' ) || exit;

/** 運費公式計算，只展開自家 [moksafowo_addfee] 短代碼，不跑其他短代碼。 */
final class EvaluateCost {

	/** 算不出來回 0，只給畫面顯示用；結帳計價用 try_evaluate()。 */
	public static function evaluate( string $formula, array $args = [] ): float {
		return self::try_evaluate( $formula, $args ) ?? 0.0;
	}

	/** 公式寫錯回 null，跟「算出 0 元」分開。 */
	public static function try_evaluate( string $formula, array $args = [] ): ?float {
		$formula = trim( $formula );
		if ( '' === $formula ) {
			return 0.0;
		}
		if ( is_numeric( $formula ) ) {
			return (float) $formula;
		}

		$temps = $args['temps'] ?? [];
		if ( ! is_array( $temps ) ) {
			$temps = [ $temps ];
		}
		$runtime = [
			'moksafowo-temps'  => implode( ',', array_map( 'intval', $temps ) ),
			'moksafowo-qty'    => (string) (int) ( $args['qty'] ?? 0 ),
			'moksafowo-weight' => (string) (float) ( $args['weight'] ?? 0 ),
		];

		// 舊 token 視同現行短代碼，維持既有公式相容。
		$sum = (string) preg_replace_callback(
			'/\[(?:moksafowo|ry|mo)_addfee(?=[\s\]])([^\]]*)\]/',
			static function ( array $m ) use ( $runtime ): string {
				$atts = shortcode_parse_atts( trim( $m[1] ) );
				$atts = is_array( $atts ) ? $atts : [];
				// 固定成一般小數，否則極小／極大數會變 1.0E-5，過不了字元檢查。
				$fee = (float) AddFee::render( array_merge( $atts, $runtime ) );
				return '(' . rtrim( rtrim( sprintf( '%.6F', $fee ), '0' ), '.' ) . ')';
			},
			$formula
		);

		if ( is_numeric( $sum ) ) {
			return (float) $sum;
		}
		// 只能剩數字和四則運算，其他一律算公式錯誤。
		if ( ! preg_match( '/^[0-9.\s+\-*\/()]+$/', $sum ) ) {
			return null;
		}

		if ( ! class_exists( '\WC_Eval_Math' ) ) {
			$wc_path = function_exists( 'WC' ) ? WC()->plugin_path() : '';
			$lib     = $wc_path . '/includes/libraries/class-wc-eval-math.php';
			if ( $wc_path && file_exists( $lib ) ) {
				include_once $lib;
			}
		}
		if ( ! class_exists( '\WC_Eval_Math' ) ) {
			return null;
		}

		// WC_Eval_Math 在除錯模式會印訊息，後台掃描在送 header 前執行，不能有輸出。
		ob_start();
		$result = \WC_Eval_Math::evaluate( $sum );
		ob_end_clean();
		return ( false === $result || ! is_numeric( $result ) ) ? null : (float) $result;
	}

	/** 用一組有溫層、件數、重量的假購物車試算。 */
	public static function is_valid( string $formula ): bool {
		return null !== self::try_evaluate(
			$formula,
			[
				'temps'  => [ 1, 2, 3 ],
				'qty'    => 1,
				'weight' => 1.0,
			]
		);
	}
}
