<?php
declare( strict_types=1 );

namespace {
	if ( ! function_exists( 'shortcode_parse_atts' ) ) {
		function shortcode_parse_atts( $text ) {
			$atts = array();
			if ( preg_match_all( '/([\w-]+)\s*=\s*"([^"]*)"/', (string) $text, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $pair ) {
					$atts[ strtolower( $pair[1] ) ] = $pair[2];
				}
			}
			return $atts;
		}
	}
}

namespace Moksafowo\Tests\Unit {

	use Moksafowo\Modules\Shipping\Helpers\EvaluateCost;
	use PHPUnit\Framework\TestCase;

	/**
	 * 只測不需要 WC_Eval_Math 的部分（數字、空值、公式錯誤）；四則運算在測試站以真的 WooCommerce 驗。
	 */
	final class EvaluateCostTest extends TestCase {

		public function test_plain_numbers_and_empty(): void {
			self::assertSame( 0.0, EvaluateCost::try_evaluate( '' ) );
			self::assertSame( 0.0, EvaluateCost::try_evaluate( '0' ) );
			self::assertSame( 120.0, EvaluateCost::try_evaluate( ' 120 ' ) );
		}

		public function test_unknown_text_or_shortcodes_are_errors_not_zero(): void {
			self::assertNull( EvaluateCost::try_evaluate( '100 + [qty]' ) );
			self::assertNull( EvaluateCost::try_evaluate( '[fee percent="10"]' ) );
			self::assertNull( EvaluateCost::try_evaluate( 'abc' ) );
			self::assertFalse( EvaluateCost::is_valid( '100 + [qty]' ) );
			self::assertSame( 0.0, EvaluateCost::evaluate( 'abc' ), '畫面顯示用的 evaluate() 維持回 0' );
		}

		public function test_other_shortcodes_next_to_ours_are_errors(): void {
			self::assertNull( EvaluateCost::try_evaluate( '[moksafowo_addfee temp_2="150"] + [other]', array( 'temps' => array( 2 ) ) ) );
		}
	}
}
