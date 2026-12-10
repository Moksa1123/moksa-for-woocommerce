<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shipping\Admin;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Shipping\Helpers\EvaluateCost;
use Moksafowo\Modules\Shipping\Methods\AbstractShippingMethod;

defined( 'ABSPATH' ) || exit;

/**
 * 運費公式算不出來的運送方式：後台列出來請商家修正。
 *
 * 算不出來時結帳照舊當 0 元（不把運送方式拿掉，避免只有一個運送方式的店整站結不了帳），
 * 所以一定要讓商家看到。來源有兩個：每個版本第一次進後台時掃一次所有運送方式，
 * 以及結帳時真的算失敗（report）。重新存檔成功（validate_cost_field）就移出清單。
 */
final class BrokenCostNotice {

	private const OPTION       = 'moksafowo_shipping_broken_costs';
	private const SCAN_VERSION = 'moksafowo_shipping_cost_scan_version';

	public static function init(): void {
		add_action( 'admin_init', [ self::class, 'maybe_scan' ] );
		add_action( 'admin_notices', [ self::class, 'render' ] );
	}

	/** 結帳時公式算不出來。清單有變才寫資料庫；log 每個運送方式一天一次。 */
	public static function report( int $instance_id, string $formula ): void {
		if ( $instance_id <= 0 ) {
			return;
		}
		$list = self::listed();
		if ( ( $list[ $instance_id ] ?? null ) !== $formula ) {
			$list[ $instance_id ] = $formula;
			update_option( self::OPTION, $list, true );
		}
		$key = 'moksafowo_cost_log_' . $instance_id;
		if ( false === get_transient( $key ) ) {
			set_transient( $key, 1, DAY_IN_SECONDS );
			Logger::error(
				'shipping',
				'A shipping cost formula could not be calculated, so the shipping cost was charged as 0. Fix the formula in the shipping zone settings.',
				[
					'instance_id' => $instance_id,
					'formula'     => $formula,
				]
			);
		}
	}

	public static function forget( int $instance_id ): void {
		$list = self::listed();
		if ( ! isset( $list[ $instance_id ] ) ) {
			return;
		}
		unset( $list[ $instance_id ] );
		if ( [] === $list ) {
			update_option( self::OPTION, [], true );
			return;
		}
		update_option( self::OPTION, $list, true );
	}

	/** 每個版本掃一次：升級前就寫錯的公式，升級後馬上看得到。 */
	public static function maybe_scan(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || MOKSAFOWO_VERSION === get_option( self::SCAN_VERSION ) ) {
			return;
		}
		update_option( self::SCAN_VERSION, MOKSAFOWO_VERSION, true );
		if ( ! class_exists( '\WC_Shipping_Zones' ) ) {
			return;
		}
		$broken = [];
		foreach ( self::methods() as $method ) {
			$formula = (string) $method->get_option( 'cost', '0' );
			if ( ! EvaluateCost::is_valid( $formula ) ) {
				$broken[ (int) $method->get_instance_id() ] = $formula;
			}
		}
		if ( [] === $broken ) {
			update_option( self::OPTION, [], true );
			return;
		}
		update_option( self::OPTION, $broken, true );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$list = self::listed();
		if ( [] === $list ) {
			return;
		}
		$items = [];
		foreach ( $list as $instance_id => $formula ) {
			$zone = \WC_Shipping_Zones::get_zone_by( 'instance_id', (int) $instance_id );
			if ( ! $zone ) {
				continue;
			}
			$method = null;
			foreach ( $zone->get_shipping_methods() as $candidate ) {
				if ( (int) $candidate->get_instance_id() === (int) $instance_id ) {
					$method = $candidate;
				}
			}
			if ( ! $method instanceof AbstractShippingMethod ) {
				continue;
			}
			$url     = admin_url( 'admin.php?page=wc-settings&tab=shipping&zone_id=' . (int) $zone->get_id() );
			$items[] = sprintf(
				'<li><a href="%1$s">%2$s — %3$s</a>: <code>%4$s</code></li>',
				esc_url( $url ),
				esc_html( $zone->get_zone_name() ),
				esc_html( $method->get_title() ),
				esc_html( $formula )
			);
		}
		if ( [] === $items ) {
			return;
		}
		printf(
			'<div class="notice notice-error is-dismissible"><p>%1$s</p><ul>%2$s</ul></div>',
			esc_html__( 'Moksa for WooCommerce cannot calculate the shipping cost formula of these shipping methods, so customers are charged 0 for shipping. Open each one and fix the formula:', 'moksa-for-woocommerce' ),
			wp_kses(
				implode( '', $items ),
				[
					'li'   => [],
					'a'    => [ 'href' => true ],
					'code' => [],
				]
			)
		);
	}

	/** @return array<int,string> instance_id => 公式 */
	private static function listed(): array {
		$list = get_option( self::OPTION, [] );
		return is_array( $list ) ? $list : [];
	}

	/** @return AbstractShippingMethod[] 所有區域（含「其他地區」）裡本外掛的運送方式。 */
	private static function methods(): array {
		$zones   = array_map( static fn( array $z ): int => (int) $z['id'], \WC_Shipping_Zones::get_zones() );
		$zones[] = 0;
		$out     = [];
		foreach ( $zones as $zone_id ) {
			$zone = \WC_Shipping_Zones::get_zone( $zone_id );
			if ( ! $zone ) {
				continue;
			}
			foreach ( $zone->get_shipping_methods() as $method ) {
				if ( $method instanceof AbstractShippingMethod ) {
					$out[] = $method;
				}
			}
		}
		return $out;
	}
}
