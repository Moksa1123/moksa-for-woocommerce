<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Helpers;

use Moksafowo\Modules\Shipping\Shortcodes\AddFee;

defined( 'ABSPATH' ) || exit;

/**
 * 運費公式計算：數字、四則運算，加上自家的 [moksafowo_addfee] 短代碼。
 * 只展開自家短代碼，不跑全站其他短代碼。
 */
final class EvaluateCost {

	/** 算不出來時回 0，給畫面顯示用。結帳計價請用 try_evaluate()。 */
	public static function evaluate( string $formula, array $args = [] ): float {
		return self::try_evaluate( $formula, $args ) ?? 0.0;
	}

	/**
	 * 算出運費；公式寫錯（算不出數字）回 null，跟「算出 0 元」分開。
	 *
	 * @param string $formula 運費公式。
	 * @param array  $args    temps（溫層陣列）、qty、weight。
	 */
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

		// 舊 token（ry_addfee／mo_addfee）視同現行短代碼，維持既有運費公式相容。
		$sum = (string) preg_replace_callback(
			'/\[(?:moksafowo|ry|mo)_addfee(?=[\s\]])([^\]]*)\]/',
			static function ( array $m ) use ( $runtime ): string {
				$atts = shortcode_parse_atts( trim( $m[1] ) );
				$atts = is_array( $atts ) ? $atts : [];
				// 固定成一般小數寫法：很小或很大的數字轉字串會變成 1.0E-5，過不了下面的字元檢查。
				$fee = (float) AddFee::render( array_merge( $atts, $runtime ) );
				return '(' . rtrim( rtrim( sprintf( '%.6F', $fee ), '0' ), '.' ) . ')';
			},
			$formula
		);

		if ( is_numeric( $sum ) ) {
			return (float) $sum;
		}
		// 剩下的字元只能是數字和四則運算：其他短代碼、文字一律算公式錯誤。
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

		// 公式錯誤時 WC_Eval_Math 在除錯模式會直接印出訊息；後台掃描在送出 header 前執行，不能有輸出。
		ob_start();
		$result = \WC_Eval_Math::evaluate( $sum );
		ob_end_clean();
		return ( false === $result || ! is_numeric( $result ) ) ? null : (float) $result;
	}

	/** 存檔、升級檢查用：用一組有冷藏冷凍、有件數有重量的假購物車試算。 */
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
