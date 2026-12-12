<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

defined( 'ABSPATH' ) || exit;

// 啟用狀態存在 shipping_zone_methods 表，WC 沒提供修改 API，所以全部唯讀，只給運送區域頁連結。
final class ShippingZoneOps {

	const CAP = 'manage_woocommerce';

	/** @return array<int, array{title:string, method_id:string, zone_id:int, zone:string, enabled:bool}> */
	private static function all_methods(): array {
		$out = array();
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return $out;
		}
		$zone_ids = array( 0 );
		foreach ( \WC_Shipping_Zones::get_zones() as $z ) {
			$zone_ids[] = (int) $z['id'];
		}
		foreach ( array_unique( $zone_ids ) as $zid ) {
			$zone = new \WC_Shipping_Zone( $zid );
			$name = 0 === $zid ? __( 'Other regions', 'moksa-for-woocommerce' ) : $zone->get_zone_name();
			foreach ( $zone->get_shipping_methods( false ) as $m ) {
				$out[ (int) $m->get_instance_id() ] = array(
					'title'     => (string) $m->get_title(),
					'method_id' => (string) $m->id,
					'zone_id'   => $zid,
					'zone'      => (string) $name,
					'enabled'   => (bool) $m->is_enabled(),
				);
			}
		}
		return $out;
	}

	private static function norm( string $s ): string {
		$s = mb_strtolower( trim( $s ) );
		return str_replace( array( ' ', '　', '（', '）', '(', ')', '-', '—', '/' ), '', $s );
	}

	private static function resolve( string $name ): array {
		$n = self::norm( $name );
		if ( '' === $n ) {
			return array();
		}
		$hits = array();
		foreach ( self::all_methods() as $iid => $info ) {
			$t = self::norm( $info['title'] );
			if ( $t === $n || false !== mb_strpos( $t, $n ) || false !== mb_strpos( $n, $t ) ) {
				$hits[] = $iid;
			}
		}
		return $hits;
	}

	public static function list_zones( $input ): array {
		if ( ! current_user_can( self::CAP ) ) {
			return array( 'zones' => array() );
		}
		$by_zone = array();
		foreach ( self::all_methods() as $iid => $info ) {
			$by_zone[ $info['zone'] ][] = array(
				'instance_id' => $iid,
				'title'       => $info['title'],
				'method_id'   => $info['method_id'],
				'enabled'     => $info['enabled'],
			);
		}
		$zones = array();
		foreach ( $by_zone as $zname => $methods ) {
			$zones[] = array(
				'zone'    => $zname,
				'methods' => $methods,
			);
		}
		return array( 'zones' => $zones );
	}

	private static function truthy( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		$s = mb_strtolower( trim( (string) $v ) );
		return ! in_array( $s, array( '0', 'false', 'no', 'off', 'disable', 'disabled', '停用', '關', '關閉' ), true );
	}

	public static function find_method( $args ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$name = is_array( $args ) && isset( $args['method'] ) ? (string) $args['method'] : '';
		$iids = self::resolve( $name );
		if ( empty( $iids ) ) {
			return new \WP_Error( 'moksafowo_ai_no_method', __( 'No matching shipping method was found. List the shipping zones first to confirm the name.', 'moksa-for-woocommerce' ) );
		}
		$all     = self::all_methods();
		$methods = array();
		$lines   = array();
		foreach ( $iids as $iid ) {
			$info = $all[ $iid ] ?? null;
			if ( null === $info ) {
				continue;
			}
			$url       = admin_url( 'admin.php?page=wc-settings&tab=shipping&zone_id=' . (int) $info['zone_id'] );
			$methods[] = array(
				'title'   => $info['title'],
				'zone'    => $info['zone'],
				'enabled' => $info['enabled'],
				'url'     => $url,
			);
			$lines[]   = sprintf(
				/* translators: 1: shipping method title, 2: zone name, 3: enabled/disabled, 4: link */
				__( '%1$s (%2$s, currently %3$s): %4$s', 'moksa-for-woocommerce' ),
				$info['title'],
				$info['zone'],
				$info['enabled'] ? __( 'enabled', 'moksa-for-woocommerce' ) : __( 'disabled', 'moksa-for-woocommerce' ),
				$url
			);
		}

		return array(
			'methods' => $methods,
			'summary' => __( 'Open the shipping zone below and switch the method on or off there:', 'moksa-for-woocommerce' ) . "\n" . implode( "\n", $lines ),
		);
	}
}
