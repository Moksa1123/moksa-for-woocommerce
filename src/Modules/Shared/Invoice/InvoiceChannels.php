<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

defined( 'ABSPATH' ) || exit;

// 後台手動開立、區塊結帳、傳統結帳三邊共用這份連動邏輯。
final class InvoiceChannels {

	// PayNow 無消費者平台，沒有會員載具。
	private const CARRIER_CAPABILITY = [
		'moksafowo_ecpay_invoice'    => [ 'member', 'mobile', 'cert', 'paper' ],
		'moksafowo_ezpay_invoice'    => [ 'member', 'mobile', 'cert', 'paper' ],
		'moksafowo_smilepay_invoice' => [ 'member', 'mobile', 'cert', 'paper' ],
		'moksafowo_paynow_invoice'   => [ 'mobile', 'cert', 'paper' ],
		'moksafowo_amego_invoice'    => [ 'member', 'mobile', 'cert', 'paper' ],
	];

	public static function supported_carriers( string $option_prefix ): array {
		return self::CARRIER_CAPABILITY[ $option_prefix ] ?? [ 'member', 'mobile', 'cert', 'paper' ];
	}

	// 保底至少留一個，免得空 select 擋死結帳；開關預設 yes。
	public static function enabled_carriers( string $option_prefix ): array {
		$caps = self::supported_carriers( $option_prefix );
		$out  = [];
		foreach ( $caps as $c ) {
			if ( 'yes' === get_option( "{$option_prefix}_channel_{$c}", 'yes' ) ) {
				$out[] = $c;
			}
		}
		if ( ! $out ) {
			$out = in_array( 'paper', $caps, true ) ? [ 'paper' ] : [ $caps[0] ];
		}
		return $out;
	}

	public static function allow_b2b( string $option_prefix ): bool {
		return 'yes' === get_option( "{$option_prefix}_allow_b2b", 'yes' );
	}

	public static function allow_donate( string $option_prefix ): bool {
		return 'yes' === get_option( "{$option_prefix}_allow_donate", 'yes' );
	}

	public static function enabled_types( string $option_prefix ): array {
		$types = [ 'b2c_carrier' ];
		if ( self::allow_b2b( $option_prefix ) ) {
			$types[] = 'b2b';
		}
		if ( self::allow_donate( $option_prefix ) ) {
			$types[] = 'b2c_donate';
		}
		return $types;
	}

	public static function default_carrier( string $option_prefix ): string {
		$enabled = self::enabled_carriers( $option_prefix );
		$def     = (string) get_option( "{$option_prefix}_default_carrier", '' );
		return ( '' !== $def && in_array( $def, $enabled, true ) ) ? $def : $enabled[0];
	}

	// 過濾格式不符的行；回傳 [ ['code'=>…, 'name'=>…], … ]。
	public static function donate_orgs( string $option_prefix ): array {
		$raw = (string) get_option( "{$option_prefix}_donate_orgs", '' );
		if ( '' === trim( $raw ) ) {
			return [];
		}
		$orgs = [];
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || ! str_contains( $line, '|' ) ) {
				continue;
			}
			[ $name, $code ] = array_map( 'trim', explode( '|', $line, 2 ) );
			$code            = (string) preg_replace( '/[^0-9]/', '', $code );
			if ( '' === $code || '' === $name ) {
				continue;
			}
			$orgs[] = [
				'code' => $code,
				'name' => $name,
			];
		}
		return $orgs;
	}

	public static function has_donate_orgs( string $option_prefix ): bool {
		return [] !== self::donate_orgs( $option_prefix );
	}

	public static function donate_select_options( string $option_prefix ): array {
		$opts = [ '' => __( 'Choose a charity', 'moksa-for-woocommerce' ) ];
		foreach ( self::donate_orgs( $option_prefix ) as $o ) {
			$opts[ $o['code'] ] = $o['name'];
		}
		return $opts;
	}

	// 不前置「請選擇」：WC 區塊 select 自己會加，再加就變兩個。
	public static function donate_block_options( string $option_prefix ): array {
		$opts = [];
		foreach ( self::donate_orgs( $option_prefix ) as $o ) {
			$opts[] = [
				'value' => $o['code'],
				'label' => $o['name'],
			];
		}
		return $opts;
	}

	public static function donate_org_name( string $option_prefix, string $code ): string {
		foreach ( self::donate_orgs( $option_prefix ) as $o ) {
			if ( $o['code'] === $code ) {
				return $o['name'];
			}
		}
		return '';
	}
}
