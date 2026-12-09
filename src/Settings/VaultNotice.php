<?php
/**
 * 存著的金鑰解不開時（換主機、wp-config 的 salt 變了），後台提醒重新輸入。
 *
 * @package Moksafowo
 */

declare( strict_types=1 );

namespace Moksafowo\Settings;

use Moksafowo\Crypto\Vault;

defined( 'ABSPATH' ) || exit;

/**
 * 只讀 Vault 記下的清單，只重解清單上的欄位；清單空的時候什麼都不做。
 */
final class VaultNotice {

	/** option 名稱前綴 => [顯示名稱, 設定頁 section]。 */
	private const PROVIDERS = array(
		'moksafowo_payuni_'     => array( 'PAYUNi', 'moksafowo-payuni-payment' ),
		'moksafowo_linepay_'    => array( 'LINE Pay', 'linepay' ),
		'moksafowo_sf_express_' => array( 'SF Express', 'moksafowo-sf-express' ),
	);

	public static function boot(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$left = Vault::recheck();
		if ( array() === $left ) {
			return;
		}
		$items = array();
		foreach ( $left as $option ) {
			$lower = strtolower( $option );
			$label = $option;
			$sect  = '';
			foreach ( self::PROVIDERS as $prefix => list( $name, $section ) ) {
				if ( str_starts_with( $lower, $prefix ) ) {
					$label = $name;
					$sect  = $section;
					break;
				}
			}
			if ( str_contains( $lower, '_test' ) || str_contains( $lower, 'sandbox' ) ) {
				/* translators: %s: service name, such as "PAYUNi" */
				$label = sprintf( __( '%s (test mode)', 'moksa-for-woocommerce' ), $label );
			}
			$items[ $label ] = $sect;
		}
		$links = array();
		foreach ( $items as $label => $section ) {
			$url     = admin_url( sprintf( 'admin.php?page=wc-settings&tab=%s', SettingsTab::TAB_ID ) . ( '' !== $section ? '&section=' . rawurlencode( $section ) : '' ) );
			$links[] = sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $label ) );
		}
		printf(
			'<div class="notice notice-error is-dismissible"><p>%s %s</p><p>%s</p></div>',
			esc_html__( 'Moksa for WooCommerce cannot decrypt these saved credentials:', 'moksa-for-woocommerce' ),
			wp_kses( implode( esc_html__( ', ', 'moksa-for-woocommerce' ), $links ), array( 'a' => array( 'href' => true ) ) ),
			esc_html__( 'Until they are entered again they are treated as empty, so the payments, shipping and notifications that need them do not work. This usually happens after moving to another host or changing the security keys in wp-config.php.', 'moksa-for-woocommerce' )
		);
	}
}
