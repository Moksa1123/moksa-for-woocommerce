<?php

declare( strict_types=1 );

namespace Moksafowo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * 有「測試模式」開關的模組：開關下方顯示目前讀哪一組金鑰，並只顯示那一組欄位。
 *
 * 提示和欄位的顯示與否都在伺服器端輸出、由 CSS 依開關狀態決定，頁面一出來就是對的畫面，
 * 切換開關也不用等 JS。被隱藏的欄位仍會送出，存檔不會清掉另一組金鑰。
 */
final class EnvBanner {

	public const TYPE = 'moksafowo_env_banner';

	private const HANDLE = 'moksafowo-env-banner';

	/**
	 * 開關 id => 模組名稱、測試欄位、正式欄位。card 為 true 時兩組各是一整張卡片，整張一起藏。
	 *
	 * @return array<string,array{label:string,sandbox:string[],live:string[],card?:bool}>
	 */
	public static function groups(): array {
		$hash = [ 'merchant_id', 'hash_key', 'hash_iv' ];
		return [
			'moksafowo_ecpay_sandbox_enabled'             => self::group( __( 'ECPay payments', 'moksa-for-woocommerce' ), 'moksafowo_ecpay_', $hash ),
			'moksafowo_ecpay_shipping_sandbox_enabled'    => [
				'label'   => __( 'ECPay shipping', 'moksa-for-woocommerce' ),
				'sandbox' => array_merge( self::ids( 'moksafowo_ecpay_shipping_c2c_sandbox_', $hash ), self::ids( 'moksafowo_ecpay_shipping_b2c_sandbox_', $hash ) ),
				'live'    => array_merge( self::ids( 'moksafowo_ecpay_shipping_c2c_', $hash ), self::ids( 'moksafowo_ecpay_shipping_b2c_', $hash ) ),
			],
			'moksafowo_ecpay_invoice_sandbox_enabled'     => self::group( __( 'ECPay e-invoices', 'moksa-for-woocommerce' ), 'moksafowo_ecpay_invoice_', $hash ),
			'moksafowo_newebpay_sandbox_enabled'          => self::group( __( 'NewebPay payments', 'moksa-for-woocommerce' ), 'moksafowo_newebpay_', $hash ),
			'moksafowo_paynow_sandbox_enabled'            => self::group( __( 'PayNow', 'moksa-for-woocommerce' ), 'moksafowo_paynow_', [ 'web_no', 'trade_password' ] ),
			'moksafowo_pchomepay_sandbox_enabled'         => self::group( __( 'PChomePay', 'moksa-for-woocommerce' ), 'moksafowo_pchomepay_', [ 'app_id', 'secret' ] ),
			'moksafowo_shopline_payments_sandbox_enabled' => self::group( __( 'Shopline Payments', 'moksa-for-woocommerce' ), 'moksafowo_shopline_payments_', [ 'merchant_id', 'api_key', 'client_key', 'sign_key', 'platform_id' ] ),
			'moksafowo_tappay_sandbox_enabled'            => self::group( __( 'TapPay', 'moksa-for-woocommerce' ), 'moksafowo_tappay_', [ 'app_id', 'app_key', 'partner_key', 'merchant_id', 'notify_secret' ] ),
			'moksafowo_linepay_sandboxmode_enabled'       => self::group( __( 'LINE Pay', 'moksa-for-woocommerce' ), 'moksafowo_linepay_', [ 'channel_id', 'channel_secret' ] ),
			'moksafowo_payuni_payment_testmode_enabled'   => [
				'label'   => __( 'PAYUNi payments', 'moksa-for-woocommerce' ),
				'sandbox' => [ 'moksafowo_payuni_payment_merchant_id_test', 'moksafowo_payuni_payment_hashkey_test', 'moksafowo_payuni_payment_hashiv_test' ],
				'live'    => [ 'moksafowo_payuni_payment_merchant_id', 'moksafowo_payuni_payment_hashkey', 'moksafowo_payuni_payment_hashiv' ],
			],
			'moksafowo_newebpay_shipping_sandbox_enabled' => self::group( __( 'NewebPay shipping', 'moksa-for-woocommerce' ), 'moksafowo_newebpay_shipping_', $hash, true ),
			'moksafowo_ezpay_invoice_sandbox_enabled'     => self::group( __( 'ezPay e-invoice', 'moksa-for-woocommerce' ), 'moksafowo_ezpay_invoice_', $hash, true ),
			'moksafowo_amego_invoice_sandbox_enabled'     => self::group( __( 'Amego e-invoice', 'moksa-for-woocommerce' ), 'moksafowo_amego_invoice_', [ 'invoice_id', 'app_key' ], true ),
			'moksafowo_paynow_invoice_sandbox_enabled'    => self::group( __( 'PayNow e-invoice', 'moksa-for-woocommerce' ), 'moksafowo_paynow_invoice_', [ 'mem_cid', 'mem_password' ], true ),
			'moksafowo_smilepay_invoice_sandbox_enabled'  => self::group( __( 'SmilePay e-invoice', 'moksa-for-woocommerce' ), 'moksafowo_smilepay_invoice_', [ 'grvc', 'verify_key' ], true ),
		];
	}

	/**
	 * 測試欄位是 <prefix>sandbox_<key>、正式欄位是 <prefix><key> 的模組。
	 *
	 * @param string   $label  模組名稱。
	 * @param string   $prefix 欄位 id 前綴。
	 * @param string[] $keys   欄位名稱。
	 * @param bool     $card   兩組各是一整張卡片。
	 * @return array{label:string,sandbox:string[],live:string[],card:bool}
	 */
	private static function group( string $label, string $prefix, array $keys, bool $card = false ): array {
		return [
			'label'   => $label,
			'sandbox' => self::ids( $prefix . 'sandbox_', $keys ),
			'live'    => self::ids( $prefix, $keys ),
			'card'    => $card,
		];
	}

