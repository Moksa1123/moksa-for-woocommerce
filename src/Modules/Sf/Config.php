<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Sf;

use Moksafowo\Logging\Logger;
use Moksafowo\Modules\Sf\Api\Client;
use Moksafowo\Modules\Sf\Api\Credentials;

defined( 'ABSPATH' ) || exit;

/**
 * 設定值的唯一讀取點。沒勾「正式環境」就一律走沙盒。
 */
final class Config {

	public const OPT_PRODUCTION     = 'moksafowo_sf_production';
	public const OPT_APP_KEY        = 'moksafowo_sf_app_key';
	public const OPT_APP_SECRET     = 'moksafowo_sf_app_secret';
	public const OPT_AES_KEY        = 'moksafowo_sf_aes_key';
	public const OPT_SB_APP_KEY     = 'moksafowo_sf_sandbox_app_key';
	public const OPT_SB_APP_SECRET  = 'moksafowo_sf_sandbox_app_secret';
	public const OPT_SB_AES_KEY     = 'moksafowo_sf_sandbox_aes_key';
	public const OPT_CUSTOMER_CODE  = 'moksafowo_sf_customer_code';
	public const OPT_MONTHLY_CARD   = 'moksafowo_sf_monthly_card';
	public const OPT_PRODUCT_CODE   = 'moksafowo_sf_product_code';
	public const OPT_GOODS_NAME     = 'moksafowo_sf_goods_name';
	public const OPT_SENDER_COMPANY = 'moksafowo_sf_sender_company';
	public const OPT_SENDER_NAME    = 'moksafowo_sf_sender_name';
	public const OPT_SENDER_PHONE   = 'moksafowo_sf_sender_phone';
	public const OPT_SENDER_POST    = 'moksafowo_sf_sender_postcode';
	public const OPT_SENDER_ADDRESS = 'moksafowo_sf_sender_address';
	public const OPT_PUSH_KEY       = 'moksafowo_sf_push_key';
	public const OPT_PUSH_TEST_KEY  = 'moksafowo_sf_push_test_key';
	public const OPT_DEBUG_LOG      = 'moksafowo_sf_debug_log_enabled';

	public const DEFAULT_PRODUCT = 'INT0005';

	/** 存檔時加密的設定（清單在 Module）。 */
	public const SECRET_OPTIONS = Module::SECRET_OPTIONS;

	public const LOG_SOURCE = 'sf';

	public static function is_production(): bool {
		return 'yes' === get_option( self::OPT_PRODUCTION, 'no' );
	}

	public static function credentials(): Credentials {
		$live = self::is_production();
		return new Credentials(
			$live,
			self::text( $live ? self::OPT_APP_KEY : self::OPT_SB_APP_KEY ),
			self::text( $live ? self::OPT_APP_SECRET : self::OPT_SB_APP_SECRET ),
			self::text( $live ? self::OPT_AES_KEY : self::OPT_SB_AES_KEY )
		);
	}

	public static function client(): Client {
		return new Client( self::credentials() );
	}

	/** @return string[] 建單前還沒填的設定（給店員看的名稱）。 */
	public static function missing(): array {
		$missing = [];
		if ( ! self::credentials()->is_complete() ) {
			$missing[] = __( 'API credentials', 'moksa-for-woocommerce' );
		}
		if ( '' === self::text( self::OPT_CUSTOMER_CODE ) ) {
			$missing[] = __( 'Customer code', 'moksa-for-woocommerce' );
		}
		if ( '' === self::text( self::OPT_MONTHLY_CARD ) ) {
			$missing[] = __( 'Monthly account number', 'moksa-for-woocommerce' );
		}
		if ( '' === self::text( self::OPT_SENDER_PHONE ) ) {
			$missing[] = __( 'Sender phone', 'moksa-for-woocommerce' );
		}
		return $missing;
	}

	/**
	 * 建單共用的設定。
	 *
	 * @return array{customer_code:string,monthly_card:string,product_code:string,goods_name:string,sender:array<string,string>}
	 */
	public static function shipping(): array {
		$product = self::text( self::OPT_PRODUCT_CODE );
		$goods   = self::text( self::OPT_GOODS_NAME );
		return [
			'customer_code' => self::text( self::OPT_CUSTOMER_CODE ),
			'monthly_card'  => self::text( self::OPT_MONTHLY_CARD ),
			'product_code'  => '' !== $product ? $product : self::DEFAULT_PRODUCT,
			'goods_name'    => '' !== $goods ? $goods : __( 'Goods', 'moksa-for-woocommerce' ),
			'sender'        => self::sender(),
		];
	}

	/**
	 * 寄件人：空白的欄位用 WooCommerce 一般設定裡的商店名稱與地址。
	 *
	 * @return array<string,string>
	 */
	public static function sender(): array {
		$name    = self::text( self::OPT_SENDER_NAME );
		$address = self::text( self::OPT_SENDER_ADDRESS );
		$post    = self::text( self::OPT_SENDER_POST );
		if ( '' === $address ) {
			$country = (string) get_option( 'woocommerce_default_country', '' );
			$state   = str_contains( $country, ':' ) ? substr( $country, (int) strpos( $country, ':' ) + 1 ) : '';
			$address = trim( self::state_name( $state ) . get_option( 'woocommerce_store_city', '' ) . get_option( 'woocommerce_store_address', '' ) . get_option( 'woocommerce_store_address_2', '' ) );
		}
		if ( '' === $post ) {
			$post = (string) get_option( 'woocommerce_store_postcode', '' );
		}
		return [
			'name'     => '' !== $name ? $name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'company'  => self::text( self::OPT_SENDER_COMPANY ),
			'phone'    => self::text( self::OPT_SENDER_PHONE ),
			'postcode' => $post,
			'address'  => $address,
		];
	}

	/**
	 * 記 log（只有開了除錯紀錄才記 info；警告一律記）。內容不放金鑰、月結卡號、收件人個資。
	 *
	 * @param string              $message 訊息。
	 * @param array<string,mixed> $context 補充資料。
	 * @param bool                $warning 是警告。
	 */
	public static function log( string $message, array $context = [], bool $warning = false ): void {
		if ( $warning ) {
			Logger::warning( self::LOG_SOURCE, $message, $context );
		} elseif ( 'yes' === get_option( self::OPT_DEBUG_LOG, 'no' ) ) {
			Logger::info( self::LOG_SOURCE, $message, $context );
		}
	}

	/** 台灣縣市代碼換成名稱（WooCommerce 存的是代碼）。 */
	public static function state_name( string $state ): string {
		$states = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( 'TW' ) : [];
		return '' !== $state && isset( $states[ $state ] ) ? (string) $states[ $state ] : $state;
	}

	private static function text( string $option ): string {
		$value = get_option( $option, '' );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	private function __construct() {}
}
