<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 各家金流只在裝了訂閱外掛時才載入續扣類別。續扣類別有處理 WP Subscription 的，
 * 載入條件也要認得 WP Subscription，不然只裝 WP Subscription 的站續期不會扣款。
 */
final class SubscriptionGateTest extends TestCase {

	private const SRC = __DIR__ . '/../../src/';

	private const WPS_CLASS = 'SpringDevs\Subscription\Illuminate\Helper';

	public function test_wp_subscription_class_name_matches_compat_layer(): void {
		$compat = (string) file_get_contents( self::SRC . 'Compatibility/WpSubscription.php' );
		$this->assertStringContainsString( 'use ' . self::WPS_CLASS . ';', $compat );
		$this->assertMatchesRegularExpression( '/return class_exists\( Helper::class \)/', $compat );
	}

	public function test_renewal_gate_covers_wp_subscription_when_renewal_handles_it(): void {
		$checked = 0;
		foreach ( glob( self::SRC . 'Modules/*/SubscriptionRenewal.php' ) ?: [] as $renewal ) {
			$dir    = dirname( $renewal );
			$module = (string) file_get_contents( $dir . '/Module.php' );
			if ( ! preg_match( '/if \(([^{]*)\)\s*\{\s*SubscriptionRenewal::boot\(\);/', $module, $m ) ) {
				continue;
			}
			$handles_wps = (bool) preg_match( '/wps_enabled|WpSubscription/', (string) file_get_contents( $renewal ) );
			if ( $handles_wps ) {
				$this->assertStringContainsString( "class_exists( '" . self::WPS_CLASS . "' )", $m[1], basename( $dir ) . ' 的續扣類別處理 WP Subscription，載入條件也要認得它' );
			}
			$this->assertStringContainsString( "class_exists( 'WC_Subscriptions' )", $m[1], basename( $dir ) );
			++$checked;
		}
		$this->assertGreaterThan( 0, $checked );
	}

	public function test_plugin_gates_wp_subscription_compat_with_same_class(): void {
		$plugin = (string) file_get_contents( self::SRC . 'Plugin.php' );
		$this->assertStringContainsString( "class_exists( '" . self::WPS_CLASS . "' )", $plugin );
	}
}