	/**
	 * @param string   $prefix 欄位 id 前綴。
	 * @param string[] $keys   欄位名稱。
	 * @return string[]
	 */
	private static function ids( string $prefix, array $keys ): array {
		return array_map(
			static function ( string $key ) use ( $prefix ): string {
				return $prefix . $key;
			},
			$keys
		);
	}

	/**
	 * 只在輸出時把提示列插在開關後面。插入的欄位沒有 id，WC 存檔會略過。
	 *
	 * @param array<int,array<string,mixed>> $settings WC 設定欄位。
	 * @param array<string,string>           $labels   開關 id => 這一頁要顯示的模組名稱（同一個開關出現在兩個模組時用）。
	 * @return array<int,array<string,mixed>>
	 */
	public static function decorate( array $settings, array $labels = [] ): array {
		$groups = self::groups();
		$out    = [];
		foreach ( array_values( $settings ) as $field ) {
			$out[] = $field;
			$id    = (string) ( $field['id'] ?? '' );
			if ( 'checkbox' === ( $field['type'] ?? '' ) && isset( $groups[ $id ] ) ) {
				$out[] = [
					'type'   => self::TYPE,
					'toggle' => $id,
					'label'  => $labels[ $id ] ?? $groups[ $id ]['label'],
				];
			}
		}
		if ( count( $out ) !== count( $settings ) && ! has_action( 'woocommerce_admin_field_' . self::TYPE, [ self::class, 'render' ] ) ) {
			add_action( 'woocommerce_admin_field_' . self::TYPE, [ self::class, 'render' ] );
		}
		return $out;
	}

	/**
	 * 兩段文字都輸出，CSS 依開關狀態只顯示其中一段。
	 *
	 * @param array<string,mixed> $field 插入的提示欄位。
	 */
	public static function render( array $field ): void {
		$toggle = (string) ( $field['toggle'] ?? '' );
		if ( ! isset( self::groups()[ $toggle ] ) ) {
			return;
		}
		$label = (string) ( $field['label'] ?? '' );
		/* translators: %s: module name */
		$sandbox_head = sprintf( __( '%s: using the test environment details', 'moksa-for-woocommerce' ), $label );
		/* translators: %s: module name */
		$live_head = sprintf( __( '%s: using the production details', 'moksa-for-woocommerce' ), $label );
		printf(
			'<tr class="moksafowo-env-banner" data-toggle="%1$s"><td colspan="2">'
			. '<div class="moksafowo-env-banner__msg is-sandbox"><strong>%2$s</strong> <span>%3$s</span></div>'
			. '<div class="moksafowo-env-banner__msg is-live"><strong>%4$s</strong> <span>%5$s</span></div>'
			. '</td></tr>',
			esc_attr( $toggle ),
			esc_html( $sandbox_head ),
			esc_html__( 'The production fields below are not read. You can keep them filled in for when you go live.', 'moksa-for-woocommerce' ),
			esc_html( $live_head ),
			esc_html__( 'The test fields below are not read.', 'moksa-for-woocommerce' )
		);
	}

	/**
	 * WooCommerce 設定頁一律帶這段樣式：選擇器只對頁面上真的有的開關生效，沒有的不影響。
	 *
	 * @param string $hook 目前的後台頁面。
	 */
	public static function enqueue( string $hook ): void {
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}
		wp_register_style( self::HANDLE, false, [], MOKSAFOWO_VERSION );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, self::css() );
	}

	/** 提示的樣式，以及依開關狀態隱藏不會被讀取的那組欄位與另一段提示。 */
	public static function css(): string {
		$hidden = [];
		foreach ( self::groups() as $toggle => $group ) {
			$on  = '#mainform:has(#' . $toggle . ':checked)';
			$off = '#mainform:has(#' . $toggle . ':not(:checked))';
			// 整張卡片：用卡片裡的第一個欄位認出是哪一張。
			$live    = ! empty( $group['card'] ) ? [ $group['live'][0] ] : $group['live'];
			$sandbox = ! empty( $group['card'] ) ? [ $group['sandbox'][0] ] : $group['sandbox'];
			$box     = ! empty( $group['card'] ) ? ' .moksafowo-section-card:has(#' : ' tr:has(#';
			foreach ( $live as $id ) {
				$hidden[] = $on . $box . $id . ')';
			}
			foreach ( $sandbox as $id ) {
				$hidden[] = $off . $box . $id . ')';
			}
			$banner   = ' .moksafowo-env-banner[data-toggle="' . $toggle . '"]';
			$hidden[] = $on . $banner . ' .is-live';
			$hidden[] = $off . $banner . ' .is-sandbox';
		}
		// 測試＝紅（提醒現在是測試），正式＝藍（中性）。
		return '.moksafowo-env-banner > td { padding: 0 0 8px; }' . "\n"
			. '.moksafowo-env-banner__msg { padding: 8px 12px; border-left: 4px solid; font-size: 13px; }' . "\n"
			. '.moksafowo-env-banner__msg span { opacity: .85; }' . "\n"
			. '.moksafowo-env-banner__msg.is-sandbox { background: #ffebee; border-left-color: #c62828; color: #b71c1c; }' . "\n"
			. '.moksafowo-env-banner__msg.is-live { background: #e3f2fd; border-left-color: #1565c0; color: #0d47a1; }' . "\n"
			. implode( ",\n", $hidden ) . " {\n\tdisplay: none !important;\n}\n";
	}
}
